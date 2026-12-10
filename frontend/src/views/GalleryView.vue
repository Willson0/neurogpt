<template>
  <div class="view" data-view="gallery">
    <div class="topbar">
      <h1 class="hero-h">{{ kind === 'all' ? 'Фото- и видеосеты' : kind === 'video' ? 'Видеосеты' : 'Фотосеты' }}<small>{{ kind === 'video' ? 'Превратите фото в видео по готовому сценарию' : 'Готовая идея, ваше фото и один запуск' }}</small></h1>
      <BalanceButton />
    </div>
    <div class="filters">
      <button v-for="option in kinds" :key="option.id" type="button" class="chip" :aria-pressed="String(kind === option.id)" @click="kind = option.id; category = subcategory = ''">{{ option.name }}</button>
    </div>
    <div v-if="categories.length" class="catalog-fields">
      <label>Категория<select aria-label="Категория" v-model="category" @change="subcategory = ''"><option value="">Все категории</option><option v-for="name in categories" :key="name">{{ name }}</option></select></label>
      <label v-if="subcategories.length">Подкатегория<select aria-label="Подкатегория" v-model="subcategory"><option value="">Все подкатегории</option><option v-for="name in subcategories" :key="name">{{ name }}</option></select></label>
    </div>
    <div v-if="app.booting" class="masonry" aria-busy="true">
      <div class="col"><span v-for="h in [220, 160, 200]" :key="h" class="skel" :style="{ height: h + 'px' }" /></div>
      <div class="col"><span v-for="h in [150, 230, 170]" :key="h" class="skel" :style="{ height: h + 'px' }" /></div>
    </div>
    <div v-else-if="app.bootError" class="empty">
      <Sticker name="cry" :size="112" glow glow-color="--plasma-1" />
      <h3>Нет соединения</h3>
      <p>Генерации идут на сервере, результат придёт в чат.</p>
      <button type="button" class="pill-btn" @click="app.boot()">Повторить</button>
    </div>
    <div v-else-if="!sets.length" class="empty">
      <Sticker name="sleep" :size="120" glow glow-color="--plasma-3" />
      <h3>{{ kind === 'video' ? 'Видеосетов пока нет' : kind === 'all' ? 'Сетов пока нет' : 'Фотосетов пока нет' }}</h3>
      <p>Новые готовые идеи появятся здесь.</p>
    </div>
    <div v-else class="psets">
      <button v-for="(ps, k) in sets" :key="ps.id" type="button" class="pset" :class="{ 'pset-text': !ps.cover_url }" :style="{ '--i': k }" @click="open(ps)">
        <video v-if="videoExample(ps)" :src="ps.cover_url" class="pset-video" muted playsinline preload="metadata" />
        <img v-else-if="ps.cover_url" :src="ps.cover_url" alt="" loading="lazy">
        <span class="pset-price"><svg class="token" aria-hidden="true"><use href="#i-token" /></svg>{{ price(ps) }}</span>
        <span><small v-if="kind === 'all'">{{ ps.kind === 'video' ? 'Видеосет' : 'Фотосет' }}</small><b>{{ ps.name }}</b></span>
      </button>
    </div>
  </div>
</template>

<script>
import { useApp } from '../stores/app'
import { tg } from '../services/telegram'
import BalanceButton from '../components/BalanceButton.vue'
import Sticker from '../components/Sticker.vue'

export default {
  name: 'GalleryView',
  components: { BalanceButton, Sticker },
  data: () => ({ kind: 'all', category: '', subcategory: '', kinds: [{ id: 'all', name: 'Все' }, { id: 'image', name: 'Фотосеты' }, { id: 'video', name: 'Видеосеты' }] }),
  computed: {
    app() { return useApp() },
    kindSets() { return this.app.photosets.filter(ps => this.kind === 'all' || (ps.kind || 'image') === this.kind) },
    categories() { return [...new Set(this.kindSets.map(ps => ps.category).filter(Boolean))].sort() },
    subcategories() { return this.category ? [...new Set(this.kindSets.filter(ps => ps.category === this.category).map(ps => ps.subcategory).filter(Boolean))].sort() : [] },
    sets() { return this.kindSets.filter(ps => (!this.category || ps.category === this.category) && (!this.subcategory || ps.subcategory === this.subcategory)) },
  },
  methods: {
    price(ps) {
      const model = this.app.modelForSet(ps)
      return model ? this.app.priceForSet(ps, model) : '—'
    },
    videoExample(ps) { return ps.kind === 'video' && /\.(mp4|webm|mov)(?:$|[?#])/i.test(ps.cover_url || '') },
    open(ps) { tg.haptic('light'); this.app.openSheet('photoset', { id: ps.id }) },
  },
}
</script>

<style scoped>
.catalog-fields { display: flex; flex-wrap: wrap; gap: var(--space-sm); }
.catalog-fields label { display: grid; flex: 1 1 140px; min-width: 0; gap: 4px; color: var(--color-muted); font-size: var(--text-cap); }
.catalog-fields select { width: 100%; min-width: 0; padding: 10px; background: var(--color-surface); color: var(--color-ink); border-radius: var(--radius-ctl); }
.pset small { display: block; font-size: var(--text-cap); }
.filters { margin-bottom: 14px; }
.pset.pset-text { display: grid; align-content: space-between; gap: var(--space-sm); padding: var(--space-sm); aspect-ratio: auto; min-height: 100px; color: var(--color-ink); background: var(--color-surface); }
.pset-text > span { position: static; padding: 0; background: none; overflow-wrap: anywhere; }
.pset-text > .pset-price { position: static; justify-self: end; background: var(--color-surface-2); color: var(--color-ink); }
.pset-video { position: absolute; inset: 0; display: block; object-fit: cover; width: 100%; height: 100%; }
</style>
