<template>
  <div class="photo-pick">
    <div v-if="file" class="selected-photo">
      <img :src="preview" alt="Выбранное фото">
      <span>{{ file.name }}</span>
      <button type="button" aria-label="Убрать фото" @click="file = null">
        <svg class="ic" aria-hidden="true"><use href="#i-close" /></svg>
      </button>
    </div>
    <div class="photo-actions">
      <label class="pill-btn psetfile">
        <input type="file" accept="image/jpeg,image/png,image/webp" class="visually-hidden" @change="pick">
        <svg class="ic-s" aria-hidden="true"><use href="#i-clip" /></svg>
        <span>{{ file ? 'Заменить' : 'Выбрать фото' }}</span>
      </label>
      <ImageTransfer zone=".sheet" @images="setPhoto($event[0])" />
    </div>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useApp } from '../stores/app'
import { checkImage } from '../services/format'
import ImageTransfer from './ImageTransfer.vue'

const app = useApp()
const file = defineModel()
const preview = ref('')
watch(file, (value, _, cleanup) => {
  if (!value) return
  const url = URL.createObjectURL(value)
  preview.value = url
  cleanup(() => URL.revokeObjectURL(url))
}, { immediate: true })

function setPhoto(value) {
  const error = checkImage(value, app.limits.upload_mb)
  if (error) return app.toastError(error)
  file.value = value
}
function pick(event) {
  const value = event.target.files[0]
  event.target.value = ''
  if (value) setPhoto(value)
}
</script>

<style scoped>
.photo-pick { display:grid; gap:8px; grid-template-columns:minmax(0,1fr); border:1px dashed var(--color-rule); border-radius:16px; padding:10px; }
.photo-actions { display:flex; flex-wrap:wrap; align-items:center; justify-content:center; gap:0 6px; }
.selected-photo { display:flex; align-items:center; gap:10px; font-size:var(--text-cap); }
.selected-photo img { width:48px; height:48px; object-fit:cover; border-radius:10px; }
.selected-photo span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.selected-photo button { flex:none; margin-left:auto; display:grid; place-items:center; width:40px; height:40px; border:0; background:none; color:var(--color-muted); }
.psetfile:focus-within { outline:2px solid var(--color-accent); }
</style>
