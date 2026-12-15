<template>
  <section class="picker" aria-label="Референсы">
    <template v-if="app.referenceLimit || app.refFiles.length">
      <div class="heading"><b>Фото <span v-if="app.referenceLimit">{{ app.refFiles.length }}/{{ app.referenceLimit }}</span></b><small>JPG, PNG, WebP · до {{ app.limits.upload_mb }} МБ</small></div>
      <div ref="slots" class="slots" :class="{ keyframes: frameMode }">
        <div v-for="(url, index) in previews" :key="url" class="slot frame" :data-index="index"
             :class="{ picked: selected === index || drag?.active && drag.from === index, target: drag?.active && drag.to === index && drag.from !== index, after: drag && drag.to > drag.from }">
          <button class="frame-face" type="button" data-own-haptics :aria-label="label(index) + ', ' + app.refFiles[index]?.name"
                  :aria-pressed="selected === index" :disabled="previews.length < 2"
                  @pointerdown="down($event,index)" @pointermove="move" @pointerup="up" @pointercancel="cancel" @lostpointercapture="cancel"
                  @click="tap(index,$event)" @keydown.left.prevent="shift(index,-1)" @keydown.right.prevent="shift(index,1)" @keydown.esc="clear">
            <img :src="url" :alt="app.refFiles[index]?.name" draggable="false">
            <span class="frame-label">{{ frameMode ? label(index) : index + 1 }}</span>
          </button>
          <button type="button" class="remove" :aria-label="'Убрать фото ' + (index + 1)" @click="app.refFiles.splice(index, 1)"><svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg></button>
        </div>
        <button v-for="n in Math.min(4, Math.max(0, app.referenceLimit - previews.length))" :key="n" type="button" class="slot add" :aria-label="'Добавить фото ' + (previews.length + n)" @click="$refs.input.click()">
          <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
          <small v-if="n === 1">Добавить</small>
        </button>
      </div>
      <ImageTransfer v-if="app.referenceLimit" zone=".composer-group" multiple @images="files => { emit('expand'); app.addReferences(files) }" />
      <Teleport to="body"><img v-if="drag?.active" class="drag-preview" :src="previews[drag.from]" alt="" :style="{ left:drag.x+'px', top:drag.y+'px', width:drag.size+'px', aspectRatio:drag.aspect }"></Teleport>
      <span class="visually-hidden" role="status">{{ announcement }}</span>
      <small v-if="app.refFiles.length > app.referenceLimit" role="status">{{ app.referenceLimit ? 'Оставьте до ' + app.referenceLimit + ' фото.' : 'Уберите фото для выбранной модели.' }}</small>
      <small v-else-if="previews.length > 1">{{ selected === null ? 'Перетащите фото, чтобы изменить порядок.' : 'Нажмите на место, куда переместить фото.' }}</small>
      <small v-else-if="frameMode">Первое фото — начальный кадр, второе — конечный.</small>
    </template>
    <div v-if="app.videoLimit || app.visibleVideos.length" class="video-ref">
      <div class="heading"><b>Видео <span v-if="app.videoLimit">{{ app.visibleVideos.length }}/{{ app.videoLimit }}</span></b><small>MP4 · до 10 МБ каждое</small></div>
      <small v-if="app.visibleVideos.length > app.videoLimit" role="status">{{ app.videoLimit ? 'Оставьте до ' + app.videoLimit + ' видео.' : 'Модель не принимает видео. Уберите его или смените модель.' }}</small>
      <small v-else-if="app.features.video_trim_hint !== false && app.durationOpt && videoUrls.length" class="trim-note" role="status">
        Для генерации возьмём первые <strong>{{ app.durationOpt.seconds }} с</strong> каждого видео. Короткие ролики используем целиком.
      </small>
      <div v-for="(url, index) in videoUrls" :key="url" class="clip">
        <VideoPlayer :src="url" class="clip-player" />
        <div class="video-actions">
          <button type="button" v-if="app.videoLimit" class="pill-btn" @click="chooseVideo(index)">Заменить</button>
          <button type="button" class="pill-btn" :aria-label="'Убрать видео ' + (index + 1)" @click="app.videoReferences.splice(index, 1)">Убрать</button>
        </div>
      </div>
      <button v-if="app.visibleVideos.length < app.videoLimit" type="button" class="video-add" @click="chooseVideo(null)">
        <span class="sq"><svg class="ic-s" aria-hidden="true"><use href="#i-video" /></svg></span>
        <span>Добавить видео</span>
        <svg class="ic-s" aria-hidden="true"><use href="#i-add" /></svg>
      </button>
      <input ref="clip" type="file" hidden :multiple="replaceIndex === null && app.videoLimit > 1" accept="video/mp4" @change="pickVideo">
    </div>
    <input ref="input" type="file" hidden :multiple="app.referenceLimit > 1" accept="image/jpeg,image/png,image/webp" @change="pick">
  </section>
</template>
<script setup>
import ImageTransfer from './ImageTransfer.vue'
import VideoPlayer from './VideoPlayer.vue'
import { computed, nextTick, ref, watch, onBeforeUnmount } from 'vue'
import { useApp } from '../stores/app'
import { tg } from '../services/telegram'
const emit = defineEmits(['expand'])
const app = useApp()
const slots = ref(null)
const drag = ref(null)
const selected = ref(null)
const announcement = ref('')
const frameMode = computed(() => app.model.keyframes && app.referenceLimit === 2)
let ignoreClick = false
function label(i) {
  if (frameMode.value && i < 2) return i ? 'Конец' : 'Начало'
  return 'Фото ' + (i + 1)
}
function clear() { drag.value = null; selected.value = null }
function cancel(e) { if (drag.value?.id === e.pointerId) drag.value = null }
function reorder(from, to) {
  clear()
  if (from === to || to < 0 || to >= app.refFiles.length) return
  const files = [...app.refFiles]
  files.splice(to, 0, files.splice(from, 1)[0])
  app.refFiles = files
  announcement.value = files[to].name + ' · позиция ' + (to + 1)
  tg.haptic('light')
}
function shift(index, delta) {
  const to = index + delta
  if (to < 0 || to >= previews.value.length) return
  reorder(index, to)
  nextTick(() => slots.value?.querySelectorAll('.frame-face')[to]?.focus({ preventScroll:true }))
}
function tap(index, e) {
  if (ignoreClick && e.detail) { ignoreClick = false; return }
  if (selected.value !== null) return reorder(selected.value, index)
  selected.value = index
  tg.haptic('selection')
}
function down(e, index) {
  if (!e.isPrimary || e.button !== 0) return
  ignoreClick = false
  e.currentTarget.setPointerCapture(e.pointerId)
  drag.value = { id:e.pointerId, from:index, to:index, startX:e.clientX, startY:e.clientY, x:e.clientX, y:e.clientY, size:Math.min(96, e.currentTarget.clientWidth * .78), aspect:e.currentTarget.clientWidth / e.currentTarget.clientHeight, active:false }
}
function move(e) {
  const d = drag.value
  if (!d || d.id !== e.pointerId) return
  if (!d.active) {
    if (Math.abs(e.clientX - d.startX) < 6) return
    d.active = true
    selected.value = null
    tg.haptic('medium')
  }
  d.x = e.clientX
  d.y = e.clientY
  const node = document.elementFromPoint(d.x,d.y)?.closest('.frame')
  const to = node && slots.value.contains(node) ? Number(node.dataset.index) : null
  if (to !== d.to && to !== null) tg.haptic('selection')
  d.to = to
}
function up(e) {
  const d = drag.value
  if (!d || d.id !== e.pointerId) return
  if (d.active) {
    move(e)
    ignoreClick = true
    if (d.to !== null) reorder(d.from, d.to)
  }
  drag.value = null
}
const clip = ref(null)
const replaceIndex = ref(null)
const videoUrls = ref([])
watch(() => [...app.visibleVideos], (files, _, cleanup) => {
  const urls = files.map(file => URL.createObjectURL(file))
  videoUrls.value = urls
  cleanup(() => urls.forEach(url => URL.revokeObjectURL(url)))
}, { immediate: true })
function chooseVideo(index) {
  replaceIndex.value = index
  nextTick(() => clip.value.click())
}
function pickVideo(e) {
  const files = [...e.target.files]
  const index = replaceIndex.value
  replaceIndex.value = null
  e.target.value = ''
  if (!files.length) return
  if (files.some(file => file.type !== 'video/mp4' || file.size > 10 * 1024 ** 2)) return app.toast('Выберите MP4 до 10 МБ')
  if (index !== null) app.videoReferences.splice(index, 1, files[0])
  else if (app.videoReferences.length + files.length > app.videoLimit) app.toast('Можно добавить до ' + app.videoLimit + ' видео')
  else app.videoReferences.push(...files)
}

const previews = ref([])
function release() { previews.value.forEach(url => URL.revokeObjectURL(url)) }
watch(() => [...app.refFiles], files => {
  clear()
  release()
  previews.value = files.map(file => URL.createObjectURL(file))
}, { immediate: true })
onBeforeUnmount(release)
function pick(e) {
  app.addReferences([...e.target.files])
  e.target.value = ''
}
</script>
<style scoped>
.trim-note { display:block; margin-top:8px; padding-left:10px; border-left:2px solid #ff4f00; line-height:1.45; }
.trim-note strong { color:var(--color-ink); font-family:"Helvetica Neue",Arial,sans-serif; font-variant-numeric:tabular-nums; }
.clip + .clip { border-top:1px solid var(--color-rule); padding-top:10px; }
.clip,.video-add { margin-top:10px; }
.video-ref:not(:first-child) { margin-top:12px; border-top:1px solid var(--color-rule); padding-top:10px; }
.video-add { display:grid; width:100%; align-items:center; grid-template-columns:auto 1fr auto; text-align:left; gap:var(--space-xs); padding:var(--space-xs); border-radius:var(--radius-ctl); background:var(--color-glass); border:1px dashed var(--color-rule); font-size:var(--text-2); font-weight:600; }
.video-add small { display:block; font-weight:400; }
.video-add > svg { color:var(--color-accent); }
.video-add:hover { border-color:var(--color-accent); }
.clip-player { width:100%; max-width:100%; min-width:0; aspect-ratio:16/9; min-height:160px; margin-bottom:8px; border-radius:18px; }
.video-actions { display:flex; flex-wrap:wrap; gap:6px; }
.video-actions button { min-height:40px; justify-content:center; flex:1; }
.picker { padding:12px; margin-top:4px; background:var(--color-surface-2); border:1px solid var(--color-rule); border-radius:17px; }
.heading { display:flex; flex-wrap:wrap; align-items:baseline; justify-content:space-between; gap:2px 6px; margin-bottom:9px; }
.heading b { font-size:.86rem; }
.heading span,.picker small { color:var(--color-muted); font-size:.72rem; }
.slots { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:5px; }
.slot { min-width:0; aspect-ratio:1; position:relative; border-radius:12px; overflow:hidden; }
.slot img { width:100%; height:100%; object-fit:cover; }
.frame-label,.remove { position:absolute; color:white; background:#221910bf; border-radius:50%; }
.frame-label { left:3px; bottom:3px; font-size:10px; padding:1px 5px; }
.remove { border:0; top:2px; right:2px; width:24px; height:24px; display:grid; place-items:center; }
.add { border:1px dashed var(--color-rule); display:grid; gap:2px; place-content:center; justify-items:center; background:var(--color-glass); color:var(--color-muted); }
.add:first-of-type { border-color:var(--color-accent); color:var(--color-accent); }
.add small { font-size:.65rem; }
.picker>small { display:block; margin-top:8px; }

.frame-face { cursor:grab; display:block; width:100%; height:100%; padding:0; border:0; background:transparent; color:white; touch-action:pan-y; user-select:none; -webkit-touch-callout:none; }
.frame-face:focus-visible { outline-offset:-3px; }
.frame-face img { pointer-events:none; }
.picked { outline:2px solid #ff4f00; outline-offset:1px; }
.target::after { content:""; position:absolute; inset:3px auto 3px 1px; width:4px; background:#ff4f00; border-radius:3px; pointer-events:none; }
.target.after::after { left:auto; right:1px; }
.drag-preview { position:fixed; z-index:9999; pointer-events:none; transform:translate(-50%,-90%) rotate(-3deg); aspect-ratio:1; object-fit:cover; border-radius:12px; box-shadow:0 6px 20px #0005; }
.keyframes { grid-template-columns:repeat(2,minmax(0,1fr)); }
.keyframes .slot { aspect-ratio:1.75; }
.frame-label { padding:2px 6px; border-radius:5px; font-variant-numeric:tabular-nums; }
</style>
