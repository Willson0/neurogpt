<template>
  <div class="adm-card glass">
    <div class="adm-bar"><h3 class="grow">{{ title }}</h3><span v-if="total !== null" class="adm-note">{{ num(total) }}</span></div>
    <p v-if="note" class="adm-note">{{ note }}</p>
    <ol v-if="shown.length" class="adm-hbars" role="list">
      <li v-for="(r, i) in shown" :key="i">
        <span class="lbl"><b>{{ r.label }}</b><small v-if="r.sub">{{ r.sub }}</small></span>
        <span class="val">{{ num(r.n) }}<small v-if="r.extra">{{ r.extra }}</small></span>
        <i :style="{ width: (r.n > 0 ? Math.max(2, r.n / max * 100) : 0) + '%' }" />
      </li>
    </ol>
    <p v-else class="adm-note">{{ empty }}</p>
    <button v-if="rows.length > limit" type="button" class="adm-btn soft sm" style="justify-self:start" @click="all = !all">{{ all ? 'Свернуть' : `Показать все (${rows.length})` }}</button>
  </div>
</template>

<script>
import { num } from './shared'

/** A ranked list with horizontal bars: buttons, screens, models, sets. */
export default {
  name: 'AdminBars',
  props: {
    title: { type: String, required: true },
    rows: { type: Array, default: () => [] }, // [{ label, sub?, n, extra? }]
    total: { type: Number, default: null },
    note: { type: String, default: '' },
    empty: { type: String, default: 'За этот период данных нет.' },
    limit: { type: Number, default: 8 },
  },
  data: () => ({ all: false }),
  computed: {
    shown() { return this.all ? this.rows : this.rows.slice(0, this.limit) },
    max() { return Math.max(1, ...this.rows.map((r) => r.n)) },
  },
  methods: { num },
}
</script>

<style scoped>
.adm-hbars { display: grid; gap: var(--space-sm); padding: 0; margin: 0; list-style: none; }
.adm-hbars li {
  position: relative; display: grid; grid-template-columns: minmax(0, 1fr) auto;
  align-items: baseline; gap: var(--space-2xs) var(--space-sm); padding-bottom: 10px;
  font-size: var(--text-2);
}
.adm-hbars li::after, .adm-hbars li > i {
  content: ""; position: absolute; inset: auto auto 0 0; height: 5px;
  border-radius: var(--radius-pill); pointer-events: none;
}
.adm-hbars li::after { width: 100%; background: var(--color-rule); }
.adm-hbars li > i { z-index: 1; background: linear-gradient(90deg, var(--plasma-1), var(--plasma-2)); }
.lbl { overflow-wrap: anywhere; }
.val { text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; }
small { display: block; color: var(--color-muted); font-weight: 400; font-size: var(--text-cap); }
</style>
