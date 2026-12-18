<template>
  <div ref="root" class="sunomodel" @focusout="blur">
    <button ref="trigger" class="model-trigger" type="button" role="combobox" aria-label="Модель Suno"
            :disabled="disabled || !choices.length" :aria-expanded="open" :aria-controls="id"
            :aria-activedescendant="open ? id + '-' + cursor : undefined" data-own-haptics
            @click="open ? close() : show()" @keydown="onKey">
      <span>{{ selected?.name || 'Выберите модель' }}</span>
      <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m3 6 5 5 5-5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </button>
    <div v-if="open" :id="id" class="model-list" :class="{ above }" role="listbox" aria-label="Модель Suno"
         :style="{ maxHeight: height + 'px' }" @mousedown.prevent>
      <button v-for="(model, index) in models" :id="id + '-' + index" :key="model.id" type="button" role="option"
              :aria-selected="value === model.id" :disabled="app.isLocked(model)" tabindex="-1" data-own-haptics
              :class="{ pointed: cursor === index }" @click="choose(index)">
        <span>{{ model.name }}</span>
        <svg v-if="app.isLocked(model)" class="ic-s" role="img" aria-label="Нужна подписка"><use href="#i-lock" /></svg>
        <svg v-else-if="value === model.id" class="ic-s" aria-hidden="true" viewBox="0 0 20 20"><path d="m4 10 4 4 8-8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { useApp } from '../stores/app'
import { tg } from '../services/telegram'

const props = defineProps({ models: { type: Array, required: true }, disabled: Boolean })
const value = defineModel()
const app = useApp()
const id = useId()
const root = ref(null)
const trigger = ref(null)
const open = ref(false)
const above = ref(false)
const height = ref(0)
const cursor = ref(0)
const selected = computed(() => props.models.find(m => m.id === value.value))
const choices = computed(() => props.models.map((m, i) => app.isLocked(m) ? -1 : i).filter(i => i >= 0))

function show() {
  const box = trigger.value.getBoundingClientRect()
  const bottom = document.querySelector('.mini-player, .dockrow')?.getBoundingClientRect().top || window.innerHeight
  const below = bottom - box.bottom - 16
  const availableAbove = box.top - 20
  above.value = below < 190 && availableAbove > below
  height.value = Math.max(80, Math.min(290, above.value ? availableAbove : below))
  cursor.value = choices.value.find(i => props.models[i].id === value.value) ?? choices.value[0]
  trigger.value.focus({ preventScroll: true })
  open.value = true
  document.addEventListener('pointerdown', outside, true)
  tg.haptic('soft')
  reveal()
}
function outside(event) {
  if (!root.value.contains(event.target)) close()
}
function blur(event) {
  if (!root.value.contains(event.relatedTarget)) close()
}
function close() {
  open.value = false
  document.removeEventListener('pointerdown', outside, true)
}
onBeforeUnmount(close)
function choose(index) {
  if (!choices.value.includes(index)) return
  value.value = props.models[index].id
  close()
  tg.haptic('selection')
  trigger.value.focus({ preventScroll: true })
}
function reveal() {
  nextTick(() => document.getElementById(id + '-' + cursor.value)?.scrollIntoView({ block: 'nearest' }))
}
function onKey(e) {
  if (!open.value && !['ArrowUp', 'ArrowDown'].includes(e.key)) return
  if (!['ArrowUp', 'ArrowDown', 'Home', 'End', 'Enter', ' ', 'Escape'].includes(e.key)) return
  e.preventDefault()
  e.stopPropagation()
  if (!open.value) return show()
  if (e.key === 'Escape') return close()
  if (e.key === 'Enter' || e.key === ' ') return choose(cursor.value)
  const list = choices.value
  const offset = e.key === 'ArrowUp' ? -1 : 1
  cursor.value = e.key === 'Home' ? list[0] : e.key === 'End' ? list.at(-1)
    : list[(list.indexOf(cursor.value) + offset + list.length) % list.length]
  reveal()
}
</script>

<style scoped>
.sunomodel { position:relative; min-width:0; width:154px; max-width:100%; font-size:.875rem; }
.sunomodel button { display:flex; align-items:center; justify-content:space-between; gap:10px; color:var(--color-ink); min-height:42px; padding:0 13px; font-weight:600; }
.model-trigger { width:100%; border:1px solid var(--music-line); border-radius:24px; background:var(--color-surface-2); }
.model-trigger span { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.model-trigger svg { width:15px; flex:none; }
.model-trigger[aria-expanded=true] { border-color:#ff4f00; }
.model-trigger[aria-expanded=true] svg { transform:rotate(180deg); }
.model-list { z-index:var(--z-dropdown); position:absolute; right:0; top:calc(100% + 6px); min-width:100%; width:min(216px,75vw); padding:5px; background:var(--color-surface); border:1px solid var(--music-line); border-radius:19px; box-shadow:0 12px 38px #0003; overflow:auto; overscroll-behavior:contain; transform-origin:top right; }
.model-list.above { top:auto; bottom:calc(100% + 6px); transform-origin:bottom right; }
.model-list button + button { margin-top:5px; }
.model-list button { width:100%; text-align:left; border:none; background:none; border-radius:14px; min-height:46px; }
.model-list .pointed, .model-list button:not(:disabled):hover { background:var(--color-surface-2); }
.model-list [aria-selected=true] { background:var(--music-tint); color:var(--music-accent); }
.model-list svg { flex:none; }
@media (max-width:365px) { .sunomodel { width:128px; font-size:.76rem; } .sunomodel .model-trigger { padding:0 9px; gap:5px; } }
@media (prefers-reduced-motion:no-preference) {
  .model-trigger svg { transition:transform .28s var(--ease-pop); }
  .model-list { animation:unfold .25s var(--ease-out); }
  @keyframes unfold { from { opacity:0; transform:scale(.94) translateY(-4px); } }
}
</style>
