<template>
  <div class="option-panel">
    <header>
      <h3 id="sheetTitle">{{ field === 'quality' && app.mode === 'image' ? 'Разрешение' : titles[field] }}</h3>
      <button ref="closeButton" class="dismiss" type="button" aria-label="Закрыть" @click="app.closeSheet()"><svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg></button>
    </header>

    <template v-if="field === 'improvement' && quote">
      <div class="quota">
        <span class="quota-icon"><svg class="ic" aria-hidden="true"><use href="#i-wand" /></svg></span>
        <div class="quota-stats"><small>Бесплатные улучшения</small><strong>{{ quote.free_remaining }} <em v-if="quote.daily_limit">из {{ quote.daily_limit }}</em></strong></div>
        <div v-if="quote.daily_limit" class="quota-track" aria-hidden="true"><i :style="{ width: 100 * quote.free_remaining / quote.daily_limit + '%' }" /></div>
        <small v-if="quote.daily_limit && quote.resets_at" class="reset">Обновление лимита · {{ resetLabel }}</small>
      </div>
      <div class="receipt"><span>{{ quote.free_remaining ? 'После бесплатных' : 'За улучшение' }}</span><b><svg class="token" aria-hidden="true"><use href="#i-token" /></svg>{{ tok(quote.price) }}</b></div>
    </template>

    <template v-else-if="field === 'duration'">
      <div class="duration-card">
        <div class="value-track" :style="{ '--position': progress + '%' }"><output>{{ app.durationOpt?.seconds }} с</output></div>
        <div class="slider" :style="{ '--position': progress + '%' }">
          <div class="rail" aria-hidden="true"><div class="rail-inner"><i class="fill" /><i v-for="(_, i) in app.durations" :key="i" class="stop" :style="{ left: 100 * i / Math.max(1, last) + '%' }" /><i class="thumb" /></div></div>
          <input type="range" min="0" :max="last" :disabled="last < 1" :value="index" aria-label="Длительность видео" :aria-valuetext="app.durationOpt?.seconds + ' секунд'" @input="app.duration = app.durations[$event.target.value].seconds">
        </div>
        <div class="ends"><span>{{ app.durations[0]?.seconds }} с</span><span>{{ app.durations.at(-1)?.seconds }} с</span></div>
      </div>
      <div class="receipt"><span>Тариф за секунду</span><b><svg class="token" aria-hidden="true"><use href="#i-token" /></svg>{{ app.rate }} ток./с</b></div>
      <button type="button" class="bigbtn" @click="app.closeSheet()">Готово · {{ tok(app.cost) }}</button>
    </template>

    <div v-else-if="field === 'format'" class="formats">
      <button v-for="(f,i) in app.formats" :key="f.ratio" type="button" :aria-pressed="f === app.format" :style="{ '--order': i }" @click="choose(i)">
        <span class="preview"><span class="landscape" :style="{ width: Math.min(1,f.ar)*56+'px', height: Math.min(1,1/f.ar)*56+'px' }" /></span>
        <b>{{ f.ratio }}</b><small>{{ f.ar === 1 ? 'Квадрат' : f.ar > 1 ? 'Альбомный' : 'Портрет' }}</small>
        <span v-if="f === app.format" class="selected"><svg aria-hidden="true"><use href="#i-check" /></svg></span>
      </button>
    </div>

    <div v-else class="qualities">
      <button v-for="([id, rate],i) in Object.entries(app.model.quality_rates || {})" :key="id" type="button" :aria-pressed="id === app.quality" :style="{ '--order': i }" @click="choose(id)">
        <span class="radio"><i v-if="id === app.quality" /></span>
        <span class="quality-label">
          <b>{{ app.mode === 'image' ? resolutionLabel(id) : qualityLabel(id) }}</b>
          <small v-if="app.mode === 'image'" class="quality-rate">{{ pixelSize(app.model.resolutions[id], app.format.ratio) }} пикс.</small>
          <small v-if="app.mode === 'video'" class="quality-rate">{{ app.durationOpt?.seconds }} с × {{ fmt(rate) }} ток./с</small>
          <small v-else-if="app.count > 1" class="quality-rate">{{ app.count }} фото × {{ fmt(Math.ceil(rate)) }} ток.</small>
        </span>
        <span class="total" :aria-label="tok(app.qualityCost(rate))"><svg class="token" aria-hidden="true"><use href="#i-token" /></svg>{{ fmt(app.qualityCost(rate)) }}</span>
      </button>
      <p v-if="app.mode === 'image'" class="export-note">Если модель выдаёт другой размер, фото масштабируется с обрезкой по центру.</p>
    </div>
  </div>
</template>
<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { useApp } from '../stores/app'
import { fmt, pixelSize, qualityLabel, resolutionLabel, tok } from '../services/format'
const props = defineProps({ field: { type: String, required: true } })
const app = useApp()
const titles = { format: 'Формат кадра', duration: 'Длительность видео', quality: 'Качество', improvement: 'Улучшения промпта' }
const quote = computed(() => app.improvementQuote)
const resetLabel = computed(() => quote.value?.resets_at && new Intl.DateTimeFormat('ru', {
  day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
}).format(new Date(quote.value.resets_at)))
const index = computed(() => Math.max(0, app.durations.indexOf(app.durationOpt)))
const last = computed(() => Math.max(0, app.durations.length - 1))
const progress = computed(() => 100 * index.value / Math.max(1, last.value))
const closeButton = ref(null)
let trigger
onMounted(() => {
  if (props.field === 'improvement') app.refreshImprovementQuote()
  trigger = document.activeElement
  closeButton.value?.focus({ preventScroll: true })
})
onBeforeUnmount(() => {
  if (trigger?.isConnected && closeButton.value?.closest('.sheet')?.contains(document.activeElement)) trigger.focus({ preventScroll: true })
})
function choose(id) {
  if (props.field === 'format') app.fmtIndex = id
  else app.qualitySelection[app.mode + '/' + app.model.id] = id
  app.closeSheet()
}
</script>
<style scoped>
.option-panel { display: grid; gap: 14px; min-width: 0; --wash: color-mix(in srgb,var(--color-accent) 10%,var(--color-surface)); }
.option-panel header,.receipt,.ends { display:flex; justify-content:space-between; align-items:center; gap:10px; }
.option-panel header h3 { margin:0; text-align:left; font-size:clamp(1.13rem,5vw,1.52rem); }
.dismiss { width:40px; height:40px; flex:none; border:0; border-radius:50%; display:grid; place-items:center; background:var(--color-surface-2); color:var(--color-muted); }
.option-panel button { cursor:pointer; }
.formats { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:7px; }
.formats button,.qualities button { position:relative; border:1px solid var(--color-rule); border-radius:16px; color:var(--color-ink); background:var(--color-surface-2); transition:transform .18s, border-color .2s, background .2s; }
.formats:has(button:nth-child(5)) { grid-template-columns:repeat(6,minmax(0,1fr)); }
.formats:has(button:nth-child(5)) button { grid-column:span 2; }
.formats:has(button:nth-child(5)) button:nth-child(n+4) { grid-column:span 3; }
.formats button { display:grid; min-width:0; justify-items:center; align-content:start; padding:14px 2px 12px; }
.formats button:hover,.qualities button:hover { border-color:var(--color-accent); }
.formats button:active,.qualities button:active { transform:scale(.97); }
.formats [aria-pressed=true],.qualities [aria-pressed=true] { border-color:var(--color-accent); background:var(--wash); }
.preview { height:66px; display:grid; place-items:center; }
.landscape { display:block; position:relative; overflow:hidden; border-radius:5px; background:radial-gradient(circle at 68% 30%,#ffdc90 0 9%,transparent 10%),linear-gradient(150deg,#452a4b,#cc745b 72%,#ffb770); box-shadow:inset 0 0 0 1px #ffffff30; }
.landscape::before,.landscape::after { content:""; position:absolute; inset:24% -5% -1px; background:#975158; clip-path:polygon(0 53%,30% 16%,65% 62%,90% 35%,100% 52%,100% 100%,0 100%); }
.landscape::after { inset:40% -4% -1px; background:#503846; clip-path:polygon(0 57%,22% 68%,66% 13%,100% 58%,100% 100%,0 100%); }
.formats b { font-size:1.04rem; }
.formats small,.quality-rate,.ends,.quota small,.receipt>span { color:var(--color-muted); font-size:var(--text-cap); }
.selected { position:absolute; top:5px; right:5px; display:grid; place-items:center; width:17px; height:17px; border-radius:50%; color:var(--color-accent-ink); background:var(--color-accent); }
.selected svg { width:12px; height:12px; }
.export-note { font-size:var(--text-cap); color:var(--color-muted); margin:var(--space-2xs) var(--space-xs) 0; }
.quality-label { display:grid; overflow-wrap:anywhere; gap:var(--space-3xs); }
.total { display:flex; align-items:center; gap:var(--space-2xs); font-weight:600; font-variant-numeric:tabular-nums; }
.total .token { width:17px; height:17px; }
.qualities { display:grid; gap:6px; }
.qualities button { min-height:54px; padding:var(--space-sm); display:grid; grid-template-columns:auto minmax(0,1fr) auto; align-items:center; gap:10px; text-align:left; }
.quota-icon { display:grid; place-items:center; border-radius:12px; width:36px; height:36px; background:var(--color-surface); color:var(--color-accent); }
.radio { width:16px; height:16px; display:grid; place-items:center; border-radius:50%; border:1px solid var(--color-muted); }
.radio:has(i) { border-color:var(--color-accent); }
.radio i { width:8px; height:8px; background:var(--color-accent); border-radius:50%; }
.quota,.duration-card { padding:18px; border-radius:20px; background:radial-gradient(ellipse at 100% 0%,color-mix(in srgb,var(--plasma-2) 12%,transparent),transparent 74%),var(--color-surface-2); border:1px solid var(--color-rule); }
.quota { display:grid; grid-template-columns:auto 1fr; gap:8px 12px; align-items:center; }
.quota-track,.reset { grid-column:1/-1; }
.quota-track { height:6px; border-radius:99px; overflow:hidden; background:var(--color-rule); margin-top:5px; }
.quota-track i { display:block; height:100%; border-radius:inherit; background:linear-gradient(90deg,var(--plasma-1),var(--plasma-2)); }
.quota-icon { width:48px; height:48px; background:var(--wash); }
.quota strong { display:block; font-size:1.7rem; line-height:1.15; font-variant-numeric:tabular-nums; }
.quota strong em { font:inherit; font-size:.62em; }
.receipt { padding:0 6px 6px; }
.receipt b { display:flex; align-items:center; gap:6px; }
.value-track { position:relative; height:36px; margin:0 19px; }
.value-track output { position:absolute; left:var(--position); top:0; transform:translateX(-50%); padding:3px 9px; white-space:nowrap; border-radius:9px; background:var(--color-ink); color:var(--color-page); font-weight:600; font-variant-numeric:tabular-nums; }
.value-track output::after { content:""; position:absolute; bottom:-4px; left:calc(50% - 4px); width:8px; height:8px; transform:rotate(45deg); background:inherit; }
.slider { height:50px; position:relative; }
.rail { position:absolute; inset:6px 0; border-radius:99px; overflow:hidden; background:var(--color-rule); }
.rail-inner { position:absolute; inset:0 19px; }
.fill { position:absolute; inset:0 auto 0 -19px; width:calc(var(--position) + 38px); border-radius:99px; background:linear-gradient(100deg,var(--plasma-1),var(--plasma-2)); }
.stop,.thumb { position:absolute; top:50%; transform:translate(-50%,-50%); border-radius:50%; }
.stop { width:4px; height:4px; background:color-mix(in srgb,var(--color-ink) 35%,transparent); }
.thumb { left:var(--position); width:38px; height:38px; background:#fff; box-shadow:0 2px 6px #0004;  }

.slider input { position:absolute; inset:0; margin:0; width:100%; height:100%; opacity:0; cursor:pointer; appearance:none; touch-action:pan-y; }
.slider input::-webkit-slider-thumb { appearance:none; width:38px; height:38px; }
.slider input::-moz-range-thumb { width:38px; height:38px; border:0; }
.slider:has(input:focus-visible) .rail { outline:2px solid var(--color-focus); outline-offset:2px; }
@media (prefers-reduced-motion:no-preference) {
 .thumb,.value-track output { transition:left .13s ease-out; }
 .fill { transition:width .13s ease-out; }
 .formats button,.qualities button,.quota,.duration-card,.receipt { animation:option-in .32s var(--ease-out) backwards; animation-delay:calc(var(--order,0)*35ms); }
 @keyframes option-in { from { opacity:0; transform:translateY(8px) scale(.98); } }
}
</style>
