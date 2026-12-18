<template>
  <div class="music-field dial" :class="{ manual }">
    <div class="dial-info">
      <label :for="id">{{ setting.label }}</label>
      <button v-if="manual" type="button" class="reading" :aria-label="'Сбросить ' + setting.label + ' на Авто'" @click="$emit('reset')">
        {{ reading }}
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 3v4h4M2 7a6 6 0 1 1 1 5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </button>
      <span v-else class="reading">Авто</span>
    </div>
    <div class="scale" :style="{ '--position': current / setting.max * 100 + '%' }">
      <div class="rail" aria-hidden="true">
        <i v-for="i in (setting.max === 1 ? 21 : 5)" :key="i" :class="{ major:(i-1)%5===0 || setting.max !== 1 }"></i>
        <b></b>
      </div>
      <input :id="id" type="range" min="0" :max="setting.max" :step="setting.step" :value="current"
        :aria-valuetext="manual ? reading : 'Авто'" @input="value = $event.target.valueAsNumber">
    </div>
  </div>
</template>

<script setup>
import { computed, useId } from 'vue'
const props = defineProps({ setting: Object })
const value = defineModel()
defineEmits(['reset'])
const id = useId()
const manual = computed(() => value.value != null && value.value !== '')
const current = computed(() => manual.value ? value.value : props.setting.default)
const reading = computed(() => props.setting.max === 1 ? Math.round(current.value * 100) + '%' : String(current.value))
</script>

<style scoped>
.dial { gap:0; }
.dial-info, .reading, .rail { display:flex; align-items:center; justify-content:space-between; }
.dial-info { gap:6px; font-weight:650; }
.reading { border:none; font-size:.78rem; min-height:32px; border-radius:12px; padding:0 9px; gap:6px; color:var(--color-muted); background:var(--color-surface-2); font-variant-numeric:tabular-nums; }
button.reading { color:var(--music-accent); background:var(--music-tint); }
.reading svg { width:14px; }
.scale { height:44px; position:relative; }
.scale input { position:absolute; inset:0; margin:0; opacity:0; cursor:pointer; height:100%; }
.rail { position:absolute; inset:0 9px; }
.rail::before { content:""; position:absolute; inset:calc(50% - 2px) 0; border-radius:4px; background:linear-gradient(to right,#ff4f00,var(--music-accent) var(--position),var(--music-line) var(--position)); }
.rail i { background:var(--color-muted); opacity:.5; height:3px; width:1px; align-self:end; margin-bottom:6px; }
.rail .major { height:7px; }
.rail b { position:absolute; left:var(--position); translate:-50%; width:18px; height:18px; border-radius:50%; background:var(--color-surface); border:5px solid var(--music-accent); box-shadow:0 2px 6px #0003; }
.scale:focus-within b,.scale:active b { box-shadow:0 0 0 6px var(--music-tint); scale:1.14; }
@media (prefers-reduced-motion:no-preference) {
  .rail b { transition:scale .24s var(--ease-pop),box-shadow .24s; }
  .reading { animation:choose-style .3s var(--ease-pop); }
  .dial:not(.manual) b { transition:left .32s var(--ease-out),scale .2s; }
  .scale:active i { animation:ripple .4s ease-out; }
  @keyframes ripple { 50% { transform:scaleY(1.7); background:var(--music-accent); } }
}
</style>
