<template>
  <div ref="bottom" class="bottom">
    <MiniPlayer />
    <div :class="['dockrow', isRoot ? '' : 'away']">
      <LensBar :active="app.tab" extra="dock" role="navigation" label="Разделы">
        <button v-for="t in tabs" :key="t.id" type="button" :aria-current="app.tab === t.id ? 'page' : null" @click="onTab(t.id)">
          <svg class="ic" aria-hidden="true"><use :href="'#i-' + t.icon" /></svg>{{ t.label }}
        </button>
      </LensBar>
      <button ref="cta" type="button" :class="['cta', ctaOpen ? 'open' : '']" :aria-label="ctaAria" :disabled="composing && app.current === 'home' && (app.improving || (hasPrompt && (app.overLimit || !!app.missingRefs)))" @click="onCta">
        <span class="fab"><svg aria-hidden="true"><use href="#i-spark" /></svg></span>
        <span :class="['lbl', ctaOpen && short ? 'short' : '']">
          <template v-if="ctaOpen && (songReady || composing && app.current === 'home' && hasPrompt)">
            <span v-if="short">Пополнить</span>
            <template v-else>
              <span>Создать</span>
              <span class="price"><svg class="token" aria-hidden="true"><use href="#i-token" /></svg><span class="num">{{ fmt(ctaCost) }}</span></span>
            </template>
          </template>
          <span v-else-if="emptyGallery">Создать первую</span>
          <span v-else>Создать</span>
        </span>
      </button>
    </div>

    <!-- In-page fallback for plain browsers and old clients; Telegram uses its native buttons. -->
    <div v-if="!native" :class="['footbar', foot ? '' : 'away']">
      <button type="button" :class="['bigbtn', foot && foot.gold ? 'gold' : '', foot && foot.shine ? 'shine' : '']" :disabled="foot && foot.busy" @click="foot && foot.onMain()">
        <span class="lbl">{{ foot ? foot.main : '' }}</span>
      </button>
      <button v-if="foot && foot.sec" type="button" :class="['ghostbtn', foot.secDanger ? 'danger' : '']" @click="foot.onSec()">{{ foot.sec }}</button>
    </div>

  </div>
</template>

<script>
import { useApp } from '../stores/app'
import MiniPlayer from './MiniPlayer.vue'
import LensBar from './LensBar.vue'
import { fmt } from '../services/format'
import { tg } from '../services/telegram'

const ROOT = ['home', 'gallery', 'profile']

export default {
  name: 'BottomBar',
  components: { LensBar, MiniPlayer },
  data: () => ({ tabs: [
    { id: 'home', icon: 'home', label: 'Главная' },
    { id: 'gallery', icon: 'image', label: 'Фотосеты' },
    { id: 'profile', icon: 'user', label: 'Профиль' },
  ] }),
  computed: {
    app() { return useApp() },
    isRoot() { return ROOT.includes(this.app.current) },
    hasPrompt() { return this.app.prompt.trim().length > 0 },
    songReady() { return this.app.current === 'home' && this.app.mode === 'song' && !this.app.songsOff && !!this.app.musicComposer?.ready },
    ctaCost() { return this.songReady ? this.app.musicComposer.price : this.app.cost },
    short() { return this.app.balance < this.ctaCost },
    emptyGallery() { return this.app.current === 'gallery' && !this.app.photosets.length },
    composing() { return ['image', 'video'].includes(this.app.mode) },
    ctaOpen() { return this.songReady || (this.app.current === 'home' && this.composing && this.hasPrompt) || this.emptyGallery },
    ctaAria() {
      if (this.app.mode === 'song') return this.songReady ? 'Создать песню' : 'Открыть студию песен'
      if (this.emptyGallery) return 'Создать первую'
      if (this.ctaOpen) return this.short ? 'Пополнить' : 'Создать'
      return 'Новая генерация'
    },
    native() { return tg.hasMainButton },
    /** What the primary/secondary action is on the current screen, or null when there is none. */
    foot() {
      const a = this.app
      if (a.mediaPreview) return null
      const id = a.current
      if (id === 'create' && a.gen) {
        const g = a.gen
        if (g.done) {
          return g.failed
            ? { main: 'Назад', onMain: () => a.back() }
            : { main: 'Открыть чат с ботом', sec: 'Ещё вариант', onMain: () => (tg.isTelegram ? tg.close() : a.toast('Результат пришёл в чат с ботом')), onSec: () => this.again() }
        }
        if (g.pending) return null
        const queued = g.items.every((i) => i.status === 'queued')
        return { main: 'Свернуть, пришлю в чат', sec: queued ? 'Отменить, токены вернутся' : null, secDanger: true, onMain: () => a.minimize(), onSec: () => a.cancelGeneration() }
      }
      if (id === 'topup' && a.pack.id && a.method) return { main: `Оплатить ${a.checkoutPrice('topup', a.pack)}`, shine: true, busy: a.busy, onMain: () => a.pay('topup') }
      if (id === 'plans' && a.subscriptionOffer && a.method) {
        const offer = a.subscriptionOffer
        const price = a.checkoutPrice('plan', offer)
        return {
          main: `${a.plan === offer.plan ? 'Продлить' : 'Оформить'} за ${price}`,
          gold: true, shine: true, busy: a.busy, onMain: () => a.pay('plan'),
        }
      }
      return null
    },
  },
  watch: {
    foot: { immediate: true, deep: false, handler() { this.syncNative() } },
    'app.busy'() { this.syncNative() },
    'app.current'() { this.$nextTick(this.measure) },
  },
  mounted() {
    this.ro = new ResizeObserver(this.measure)
    this.ro.observe(this.$refs.bottom)
  },
  beforeUnmount() { this.ro?.disconnect() },
  methods: {
    fmt,
    measure() {
      document.documentElement.style.setProperty('--bottom-h', `${this.$refs.bottom.offsetHeight}px`)
    },
    syncNative() {
      if (!this.native) return
      const f = this.foot
      if (!f) { tg.setMain({}); tg.setSecondary({}); return }
      tg.setMain({ text: f.main, onClick: f.onMain, active: !this.app.busy, shine: !!f.shine, ...(f.gold ? { color: '#E8B64C', textColor: '#2B1D05' } : {}) })
      f.sec ? tg.setSecondary({ text: f.sec, onClick: f.onSec, destructive: f.secDanger }) : tg.setSecondary({})
    },
    onTab(id) {
      this.app.goTab(id)
    },
    onCta() {
      const a = this.app
      if (a.mode === 'song') return a.openMusicComposer()
      if (a.current === 'home' && this.ctaOpen) {
        if (this.short) { tg.haptic('warning'); return a.openSheet('need', { lack: a.cost - a.balance }) }
        return a.start()
      }
      if (this.emptyGallery) { a.goTab('home'); return }
      tg.haptic('light')
      if (a.current !== 'home') a.goTab('home')
      if (!this.composing) a.setMode('image')
      setTimeout(() => { document.getElementById('prompt')?.focus({ preventScroll: true }); a.kick(0.8) }, 260)
    },
    again() {
      const a = this.app
      if (a.gen?.photoset) return a.toast('Выберите фотосет ещё раз')
      a.stack = ['home']; a.tab = 'home'
      a.start()
    },
  },
}
</script>
