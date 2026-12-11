<template>
  <div class="view" data-view="profile">
    <div class="me">
      <div class="avatar">
        <img v-if="u.photo_url && !imgBad" :src="u.photo_url" alt="" style="width:100%;height:100%;border-radius:inherit;object-fit:cover" referrerpolicy="no-referrer" @error="imgBad = true">
        <span v-else>{{ (u.name || '?')[0] }}</span>
      </div>
      <h2>{{ u.name }}</h2>
      <span v-if="u.username" class="handle">@{{ u.username }}</span>
      <span class="bal-big"><svg class="token" aria-hidden="true"><use href="#i-token" /></svg><Odometer :value="app.balance" /></span>
      <span class="handle">{{ planLine }}</span>
    </div>
    <dl v-if="u.balance_parts" class="wallet-parts glass" aria-label="Баланс токенов">
      <div v-for="part in walletParts" :key="part.key">
        <dt>
          <span class="sq" :class="{ hot: part.key === 'sub_tokens' && part.amount }"><svg class="ic-s" aria-hidden="true"><use :href="'#i-' + part.icon" /></svg></span>
          <span>{{ part.label }}<small v-if="part.key === 'sub_tokens' && part.amount">Списываются первыми</small></span>
        </dt>
        <dd>{{ fmt(part.amount) }}</dd>
      </div>
    </dl>
    <div class="duo">
      <button type="button" class="tilebtn glass" @click="app.push('topup')"><Sticker name="money" :size="36" />Пополнить</button>
      <button type="button" class="tilebtn glass" @click="app.openSheet('invite')"><Sticker name="gift" :size="36" />Пригласить</button>
    </div>
    <div class="bento">
      <div class="stat glass"><span>Создано</span><b>{{ fmt(u.stats ? u.stats.created : 0) }}</b></div>
      <div class="stat glass"><span>Потрачено</span><b>{{ fmt(u.stats ? u.stats.spent : 0) }}</b></div>
      <div class="stat glass"><span>Серия</span><b>{{ u.streak || 0 }} <Sticker name="fire" :size="22" /></b></div>
    </div>
    <ul class="list glass">
      <li>
        <button type="button" class="row" @click="app.push('plans')">
          <span class="sq hot"><svg class="ic-s" aria-hidden="true"><use href="#i-crown" /></svg></span>
          <span class="t"><b>Подписка</b></span>
          <span class="end">{{ app.planName }}<svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
        </button>
      </li>
      <li>
        <button type="button" class="row" @click="app.push('history')">
          <span class="sq"><svg class="ic-s" aria-hidden="true"><use href="#i-history" /></svg></span>
          <span class="t"><b>История операций</b></span>
          <span class="end"><svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
        </button>
      </li>
      <li v-if="app.feedback">
        <button type="button" class="row" @click="app.openFeedback()">
          <span class="sq"><svg class="ic-s" aria-hidden="true"><use href="#i-star" /></svg></span>
          <span class="t"><b>Оценить сервис</b><span v-if="app.feedback.submitted">Отзыв отправлен</span><span v-else-if="app.feedback.reward">+{{ tok(app.feedback.reward) }} за отзыв</span></span>
          <span class="end"><svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
        </button>
      </li>
      <li v-if="app.isAdmin">
        <button type="button" class="row" @click="openAdmin()">
          <span class="sq hot"><svg class="ic-s" aria-hidden="true"><use href="#i-gear" /></svg></span>
          <span class="t"><b>Админка</b></span>
          <span class="end"><svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
        </button>
      </li>
      <li v-if="support || app.supportUrl">
        <button type="button" class="row" @click="openSupport">
          <span class="sq"><svg class="ic-s" aria-hidden="true"><use href="#i-help" /></svg></span>
          <span class="t"><b>Помощь и документы</b></span>
          <span class="end"><svg class="chev" aria-hidden="true"><use href="#i-chev" /></svg></span>
        </button>
      </li>
    </ul>
  </div>
</template>

<script>
import { useApp, openAdmin } from '../stores/app'
import { fmt, tok } from '../services/format'
import { tg } from '../services/telegram'
import Sticker from '../components/Sticker.vue'
import Odometer from '../components/Odometer.vue'

export default {
  name: 'ProfileView',
  components: { Sticker, Odometer },
  data: () => ({ support: import.meta.env.VITE_SUPPORT_URL || '', imgBad: false }),
  computed: {
    app() { return useApp() },
    u() { return this.app.user || {} },
    walletParts() {
      const parts = this.u.balance_parts
      return [
        { key: 'sub_tokens', label: 'Токены по подписке', icon: 'crown' },
        { key: 'temp_tokens', label: 'Временные токены', icon: 'timer' },
        { key: 'tokens', label: 'Купленные токены', icon: 'wallet' },
      ].filter(p => p.key !== 'temp_tokens' || parts.temp_tokens).map(p => ({ ...p, amount: parts[p.key] }))
    },
    planLine() {
      const u = this.u
      if (!u.plan_expires_at) return this.app.planName
      return `${this.app.planName}, до ${new Date(u.plan_expires_at).toLocaleDateString('ru-RU', { day: 'numeric', month: 'long' })}`
    },
  },
  methods: {
    openAdmin() { tg.haptic('light'); openAdmin() },
    fmt, tok,
    openSupport() {
      const url = this.app.supportUrl || this.support
      ;/^https:\/\/t\.me\//.test(url) ? tg.openTelegramLink(url) : tg.openLink(url)
    },
  },
}
</script>

<style scoped>
.wallet-parts { margin:0; border-radius:var(--radius-card); padding-inline:var(--space-md); }
.wallet-parts div,.wallet-parts dt { display:flex; align-items:center; gap:var(--space-sm); }
.wallet-parts div { min-height:54px; padding-block:var(--space-xs); justify-content:space-between; position:relative; }
.wallet-parts div + div::before { content:""; position:absolute; inset:0 0 auto 44px; border-top:1px solid var(--color-rule); }
.wallet-parts dt { min-width:0; font-size:var(--text-2); }
.wallet-parts .sq { flex:none; }
.wallet-parts dt span:last-child { overflow-wrap:anywhere; }
.wallet-parts small { display:block; font-size:var(--text-cap); color:var(--color-muted); }
.wallet-parts dd { margin:0; white-space:nowrap; font-family:var(--font-display); font-variant-numeric:tabular-nums; }
@media (max-width:359px) {
  .wallet-parts { padding-inline:var(--space-sm); }
  .wallet-parts div,.wallet-parts dt { gap:var(--space-xs); }
  .wallet-parts div + div::before { left:40px; }
  .wallet-parts dd { font-size:var(--text-2); }
  .duo .tilebtn { gap:var(--space-2xs); font-size:var(--text-2); }
}
</style>
