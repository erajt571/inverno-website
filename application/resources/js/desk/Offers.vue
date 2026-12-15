<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { dirty, money, poisha, request, run, save, variant, warn, type Stock } from './core'
import { decimal, type Scenario } from '../bag'

type Scope = { products: number[]; skus: number[]; collections: string[] }
type FullScope = Scope & {
  exclude_products: number[]
  exclude_skus: number[]
  exclude_collections: string[]
}
type Kind = 'fixed' | 'percent' | 'delivery' | 'bxgy' | 'mix_match'
type RewardKind = 'percent' | 'fixed'
export type CompatibilityInfo = {
  version: number | null
  pairs: [number, number][]
  declared: [number, number][]
}
export type Offer = Partial<FullScope> & {
  campaign: number
  version: number
  state: string
  effective_state?: string
  live: string | null
  type: Kind
  reward_type?: RewardKind
  name: string
  coupon: boolean
  capacity: number | null
  used: number
  priority: number
  value: number
  spend: number
  quantity?: number
  buy_quantity?: number
  get_quantity?: number
  bundle_quantity?: number
  max_repetitions?: number
  qualifier?: FullScope
  reward?: FullScope
  start: string | null
  end: string | null
}
type Review = {
  best: Scenario[]
  sample: Scenario[]
  matches: number
  used: number
  fingerprint: string
  explanation?: {
    qualified: boolean
    reason: string
    best_note: string
    is_advanced: boolean
  }
}

const { offers, choices, advanced = false, compatibility = null } = defineProps<{
  offers: Offer[]
  choices: Stock[]
  advanced?: boolean
  compatibility?: CompatibilityInfo | null
}>()
const emit = defineEmits<{ go: [string, string] }>()

const templates = computed<[Kind, string, string][]>(() => {
  const base: [Kind, string, string][] = [
    ['percent', 'Percentage off', 'Take a percentage off eligible pieces'],
    ['fixed', 'Fixed saving', 'Take a whole-taka amount off eligible pieces'],
    ['delivery', 'Delivery saving', 'Reduce or waive delivery fee'],
  ]
  if (advanced) {
    base.push(
      ['bxgy', 'Buy X, get Y', 'Reward pieces when customer buys qualifying pieces'],
      ['mix_match', 'Mix & match bundle', 'Save when customer buys a group of eligible pieces'],
    )
  }
  return base
})

const stateLabels: Record<string, string> = {
  draft: 'Draft',
  scheduled: 'Scheduled',
  active: 'Active',
  paused: 'Paused',
  ended: 'Ended',
  exhausted: 'Limit reached',
}

const editing = ref(false)
const selected = ref<Offer>()
const sample = ref<Review>()
const reviewed = ref(false)
const zone = ref('inside')
const items = ref([{ sku: 0, quantity: 1 }])
const available = computed(() => choices.filter((c) => c.balance?.available))
const productOptions = computed(() => [...new Map(choices.map((c) => [c.product, c.name])).entries()])
const collections = computed(() => [...new Set(choices.map((c) => c.collection).filter((s): s is string => !!s))])

const blank = (): Scope => ({ products: [], skus: [], collections: [] })
const scopes = ref<[Scope, Scope]>([blank(), blank()])
const rewardScopes = ref<[Scope, Scope]>([blank(), blank()])
const sameRewardScope = ref(true)

const kind = ref<Kind>('percent')
const rewardKind = ref<RewardKind>('percent')
const benefit = ref('')
const title = ref('')
const code = ref('')
const spend = ref('')
const minimum = ref('')
const buyQty = ref('1')
const getQty = ref('1')
const bundleQty = ref('2')
const maxReps = ref('1')
const capacity = ref('')
const priority = ref('')
const start = ref('')
const end = ref('')

// Compatibility pairing state (published campaigns only).
const publishedOffers = computed(() =>
  offers
    .filter((o) => o.live === 'published')
    .sort((a, b) => a.campaign - b.campaign),
)
const compatOpen = ref(false)
const pairKey = (a: number, b: number) => (a < b ? `${a}:${b}` : `${b}:${a}`)
const selectedPairs = ref<string[]>(
  (compatibility?.declared || []).map(([a, b]) => pairKey(a, b)),
)
const pairCandidates = computed(() => {
  const list: { key: string; a: Offer; b: Offer }[] = []
  const pub = publishedOffers.value
  for (let i = 0; i < pub.length; i++) {
    for (let j = i + 1; j < pub.length; j++) {
      list.push({ key: pairKey(pub[i].campaign, pub[j].campaign), a: pub[i], b: pub[j] })
    }
  }
  return list
})

function saveCompatibility() {
  const pairs: [number, number][] = selectedPairs.value
    .map((k) => k.split(':').map(Number) as [number, number])
    .filter(([a, b]) => Number.isInteger(a) && Number.isInteger(b) && a < b)
  save('compatibility', { pairs }, () =>
    emit('go', '/offers', 'Allowed automatic combinations updated.'),
  )
}

function local(value: string | null) {
  if (!value) return ''
  const date = new Date(value.replace(' ', 'T') + 'Z')
  return new Date(date.getTime() + 6 * 3600000).toISOString().slice(0, 16)
}

function effectiveState(o: Offer) {
  return o.effective_state || (o.state === 'published' ? 'active' : o.state)
}

function description(o: Offer) {
  if (o.type === 'bxgy') {
    const reward = o.reward_type === 'fixed' ? money(o.value) + ' off' : decimal(o.value) + '% off'
    return `Buy ${o.buy_quantity || 1}, get ${o.get_quantity || 1} (${reward}${o.max_repetitions && o.max_repetitions > 1 ? ', up to ' + o.max_repetitions + '×' : ''})`
  }
  if (o.type === 'mix_match') {
    const reward = o.reward_type === 'fixed' ? money(o.value) + ' off per group' : decimal(o.value) + '% off'
    return `Any ${o.bundle_quantity || 2} eligible pieces · ${reward}${o.max_repetitions && o.max_repetitions > 1 ? ' (up to ' + o.max_repetitions + ' groups)' : ''}`
  }
  return o.type === 'percent'
    ? decimal(o.value) + '% off pieces'
    : o.type === 'delivery'
      ? 'Up to ' + money(o.value) + ' off delivery'
      : money(o.value) + ' off pieces'
}

function formatScope(s: Partial<FullScope> | undefined, excluded: boolean) {
  const products = (excluded ? s?.exclude_products : s?.products) || []
  const skus = (excluded ? s?.exclude_skus : s?.skus) || []
  const groups = (excluded ? s?.exclude_collections : s?.collections) || []
  return (
    [
      ...groups,
      ...products.map((id) => choices.find((c) => c.product === id)?.name || 'Product #' + id),
      ...skus.map((id) => {
        const row = choices.find((c) => c.sku === id)
        return row ? row.name + ' · ' + variant(row) : 'Option #' + id
      }),
    ].join(', ') || (excluded ? '' : 'All pieces')
  )
}

function scopeText(o: Offer, excluded: boolean) {
  return formatScope(o.type === 'bxgy' ? o.qualifier : o, excluded)
}

function rewardScopeText(o: Offer, excluded: boolean) {
  return o.type === 'bxgy' ? formatScope(o.reward, excluded) : ''
}

function timing(o: Offer) {
  return (
    (local(o.start).replace('T', ' ') || 'From publication') +
    (o.end ? ' until ' + local(o.end).replace('T', ' ') : ' · no end date')
  )
}

function focus(id: string) {
  void nextTick(() => document.getElementById(id)?.focus())
}

function extractScopes(s: Partial<FullScope> | undefined): [Scope, Scope] {
  return [
    {
      products: [...(s?.products || [])],
      skus: [...(s?.skus || [])],
      collections: [...(s?.collections || [])],
    },
    {
      products: [...(s?.exclude_products || [])],
      skus: [...(s?.exclude_skus || [])],
      collections: [...(s?.exclude_collections || [])],
    },
  ]
}

function edit(o?: Offer) {
  selected.value = o
  editing.value = true
  title.value = o?.name || ''
  kind.value = o?.type || 'percent'
  rewardKind.value = o?.reward_type || 'percent'
  benefit.value = o ? decimal(o.value) : ''
  code.value = ''
  spend.value = o?.spend ? decimal(o.spend) : ''
  minimum.value = String(o?.quantity || '')
  buyQty.value = String(o?.buy_quantity || 1)
  getQty.value = String(o?.get_quantity || 1)
  bundleQty.value = String(o?.bundle_quantity || 2)
  maxReps.value = String(o?.max_repetitions || 1)
  capacity.value = String(o?.capacity || '')
  priority.value = String(o?.priority || '')
  start.value = local(o?.start || null)
  end.value = local(o?.end || null)
  if (o?.type === 'bxgy') {
    scopes.value = extractScopes(o.qualifier)
    rewardScopes.value = extractScopes(o.reward)
    sameRewardScope.value = JSON.stringify(scopes.value) === JSON.stringify(rewardScopes.value)
  } else {
    scopes.value = o ? extractScopes(o) : [blank(), blank()]
    rewardScopes.value = [blank(), blank()]
    sameRewardScope.value = true
  }
  focus('offerName')
}

const identity = (o: Offer) => ({ campaign: o.campaign, version: o.version })

function change(action: string, o: Offer) {
  if (
    action === 'end' &&
    !confirm(
      'End this offer permanently? New orders will stop using it, while existing agreed orders keep their saved terms.',
    )
  )
    return
  save('offer', { action, ...identity(o) }, () => emit('go', '/offers', 'Offer updated.'))
}

const isPercentBenefit = computed(
  () =>
    kind.value === 'percent' ||
    ((kind.value === 'bxgy' || kind.value === 'mix_match') && rewardKind.value === 'percent'),
)

function buildFullScope(pair: [Scope, Scope]): FullScope {
  const [inc, exc] = pair
  return {
    products: inc.products,
    skus: inc.skus,
    collections: inc.collections,
    exclude_products: exc.products,
    exclude_skus: exc.skus,
    exclude_collections: exc.collections,
  }
}

function draft() {
  const value = poisha(benefit.value)
  const threshold = poisha(spend.value || '0')
  if (
    !value ||
    (isPercentBenefit.value ? value > 10000 : value % 100) ||
    threshold === null ||
    threshold % 100
  ) {
    return warn('Use whole taka or a percentage up to 100 with up to two decimals.')
  }
  let rule: Record<string, unknown>
  if (kind.value === 'bxgy') {
    const bq = Number(buyQty.value)
    const gq = Number(getQty.value)
    const mr = Number(maxReps.value)
    if (!Number.isInteger(bq) || bq < 1 || !Number.isInteger(gq) || gq < 1 || !Number.isInteger(mr) || mr < 1) {
      return warn('Enter whole numbers (at least 1) for buy, get, and max times per order.')
    }
    const qualScope = buildFullScope(scopes.value)
    const rewScope = sameRewardScope.value ? qualScope : buildFullScope(rewardScopes.value)
    rule = {
      type: 'bxgy',
      name: title.value,
      reward_type: rewardKind.value,
      value,
      buy_quantity: bq,
      get_quantity: gq,
      max_repetitions: mr,
      spend: threshold,
      priority: Number(priority.value) || 0,
      coupon: code.value,
      start: start.value,
      end: end.value,
      qualifier: qualScope,
      reward: rewScope,
    }
  } else if (kind.value === 'mix_match') {
    const bq = Number(bundleQty.value)
    const mr = Number(maxReps.value)
    if (!Number.isInteger(bq) || bq < 2 || !Number.isInteger(mr) || mr < 1) {
      return warn('Mix & match needs at least 2 pieces per group and at least 1 group limit.')
    }
    rule = {
      type: 'mix_match',
      name: title.value,
      reward_type: rewardKind.value,
      value,
      bundle_quantity: bq,
      max_repetitions: mr,
      spend: threshold,
      priority: Number(priority.value) || 0,
      coupon: code.value,
      start: start.value,
      end: end.value,
      ...buildFullScope(scopes.value),
    }
  } else {
    rule = {
      type: kind.value,
      value,
      name: title.value,
      coupon: code.value,
      ...buildFullScope(scopes.value),
      spend: threshold,
      quantity: Number(minimum.value) || 0,
      priority: Number(priority.value) || 0,
      start: start.value,
      end: end.value,
    }
  }
  const prior = selected.value
  const limit = Number(capacity.value) || null
  save<Pick<Offer, 'campaign' | 'version' | 'state'>>(
    'offer',
    { action: 'draft', rule, capacity: limit, ...(prior ? identity(prior) : {}) },
    (row) => {
      code.value = ''
      dirty.value = false
      preview({
        ...(rule as Partial<Offer>),
        ...row,
        effective_state: 'draft',
        coupon: !!rule.coupon,
        capacity: limit,
        used: prior?.used || 0,
        live: prior?.live || null,
        start: utc(String(rule.start || '')),
        end: utc(String(rule.end || '')),
      } as Offer)
    },
  )
}

const utc = (v: string) => (v ? new Date(v + ':00+06:00').toISOString().slice(0, 19) : null)

function reset() {
  sample.value = undefined
  reviewed.value = false
}

function matchesScope(c: Stock, s: Partial<FullScope> | undefined) {
  const products = s?.products || []
  const skus = s?.skus || []
  const cols = s?.collections || []
  const exProducts = s?.exclude_products || []
  const exSkus = s?.exclude_skus || []
  const exCols = s?.exclude_collections || []
  const included =
    (!skus.length && !products.length && !cols.length) ||
    skus.includes(c.sku) ||
    products.includes(c.product) ||
    cols.includes(c.collection || '')
  const excluded =
    exProducts.includes(c.product) ||
    exSkus.includes(c.sku) ||
    exCols.includes(c.collection || '')
  return included && !excluded
}

function preview(o: Offer) {
  selected.value = o
  editing.value = false
  reset()
  if (o.type === 'bxgy') {
    const qualChoice = available.value.find((c) => matchesScope(c, o.qualifier))
    const rewChoice = available.value.find((c) => matchesScope(c, o.reward))
    const bq = o.buy_quantity || 1
    const gq = o.get_quantity || 1
    if (qualChoice && rewChoice && qualChoice.sku !== rewChoice.sku) {
      items.value = [
        { sku: qualChoice.sku, quantity: bq },
        { sku: rewChoice.sku, quantity: gq },
      ]
    } else {
      items.value = [{ sku: qualChoice?.sku || rewChoice?.sku || 0, quantity: bq + gq }]
    }
  } else if (o.type === 'mix_match') {
    const choice = available.value.find((c) => matchesScope(c, o))
    items.value = [{ sku: choice?.sku || 0, quantity: o.bundle_quantity || 2 }]
  } else {
    const choice = available.value.find((c) => matchesScope(c, o))
    items.value = [{ sku: choice?.sku || 0, quantity: o.quantity || 1 }]
  }
  focus('basket')
}

const basket = () => ({ ...identity(selected.value!), items: items.value, zone: zone.value })

function check() {
  reset()
  run(
    () => request<Review>('sample', basket()),
    (result) => {
      sample.value = result
      focus('offerReview')
    },
  )
}

function publish() {
  if (!sample.value || !reviewed.value) return
  save(
    'offer',
    { ...basket(), action: 'publish', fingerprint: sample.value.fingerprint, reviewed: true },
    () => emit('go', '/offers', 'Offer published in the test shop.'),
  )
}

function scenarioQualified(s: Scenario) {
  return (s.discount || 0) + (s.delivery || 0) > 0 && (!!s.campaign || !!s.campaigns?.length)
}

function bestIncludesSelected(best: Scenario, campaign: number) {
  return best.campaign === campaign || (best.campaigns?.includes(campaign) ?? false)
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
      <h2>1. Choose the commercial outcome</h2>
      <div class="templateGrid">
        <label v-for="[type, text, hint] in templates" :key="type" class="templateChoice">
          <input type="radio" name="kind" v-model="kind" :value="type" />
          <span>
            <strong>{{ text }}</strong>
            <em>{{ hint }}</em>
          </span>
        </label>
      </div>

      <label>
        Offer name
        <input id="offerName" v-model.trim="title" required maxlength="60" placeholder="e.g. Eid Buy 1 Get 1 50% Off" />
      </label>

      <template v-if="kind === 'bxgy'">
        <div class="pair">
          <label>
            Buy quantity
            <input type="number" inputmode="numeric" min="1" max="9998" v-model="buyQty" required />
          </label>
          <label>
            Get quantity
            <input type="number" inputmode="numeric" min="1" max="9998" v-model="getQty" required />
          </label>
        </div>
        <div class="pair">
          <label>
            Reward type
            <select v-model="rewardKind">
              <option value="percent">Percentage off reward piece</option>
              <option value="fixed">Fixed taka off reward piece</option>
            </select>
          </label>
          <label>
            {{ rewardKind === 'percent' ? 'Percentage off (e.g. 50 or 100)' : 'Saving per reward piece (৳)' }}
            <input v-model="benefit" inputmode="decimal" required />
          </label>
        </div>
        <label>
          Max times per order
          <input type="number" inputmode="numeric" min="1" max="999" v-model="maxReps" required />
        </label>
        <p v-if="rewardKind === 'percent'">Savings round up once to the next whole taka.</p>
        <p v-else>Fixed reward stops at the reward piece price.</p>
      </template>

      <template v-else-if="kind === 'mix_match'">
        <div class="pair">
          <label>
            Pieces per group
            <input type="number" inputmode="numeric" min="2" max="9999" v-model="bundleQty" required />
          </label>
          <label>
            Max groups per order
            <input type="number" inputmode="numeric" min="1" max="999" v-model="maxReps" required />
          </label>
        </div>
        <div class="pair">
          <label>
            Saving type
            <select v-model="rewardKind">
              <option value="percent">Percentage off group</option>
              <option value="fixed">Fixed saving per qualifying group (৳)</option>
            </select>
          </label>
          <label>
            {{ rewardKind === 'percent' ? 'Percentage off' : 'Saving per group in taka' }}
            <input v-model="benefit" inputmode="decimal" required />
          </label>
        </div>
        <p v-if="rewardKind === 'percent'">Savings round up once to the next whole taka.</p>
        <p v-else>
          Fixed mix-and-match savings are calculated across all qualifying groups together and stop at the combined eligible subtotal.
        </p>
      </template>

      <template v-else>
        <label>
          {{ kind === 'percent' ? 'Percentage off' : 'Saving in taka' }}
          <input v-model="benefit" inputmode="decimal" required />
        </label>
        <p v-if="kind === 'percent'">Savings round up once to the next whole taka.</p>
        <p v-else>The saving stops at the {{ kind === 'delivery' ? 'delivery fee' : 'eligible subtotal' }}.</p>
      </template>

      <details v-for="(scope, i) in scopes" :key="'q-' + i">
        <summary>
          {{ kind === 'bxgy' ? (i ? 'Exclude qualifying pieces' : 'Qualifying pieces') : (i ? 'Exclude pieces' : 'Applies to') }} ·
          {{ scope.products.length + scope.skus.length + scope.collections.length || (i ? 'None' : 'All pieces') }}
        </summary>
        <p>Any selection matches. Exclusions always win.</p>
        <div class="pick">
          <template v-if="collections.length">
            <strong>Collections</strong>
            <label v-for="name in collections" :key="'qc-' + i + '-' + name">
              <input v-model="scope.collections" type="checkbox" :value="name" /> {{ name }}
            </label>
          </template>
          <strong>Products</strong>
          <label v-for="[id, name] in productOptions" :key="'qp-' + i + '-' + id">
            <input v-model="scope.products" type="checkbox" :value="id" /> {{ name }}
          </label>
          <strong>Individual options</strong>
          <label v-for="c in choices" :key="'qs-' + i + '-' + c.sku">
            <input v-model="scope.skus" type="checkbox" :value="c.sku" /> {{ c.name }} · {{ variant(c) }}
          </label>
        </div>
      </details>

      <template v-if="kind === 'bxgy'">
        <label>
          <input type="checkbox" v-model="sameRewardScope" />
          Reward applies to the same eligible pieces
        </label>
        <template v-if="!sameRewardScope">
          <details v-for="(scope, i) in rewardScopes" :key="'r-' + i">
            <summary>
              {{ i ? 'Exclude reward pieces' : 'Reward pieces' }} ·
              {{ scope.products.length + scope.skus.length + scope.collections.length || (i ? 'None' : 'All pieces') }}
            </summary>
            <p>Choose which pieces receive the reward discount. Exclusions always win.</p>
            <div class="pick">
              <template v-if="collections.length">
                <strong>Collections</strong>
                <label v-for="name in collections" :key="'rc-' + i + '-' + name">
                  <input v-model="scope.collections" type="checkbox" :value="name" /> {{ name }}
                </label>
              </template>
              <strong>Products</strong>
              <label v-for="[id, name] in productOptions" :key="'rp-' + i + '-' + id">
                <input v-model="scope.products" type="checkbox" :value="id" /> {{ name }}
              </label>
              <strong>Individual options</strong>
              <label v-for="c in choices" :key="'rs-' + i + '-' + c.sku">
                <input v-model="scope.skus" type="checkbox" :value="c.sku" /> {{ c.name }} · {{ variant(c) }}
              </label>
            </div>
          </details>
        </template>
      </template>
    </section>

    <section class="card">
      <h2>2. Conditions &amp; schedule</h2>
      <label>
        Coupon code · optional
        <input v-model.trim="code" maxlength="32" autocomplete="off" pattern="[A-Za-z0-9_\-]{1,32}" placeholder="Leave blank for automatic offer" />
      </label>
      <p v-if="selected?.coupon" class="risk">
        For privacy, re-enter the private code. A blank code makes this version automatic.
      </p>
      <details :open="!!selected">
        <summary>Minimums, dates &amp; limits</summary>
        <label>
          Minimum eligible spend in taka
          <input type="number" inputmode="numeric" min="0" v-model="spend" />
        </label>
        <label v-if="kind !== 'bxgy' && kind !== 'mix_match'">
          Minimum eligible pieces
          <input type="number" inputmode="numeric" min="1" max="9999" v-model="minimum" />
        </label>
        <p>Asia/Dhaka time. Leave blank to start on publication or run without an end date.</p>
        <label>Starts at<input type="datetime-local" v-model="start" /></label>
        <label>Ends before<input type="datetime-local" v-model="end" /></label>
        <label>
          Confirmed order limit
          <input type="number" inputmode="numeric" min="1" max="2147483647" :disabled="!!selected" v-model="capacity" />
        </label>
        <p>Shared across versions. Cancelling before dispatch restores a spot.</p>
        <label>
          Priority for equal savings
          <input type="number" inputmode="numeric" min="0" max="9999" v-model="priority" />
        </label>
        <p>Higher wins. Equal priorities favour the earlier campaign.</p>
      </details>
      <button class="primary full">Save draft &amp; preview</button>
    </section>
  </form>

  <div class="columns creator" v-else-if="selected">
    <form class="card" @submit.prevent="check" @input="reset" @change="reset">
      <h2 id="basket" tabindex="-1">Try a sample basket</h2>
      <p>Draft saved. Server preview checks exact eligibility without reserving stock.</p>
      <div v-for="(item, i) in items" :key="i" class="sampleLine">
        <label>
          Piece
          <select v-model="item.sku" required>
            <option disabled :value="0">Choose a piece</option>
            <option v-for="c in available" :key="c.sku" :value="c.sku">
              {{ c.name }} · {{ variant(c) }} · {{ money(c.price) }}
            </option>
          </select>
        </label>
        <label>
          Quantity
          <input type="number" inputmode="numeric" required min="1" max="9999" v-model.number="item.quantity" />
        </label>
        <button v-if="items.length > 1" type="button" @click="items.splice(i, 1); reset()">Remove</button>
      </div>
      <button type="button" @click="items.push({ sku: 0, quantity: 1 }); reset()">Add another piece</button>
      <label>
        Delivery area
        <select v-model="zone">
          <option value="inside">Inside Dhaka</option>
          <option value="outside">Outside Dhaka</option>
        </select>
      </label>
      <button class="primary full">Preview price</button>
    </form>

    <section class="card">
      <h2 id="offerReview" tabindex="-1">{{ selected.name }}</h2>
      <p>{{ description(selected) }} · {{ selected.coupon ? 'Private coupon' : 'Automatic' }}</p>
      <p>{{ timing(selected) }} · Dhaka · priority {{ selected.priority }}</p>
      <p v-if="selected.quantity || selected.spend">
        Minimum {{ selected.quantity || 1 }} eligible {{ (selected.quantity || 1) > 1 ? 'pieces' : 'piece' }}
        <span v-if="selected.spend"> · {{ money(selected.spend) }}</span>
      </p>
      <p v-else-if="selected.type !== 'bxgy' && selected.type !== 'mix_match'">No minimum spend or quantity.</p>
      <p>{{ selected.type === 'bxgy' ? 'Qualifying' : 'Eligible' }} · {{ scopeText(selected, false) }}</p>
      <p v-if="scopeText(selected, true)">Excluded · {{ scopeText(selected, true) }}</p>
      <p v-if="selected.type === 'bxgy'">Reward · {{ rewardScopeText(selected, false) }}</p>
      <p v-if="selected.type === 'bxgy' && rewardScopeText(selected, true)">
        Reward excluded · {{ rewardScopeText(selected, true) }}
      </p>
      <p>{{ selected.used }} confirmed · {{ selected.capacity ? 'limit of ' + selected.capacity : 'no limit' }}</p>
      <p v-if="selected.live === 'published'">
        The prior version stays published until you replace it. Existing agreed orders stay protected.
      </p>
      <button @click="edit(selected)">Edit draft</button>

      <template v-if="sample">
        <h3>Authoritative sample result</h3>
        <p :class="sample.explanation?.qualified === false || !scenarioQualified(sample.sample[0]) ? 'risk' : 'notice'">
          {{ sample.explanation?.reason || (scenarioQualified(sample.sample[0]) ? 'Offer applies to this basket.' : 'No saving on this sample basket.') }}
        </p>
        <template v-if="scenarioQualified(sample.sample[0])">
          <template v-if="sample.sample[0].lines?.length">
            <div class="strip" v-for="l in sample.sample[0].lines" :key="l.sku + '-' + l.edition">
              <span>
                {{ choices.find((c) => c.sku === l.sku)?.name || 'Option #' + l.sku }} × {{ l.qty }}
                <em v-if="l.discount">Was {{ money(l.gross) }} · Save {{ money(l.discount) }}</em>
              </span>
              {{ money(l.net) }}
            </div>
          </template>
          <template v-else>
            <div class="strip" v-for="u in sample.sample[0].units" :key="u.sku + '-' + u.edition">
              <span>
                {{ choices.find((c) => c.sku === u.sku)?.name }}
                <em v-if="u.extra">{{ u.extra }} × {{ money(u.price - 100) }}</em>
                <em v-if="u.qty > u.extra">{{ u.qty - u.extra }} × {{ money(u.price) }}</em>
              </span>
              {{ money(u.price * u.qty - u.extra * 100) }}
            </div>
          </template>
          <div class="split">
            Merchandise after discount <span>{{ money(sample.sample[0].net) }}</span>
          </div>
          <div class="split">
            Delivery ({{ sample.sample[0].delivery ? 'saved ' + money(sample.sample[0].delivery) : 'standard' }})
            <span>{{ money(sample.sample[0].fee) }}</span>
          </div>
          <p class="split total">
            With this offer <strong>{{ money(sample.sample[0].total) }}</strong>
          </p>
          <p v-if="sample.explanation?.best_note">{{ sample.explanation.best_note }}</p>
          <p v-if="!bestIncludesSelected(sample.best[0], selected.campaign)" class="risk">
            Live shop best price on this basket is {{ money(sample.best[0].total) }}.
          </p>
          <p v-if="selected.capacity && sample.used >= selected.capacity" class="risk">
            Limit reached. No new spot available.
          </p>
          <label>
            <input type="checkbox" v-model="reviewed" />
            I checked the saving, sample prices, conditions and dates.
          </label>
          <button class="primary full" :disabled="!reviewed" @click="publish">Publish offer</button>
        </template>
      </template>
    </section>
  </div>

  <template v-else>
    <p>
      {{
        advanced
          ? 'Customers automatically receive the best eligible offer or allowed combination. Pending orders do not reserve a redemption spot.'
          : 'Customers get the best single offer. Pending orders do not reserve a spot.'
      }}
    </p>
    <p>Pausing or ending an offer never cancels savings already agreed on existing orders.</p>

    <section v-if="advanced && publishedOffers.length >= 2" class="card">
      <details :open="compatOpen" @toggle="compatOpen = ($event.target as HTMLDetailsElement).open">
        <summary>
          Allowed automatic combinations · {{ compatibility?.pairs.length || 0 }} active
        </summary>
        <p>
          By default, offers do not stack. Only tick specific pairs you want to combine automatically (for example, a piece offer plus free delivery). Unrestricted stacking is blocked automatically.
        </p>
        <div class="pick">
          <label v-for="p in pairCandidates" :key="p.key">
            <input type="checkbox" v-model="selectedPairs" :value="p.key" />
            <span>
              <strong>#{{ p.a.campaign }} {{ p.a.name }}</strong> + <strong>#{{ p.b.campaign }} {{ p.b.name }}</strong>
              <em>{{ description(p.a) }} + {{ description(p.b) }}</em>
            </span>
          </label>
        </div>
        <button type="button" class="primary full" @click="saveCompatibility">
          Save allowed combinations
        </button>
      </details>
    </section>

    <p v-if="!offers.length">
      Choose a percentage, fixed saving, delivery benefit{{ advanced ? ', Buy X Get Y or Mix & match' : '' }} to create your first offer.
    </p>

    <section class="card" v-for="o in offers" :key="o.campaign">
      <div class="split">
        <small>#{{ o.campaign }} · version {{ o.version }}</small>
        <strong class="pill">{{ stateLabels[effectiveState(o)] || effectiveState(o) }}</strong>
      </div>
      <h2>{{ o.name }}</h2>
      <p>{{ description(o) }} · {{ o.coupon ? 'Private coupon' : 'Automatic' }}</p>
      <p>{{ timing(o) }} · Dhaka</p>
      <p>{{ o.used }} confirmed {{ o.capacity ? 'of ' + o.capacity : '· no limit' }}</p>
      <p v-if="o.state === 'draft' && o.live === 'published'">
        Previous version stays published until this draft is published.
      </p>
      <div class="actions">
        <button v-if="o.state === 'draft'" class="primary" @click="preview(o)">Preview draft</button>
        <button v-if="o.live === 'published'" @click="change('pause', o)">Pause</button>
        <button v-if="o.state === 'paused'" class="primary" @click="change('resume', o)">Resume</button>
        <button v-if="o.state !== 'ended'" @click="edit(o)">
          {{ o.state === 'draft' ? 'Edit draft' : 'New version' }}
        </button>
        <button v-if="o.state !== 'ended'" @click="change('end', o)">End</button>
      </div>
    </section>
  </template>
</template>

<style scoped>
.templateGrid {
  display: grid;
  gap: 8px;
  margin-bottom: 14px;
}
.templateChoice {
  display: flex !important;
  align-items: flex-start;
  gap: 10px;
  padding: 12px;
  border: 1px solid #dddcd3;
  border-radius: 10px;
  cursor: pointer;
  min-height: 48px;
  margin: 0 !important;
}
.templateChoice:has(input[type='radio']:checked) {
  background: #eff1eb;
  border-color: #414b36;
}
.creator input[type='radio'] {
  display: inline-block;
  width: 1.15rem;
  height: 1.15rem;
  min-height: 0;
  margin-top: 2px;
  flex-shrink: 0;
  accent-color: #414b36;
}
.creator label {
  display: block;
  margin: 14px 0;
}
.creator select,
.creator input {
  max-width: 100%;
  min-width: 0;
}
.creator .pick {
  max-height: 19rem;
  overflow: auto;
  padding: 8px;
}
.creator .pick label {
  margin: 0;
  min-height: 44px;
  padding: 10px 0;
}
.creator summary {
  padding: 12px 0;
  cursor: pointer;
}
.sampleLine {
  border-bottom: 1px solid var(--line);
  padding-bottom: 8px;
  margin-bottom: 10px;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
</style>
