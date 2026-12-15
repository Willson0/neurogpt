<template>
  <div ref="root" class="player" role="group" aria-label="Видеоплеер" @fullscreenchange="full = documentFull()"
       @pointermove="wake" @focusin="wake" @keydown.m.prevent="toggleSound">
    <canvas ref="ambient" width="32" height="18" aria-hidden="true" />
    <video ref="video" :src="src" :autoplay="autoplay" :loop="loop" :muted="muted" playsinline preload="metadata"
           @loadeddata="paint" @seeked="paint" @loadedmetadata="ready" @durationchange="updateDuration" @timeupdate="updateTime"
           @play="playing = true; wake()" @pause="playing = false" @volumechange="silent = video.muted"
           @error="failed = true; $emit('error', $event)" @click="toggle" />
    <span v-if="failed" class="error" role="alert">Не удалось открыть видео</span>
    <div v-else class="controls" :class="{ idle: playing && idle && !scrubbing }">
      <button type="button" v-show="!scrubbing" class="playback" :aria-label="playing ? 'Пауза' : 'Воспроизвести'" @click="toggle">
        <svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor">
          <path v-if="playing" d="M5 4h5v16H5zm9 0h5v16h-5z" />
          <path v-else d="M6 4.7a1 1 0 0 1 1.5-.86l13 7.3a1 1 0 0 1 0 1.72l-13 7.3A1 1 0 0 1 6 19.3Z" />
        </svg>
      </button>
      <div class="player-bar">
        <span class="time">{{ clock(time) }}</span>
        <div class="rail" :style="{ '--played': (duration ? time / duration * 100 : 0) + '%' }">
          <div class="track"><div /></div>
          <output v-if="scrubbing" aria-hidden="true">{{ clock(time) }}</output>
          <input type="range" min="0" :max="duration" step="0.1" :value="time" :disabled="!duration"
                 aria-label="Позиция видео" :aria-valuetext="clock(time) + ' из ' + clock(duration)"
                 @pointerdown="scrubbing = true; $event.target.setPointerCapture($event.pointerId)"
                 @lostpointercapture="scrubbing = false; wake()" @input="video.currentTime = time = +$event.target.value; wake()">
        </div>
        <span class="time total">{{ clock(duration) }}</span>
        <button type="button" :aria-label="silent ? 'Включить звук' : 'Выключить звук'" @click="toggleSound">
          <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 9h4l5-4v14l-5-4H3z" />
            <path v-if="silent" d="m16 10 5 5m0-5-5 5" />
            <path v-else d="M16 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14" />
          </svg>
        </button>
        <button v-if="canExpand" type="button" :aria-label="full ? 'Выйти из полноэкранного режима' : 'На весь экран'" @click="expand">
          <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path :d="full ? 'M9 4v5H4m11-5v5h5M4 15h5v5m6 0v-5h5' : 'M4 9V4h5m6 0h5v5M4 15v5h5m6 0h5v-5'" />
          </svg>
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, watch, onBeforeUnmount } from 'vue'

const props = defineProps({ src: { type: String, required: true }, autoplay: Boolean, loop: Boolean, muted: Boolean })
const emit = defineEmits(['loadedmetadata', 'error'])
const video = ref(null)
const root = ref(null)
const ambient = ref(null)
const scrubbing = ref(false)
let lastPaint = -1
const time = ref(0)
const duration = ref(0)
const silent = ref(props.muted)
const playing = ref(false)
const failed = ref(false)
const full = ref(false)
const canExpand = ref(false)
const idle = ref(false)
let timer

watch(() => props.src, () => {
  failed.value = playing.value = false
  ambient.value?.getContext('2d')?.clearRect(0, 0, 32, 18)
  lastPaint = -1
  time.value = duration.value = 0
})
onBeforeUnmount(() => clearTimeout(timer))

function clock(seconds) {
  return Math.floor(seconds / 60) + ':' + String(Math.floor(seconds % 60)).padStart(2, '0')
}
// Only sample a tiny frame for the blurred backdrop, without a second decoder.
function paint() {
  if (!video.value || video.value.readyState < 2) return
  ambient.value?.getContext('2d')?.drawImage(video.value, 0, 0, 32, 18)
  lastPaint = video.value.currentTime
}
function updateTime() {
  if (!scrubbing.value) time.value = video.value.currentTime
  if (Math.abs(time.value - lastPaint) >= 1) paint()
}
function updateDuration() {
  duration.value = Number.isFinite(video.value.duration) ? video.value.duration : 0
}
function ready(event) {
  updateDuration()
  silent.value = video.value.muted
  canExpand.value = !!(document.fullscreenEnabled || video.value.webkitSupportsFullscreen)
  emit('loadedmetadata', event)
}
function wake() {
  idle.value = false
  clearTimeout(timer)
  timer = setTimeout(() => { idle.value = true }, 2500)
}
async function toggle() {
  if (!video.value.paused) return video.value.pause()
  try { await video.value.play() }
  catch (error) { if (error.name === 'NotSupportedError') failed.value = true }
}
function toggleSound() {
  video.value.muted = !video.value.muted
  wake()
}
function documentFull() { return document.fullscreenElement === root.value }
async function expand() {
  try {
    if (documentFull()) await document.exitFullscreen()
    else if (document.fullscreenEnabled) await root.value.requestFullscreen()
    else video.value.webkitEnterFullscreen()
  } catch { canExpand.value = false }
}
</script>

<style scoped>
.player { position:relative; isolation:isolate; overflow:hidden; background:#0e0d11; color:white; container-type:inline-size; }
.player:fullscreen { width:100%; height:100%; border-radius:0; margin:0; max-height:none; }
.player canvas { position:absolute; inset:-10%; width:120%; height:120%; filter:blur(22px) saturate(1.45); opacity:.52; transition:opacity .4s; pointer-events:none; }
.player video { position:relative; display:block; width:100%; height:100%; object-fit:contain; cursor:pointer; }
.controls { position:absolute; inset:0; pointer-events:none; transition:opacity .24s; background:linear-gradient(transparent 46%,#09051614 65%,#06031270); }
.controls button { display:grid; place-items:center; flex:none; width:40px; height:40px; padding:0; border:0; color:white; background:transparent; border-radius:50%; cursor:pointer; pointer-events:auto; transition:transform .18s, background-color .18s; }
.controls svg { width:19px; height:19px; }
.controls .playback, .player-bar {
  background:linear-gradient(120deg,#ffffff18,transparent 58%),#121018a6;
  backdrop-filter:blur(22px) saturate(1.5);
  -webkit-backdrop-filter:blur(22px) saturate(1.5);
  box-shadow:inset 0 1px 0 #ffffff35,inset 0 0 0 1px #ffffff18,0 6px 24px #08051829;
}
.controls .playback {
  position:absolute; left:50%; top:calc(50% - 14px); translate:-50% -50%;
  width:clamp(52px,15cqw,76px); height:auto; aspect-ratio:1;
  background:linear-gradient(145deg,#ffffff4a,#ffffff08 85%),#16132366;
  box-shadow:inset 0 1px 1px #ffffff70,inset 0 0 0 1px #ffffff35,0 6px 30px #0003;
}
.playback svg { width:45%; height:45%; filter:drop-shadow(0 1px 4px #0002); }
.player-bar {
  position:absolute; inset:auto 10px 10px; margin:auto; max-width:640px;
  padding:2px 4px 2px 15px; border-radius:32px; display:flex; align-items:center;
  font:600 12px/1 Onest, sans-serif; font-variant-numeric:tabular-nums; transition:transform .25s;
}
.player:fullscreen .player-bar { bottom:max(12px,env(safe-area-inset-bottom)); }
.total { color:#ffffffdb; margin-right:6px; }
.rail { position:relative; height:40px; flex:1; margin:0 10px; display:grid; align-items:center; }
.track { height:4px; background:#ffffff40; border-radius:8px; transition:height .2s; }
.track div { position:relative; width:var(--played); height:100%; border-radius:inherit; background:linear-gradient(90deg,#ff4f00,#ff965c); box-shadow:0 0 12px #ff4f0066; }
.track div::after { content:""; position:absolute; right:0; top:50%; translate:50% -50%; width:11px; height:11px; background:white; border-radius:50%; box-shadow:0 1px 6px #0005; }
.rail input { position:absolute; inset:0 -5px; width:calc(100% + 10px); height:100%; padding:0; margin:0; opacity:0; cursor:pointer; pointer-events:auto; touch-action:pan-y; }
.rail output { position:absolute; bottom:calc(100% + 10px); left:var(--played); translate:-50%; background:#100e18df; color:white; border-radius:14px; padding:7px 10px; }
.rail:has(output) .track { height:7px; }
.controls.idle:not(:has(:focus-visible)) { opacity:0; }
.controls.idle:not(:has(:focus-visible)) :is(button,input) { pointer-events:none; }
.controls.idle:not(:has(:focus-visible)) .player-bar { transform:translateY(6px); }
.controls button:focus-visible, .rail:has(:focus-visible) .track { outline:2px solid white; outline-offset:2px; }
.error { position:absolute; inset:0; display:grid; place-items:center; font-size:13px; }
@media (hover:hover) {
  .controls button:hover { background-color:#ffffff21; transform:scale(1.06); }
  .controls .playback:hover { background-color:#ff4f00df; }
}
.controls button:active { transform:scale(.92); }
@container (max-width:275px) {
  .player-bar { inset:auto 7px 7px; padding:0 2px 0 12px; font-size:11px; }
  .player-bar button { width:34px; }
  .total { margin-right:2px; }
}
@container (max-width:210px) { .total { display:none; } .controls .playback { width:38px; top:32%; } }
@container (max-width:155px) { .time { display:none; } .player-bar { padding-left:3px; } .player-bar button { width:28px; } }
@media (prefers-reduced-motion:reduce) { .controls, .controls button, .player-bar, .track { transition:none; } }
</style>
