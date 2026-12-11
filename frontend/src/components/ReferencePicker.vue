<template>
  <section class="picker" aria-label="Выбор нескольких фото">
    <div class="heading"><b>Фото <span>{{ app.refFiles.length }}/{{ app.referenceLimit }}</span></b><small>JPG, PNG, WebP · до {{ app.limits.upload_mb }} МБ</small></div>
    <div class="slots">
      <div v-for="(url, index) in previews" :key="url" class="slot">
        <img :src="url" :alt="app.refFiles[index]?.name">
        <span>{{ index + 1 }}</span>
        <button type="button" class="remove" :aria-label="'Убрать фото ' + (index + 1)" @click="app.refFiles.splice(index, 1)"><svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg></button>
      </div>
      <button v-for="n in Math.max(0, app.referenceLimit - previews.length)" :key="n" type="button" class="slot add" :aria-label="'Добавить фото ' + (previews.length + n)" @click="$refs.input.click()">
        <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
        <small v-if="n === 1">Добавить</small>
      </button>
    </div>
    <small v-if="app.refFiles.length > app.referenceLimit" role="status">Для этой модели оставьте до {{ app.referenceLimit }} фото.</small>
    <small v-else-if="app.mode === 'video' && app.referenceLimit === 2">Первое фото — начальный кадр, второе — конечный.</small>
    <input ref="input" type="file" hidden :multiple="app.referenceLimit > 1" accept="image/jpeg,image/png,image/webp" @change="pick">
  </section>
</template>
<script setup>
import { ref, watch, onBeforeUnmount } from 'vue'
import { useApp } from '../stores/app'
const app = useApp()
const previews = ref([])
function release() { previews.value.forEach(url => URL.revokeObjectURL(url)) }
watch(() => [...app.refFiles], files => {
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
.picker { padding:12px; margin-top:4px; background:var(--color-surface-2); border:1px solid var(--color-rule); border-radius:17px; }
.heading { display:flex; flex-wrap:wrap; align-items:baseline; justify-content:space-between; gap:2px 6px; margin-bottom:9px; }
.heading b { font-size:.86rem; }
.heading span,.picker small { color:var(--color-muted); font-size:.72rem; }
.slots { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:5px; }
.slot { min-width:0; aspect-ratio:1; position:relative; border-radius:12px; overflow:hidden; }
.slot img { width:100%; height:100%; object-fit:cover; }
.slot>span,.remove { position:absolute; color:white; background:#221910bf; border-radius:50%; }
.slot>span { left:3px; bottom:3px; font-size:10px; padding:1px 5px; }
.remove { border:0; top:2px; right:2px; width:24px; height:24px; display:grid; place-items:center; }
.add { border:1px dashed var(--color-rule); display:grid; gap:2px; place-content:center; justify-items:center; background:var(--color-glass); color:var(--color-muted); }
.add:first-of-type { border-color:var(--color-accent); color:var(--color-accent); }
.add small { font-size:.65rem; }
.picker>small { display:block; margin-top:8px; }
</style>
