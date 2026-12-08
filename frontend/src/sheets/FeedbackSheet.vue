<template>
  <section ref="body" class="feedback-form" @keydown.tab="keepFocus">
    <header class="feedback-head">
      <h3 id="sheetTitle" ref="heading" tabindex="-1">{{ offer.submitted ? 'Спасибо за отзыв' : 'Оцените сервис' }}</h3>
      <button type="button" class="feedback-close" aria-label="Закрыть опрос" @click="app.closeSheet()">
        <svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg>
      </button>
    </header>
    <template v-if="offer.submitted">
      <p class="lead">Ваша оценка и комментарий сохранены.</p>
      <button type="button" class="bigbtn" @click="app.closeSheet()"><span class="lbl">Готово</span></button>
    </template>
    <form v-else @submit.prevent="submit">
      <p v-if="offer.reward" class="lead">Оставьте оценку и комментарий, чтобы получить {{ tok(offer.reward) }}. Бонус начисляется один раз за раунд опроса.</p>
      <fieldset class="feedback-stars">
        <legend class="visually-hidden">Оценка от 1 до 5 звёзд</legend>
        <label v-for="star in 5" :key="star" :class="{ lit: rating >= star }">
          <input v-model="rating" class="visually-hidden" type="radio" name="service-rating" :value="star" required>
          <span class="visually-hidden">{{ star }} из 5</span>
          <svg aria-hidden="true"><use href="#i-star" /></svg>
        </label>
      </fieldset>
      <div class="feedback-comment">
        <label for="feedback-comment">Ваш комментарий</label>
        <textarea id="feedback-comment" v-model="comment" rows="3" :maxlength="2 * offer.max_length" required
          placeholder="Что понравилось? Что можно улучшить?" aria-describedby="feedback-length" />
        <p id="feedback-length" class="feedback-length" :class="{ 'too-long': length > offer.max_length }">
          <span>{{ length > offer.max_length ? 'Сократите комментарий' : 'Минимум ' + offer.min_length + ' симв.' }}</span>
          <span>{{ length }} / {{ offer.max_length }}</span>
        </p>
      </div>
      <p v-if="error" class="err-text" role="alert">{{ error }}</p>
      <button type="submit" class="bigbtn" :disabled="busy || !canSubmit">
        <span class="lbl">{{ busy ? 'Отправляем…' : 'Отправить отзыв' }}</span>
      </button>
    </form>
  </section>
</template>

<script>
import { useApp } from '../stores/app'
import { api } from '../services/api'
import { tok } from '../services/format'

export default {
  name: 'FeedbackSheet',
  data: () => ({ rating: 0, comment: '', busy: false, error: '' }),
  computed: {
    app() { return useApp() },
    offer() { return this.app.feedback },
    length() { return Array.from(this.comment.trim()).length },
    canSubmit() { return this.rating && this.length >= this.offer.min_length && this.length <= this.offer.max_length },
  },
  mounted() {
    this.returnFocus = document.activeElement
    this.$refs.heading.focus({ preventScroll: true })
  },
  beforeUnmount() {
    if (this.$refs.body?.contains(document.activeElement) && this.returnFocus?.isConnected) this.returnFocus.focus({ preventScroll: true })
  },
  methods: {
    tok,
    keepFocus(event) {
      const radio = this.$refs.body.querySelector('input:checked') || this.$refs.body.querySelector('input[type="radio"]')
      const controls = [...this.$refs.body.querySelectorAll('button:not(:disabled), textarea, input[type="radio"]')]
        .filter(el => el.type !== 'radio' || el === radio)
      const first = controls[0], last = controls.at(-1)
      if (event.shiftKey && [first, this.$refs.heading].includes(document.activeElement)) {
        event.preventDefault()
        last.focus()
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault()
        first.focus()
      }
    },
    async submit() {
      if (this.busy || !this.canSubmit) return
      this.busy = true
      this.error = ''
      try {
        const result = await api.submitFeedback({
          round: this.offer.round,
          expected_reward: this.offer.reward,
          rating: this.rating,
          comment: this.comment.trim(),
        })
        this.app.setUser(result.user)
        this.app.setFeedback(result.feedback)
        if (result.reward) this.app.toast('Бонус за отзыв: +' + tok(result.reward), 'star')
      } catch (error) {
        this.app.setFeedback(error.body?.feedback)
        this.error = error.body?.errors?.comment?.[0] || (error.status === 409 ? error.message : 'Не удалось отправить отзыв. Попробуйте ещё раз.')
      } finally {
        this.busy = false
        if (this.offer.submitted) this.$nextTick(() => this.$refs.heading?.focus({ preventScroll: true }))
      }
    },
  },
}
</script>

<style scoped>
.feedback-form, form { display: grid; gap: var(--space-sm); }
.feedback-head { display: grid; grid-template-columns: 44px minmax(0, 1fr) 44px; align-items: center; }
.feedback-head h3 { grid-column: 2; font-size: clamp(1rem, 5.7vw, var(--text-h)); }
.feedback-head h3:focus { outline: none; }
.feedback-close {
  width: 44px; height: 44px; display: grid; place-items: center;
  border: 0; border-radius: var(--radius-pill); color: var(--color-muted); background: transparent;
}
.feedback-stars { display: flex; justify-content: center; gap: var(--space-3xs); border: 0; padding: 0; margin: 0; min-width: 0; }
.feedback-stars label {
  display: grid; place-items: center; width: clamp(42px, 13vw, 56px); height: 48px; color: var(--color-muted);
  background: var(--color-surface-2); border-radius: var(--radius-ctl); cursor: pointer;
}
.feedback-stars label.lit { color: var(--color-accent); }
.feedback-stars label:has(input:focus-visible) { outline: 2px solid var(--color-focus); outline-offset: -2px; }
.feedback-stars svg { width: 25px; height: 25px; }
.feedback-stars .lit svg { fill: currentColor; }
.feedback-comment { display: grid; gap: var(--space-2xs); font-size: var(--text-2); }
.feedback-comment textarea {
  width: 100%; padding: var(--space-sm); resize: vertical; min-height: 90px;
  border: 1px solid var(--color-rule); border-radius: var(--radius-ctl);
  color: var(--color-ink); background: var(--color-surface-2); font: inherit; font-size: max(16px, var(--text-2));
}
.feedback-length { display: flex; justify-content: space-between; gap: var(--space-xs); color: var(--color-muted); font-size: var(--text-cap); }
.feedback-length.too-long { color: var(--color-danger); }
.feedback-form .bigbtn:disabled { opacity: 0.55; }
</style>
