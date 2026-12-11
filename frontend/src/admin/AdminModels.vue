<template>
  <section class="adm-sec">
    <div class="adm-bar">
      <div class="filters grow" v-drag-scroll>
        <button v-for="(n, k) in kinds" :key="k" type="button" class="chip" :aria-pressed="String(kind === k)" @click="kind = k; edit = null">{{ n }}</button>
      </div>
      <button type="button" class="adm-btn sm" @click="add">Добавить модель</button>
    </div>
    <p class="adm-note">{{ notes[kind] }}</p>
    <div v-if="loading" class="spinner-row">Загружаем…</div>
    <div v-else-if="failed" class="empty pad"><h3>Не получилось загрузить</h3><button type="button" class="pill-btn" @click="load">Повторить</button></div>
    <div v-else>
      <div v-for="m in list" :key="m.id || 'new'" :class="['adm-item', 'glass', m.is_active ? '' : 'off']">
        <button type="button" class="row" :aria-expanded="String(edit === m)" @click="toggle(m)">
          <span class="sq"><svg class="ic-s" aria-hidden="true"><use :href="'#i-' + icons[m.kind]" /></svg></span>
          <span class="t"><b>{{ m.name || 'Новая модель' }}<span v-if="m.badge" class="badge">{{ m.badge }}</span></b><span>{{ m.slug }}{{ m.provider_model ? ' · ' + m.provider_model : '' }}</span></span>
          <span class="end"><span v-if="!m.is_active" class="adm-pill bad">выкл</span><span v-if="m.min_plan !== 'free'" class="adm-pill hot">{{ plans[m.min_plan] }}</span>{{ m.price }} ток.</span>
        </button>
        <form v-if="edit === m" class="adm-edit" data-admin-search-context="model" @submit.prevent="save">
          <div class="adm-grid">
            <label v-if="!m.id" class="adm-f" data-admin-search-context="model-new">Id (латиницей)<input v-model.trim="f.slug" required pattern="[a-z0-9_-]+" maxlength="32" placeholder="my-model"></label>
            <label class="adm-f">Название<input v-model.trim="f.name" required maxlength="64"></label>
            <label class="adm-f">Базовая цена модели<input v-model.number="f.price" type="number" min="0" required></label>
            <label class="adm-f">Доступ<select v-model="f.min_plan"><option v-for="(n, k) in plans" :key="k" :value="k">{{ n }}</option></select></label>
            <label class="adm-f">Плашка<input v-model.trim="f.badge" maxlength="32" placeholder="Советуем"></label>
            <label class="adm-f">Порядок<input v-model.number="f.sort" type="number" min="0"></label>
            <label class="adm-f full">Подсказка под названием<input v-model.trim="f.hint" maxlength="255"></label>
            <label class="adm-check"><input v-model="f.is_active" type="checkbox">Показывать в приложении</label>
            <label class="adm-check"><input v-model="f.is_fast" type="checkbox">Значок «быстрая»</label>
          </div>
          <div class="adm-sub">
            <span class="ctl-label">Провайдер</span>
            <div class="adm-grid">
              <label class="adm-f">Через что работает<select v-model="f.driver"><option v-for="d in drivers" :key="d" :value="d">{{ driverNames[d] || d }}</option></select></label>
              <label class="adm-f">Модель у провайдера<input v-model.trim="f.provider_model" maxlength="255" placeholder="gpt-image-1"></label>
            </div>
          </div>
          <div v-if="['image', 'video'].includes(m.kind)" class="adm-sub quality-editor" data-admin-search-context="model-video">
            <strong>Качество</strong>
            <small>Первый вариант выбран по умолчанию. Укажите коды, которые принимает провайдер.</small>
            <datalist id="quality-codes">
              <option v-for="code in suggestions" :key="code" :value="code">{{ qualityLabel(code) }}</option>
            </datalist>
            <div v-for="(row, i) in f.rates" :key="i" class="adm-line rate-row">
              <label class="adm-f">Код качества
                <input v-model.trim="row.key" list="quality-codes" required maxlength="32" pattern="(?![0-9]+$)[a-zA-Z0-9][a-zA-Z0-9._\-]*" :placeholder="m.kind === 'video' ? '720p' : 'high'">
              </label>
              <label class="adm-f">{{ m.kind === 'video' ? 'Ток./сек.' : 'Ток./фото' }}
                <input v-model.number="row.price" type="number" min="0" max="1000000" step="0.01" :required="row.key !== row.original" :placeholder="String(row.suggested ?? '')">
              </label>
              <button type="button" class="x" :disabled="f.rates.length === 1" :aria-label="'Убрать качество ' + row.key" @click="f.rates.splice(i, 1)"><svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg></button>
              <small v-if="row.key && qualityLabel(row.key) !== row.key">{{ qualityLabel(row.key) }}</small>
            </div>
            <button type="button" class="adm-btn soft sm" :disabled="f.rates.length >= 12" @click="f.rates.push({key:'', price:''})">Добавить качество</button>
            <small v-if="duplicate" role="alert">Коды качества должны отличаться.</small>
          </div>
          <div v-if="m.kind === 'video'" class="adm-sub">
            <label class="adm-check"><input v-model="f.video" type="checkbox" :disabled="!videoSupported">Разрешить один видеореференс</label>
            <small v-if="!videoSupported">Доступно для Seedance с параметром family = seedance (Kie или тестовый режим).</small>
            <span class="ctl-label">Форматы кадра</span>
            <div class="adm-bar"><label v-for="r in ratios" :key="r" class="adm-check"><input v-model="f.formats" type="checkbox" :value="r">{{ r }}</label></div>
          </div>
          <div class="adm-sub">
            <span class="ctl-label">Параметры запроса к провайдеру</span>
            <div v-for="(o, i) in f.extra" :key="i" class="adm-line">
              <label class="adm-f">Параметр<input v-model.trim="o.key" pattern="[a-z_]+" maxlength="32" placeholder="resolution"></label>
              <label class="adm-f">Значение<input v-model.trim="o.value" maxlength="120" placeholder="720p"></label>
              <button type="button" class="x" aria-label="Убрать параметр" @click="f.extra.splice(i, 1)"><svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg></button>
            </div>
            <button type="button" class="adm-btn soft sm" style="justify-self:start" @click="f.extra.push({ key: '', value: '' })">Добавить параметр</button>
          </div>
          <div class="adm-actions">
            <button type="submit" class="adm-btn" :disabled="busy || duplicate">Сохранить</button>
            <button type="button" class="adm-btn soft" @click="cancel">Отмена</button>
            <button v-if="m.id" type="button" class="adm-btn danger" :disabled="busy" @click="remove(m)">{{ confirming ? 'Точно удалить?' : 'Удалить' }}</button>
          </div>
        </form>
      </div>
      <div v-if="!list.length" class="empty pad"><h3>Моделей пока нет</h3></div>
    </div>
  </section>
</template>

<script>
import { qualityLabel } from '../services/format'
import { adminApi } from '../services/api'
import { section, DRIVERS, toPairs, fromPairs } from './shared'

export default {
  name: 'AdminModels',
  mixins: [section],
  props: { searchContext: { type: String, default: '' } },
  data: () => ({
    kinds: { image: 'Картинки', video: 'Видео', text: 'Текст', song: 'Песни' },
    icons: { image: 'image', video: 'video', text: 'text', song: 'music' },
    notes: {
      image: 'Первая модель в списке работает как «Авто». Цена списывается за каждую картинку.',
      video: 'Цена запуска зависит от качества и длительности ролика.',
      text: 'Модели чата в боте. Цена списывается за ответ.',
      song: 'Цена за один запрос Suno со всеми вариантами. Вкладка «Песня» включается в разделе «Настройки».',
    },
    plans: { free: 'Всем', sub: 'Любая подписка' }, driverNames: DRIVERS, drivers: [], ratios: ['16:9', '9:16', '1:1'],
    kind: 'image', models: [], edit: null, f: {}, confirming: false,
  }),
  computed: {
    list() { return this.models.filter((m) => m.kind === this.kind) },
    videoSupported() { return ['kie', 'fake'].includes(this.f.driver) && fromPairs(this.f.extra).family === 'seedance' },
    suggestions() {
      if (this.kind === 'image') return this.f.driver === 'kie' ? ['medium', 'high'] : ['low', 'medium', 'high']
      const family = fromPairs(this.f.extra).family
      if (family === 'kling') return ['std', 'pro', '4K']
      if (family === 'seedance') return ['480p', '720p']
      return ['720p', '1080p', '4k']
    },
    duplicate() { return new Set(this.f.rates.map(r => r.key)).size !== this.f.rates.length },
  },
  async mounted() {
    if (['video-tab', 'model-video'].includes(this.searchContext)) this.kind = 'video'
    await this.load()
    if (this.failed || !this.searchContext.startsWith('model')) return
    if (this.searchContext === 'model-new' || !this.list.length) this.add()
    else this.toggle(this.list[0])
  },
  methods: {
    qualityLabel,
    load() { return this.fetch(async () => { const r = await adminApi.list('models'); this.models = r.data; this.drivers = r.drivers }) },
    toggle(m) {
      if (this.edit === m) return this.cancel()
      this.cancel()
      this.edit = m
      this.confirming = false
      this.f = {
        slug: m.slug, name: m.name, hint: m.hint || '', price: m.price, badge: m.badge || '', min_plan: m.min_plan, sort: m.sort,
        is_active: m.is_active, is_fast: m.is_fast, driver: m.driver, provider_model: m.provider_model || '',
        video: !!m.options.video_reference,
        rates: Object.entries(m.quality_rates || {}).map(([key, suggested]) => ({
          key, original: key, suggested, price: m.options.quality_rates?.[key] ?? '',
        })),
        formats: [...(m.options.formats || [])],
        extra: toPairs(m.options, ['durations', 'formats', 'quality_rates', 'quality_levels', 'video_reference']),
      }
    },
    add() {
      this.cancel()
      const fresh = { id: null, kind: this.kind, slug: '', name: '', hint: '', price: 10, badge: '', min_plan: 'free', sort: this.list.length, is_active: true, is_fast: false, driver: this.list[0]?.driver || this.drivers[0], provider_model: this.list[0]?.provider_model || '', options: this.kind === 'video' ? { durations: { 5: 1 }, formats: ['16:9', '9:16'] } : {} }
      this.toggle(fresh)
      this.models.push(fresh)
    },
    cancel() {
      this.models = this.models.filter((m) => m.id)
      this.edit = null
    },
    async save() {
      const m = this.edit, f = this.f
      const options = fromPairs(f.extra)
      if (m.kind === 'video') {
        if (m.options.durations) options.durations = m.options.durations
        options.formats = f.formats
        options.video_reference = this.videoSupported && f.video
      }
      const keys = f.rates.map(r => r.key)
      if (keys.length && (m.options.quality_levels || JSON.stringify(keys) !== JSON.stringify(Object.keys(m.quality_rates || {})))) {
        options.quality_levels = keys
      }
      const rates = Object.fromEntries(f.rates.filter(r => r.price !== '').map(r => [r.key, r.price]))
      if (Object.keys(rates).length) options.quality_rates = rates
      const body = { name: f.name, hint: f.hint || null, price: f.price, badge: f.badge || null, min_plan: f.min_plan, sort: f.sort || 0, is_active: f.is_active, is_fast: f.is_fast, driver: f.driver, provider_model: f.provider_model || null, options }
      await this.run(async () => {
        const r = m.id ? await adminApi.update('models', m.id, body) : await adminApi.create('models', { ...body, kind: m.kind, slug: f.slug })
        this.models = this.models.filter((x) => x.id && x.id !== r.data.id).concat(r.data).sort((a, b) => a.sort - b.sort || a.id - b.id)
        this.edit = null
        this.app.reloadCatalog()
      }, 'Модель сохранена')
    },
    async remove(m) {
      if (!this.confirming) { this.confirming = true; return }
      await this.run(async () => { await adminApi.remove('models', m.id); this.models = this.models.filter((x) => x !== m); this.edit = null; this.app.reloadCatalog() }, 'Модель удалена')
    },
  },
}
</script>

<style scoped>
.quality-editor { --color-surface:#FFFFFF; --color-ink:#151515; --color-rule:#bebebe; --color-accent:#002FA7; background:#F7F7F8; color:#151515; font-family:"Helvetica Neue",Arial,sans-serif; color-scheme:light; min-width:0; grid-template-columns:minmax(0,1fr); }
.quality-editor small,.quality-editor .adm-f { color:#454545; }
.quality-editor .rate-row { grid-template-columns:minmax(0,1.3fr) minmax(0,1fr) 36px; border-top:1px solid #d6d6d6; padding-top:8px; }
.rate-row .adm-f input { background:#FFFFFF; color:#151515; border:1px solid #bebebe; padding:8px; }
.rate-row input::placeholder { color:#646464; opacity:1; }
.rate-row input:focus-visible { outline:2px solid #002FA7; }
.rate-row .x { width:36px; color:#002FA7; }
.rate-row .x:disabled { opacity:.3; }
.rate-row small { grid-column:1/-1; overflow-wrap:anywhere; }
.quality-editor .adm-btn { background:#002FA7; color:#FFFFFF; justify-self:start; }
</style>
