<template>
  <div class="music-player" :class="{ playing }" role="group" :aria-label="label">
    <audio ref="audio" :src="src" preload="metadata" playsinline
      @durationchange="sync" @timeupdate="sync" @play="start" @playing="playing = true"
      @pause="playing = false; paused = true" @waiting="playing = false" @error="failed = true" />
    <button class="transport" type="button" :aria-label="failed ? 'Попробовать снова' : paused ? 'Воспроизвести' : 'Пауза'" @click="toggle">
      <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
        <path v-if="paused" d="M6 4.8a1.6 1.6 0 0 1 2.4-1.4l12 7.2a1.6 1.6 0 0 1 0 2.8l-12 7.2A1.6 1.6 0 0 1 6 19.2Z"/>
        <path v-else d="M5 5q0-2 2-2h1q2 0 2 2v14q0 2-2 2H7q-2 0-2-2zm9 0q0-2 2-2h1q2 0 2 2v14q0 2-2 2h-1q-2 0-2-2z"/>
      </svg>
    </button>
    <div class="timeline" :style="{ '--played': (length ? Math.min(1, time / length) * 100 : 0) + '%' }">
      <div ref="beats" class="beats" aria-hidden="true">
        <i v-for="i in count" :key="i" :class="{ past: length && (i - .5) / count <= time / length }" :style="{ animationDelay: -i * .085 + 's' }"></i>
      </div>
      <div class="clock"><span>{{ format(time) }}</span><span>{{ length ? format(length) : '–:––' }}</span></div>
      <input type="range" min="0" :max="length" step=".1" :disabled="!length" :value="time"
        aria-label="Позиция воспроизведения" :aria-valuetext="format(time) + ' из ' + format(length)"
        @input="seek($event.target.valueAsNumber)">
    </div>
    <button class="sound" type="button" :aria-label="muted ? 'Включить звук' : 'Выключить звук'" @click="muted = audio.muted = !muted">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M11 4 5 9H2v6h3l6 5Z"/>
        <path v-if="muted" d="m16 9 6 6m0-6-6 6"/>
        <path v-else d="M15 8a6 6 0 0 1 0 8m3-11a10 10 0 0 1 0 14"/>
      </svg>
    </button>
    <input class="level" type="range" min="0" max="1" step=".01" aria-label="Громкость"
      :value="muted ? 0 : volume" :style="{ '--volume': (muted ? 0 : volume * 100) + '%' }" @input="adjustVolume">
    <span v-if="failed" class="music-error" role="alert">Не удалось воспроизвести аудио. Нажмите ещё раз для повтора.</span>
  </div>
</template>

<script>
let activePlayer
</script>
<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
const props = defineProps({ src:String, label:String, duration:[Number,String] })
const audio = ref(null)
const beats = ref(null)
const count = ref(44)
let observer
onMounted(() => {
  observer = new ResizeObserver(([entry]) => {
    count.value = Math.max(1, Math.round(entry.contentRect.width / 4.5))
  })
  observer.observe(beats.value)
})
const time = ref(0)
const length = ref(Number(props.duration) || 0)
const paused = ref(true)
const playing = ref(false)
const failed = ref(false)
const muted = ref(false)
const volume = ref(1)
function adjustVolume(event) {
  const level = event.target.valueAsNumber
  muted.value = audio.value.muted = level === 0
  if (level) volume.value = audio.value.volume = level
}

function format(seconds) {
  return Math.floor(seconds / 60) + ':' + String(Math.floor(seconds % 60)).padStart(2, '0')
}
function sync({ currentTarget: el }) {
  if (Number.isFinite(el.duration)) length.value = el.duration
  time.value = el.currentTime
}
function seek(seconds) {
  audio.value.currentTime = seconds
  time.value = seconds
}
function start() {
  if (!audio.value) return
  if (activePlayer && activePlayer !== audio.value) activePlayer.pause()
  activePlayer = audio.value
  paused.value = false
}
function pause() {
  audio.value.pause()
}
async function toggle() {
  if (failed.value) {
    failed.value = false
    audio.value.load()
  } else if (!audio.value.paused) return pause()
  try {
    await audio.value.play()
  } catch (error) {
    if (error.name !== 'AbortError') failed.value = true
  }
}
onBeforeUnmount(() => {
  pause()
  observer.disconnect()
  if (activePlayer === audio.value) activePlayer = null
})
defineExpose({ pause })
</script>

<style scoped>
.music-player {
  container-type:inline-size; display:grid; grid-template-columns:44px minmax(0,1fr) 40px; align-items:center;
  column-gap:clamp(7px,2vw,14px); padding:10px 4px 10px 10px; min-width:0;
  background:linear-gradient(110deg,#ff4f0014,transparent 58%),var(--color-surface);
  border:1px solid var(--music-line); border-radius:20px;
}
.music-player audio, .level { display:none; }
@container (min-width:520px) {
  .music-player .level {
    display:block; grid-column:4; grid-row:1; width:92px; height:40px; margin:0 12px 0 0;
    appearance:none; cursor:pointer;
    background:linear-gradient(to right,var(--music-accent) var(--volume),var(--music-line) var(--volume)) center / 100% 4px no-repeat;
  }
  .level::-webkit-slider-thumb { appearance:none; background:var(--music-accent); border-radius:50%; width:14px; height:14px; }
  .level::-moz-range-thumb { background:var(--music-accent); border:none; border-radius:50%; width:14px; height:14px; }
}
.music-player button { border:0; border-radius:50%; display:grid; place-items:center; height:44px; }
.transport { color:white; background:#ff4f00; box-shadow:0 3px 12px #ff4f002b; }
.sound { color:var(--color-ink); background:transparent; }
.music-player svg { width:21px; }
.timeline { position:relative; min-width:0; }
.beats { display:flex; gap:2px; height:28px; align-items:center; position:relative;  }
.beats i { flex:1; height:46%; border-radius:3px; background:var(--color-muted); opacity:.58; }
.beats i:nth-child(4n+1) { height:80%; }
.beats i:nth-child(even) { height:30%; }
.beats i.past { background:var(--music-accent); opacity:1; }
.beats::after { content:""; position:absolute; left:var(--played); top:0; bottom:0; width:3px; border-radius:2px; background:var(--music-accent); transform:translateX(-50%); }
.clock { display:flex; justify-content:space-between; margin-top:3px; color:var(--color-muted); font:600 11px/1.2 "Helvetica Neue",var(--font-body); font-variant-numeric:tabular-nums; }
.clock span:first-child { color:var(--color-ink); }
.timeline input { position:absolute; inset:0; margin:0; width:100%; height:100%; opacity:0; cursor:pointer; padding:0; }
.timeline:has(:focus-visible) { outline:2px solid var(--music-accent); outline-offset:3px; border-radius:4px; }
.music-player .music-error { grid-column:1/-1; margin-top:8px; }
@media (prefers-reduced-motion:no-preference) {
  .playing .beats::after { transition:left .22s linear; }
  .playing .beats i { animation:pulse .52s ease-in-out infinite alternate; }
  .playing .beats i:nth-child(3n) { animation-duration:.37s; }
  .playing .transport { animation:halo 1.8s ease-out infinite; }
  .music-player button { border:0; transition:transform .23s var(--ease-pop); }
  .music-player button:active { transform:scale(.88); }
  .music-player svg { animation:choose-style .3s var(--ease-pop); }
  @keyframes pulse { from { transform:scaleY(.5); } to { transform:scaleY(1.2); } }
  @keyframes halo { from { box-shadow:0 0 0 0 #ff4f0050; } to { box-shadow:0 0 0 9px #ff4f0000; } }
}
</style>
