<template>
  <main class="view shop-item">
    <a class="pill-btn" href="/">NeuroGPT</a>
    <p v-if="loading" role="status">Загружаем товар…</p>
    <template v-else-if="item">
      <div class="calc">
        <h1>{{ item.name }}</h1>
        <p v-if="item.kind === 'tokens'">{{ fmt(item.tokens) }} {{ plural(item.tokens, 'токен', 'токена', 'токенов') }}</p>
        <p v-else>Подписка на {{ item.days }} {{ plural(item.days, 'день', 'дня', 'дней') }}</p>
        <p v-if="item.description">{{ item.description }}</p>
        <div v-if="item.photo > 0 || item.video > 0" class="gets">
          <span v-if="item.photo > 0" class="glass">{{ fmt(item.photo) }} {{ plural(item.photo, 'изображение', 'изображения', 'изображений') }}</span>
          <span v-if="item.video > 0" class="glass">{{ fmt(item.video) }} видео</span>
        </div>
        <div v-if="item.price > 0" class="gets">
          <span class="glass"><b>{{ fmt(item.price) }} ₽</b></span>
          <span v-if="item.methods.stars" class="glass">{{ fmt(item.stars) }} ⭐</span>
        </div>
        <p v-if="!item.available">Товар сейчас недоступен.</p>
        <a v-else-if="item.telegram_link" class="pill-btn hot" :href="item.telegram_link">Открыть в Telegram</a>
        <p v-else>Откройте бота в Telegram, чтобы оформить покупку.</p>
      </div>
    </template>
    <h1 v-else>{{ error }}</h1>
  </main>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { api } from '../services/api'
import { fmt, plural } from '../services/format'

const props = defineProps({ itemId: { type: String, required: true } })
const loading = ref(true)
const item = ref(null)
const error = ref('Товар не найден')

onMounted(async () => {
  try {
    if (/^\d{1,20}$/.test(props.itemId)) item.value = (await api.shopItem(props.itemId)).data
  } catch (err) {
    if (err.status !== 404) error.value = 'Не удалось загрузить товар'
  } finally {
    loading.value = false
  }
})
</script>

<style scoped>
.shop-item { align-content: start; }
.shop-item .calc { padding: var(--space-md); }
.shop-item .pill-btn { justify-self: center; text-decoration: none; }
.shop-item p { margin: 0; overflow-wrap: anywhere; }
.shop-item h1 { text-align: center; }
</style>
