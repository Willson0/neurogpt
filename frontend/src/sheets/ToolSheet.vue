<template>
  <h3 id="sheetTitle">{{ info.name }}</h3>
  <p class="lead">{{ info.hint }}. Спишется {{ tok(info.cost) }}.</p>
  <SheetPhotoInput v-model="file" />

  <div v-if="info.input === 'choice'" style="display:grid;gap:var(--space-xs)">
    <span class="ctl-label">Стиль</span>
    <div class="filters" style="flex-wrap:wrap">
      <button v-for="o in info.options" :key="o.id" type="button" class="chip" :aria-pressed="String(option === o.id)" @click="option = o.id">{{ o.name }}</button>
    </div>
  </div>
  <div v-else-if="info.input && info.input !== 'none'" class="prompt glass">
    <label for="toolText" class="visually-hidden">{{ required ? 'Что сделать' : 'Пожелания' }}</label>
    <textarea id="toolText" v-model="text" rows="2" maxlength="500" :placeholder="info.placeholder || (required ? 'Опишите, что нужно сделать' : 'Пожелания, если есть')" />
  </div>

  <button type="button" class="bigbtn" :disabled="app.busy" @click="go"><span class="lbl">Запустить</span></button>
</template>

<script>
import SheetPhotoInput from '../components/SheetPhotoInput.vue'
import { useApp } from '../stores/app'
import { tok } from '../services/format'

export default {
  components: { SheetPhotoInput },
  name: 'ToolSheet',
  props: { tool: { type: String, required: true } },
  data: () => ({ file: null, text: '', option: '' }),
  computed: {
    app() { return useApp() },
    info() { return this.app.tools.find((t) => t.id === this.tool) || { name: '', hint: '', cost: 0, input: 'none', options: [] } },
    required() { return this.info.input === 'text_required' },
  },
  created() { this.option = this.info.options?.[0]?.id || '' },
  methods: {
    tok,
    async go() {
      if (!this.file) return this.app.toastError('Сначала выберите фото')
      if (this.required && !this.text.trim()) return this.app.toastError('Напишите, что нужно сделать')
      const extra = this.info.input === 'choice' ? { option: this.option } : { prompt: this.text.trim() }
      this.app.closeSheet()
      await this.app.startTool(this.tool, this.file, null, extra)
    },
  },
}
</script>
