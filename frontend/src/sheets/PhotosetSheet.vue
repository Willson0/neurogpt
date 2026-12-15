<template>
  <div class="preset-body" tabindex="0">
    <VideoPlayer v-if="videoExample" :src="ps.cover_url" class="pset-img" />
    <img v-else-if="ps?.cover_url" :src="ps.cover_url" class="pset-img" alt="">
    <h3 id="sheetTitle">{{ ps ? ps.name : '' }}</h3>
    <p v-if="model" class="pset-cost">{{ price === 0 ? 'Бесплатно' : `Списание ${tok(price)}` }}</p>
    <p v-else class="pset-cost">Модель пресета временно недоступна</p>
    <p class="lead">{{ ps ? ps.description : '' }}</p>
  </div>
  <button type="button" class="bigbtn shine" :disabled="!model" @click="use"><span class="lbl">Использовать</span></button>
</template>

<script>
import VideoPlayer from '../components/VideoPlayer.vue'
import { useApp } from '../stores/app'
import { tok } from '../services/format'
import { tg } from '../services/telegram'

export default {
  components: { VideoPlayer },
  name: 'PhotosetSheet',
  props: { id: { type: Number, required: true } },
  computed: {
    app() { return useApp() },
    videoExample() { return this.ps?.kind === 'video' && /\.(mp4|webm|mov)(?:$|[?#])/i.test(this.ps.cover_url || '') },
    model() { return this.ps && this.app.modelForSet(this.ps) },
    ps() { return this.app.photosets.find((p) => p.id === this.id) },
    price() { return this.ps && this.app.priceForSet(this.ps, this.model) },
  },
  methods: {
    tok,
    use() { tg.haptic('selection'); this.app.openSheet('psetUpload', { id: this.id }) },
  },
}
</script>
