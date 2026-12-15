<template>
  <div ref="control" class="image-transfer">
    <span v-if="!compact" class="drop-tip">Перетащите фото</span>
    <button type="button" :disabled="disabled" @click="read" title="Вставить изображение из буфера обмена (Ctrl+V / ⌘V)">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <rect x="8" y="3" width="8" height="4" rx="1.5"/><path d="M8 5H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 14h6m-3-3v6"/>
      </svg>
      Вставить из буфера
    </button>
  </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { useApp } from '../stores/app'

const props = defineProps({ zone: { type: String, required: true }, multiple: Boolean, compact: Boolean, disabled: Boolean, bmp: Boolean })
const emit = defineEmits(['images'])
const app = useApp()
const control = ref(null)
let zone
function available() {
  if (!control.value || props.disabled || app.mediaPreview) return false
  const sheet = zone.closest('.sheet')
  return sheet ? sheet.classList.contains('open') && !!app.sheet : !app.sheet
}
function receive(files) {
  if (!available()) return
  if (!files.length) return app.toastError('В буфере нет изображения')
  if (!props.multiple && files.length > 1) return app.toastError('Добавьте одно фото')
  if (files.some(f => !['image/png', 'image/jpeg', 'image/webp'].includes(f.type) && !(props.bmp && f.type === 'image/bmp'))) {
    return app.toastError('Подойдёт JPG, PNG или WebP')
  }
  emit('images', files)
}
function paste(e) {
  if (e.defaultPrevented || !available() || (props.compact && !zone.contains(e.target))) return
  const files = Array.from(e.clipboardData?.files || []).filter(file => file.type.startsWith('image/'))
  if (!files.length) return
  e.preventDefault()
  receive(files)
}
async function read() {
  try {
    const items = await navigator.clipboard.read()
    const files = []
    for (const item of items) {
      const type = item.types.find(t => ['image/png', 'image/jpeg', 'image/webp'].includes(t))
      if (!type) continue
      const blob = await item.getType(type)
      files.push(new File([blob], 'Фото-' + (files.length + 1) + '.' + type.split('/')[1], { type }))
    }
    receive(files)
  } catch {
    if (available()) app.toastError('Нет доступа к буферу. Используйте Ctrl+V, ⌘V или выберите файл.')
  }
}
function drag(e) {
  if (!e.dataTransfer.types.includes('Files')) return
  e.preventDefault()
  e.dataTransfer.dropEffect = available() ? 'copy' : 'none'
  if (available()) zone.classList.add('image-dragging')
}
function leave(e) {
  if (!zone.contains(e.relatedTarget)) zone.classList.remove('image-dragging')
}
function drop(e) {
  zone.classList.remove('image-dragging')
  if (!e.dataTransfer.files.length) return
  e.preventDefault()
  receive(Array.from(e.dataTransfer.files))
}
onMounted(() => {
  zone = control.value.closest(props.zone)
  zone.addEventListener('dragover', drag)
  zone.addEventListener('dragleave', leave)
  zone.addEventListener('drop', drop)
  document.addEventListener('paste', paste)
})
onBeforeUnmount(() => {
  zone.classList.remove('image-dragging')
  zone.removeEventListener('dragover', drag)
  zone.removeEventListener('dragleave', leave)
  zone.removeEventListener('drop', drop)
  document.removeEventListener('paste', paste)
})
</script>

<style scoped>
.image-transfer { display:flex; flex-wrap:wrap; align-items:center; justify-content:center; gap:0 6px; color:var(--color-muted); font-size:.78rem; }
.image-transfer button { display:inline-flex; align-items:center; gap:5px; background:none; color:var(--color-ink); min-height:40px; font-weight:600; padding:0 4px; border:0; }
.image-transfer svg { width:16px; height:16px; }
.drop-tip { border-right:1px solid var(--color-rule); padding-right:10px; }
.image-transfer button:hover { color:var(--color-accent); }
:global(.image-dragging) { outline:2px dashed #ff4f00; outline-offset:-3px; background-color:color-mix(in srgb,#ff4f00 12%,var(--color-surface)); }
@media (pointer:coarse) { .drop-tip { display:none; } }
</style>
