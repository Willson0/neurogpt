<template>
  <section class="adm-sec">
    <div class="adm-bar">
      <h3 class="grow">Рекламные ссылки</h3>
      <div class="adm-actions" role="group" aria-label="Период регистраций">
        <button v-for="period in [7, 30, 90]" :key="period" type="button" class="chip" :aria-pressed="days === period"
          :disabled="loading" @click="days = period; load()">{{ period }} дней</button>
      </div>
    </div>
    <label class="adm-f">Источник регистраций
      <select v-model="source" :disabled="loading" @change="load">
        <option value="">Все ссылки</option>
        <option v-for="name in stats?.sources" :key="name" :value="name">{{ name }}</option>
      </select>
    </label>
    <div v-if="loading" class="spinner-row" role="status">Загружаем статистику…</div>
    <div v-else-if="failed" class="empty pad"><h3>Не удалось загрузить статистику</h3><button type="button" class="pill-btn" @click="load">Повторить</button></div>
    <template v-else-if="stats">
      <div class="adm-stats">
        <div class="stat glass"><span>Регистрации</span><b>{{ num(stats.registrations) }}</b></div>
        <div class="stat glass"><span>С оплатой</span><b>{{ num(stats.customers) }}</b></div>
        <div class="stat glass"><span>Конверсия в оплату</span><b>{{ stats.registrations ? percent(stats.customers, stats.registrations) : '—' }}</b></div>
      </div>
      <div class="adm-card glass">
        <div class="adm-bar"><h3 class="grow">Регистрации по дням</h3><span class="adm-note">UTC</span></div>
        <AdminChart v-if="stats.registrations" :series="stats.series" metric="registrations" label="Регистрации по рекламным ссылкам" />
        <p v-else class="adm-note">За выбранный период регистраций нет.</p>
      </div>
      <AdminBars v-if="!source && ranking.length" title="Регистрации по ссылкам" :rows="ranking" />
      <p class="adm-note">Источник определяется при регистрации. В оплатах учитываются пользователи этой группы, которые хотя бы раз заплатили.</p>
    </template>
  </section>
</template>

<script>
import { adminApi } from '../services/api'
import { section, num } from './shared'
import AdminBars from './AdminBars.vue'
import AdminChart from './AdminChart.vue'

const percent = (part, total) => (part / total).toLocaleString('ru', { style: 'percent', maximumFractionDigits: 1 })

export default {
  name: 'AdminLinks',
  components: { AdminBars, AdminChart },
  mixins: [section],
  data: () => ({ days: 30, source: '', stats: null }),
  computed: {
    ranking() {
      return this.stats.ranking.map(row => ({
        label: row.link, n: Number(row.registrations),
        sub: 'С оплатой: ' + num(row.customers) + ' · ' + percent(row.customers, row.registrations),
      }))
    },
  },
  mounted() { this.load() },
  methods: {
    percent,
    load() { return this.fetch(async () => { this.stats = await adminApi.list('links', { days: this.days, source: this.source }) }) },
  },
}
</script>

<style scoped>
.adm-f select { width: 100%; }
</style>
