<template>
  <div class="adm-plot" tabindex="0" role="group" :aria-label="aria"
    @pointerleave="hover = -1" @focus="hover = values.length - 1" @blur="hover = -1"
    @keydown.left.prevent="shift(-1)" @keydown.right.prevent="shift(1)">
    <svg :viewBox="`0 0 ${W} ${H}`" preserveAspectRatio="none" aria-hidden="true" @pointermove="move">
      <g class="grid">
        <line v-for="t in ticks" :key="t" x1="0" :x2="W" :y1="y(t)" :y2="y(t)" />
      </g>
      <rect v-for="(v, i) in values" :key="i" :x="i * step + gap / 2" :width="Math.max(1, step - gap)" :y="y(v)" :height="Math.max(v > 0 ? 2 : 0, H - y(v))" rx="2"
        :class="['bar', hover === i ? 'on' : '']" />
    </svg>
    <div class="axis-y" aria-hidden="true"><span v-for="t in ticks" :key="t" :style="{ bottom: (t / top * 100) + '%' }">{{ short(t) }}</span></div>
    <div class="axis-x" aria-hidden="true"><span v-for="l in labels" :key="l.i" :style="{ left: ((l.i + 0.5) / values.length * 100) + '%' }">{{ l.text }}</span></div>
    <div v-if="hover >= 0" class="tip" :style="{ '--tip-x': ((hover + 0.5) / values.length * 100) + '%' }">
      <b>{{ fmt(values[hover]) }}</b><span>{{ dayLabel(series[hover].day) }}</span>
    </div>
    <span class="visually-hidden" aria-live="polite">{{ hover >= 0 ? dayLabel(series[hover].day) + ': ' + fmt(values[hover]) : '' }}</span>
  </div>
</template>

<script>
/** A bar chart by day for the admin dashboard. Hover (or touch) shows the exact value. */
export default {
  name: 'AdminChart',
  props: {
    series: { type: Array, required: true }, // [{ day: 'YYYY-MM-DD', ...metrics }]
    metric: { type: String, required: true },
    label: { type: String, default: '' },
    money: { type: Boolean, default: false },
  },
  data: () => ({ W: 600, H: 180, hover: -1 }),
  computed: {
    values() { return this.series.map((d) => Number(d[this.metric] || 0)) },
    step() { return this.W / Math.max(1, this.values.length) },
    gap() { return Math.min(6, this.step * 0.3) },
    top() {
      const max = Math.max(this.money ? 1 : 2, ...this.values)
      const p = 10 ** Math.floor(Math.log10(max))
      const nice = [1, 2, 2.5, 5, 10].find((m) => m * p >= max) * p
      return nice
    },
    ticks() { return [this.money ? this.top / 2 : Math.floor(this.top / 2), this.top] },
    labels() {
      const n = this.values.length
      const every = Math.max(1, Math.ceil(n / 7))
      const out = []
      for (let i = 0; i < n; i += every) out.push({ i, text: this.dayShort(this.series[i].day) })
      return out
    },
    total() { return this.values.reduce((a, b) => a + b, 0) },
    aria() { return `${this.label}: всего ${this.fmt(this.total)} за ${this.values.length} дн., максимум за день ${this.fmt(Math.max(0, ...this.values))}` },
  },
  methods: {
    y(v) { return this.H - (v / this.top) * (this.H - 4) },
    shift(step) { this.hover = Math.min(this.values.length - 1, Math.max(0, this.hover + step)) },
    move(e) {
      const r = e.currentTarget.getBoundingClientRect()
      const i = Math.floor(((e.clientX - r.left) / r.width) * this.values.length)
      this.hover = i >= 0 && i < this.values.length ? i : -1
    },
    fmt(v) { return Number(v || 0).toLocaleString('ru-RU', { maximumFractionDigits: 2 }) + (this.money ? ' ₽' : '') },
    short(v) { return v >= 1e6 ? +(v / 1e6).toFixed(1) + 'M' : v >= 1e3 ? +(v / 1e3).toFixed(1) + 'k' : String(+v.toFixed(1)) },
    dayShort(d) { return new Date(d + 'T00:00').toLocaleDateString('ru-RU', { day: 'numeric', month: 'short' }).replace('.', '') },
    dayLabel(d) { return new Date(d + 'T00:00').toLocaleDateString('ru-RU', { weekday: 'short', day: 'numeric', month: 'long' }) },
  },
}
</script>

<style scoped>
.adm-plot {
  position: relative; height: clamp(145px, 26vw, 220px); margin: var(--space-xs) var(--space-2xs) 0 2rem;
  padding-bottom: 23px; outline-offset: 4px;
}
.adm-plot svg { display: block; width: 100%; height: 100%; border-bottom: 1px solid var(--color-rule); }
.grid line { stroke: var(--color-rule); stroke-width: 1; vector-effect: non-scaling-stroke; }
.bar { fill: var(--color-accent); opacity: 0.75; }
.bar.on { opacity: 1; }
.axis-y { position: absolute; top: 0; bottom: 23px; left: -2rem; right: 100%; }
.axis-x { position: absolute; inset: auto 0 0; height: 18px; }
.axis-y span, .axis-x span { position: absolute; color: var(--color-muted); font-size: 0.6875rem; white-space: nowrap; }
.axis-y span { right: 5px; transform: translateY(50%); }
.axis-x span { transform: translateX(-50%); }
.tip {
  position: absolute; top: 4px; left: clamp(55px, var(--tip-x), calc(100% - 55px)); transform: translateX(-50%);
  display: grid; gap: 1px; min-width: 94px; max-width: 110px; text-align: center;
  padding: var(--space-2xs) var(--space-xs); border-radius: var(--radius-ctl); border: 1px solid var(--color-rule);
  background: var(--color-surface); color: var(--color-ink); font-size: var(--text-cap); pointer-events: none;
}
.tip span { color: var(--color-muted); }
@media (max-width: 540px) {
  .axis-x span:nth-child(even) { display: none; }
}
</style>
