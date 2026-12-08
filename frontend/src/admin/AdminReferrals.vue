<template>
  <section class="adm-sec">
    <div class="adm-bar">
      <h3 class="grow">Реферальная программа</h3>
      <div class="adm-actions" aria-label="Период регистраций" role="group">
        <button v-for="period in [7, 30, 90]" :key="period" type="button" class="chip" :aria-pressed="String(days === period)"
          :disabled="loading" @click="days = period; load()">{{ period }} дней</button>
      </div>
    </div>
    <div v-if="loading" class="spinner-row" role="status">Загружаем рефералов…</div>
    <div v-else-if="failed" class="empty pad"><h3>Не удалось загрузить рефералов</h3><button type="button" class="pill-btn" @click="load">Повторить</button></div>
    <template v-else-if="stats">
      <div class="adm-stats">
        <div class="stat glass"><span>Приглашённых всего</span><b>{{ num(stats.total_invited) }}</b><small>По данным бота</small></div>
        <div class="stat glass"><span>Пригласивших всего</span><b>{{ num(stats.total_referrers) }}</b><small>Уникальные Telegram ID</small></div>
        <div class="stat glass"><span>Новых за {{ days }} дней</span><b>{{ num(stats.invited) }}</b></div>
        <div class="stat glass"><span>Хотя бы одна оплата</span><b>{{ num(stats.customers) }}</b><small>{{ conversion }} от приглашённых за период</small></div>
      </div>
      <div class="adm-card glass">
        <div class="adm-bar"><h3 class="grow">Регистрации по приглашению</h3><span v-if="stats.invited" class="adm-note">По дням · UTC</span></div>
        <AdminChart v-if="stats.invited" :series="stats.series" metric="invited" label="Регистрации по приглашению по дням" />
        <p v-else class="adm-note">За выбранный период регистраций нет.</p>
      </div>
      <div class="adm-grid wide">
        <AdminBars title="Результаты приглашений" :rows="outcomes"
          note="Показатели для приглашённых за выбранный период. Один человек может учитываться в нескольких строках." />
        <AdminBars title="Кто приглашает чаще всего" :rows="leaders" note="До 20 лидеров по числу приглашённых за выбранный период." />
      </div>
    </template>
  </section>
</template>

<script>
import { adminApi } from '../services/api'
import { section, num } from './shared'
import AdminBars from './AdminBars.vue'
import AdminChart from './AdminChart.vue'

export default {
  name: 'AdminReferrals',
  components: { AdminBars, AdminChart },
  mixins: [section],
  data: () => ({ days: 30, stats: null }),
  computed: {
    conversion() {
      return new Intl.NumberFormat('ru', { style: 'percent', maximumFractionDigits: 1 }).format(this.stats.customers / (this.stats.invited || 1))
    },
    outcomes() {
      return [
        { label: 'Зарегистрировались', n: this.stats.invited },
        { label: 'Совершили оплату', n: this.stats.customers },
        { label: 'Реферальная выплата в боте', n: this.stats.bot_rewarded },
        { label: 'Бонус за первую генерацию в приложении', n: this.stats.web_rewarded },
      ]
    },
    leaders() {
      return this.stats.leaders.map(person => ({
        label: person.username ? '@' + person.username : 'ID ' + person.user_id,
        n: Number(person.invited),
        sub: 'С оплатой: ' + num(person.customers) + (person.ref_balance === null ? '' : ' · Реферальный баланс: ' + num(person.ref_balance)),
      }))
    },
  },
  mounted() { this.load() },
  methods: {
    load() { return this.fetch(async () => { this.stats = await adminApi.list('referrals', { days: this.days }) }) },
  },
}
</script>
