<script setup lang="ts">
import { computed, ref, nextTick, onMounted } from 'vue'
import './catalogue.css'
import './desk/style.css'
import Offers, { type Offer, type CompatibilityInfo } from './desk/Offers.vue'
import Nav from './desk/Nav.vue'
import Orders from './desk/Orders.vue'
import Detail from './desk/Detail.vue'
import Editor from './desk/Editor.vue'
import StockList from './desk/StockList.vue'
import Count from './desk/Count.vue'
import Settlements, { type RedxPage } from './desk/Settlements.vue'
import Insights, { type Report } from './desk/Insights.vue'
import Settings, { type Reminders, type Rates, type OrderPolicy } from './desk/Settings.vue'
import {
  dirty,
  busy,
  locked,
  error,
  notice,
  retryLast,
  signIn,
  request,
  warn,
  money,
  short,
  when,
  type Row,
  type Order,
  stages,
  type Item,
  type Stock,
} from './desk/core'

type Page = {
  offers: Offer[]
  advanced?: boolean
  compatibility?: CompatibilityInfo | null
  overrides_enabled?: boolean
  redx: RedxPage
  settlements: number
  cases: number
  caseRows: {
    id: number
    reference: string
    stage: string
    case_no: number
    shortage: boolean
    deadline: string | null
    refund: number
    due: number
  }[]
  deliveries: number
  parcels: {
    id: number
    reference: string
    state: string | null
    cod: number
    gross: number | null
    expected: number | null
    handed_over_at:string
    returning_units: number
    missing_units: number
    due: number | null
  }[]
  refunds: number
  paymentReviews: number
  reviews: { id: number; reference: string; original: number; amount: number }[]
  tasks: {
    id: number
    reference: string
    status: string
    due_since: string
    refund_due: number
  }[]
  page: number
  counts: Record<string, number>
  unknown: number
  issues: number
  recent: Row[]
  rows: Row[]
  more: boolean
  order: Order
  item: Item
  choices: Stock[]
  stock: Stock[]
  insights: Report
  rates: Rates | null
  policy: OrderPolicy
  today: {date:string; net:number; delivered:number} | null
  outstanding: number
  overdueRefunds:number
  service: { state: string; title: string; action: string } | null
  settings: Reminders
  settlementDays: number
  reminders: { pending: number; confirmed: number; low: number }
  alerts: { alert: string; count: number; fingerprint: string; read: boolean }[]
}
const data = ref<Page>(),
  screen = ref(''),
  loading = ref(true),
  revision = ref(0)
const stockQuery = ref('')
const lowOnly = ref(false)
const late = ref(false)
const filters = ref({ state: '', source: '', day: '', page: 1, search: '', overdue: false })
const active = computed(() =>
  ['stock', 'item'].includes(screen.value)
    ? 'stock'
    : ['payments', 'settlements'].includes(screen.value)
      ? 'payments'
      : ['home','offers'].includes(screen.value)
        ? 'home'
        : ['insights', 'settings'].includes(screen.value)
          ? screen.value
          : 'orders',
)
const originList = ref(''),
  stockList = ref('/stock')
const queues = [
  ['pending', 'Review new orders', 'Agree details & reserve'],
  ['confirmed', 'Ready to pack', 'Check pieces & quantities'],
  ['packed', 'Handover', 'Record collection by REDX'],
]
let current = location.href,
  sequence = 0
async function load(message = '') {
  const ticket = ++sequence
  current = location.href
  const [, path, id] = location.pathname.split('/')
  screen.value = path || 'home'
  const params = new URLSearchParams(location.search)
  if (['payments', 'deliveries', 'cases', 'settlements'].includes(path))
    originList.value = location.pathname + location.search
  if (path === 'orders') {
    const f = filters.value
    f.state = params.get('state') || ''
    f.source = params.get('source') || ''
    f.day = params.get('day') || ''
    f.page = Number(params.get('page')) || 1
    f.overdue = params.get('overdue') === '1' && ['pending', 'confirmed'].includes(f.state)
    originList.value = location.pathname + location.search
  }
  late.value = path==='payments' && params.get('overdue')==='1'
  if(path === 'stock' && params.has('show')) stockQuery.value=''
  if (path === 'stock') stockList.value = location.pathname + location.search
  lowOnly.value = path === 'stock' && params.get('show') === 'low'
  error.value = ''
  notice.value = message
  loading.value = true
  data.value = undefined
  try {
    const response = await request<Page>('read', {
      screen: screen.value,
      id: Number(id || 0),
      ...(path === 'payments' || path === 'deliveries' || path === 'cases'
        ? { page: Number(params.get('page')) || 1 }
        : {}),
      ...(path === 'orders' ? filters.value : {}),
      ...(late.value ? {overdue:true}:{}),
      ...(path === 'stock' && params.get('show') === 'low' ? { filter: 'low' } : {}),
      ...(path === 'insights'
        ? { ...Object.fromEntries([...params].filter(([k]) => ['period', 'from', 'to', 'source'].includes(k))),page:Number(params.get('page'))||1 }
        : {}),
    })
    if (ticket !== sequence) return
    data.value = response
    revision.value++
    await nextTick()
    if (/^#(payments|review-\d+)$/.test(location.hash)) {
      document.getElementById(location.hash.slice(1))?.focus()
      return
    }
    if (location.hash === '#cases' && document.getElementById('cases')) {
      document.getElementById('cases')?.focus()
      return
    }
    document
      .querySelector<HTMLElement>('#workspace')
      ?.focus({ preventScroll: true })
  } catch (e) {
    if (ticket === sequence)
      warn(
        e instanceof Error && e.message && !e.message.includes('fetch')
          ? e.message
          : 'Couldn’t open this view. Please retry.',
      )
  } finally {
    if (ticket === sequence) loading.value = false
  }
}
function leave() {
  return (
    !busy.value &&
    ((!dirty.value && !locked.value) ||
      confirm(
        locked.value
          ? 'The result is uncertain. Leave and check the saved record?'
          : 'Discard unsaved changes?',
      ))
  )
}
function go(url: string, message = '') {
  if (message) {
    dirty.value = false
  } else if (!leave()) return
  dirty.value = false
  if (locked.value) {
    location.assign(url)
    return
  }
  if (url !== location.pathname + location.search)
    history.pushState(null, '', url)
  window.scrollTo(0, 0)
  void load(message)
}
// Seen state only: the queues and their counts stay until the work is done.
async function markSeen() {
  busy.value = true
  try {
    for (const a of data.value?.alerts.filter((x) => !x.read) || [])
      await request('alert', { alert: a.alert, fingerprint: a.fingerprint })
    void load("Reminders marked seen.")
  } catch {
    warn('Couldn’t update reminders. Please retry.')
  } finally {
    busy.value = false
  }
}
function refresh() {
  go(location.pathname + location.search)
}
function follow(e: MouseEvent) {
  const a = (e.target as HTMLElement).closest('a')
  if (
    !a ||
    e.ctrlKey ||
    e.metaKey ||
    e.shiftKey ||
    e.button ||
    a.target ||
    a.origin !== location.origin ||
    !/^\/(home|orders|order|edit|item|stock|payments|deliveries|cases|settlements|offers|insights|settings)(\/|$)/.test(
      a.pathname,
    )
  )
    return
  e.preventDefault()
  if (a.hash && a.pathname === location.pathname) {
    document.getElementById(a.hash.slice(1))?.focus()
    return
  }
  if (screen.value === 'stock')
    stockList.value = location.pathname + location.search
  if (a.pathname === '/orders' && !a.closest('header') && !a.closest('.save'))
    filters.value.search = ''
  go(a.pathname + a.search + a.hash)
}
function filter(page = 1) {
  const f = filters.value
  const params = new URLSearchParams()
  if (f.day) params.set('day', f.day)
  if (f.source) params.set('source', f.source)
  if (f.state) params.set('state', f.state)
  if (f.overdue && ['pending', 'confirmed'].includes(f.state)) params.set('overdue', '1')
  if (page > 1) params.set('page', String(page))
  go('/orders' + (params.size ? '?' + params : ''))
}
onMounted(() => {
  window.addEventListener('beforeunload', (e) => {
    if (dirty.value || locked.value || busy.value) {
      e.preventDefault()
      e.returnValue = true
    }
  })
  window.addEventListener('pageshow', (e) => {
    if (e.persisted) location.reload()
  })
  window.addEventListener('popstate', () => {
    if (!leave()) {
      history.pushState(null, '', current)
      return
    }
    if (locked.value) return location.reload()
    dirty.value = false
    void load()
  })
  void load()
})
</script>
<template>
  <div class="shell" @click="follow">
    <Nav :active="active" />
    <main class="desk" id="workspace" tabindex="-1">
      <header>
        <a v-if="screen === 'order'" :href="originList || '/orders'"
          >←
          {{
            originList.startsWith('/cases')
              ? 'Returns'
              : originList.startsWith('/deliveries')
                ? 'Deliveries'
                : originList.startsWith('/settlements')
                  ? 'REDX'
                  : originList.startsWith('/payments')
                    ? 'Payments'
                    : 'Orders'
          }}</a
        >
        <a v-else-if="screen === 'item'" :href="stockList">← Stock</a>
        <a
          v-else-if="screen === 'edit'"
          :href="
            data?.order ? '/order/' + data.order.id : originList || '/orders'
          "
          >← Back</a
        >
        <strong v-else>Inverno Studio</strong>
        <a href="/session">Account ↗</a>
      </header>
      <div class="work">
        <div v-if="error" role="alert" tabindex="-1" id="deskError">
          {{ error }}
          <button v-if="locked" @click="retryLast" :disabled="busy">
            {{ signIn ? 'Sign in & retry safely' : 'Retry safely' }}
          </button>
          <a v-else-if="error.includes('Sign in')" href="/sign-in">Sign in</a>
          <button v-else @click="refresh">Refresh</button>
        </div>
        <p role="status" v-if="loading || busy || notice" class="notice">
          {{ loading ? 'Opening Studio…' : busy ? 'Checking…' : notice }}
        </p>
        <fieldset v-if="data" :key="revision" :disabled="busy || locked">
          <template v-if="screen === 'home'">
            <div class="heading welcome">
              <div>
                <small>{{
                  new Date().toLocaleDateString('en-GB', {
                    weekday: 'long',
                    day: 'numeric',
                    month: 'long',
                    timeZone: 'Asia/Dhaka',
                  })
                }}</small>
                <h1>Today in Studio</h1>
              </div>
              <a class="cta" href="/edit">＋ Instagram order</a>
            </div>
            <div class="columns">
              <section>
                <h2>To do</h2>
                <div class="card stack">
                  <p v-if="data.service" class="strip risk" role="status">
                    <span>{{ data.service.title }}<em>{{ data.service.action }}</em></span>
                  </p>
                  <a v-if="data.overdueRefunds" href="/payments?overdue=1" class="strip risk">
                    <span>Overdue refunds</span><b>{{data.overdueRefunds}}</b> ↗
                  </a>
                  <a
                    v-for="[name, url, title, sub] in [
                      ['pending', '/orders?state=pending&overdue=1', 'New orders waiting', 'Over ' + data.settings.pending_hours + 'h · review, nothing is cancelled'],
                      ['confirmed', '/orders?state=confirmed&overdue=1', 'Confirmed, not packed', 'Over ' + data.settings.confirmed_hours + 'h'],
                      ['low', '/stock?show=low', 'Low stock', data.settings.low_stock + ' or fewer available'],
                    ].filter(([n]) => data!.reminders[n as 'pending'])"
                    :key="name"
                    :href="url"
                    class="strip"
                    ><span
                      >{{ title }}<em>{{ sub }}</em></span
                    ><b>{{ data.reminders[name as 'pending'] }}</b>
                    <i v-if="data.alerts.some((a) => a.alert === name && !a.read)" class="new">New</i> ↗</a
                  >
                  <button
                    v-if="data.alerts.some((a) => !a.read)"
                    type="button"
                    class="secondary"
                    @click="markSeen"
                  >
                    Mark reminders seen
                  </button>
                  <a v-if="data.cases" href="/cases" class="strip"
                    ><span
                      >Returns &amp; exchanges<em
                        >Requests, inspections &amp; replacements</em
                      ></span
                    ><b>{{ data.cases }}</b> ↗</a
                  >
                  <a v-if="data.deliveries" href="/deliveries" class="strip">
                    <span
                      >Check deliveries<em
                        >Outcomes, returns &amp; courier cash</em
                      ></span
                    >
                    <b>{{ data.deliveries }}</b> ↗
                  </a>
                  <a
                    v-if="data.settlements"
                    href="/settlements"
                    class="strip risk"
                  >
                    <span
                      >Review REDX collections<em>Overdue or blocked</em></span
                    >
                    <b>{{ data.settlements }}</b> ↗
                  </a>
                  <a v-if="data.paymentReviews" href="/payments" class="strip risk">
                    <span>Check payment recordings</span>
                    <b>{{ data.paymentReviews }}</b> ↗
                  </a>
                  <a v-if="data.refunds" href="/payments" class="strip risk">
                    <span>Refunds due<em>Record completed transfers</em></span>
                    <b>{{ data.refunds }}</b> ↗
                  </a>
                  <a
                    v-if="data.issues"
                    href="/stock?show=issues"
                    class="strip risk"
                    ><span
                      >Stock needs attention<em
                        >Review affected orders</em
                      ></span
                    ><b>{{ data.issues }}</b><i v-if="data.alerts.some(a=>a.alert==='shortage' && !a.read)">New</i> ↗</a
                  >
                  <a
                    v-for="[state, title, sub] in queues"
                    :key="state"
                    :href="'/orders?state=' + state"
                    class="strip"
                    ><span
                      >{{ title }}<em>{{ sub }}</em></span
                    ><b>{{ data.counts[state] || 0 }}</b> ↗</a
                  >
                </div>
                <a v-if="data.unknown" href="/stock?show=unknown" class="strip"
                  >{{ data.unknown }} options need a first count ↗</a
                >
                <a href="/website">Website · Manage products</a>
                <a href="/offers" class="strip">Promotions ↗</a>
                <a href="/payments" class="strip">Payments ↗</a>
                <a href="/insights" class="strip">Insights ↗</a>
                <a href="/settings" class="strip">Settings ↗</a>
              </section>
              <section>
                <div class="split">
                  <h2>Latest requests</h2>
                  <a href="/orders?state=pending">See all</a>
                </div>
                <Orders :rows="data.recent" compact />
                <h2 v-if="data.today">Today · {{data.today.date}} Dhaka</h2>
                <div class="card stack">
                  <p v-if="!data.today" role="alert">Today’s figures need a financial review.</p>
                  <a v-else href="/insights?period=today" class="strip"><span>Delivered orders<em>Net sales {{ data.today.net < 0 ? '−'+money(-data.today.net) : money(data.today.net) }}</em></span><b>{{ data.today.delivered }}</b> ↗</a>
                  <a href="/settlements" class="strip"><span>REDX outstanding now<em>Verified gross awaiting settlement</em></span><b>{{ money(data.outstanding) }}</b> ↗</a>
                </div>
              </section>
            </div>
          </template>
          <template v-if="screen === 'cases'">
            <div class="heading">
              <h1>Returns &amp; exchanges</h1>
              <a href="/orders?state=dispatched">Find a shipment</a>
            </div>
            <div class="card stack">
              <p v-if="!data.caseRows.length">No open cases on this page.</p>
              <a
                v-for="c in data.caseRows"
                class="strip"
                :href="'/order/' + c.id + '#cases'"
              >
                <span
                  ><i class="private">{{ short(c) }}</i> · Case {{ c.case_no
                  }}<em>{{ stages[c.stage] }}</em>
                  <em class="risk" v-if="c.shortage"
                    >Replacement stock shortage</em
                  >
                  <em v-if="c.deadline" class="risk"
                    >Refund {{ money(c.refund) }} by {{ when(c.deadline) }}</em
                  >
                  <em v-if="c.due">Due {{ money(c.due) }}</em></span
                >↗
              </a>
            </div>
            <div class="split">
              <a v-if="data.page > 1" :href="'/cases?page=' + (data.page - 1)"
                >Previous</a
              >
              <a v-if="data.more" :href="'/cases?page=' + (data.page + 1)"
                >Next</a
              >
            </div>
          </template>
          <template v-if="screen === 'deliveries'">
            <div class="heading">
              <h1>Check deliveries</h1>
              <a href="/orders?state=dispatched">All shipments</a>
            </div>
            <div class="card stack">
              <p v-if="!data.parcels.length">No outstanding deliveries here.</p>
              <a
                class="strip"
                v-for="p in data.parcels"
                :key="p.id"
                :href="'/order/' + p.id"
              >
                <span
                  ><i class="private">{{ short(p) }}</i> ·
                  {{
                    !p.state || p.state === 'pending'
                      ? 'Check outcome'
                      : p.state
                  }}
                  <em>Handed over {{when(p.handed_over_at)}}</em>
                  <em v-if="p.returning_units"
                    >{{ p.returning_units }} returning</em
                  >
                  <em v-if="p.missing_units"
                    >{{ p.missing_units }} unresolved</em
                  >
                  <em v-if="p.gross === null">Verify courier collection</em>
                  <em v-else-if="p.gross !== p.expected"
                    >Collected {{ money(p.gross) }} · expected
                    {{ money(p.expected!) }}</em
                  >
                  <em v-if="p.gross !== null && p.due"
                    >Balance {{ money(p.due) }}</em
                  > </span
                >↗
              </a>
            </div>
            <div class="split">
              <a
                v-if="data.page > 1"
                :href="'/deliveries?page=' + (data.page - 1)"
                >Previous</a
              >
              <a v-if="data.more" :href="'/deliveries?page=' + (data.page + 1)"
                >Next</a
              >
            </div>
          </template>
          <Offers
            v-if="screen === 'offers'"
            :offers="data.offers"
            :choices="data.choices"
            :advanced="!!data.advanced"
            :compatibility="data.compatibility ?? null"
            @go="go"
          />
          <Settlements
            v-if="screen === 'settlements'"
            :page="data.redx"
            @saved="go('/settlements', $event)"
          />
          <template v-if="screen === 'payments'">
            <div class="heading">
              <h1>Payments</h1>
              <a class="cta" href="/orders">Find an order</a>
            </div>
            <a class="strip" href="/settlements"
              ><span
                >REDX settlements<em
                  >Bank receipts, differences &amp; costs</em
                ></span
              >
              ↗</a
            >
            <template v-if="data.reviews.length">
              <h2>Check payment recordings</h2>
              <a
                v-for="row in data.reviews"
                :key="row.id + '-' + row.original"
                :href="'/order/' + row.id + '#review-' + row.original"
                class="strip"
              >
                <span><i class="private">{{ short(row) }}</i><em>Check entry {{ row.original }}</em></span>
                <strong>{{ money(row.amount) }} ↗</strong>
              </a>
            </template>
            <h2>{{late ? 'Overdue refunds' : 'Refunds due'}}</h2>
            <a v-if="late" href="/payments">All refunds</a>
            <a href="/deliveries"
              >Check deliveries &amp; courier collections ↗</a
            >
            <div class="card stack">
              <p v-if="!data.tasks.length">No refunds on this page.</p>
              <a
                v-for="task in data.tasks"
                :key="task.id"
                :href="'/order/' + task.id"
                class="strip"
              >
                <span
                  ><i class="private">{{ short(task) }}</i> · {{ task.status }}
                  <em>Due by {{ when(task.due_since) }}</em></span
                >
                <strong>{{ money(task.refund_due) }} ↗</strong>
              </a>
            </div>
            <div class="split">
              <a
                v-if="data.page > 1"
                :href="(late ? '/payments?overdue=1&page=' : '/payments?page=') + (data.page - 1)"
                >Previous</a
              >
              <a v-if="data.more" :href="(late ? '/payments?overdue=1&page=' : '/payments?page=') + (data.page + 1)"
                >Next</a
              >
            </div>
          </template>
          <template v-if="screen === 'orders'">
            <div class="heading">
              <h1>Orders</h1>
              <a class="cta" href="/edit">＋ Instagram order</a>
            </div>
            <div class="split">
              <a href="/deliveries">Check deliveries ↗</a
              ><a href="/cases">Returns &amp; exchanges ↗</a>
            </div>
            <a v-if="filters.overdue" href="/orders" class="strip">Showing waiting orders only · Clear filter</a>
            <form class="filters" @submit.prevent="filter()">
              <label
                >Find an order<input
                  type="search"
                  v-model.trim="filters.search"
                  placeholder="Reference, name or full mobile"
                  autocomplete="off"
                  maxlength="100"
              /></label>
              <label
                >Stage<select v-model="filters.state" @change="filter()">
                  <option value="">All stages</option>
                  <option
                    v-for="s in [
                      'pending',
                      'confirmed',
                      'packed',
                      'dispatched',
                      'cancelled',
                    ]"
                    :value="s"
                  >
                    {{ s }}
                  </option>
                </select></label
              >
              <label
                >Source<select v-model="filters.source" @change="filter()">
                  <option value="">Both</option>
                  <option value="website">Website</option>
                  <option value="instagram">Instagram</option>
                </select></label
              >
              <label
                >Order date<input type="date" v-model="filters.day" /></label
              ><button>Search</button>
            </form>
            <Orders :rows="data.rows" :stage="filters.state" />
            <div class="split" v-if="filters.page > 1 || data.more">
              <button
                :disabled="filters.page <= 1"
                @click="filter(filters.page - 1)"
              >
                Previous</button
              >Page {{ filters.page
              }}<button
                :disabled="!data.more"
                @click="filter(filters.page + 1)"
              >
                Next
              </button>
            </div>
          </template>
          <Detail v-if="screen === 'order'" :order="data.order" @go="go" />
          <Editor
            v-if="screen === 'edit'"
            :order="data.order"
            :choices="data.choices"
            :overrides-enabled="!!data.overrides_enabled"
            @go="go"
          />
          <StockList
            v-if="screen === 'stock'"
            :rows="data.stock"
            v-model:query="stockQuery"
          />
          <Count v-if="screen === 'item'" :item="data.item" @go="go" />
          <p v-if="screen === 'stock' && lowOnly">
            Showing low stock only · <a href="/stock?show=all">Show all stock</a>
          </p>
          <Insights v-if="screen === 'insights'" :report="data.insights" @go="go" />
          <Settings
            v-if="screen === 'settings'"
            :settings="data.settings" :rates="data.rates"
            :policy="data.policy"
            :days="data.settlementDays"
            @go="go"
          />
        </fieldset>
      </div>
    </main>
  </div>
</template>
