<script setup lang="ts">
import { ref } from 'vue'
import { money, busy, warn, download, verify } from './core'

export type Ranked = { product: number; name: string; units: number; listed: boolean; archived: boolean; new:boolean|null }
export type Report = {
  from: string
  to: string
  source: string
  as_of: string
  sales: { accepted: number; reductions: number; net: number; fees: number }
  cash: { direct: number; courier: number; refunds: number; reversals: number; refund_reversals:number }
  delivered_orders: number
  accepted_shipments: number
  due:number
  inventory: Record<string,number>
  redx:Record<string,number>
  page:number
  more:boolean
  activity:{id:number;source:string;net:number;fees:number;day:string|null;cash:Report['cash']}[]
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
// Downloads and drilldowns follow the displayed report, even if form
// fields have changed or the clock has crossed Dhaka midnight.
const applied = {period:'custom',from:report.from,to:report.to,source:report.source}
const pageUrl = (page:number)=>'/insights?'+new URLSearchParams({...applied,page:String(page)})
function show() {
  if (period.value==='custom' && (from.value>to.value || Date.parse(to.value)-Date.parse(from.value)>=366*86400000)) return warn('Choose up to 366 days with the start date first.')
  emit('go', '/insights?' + query())
}
async function exportCsv() {
  busy.value = true
  try {
    await download('export', applied)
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
    await download('business', applied)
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
      <small>{{ report.from }} – {{ report.to }} · Dhaka time · {{ report.source || "All sources" }}</small>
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
    <h2 id="sales">Sales · by recording date</h2>
    <div class="card stack">
      <p class="strip"><span>Net merchandise sales<em>Accepted less finalized returns, including corrections on the day recorded</em></span><b>{{ sign(report.sales.net) }}</b></p>
      <p class="strip"><span>Accepted merchandise</span><b>{{ money(report.sales.accepted) }}</b></p>
      <p class="strip"><span>Returns &amp; corrections</span><b>{{ sign(-report.sales.reductions) }}</b></p>
      <p class="strip"><span>Delivery charges<em>Kept separate from sales</em></span><b>{{ sign(report.sales.fees) }}</b></p>
      <p class="strip"><span>Delivered orders · accepted parcels<em>Includes replacements and signed corrections</em></span><b>{{ report.delivered_orders }} · {{ report.accepted_shipments }}</b></p>
    </div>
  </section>
  <section aria-labelledby="money">
    <h2 id="money">Money movements · not sales</h2>
    <div class="card stack">
      <p class="strip"><span>Direct receipts</span><b>{{ money(report.cash.direct) }}</b></p>
      <p class="strip"><span>Courier-reported collections<em>Signed change in reported gross</em></span><b>{{ sign(report.cash.courier) }}</b></p>
      <p class="strip"><span>Completed refunds</span><b>{{ money(report.cash.refunds) }}</b></p>
      <p v-if="report.cash.reversals" class="strip"><span>Direct receipts reversed</span><b>{{ money(report.cash.reversals) }}</b></p>
      <p v-if="report.cash.refund_reversals" class="strip"><span>Refunds reversed</span><b>{{ money(report.cash.refund_reversals) }}</b></p>
      <p class="strip"><span>Customer balance due now<em>Confirmed orders and later stages</em></span><b>{{money(report.due)}}</b></p>
      <a href="/payments" class="strip"><span>Refunds due now<em>As of {{ report.as_of }}</em></span><b>{{ money(report.refund_due) }}</b> ↗</a>
    </div>
  </section>
  <details class="card stack">
    <summary>Review orders with activity</summary>
    <p v-if="!report.activity.length">No activity on this page.</p>
    <a class="strip" v-for="row in report.activity" :key="row.id" :href="'/order/'+row.id">
      <span>Order {{row.id}} · {{row.source}}<em v-if="row.day">Reported delivery outcome {{row.day}}</em>
        <em>Sales {{sign(row.net)}} · Delivery {{sign(row.fees)}}</em>
        <em>Direct {{money(row.cash.direct)}} · Courier {{sign(row.cash.courier)}} · Refunds {{money(row.cash.refunds)}} · Receipts reversed {{money(row.cash.reversals)}} · Refunds reversed {{money(row.cash.refund_reversals)}}</em>
      </span> ↗
    </a>
    <a v-if="report.page>1" class="strip" :href="pageUrl(report.page-1)">Previous orders</a>
    <a v-if="report.more" class="strip" :href="pageUrl(report.page+1)">Next orders</a>
  </details>
  <section>
    <h2>REDX · as of {{report.as_of}}</h2>
    <div class="card stack">
      <a href="/settlements" class="strip"><span>Verified gross outstanding</span><b>{{money(report.redx.outstanding)}}</b> ↗</a>
      <a href="/deliveries" class="strip"><span>Expected COD still unverified<em>{{report.redx.unverified}} parcels</em></span><b>{{money(report.redx.expected)}}</b> ↗</a>
      <a href="/settlements" class="strip"><span>Store-wide settlement checks<em>{{report.redx.open}} open batches · {{report.redx.reviewed}} reviewed or estimated · {{report.redx.blocked}} blocked parcels</em></span> ↗</a>
    </div>
    <details class="card stack">
      <summary>Bank and costs · all sources</summary>
      <p>Changes recorded in this period. Payouts can combine sources. Linked costs count once. Missing costs remain unknown.</p>
      <p class="strip" v-for="[field,label] in [['bank','Bank receipts'],['known','Known charges recorded'],['estimated','Estimated charges recorded'],['adjustments','Bank adjustments']]" :key="field">
        <span>{{label}}</span><b>{{sign(report.redx[field])}}</b>
      </p>
    </details>
  </section>
  <details class="card stack">
    <summary>Inventory now · whole store</summary>
    <a class="strip" href="/stock?show=history"><span>On hand {{report.inventory.physical}} · Reserved {{report.inventory.reserved}}<em>Available on active options {{report.inventory.available}}</em></span> ↗</a>
    <a class="strip" href="/stock?show=issues">Short {{report.inventory.shortage}} units ↗</a>
    <a class="strip" href="/stock?show=low">Low stock {{report.inventory.low}} options ↗</a>
    <a class="strip" href="/stock?show=unknown">First count needed {{report.inventory.unknown}} options ↗</a>
    <p v-if="report.inventory.blocked">{{report.inventory.blocked}} mappings need review</p>
  </details>
  <div class="columns">
    <section v-for="[key, title] in [['best', 'Best sellers'], ['least', 'Least sold']] as const" :key="key">
      <h2>{{ title }} · net units</h2>
      <ol class="card stack">
        <li v-for="p in report.ranking[key]" :key="p.product" class="strip">
          <span><a :href="'/stock?show=history&product='+p.product">{{ p.name }}</a><em v-if="p.archived">Archived</em><em v-if="p.new">First listed this period</em><em v-else-if="p.new===null">First listing unknown</em><em v-if="!p.units">Zero net units in this period</em></span><b>{{ p.units }}</b>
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
