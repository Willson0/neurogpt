<template>
  <div class="adm-sub adm-example-picker" role="group" aria-label="Настройки генерации примера">
    <p v-if="loading" class="adm-note" role="status">Загружаем модели…</p>
    <p v-else-if="!models.length" class="adm-note">Включите модель этого типа в разделе «Модели».</p>
    <label v-else class="adm-f">Модель для примера
      <select :value="modelValue" @change="$emit('update:modelValue', $event.target.value)">
        <option value="" disabled>Выберите модель</option>
        <option v-for="model in models" :key="model.id" :value="model.slug">{{ model.name }}</option>
      </select>
    </label>
    <label v-if="withPhoto" class="adm-f">Фото для примера
      <input type="file" accept="image/jpeg,image/png,image/webp" @change="file = $event.target.files[0] || null">
    </label>
    <div class="adm-actions">
      <button type="button" class="adm-btn sm" :disabled="!modelValue || (withPhoto && !file)" @click="$emit('generate', file)">Запустить</button>
      <button type="button" class="adm-btn soft sm" @click="$emit('cancel')">Отмена</button>
    </div>
  </div>
</template>

<script>
export default {
  name: 'AdminExamplePicker',
  props: {
    modelValue: { type: String, required: true },
    models: { type: Array, required: true },
    loading: Boolean,
    withPhoto: Boolean,
  },
  emits: ['update:modelValue', 'generate', 'cancel'],
  data: () => ({ file: null }),
}
</script>
