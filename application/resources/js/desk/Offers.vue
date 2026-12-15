<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { dirty, money, poisha, request, run, save, variant, warn, type Stock } from './core'
import { decimal, type Scenario } from '../bag'

type Scope = { products: number[]; skus: number[]; collections: string[] }
type Kind = 'fixed' | 'percent' | 'delivery'
export type Offer = Scope & {
  campaign: number
  version: number
  state: string
  live: string | null
  type: Kind
  name: string
  coupon: boolean
  capacity: number | null
  used: number
  priority: number
  value: number
  spend: number
  quantity: number
  start: string | null
  end: string | null
  exclude_products: number[]
  exclude_skus: number[]
  exclude_collections: string[]
}
type Review = {
  best: Scenario[]
  sample: Scenario[]
  matches: number
  used: number
  fingerprint: string
}
const { offers, choices } = defineProps<{ offers: Offer[]; choices: Stock[] }>()
const emit = defineEmits<{ go: [string, string] }>()
const templates: [Kind, string][] = [
  ['percent', 'Percentage off'],
  ['fixed', 'Fixed saving'],
  ['delivery', 'Delivery saving'],
]
const editing = ref(false)
const selected = ref<Offer>()
const sample = ref<Review>()
const reviewed = ref(false)
const zone = ref('inside')
const items = ref([{sku: 0, quantity: 1}])
const available = computed(() => choices.filter(c => c.balance?.available))
const productOptions = computed(() => [...new Map(choices.map(c => [c.product, c.name])).entries()])
const collections = computed(() => [...new Set(choices.map(c => c.collection).filter((s): s is string => !!s))])
const blank = (): Scope => ({products: [], skus: [], collections: []})
const scopes = ref([blank(), blank()])
const kind = ref<Kind>('percent')
const benefit = ref('')
const title = ref('')
const code = ref('')
const spend = ref('')
const minimum = ref('')
const capacity = ref('')
const priority = ref('')
const start = ref('')
const end = ref('')
function local(value: string | null) {
  if (!value) return ''
  const date = new Date(value.replace(' ', 'T') + 'Z')
  return new Date(date.getTime() + 6 * 3600000).toISOString().slice(0, 16)
}
function description(o: Offer) {
  return o.type === 'percent' ? decimal(o.value) + '% off pieces'
    : o.type === 'delivery' ? 'Up to ' + money(o.value) + ' off delivery' : money(o.value) + ' off pieces'
}
function scopeText(o: Offer, excluded: boolean) {
  const products = excluded ? o.exclude_products : o.products
  const skus = excluded ? o.exclude_skus : o.skus
  const groups = excluded ? o.exclude_collections : o.collections
  return [...groups, ...products.map(id => choices.find(c=>c.product === id)?.name || 'Product #' + id),
    ...skus.map(id => {
      const row = choices.find(c=>c.sku === id)
      return row ? row.name + ' · ' + variant(row) : 'Option #' + id
    })].join(', ') || (excluded ? '' : 'All pieces')
}
function timing(o: Offer) {
  return (local(o.start).replace('T', ' ') || 'From publication') +
    (o.end ? ' until ' + local(o.end).replace('T', ' ') : ' · no end date')
}
function focus(id: string) {
  void nextTick(() => document.getElementById(id)?.focus())
}
function edit(o?: Offer) {
  selected.value = o
  editing.value = true
  title.value = o?.name || ''
  kind.value = o?.type || 'percent'
  benefit.value = o ? decimal(o.value) : ''
  code.value = ''
  spend.value = o?.spend ? decimal(o.spend) : ''
  minimum.value = String(o?.quantity || '')
  capacity.value = String(o?.capacity || '')
  priority.value = String(o?.priority || '')
  start.value = local(o?.start || null)
  end.value = local(o?.end || null)
  scopes.value = o ? [
    { products: [...o.products], skus: [...o.skus], collections: [...o.collections] },
    { products: [...o.exclude_products], skus: [...o.exclude_skus], collections: [...o.exclude_collections] }
  ] : [blank(), blank()]
  focus('offerName')
}
const identity = (o: Offer) => ({ campaign: o.campaign, version: o.version })
function change(action: string, o: Offer) {
  if (action === 'end' && !confirm('End this campaign permanently? Existing submitted offers stay on their orders.')) return
  save('offer', { action, ...identity(o) }, () => emit('go', '/offers', 'Campaign updated.'))
}
function draft() {
  const value = poisha(benefit.value)
  const threshold = poisha(spend.value || '0')
  if (!value || (kind.value === 'percent' ? value > 10000 : value % 100) ||
    threshold === null || threshold % 100) return warn('Use whole taka or a percentage up to 100 with up to two decimals.')
  const [include, exclude] = scopes.value
  const rule = {
    type: kind.value, value, name: title.value, coupon: code.value, ...include,
    exclude_products: exclude.products, exclude_skus: exclude.skus, exclude_collections: exclude.collections,
    spend: threshold, quantity: Number(minimum.value), priority: Number(priority.value), start: start.value, end: end.value,
  }
  const prior = selected.value
  const limit = Number(capacity.value) || null
  save<Pick<Offer,'campaign'|'version'|'state'>>('offer',
    { action: 'draft', rule, capacity: limit, ...(prior ? identity(prior) : {}) },
    (row) => {
      code.value = ''
      dirty.value = false
      preview({ ...rule, ...row, coupon: !!rule.coupon, capacity: limit, used: prior?.used || 0,
        live: prior?.live || null, start: utc(rule.start), end: utc(rule.end) })
    })
}
const utc = (v: string) => v ? new Date(v + ':00+06:00').toISOString().slice(0, 19) : null
function reset() {
  sample.value = undefined
  reviewed.value = false
}
function preview(o: Offer) {
  selected.value = o
  editing.value = false
  reset()
  const choice = available.value.find(c =>
    (!o.skus.length && !o.products.length && !o.collections.length ||
      o.skus.includes(c.sku) || o.products.includes(c.product) || o.collections.includes(c.collection || '')) &&
    !o.exclude_products.includes(c.product) && !o.exclude_skus.includes(c.sku) && !o.exclude_collections.includes(c.collection || ''))
  items.value = [{sku: choice?.sku || 0, quantity: o.quantity || 1}]
  focus('basket')
}
const basket = () => ({ ...identity(selected.value!), items: items.value, zone: zone.value })
function check() {
  reset()
  run(() => request<Review>('sample', basket()), result => {
    sample.value = result
    focus('offerReview')
  })
}
function publish() {
  if (!sample.value || !reviewed.value) return
  save('offer', { ...basket(), action: 'publish', fingerprint: sample.value.fingerprint, reviewed: true },
    () => emit('go', '/offers', 'Offer published in the test shop.'))
}
</script>

<template>
  <small>Studio · Test shop only</small>
  <div class="split heading">
    <h1>Promotions</h1>
    <button v-if="!editing && !selected" class="primary" @click="edit()">New offer</button>
    <a v-else href="/offers">All offers</a>
  </div>
  <form v-if="editing" class="columns creator" autocomplete="off" @input="dirty = true" @submit.prevent="draft">
    <section class="card">
      <h2>Choose a saving</h2>
      <label v-for="[type, text] in templates" :key="type">
        <input type="radio" name="kind" v-model="kind" :value="type" /> {{ text }}
      </label>
      <label>Offer name<input id="offerName" v-model.trim="title" required maxlength="60" /></label>
      <label>{{ kind === 'percent' ? 'Percentage off' : 'Saving in taka' }}
        <input v-model="benefit" inputmode="decimal" required />
      </label>
      <p v-if="kind === 'percent'">Savings round up once to the next whole taka.</p>
      <p v-else>The saving stops at the {{ kind === 'delivery' ? 'delivery fee' : 'eligible subtotal' }}.</p>
      <details v-for="(scope, i) in scopes" :key="i">
        <summary>{{ i ? 'Exclude pieces' : 'Applies to' }} ·
          {{ scope.products.length + scope.skus.length + scope.collections.length || (i ? 'None' : 'All pieces') }}
        </summary>
        <p>Any selection matches. Exclusions always win.</p>
        <div class="pick">
          <strong>Collections</strong>
          <label v-for="name in collections"><input v-model="scope.collections" type="checkbox" :value="name" /> {{ name }}</label>
          <strong>Products</strong>
          <label v-for="[id, name] in productOptions"><input v-model="scope.products" type="checkbox" :value="id" /> {{ name }}</label>
          <strong>Individual options</strong>
          <label v-for="c in choices"><input v-model="scope.skus" type="checkbox" :value="c.sku" /> {{ c.name }} · {{ variant(c) }}</label>
        </div>
      </details>
    </section>
    <section class="card">
      <h2>Conditions</h2>
      <label>Coupon · optional<input v-model.trim="code" maxlength="32" autocomplete="off" pattern="[A-Za-z0-9_\-]{1,32}" /></label>
      <p v-if="selected?.coupon" class="risk">For privacy, re-enter the private code. A blank code makes this version automatic.</p>
      <details :open="!!selected">
        <summary>Minimums, dates & limits</summary>
        <label>Eligible spend in taka<input type="number" min="0" v-model="spend" /></label>
        <label>Eligible pieces<input type="number" min="1" max="9999" v-model="minimum" /></label>
        <p>Dhaka time. Leave blank to start on publication or run without an end.</p>
        <label>Starts at<input type="datetime-local" v-model="start" /></label>
        <label>Ends before<input type="datetime-local" v-model="end" /></label>
        <label>Confirmed order limit<input type="number" min="1" max="2147483647" :disabled="!!selected" v-model="capacity" /></label>
        <p>Shared across versions. Cancelling before dispatch restores a spot.</p>
        <label>Priority for equal savings<input type="number" min="0" max="9999" v-model="priority" /></label>
        <p>Higher wins. Equal priorities favour the earlier campaign.</p>
      </details>
      <button class="primary full">Save draft & preview</button>
    </section>
  </form>
  <div class="columns creator" v-else-if="selected">
    <form class="card" @submit.prevent="check" @input="reset" @change="reset">
      <h2 id="basket" tabindex="-1">Try a basket</h2>
      <p>Draft saved. Preview uses available pieces without reserving stock.</p>
      <div v-for="(item,i) in items" :key="i">
        <label>Piece<select v-model="item.sku" required>
          <option disabled :value="0">Choose a piece</option>
          <option v-for="c in available" :value="c.sku">{{ c.name }} · {{ variant(c) }} · {{ money(c.price) }}</option>
        </select></label>
        <label>Quantity<input type="number" required min="1" max="9999" v-model.number="item.quantity" /></label>
        <button v-if="items.length>1" type="button" @click="items.splice(i,1); reset()">Remove</button>
      </div>
      <button type="button" @click="items.push({sku:0,quantity:1}); reset()">Add another piece</button>
      <label>Delivery<select v-model="zone"><option value="inside">Inside Dhaka</option><option value="outside">Outside Dhaka</option></select></label>
      <button class="primary full">Preview price</button>
    </form>
    <section class="card">
      <h2 id="offerReview" tabindex="-1">{{ selected.name }}</h2>
      <p>{{ description(selected) }} · {{ selected.coupon ? 'Private coupon' : 'Automatic' }}</p>
      <p>{{ timing(selected) }} · Dhaka · priority {{ selected.priority }}</p>
      <p v-if="selected.quantity || selected.spend">Minimum {{ selected.quantity || 1 }} eligible {{ selected.quantity > 1 ? 'pieces' : 'piece' }} · {{ money(selected.spend) }}</p>
      <p v-else>No minimum spend or quantity.</p>
      <p>Eligible · {{ scopeText(selected, false) }}</p>
      <p v-if="scopeText(selected, true)">Excluded · {{ scopeText(selected, true) }}</p>
      <p>{{ selected.used }} confirmed · {{ selected.capacity ? 'limit of ' + selected.capacity : 'no limit' }}</p>
      <p v-if="selected.live === 'published'">The prior version stays published until you replace it.</p>
      <button @click="edit(selected)">Edit draft</button>
      <template v-if="sample">
        <h3>Sample at the next valid time</h3>
        <p v-if="!sample.sample[0].campaign" class="risk">No saving here. Check the basket, exclusions and minimums.</p>
        <template v-else>
          <div class="strip" v-for="u in sample.sample[0].units">
            <span>{{ choices.find(c=>c.sku===u.sku)?.name }}
              <em v-if="u.extra">{{ u.extra }} × {{ money(u.price-100) }}</em>
              <em v-if="u.qty>u.extra">{{ u.qty-u.extra }} × {{ money(u.price) }}</em>
            </span>{{ money(u.price*u.qty-u.extra*100) }}
          </div>
          <p>Delivery {{ money(sample.sample[0].fee) }} · Save {{ money(sample.sample[0].discount + sample.sample[0].delivery) }}</p>
          <p class="split total">With this offer <strong>{{ money(sample.sample[0].total) }}</strong></p>
          <p v-if="sample.matches>1">{{ sample.matches }} offers match. Only the best applies.</p>
          <p v-if="sample.best[0].campaign !== selected.campaign" class="risk">{{ sample.best[0].campaign ? 'Offer #' + sample.best[0].campaign + ' wins.' : 'No available offer.' }} Customer pays {{ money(sample.best[0].total) }}.</p>
          <p v-if="selected.capacity && sample.used>=selected.capacity">Limit reached. No new spot available.</p>
          <label><input type="checkbox" v-model="reviewed" /> I checked the saving, conditions and dates.</label>
          <button class="primary full" :disabled="!reviewed" @click="publish">Publish offer</button>
        </template>
      </template>
    </section>
  </div>
  <template v-else>
    <p>Customers get the best single offer. Pending orders don’t reserve a spot.</p>
    <p v-if="!offers.length">Choose a percentage, fixed saving or delivery benefit to try your first offer.</p>
    <section class="card" v-for="o in offers" :key="o.campaign">
      <small>#{{ o.campaign }} · {{ o.state }} · version {{ o.version }}</small>
      <h2>{{ o.name }}</h2>
      <p>{{ description(o) }} · {{ o.coupon ? 'Private coupon' : 'Automatic' }}</p>
      <p>{{ timing(o) }} · Dhaka</p>
      <p>{{ o.used }} confirmed {{ o.capacity ? 'of ' + o.capacity : '· no limit' }}</p>
      <p v-if="o.state==='draft' && o.live==='published'">Previous version still published.</p>
      <button v-if="o.state==='draft'" @click="preview(o)">Preview draft</button>
      <button v-if="o.live==='published'" @click="change('pause',o)">Pause</button>
      <button v-if="o.state==='paused'" @click="change('resume',o)">Resume</button>
      <button v-if="o.state!=='ended'" @click="edit(o)">{{ o.state==='draft' ? 'Edit draft' : 'New version' }}</button>
      <button v-if="o.state!=='ended'" @click="change('end',o)">End</button>
    </section>
  </template>
</template>

<style scoped>
.creator input[type=radio] { display: inline-block; width: 1.1rem; height: 1.1rem; min-height: 0; margin-right: 8px; vertical-align: middle; accent-color: #414b36; }
.creator label:has(input[type=radio]) { padding: 10px; border: 1px solid #dddcd3; border-radius: 8px; cursor: pointer; }
.creator label:has(input[type=radio]:checked) { background: #eff1eb; border-color: #414b36; }
.creator label { display: block; margin: 14px 0; }
.creator select, .creator input { max-width: 100%; min-width: 0; }
.creator .pick { max-height: 19rem; overflow: auto; padding: 8px; }
.creator .pick label { margin: 0; min-height: 44px; padding: 10px 0; }
.creator summary { padding: 12px 0; cursor: pointer; }
</style>
