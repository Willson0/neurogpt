<template>
  <Transition name="feedback-invite">
    <aside v-if="visible && idle" class="feedback-invite" aria-label="Приглашение оставить отзыв"
      @mouseenter="pause" @mouseleave="resume" @focusin="pause" @focusout="resume"
      @touchstart.passive="touchStart" @touchend.passive="touchEnd">
      <button type="button" class="feedback-link" @click="open">
        <span class="feedback-icon"><svg class="ic-s" aria-hidden="true"><use href="#i-star" /></svg></span>
        <span><b>Оценить сервис</b><small>{{ app.feedback.reward ? '+' + tok(app.feedback.reward) + ' за отзыв' : 'Поделитесь впечатлениями' }}</small></span>
      </button>
      <button type="button" class="feedback-dismiss" aria-label="Скрыть приглашение" @click="dismiss">
        <svg class="ic-s" aria-hidden="true"><use href="#i-close" /></svg>
      </button>
    </aside>
  </Transition>
</template>

<script>
import { useApp } from '../stores/app'
import { tok } from '../services/format'

export default {
  name: 'FeedbackInvite',
  data: () => ({ visible: false, finished: false }),
  computed: {
    app() { return useApp() },
    storageKey() { return 'ng_feedback_invite_' + this.app.user.id },
    idle() {
      return !this.app.booting && !this.app.feedback.submitted && this.app.current === 'home'
        && ['image', 'video'].includes(this.app.mode) && !this.app.sheet && !this.app.mediaPreview
        && !this.app.prompt && !this.app.refFile
    },
  },
  watch: {
    idle() {
      if (this.idle) this.schedule()
      else if (this.visible) this.dismiss()
      else clearTimeout(this.timer)
    },
  },
  mounted() {
    try { this.finished = localStorage.getItem(this.storageKey) === String(this.app.feedback.round) } catch { /* private mode */ }
    if (this.idle) this.schedule()
  },
  beforeUnmount() { clearTimeout(this.timer) },
  methods: {
    tok,
    schedule() {
      if (this.finished) return
      this.timer = setTimeout(() => {
        if (document.activeElement?.matches('textarea, input, [contenteditable="true"]')) return
        this.visible = true
        try { localStorage.setItem(this.storageKey, String(this.app.feedback.round)) } catch { /* private mode */ }
        this.resume()
      }, 5500)
    },
    pause() { clearTimeout(this.timer) },
    resume() {
      this.pause()
      this.$nextTick(() => {
        if (this.visible && !this.$el?.matches?.(':hover, :focus-within')) this.timer = setTimeout(this.dismiss, 9000)
      })
    },
    dismiss() { this.pause(); this.visible = false; this.finished = true },
    open() { this.dismiss(); this.app.openFeedback() },
    touchStart(event) { this.touchX = event.changedTouches[0].clientX },
    touchEnd(event) {
      if (Math.abs(event.changedTouches[0].clientX - this.touchX) > 48) this.dismiss()
    },
  },
}
</script>

<style scoped>
.feedback-invite {
  position: absolute;
  right: max(var(--space-sm), var(--sa-right));
  bottom: calc(82px + var(--sa-bottom));
  z-index: var(--z-sticky);
  display: flex;
  align-items: flex-start;
  max-width: calc(100% - 2 * var(--space-sm) - var(--sa-right));
  border: 1px solid var(--color-rule);
  border-radius: var(--radius-card);
  background: var(--color-surface);
  color: var(--color-ink);
  box-shadow: 0 8px 26px var(--shadow-soft);
  touch-action: pan-y;
}
.feedback-link, .feedback-dismiss {
  border: 0;
  background: transparent;
  color: inherit;
}
.feedback-link {
  display: flex;
  align-items: center;
  gap: var(--space-xs);
  padding: var(--space-xs) var(--space-2xs) var(--space-xs) var(--space-xs);
  min-height: 56px;
  min-width: 0;
  text-align: left;
  font-size: var(--text-2);
}
.feedback-link small { display: block; color: var(--color-muted); font-size: var(--text-cap); }
.feedback-icon {
  display: grid;
  place-items: center;
  flex: 0 0 32px;
  height: 32px;
  border-radius: var(--radius-pill);
  background: var(--color-surface-2);
  color: var(--color-accent);
}
.feedback-dismiss { display: grid; place-items: center; flex: 0 0 44px; height: 44px; color: var(--color-muted); }
.feedback-invite-enter-active, .feedback-invite-leave-active { transition: opacity 180ms ease, transform 180ms ease; }
.feedback-invite-enter-from, .feedback-invite-leave-to { opacity: 0; transform: translateY(6px); }
@media (prefers-reduced-motion: reduce) {
  .feedback-invite-enter-active, .feedback-invite-leave-active { transition: none; }
}
</style>
