import { defineStore } from 'pinia'
import { api, ApiError } from '../services/api'
import { tg } from '../services/telegram'
import { tok, plural, checkImage } from '../services/format'
import { bus, confetti } from '../services/bus'
import { theme } from '../services/theme'
import { applyLink } from '../services/deeplink'

const ROOT = ['home', 'gallery', 'profile']
const FORMATS = [
  { ratio: '1:1', ar: 1, w: 14, h: 14 },
  { ratio: '2:3', ar: 2 / 3, w: 12, h: 18 },
  { ratio: '3:2', ar: 1.5, w: 18, h: 12 },
  { ratio: '9:16', ar: 0.5625, w: 10, h: 17 },
  { ratio: '16:9', ar: 1.7778, w: 18, h: 10 },
]
/** The direct link to the admin panel: https://<app>/admin (a page of its own, admin.html). */
export const adminLink = () => /^\/admin(\.html)?$/.test(location.pathname.replace(/\/+$/, ''))
/** Leaves the Mini App for the admin page, optionally on a section. Telegram keeps initData across the navigation. */
export const openAdmin = (section = '') => { location.href = '/admin' + (section ? '?section=' + encodeURIComponent(section) : '') }

export const useApp = defineStore('app', {
  state: () => ({
    booting: true,
    bootError: null,
    galleryError: false,
    user: null,
    models: { image: [], video: [], song: [] },
    photosets: [],
    news: [],
    packs: [],
    topupSubscriptionDiscount: 20,
    linkedShopId: null,
    subscriptionOffers: [],
    tools: [],
    styles: [],
    features: { songs: false },
    musicPrices: {},
    musicDraft: null,
    musicLink: null,
    musicFocus: null,
    musicComposeRequest: null,
    musicComposer: null,
    musicReferences: { image_urls: [], audio_urls: [], video_urls: [] },
    musicRecoveries: {},
    musicSendRecovery: null,
    payments: { card: false, stars: false },
    limits: { upload_mb: 10 },
    supportUrl: null,
    bonus: {},
    recent: [],
    botUsername: '',

    stack: ['home'],
    standalone: false, // true on the admin page: no catalog to keep fresh there
    tab: 'home',
    sheet: null, // { name, props }
    mediaPreview: null, // { src, title, video?, filename? }
    toastState: null, // { id, text, sticker }

    // composer
    mode: 'image',
    modelSel: { image: 'auto', video: null, song: 'auto' },
    fmtIndex: 0,
    qualitySelection: {},
    duration: null,
    songDuration: 30,
    count: 1,
    style: 'any',
    negative: '',
    prompt: '',
    refFiles: [],
    videoReferences: [],
    improving: false,
    improvementQuote: null,
    feedback: null,

    // generation screen
    gen: null, // { items: [...], done, failed, pendingCost, startedAt, photoset }
    history: { items: [], loaded: false },
    // billing
    packIndex: 1,
    subscriptionOfferId: null,
    payMethod: 'card',
    promo: { plan: null, topup: null },
    autoRenewOffer: null,
    payment: null, // pending payment being watched
    busy: false,

    plasma: { target: 0.35, speed: 1 },
  }),

  getters: {
    current: (s) => s.stack[s.stack.length - 1],
    canGoBack: (s) => s.stack.length > 1,
    balance: (s) => s.user?.balance ?? 0,
    plan: (s) => s.user?.plan ?? 'free',
    isAdmin: (s) => !!s.user?.is_admin,
    planName() { return this.user?.plan_name || (this.plan === 'free' ? 'Бесплатный' : this.plan) },
    subscriptionOffer() {
      return this.subscriptionOffers.find((offer) => offer.id === this.subscriptionOfferId)
        || this.subscriptionOffers.find((offer) => offer.plan === this.plan)
        || this.subscriptionOffers[0] || null
    },
    /** Formats the current model supports: every one for pictures, the model's own list for video. */
    formats() {
      const allowed = this.model.formats
      const list = allowed?.length ? FORMATS.filter((f) => allowed.includes(f.ratio)) : FORMATS
      return list.length ? list : FORMATS
    },
    format() { return this.formats[this.fmtIndex % this.formats.length] },
    /** Video lengths of the current model with their prices. */
    durations() { return this.mode === 'video' ? (this.model.durations || []) : [] },
    durationOpt() { return this.durations.find((d) => d.seconds === this.duration) || this.durations.find(d => d.seconds === this.model.default_seconds) || this.durations[0] || null },
    styleName() { return (this.styles.find((x) => x.id === this.style)?.name || 'любой').toLowerCase() },
    referenceLimit() { return this.model.reference_limit ?? 1 },
    videoLimit() { return this.mode === 'video' ? (this.model.video_reference_limit ?? Number(!!this.model.video_reference)) : 0 },
    visibleVideos() { return this.mode === 'video' ? this.videoReferences : [] },
    missingRefs() {
      if (!['image', 'video'].includes(this.mode)) return ''
      const missing = []
      if (this.refFiles.length < this.model.reference_min) missing.push(this.model.reference_min + ' фото')
      if (this.visibleVideos.length < this.model.video_reference_min) missing.push(this.model.video_reference_min + ' видео')
      return missing.length ? 'Нужно минимум ' + missing.join(' и ') : ''
    },
    overLimit() { return this.refFiles.length > this.referenceLimit || this.visibleVideos.length > this.videoLimit },
    songsOff: (s) => !s.features.songs,
    payMethods() { return ['card', 'stars'].filter((m) => this.payments[m]) },
    method() { return this.payMethods.includes(this.payMethod) ? this.payMethod : this.payMethods[0] || null },
    /** Price of a pack or plan in the chosen payment method, ready to show. */
    priceLabel() { return (rub, stars) => (this.method === 'stars' ? `${Number(stars || 0).toLocaleString('ru-RU')} ⭐` : `${Number(rub || 0).toLocaleString('ru-RU')} ₽`) },
    checkoutOffer() {
      return (kind, offer) => kind === 'topup' && this.plan !== 'free'
        ? { price: offer.subscriber_price ?? offer.price, stars: offer.subscriber_stars ?? offer.stars }
        : offer
    },
    appliedPromo() {
      return (kind, offer) => {
        const quote = this.promo[kind]
        return quote && quote.offerId === offer?.id && quote.originalPrice === this.checkoutOffer(kind, offer).price ? quote : null
      }
    },
    checkoutPrice() {
      return (kind, offer) => {
        const price = this.appliedPromo(kind, offer) || this.checkoutOffer(kind, offer)
        return this.priceLabel(price.price, price.stars)
      }
    },
    modelList: (s) => s.models[s.mode === 'tools' ? 'image' : s.mode] || [],
    model() {
      const list = this.models[this.mode === 'tools' ? 'image' : this.mode] || []
      return list.find((m) => m.id === this.modelSel[this.mode]) || list[0] || { id: 'auto', name: 'Авто', hint: '', price: 0 }
    },
    quality() {
      const rates = this.model.quality_rates || {}
      const key = this.qualitySelection[this.mode + '/' + this.model.id]
      return Object.hasOwn(rates, key) ? key : Object.keys(rates)[0] || 'default'
    },
    rate() { return this.model.quality_rates?.[this.quality] ?? this.model.price },
    qualityCost() {
      return rate => this.mode === 'video'
        ? (this.durationOpt ? Math.ceil(Math.round(rate * 100) * this.durationOpt.seconds / 100) : this.model.price)
        : Math.ceil(rate) * this.count
    },
    cost() {
      const m = this.model
      if (['video', 'image'].includes(this.mode)) return this.qualityCost(this.rate)
      if (this.mode === 'song') return m.price * (this.songDuration / 30)
      return m.price
    },
    pack: (s) => s.packs[s.packIndex] || { tokens: 0, price: 0 },
    isLocked: (s) => (m) => (m.is_sub ?? Boolean(m.min_plan && m.min_plan !== 'free')) && (!s.user?.plan || s.user.plan === 'free'),
    trends: (s) => s.photosets.filter((p) => p.trending && p.kind !== 'video' && p.cover_url),
  },

  actions: {
    // ---------- boot ----------
    async boot() {
      this.booting = true
      this.bootError = null
      try {
        const data = await api.bootstrap()
        this.applyBootstrap(data)
        // Honor the bot's requested screen before deciding whether to show onboarding.
        const opened = !this._linked && await applyLink(this)
        this._linked = true
        const firstVisit = !localStorage.getItem('ng_seen')
        if (firstVisit) {
          try { localStorage.setItem('ng_seen', '1') } catch { /* private mode */ }
          if (!opened && data.user.balance > 0 && data.user.stats.created === 0) this.openSheet('first')
        }
      } catch (e) {
        this.bootError = e instanceof ApiError ? e : new ApiError(0, { code: 'network' })
      } finally {
        this.booting = false
      }
    },
    applyBootstrap(d) {
      const firstLoad = !this.user
      this.user = d.user
      this.models = { image: [], video: [], song: [], ...d.models }
      if (firstLoad) {
        for (const kind of ['image', 'video']) {
          if (d.selected_models?.[kind]) this.modelSel[kind] = d.selected_models[kind]
        }
      }
      this.photosets = d.photosets
      this.news = d.news
      this.packs = d.packs
      this.topupSubscriptionDiscount = d.topup_subscription_discount ?? 20
      this.subscriptionOffers = d.subscription_offers || []
      this.tools = d.tools || []
      this.styles = d.styles || []
      this.features = { songs: false, ...d.features }
      this.musicPrices = d.music_prices || {}
      this.payments = { card: false, stars: false, ...d.payments }
      this.limits = { upload_mb: 10, ...d.limits }
      if (!this.improving) this.improvementQuote = d.prompt_improvement
      this.setFeedback(d.feedback)
      this.supportUrl = d.support_url || null
      this.bonus = d.bonus
      theme.apply(d.theme)
      this.recent = d.recent
      this.botUsername = d.bot_username || ''
      if (this.packIndex >= this.packs.length) this.packIndex = Math.max(0, Math.min(1, this.packs.length - 1))
      // the recommended video model that the plan allows is the default one
      if (!this.models.video.some((m) => m.id === this.modelSel.video)) {
        const open = this.models.video.filter((m) => !this.isLocked(m))
        this.modelSel.video = (open.find((m) => m.badge === 'Советуем') || open[0] || this.models.video[0])?.id || null
      }
    },
    /** After a change in the admin panel: the same data as on start, without the boot screen. */
    async reloadCatalog() {
      if (this.standalone) return
      try { this.applyBootstrap(await api.bootstrap()) } catch { /* the next start picks it up */ }
    },
    setUser(u) { if (u) this.user = u },
    async refreshUser() {
      try { this.setUser(await api.me()) } catch { /* keep the old value */ }
    },

    // ---------- navigation ----------
    show(id, push = true) {
      if (push) this.stack.push(id)
      if (ROOT.includes(id)) { this.tab = id; this.stack = [id] }
      this.transition = ROOT.includes(id) && ROOT.includes(this.stack[0]) && !push ? 'in-fade' : push ? 'in-push' : 'in-pop'
    },
    goTab(id) { this.tab = id; this.stack = [id]; this.transition = 'in-fade'; tg.haptic('selection') },
    push(id) { this.stack.push(id); this.transition = 'in-push'; tg.haptic('light') },
    back() {
      if (this.mediaPreview) return this.closeMediaPreview()
      if (this.sheet) return this.closeSheet()
      if (this.stack.length > 1) {
        this.stack.pop()
        this.transition = 'in-pop'
        if (this.current === 'create') this.stopPolling()
      }
    },

    // ---------- sheets & toast ----------
    openSheet(name, props = {}) { this.sheet = { name, props } },
    closeSheet() { this.sheet = null },
    openMediaPreview(media) {
      tg.haptic('selection')
      this.mediaPreview = media
    },
    closeMediaPreview() { this.mediaPreview = null },
    toastError(text) { this.toastState = { id: Date.now() + Math.random(), text, error: true } },
    toast(text, sticker = null) { this.toastState = { id: Date.now() + Math.random(), text, sticker } },
    kick(v) { this.plasma.target = Math.min(1.25, Math.max(this.plasma.target, v)) },

    // ---------- composer ----------
    setMode(m) {
      this.mode = m
      tg.haptic('selection')
    },
    addReferences(files) {
      if (!files.length) return
      if (files.length + this.refFiles.length > this.referenceLimit) {
        this.toastError(`Для этой модели можно выбрать до ${this.referenceLimit} фото`)
        return
      }
      for (const file of files) {
        const error = checkImage(file, this.limits.upload_mb)
        if (error) return this.toast(error, 'cry')
      }
      this.refFiles.push(...files)
      tg.haptic('light')
    },
    openMusicComposer() {
      const inStudio = this.current === 'home' && this.mode === 'song'
      if (this.songsOff) return this.toast('Студия песен недоступна')
      if (!inStudio) {
        this.goTab('home')
        this.setMode('song')
      }
      this.musicFocus = null
      this.musicComposeRequest = { submit: inStudio && !!this.musicComposer?.ready }
    },
    cycleSongDuration() {
      const steps = [30, 60, 120]
      this.songDuration = steps[(steps.indexOf(this.songDuration) + 1) % steps.length]
      tg.haptic('selection')
    },
    async selectModel(kind, m) {
      if (this.isLocked(m)) {
        tg.haptic('warning')
        this.closeSheet()
        setTimeout(() => this.push('plans'), 200)
        return
      }
      if (m.bot_model && ['image', 'video'].includes(kind)) {
        try { await api.selectModel(kind, m.id) } catch (error) { this.handleActionError(error); return }
      }
      this.modelSel[kind] = m.id
      tg.haptic('selection')
      setTimeout(() => this.closeSheet(), 180)
    },
    async refreshImprovementQuote() {
      if (this.improving) return
      try {
        const { quote } = await api.improvementQuote()
        if (!this.improving) this.improvementQuote = quote
      } catch { /* the next improvement refreshes the quote */ }
    },
    setFeedback(offer) {
      if (!offer || offer.round < this.feedback?.round) return
      this.feedback = {
        ...offer,
        submitted: offer.submitted || (offer.round === this.feedback?.round && this.feedback.submitted),
      }
    },
    async refreshFeedback() {
      try { this.setFeedback((await api.feedback()).feedback) } catch { /* use the current offer */ }
    },
    openFeedback() {
      this.openSheet('feedback')
      this.refreshFeedback()
    },
    async improvePrompt() {
      const original = this.prompt
      const p = original.trim()
      if (p.length < 2) return this.toastError('Сначала пара слов')
      if (this.improving) return
      const mode = this.mode
      this.improving = true
      try {
        const quote = this.improvementQuote
        const cost = quote?.free_remaining === 0 ? quote.price : 0
        const r = await api.improvePrompt(p, mode === 'video' ? 'video' : 'image', cost)
        this.improvementQuote = r.quote
        this.setUser(r.user)
        if (this.prompt !== original || this.mode !== mode) return
        if (r.prompt === p) return this.toast('Модель оставила промпт без изменений')
        this.prompt = r.prompt
        this.kick(1)
        tg.haptic('light')
        this.toast('Промпт улучшен', 'magic')
      } catch (e) {
        if (e.body?.quote) this.improvementQuote = e.body.quote
        if (e.body?.user) this.setUser(e.body.user)
        if (['improve_unavailable', 'improve_price_changed'].includes(e.code)) this.toast(e.message)
        else this.handleActionError(e)
      } finally {
        this.improving = false
      }
    },
    useTemplate(text) {
      this.prompt = text
      this.mode = 'image'
      this.kick(0.9)
      tg.haptic('light')
    },

    // ---------- generation ----------
    modelForSet(photoset, selection) {
      const models = this.models[photoset.kind || 'image']
      if (photoset.model_id != null) return models.find(m => m.catalog_id === photoset.model_id)
      return models.find(m => m.id === (selection || this.modelSel[photoset.kind || 'image'])) || models[0]
    },
    priceForSet(photoset, model, duration) {
      if (photoset.price != null) return photoset.price
      const length = model?.durations?.find(d => d.seconds === (duration ?? model.default_seconds))
      return length?.price ?? model?.durations?.[0]?.price ?? Math.ceil(Object.values(model?.quality_rates || {})[0] ?? model?.price ?? 0)
    },
    async start(extra = {}) {
      const photoset = extra.photoset || null
      if (!photoset && (this.improving || (['image', 'video'].includes(this.mode) && !this.prompt.trim()))) return
      if (!photoset && this.missingRefs) return this.toast(this.missingRefs)
      if (!photoset && ['image', 'video'].includes(this.mode) && this.overLimit) {
        return this.toast('Уберите лишние вложения для выбранной модели')
      }
      const kind = photoset?.kind || (this.mode === 'video' ? 'video' : this.mode === 'song' ? 'song' : 'image')
      if (kind === 'song' && this.songsOff) return this.toast('Песни скоро появятся', 'hourglass')
      const model = photoset ? this.modelForSet(photoset, extra.model) : this.model
      if (!model?.id) return this.toast('Нет доступных моделей')
      if (this.isLocked(model)) { this.toast('Модель доступна по подписке'); return this.push('plans') }
      const cost = photoset ? this.priceForSet(photoset, model, extra.duration) : this.cost
      if (this.balance < cost) { tg.haptic('warning'); return this.openSheet('need', { lack: cost - this.balance }) }
      if (this.busy) return
      this.busy = true
      let submission = null
      if (photoset) {
        this.stopPolling()
        const ar = FORMATS.find((f) => f.ratio === (extra.format || model.formats?.[0]))?.ar ?? 1
        this.showGeneration({ ids: [], items: [{ id: 'upload', status: 'submitting', kind }], pending: true,
          done: false, failed: false, cost, startedAt: Date.now(), kind, ar, photoset: true })
        submission = this.gen
      }
      try {
        const body = photoset
          ? { kind, model: model.id, photoset_id: photoset.id, prompt: extra.prompt || '', duration: extra.duration, format: extra.format }
          : {
            kind, model: this.model.id, prompt: this.prompt.trim(), format: kind === 'song' ? undefined : this.format.ratio,
            duration: kind === 'video' ? this.durationOpt?.seconds : kind === 'song' ? this.songDuration : undefined,
            video_references: kind === 'video' ? this.videoReferences : undefined,
            quality: ['image', 'video'].includes(kind) ? this.quality : undefined,
            count: kind === 'image' ? this.count : undefined,
            style: kind === 'image' && this.style !== 'any' ? this.style : undefined,
            negative: this.negative.trim() || undefined,
          }
        const file = photoset ? extra.file : ['image', 'video'].includes(kind) ? this.refFiles : null
        const r = await api.createGeneration(body, file)
        if (submission) {
          this.setUser(r.user)
          if (this.gen !== submission) return
          Object.assign(submission, { pending: false, ids: r.data.map((g) => g.id), items: r.data,
            cost: r.data.reduce((sum, g) => sum + g.cost, 0) })
          tg.haptic('medium')
          this.pollGeneration()
        } else {
          this.refFiles = []
          if (kind === 'video') this.videoReferences = []
          this.beginGeneration(r, kind)
        }
      } catch (e) {
        if (submission && this.gen === submission) {
          if (this.current === 'create') {
            this.back()
            this.openSheet('psetUpload', { id: photoset.id, draft: extra.draft })
          }
          this.stopPolling()
          this.gen = null
        }
        this.handleActionError(e)
      } finally {
        this.busy = false
      }
    },
    beginGeneration(r, kind) {
      this.setUser(r.user)
      tg.haptic('medium')
      this.showGeneration({
        ids: r.data.map((g) => g.id), items: r.data, done: false, failed: false, filtered: false,
        cost: r.data.reduce((a, g) => a + g.cost, 0), startedAt: Date.now(), kind, ar: kind === 'song' ? 1.6 : this.format.ar, photoset: false,
      })
      this.pollGeneration()
    },
    showGeneration(gen) {
      this.gen = gen
      if (this.current !== 'create') this.stack = [...this.stack, 'create']
      this.transition = 'in-push'
      this.plasma.target = 1.25; this.plasma.speed = 2.2
    },
    openResult(g) {
      if (g.kind === 'song' && !this.songsOff) {
        this.musicFocus = g.id
        this.mode = 'song'
        if (this.current !== 'home') this.goTab('home')
        return
      }
      const final = ['done', 'failed', 'cancelled'].includes(g.status)
      this.gen = {
        ids: [g.id], items: [g], done: final, failed: g.status !== 'done' && final, filtered: false,
        cost: g.cost, startedAt: Date.now(), kind: g.kind, ar: 1, photoset: !!g.photoset_id,
      }
      this.push('create')
      if (!final) this.pollGeneration()
    },
    async startTool(tool, file, sourceId = null, extra = {}) {
      const info = this.tools.find((t) => t.id === tool)
      if (!info || this.busy) return
      if (this.balance < info.cost) return this.openSheet('need', { lack: info.cost - this.balance })
      this.busy = true
      try {
        const body = { kind: 'tool', tool, source_generation_id: file ? null : sourceId, prompt: extra.prompt || undefined, option: extra.option || undefined }
        this.beginGeneration(await api.createGeneration(body, file), 'tool')
      } catch (e) {
        this.handleActionError(e)
      } finally {
        this.busy = false
      }
    },
    pollGeneration() {
      this.stopPolling()
      const tick = async () => {
        const gen = this.gen
        if (!gen || gen.pending || gen.done) return
        try {
          const rs = await Promise.all(gen.ids.map((id) => api.generation(id)))
          if (this.gen !== gen) return
          gen.items = rs.map((r) => r.data)
          this.setUser(rs[rs.length - 1].user)
          if (gen.items.every((g) => ['done', 'failed', 'cancelled'].includes(g.status))) return this.finishGeneration()
        } catch (e) {
          if (e instanceof ApiError && e.status === 401) return
        }
        // video takes minutes: no need to ask every second
        if (this.gen !== gen) return
        this._poll = setTimeout(tick, gen.kind === 'video' || Date.now() - gen.startedAt > 60_000 ? 4000 : 1800)
      }
      this._poll = setTimeout(tick, 1200)
    },
    stopPolling() {
      clearTimeout(this._poll)
      this.plasma.target = 0.35; this.plasma.speed = 1
    },
    finishGeneration() {
      const gen = this.gen
      this.stopPolling()
      const ok = gen.items.filter((g) => g.status === 'done')
      gen.done = true
      gen.failed = ok.length === 0
      gen.filtered = gen.items.some((g) => g.error === 'content_filtered')
      if (gen.failed) {
        tg.haptic('error')
        if (gen.filtered && this.current === 'create') { this.back(); this.openSheet('filter') }
        else if (gen.items.some((g) => g.error === 'unavailable')) this.toast('Модель сейчас недоступна, токены вернулись', 'cry')
        else this.toast('Не получилось, токены вернулись', 'cry')
      } else {
        tg.haptic('success')
        this.toast('Готово, отправили в чат', 'party')
        this.refreshRecent()
      }
    },
    async refreshRecent() {
      try { this.recent = (await api.generations()).data.slice(0, 10) } catch { /* ignore */ }
    },
    async cancelGeneration() {
      const gen = this.gen
      if (!gen || gen.pending || gen.done) return
      let cancelled = 0
      for (const id of gen.ids) {
        try { const r = await api.cancelGeneration(id); if (r.cancelled) cancelled++; this.setUser(r.user) } catch { /* ignore */ }
      }
      if (cancelled === gen.ids.length) {
        this.stopPolling()
        this.gen = null
        this.stack = ['home']; this.tab = 'home'
        tg.haptic('warning')
        this.toast('Отменено, токены вернулись')
      } else {
        this.toast('Уже в работе, результат придёт в чат')
      }
    },
    minimize() {
      this.stack = ['home']; this.tab = 'home'
      this.toast('Пришлём результат в чат')
      if (tg.isTelegram) setTimeout(() => tg.close(), 400)
    },
    async toggleFavorite(g) {
      const next = !g.is_favorite
      g.is_favorite = next
      try { await api.updateGeneration(g.id, { is_favorite: next }) } catch { g.is_favorite = !next }
      this.toast(next ? 'В избранном' : 'Убрано из избранного', next ? 'heart' : null)
    },
    async rate(g, value) {
      g.rating = value
      try { await api.updateGeneration(g.id, { rating: value }) } catch { /* ignore */ }
      this.toast(value === 1 ? 'Спасибо за оценку' : 'Спасибо, учтём', value === 1 ? 'starstruck' : null)
    },

    handleActionError(e) {
      if (e instanceof ApiError) {
        if (e.code === 'music_balance') return this.toast(e.message, 'cry')
        if (e.code === 'insufficient_balance') { tg.haptic('warning'); return this.openSheet('need', { lack: e.body.required - e.body.balance }) }
        if (e.code === 'model_locked') { this.push('plans'); return this.toast('Нужна подписка') }
        if (e.code === 'coming_soon') return this.toast('Песни скоро появятся', 'hourglass')
        if (e.code === 'too_many_active') return this.toast('Дождитесь текущих генераций', 'hourglass')
        if (['subscription_offer_changed', 'token_offer_changed'].includes(e.code)) {
          this.reloadCatalog()
          return this.toast('Предложение изменилось. Проверьте цену и срок.')
        }
        if (e.code === 'payment_error') return this.toast('Не удалось создать платёж', 'cry')
        if (e.status === 413) return this.toast(`Фото больше ${this.limits.upload_mb} МБ`, 'cry')
        if (e.status === 422) return this.toast(Object.values(e.body.errors || {}).flat()[0] || 'Проверьте запрос')
        if (e.code === 'network') return this.toast('Нет соединения', 'cry')
        if (e.status === 429) return this.toast('Слишком часто, подождите немного')
      }
      this.toast('Что-то пошло не так, попробуйте ещё раз', 'cry')
    },

    // ---------- history ----------
    async loadHistory() {
      try {
        const r = await api.transactions()
        this.history = { items: r.data, loaded: true }
      } catch { this.history = { items: [], loaded: true, error: true } }
    },

    // ---------- billing ----------
    async pay(kind, usePromo = true) {
      if (this.busy) return
      if (kind === 'plan' && !this.subscriptionOffer) return
      if (kind === 'topup' && !this.pack.id) return
      const method = this.method
      if (!method) return this.toast('Оплата временно недоступна', 'cry')
      if (method === 'stars' && !tg.canInvoice) return this.toast('Оплата звёздами работает в Telegram')
      const offer = kind === 'topup' ? this.pack : this.subscriptionOffer
      const promo = usePromo && this.appliedPromo(kind, offer)
      const payable = promo || this.checkoutOffer(kind, offer)
      const extra = { expected_payable: method === 'stars' ? payable.stars : payable.price }
      if (promo) extra.promo = promo.code
      if (kind === 'plan') extra.auto_renew = method === 'card' && this.payments.auto_renewal && this.autoRenewOffer === offer.id
      this.busy = true
      try {
        const r = kind === 'topup' ? await api.topup(offer, method, extra) : await api.buyPlan(offer, method, extra)
        this.payment = { id: r.data.id, purpose: r.data.purpose, tokens: r.data.tokens, plan: r.data.plan, startedAt: Date.now() }
        if (r.data.status === 'succeeded') {
          this.paymentSucceeded(await api.payment(r.data.id))
          return
        }
        if (!r.data.confirmation_url) {
          this.watchPayment(600)
          return
        }
        if (method === 'stars') {
          this.busy = false
          const status = await tg.openInvoice(r.data.confirmation_url)
          if (status === 'paid' || status === 'pending') this.watchPayment(600)
          else { this.payment = null; this.toast(status === 'cancelled' ? 'Оплата отменена' : 'Оплата не прошла', 'cry') }
        } else {
          tg.openLink(r.data.confirmation_url)
          this.toast('Откроется страница оплаты')
          this.watchPayment()
        }
      } catch (e) {
        const changed = e.body?.errors?.expected_payable?.[0] || e.body?.errors?.promo?.[0]
        if (changed) {
          this.promo[kind] = null
          await this.reloadCatalog()
          this.toast(changed)
        } else this.handleActionError(e)
      } finally {
        this.busy = false
      }
    },
    /** Polls the pending payment; the webhook usually lands first and the poll just confirms it. */
    watchPayment(first = 2500) {
      clearTimeout(this._payPoll)
      const p = this.payment
      if (!p) return
      const tick = async () => {
        if (!this.payment || this.payment.id !== p.id) return
        try {
          const r = await api.payment(p.id)
          if (r.data.status === 'succeeded') return this.paymentSucceeded(r)
          if (['canceled', 'failed', 'expired'].includes(r.data.status)) { this.payment = null; return this.toast('Платёж не прошёл', 'cry') }
        } catch { /* keep trying */ }
        if (Date.now() - p.startedAt < 15 * 60_000) this._payPoll = setTimeout(tick, 4000)
        else this.payment = null
      }
      this._payPoll = setTimeout(tick, first)
    },
    paymentSucceeded(r) {
      const p = this.payment
      this.payment = null
      this.promo[p.purpose] = null
      this.autoRenewOffer = null
      this.setUser(r.user)
      tg.haptic('success')
      confetti()
      this.toast(p.purpose === 'plan' ? `Подписка ${this.planName} активна` : `Начислено ${tok(p.tokens)}`, 'party')
      if (['topup', 'plans'].includes(this.current)) setTimeout(() => ['topup', 'plans'].includes(this.current) && this.back(), 900)
    },
    resumePayment() { if (this.payment) this.watchPayment() },

    // ---------- misc ----------
    inviteLink() {
      // built by the server: https://t.me/<bot>?start=friend_<id>
      return this.user?.invite_link || ''
    },
    invite() {
      const link = this.inviteLink()
      if (!link) return this.toast('Ссылка появится после запуска бота')
      tg.share(link, 'Заходи в NeuroGPT: картинки и видео от нейросетей. Нам обоим подарят токены.')
    },
    async copyInvite() {
      const link = this.inviteLink()
      if (!link) return this.toast('Ссылка появится после запуска бота')
      const ok = await tg.copy(link)
      this.toast(ok ? 'Ссылка скопирована' : 'Не удалось скопировать', ok ? null : 'cry')
    },
  },
})

export { FORMATS, plural }
