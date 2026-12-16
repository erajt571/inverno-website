<script setup lang="ts">
import { computed, ref, reactive, nextTick } from 'vue'
import {
  command,
  money,
  poisha,
  variant,
  when,
  request,
  run,
  save,
  dirty,
  warn,
  error,
  type Order,
  type Stock,
  type Quote,
  type Contact,
  type OverrideOptions,
} from './core'
import Summary from './Summary.vue'

type OfferMode = 'preserve' | 'automatic' | 'alternative' | 'discretionary'

const { order, choices, overridesEnabled = false } = defineProps<{
  order?: Order
  choices: Stock[]
  overridesEnabled?: boolean
}>()
const emit = defineEmits<{ go: [string, string] }>()

const reasonLabels: Record<string, string> = {
  customer_request: 'Customer request',
  loyalty_goodwill: 'Loyalty or goodwill',
  price_match: 'Price match',
  bundle_adjustment: 'Bundle or mix adjustment',
  service_recovery: 'Service recovery',
  other: 'Other reason',
}

const isInstagram = computed(() => !order || order.source === 'instagram')
const canOverride = computed(() => isInstagram.value && overridesEnabled)

const contact = reactive<Contact>({
  ...(order?.contact || {
    name: '',
    phone: '',
    district: '',
    area: '',
    address: '',
    note: '',
  }),
})
const coupon = ref('')
const reprice = ref(false)
const zone = ref(order?.terms.zone || 'unknown')
const items = ref<{ sku: number; quantity: number }[]>([])
for (const line of order?.lines || []) {
  const prior = items.value.find((i) => i.sku === line.sku_id)
  if (prior) prior.quantity += line.quantity
  else items.value.push({ sku: line.sku_id, quantity: line.quantity })
}
const original = JSON.stringify({
  contact,
  items: items.value,
  zone: zone.value,
})

// D3 override authoring state (automatic/preserve is always default).
const offerPanelOpen = ref(false)
const offerMode = ref<OfferMode>(order ? 'preserve' : 'automatic')
const selectedAlternative = ref<number | null>(null)
const discretionaryTaka = ref('')
const reasonCode = ref('customer_request')
const reasonDetail = ref('')
const lastOptions = ref<OverrideOptions | null>(null)

const quote = ref<Quote>()
const agreement = ref(false)
const higherPayableAgreed = ref(false)
const deliveryLossAgreed = ref(false)
const selection = ref(0)
const query = ref('')

const options = computed(() =>
  choices.filter(
    (c) =>
      !items.value.some((i) => i.sku === c.sku) &&
      (c.name + ' ' + variant(c))
        .toLowerCase()
        .includes(query.value.trim().toLowerCase()),
  ),
)

const activeOptions = computed<OverrideOptions | null>(
  () => quote.value?.override_options ?? lastOptions.value,
)

const isLiveOverride = computed(
  () => !!quote.value?.override && !quote.value.override.is_preserved,
)
const isPreservedOverride = computed(
  () => !!quote.value?.override && quote.value.override.is_preserved,
)

const canSubmit = computed(() => {
  if (!quote.value || !agreement.value) return false
  if (isLiveOverride.value && quote.value.override) {
    if (
      quote.value.override.requires_higher_payable_acknowledgment &&
      !higherPayableAgreed.value
    )
      return false
    if (
      quote.value.override.requires_delivery_benefit_loss_acknowledgment &&
      !deliveryLossAgreed.value
    )
      return false
  }
  return true
})

function option(sku: number) {
  return (
    choices.find((c) => c.sku === sku) ||
    order!.lines.find((l) => l.sku_id === sku)!
  )
}

function resetConsents() {
  agreement.value = false
  higherPayableAgreed.value = false
  deliveryLossAgreed.value = false
}

function reviseOffer() {
  quote.value = undefined
  resetConsents()
  dirty.value = true
}

function revise() {
  quote.value = undefined
  lastOptions.value = null
  selectedAlternative.value = null
  resetConsents()
  dirty.value = true
}

function removeItem(index: number) {
  items.value.splice(index, 1)
  revise()
}

function add() {
  if (!selection.value) return
  items.value.push({ sku: selection.value, quantity: 1 })
  selection.value = 0
  query.value = ''
  revise()
}

function buildOverridePayload(forCommit: boolean): Record<string, unknown> | undefined {
  if (!canOverride.value) return undefined
  if (offerMode.value === 'preserve') return undefined
  if (offerMode.value === 'automatic') {
    return order ? { mode: 'automatic' } : undefined
  }
  const detail = reasonDetail.value.trim()
  const base: Record<string, unknown> = {
    mode: offerMode.value,
    reason_code: reasonCode.value,
    ...(detail ? { reason_detail: detail } : {}),
  }
  if (offerMode.value === 'alternative') {
    if (!selectedAlternative.value) return undefined
    base.campaigns = [selectedAlternative.value]
  } else if (offerMode.value === 'discretionary') {
    const amount = poisha(String(discretionaryTaka.value ?? '').trim())
    if (amount === null || amount <= 0 || amount % 100 !== 0) return undefined
    base.discount = amount
  }
  if (forCommit) {
    base.customer_agreed = agreement.value
    base.higher_payable_agreed = higherPayableAgreed.value
    base.delivery_benefit_loss_agreed = deliveryLossAgreed.value
  }
  return base
}

function validateOverrideInputs(): string | null {
  if (!canOverride.value) return null
  if (offerMode.value === 'alternative') {
    if (!selectedAlternative.value) {
      return 'Choose one eligible alternative campaign first.'
    }
  } else if (offerMode.value === 'discretionary') {
    const amount = poisha(String(discretionaryTaka.value ?? '').trim())
    if (amount === null || amount <= 0 || amount % 100 !== 0) {
      return 'Enter a whole-taka discretionary discount (at least ৳1).'
    }
    const maxDisc = activeOptions.value?.max_discretionary_discount
    if (maxDisc !== undefined && amount > maxDisc) {
      return `Discretionary discount cannot exceed ${money(maxDisc)}.`
    }
  }
  if (
    (offerMode.value === 'alternative' || offerMode.value === 'discretionary') &&
    reasonCode.value === 'other' &&
    reasonDetail.value.trim().length < 3
  ) {
    return 'Add a short note (at least 3 characters) when choosing Other reason.'
  }
  return null
}

function body(forCommit = false, compareLive = false) {
  const ov = buildOverridePayload(forCommit)
  return {
    items: items.value,
    contact,
    ...(coupon.value ? { coupon: coupon.value } : {}),
    ...(reprice.value && !ov ? { reprice: true } : {}),
    ...(ov ? { override: ov } : {}),
    ...(compareLive ? { compare_live_automatic: true } : {}),
  }
}

function edit(forCommit = false, compareLive = false) {
  return { ...command(order!, 'edit'), ...body(forCommit, compareLive), zone: zone.value }
}

function hasChanges() {
  if (!order) return true
  if (reprice.value || offerMode.value !== 'preserve' || coupon.value) return true
  return JSON.stringify({ contact, items: items.value, zone: zone.value }) !== original
}

function review(compareLive = false) {
  if (!items.value.length) return warn('Choose a product and quantity first.')
  if (!hasChanges())
    return warn('Change an item, delivery fee, offer or contact detail first.')
  if (
    !/^(?:[+]880|0)1[3-9][0-9]{8}$/.test(contact.phone.replace(/[ ()\s-]/g, ''))
  )
    return warn('Enter a Bangladesh mobile starting with 01 or +8801.')
  const ovErr = validateOverrideInputs()
  if (ovErr) return warn(ovErr)

  run(
    async () =>
      order
        ? (await request<{ proposal: Quote }>('preview', edit(false, compareLive))).proposal
        : await request<Quote>('quote', body(false, false), undefined, zone.value),
    (value) => {
      quote.value = value
      if (value.override_options) {
        lastOptions.value = value.override_options
        if (
          selectedAlternative.value !== null &&
          !value.override_options.eligible_alternatives.some(
            (a) => a.campaigns[0] === selectedAlternative.value,
          )
        ) {
          selectedAlternative.value = null
        }
      }
      resetConsents()
      void nextTick(() => document.getElementById('review')?.focus())
    },
    false,
    (declined) => {
      if (
        order &&
        canOverride.value &&
        declined.status === 409 &&
        typeof declined.payload?.reason === 'string' &&
        (declined.payload.reason.includes('Override terms affected') ||
          declined.payload.reason.includes('Coupon change affects override'))
      ) {
        offerPanelOpen.value = true
        offerMode.value = 'automatic'
      }
      return false
    },
  )
}

function loadOptions() {
  if (!items.value.length) return warn('Choose a product and quantity first.')
  if (
    !/^(?:[+]880|0)1[3-9][0-9]{8}$/.test(contact.phone.replace(/[ ()\s-]/g, ''))
  )
    return warn('Enter a Bangladesh mobile starting with 01 or +8801.')
  const baseBody = {
    items: items.value,
    contact,
    ...(coupon.value ? { coupon: coupon.value } : {}),
  }
  run(
    async () =>
      order
        ? (
            await request<{ proposal: Quote }>('preview', {
              ...command(order, 'edit'),
              ...baseBody,
              zone: zone.value,
              override: { mode: 'automatic' },
            })
          ).proposal
        : await request<Quote>('quote', baseBody, undefined, zone.value),
    (value) => {
      if (value.override_options) {
        lastOptions.value = value.override_options
      }
    },
  )
}

function switchToLiveAutomatic() {
  reprice.value = !order?.override
  offerMode.value = order?.override ? 'automatic' : 'preserve'
  offerPanelOpen.value = false
  review(false)
}

function submit(action: string) {
  if (!canSubmit.value || !quote.value) return
  const data = {
    ...(order ? edit(true, false) : body(true, false)),
    agreed: true,
    fingerprint: quote.value.fingerprint,
  }
  save<{ id: number }>(
    action,
    data,
    (result) =>
      emit(
        'go',
        '/order/' + (order?.id || result.id),
        order
          ? 'Agreed changes saved.'
          : action === 'direct'
            ? 'Confirmed and reserved.'
            : 'Saved as pending. No stock held.',
      ),
    zone.value,
    (declined) => {
      if (declined.status === 409 && declined.payload?.quote) {
        const refreshed = declined.payload.quote as Quote
        quote.value = refreshed
        if (refreshed.override_options) {
          lastOptions.value = refreshed.override_options
        }
        resetConsents()
        error.value = declined.message
        void nextTick(() => document.getElementById('review')?.focus())
        return true
      }
      return false
    },
  )
}

function maxHigherDelta(rows: { payable_delta: number }[]) {
  return Math.max(0, ...rows.map((r) => r.payable_delta))
}

function maxDeliveryLost(rows: { delivery_benefit_lost: number }[]) {
  return Math.max(0, ...rows.map((r) => r.delivery_benefit_lost))
}

function scenarioSummary(
  s: { gross_fee: number; proposed_fee: number; proposed_net: number; proposed_total: number; proposed_merchandise_discount: number; proposed_delivery_benefit: number },
  multi: boolean,
) {
  const prefix = multi ? `On ${money(s.gross_fee)} delivery · ` : ''
  return `${prefix}Pieces ${money(s.proposed_net)} + delivery ${money(s.proposed_fee)} = ${money(s.proposed_total)}`
}
</script>

<template>
  <small>{{ order ? 'Before dispatch' : 'Instagram' }}</small>
  <h1>{{ order ? 'Edit order' : 'New order' }}</h1>
  <a class="jump" href="#pieces">Choose pieces &amp; review ↓</a>
  <form class="columns" @submit.prevent="review(false)" autocomplete="off">
    <div @input="revise">
      <section class="card">
        <h2>Customer</h2>
        <div class="pair">
          <label>Full name<input required maxlength="100" v-model="contact.name" /></label>
          <label>Mobile<input type="tel" required maxlength="32" v-model="contact.phone" /></label>
        </div>
        <div class="pair">
          <label>District<input required maxlength="80" v-model="contact.district" /></label>
          <label>Area<input required maxlength="120" v-model="contact.area" /></label>
        </div>
        <label>
          Delivery address
          <textarea required maxlength="500" v-model="contact.address" />
        </label>
        <label>
          Delivery fee
          <select v-model="zone" @change="revise">
            <option v-if="!order || order.status === 'pending'" value="unknown">
              Estimate · agree later
            </option>
            <option value="inside">Inside Dhaka</option>
            <option value="outside">Outside Dhaka</option>
          </select>
        </label>
        <label>
          Coupon · optional
          <input v-model="coupon" maxlength="32" autocomplete="off" pattern="[A-Za-z0-9_\-]{1,32}" />
          <small v-if="order">Leave blank to keep the agreed coupon.</small>
        </label>
        <label
          v-if="
            order?.status === 'pending' &&
            (order.price[0]?.campaign || order.price[0]?.campaigns?.length) &&
            order.terms.delivery_agreed &&
            !order.override
          "
        >
          <input type="checkbox" v-model="reprice" @change="revise" />
          Offer limit reached? Review today's automatic price with the customer.
        </label>
        <details :open="!!order?.contact.note">
          <summary>Order note · optional</summary>
          <textarea aria-label="Order note" maxlength="500" v-model="contact.note" />
        </details>
      </section>

      <section class="card">
        <h2 id="pieces" tabindex="-1">Pieces</h2>
        <div v-for="(item, i) in items" class="pieceEdit" :key="item.sku">
          <span>
            {{ option(item.sku).name }}
            <em>{{ variant(option(item.sku)) }}</em>
          </span>
          <label>
            Qty
            <input
              type="number"
              inputmode="numeric"
              min="1"
              max="9999"
              v-model.number="item.quantity"
              required
            />
          </label>
          <button
            type="button"
            :aria-label="'Remove ' + option(item.sku).name"
            @click="removeItem(i)"
          >
            ×
          </button>
        </div>
        <label v-if="choices.length > 8">
          Find product
          <input
            type="search"
            v-model="query"
            @input="selection = 0"
            placeholder="Product, size or colour"
          />
        </label>
        <label>
          Product and option
          <select v-model="selection" @change="add">
            <option :value="0">Choose to add…</option>
            <option
              v-for="c in options"
              :key="c.sku"
              :value="c.sku"
              :disabled="!c.balance?.available"
            >
              {{ c.name }} · {{ variant(c) }} ·
              {{ c.balance ? c.balance.available + ' available' : 'Count unverified' }}
            </option>
          </select>
        </label>
        <p v-if="!options.length">
          No other matching options. Clear your search or check inventory.
        </p>

        <details
          v-if="canOverride"
          class="offerBox"
          :open="offerPanelOpen || offerMode !== (order ? 'preserve' : 'automatic')"
          @toggle="offerPanelOpen = ($event.target as HTMLDetailsElement).open"
          @input.stop="reviseOffer"
        >
          <summary>
            Offer &amp; price adjustment ·
            {{
              offerMode === 'preserve'
                ? 'Keep existing terms'
                : offerMode === 'automatic'
                  ? 'Automatic best price'
                  : offerMode === 'alternative'
                    ? 'Alternative campaign'
                    : 'Discretionary discount'
            }}
          </summary>
          <p class="hint">
            Automatic best pricing is always the default. Only adjust the offer when the customer explicitly agrees to another eligible offer or a fixed taka discount.
          </p>

          <div class="modeList">
            <label v-if="order" class="modeChoice">
              <input type="radio" name="offerMode" value="preserve" v-model="offerMode" @change="reviseOffer" />
              <span>
                <strong>Keep existing agreed terms</strong>
                <em>Preserves unaffected offers; newly added pieces price at regular gross unless repriced.</em>
              </span>
            </label>
            <label class="modeChoice">
              <input type="radio" name="offerMode" value="automatic" v-model="offerMode" @change="reviseOffer" />
              <span>
                <strong>{{ order ? 'Switch to today’s automatic pricing' : 'Automatic best eligible pricing' }}</strong>
                <em>Applies the best live eligible offer or allowed combination automatically.</em>
              </span>
            </label>
            <label class="modeChoice">
              <input type="radio" name="offerMode" value="alternative" v-model="offerMode" @change="reviseOffer" />
              <span>
                <strong>Choose one alternative eligible campaign</strong>
                <em>Pick exactly one other currently eligible offer instead of the automatic selection.</em>
              </span>
            </label>
            <label class="modeChoice">
              <input type="radio" name="offerMode" value="discretionary" v-model="offerMode" @change="reviseOffer" />
              <span>
                <strong>Discretionary whole-taka discount</strong>
                <em>Fixed taka off merchandise. Replaces automatic offers and any automatic delivery saving.</em>
              </span>
            </label>
          </div>

          <template v-if="offerMode === 'alternative'">
            <div v-if="!activeOptions">
              <p>Check which single alternative offers are eligible for this basket.</p>
              <button type="button" @click="loadOptions">Load eligible alternatives</button>
            </div>
            <p v-else-if="!activeOptions.eligible_alternatives.length" class="risk">
              No other single eligible alternative campaign is available for this basket.
            </p>
            <div v-else class="altList">
              <label
                v-for="alt in activeOptions.eligible_alternatives"
                :key="alt.campaigns[0]"
                class="modeChoice"
              >
                <input
                  type="radio"
                  name="altCampaign"
                  :value="alt.campaigns[0]"
                  v-model="selectedAlternative"
                  @change="reviseOffer"
                />
                <span>
                  <strong>
                    #{{ alt.rules[0].campaign }} {{ alt.rules[0].name }}
                    <span v-if="alt.is_automatic_winner"> (current automatic best)</span>
                  </strong>
                  <em v-for="(sc, si) in alt.scenarios" :key="si">
                    {{ scenarioSummary(sc, alt.scenarios.length > 1) }}
                    <span v-if="sc.payable_delta > 0"> (+{{ money(sc.payable_delta) }} vs automatic)</span>
                    <span v-else-if="sc.payable_delta < 0"> (−{{ money(-sc.payable_delta) }} vs automatic)</span>
                    <span v-if="sc.removes_delivery_benefit"> · removes {{ money(sc.delivery_benefit_lost) }} delivery saving</span>
                  </em>
                </span>
              </label>
            </div>
          </template>

          <template v-if="offerMode === 'discretionary'">
            <label>
              Discretionary merchandise discount (whole taka)
              <input
                type="number"
                inputmode="numeric"
                min="1"
                step="1"
                v-model="discretionaryTaka"
                placeholder="e.g. 200"
                @input.stop="reviseOffer"
              />
            </label>
            <p v-if="activeOptions">
              Maximum allowed on this basket: {{ money(activeOptions.max_discretionary_discount) }}. Replaces all automatic piece and delivery offers.
            </p>
            <p v-else>
              Replaces automatic promotional selection and any automatic delivery benefit.
            </p>
          </template>

          <template v-if="offerMode === 'alternative' || offerMode === 'discretionary'">
            <label>
              Reason for adjustment
              <select v-model="reasonCode" @change="reviseOffer">
                <option
                  v-for="codeKey in activeOptions?.reason_codes || Object.keys(reasonLabels)"
                  :key="codeKey"
                  :value="codeKey"
                >
                  {{ reasonLabels[codeKey] || codeKey }}
                </option>
              </select>
            </label>
            <label>
              Short note {{ reasonCode === 'other' ? '(required)' : '· optional' }}
              <input
                v-model="reasonDetail"
                maxlength="240"
                :required="reasonCode === 'other'"
                placeholder="Brief context for Studio history"
                @input.stop="reviseOffer"
              />
            </label>
          </template>
        </details>

        <button class="primary full">
          {{
            offerMode === 'alternative' || offerMode === 'discretionary'
              ? 'Preview adjusted offer'
              : 'Review order'
          }}
        </button>
      </section>
    </div>

    <div>
      <section v-if="order" class="card">
        <h2>Previous agreement</h2>
        <p class="private">
          {{ order.contact.name }} · {{ order.contact.phone }} ·
          {{ order.contact.address }}, {{ order.contact.area }},
          {{ order.contact.district }}
        </p>
        <p v-if="order.override" class="notice">
          {{
            order.override.is_preserved
              ? 'Preserved historical override'
              : order.override.mode === 'discretionary'
                ? 'Discretionary override'
                : 'Alternative campaign override'
          }}
          · {{ reasonLabels[order.override.reason_code] || order.override.reason_code }}
          <span v-if="order.override.reason_detail"> ({{ order.override.reason_detail }})</span>
        </p>
        <Summary :lines="order.lines" :terms="order.terms" :price="order.price" />
      </section>

      <section v-if="quote" class="card">
        <small>Cash on delivery</small>
        <h2 id="review" tabindex="-1">
          {{ order ? 'New agreement' : 'Review with customer' }}
        </h2>
        <p class="private">
          {{ contact.name }} · {{ contact.phone }} · {{ contact.address }},
          {{ contact.area }}, {{ contact.district }}
        </p>

        <!-- L2 pricing basis disclosure -->
        <div
          v-if="
            quote.pricing_basis &&
            (quote.pricing_basis.mode === 'preserved_winners' ||
              quote.pricing_basis.mode === 'preserved_override_winners')
          "
          class="notice"
        >
          <strong>Preserved existing offer terms</strong>
          <p v-if="quote.pricing_basis.unpriced_added_skus.length">
            Existing agreed promotional entitlement is preserved. Newly added piece(s) are priced at regular gross price.
          </p>
          <p v-else>Existing agreed promotional terms remain unchanged.</p>
          <button
            v-if="quote.pricing_basis.explicit_reprice_available"
            type="button"
            @click="switchToLiveAutomatic"
          >
            Recalculate with today’s automatic offers
          </button>
        </div>

        <!-- R1 Preserved Historical Override Comparison & Provenance -->
        <div v-if="isPreservedOverride && quote.override" class="compareBox">
          <strong>Preserved historical override · not a new automatic quote</strong>
          <p v-if="quote.override.amendment_attestation && !quote.override.amendment_attestation.commercial_terms_changed">
            Commercial terms are unchanged (contact or non-monetary update). Original sealed agreement and entitlement stay intact.
          </p>

          <div v-if="quote.override.prior_comparison" class="compareSection">
            <h3>Prior agreed vs proposed</h3>
            <div
              v-for="(row, idx) in quote.override.prior_comparison.comparison"
              :key="'pr-' + idx"
              class="split"
            >
              <span>
                {{
                  quote.override.prior_comparison.comparison.length > 1
                    ? 'On ' + money(row.gross_fee) + ' delivery'
                    : 'Payable total'
                }}
                <em>Prior {{ money(row.prior_total) }} → Proposed {{ money(row.proposed_total) }}</em>
              </span>
              <strong>
                {{
                  row.payable_delta === 0
                    ? 'No change'
                    : (row.payable_delta > 0 ? '+' : '−') + money(Math.abs(row.payable_delta))
                }}
              </strong>
            </div>
          </div>

          <div v-if="quote.override.historical_automatic" class="compareSection">
            <h3>Historical full-offer comparison</h3>
            <template
              v-if="
                quote.override.historical_automatic.status === 'equivalent' &&
                quote.override.historical_automatic.comparison
              "
            >
              <div
                v-for="(row, idx) in quote.override.historical_automatic.comparison"
                :key="'ha-' + idx"
                class="split"
              >
                <span>
                  Equivalent historical automatic
                  <em>
                    Automatic {{ money(row.automatic.total) }} vs Preserved {{ money(row.proposed!.total) }}
                    <span v-if="row.removes_delivery_benefit">
                      · original delivery saving {{ money(row.delivery_benefit_lost) }} not included
                    </span>
                  </em>
                </span>
                <strong>
                  {{
                    row.payable_delta > 0
                      ? '+' + money(row.payable_delta)
                      : row.payable_delta < 0
                        ? '−' + money(-row.payable_delta)
                        : 'Same'
                  }}
                </strong>
              </div>
              <p class="hint">Assumes the original automatic campaign(s) still apply to the untouched original pieces.</p>
            </template>
            <p v-else>
              Original automatic offers do not map directly onto this amended basket (commercial basis differs), so no single equivalent historical automatic total is invented.
            </p>
          </div>

          <details v-if="quote.override.origin_comparison">
            <summary>
              Original sealed comparison (revision {{ quote.override.origin_comparison.origin_revision }})
            </summary>
            <p
              v-for="(row, idx) in quote.override.origin_comparison.comparison"
              :key="'oc-' + idx"
            >
              Original automatic {{ money(row.automatic.total) }} → Original agreed {{ money(row.agreed!.total) }}
              ({{
                row.payable_delta > 0
                  ? '+' + money(row.payable_delta)
                  : row.payable_delta < 0
                    ? '−' + money(-row.payable_delta)
                    : 'no difference'
              }})
            </p>
            <p v-if="quote.override.attestation.recorded_at">
              Original owner attestation recorded
              {{ when(quote.override.attestation.recorded_at) }} (epoch
              {{ quote.override.attestation.epoch }}).
            </p>
          </details>

          <p class="hint">{{ quote.override.attestation_notice }}</p>

          <button type="button" @click="review(true)">
            Compare with today’s live automatic offers
          </button>

          <div v-if="quote.live_automatic_alternative" class="liveCompare">
            <strong>Today’s live automatic alternative (separate calculation)</strong>
            <p
              v-for="(row, idx) in quote.live_automatic_alternative.comparison"
              :key="'la-' + idx"
            >
              Live automatic total:
              <strong>{{ money(row.live_automatic_total) }}</strong>
              (pieces {{ money(row.live_automatic_net) }} + delivery {{ money(row.live_automatic_fee) }})
              <span v-if="row.payable_delta > 0"> · preserved order is +{{ money(row.payable_delta) }} higher</span>
              <span v-else-if="row.payable_delta < 0"> · preserved order saves {{ money(-row.payable_delta) }} vs today</span>
            </p>
            <p class="hint">Calculated separately from current live offers; does not replace your preserved terms unless you choose to switch.</p>
            <button type="button" @click="switchToLiveAutomatic">
              Switch to today’s automatic price
            </button>
          </div>
        </div>

        <!-- Live Override Comparison Panel (bdt-net-v4) -->
        <div v-else-if="isLiveOverride && quote.override && quote.override.comparison" class="compareBox">
          <strong>
            {{
              quote.override.mode === 'discretionary'
                ? 'Discretionary merchandise discount'
                : 'Alternative campaign override'
            }}
          </strong>
          <p>
            Reason: {{ reasonLabels[quote.override.reason_code] || quote.override.reason_code }}
            <span v-if="quote.override.reason_detail"> · {{ quote.override.reason_detail }}</span>
          </p>
          <div
            v-for="(row, idx) in quote.override.comparison"
            :key="'lo-' + idx"
            class="compareSection"
          >
            <div class="split">
              <span>
                Automatic best price
                <em v-if="quote.override.comparison.length > 1">
                  On {{ money(row.gross_fee) }} delivery
                </em>
                <em>
                  Discount {{ money(row.automatic.merchandise_discount) }} · Delivery saving {{ money(row.automatic.delivery_benefit) }} · Delivery fee {{ money(row.automatic.fee) }}
                </em>
              </span>
              <span>{{ money(row.automatic.total) }}</span>
            </div>
            <div class="split">
              <span>
                Proposed override price
                <em>
                  Discount {{ money(row.proposed!.merchandise_discount) }} · Delivery saving {{ money(row.proposed!.delivery_benefit) }} · Delivery fee {{ money(row.proposed!.fee) }}
                </em>
              </span>
              <strong>{{ money(row.proposed!.total) }}</strong>
            </div>
            <p v-if="row.higher_payable" class="risk">
              Proposed total is {{ money(row.payable_delta) }} higher than automatic best pricing.
            </p>
            <p v-if="row.removes_delivery_benefit" class="risk">
              Removes {{ money(row.delivery_benefit_lost) }} automatic delivery saving.
            </p>
          </div>
          <p class="hint">{{ quote.override.attestation_notice }}</p>
        </div>

        <Summary :lines="quote.lines" :terms="quote.terms" :price="quote.price" />

        <p v-if="coupon && !quote.price.some((p) => p.coupon)">
          Coupon not applied. Best available price shown.
        </p>
        <p
          v-if="
            quote.price.some((p) => p.campaign || (p.campaigns && p.campaigns.length)) &&
            (!order || order.status === 'pending')
          "
        >
          A pending order does not reserve an offer spot.
        </p>

        <template v-if="order && order.balance.net">
          <p>Already paid after refunds · {{ money(order.balance.net) }}</p>
          <p v-if="!quote.terms.delivery_agreed" class="risk">
            Agree delivery first.
          </p>
          <strong v-else-if="order.balance.net > quote.terms.total_max" class="risk">
            Refund due after change · {{ money(order.balance.net - quote.terms.total_max) }}
          </strong>
          <strong v-else>
            Remaining after change · {{ money(quote.terms.total_max - order.balance.net) }}
          </strong>
          <p>Check any manual booking before handover.</p>
        </template>

        <p v-if="!quote.terms.delivery_agreed">
          Save pending and agree the exact fee before confirming.
        </p>
        <p v-if="order?.status === 'packed'" class="risk">
          Pack again after saving. Update any REDX booking manually.
        </p>
        <p v-if="order && order.status !== 'pending'">
          Saving updates the reserved quantities together.
        </p>

        <!-- Explicit owner attestation checkboxes -->
        <label
          v-if="
            isLiveOverride &&
            quote.override?.requires_higher_payable_acknowledgment &&
            quote.override.comparison
          "
          class="risk"
        >
          <input type="checkbox" v-model="higherPayableAgreed" />
          I disclosed that this offer costs up to
          {{ money(maxHigherDelta(quote.override.comparison)) }} more than the automatic best price, and the customer explicitly agreed.
        </label>
        <label
          v-if="
            isLiveOverride &&
            quote.override?.requires_delivery_benefit_loss_acknowledgment &&
            quote.override.comparison
          "
          class="risk"
        >
          <input type="checkbox" v-model="deliveryLossAgreed" />
          I disclosed that this removes up to
          {{ money(maxDeliveryLost(quote.override.comparison)) }} in automatic delivery savings, and the customer explicitly agreed.
        </label>
        <label>
          <input type="checkbox" v-model="agreement" />
          {{
            isPreservedOverride &&
            quote.override?.amendment_attestation &&
            !quote.override.amendment_attestation.commercial_terms_changed
              ? 'Customer confirmed these updated delivery/contact details (agreed pricing unchanged).'
              : `The customer agreed to these details and ${quote.terms.delivery_agreed ? 'total' : 'estimated range'}.`
          }}
        </label>

        <button
          v-if="order"
          type="button"
          class="primary full"
          :disabled="!canSubmit"
          @click="submit('change')"
        >
          Save agreed changes
        </button>
        <template v-else>
          <button
            v-if="quote.terms.delivery_agreed"
            type="button"
            class="primary full"
            :disabled="!canSubmit"
            @click="submit('direct')"
          >
            Create &amp; confirm · reserve stock
          </button>
          <button
            type="button"
            class="full"
            :disabled="!canSubmit"
            @click="submit('pending')"
          >
            Save pending · no reservation
          </button>
        </template>
      </section>

      <section v-else-if="!order" class="card guide">
        <h2>From Instagram</h2>
        <p>
          Choose the exact pieces and review delivery with the customer. Automatic best pricing applies by default; save pending if you’re still discussing the fee.
        </p>
        <p>Only confirmation holds stock.</p>
      </section>
    </div>
  </form>
</template>

<style scoped>
.offerBox {
  margin: 14px 0;
  padding: 0 10px 10px;
  border: 1px solid var(--line);
  border-radius: 10px;
}
.offerBox summary {
  font-weight: 600;
  cursor: pointer;
  padding: 10px 0;
}
.hint {
  font-size: 14px;
  color: #596252;
}
.modeList,
.altList {
  display: grid;
  gap: 8px;
  margin: 10px 0;
}
.modeChoice {
  display: flex !important;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border: 1px solid #dddcd3;
  border-radius: 8px;
  cursor: pointer;
  min-height: 44px;
  margin: 0 !important;
}
.modeChoice:has(input[type='radio']:checked) {
  background: #eff1eb;
  border-color: #414b36;
}
.modeChoice input[type='radio'] {
  width: 1.15rem;
  height: 1.15rem;
  min-height: 0;
  margin-top: 2px;
  flex-shrink: 0;
  accent-color: #414b36;
}
.compareBox {
  background: #f8f7f1;
  border: 1px solid var(--line);
  border-radius: 10px;
  padding: 12px;
  margin: 12px 0;
}
.compareBox .split > :last-child {
  white-space: nowrap;
  flex-shrink: 0;
}
.compareSection {
  border-top: 1px solid var(--line);
  margin-top: 10px;
  padding-top: 8px;
}
.compareSection h3 {
  font-size: 14px;
  margin: 0 0 6px;
}
.liveCompare {
  background: #e8eddf;
  border-radius: 8px;
  padding: 10px 12px;
  margin-top: 10px;
}
</style>
