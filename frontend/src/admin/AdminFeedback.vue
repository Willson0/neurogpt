<template>
  <section class="adm-sec">
    <div v-if="loading && !stats" class="spinner-row" role="status">Загружаем отзывы…</div>
    <div v-else-if="failed && !stats" class="empty pad"><h3>Не удалось загрузить отзывы</h3><button type="button" class="pill-btn" @click="load">Повторить</button></div>
    <template v-else-if="stats">
      <div class="adm-bar">
        <h3 class="grow">Отзывы о сервисе</h3>
        <label class="adm-f"><span id="feedback-round-label">Раунд опроса</span><select v-model.number="round" aria-labelledby="feedback-round-label" :disabled="loading || busy" @change="changeFilter">
          <option v-for="item in stats.rounds" :key="item" :value="item">{{ item === stats.current_round ? 'Текущий · ' + item : 'Раунд ' + item }}</option>
        </select></label>
      </div>
      <div class="adm-stats">
        <div class="stat glass"><span>Средняя оценка</span><b>{{ stats.average === null ? '—' : num(stats.average) + ' / 5' }}</b></div>
        <div class="stat glass"><span>Отзывов</span><b>{{ num(stats.total) }}</b></div>
        <div class="stat glass"><span>Токенов начислено</span><b>{{ num(stats.awarded) }}</b><small>Списано за отзывы: {{ num(stats.revoked) }}</small></div>
      </div>
      <AdminBars title="Распределение оценок" :rows="ratingBars" />

      <section class="adm-card glass" :aria-busy="loading">
        <div class="adm-bar">
          <h3 class="grow">Комментарии</h3>
          <label class="adm-f"><span id="feedback-rating-label">Оценка</span><select v-model="rating" aria-labelledby="feedback-rating-label" :disabled="loading || busy" @change="changeFilter">
            <option value="">Все оценки</option>
            <option v-for="star in [5, 4, 3, 2, 1]" :key="star" :value="star">{{ star }} из 5</option>
          </select></label>
        </div>
        <div v-if="loading" class="spinner-row" role="status">Загружаем…</div>
        <div v-else-if="failed" class="adm-actions"><p class="adm-note">Не удалось загрузить отзывы.</p><button type="button" class="adm-btn soft sm" @click="load">Повторить</button></div>
        <p v-else-if="!stats.data.length" class="adm-note">По выбранным условиям отзывов пока нет.</p>
        <template v-else>
          <article v-for="review in stats.data" :key="review.id" class="feedback-review" :aria-label="'Отзыв №' + review.id">
            <div class="adm-bar">
              <div class="grow feedback-author">
                <b>{{ review.username ? '@' + review.username : 'Пользователь ' + review.user_id }}</b>
                <span class="adm-note">ID {{ review.user_id }} · {{ when(review.created_at) }}</span>
              </div>
              <span class="adm-pill hot">{{ review.rating }} / 5 ★</span>
            </div>
            <p class="adm-prompt">{{ review.comment }}</p>
            <div class="adm-bar">
              <span class="adm-note grow">
                {{ review.revoked_at ? 'Бонус отозван · ' + when(review.revoked_at) : review.reward ? 'Начислено ' + tok(review.reward) : 'Без бонуса' }}
              </span>
              <button v-if="review.reward && !review.revoked_at && selected !== review.id" type="button" class="adm-btn danger sm" :disabled="busy" @click="prepare(review)">Отозвать бонус</button>
            </div>
            <form v-if="selected === review.id" class="adm-sub" @submit.prevent="revoke(review)">
              <p>Списать {{ tok(review.reward) }} у автора отзыва?</p>
              <label class="adm-check"><input v-model="notify" type="checkbox">Уведомить пользователя в Telegram</label>
              <label v-if="notify" class="adm-f">Сообщение<textarea v-model.trim="message" rows="3" maxlength="1000" required /></label>
              <div class="adm-actions">
                <button type="submit" class="adm-btn" :disabled="busy">Списать токены</button>
                <button type="button" class="adm-btn soft" :disabled="busy" @click="selected = null">Отмена</button>
              </div>
            </form>
          </article>
          <nav v-if="stats.last_page > 1" class="adm-actions" aria-label="Страницы отзывов">
            <button type="button" class="adm-btn soft sm" :disabled="page <= 1 || busy" @click="goto(page - 1)">Назад</button>
            <span class="adm-note">{{ stats.page }} / {{ stats.last_page }}</span>
            <button type="button" class="adm-btn soft sm" :disabled="page >= stats.last_page || busy" @click="goto(page + 1)">Дальше</button>
          </nav>
        </template>
      </section>

      <form class="adm-card glass" @submit.prevent="saveSettings">
        <h3>Настройки опроса</h3>
        <div class="adm-grid wide">
          <label class="adm-f">Бонус за отзыв, токенов<input v-model.number="settings.reward" type="number" min="0" max="1000000" required></label>
          <label class="adm-f">Минимальная длина отзыва, символов<input v-model.number="settings.min_length" type="number" min="1" max="2000" required></label>
          <label class="adm-f full">Сообщение при отзыве бонуса<textarea v-model.trim="settings.notification" rows="3" maxlength="1000" required /></label>
        </div>
        <div class="adm-actions"><button type="submit" class="adm-btn" :disabled="busy">Сохранить</button></div>
      </form>

      <section class="adm-card glass">
        <h3>Сброс раунда опроса</h3>
        <p class="adm-note">Новый раунд позволит каждому снова оставить отзыв и получить бонус. Прошлые отзывы и начисления останутся в истории.</p>
        <div class="adm-actions">
          <button v-if="!confirmReset" type="button" class="adm-btn danger" :disabled="busy || loading" @click="confirmReset = true">Начать новый раунд</button>
          <template v-else>
            <button type="button" class="adm-btn danger" :disabled="busy || loading" @click="reset">Подтвердить сброс</button>
            <button type="button" class="adm-btn soft" :disabled="busy" @click="confirmReset = false">Отмена</button>
          </template>
        </div>
      </section>
    </template>
  </section>
</template>

<script>
import { adminApi } from '../services/api'
import { tok } from '../services/format'
import { section } from './shared'
import AdminBars from './AdminBars.vue'

export default {
  name: 'AdminFeedback',
  components: { AdminBars },
  mixins: [section],
  data: () => ({ stats: null, settings: null, round: null, rating: '', page: 1, selected: null, notify: false, message: '', confirmReset: false }),
  computed: {
    ratingBars() { return this.stats.ratings.map(({ rating, count }) => ({ label: rating + ' ★', n: count })) },
  },
  mounted() { this.load() },
  methods: {
    tok,
    load() {
      return this.fetch(async () => {
        if (!this.settings) this.settings = (await adminApi.settings()).data.feedback
        const data = await adminApi.list('feedback', { round: this.round, rating: this.rating, page: this.page })
        this.stats = data
        this.round = data.round
      })
    },
    changeFilter() { this.goto(1) },
    goto(page) { this.page = page; this.selected = null; this.load() },
    prepare(review) { this.selected = review.id; this.notify = false; this.message = this.settings.notification },
    revoke(review) {
      return this.run(async () => {
        const { notified } = await adminApi.create('feedback/' + review.id + '/revoke', {
          notify: this.notify, message: this.notify ? this.message : null,
        })
        this.selected = null
        await this.load()
        this.app.toast(notified === false ? 'Токены списаны. Уведомление не доставлено.' : 'Бонус за отзыв отозван')
      })
    },
    saveSettings() {
      return this.run(async () => {
        this.settings = (await adminApi.saveSettings({ feedback: this.settings })).data.feedback
      }, 'Настройки опроса сохранены')
    },
    reset() {
      return this.run(async () => {
        const { round } = await adminApi.create('feedback/reset', { round: this.stats.current_round })
        this.round = round
        this.rating = ''
        this.page = 1
        this.selected = null
        this.confirmReset = false
        await this.load()
      }, 'Новый раунд начался')
    },
  },
}
</script>

<style scoped>
.feedback-review { display: grid; gap: var(--space-xs); border-top: 1px solid var(--color-rule); padding-top: var(--space-sm); min-width: 0; }
.feedback-author { display: grid; gap: 2px; overflow-wrap: anywhere; }
.feedback-review .adm-prompt { margin: 0; }
@media (max-width: 430px) {
  .adm-stats .stat:last-child { grid-column: 1 / -1; }
}
</style>
