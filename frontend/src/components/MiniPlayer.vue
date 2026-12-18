<template>
  <Transition name="mini">
    <section v-if="player && !player.inline.value"
      class="mini-player glass" aria-label="Мини-плеер" :class="{ running: player.playing.value }">
      <button class="info" type="button" :aria-label="'К треку «' + player.song.title + '»'" @click="openTrack">
        <span class="disc" aria-hidden="true">
          <img v-if="player.song.cover" :src="player.song.cover" alt="">
        </span>
        <span class="caption">
          <strong>{{ player.song.title }}</strong>
          <small>{{ player.failed.value ? 'Ошибка воспроизведения' : 'Вариант ' + (player.song.index + 1) }}
            · {{ formatTime(player.time.value) }} / {{ formatTime(player.length.value) }}</small>
        </span>
      </button>
      <button class="play" type="button" :aria-label="player.failed.value ? 'Повторить' : player.paused.value ? 'Воспроизвести' : 'Пауза'" @click="player.toggle()">
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
          <path v-if="player.paused.value" d="M6 4.8a1.6 1.6 0 0 1 2.4-1.4l12 7.2a1.6 1.6 0 0 1 0 2.8l-12 7.2A1.6 1.6 0 0 1 6 19.2Z"/>
          <path v-else d="M6 4h4v16H6zm8 0h4v16h-4z"/>
        </svg>
      </button>
      <button class="close" type="button" aria-label="Закрыть мини-плеер" @click="player.close()">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
      </button>
      <div class="seek" :style="{ '--position': (player.length.value ? player.time.value / player.length.value * 100 : 0) + '%' }">
        <input type="range" min="0" step=".1" :max="player.length.value" :disabled="!player.length.value"
          :value="player.time.value" aria-label="Перемотка песни" :aria-valuetext="formatTime(player.time.value)"
          @input="player.seek($event.target.valueAsNumber)">
      </div>
    </section>
  </Transition>
</template>

<script setup>
import { onBeforeUnmount } from 'vue'
import { currentSong as player, formatTime } from '../services/musicPlayback'
import { useApp } from '../stores/app'

const app = useApp()
function openTrack() {
  const { generation, index } = player.value.song
  if (app.current !== 'home') app.goTab('home')
  if (app.mode !== 'song') app.setMode('song')
  app.musicFocus = { id: generation.id, index, generation }
}
onBeforeUnmount(() => player.value?.close())
</script>

<style scoped>
.mini-player {
  position:relative; display:grid; grid-template-columns:minmax(0,1fr) 44px 40px;
  align-items:center; max-width:540px; margin:0 auto 10px; padding:7px 4px 15px 10px;
  border-radius:24px; color:var(--color-ink); background:linear-gradient(110deg,#ff4f0014,transparent 60%),
    color-mix(in srgb,var(--color-surface) 94%,transparent); box-shadow:0 6px 24px #0002;
}
.mini-player button { display:flex; align-items:center; justify-content:center; min-height:44px; border:none; padding:0; color:inherit; background:none; border-radius:22px; }
.mini-player .info { gap:10px; justify-content:start; min-width:0; text-align:left; }
.caption { display:grid; min-width:0; gap:3px; }
.caption > * { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
strong { font-size:.92rem; }
small { color:var(--color-muted); font-size:.72rem; font-variant-numeric:tabular-nums; }
.disc {
  position:relative; flex:none; width:42px; height:42px; border-radius:50%; overflow:hidden;
  background:repeating-radial-gradient(circle,#fff2 0 1px,transparent 1px 3px),conic-gradient(#101010,#555 16%,#080808 32%,#111 55%,#535353 72%,#101010 85%);
}
.disc::after { content:""; position:absolute; inset:29%; border-radius:50%; background:radial-gradient(circle,#111 0 13%,#ff4f00 15%); }
.disc img { width:100%; height:100%; object-fit:cover; }
.disc:has(img)::after { inset:42%; }
.mini-player .play { background:#ff4f00; color:white; }
.mini-player .close { color:var(--color-muted); }
svg { width:20px; }
.seek { position:absolute; inset:auto 21px 0; height:22px; display:flex; align-items:center; }
.seek::before { content:""; width:100%; height:3px; border-radius:4px; background:linear-gradient(90deg,#ff4f00 var(--position),color-mix(in srgb,currentColor 14%,transparent) var(--position)); }
.seek::after { content:""; width:7px; height:7px; border-radius:50%; background:#ff4f00; position:absolute; left:var(--position); translate:-50%; pointer-events:none; }
.seek input { position:absolute; inset:0; width:100%; height:100%; opacity:0; cursor:pointer; margin:0; }
.seek:focus-within::after { box-shadow:0 0 0 4px #ff4f0033; }
@media (prefers-reduced-motion:no-preference) {
  .disc { animation:spin-record 5s linear infinite paused; }
  .running .disc { animation-play-state:running; }
  @keyframes spin-record { to { rotate:360deg; } }
  .mini-enter-active { transition:opacity .24s, transform .38s var(--ease-pop); }
  .mini-leave-active { transition:opacity .16s, transform .16s; pointer-events:none; }
  .mini-enter-from,.mini-leave-to { opacity:0; transform:translateY(12px) scale(.96); }
  button { transition:transform .23s var(--ease-pop); }
  button:active { transform:scale(.94); }
  .running .seek::after { transition:left .22s linear; }
}
</style>
