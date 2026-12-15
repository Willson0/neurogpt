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
          <div v-if="['image', 'video'].includes(m.kind)" class="adm-sub limits">
            <span class="ctl-label">Вложения к запросу</span>
            <div class="limit-grid">
              <div v-for="item in limits" :key="item.key" class="limit">
                <label :for="item.key">{{ item.label }}</label>
                <div class="stepper">
                  <button type="button" :disabled="!f[item.key]" :aria-label="'Уменьшить — ' + item.label" @click="f[item.key]--">
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h12"/></svg>
                  </button>
                  <input :id="item.key" v-model.number="f[item.key]" type="number" inputmode="numeric" min="0" step="1" required>
                  <button type="button" :aria-label="'Увеличить — ' + item.label" @click="f[item.key]++">
                    <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 10h12M10 4v12"/></svg>
                  </button>
                </div>
              </div>
            </div>
            <p v-if="invalidLimits" class="err-text" role="alert">Минимум не может превышать максимум.</p>
            <p v-else class="adm-note">Минимум 0 — вложение по желанию. Максимум 0 отключает загрузку.</p>
          </div>
          <div v-if="['image', 'video'].includes(m.kind)" class="adm-sub quality-editor" data-admin-search-context="model-video">
            <span v-if="kind === 'image'" class="ctl-label" data-admin-search-context="model">Разрешение фото</span>
            <span v-else class="ctl-label">Качество</span>
            <p v-if="kind === 'image'" class="adm-note">Отметьте разрешение по умолчанию. Размер указан по длинной стороне.</p>
            <p v-else class="adm-note">Отметьте вариант по умолчанию. Для каждого укажите код провайдера и цену.</p>
            <datalist v-if="kind === 'video'" id="quality-codes">
              <option v-for="code in suggestions" :key="code" :value="code">{{ qualityLabel(code) }}</option>
            </datalist>
            <div v-if="f.rates.length" class="rate-head adm-note" aria-hidden="true">
              <span>{{ kind === 'image' ? 'Размер' : 'Код' }}</span><span>{{ unit }}</span>
            </div>
            <div v-for="(row, i) in f.rates" :key="i" class="rate-row">
              <label class="default-choice">
                <input v-model="f.preferred" type="radio" name="default-quality" :value="i" :aria-label="'По умолчанию — ' + (kind === 'image' ? resolutionLabel(row.key) : qualityLabel(row.key) || i + 1)">
              </label>
              <label class="adm-f">
                <select v-if="kind === 'image'" ref="codes" v-model="row.key" :aria-label="'Разрешение ' + (i + 1)" required>
                  <option v-for="(edge, key) in resolutions" :key="key" :value="key" :disabled="key !== row.key && f.rates.some(r => r.key === key)">{{ resolutionLabel(key) }}</option>
                </select>
                <input v-else ref="codes" v-model.trim="row.key" :aria-label="'Код качества ' + (i + 1)" list="quality-codes" required maxlength="32" pattern="(?![0-9]+$)[a-zA-Z0-9][a-zA-Z0-9._\-]*" placeholder="720p">
              </label>
              <label class="adm-f">
                <input v-model.number="row.price" :aria-label="unit + ' — ' + (row.key || i + 1)" type="number" inputmode="decimal" min="0" max="1000000" step="0.01" :required="row.key !== row.original" :placeholder="row.key === row.original ? String(row.suggested) : ''">
              </label>
              <button type="button" class="x" :disabled="f.rates.length === 1" :aria-label="kind === 'image' ? 'Убрать ' + resolutionLabel(row.key) : 'Убрать качество ' + (row.key || i + 1)" @click="removeRate(i)"><svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg></button>
              <small v-if="kind === 'image'" class="adm-note edge">{{ resolutions[row.key] }} пикс.</small>
            </div>
            <p v-if="duplicate" class="err-text" role="alert">Коды качества должны отличаться.</p>
            <button type="button" class="adm-btn soft sm add-rate" :disabled="kind === 'image' ? !nextResolution : f.rates.length >= 12" @click="addRate"><svg class="ic-s" aria-hidden="true"><use href="#i-add" /></svg>{{ kind === 'image' ? 'Добавить разрешение' : 'Добавить качество' }}</button>
          </div>
          <div v-if="m.kind === 'video'" class="adm-sub" data-admin-search-context="model-video">
            <label class="adm-f">Длительность видео, сек.
              <input v-model="f.seconds" required placeholder="4, 6, 8" aria-describedby="seconds-help">
            </label>
            <p id="seconds-help" class="adm-note">Укажите доступные значения через запятую. Цена рассчитывается за каждую секунду.</p>
            <p v-if="invalidSeconds" class="err-text" role="alert">Введите разные целые числа от 1 до 120.</p>
          </div>
          <div v-if="m.kind === 'video'" class="adm-sub">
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
            <button type="submit" class="adm-btn" :disabled="busy || duplicate || invalidLimits || invalidSeconds">Сохранить</button>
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
import { qualityLabel, resolutionLabel } from '../services/format'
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
    resolutions: {}, kind: 'image', models: [], edit: null, f: {}, confirming: false,
  }),
  computed: {
    list() { return this.models.filter((m) => m.kind === this.kind) },
    limits() {
      const fields = [{ key: 'minPhotos', label: 'Фото · минимум' }, { key: 'photos', label: 'Фото · максимум' }]
      if (this.kind === 'video') fields.push({ key: 'minVideos', label: 'Видео · минимум' }, { key: 'videos', label: 'Видео · максимум' })
      return fields
    },
    seconds() { return this.f.seconds.split(',').map(s => s.trim()) },
    invalidSeconds() {
      return this.kind === 'video' && (this.seconds.some(s => !/^[1-9]\d{0,2}$/.test(s) || Number(s) > 120) || new Set(this.seconds).size !== this.seconds.length)
    },
    invalidLimits() { return this.f.minPhotos > this.f.photos || this.f.minVideos > this.f.videos },
    unit() { return this.kind === 'video' ? 'Ток./сек.' : 'Ток./фото' },
    suggestions() {
      const family = fromPairs(this.f.extra).family
      if (family === 'kling') return ['std', 'pro', '4K']
      if (family === 'seedance') return ['480p', '720p']
      return ['720p', '1080p', '4k']
    },
    nextResolution() { return Object.keys(this.resolutions).find(key => !this.f.rates.some(r => r.key === key)) },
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
    qualityLabel, resolutionLabel,
    load() { return this.fetch(async () => { const r = await adminApi.list('models'); this.models = r.data; this.resolutions = r.resolutions; this.drivers = r.drivers }) },
    toggle(m) {
      if (this.edit === m) return this.cancel()
      this.cancel()
      this.edit = m
      this.confirming = false
      this.f = {
        slug: m.slug, name: m.name, hint: m.hint || '', price: m.price, badge: m.badge || '', min_plan: m.min_plan, sort: m.sort,
        is_active: m.is_active, is_fast: m.is_fast, driver: m.driver, provider_model: m.provider_model || '',
        photos: m.reference_limit ?? 1, videos: m.video_reference_limit ?? 0,
        minPhotos: m.options.reference_min ?? 0, minVideos: m.options.video_reference_min ?? 0,
        seconds: (m.video_seconds || [5]).join(', '),
        preferred: 0,
        rates: Object.entries(m.quality_rates || {}).map(([key, suggested]) => ({
          key, original: key, suggested, price: (m.image_prices || m.options.quality_rates)?.[key] ?? '',
        })),
        formats: [...(m.options.formats || [])],
        extra: toPairs(m.options, ['reference_min', 'video_reference_min', 'video_seconds', 'durations', 'formats', 'quality_rates', 'quality_levels', 'video_reference', 'reference_limit', 'video_reference_limit']),
      }
    },
    add() {
      this.cancel()
      const fresh = { id: null, quality_rates: this.kind === 'image' ? { fhd: 10, '2k': 15, '4k': 20 } : {}, kind: this.kind, slug: '', name: '', hint: '', price: 10, badge: '', min_plan: 'free', sort: this.list.length, is_active: true, is_fast: false, driver: this.list[0]?.driver || this.drivers[0], provider_model: this.list[0]?.provider_model || '', options: this.kind === 'video' ? { durations: { 5: 1 }, formats: ['16:9', '9:16'] } : {} }
      this.toggle(fresh)
      this.models.push(fresh)
    },
    cancel() {
      this.models = this.models.filter((m) => m.id)
      this.edit = null
    },
    async addRate() {
      this.f.rates.push({ key: this.kind === 'image' ? this.nextResolution : '', price: '' })
      await this.$nextTick()
      this.$refs.codes.at(-1)?.focus()
    },
    removeRate(index) {
      this.f.rates.splice(index, 1)
      if (this.f.preferred === index) this.f.preferred = 0
      else if (this.f.preferred > index) this.f.preferred--
    },
    async save() {
      const m = this.edit, f = this.f
      const options = fromPairs(f.extra)
      if (['image', 'video'].includes(m.kind)) {
        options.reference_min = f.minPhotos
        options.reference_limit = f.photos
      }
      if (m.kind === 'video') {
        options.video_seconds = this.seconds.map(Number)
        options.video_reference_min = f.minVideos
        options.video_reference_limit = f.videos
        if (m.options.durations) options.durations = m.options.durations
        options.formats = f.formats
      }
      const keys = f.rates.map(r => r.key)
      if (f.preferred) keys.unshift(...keys.splice(f.preferred, 1))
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
.quality-editor { min-width:0; grid-template-columns:minmax(0,1fr); }
.rate-head,.rate-row { display:grid; grid-template-columns:40px minmax(0,1.35fr) minmax(0,1fr) 40px; align-items:center; gap:var(--space-xs); }
.edge { grid-column:2; margin-top:-2px; padding-left:var(--space-xs); }
.rate-head span:first-child { grid-column:2; }
.rate-head { font-weight:600; }
.rate-row input::placeholder { color:var(--color-muted); opacity:1; }
.default-choice,.rate-row .x { display:grid; place-items:center; min-height:42px; cursor:pointer; }
.default-choice input { width:19px; height:19px; margin:0; accent-color:var(--color-accent); cursor:pointer; }
.rate-row .x { background:none; border:0; color:var(--color-muted); border-radius:var(--radius-pill); }
.rate-row .x:disabled { visibility:hidden; }
.rate-row .x:hover { background:var(--color-surface); color:var(--color-danger); }
.add-rate { justify-self:start; display:flex; gap:var(--space-2xs); align-items:center; min-height:40px; }
.limits { container-type:inline-size; }
.limit-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:var(--space-xs); }
.limit { padding:10px; border-radius:16px; background:var(--color-surface-2); }
.limit:only-child { grid-column:1/-1; display:flex; align-items:center; justify-content:space-between; gap:8px; }
.limit:only-child .stepper { margin:0; width:min(80%,260px); }
.limit label { font-size:13px; font-weight:600; }
.stepper { display:grid; grid-template-columns:42px minmax(0,1fr) 42px; margin-top:8px; align-items:center; }
.stepper button { height:42px; display:grid; place-items:center; border:0; color:inherit; border-radius:12px; background:var(--color-surface); cursor:pointer; }
.stepper button:last-child:enabled { color:var(--on-plasma); background:linear-gradient(125deg,var(--plasma-1,#3B82F6),var(--plasma-2,#A855F7),var(--plasma-3,#EC4899)); }
.stepper button:disabled { opacity:.38; cursor:default; }
.stepper svg { width:20px; stroke:currentColor; stroke-width:2; stroke-linecap:round; }
.stepper input { appearance:textfield; font:inherit; font-size:22px; font-weight:650; font-variant-numeric:tabular-nums; background:transparent; color:inherit; text-align:center; min-width:0; border:0; border-radius:10px; padding:0; height:42px; }
.stepper input::-webkit-inner-spin-button,.stepper input::-webkit-outer-spin-button { appearance:none; }
@container (max-width:330px) { .limit-grid { grid-template-columns:1fr; } .limit { display:grid; grid-template-columns:1fr minmax(126px,1fr); gap:6px; align-items:center; } .stepper { margin:0; } }
@media (max-width:420px) {
  .rate-row,.rate-head { grid-template-columns:32px minmax(0,1.2fr) minmax(0,1fr) 36px; gap:var(--space-2xs); margin-inline:-6px; }
  .rate-row .adm-f select { padding-inline:var(--space-2xs); }
  .rate-row .adm-f input[type],.rate-row .adm-f input[list] { padding-inline:var(--space-xs); }
}
</style>
