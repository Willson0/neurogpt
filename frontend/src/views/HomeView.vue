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

    <div v-else-if="app.mode !== 'tools'" class="prompt glass">
      <label for="prompt" class="visually-hidden">Запрос</label>
      <textarea id="prompt" v-model="app.prompt" name="prompt" rows="3" maxlength="4000" :placeholder="placeholders[app.mode]" @input="app.kick(0.75)" @focus="app.kick(0.6)" @keydown.enter="onEnter" @paste="onPaste" />
      <div class="prompt-row">
        <button v-if="app.refFile && hasRef" type="button" class="pill-btn ref-on" :title="app.refFile.name" aria-label="Убрать фото" @click="app.setRef(null)">
          <svg class="ic-s" aria-hidden="true"><use href="#i-check" /></svg><span>{{ app.mode === 'video' ? 'Кадр' : 'Фото' }}</span><svg class="ic-s x" aria-hidden="true"><use href="#i-close" /></svg>
        </button>
        <label v-else-if="hasRef" :class="['pill-btn', 'icon-only']" :aria-label="app.mode === 'video' ? 'Добавить первый кадр' : 'Добавить референс'" :title="app.mode === 'video' ? 'Первый кадр видео' : 'Фото-образец'" style="cursor:pointer">
          <input type="file" accept="image/jpeg,image/png,image/webp" class="visually-hidden" @change="pickRef">
          <svg class="ic-s" aria-hidden="true"><use href="#i-clip" /></svg>
        </label>
        <span v-if="app.refFile && app.model.format_from_reference" class="pill-btn">По исходному кадру</span>
        <button v-else type="button" class="pill-btn" aria-label="Формат" @click="app.openSheet('generationOptions', { field: 'format' })">
          <i class="frame-ico" :style="{ width: app.format.w + 'px', height: app.format.h + 'px' }" /><span>{{ app.format.ratio }}</span>
        </button>
        <button v-if="app.mode === 'video'" type="button" class="pill-btn" @click="app.openSheet('generationOptions', { field: 'duration' })">
          <svg class="ic-s" aria-hidden="true"><use href="#i-timer" /></svg><span>{{ app.durationOpt ? app.durationOpt.seconds : app.duration }} с</span>
        </button>
        <button type="button" class="pill-btn hot generate" :disabled="app.improving || app.busy" @click="app.prompt.trim() ? app.start() : $el.querySelector('#prompt').focus()">
          Сгенерировать <span class="generate-price"><svg class="token" aria-hidden="true"><use href="#i-token" /></svg>{{ fmt(app.cost) }}</span>
        </button>
      </div>
      <div class="prompt-assist">
        <button type="button" class="assist-action" :disabled="app.improving" @click="app.improvePrompt()">
          <svg class="ic-s" aria-hidden="true"><use href="#i-wand" /></svg>
          {{ app.improving ? 'Улучшаем…' : 'Улучшить промпт' }}
        </button>
        <details v-if="app.improvementQuote" class="assist-details">
          <summary class="assist-price">{{ app.improvementQuote.free_remaining ? 'Бесплатно · ' + fmt(app.improvementQuote.free_remaining) : tok(app.improvementQuote.price) }} <span aria-hidden="true">⌄</span></summary>
          <dl><div><dt>Бесплатно сегодня</dt><dd>{{ fmt(app.improvementQuote.free_remaining) }}</dd></div><div><dt>После лимита</dt><dd>{{ tok(app.improvementQuote.price) }}</dd></div></dl>
        </details>
      </div>
    </div>

    <ul v-if="['image', 'video'].includes(app.mode)" class="list glass">
      <li class="model-quality">
        <button type="button" class="row model-choice" @click="app.openSheet('models')">
          <span class="t"><span>Модель</span><b>{{ app.model.name }}</b></span>
          <svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg>
        </button>
        <button type="button" class="row quality-choice" :disabled="Object.keys(app.model.quality_rates || {}).length < 2" @click="app.openSheet('generationOptions', { field: 'quality' })">
          <span class="t"><span>Качество</span><b>{{ qualityLabel(app.quality) }}</b></span>
          <svg v-if="Object.keys(app.model.quality_rates || {}).length > 1" class="chev" aria-hidden="true"><use href="#i-chev" /></svg>
        </button>
      </li>
      <li v-if="app.mode === 'image'">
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
import { fmt, plural, tok, qualityLabel } from '../services/format'
import { tg } from '../services/telegram'
import BalanceButton from '../components/BalanceButton.vue'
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
  components: { BalanceButton, LensBar, Sticker, NewsDeck, MusicStudio },
  data: () => ({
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
  methods: {
    fmt, plural, tok, qualityLabel,
    pickRef(e) { const f = e.target.files[0]; e.target.value = ''; if (f) this.app.setRef(f) },
    onEnter(e) { if (e.ctrlKey || e.metaKey) { e.preventDefault(); this.app.start() } },
    onPaste(e) {
      const f = [...(e.clipboardData?.files || [])].find((x) => x.type.startsWith('image/'))
      if (f && this.hasRef) { e.preventDefault(); this.app.setRef(f) }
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
.prompt-row { flex-wrap: wrap; }
.generate { margin-inline-start: auto; gap: 6px; }
.generate-price, .assist-action { display: inline-flex; align-items: center; gap: 4px; }
.generate-price { padding-inline-start: 6px; border-inline-start: 1px solid currentColor; }
.generate-price .token { width: 15px; height: 15px; }
.prompt-assist { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; padding-top: 6px; border-top: 1px solid var(--color-rule); }
.assist-action { border: 0; padding: 0; min-height: 36px; background: transparent; color: var(--color-muted); font: inherit; font-size: var(--text-cap); }
.assist-action:hover, .assist-action:focus-visible { color: var(--color-ink); }
.assist-price { border-radius: 20px; padding: 3px 8px; background: var(--color-surface-2); color: var(--color-muted); font-size: var(--text-cap); }
.assist-details { min-width: 0; }
.assist-details[open] { flex: 1 1 100%; }
.assist-details summary { width: fit-content; cursor: pointer; list-style: none; }
.assist-details summary::-webkit-details-marker { display: none; }
.assist-details dl { margin: 6px 0 0; padding: 8px 10px; background: var(--color-surface-2); border-radius: var(--radius-ctl); }
.assist-details dl div { display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; font-size: var(--text-cap); }
.assist-details dt { color: var(--color-muted); }
.assist-details dd { margin: 0; font-weight: 600; }
.model-quality { display: grid; grid-template-columns: minmax(0, 1.12fr) minmax(0, 1fr); align-items: stretch; }
.model-quality .row { min-width: 0; grid-template-columns: minmax(0, 1fr) auto; gap: 4px; padding-inline: var(--space-sm); }
.model-quality .chev { width: 16px; height: 16px; flex: none; opacity: .6; }
.model-quality .row b { overflow-wrap: anywhere; white-space: normal; }
.quality-choice { border-inline-start: 1px solid var(--color-rule); }
@media (max-width: 400px) {
  .prompt-row .generate { flex: 1 0 100%; justify-content: center; }
}
</style>
