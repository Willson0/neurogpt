<template>
  <div class="view" data-view="home" :data-mode="app.mode">
    <div class="topbar">
      <BalanceButton />
      <button type="button" :class="['plan', 'glass', app.plan !== 'free' ? 'pro' : '']" @click="app.push('plans')">
        <svg class="ic-s" aria-hidden="true"><use href="#i-crown" /></svg><span>{{ app.planName }}</span>
      </button>
    </div>

    <div v-if="expiresIn !== null" class="banner glass">
      <Sticker name="hourglass" :size="32" />
      <span>{{ app.planName }} закончится через {{ expiresIn }} {{ plural(expiresIn, 'день', 'дня', 'дней') }}</span>
      <button type="button" class="pill-btn" @click="app.push('plans')">Продлить</button>
    </div>

    <h1 v-if="app.mode !== 'song'" class="hero-h">Что создадим?<small>Напишите идею, остальное сделаем сами</small></h1>

    <div class="home-a">
    <LensBar :active="app.mode" label="Что создаём">
      <button v-for="m in modes" :key="m.id" type="button" role="tab" :aria-selected="String(app.mode === m.id)" @click="app.setMode(m.id)">{{ m.label }}<i v-if="m.id === 'song' && app.songsOff" class="soon-tag">недоступно</i></button>
    </LensBar>

    <div v-if="songSoon" class="soon glass in-fade">
      <Sticker name="hourglass" :size="72" glow glow-color="--plasma-2" />
      <h2>Студия песен недоступна</h2>
      <p>Попробуйте открыть студию позже.</p>
      <button type="button" class="pill-btn" @click="app.setMode('video')"><svg class="ic-s" aria-hidden="true"><use href="#i-video" /></svg>Попробовать видео</button>
    </div>

    <MusicStudio v-else-if="app.mode === 'song'" />

    <div v-else-if="hasRef" class="composer-group">
      <div class="prompt glass">
        <label for="prompt" class="visually-hidden">Запрос</label>
        <textarea id="prompt" v-model="app.prompt" name="prompt" rows="3" maxlength="4000" :placeholder="placeholders[app.mode]" @input="app.kick(0.75)" @focus="app.kick(0.6)" @keydown.enter="onEnter" @paste="onPaste" />
        <div class="prompt-row">
          <button v-if="app.referenceLimit || app.videoLimit || refCount" type="button" class="pill-btn photos-toggle" aria-controls="reference-picker" :aria-expanded="refsOpen" @click="refsOpen = !refsOpen">
            <svg class="ic-s" aria-hidden="true"><use href="#i-clip" /></svg>
            {{ app.videoLimit || app.visibleVideos.length ? (app.referenceLimit || app.refFiles.length ? 'Фото и видео' : 'Видео') : 'Фото' }}<span v-if="refCount" class="photo-count">{{ refCount }}</span>
            <svg class="fold" viewBox="0 0 16 16" aria-hidden="true"><path d="m4 6 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg>
          </button>
          <span v-if="app.refFiles.length && app.model.format_from_reference" class="pill-btn">По исходному кадру</span>
          <button v-else type="button" class="pill-btn" aria-label="Формат" @click="app.openSheet('generationOptions', { field: 'format' })">
            <i class="frame-ico" :style="{ width: app.format.w + 'px', height: app.format.h + 'px' }" /><span>{{ app.format.ratio }}</span>
          </button>
          <button v-if="app.mode === 'video'" type="button" class="pill-btn" @click="app.openSheet('generationOptions', { field: 'duration' })">
            <svg class="ic-s" aria-hidden="true"><use href="#i-timer" /></svg><span>{{ app.durationOpt ? app.durationOpt.seconds : app.duration }} с</span>
          </button>
        </div>
        <small v-if="app.missingRefs" role="status">{{ app.missingRefs }}</small>
        <div id="reference-picker" class="ref-fold" :class="{ expanded: refsOpen }" :inert="!refsOpen" :aria-hidden="!refsOpen">
          <div><ReferencePicker /></div>
        </div>
        <div class="prompt-assist">
          <button type="button" class="assist-action" :disabled="app.improving" @click="app.improvePrompt()">
            <svg class="ic-s" aria-hidden="true"><use href="#i-wand" /></svg>
            {{ app.improving ? 'Улучшаем…' : 'Улучшить промпт' }}
          </button>
          <button v-if="app.improvementQuote" type="button" class="assist-price" aria-haspopup="dialog" aria-label="Условия улучшения промпта" @click="app.openSheet('generationOptions', { field: 'improvement' })">
            {{ app.improvementQuote.free_remaining ? 'Бесплатно · ' + fmt(app.improvementQuote.free_remaining) : tok(app.improvementQuote.price) }}
            <svg width="12" height="12" viewBox="0 0 16 16" aria-hidden="true"><path d="m4 6 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
        </div>
      </div>

      <button type="button" class="generate" :disabled="!app.prompt.trim() || app.improving || app.busy || app.overLimit || !!app.missingRefs" @click="app.start()">
        <svg class="ic" aria-hidden="true"><use href="#i-spark" /></svg>
        <strong>Сгенерировать</strong>
        <span class="generate-price"><svg class="token" aria-hidden="true"><use href="#i-token" /></svg>{{ fmt(app.cost) }}</span>
      </button>

    </div>

    <ul v-if="['image', 'video'].includes(app.mode)" class="list glass">
      <li class="model-quality">
        <button type="button" class="row model-choice" @click="app.openSheet('models')">
          <span class="t"><span>Модель</span><b>{{ app.model.name }}</b></span>
          <svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg>
        </button>
        <button type="button" class="row quality-choice" :disabled="Object.keys(app.model.quality_rates || {}).length < 2" @click="app.openSheet('generationOptions', { field: 'quality' })">
          <span class="t"><span>{{ app.mode === 'image' ? 'Разрешение' : 'Качество' }}</span><b>{{ app.mode === 'image' ? resolutionLabel(app.quality) : qualityLabel(app.quality) }}</b></span>
          <svg v-if="Object.keys(app.model.quality_rates || {}).length > 1" class="chev" aria-hidden="true"><use href="#i-chev" /></svg>
        </button>
      </li>
      <li v-if="app.mode === 'image' && app.features.photo_settings !== false">
        <button type="button" class="row" @click="app.openSheet('more')">
          <span class="sq"><svg class="ic-s" aria-hidden="true"><use href="#i-more" /></svg></span>
          <span class="t"><b>Настройки</b><span>{{ app.count }} {{ plural(app.count, 'вариант', 'варианта', 'вариантов') }}, стиль {{ app.styleName }}</span></span>
          <span class="end"><svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
        </button>
      </li>
    </ul>

    <ul v-else-if="app.mode === 'tools'" class="list glass in-fade">
      <li v-for="t in app.tools" :key="t.id">
        <button type="button" class="row" @click="tool(t)">
          <span class="sq"><svg class="ic-s" aria-hidden="true"><use :href="'#i-' + (t.icon || 'wand')" /></svg></span>
          <span class="t"><b>{{ t.name }}</b><span>{{ t.hint }}</span></span>
          <span class="end num">{{ tok(t.cost) }}</span>
        </button>
      </li>
    </ul>

    </div>
    <div v-if="app.mode !== 'song'" class="home-b">
    <div v-if="app.trends.length" class="group" style="display:grid;gap:var(--space-sm)">
      <div class="sec-head"><h2>В тренде</h2></div>
      <div v-drag-scroll class="trends">
        <button v-for="p in app.trends" :key="p.id" type="button" class="trend" @click="useTrend(p)">
          <img :src="p.cover_url" alt="" loading="lazy">
          <span><b>{{ p.name }}</b>{{ p.trend_hint }}</span>
        </button>
      </div>
    </div>

    <div v-if="recent.length" class="group" style="display:grid;gap:var(--space-sm)">
      <div class="sec-head"><h2>Недавние</h2></div>
      <ul class="list glass">
        <li v-for="r in recent" :key="r.key">
          <button type="button" class="row" @click="r.open()">
            <span class="sq"><svg class="ic-s" aria-hidden="true"><use :href="'#i-' + r.icon" /></svg></span>
            <span class="t"><b>{{ r.title }}</b><span>{{ r.sub }}</span></span>
            <span class="end"><svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
          </button>
        </li>
      </ul>
    </div>

    <NewsDeck />
    </div>
  </div>
</template>

<script>
import { useApp } from '../stores/app'
import { fmt, plural, tok, qualityLabel, resolutionLabel } from '../services/format'
import { tg } from '../services/telegram'
import BalanceButton from '../components/BalanceButton.vue'
import ReferencePicker from '../components/ReferencePicker.vue'
import LensBar from '../components/LensBar.vue'
import Sticker from '../components/Sticker.vue'
import NewsDeck from '../components/NewsDeck.vue'
import MusicStudio from '../components/MusicStudio.vue'

const ago = (iso) => {
  const d = Math.floor((Date.now() - new Date(iso).getTime()) / 86400000)
  return d <= 0 ? 'сегодня' : d === 1 ? 'вчера' : `${d} ${plural(d, 'день', 'дня', 'дней')} назад`
}

export default {
  name: 'HomeView',
  components: { ReferencePicker, BalanceButton, LensBar, Sticker, NewsDeck, MusicStudio },
  data: () => ({
    refsOpen: false,
    modes: [
      { id: 'image', label: 'Фото' }, { id: 'video', label: 'Видео' }, { id: 'song', label: 'Песня' }, { id: 'tools', label: 'Ещё' },
    ],
    placeholders: {
      image: 'Кот-космонавт в стиле акварели',
      video: 'Волны на закате, камера летит вдоль берега',
    },
    toolIcons: { upscale: 'upscale', remove_bg: 'eraser', animate: 'video' },
  }),
  computed: {
    app() { return useApp() },
    songSoon() { return this.app.mode === 'song' && this.app.songsOff },
    refCount() { return this.app.refFiles.length + this.app.visibleVideos.length },
    hasRef() { return this.app.mode === 'image' || this.app.mode === 'video' },
    expiresIn() {
      const u = this.app.user
      if (!u || u.plan === 'free' || !u.plan_expires_at) return null
      const days = Math.ceil((new Date(u.plan_expires_at).getTime() - Date.now()) / 86400000)
      return days <= 3 ? Math.max(days, 0) : null
    },
    recent() {
      const items = [
        ...this.app.recent.filter((g) => g.status === 'done' || g.status === 'processing' || g.status === 'queued').map((g) => ({
          key: 'g' + g.id, at: g.created_at, icon: g.kind === 'video' ? 'video' : g.kind === 'song' ? 'music' : 'image',
          title: g.prompt || g.title || 'Генерация', sub: `${g.kind === 'video' ? 'Видео' : g.kind === 'song' ? 'Песня' : g.kind === 'tool' ? 'Обработка' : 'Фото'}, ${ago(g.created_at)}`, open: () => this.app.openResult(g),
        })),
      ]
      return items.sort((a, b) => (a.at < b.at ? 1 : -1)).slice(0, 4)
    },
  },
  watch: {
    'app.missingRefs': { immediate: true, handler(message) { if (message) this.refsOpen = true } },
    'app.overLimit'(over) { if (over) this.refsOpen = true },
  },
  methods: {
    fmt, plural, tok, qualityLabel, resolutionLabel,
    onEnter(e) { if (e.ctrlKey || e.metaKey) { e.preventDefault(); this.app.start() } },
    onPaste(e) {
      const f = [...(e.clipboardData?.files || [])].filter((x) => x.type.startsWith('image/'))
      if (f.length && this.hasRef && this.app.referenceLimit) { e.preventDefault(); this.refsOpen = true; this.app.addReferences(f) }
    },
    tool(t) {
      tg.haptic('light')
      this.app.openSheet('tool', { tool: t.id })
    },
    useTrend(p) {
      tg.haptic('light')
      this.app.openSheet('photoset', { id: p.id })
    },
  },
}
</script>

<style scoped>
.composer-group { min-width: 0; display: grid; gap: 8px; }
.photos-toggle .fold { width: 12px; height: 12px; transition: transform .18s; }
.photos-toggle[aria-expanded=true] .fold { transform: rotate(180deg); }
.photo-count { color: var(--color-accent); }
.ref-fold { display: grid; grid-template-rows: 0fr; transition: grid-template-rows .22s ease-out; }
.ref-fold.expanded { grid-template-rows: 1fr; }
.ref-fold > div { overflow: hidden; min-height: 0; }
.prompt-row { flex-wrap: wrap; }
@media (max-width:359px) {
  .prompt-row .pill-btn { padding-inline:var(--space-xs); min-height:38px; }
  .photos-toggle .ic-s { display:none; }
}
.generate { min-height: 60px; width: 100%; padding: 10px 20px; border: 0; border-radius: 20px; display: flex; justify-content: center; align-items: center; gap: 10px; background: linear-gradient(105deg,var(--plasma-1),var(--plasma-2)); color: var(--on-plasma); font: inherit; box-shadow: 0 8px 24px color-mix(in srgb,var(--plasma-2) 18%,transparent); transition: transform .18s, filter .2s, box-shadow .22s; }
.generate strong { font-size: 1.08rem; }
.generate:disabled { cursor: default; background: var(--color-surface-2); color: var(--color-muted); box-shadow: inset 0 0 0 1px var(--color-rule); }
.generate:enabled:hover { filter: brightness(1.07); transform: translateY(-1px); }
.generate:enabled:active { transform: scale(.985); }
.generate-price, .assist-action, .assist-price { display: inline-flex; align-items: center; gap: 6px; }
.generate-price { padding: 5px 10px; border-radius: 99px; font-size: .86rem; font-weight: 600; background: color-mix(in srgb,currentColor 10%,transparent); }
.generate-price .token { width: 15px; height: 15px; }
.generate:disabled .token { filter: grayscale(1); }
.prompt-assist { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-start; gap: 0 8px; padding: 4px 2px 0; border-top: 1px solid var(--color-rule); margin-top: 6px; }
.assist-action, .assist-price { border: 0; min-height: 40px; background: transparent; color: var(--color-muted); font: inherit; font-size: var(--text-cap); transition: color .18s, transform .18s; }
.assist-action { padding: 0 4px; }
.assist-price { padding-inline: 4px; font-variant-numeric: tabular-nums; }
.assist-action:hover, .assist-price:hover { color: var(--color-ink); }
.assist-price:active, .assist-action:active { transform: scale(.96); }
.model-quality { display: grid; grid-template-columns: minmax(0, 1.12fr) minmax(0, 1fr); align-items: stretch; }
.model-quality .row { min-width: 0; grid-template-columns: minmax(0, 1fr) auto; gap: 4px; padding-inline: var(--space-sm); }
.model-quality .chev { width: 16px; height: 16px; flex: none; opacity: .6; }
.model-quality .row b { overflow-wrap: anywhere; white-space: normal; }
.quality-choice { border-inline-start: 1px solid var(--color-rule); }
@media (max-width: 360px) {
  .prompt-assist { gap: 0 2px; }
  .assist-action, .assist-price { padding-inline: 2px; gap: 4px; }
}
@media (prefers-reduced-motion:no-preference) {
  .generate:enabled { animation:enable-create .25s ease-out; }
  @keyframes enable-create { from { opacity:.62; transform:translateY(2px); } }
}
@media (prefers-reduced-motion: reduce) {
  .generate, .assist-action, .assist-price, .ref-fold, .photos-toggle .fold { transition: none; }
}
</style>
