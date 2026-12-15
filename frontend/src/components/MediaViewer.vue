<template>
  <Teleport to="body">
    <dialog ref="dialog" class="media-viewer" :class="{ 'shows-video': media.video }" aria-labelledby="media-viewer-title" @cancel.prevent="$emit('close')">
      <header class="media-viewer-header">
        <h2 id="media-viewer-title">{{ media.title }}</h2>
        <button type="button" class="media-viewer-close" autofocus aria-label="Закрыть просмотр" @click="$emit('close')">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
        </button>
      </header>

      <div ref="viewport" class="media-viewer-viewport" :class="{ enlarged, dragging }" :tabindex="enlarged ? 0 : undefined"
           @click.self="!enlarged && $emit('close')" @pointerdown="startPan" @pointermove="pan" @pointerup="stopPan" @lostpointercapture="stopPan">
        <p v-if="failed" class="media-viewer-status" role="alert">Не удалось открыть {{ media.video ? 'видео' : 'изображение' }}</p>
        <template v-else>
          <p v-if="!loaded" class="media-viewer-status" role="status">Загружаем {{ media.video ? 'видео' : 'изображение' }}…</p>
          <VideoPlayer v-if="media.video" v-show="loaded" class="media-viewer-video" :src="media.src"
                 @loadedmetadata="loaded = true" @error="failed = true" />
          <img v-else v-show="loaded" class="media-viewer-image" :src="media.src" :alt="media.title" :style="imageSize" draggable="false"
               @load="measureImage" @error="failed = true" @click="zoomFromImage">
        </template>
      </div>

      <footer v-if="!media.video && !failed" class="media-viewer-footer">
        <div v-if="loaded" class="media-viewer-tools">
          <button type="button" :aria-label="enlarged ? 'Вписать в экран' : 'Увеличить изображение'" @click="toggleZoom()">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
              <circle cx="10.5" cy="10.5" r="6.5" /><path d="m16 16 4 4M8 10.5h5" /><path v-if="!enlarged" d="M10.5 8v5" />
            </svg>
            {{ enlarged ? 'Вписать' : 'Увеличить' }}
          </button>
          <button v-if="media.filename" type="button" @click="download">
            <svg aria-hidden="true"><use href="#i-down" /></svg>Скачать
          </button>
        </div>
        <span v-if="loaded" class="media-viewer-dimensions" aria-label="Размер изображения в пикселях">{{ width }} × {{ height }}</span>
      </footer>
    </dialog>
  </Teleport>
</template>

<script>
import VideoPlayer from '../components/VideoPlayer.vue'
import { tg } from '../services/telegram'

export default {
  components: { VideoPlayer },
  name: 'MediaViewer',
  props: { media: { type: Object, required: true } },
  emits: ['close'],
  data: () => ({ loaded: false, failed: false, enlarged: false, dragging: false, width: 0, height: 0, fit: 0 }),
  computed: {
    imageSize() {
      const scale = this.fit * (this.enlarged ? 2 : 1)
      return { width: this.width * scale + 'px', height: this.height * scale + 'px' }
    },
  },
  mounted() {
    this.$refs.dialog.showModal()
    this.observer = new ResizeObserver(this.fitImage)
    this.observer.observe(this.$refs.viewport)
  },
  beforeUnmount() {
    this.observer?.disconnect()
    this.$refs.dialog.close()
  },
  methods: {
    measureImage(e) {
      this.width = e.target.naturalWidth
      this.height = e.target.naturalHeight
      this.loaded = true
      this.fitImage()
    },
    fitImage() {
      if (!this.width || !this.height) return
      const viewport = this.$refs.viewport
      this.fit = Math.min(viewport.clientWidth / this.width, viewport.clientHeight / this.height)
    },
    async toggleZoom(x = 0.5, y = 0.5) {
      this.enlarged = !this.enlarged
      await this.$nextTick()
      const viewport = this.$refs.viewport
      if (!viewport) return
      if (this.enlarged) {
        // Let the enlarged image set the scroll dimensions before centering it.
        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)))
        if (!this.enlarged || !viewport.isConnected) return
        viewport.scrollTo(viewport.scrollWidth * x - viewport.clientWidth / 2, viewport.scrollHeight * y - viewport.clientHeight / 2)
      } else {
        viewport.scrollTo(0, 0)
      }
    },
    zoomFromImage(e) {
      if (this.enlarged) return
      const rect = e.currentTarget.getBoundingClientRect()
      this.toggleZoom((e.clientX - rect.left) / rect.width, (e.clientY - rect.top) / rect.height)
    },
    startPan(e) {
      if (!this.enlarged || e.pointerType !== 'mouse' || e.button !== 0) return
      const viewport = this.$refs.viewport
      this.panStart = { x: e.clientX + viewport.scrollLeft, y: e.clientY + viewport.scrollTop }
      this.dragging = true
      viewport.setPointerCapture(e.pointerId)
    },
    pan(e) {
      if (!this.dragging) return
      this.$refs.viewport.scrollTo(this.panStart.x - e.clientX, this.panStart.y - e.clientY)
    },
    stopPan() { this.dragging = false },
    download() { tg.download(this.media.src, this.media.filename) },
  },
}
</script>

<style scoped>
.media-viewer {
  --viewer-ink: #f9f0ea;
  --viewer-muted: #bcaea5;
  --viewer-border: #493931;
  position: fixed;
  inset: 0;
  width: 100%;
  height: var(--tg-viewport-stable-height, 100dvh);
  max-width: none;
  max-height: none;
  margin: 0;
  padding: 0 max(clamp(10px, 2.8vw, 36px), var(--sa-right)) var(--sa-bottom) max(clamp(10px, 2.8vw, 36px), var(--sa-left));
  border: 0;
  overflow: hidden;
  color: var(--viewer-ink);
  background: #16110f;
  color-scheme: dark;
}
.media-viewer[open] {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr) auto;
  animation: media-viewer-in 180ms var(--ease-out) both;
}
.media-viewer.shows-video { padding-bottom: calc(var(--sa-bottom) + var(--space-xs)); }
.media-viewer::backdrop { background: #100c0a; }
@keyframes media-viewer-in { from { opacity: 0; } to { opacity: 1; } }
.media-viewer-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm);
  min-width: 0;
  padding: calc(var(--sa-top) + var(--space-xs)) 0 var(--space-xs);
}
.media-viewer-header h2 { min-width: 0; font-size: var(--text-body); line-height: 1.35; overflow-wrap: anywhere; }
.media-viewer-close, .media-viewer-tools button {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
  min-width: 44px;
  min-height: 44px;
  border: 1px solid var(--viewer-border);
  border-radius: var(--radius-pill);
  background: #241b17;
  color: inherit;
  font-size: var(--text-2);
  font-weight: 600;
}
.media-viewer-close { flex: none; }
.media-viewer-close:hover, .media-viewer-tools button:hover { background: #392922; }
.media-viewer button:focus-visible, .media-viewer-viewport:focus-visible { outline: 2px solid #ffb487; outline-offset: -3px; }
.media-viewer svg { width: 20px; height: 20px; flex: none; }
.media-viewer-viewport {
  display: flex;
  min-width: 0;
  min-height: 0;
  border-radius: var(--radius-ctl);
  overflow: hidden;
  background: #0d0a09;
  box-shadow: inset 0 0 0 1px #332620;
  overscroll-behavior: contain;
  overflow-anchor: none;
}
.media-viewer-viewport.enlarged { overflow: auto; scrollbar-width: none; touch-action: pan-x pan-y; cursor: grab; }
.media-viewer-viewport.dragging { cursor: grabbing; }
.media-viewer-image, .media-viewer-video, .media-viewer-status { display: block; margin: auto; }
.media-viewer-image { flex: none; object-fit: contain; cursor: zoom-in; }
.enlarged .media-viewer-image { cursor: inherit; }
.media-viewer-video { width: 100%; height: 100%; object-fit: contain; }
.media-viewer-status { padding: var(--space-md); text-align: center; color: var(--viewer-muted); }
.media-viewer-footer {
  display: flex;
  justify-content: center;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-sm);
  min-height: 64px;
  padding: var(--space-xs) 0;
}
.media-viewer-tools { display: flex; flex-wrap: wrap; justify-content: center; gap: var(--space-2xs); }
.media-viewer-tools button { padding: 0 var(--space-sm); }
.media-viewer-dimensions { color: var(--viewer-muted); font-size: var(--text-cap); font-variant-numeric: tabular-nums; }
@media (prefers-reduced-motion: reduce) {
  .media-viewer[open] { animation: none; }
}
</style>
