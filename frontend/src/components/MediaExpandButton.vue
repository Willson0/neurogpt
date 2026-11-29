<template>
  <button type="button" class="media-expand" :class="{ 'covers-media': fill }" aria-label="Открыть на весь экран" title="На весь экран">
    <span class="media-expand-label">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4H4v5m11-5h5v5M4 15v5h5m11-5v5h-5" /></svg>
      <span v-if="!compact">На весь экран</span>
    </span>
  </button>
</template>

<script>
export default {
  name: 'MediaExpandButton',
  props: { fill: Boolean, compact: Boolean },
}
</script>

<style scoped>
.media-expand { position: absolute; top: 6px; right: 6px; z-index: 1; border: 0; border-radius: var(--radius-pill); padding: 0; background: transparent; color: #fff; cursor: zoom-in; }
.media-expand.covers-media { inset: 0; display: flex; justify-content: flex-end; align-items: flex-start; padding: clamp(6px, 1.6vw, 12px); border-radius: inherit; }
.media-expand:focus-visible { outline: 2px solid #ffb487; outline-offset: -3px; }
.media-expand-label { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-width: 44px; min-height: 44px; padding: 0 12px; border-radius: var(--radius-pill); background: rgb(22 16 13 / 88%); box-shadow: inset 0 0 0 1px rgb(255 255 255 / 18%); font-size: var(--text-cap); font-weight: 600; }
.media-expand-label svg { width: 18px; height: 18px; }
.media-expand:hover .media-expand-label { background: #291c17; }
@media (max-width: 480px) {
  .media-expand-label span { display: none; }
}
</style>
