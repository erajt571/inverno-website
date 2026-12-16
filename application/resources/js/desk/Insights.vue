<script setup lang="ts">
import { ref } from 'vue'
import { money, busy, warn, download, verify } from './core'

export type Ranked = { product: number; name: string; units: number; listed: boolean; archived: boolean }
export type Report = {
  from: string
  to: string
  source: string
  as_of: string
  sales: { accepted: number; reductions: number; net: number; fees: number }
  cash: { direct: number; courier: number; refunds: number; reversals: number }
  delivered_orders: number
  accepted_shipments: number
  refund_due: number
  cohort: { source: string; status: string; count: number }[]
  ranking: { best: Ranked[]; least: Ranked[] }
  views: { enabled: boolean; count: number | null }
}
const { report } = defineProps<{ report: Report }>()
const emit = defineEmits<{ go: [url: string] }>()
const params = new URLSearchParams(location.search)
const period = ref(params.get('period') || '30d'),
  source = ref(report.source),
  from = ref(report.from),
  to = ref(report.to)
function query() {
  const p = new URLSearchParams({ period: period.value })
  if (period.value === 'custom') {
    p.set('from', from.value)
    p.set('to', to.value)
  }
  if (source.value) p.set('source', source.value)
  return p
}
function show() {
  emit('go', '/insights?' + query())
}
async function exportCsv() {
  busy.value = true
  try {
    await download('export', Object.fromEntries(query()))
  } catch {
    warn('Couldn’t prepare the CSV. Please retry.')
  } finally {
    busy.value = false
  }
}
// Per-order figures need a passkey check within the last five minutes.
async function exportBusiness() {
  busy.value = true
  try {
    await verify()
    await download('business', Object.fromEntries(query()))
  } catch {
    warn('Couldn’t verify or prepare the business export. Please retry.')
  } finally {
    busy.value = false
  }
}
const sign = (v: number) => (v < 0 ? '−' + money(-v) : money(v))
</script>
<template>
  <div class="heading">
    <div>
      <small>{{ report.from }} – {{ report.to }} · Dhaka time</small>
      <h1>Insights</h1>
    </div>
    <span>
      <button type="button" class="secondary" @click="exportCsv">Download CSV</button>
      <button type="button" class="secondary" @click="exportBusiness">Business export (passkey)</button>
    </span>
  </div>
  <form class="card filters" @submit.prevent="show">
    <label
      >Period<select v-model="period">
        <option value="today">Today</option>
        <option value="7d">Last 7 days</option>
        <option value="30d">Last 30 days</option>
        <option value="custom">Custom dates</option>
      </select></label
    >
    <template v-if="period === 'custom'">
      <label>From<input type="date" v-model="from" required /></label>
      <label>To<input type="date" v-model="to" required /></label>
    </template>
    <label
      >Source<select v-model="source">
        <option value="">All</option>
        <option value="website">Website</option>
        <option value="instagram">Instagram</option>
      </select></label
    >
    <button>Show</button>
  </form>
  <section aria-labelledby="sales">
    <h2 id="sales">Sales · by delivery and return date</h2>
    <div class="card stack">
      <p class="strip"><span>Net merchandise sales<em>Accepted less finalized returns &amp; corrections</em></span><b>{{ sign(report.sales.net) }}</b></p>
      <p class="strip"><span>Accepted merchandise</span><b>{{ money(report.sales.accepted) }}</b></p>
      <p class="strip"><span>Returns &amp; corrections</span><b>{{ sign(-report.sales.reductions) }}</b></p>
      <p class="strip"><span>Delivery charges<em>Kept separate from sales</em></span><b>{{ sign(report.sales.fees) }}</b></p>
      <p class="strip"><span>Delivered orders · accepted parcels</span><b>{{ report.delivered_orders }} · {{ report.accepted_shipments }}</b></p>
    </div>
  </section>
  <section aria-labelledby="money">
    <h2 id="money">Money movements · not sales</h2>
    <div class="card stack">
      <p class="strip"><span>Direct receipts</span><b>{{ money(report.cash.direct) }}</b></p>
      <p class="strip"><span>Courier-reported collections<em>REDX owes this until the bank payout</em></span><b>{{ money(report.cash.courier) }}</b></p>
      <p class="strip"><span>Completed refunds</span><b>{{ money(report.cash.refunds) }}</b></p>
      <p v-if="report.cash.reversals" class="strip"><span>Payment reversals</span><b>{{ money(report.cash.reversals) }}</b></p>
      <a href="/payments" class="strip"><span>Refunds due now<em>As of {{ report.as_of }}</em></span><b>{{ money(report.refund_due) }}</b> ↗</a>
    </div>
  </section>
  <div class="columns">
    <section v-for="[key, title] in [['best', 'Best sellers'], ['least', 'Least sold']] as const" :key="key">
      <h2>{{ title }} · net units</h2>
      <ol class="card stack">
        <li v-for="p in report.ranking[key]" :key="p.product" class="strip">
          <span>{{ p.name }}<em v-if="p.archived">Archived</em><em v-else-if="!p.units">No accepted sales in this period</em></span><b>{{ p.units }}</b>
        </li>
        <li v-if="!report.ranking[key].length">No products yet</li>
      </ol>
    </section>
  </div>
  <p class="strip">
    <span>Product views<em>Off until a privacy review is approved; no visitor tracking</em></span><b>—</b>
  </p>
  <section aria-labelledby="cohort">
    <h2 id="cohort">Orders placed in this period</h2>
    <ul class="card stack">
      <li v-for="c in report.cohort" :key="c.source + c.status" class="strip">
        <span>{{ c.source === 'website' ? 'Website' : 'Instagram' }} · {{ c.status }}</span><b>{{ c.count }}</b>
      </li>
      <li v-if="!report.cohort.length">No orders placed</li>
    </ul>
  </section>
</template>
