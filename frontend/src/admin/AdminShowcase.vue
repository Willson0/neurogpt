<template>
  <section class="adm-sec">
    <div class="adm-bar">
      <div class="filters grow"><button v-for="(n, k) in tabs" :key="k" type="button" class="chip" :aria-pressed="String(tab === k)" @click="cancel(); tab = k">{{ n }}</button></div>
      <button type="button" class="adm-btn sm" :disabled="loading || failed || busy" @click="add">{{ tab === 'photosets' ? 'Добавить пресет' : 'Добавить карточку' }}</button>
    </div>
    <p class="adm-note">{{ tab === 'photosets' ? 'Готовые идеи для фото пользователя. Промпт уходит модели вместе с фотографией. Картинка-пример показывает людям, что получится.' : 'Карточки новостей на главном экране.' }}</p>
    <div v-if="tab === 'photosets' && missing.length && !loading" class="adm-card glass">
      <div class="adm-bar">
        <p class="grow" style="font-size:var(--text-2)">{{ bulk.on ? `Создаём примеры: ${bulk.done} из ${bulk.total}` : `Без картинки-примера: ${missing.length}` }}</p>
        <button v-if="!bulk.on" type="button" class="adm-btn sm" :disabled="!!gen.id || busy" @click="pickExample(null)">Сгенерировать для всех</button>
        <button v-else type="button" class="adm-btn soft sm" :disabled="bulk.stop" @click="bulk.stop = true">Остановить</button>
      </div>
      <AdminExamplePicker v-if="picker && !picker.id" v-model="picker.model" :models="exampleModels"
                          @generate="launchExample" @cancel="picker = null" />
    </div>
    <div v-if="loading" class="spinner-row">Загружаем…</div>
    <div v-else-if="failed" class="empty pad"><h3>Не получилось загрузить</h3><button type="button" class="pill-btn" @click="load">Повторить</button></div>
    <div v-else>
      <div v-for="it in items[tab]" :key="it.id || 'new'" :class="['adm-item', 'glass', it.is_active ? '' : 'off']">
        <button type="button" class="row" :aria-expanded="String(edit === it)" @click="toggle(it)">
          <video v-if="videoExample(it)" class="adm-thumb" :src="it.cover_url" muted playsinline preload="metadata" />
          <img v-else-if="tab === 'photosets' && it.cover_url" class="adm-thumb" :src="it.cover_url" alt="">
          <span v-else-if="tab === 'news'" class="sq"><svg class="ic-s" aria-hidden="true"><use href="#i-story" /></svg></span>
          <span class="t"><b>{{ it.name || it.title || 'Новая запись' }}</b><span>{{ tab === 'photosets' ? it.description : it.subtitle }}</span></span>
          <span class="end"><span v-if="!it.is_active" class="adm-pill bad">выкл</span><span v-if="it.is_trending" class="adm-pill hot">тренд</span></span>
        </button>
        <form v-if="edit === it" class="adm-edit" @submit.prevent="save">
          <div v-if="tab === 'photosets'" class="adm-grid" data-admin-search-context="showcase-photos">
            <div class="full set-basics">
              <label class="adm-f">Тип<select v-model="f.kind" :disabled="!!it.id" @change="f.model_id = null"><option value="image">Фотосет</option><option value="video">Видеосет</option></select></label>
              <label class="adm-f set-name">Название<input v-model.trim="f.name" required maxlength="120"></label>
              <label class="adm-f">Порядок<input v-model.number="f.sort" type="number" min="0"></label>
            </div>
            <label class="adm-f">Категория<input v-model.trim="f.category" list="set-categories" maxlength="80" placeholder="Например, Праздник"></label>
            <datalist id="set-categories"><option v-for="name in new Set(items.photosets.map(p => p.category).filter(Boolean))" :key="name" :value="name" /></datalist>
            <label class="adm-f">Подкатегория<input v-model.trim="f.subcategory" :disabled="!f.category" list="set-subcategories" maxlength="80" placeholder="Например, Новый год"></label>
            <datalist id="set-subcategories"><option v-for="name in new Set(items.photosets.filter(p => p.category === f.category).map(p => p.subcategory).filter(Boolean))" :key="name" :value="name" /></datalist>
            <div class="full set-settings">
              <label class="adm-f">Модель пресета
                <select v-model="f.model_id">
                  <option :value="null">Модель пользователя</option>
                  <option v-if="f.model_id != null && !setModels.some(m => m.id === f.model_id)" :value="f.model_id">Сохранённая модель недоступна</option>
                  <option v-for="m in setModels" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
              </label>
              <label class="adm-f">Цена запуска в токенах<input v-model.number="f.price" type="number" min="0" max="1000000" placeholder="По тарифу модели"></label>
            </div>
            <label class="adm-f full">Описание для пользователя<textarea v-model.trim="f.description" maxlength="1000" rows="2" /></label>
            <label class="adm-f full">Промпт для модели<textarea v-model.trim="f.prompt" required maxlength="6000" rows="6" /></label>
            <div class="adm-f full">
              {{ f.kind === 'video' ? 'Видео-пример или обложка' : 'Картинка-пример' }}
              <div class="adm-cover">
                <div v-if="f.cover_url" class="adm-cover-img">
                  <video v-if="videoExample(f)" :src="f.cover_url" controls playsinline preload="metadata" />
                  <img v-else :src="f.cover_url" alt="Текущий пример">
                  <MediaExpandButton compact :fill="!videoExample(f)" @click="previewCover" />
                </div>
                <div class="adm-cover-side">
                  <p v-if="isGenerating(it)" class="adm-note" role="status">Генерируем пример…</p>
                  <template v-if="it.id">
                    <button type="button" class="adm-btn sm" :disabled="!!gen.id || bulk.on || busy" @click="pickExample(it)">{{ f.cover_url ? 'Сгенерировать другой' : 'Сгенерировать пример' }}</button>
                    <button type="button" class="adm-btn soft sm" :disabled="!!gen.id || bulk.on || busy" @click="pickExample(it, true)">Сгенерировать по фото</button>
                  </template>
                  <label class="adm-btn soft sm adm-file-btn" :class="{ off: isGenerating(it) || busy }">Загрузить пример<input type="file" :disabled="isGenerating(it) || busy" :accept="f.kind === 'video' ? 'image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp'" class="visually-hidden" @change="upload"></label>
                  <ImageTransfer zone=".adm-cover" compact :disabled="isGenerating(it) || busy" @images="uploadFile($event[0])" />
                  <button v-if="f.cover_url" type="button" class="adm-btn danger sm" :disabled="isGenerating(it) || busy" @click="f.cover_url = ''">Убрать</button>
                  <p class="adm-note">{{ it.id ? 'Пример создаётся по сохранённому промпту без списания токенов.' : 'Сохраните пресет, чтобы сгенерировать пример.' }}</p>
                </div>
              </div>
              <AdminExamplePicker v-if="picker && picker.id === it.id && it.id" v-model="picker.model" :models="exampleModels"
                                  :key="String(picker.withPhoto)" :with-photo="picker.withPhoto" @generate="launchExample" @cancel="picker = null" />
              <input v-model.trim="f.cover_url" class="adm-in" :disabled="isGenerating(it)" placeholder="Или ссылка https://…" maxlength="255" aria-label="Ссылка на пример">
            </div>
            <label class="adm-check"><input v-model="f.is_active" type="checkbox">Показывать в приложении</label>
            <label class="adm-check"><input v-model="f.is_trending" type="checkbox">В блоке «Тренды»</label>
            <label v-if="f.is_trending" class="adm-f">Подпись в трендах<input v-model.trim="f.trend_hint" maxlength="64" placeholder="Из вашего селфи"></label>
          </div>
          <div v-else class="adm-grid" data-admin-search-context="showcase-news">
            <label class="adm-f">Заголовок<input v-model.trim="f.title" required maxlength="120"></label>
            <label class="adm-f">Подзаголовок<input v-model.trim="f.subtitle" maxlength="160"></label>
            <label class="adm-f">Стикер<select v-model="f.sticker"><option :value="null">Без стикера</option><option v-for="s in stickers" :key="s" :value="s">{{ s }}</option></select></label>
            <label class="adm-f">Оформление<select v-model="f.style"><option value="ember">Огненная</option><option value="ink">Тёмная</option><option value="gold">Золотая</option></select></label>
            <label class="adm-f">Куда ведёт<select v-model="f.action"><option :value="null">Никуда</option><option value="topup">Пополнение</option><option value="plans">Подписки</option><option value="invite">Пригласить друга</option><option value="models">Выбор модели</option><option value="video">Видео</option></select></label>
            <label class="adm-f">Порядок<input v-model.number="f.sort" type="number" min="0"></label>
            <label class="adm-f">Скрыть после<input v-model="f.ends_at" type="datetime-local"></label>
            <label class="adm-check"><input v-model="f.is_active" type="checkbox">Показывать в приложении</label>
          </div>
          <div class="adm-actions">
            <button type="submit" class="adm-btn" :disabled="busy || isGenerating(it)">Сохранить</button>
            <button type="button" class="adm-btn soft" @click="cancel">Отмена</button>
            <button v-if="it.id" type="button" class="adm-btn danger" :disabled="busy || isGenerating(it)" @click="remove(it)">{{ confirming ? 'Точно удалить?' : 'Удалить' }}</button>
          </div>
        </form>
      </div>
      <div v-if="!items[tab].length" class="empty pad"><h3>Пока пусто</h3></div>
    </div>
  </section>
</template>

<script>
import ImageTransfer from '../components/ImageTransfer.vue'
import { adminApi, api, ApiError } from '../services/api'
import { section, errorText } from './shared'
import AdminExamplePicker from './AdminExamplePicker.vue'
import MediaExpandButton from '../components/MediaExpandButton.vue'

const local = (iso) => { if (!iso) return ''; const d = new Date(iso); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 16) }

export default {
  name: 'AdminShowcase',
  mixins: [section],
  components: { ImageTransfer, AdminExamplePicker, MediaExpandButton },
  props: { searchContext: { type: String, default: '' } },
  data: () => ({
    tabs: { photosets: 'Фото- и видеосеты', news: 'Новости' }, tab: 'photosets', items: { photosets: [], news: [] }, edit: null, f: {}, confirming: false, gen: { id: null }, picker: null, models: [], bulk: { on: false, done: 0, total: 0, stop: false },
    stickers: ['art', 'coin', 'crown', 'cry', 'fire', 'gem', 'gift', 'heart', 'hourglass', 'hundred', 'magic', 'money', 'moneybag', 'party', 'robot', 'rocket', 'sleep', 'sparkles', 'star', 'starstruck', 'thinking', 'wave'],
  }),
  computed: {
    missing() { return this.items.photosets.filter((p) => p.id && p.is_active && p.kind === 'image' && !p.cover_url) },
    setModels() { return this.modelsFor(this.f.kind) },
    exampleModels() { return this.modelsFor(this.picker?.kind) },
  },
  async mounted() {
    if (['news', 'showcase-news'].includes(this.searchContext)) this.tab = 'news'
    await this.load()
    if (this.failed || !this.searchContext.startsWith('showcase-')) return
    if (this.items[this.tab].length) this.toggle(this.items[this.tab][0])
    else this.add()
  },
  beforeUnmount() { this.bulk.stop = true; this.gone = true },
  methods: {
    previewCover(event) {
      event.currentTarget.parentElement.querySelector('video')?.pause()
      this.app.openMediaPreview({
        src: this.f.cover_url,
        title: this.f.name || (this.videoExample(this.f) ? 'Видео-пример' : 'Пример пресета'),
        video: this.videoExample(this.f),
      })
    },
    videoExample(item) { return item.kind === 'video' && /\.(mp4|webm|mov)(?:$|[?#])/i.test(item.cover_url || '') },
    modelsFor(kind) { return this.models.filter(m => m.kind === kind && m.is_active && m.driver !== 'unavailable') },
    load() {
      return this.fetch(async () => {
        const [p, n, models] = await Promise.all([adminApi.list('photosets'), adminApi.list('news'), adminApi.list('models')])
        this.items = { photosets: p.data, news: n.data }
        this.models = models.data
      })
    },
    toggle(it) {
      if (this.edit === it) return this.cancel()
      this.cancel()
      this.edit = it
      this.confirming = false
      this.f = { ...it, ends_at: local(it.ends_at) }
    },
    async add() {
      this.cancel()
      const list = this.items[this.tab]
      const fresh = this.tab === 'photosets'
        ? { id: null, kind: 'image', name: '', description: '', prompt: '', cover_url: '', model_id: null, price: null, is_trending: false, trend_hint: '', sort: (list.at(-1)?.sort ?? -1) + 1, is_active: false }
        : { id: null, title: '', subtitle: '', sticker: 'rocket', style: 'ember', action: null, sort: list.length, is_active: true, ends_at: null }
      this.toggle(fresh)
      this.items[this.tab].push(fresh)
      await this.scrollToEditor()
    },
    async scrollToEditor() {
      await this.$nextTick()
      const row = this.$el.querySelector('.adm-item > .row[aria-expanded="true"]')
      row?.focus({ preventScroll: true })
      row?.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })
    },
    cancel() {
      this.picker = null
      this.items[this.tab] = this.items[this.tab].filter((x) => x.id)
      this.edit = null
    },
    upload(e) {
      const file = e.target.files[0]
      e.target.value = ''
      return this.uploadFile(file)
    },
    uploadFile(file) {
      const draft = this.f
      if (file) return this.run(async () => { draft.cover_url = (await adminApi.upload(file, draft.kind)).url }, 'Обложка загружена')
    },
    isGenerating(it) { return !!it.kind && !!it.id && this.gen.id === it.id },
    async pickExample(it, withPhoto = false) {
      const kind = it?.kind || 'image'
      const model = this.modelsFor(kind).find(m => m.id === it?.model_id)?.slug || ''
      this.picker = { id: it?.id, kind, model, withPhoto }
      await this.$nextTick()
      const group = this.$el.querySelector('.adm-example-picker')
      group?.scrollIntoView({ block: 'nearest' })
      group?.querySelector('select')?.focus({ preventScroll: true })
    },
    launchExample(file) {
      if (!this.picker || !this.picker.model || this.gen.id || this.bulk.on || this.busy) return
      const { id, model } = this.picker
      this.picker = null
      if (!id) return this.generateAll(model)
      const it = this.items.photosets.find((p) => p.id === id)
      if (it) return this.generate(it, model, file)
    },
    async makeExample(it, model, file) {
      this.gen = { id: it.id }
      try {
        let g = (await adminApi.example(it.id, model, file)).data
        for (let i = 0; i < 150 && !this.gone && ['queued', 'processing'].includes(g.status); i++) {
          await new Promise((r) => setTimeout(r, 2000))
          if (this.gone) return false
          g = (await api.generation(g.id)).data
        }
        if (this.gone) return false
        if (['queued', 'processing'].includes(g.status)) throw new ApiError(408, { message: 'Пример ещё в работе. Проверьте результат в чате бота.' })
        if (g.status !== 'done') throw new ApiError(422, { message: g.error === 'content_filtered' ? 'Модель отклонила запрос, попробуйте ещё раз или измените промпт' : g.error === 'unavailable' ? 'Модель сейчас недоступна, проверьте провайдера' : 'Не получилось создать пример, попробуйте ещё раз' })
        const saved = (await adminApi.useExample(it.id, g.id)).data
        it.cover_url = saved.cover_url
        if (this.edit === it) this.f.cover_url = saved.cover_url
        return true
      } finally {
        this.gen = { id: null }
      }
    },
    async generate(it, model, file) {
      try {
        if (await this.makeExample(it, model, file)) {
          this.app.toast('Пример готов и поставлен на обложку')
          this.app.reloadCatalog()
        }
      } catch (e) { if (!this.gone) this.app.toast(errorText(e), 'cry') }
    },
    async generateAll(model) {
      const list = [...this.missing]
      this.bulk = { on: true, done: 0, total: list.length, stop: false }
      let failed = 0
      for (const it of list) {
        if (this.bulk.stop) break
        try { await this.makeExample(it, model) } catch { failed++ }
        this.bulk.done++
      }
      this.bulk.on = false
      if (this.gone) return
      this.app.reloadCatalog()
      this.app.toast(failed ? `Готово, не получилось: ${failed}. Можно повторить.` : 'Примеры готовы', failed ? 'cry' : null)
    },
    async save() {
      const tab = this.tab
      const editing = this.edit
      const { id, ...body } = this.f
      if (tab === 'photosets') {
        body.cover_url = body.cover_url || null
        body.trend_hint = body.is_trending ? body.trend_hint || null : null
        body.price = body.price === '' ? null : body.price
      }
      else body.ends_at = body.ends_at ? new Date(body.ends_at).toISOString() : null
      await this.run(async () => {
        const r = id ? await adminApi.update(tab, id, body) : await adminApi.create(tab, body)
        this.items[tab] = this.items[tab].filter((x) => x !== editing && x.id !== r.data.id).concat(r.data).sort((a, b) => a.sort - b.sort || a.id - b.id)
        if (this.edit === editing) {
          this.cancel()
          if (!id && tab === 'photosets') this.toggle(this.items[tab].find((p) => p.id === r.data.id))
        }
        this.app.reloadCatalog()
      }, 'Сохранено')
    },
    async remove(it) {
      if (!this.confirming) { this.confirming = true; return }
      const tab = this.tab
      await this.run(async () => {
        await adminApi.remove(tab, it.id)
        this.items[tab] = this.items[tab].filter((x) => x !== it)
        if (this.edit === it) this.cancel()
        this.app.reloadCatalog()
      }, 'Удалено')
    },
  },
}
</script>

<style scoped>
.set-basics, .set-settings { display: grid; gap: var(--space-sm); }
.set-basics { grid-template-columns: minmax(110px, 1fr) minmax(0, 3fr) minmax(80px, 0.6fr); }
.set-settings { grid-template-columns: minmax(0, 3fr) minmax(155px, 2fr); }
@media (max-width: 600px) {
  .set-basics { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
  .set-name { grid-column: 1 / -1; grid-row: 2; }
  .set-settings { grid-template-columns: 1fr; }
}
</style>
