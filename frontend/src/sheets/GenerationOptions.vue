<template>
  <h3 id="sheetTitle">{{ titles[field] }}</h3>
  <template v-if="field === 'duration'">
    <div class="duration-card glass">
      <div><strong>{{ app.durationOpt?.seconds }} с</strong><span>{{ app.rate }} ток./с</span></div>
      <input type="range" aria-label="Длительность видео" :aria-valuetext="app.durationOpt?.seconds + ' секунд'" min="0" :max="app.durations.length - 1" :value="app.durations.indexOf(app.durationOpt)" @input="app.duration = app.durations[$event.target.value].seconds">
      <div><span>{{ app.durations[0]?.seconds }} с</span><span>{{ app.durations.at(-1)?.seconds }} с</span></div>
    </div>
    <button class="bigbtn" type="button" @click="app.closeSheet()">Готово · {{ tok(app.cost) }}</button>
  </template>
  <ul v-else class="list glass">
    <li v-for="item in choices" :key="item.id">
      <button class="row" type="button" :aria-pressed="item.selected" @click="choose(item.id)">
        <span class="t"><b>{{ item.label }}</b><span v-if="item.detail">{{ item.detail }}</span></span>
        <svg v-if="item.selected" class="ic-s" aria-hidden="true"><use href="#i-check" /></svg>
      </button>
    </li>
  </ul>
</template>
<script setup>
import { computed } from 'vue'
import { useApp } from '../stores/app'
import { qualityLabel, tok } from '../services/format'
const props = defineProps({ field: { type: String, required: true } })
const app = useApp()
const titles = { format: 'Формат кадра', duration: 'Длительность видео', quality: 'Качество' }
const choices = computed(() => props.field === 'format'
  ? app.formats.map((f, index) => ({ id: index, label: f.ratio, selected: f === app.format }))
  : Object.entries(app.model.quality_rates || {}).map(([id, rate]) => ({
    id, label: qualityLabel(id), selected: id === app.quality,
    detail: app.mode === 'video' ? rate + ' ток./с' : tok(rate) + ' за фото',
  })))
function choose(id) {
  if (props.field === 'format') app.fmtIndex = id
  else app.qualitySelection[app.mode + '/' + app.model.id] = id
  app.closeSheet()
}
</script>
<style scoped>
.row { grid-template-columns: minmax(0, 1fr) auto; }
.duration-card { border-radius: var(--radius-card); display: grid; padding: var(--space-md); gap: var(--space-sm); }
.duration-card div { display: flex; align-items: baseline; justify-content: space-between; }
.duration-card span { font-size: var(--text-cap); color: var(--color-muted); }
.duration-card strong { font-size: 1.6rem; }
.duration-card input { width: 100%; height: 32px; accent-color: var(--plasma-2); }
</style>
