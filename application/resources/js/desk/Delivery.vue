<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { decimal } from '../bag'
import {
  command,
  dirty,
  financialChange,
  money,
  poisha,
  request,
  run,
  variant,
  warn,
  when,
  type Order,
  type Delivery,
  type OutcomePreview,
  type ServiceCase,
} from './core'

const {
  order,
  delivery: d,
  replacement,
} = defineProps<{
  order: Order
  delivery: Delivery
  replacement?: ServiceCase
}>()
const emit = defineEmits<{ go: [string, string] }>()
const shipped = replacement?.line ? [replacement.line] : order.lines
const originalFee = replacement?.fee ?? order.terms.fee_max
const dependent = !replacement
  ? order.balance.dependent
  : !!replacement.has_committed_child
const mode = ref(d.state === 'pending' ? 'delivered' : d.state)
const day = ref(d.day || d.today)
const charge = ref(decimal(d.fee))
const editing = ref(!d.outcome)
const collection = ref(!!d.outcome && !d.collection)
const outcomeDirty = ref(false)
const cashDirty = ref(false)
const agreed = ref(false)
const gross = ref('')
const withdraw = ref(false)
const outcomePreview = ref<OutcomePreview>()

const amount = computed(() => poisha(gross.value))
const fee = computed(() => poisha(charge.value))
const quantities = ref(
  shipped.map((l, i) => ({
    accepted: d.lines[i]?.accepted ?? l.quantity,
    missing: d.lines[i]?.missing ?? 0,
  })),
)
const lines = computed(() =>
  quantities.value.map((part, i) => ({
    line: d.shipped[i],
    accepted: part.accepted,
    missing: part.missing,
    returning: shipped[i].quantity - part.accepted - part.missing,
  })),
)

// For advanced promotional or discretionary-discount orders, never compute binding partial/changed liability client-side.
const usesServerOutcome = computed(
  () =>
    !replacement &&
    (!!d.advanced_promotional ||
      (!order.price[0]?.units?.length && (order.price[0]?.discount ?? 0) > 0)),
)

const changed = computed(
  () => !!d.outcome || mode.value !== 'delivered' || fee.value !== originalFee,
)

const requiresServerPreview = computed(
  () => usesServerOutcome.value && (mode.value !== 'delivered' || changed.value),
)

const runFor = (i: number) =>
  replacement
    ? undefined
    : order.price[0]?.units?.find(
        (u) => u.sku === shipped[i].sku_id && u.edition === shipped[i].edition_id,
      )

function acceptedValue(i: number, count: number) {
  const runLine = runFor(i)
  return runLine
    ? count * runLine.price - Math.min(count, runLine.extra) * 100
    : count * shipped[i].unit_price
}

const quantitiesValid = computed(() => {
  if (fee.value === null || fee.value % 100) return false
  let accepted = 0
  let shippedCount = 0
  for (const [i, line] of lines.value.entries()) {
    if (
      ![line.accepted, line.missing, line.returning].every(
        (n) => Number.isSafeInteger(n) && n >= 0,
      )
    )
      return false
    accepted += line.accepted
    shippedCount += shipped[i].quantity
  }
  if (mode.value === 'partial' && (!accepted || accepted === shippedCount))
    return false
  return true
})

const total = computed(() => {
  if (usesServerOutcome.value) {
    if (outcomePreview.value) return outcomePreview.value.total
    if (!requiresServerPreview.value && quantitiesValid.value) {
      return order.terms.total_max
    }
    return null
  }
  if (!quantitiesValid.value || fee.value === null) return null
  let sum = fee.value
  for (const [i, line] of lines.value.entries()) {
    sum += acceptedValue(i, line.accepted)
  }
  return Number.isSafeInteger(sum) ? sum : null
})

function invalidatePreview() {
  outcomePreview.value = undefined
  agreed.value = false
}

function select() {
  quantities.value = shipped.map((l) => ({
    accepted: mode.value === 'failed' ? 0 : l.quantity,
    missing: 0,
  }))
  charge.value = decimal(mode.value === 'failed' ? 0 : originalFee)
  invalidatePreview()
}

function previewOutcome() {
  if (!quantitiesValid.value || fee.value === null) {
    return warn('Check quantities and use whole taka for delivery.')
  }
  const previous = d.outcome
  invalidatePreview()
  run(
    () =>
      request<OutcomePreview>('preview', {
        ...command(order, 'outcome'),
        day: day.value,
        lines: lines.value,
        fee: fee.value,
        ...(previous ? { previous, reason: 'correction' } : {}),
      }),
    (result) => {
      outcomePreview.value = result
      agreed.value = false
      void nextTick(() => document.getElementById('outcomePreview')?.focus())
    },
  )
}

function record(action: 'outcome' | 'collection') {
  const outcome = action === 'outcome'
  if (outcome && requiresServerPreview.value && !outcomePreview.value) {
    previewOutcome()
    return
  }
  if (
    (outcome ? cashDirty.value : outcomeDirty.value) &&
    !confirm(
      outcome
        ? 'Save only the outcome and discard the unsaved collection?'
        : 'Save only the collection and discard the unsaved outcome?',
    )
  )
    return
  const previous = outcome ? d.outcome : d.collection
  const fields = outcome
    ? {
        day: day.value,
        lines: lines.value,
        fee: fee.value,
        agreed: agreed.value,
        ...(outcomePreview.value ? { fingerprint: outcomePreview.value.fingerprint } : {}),
      }
    : withdraw.value
      ? { withdraw: true }
      : { amount: amount.value }
  if (
    previous &&
    !confirm('Correct this record? The previous entry stays in history.')
  )
    return
  financialChange(
    order,
    {
      ...command(order, replacement ? 'case' : action),
      verified: true,
      ...(replacement
        ? {
            case_no: replacement.number,
            step: action,
            payload: {
              ...fields,
              ...(previous ? { previous, reason: 'correction' } : {}),
            },
          }
        : {
            ...fields,
            ...(previous ? { previous, reason: 'correction' } : {}),
          }),
    },
    () =>
      emit(
        'go',
        '/order/' + order.id,
        outcome ? 'Delivery outcome saved.' : 'Courier record saved.',
      ),
  )
}
</script>
<template>
  <div class="delivery">
    <h2>
      {{
        d.outcome
          ? {
              delivered: 'Delivered',
              partial: 'Partially delivered',
              failed: 'Delivery failed',
              pending: 'With REDX',
            }[d.state]
          : 'With REDX'
      }}
    </h2>
    <p v-if="d.day">
      {{ d.day }} · Revised customer liability {{ money(order.balance.total!) }}
    </p>
    <p v-if="d.accounted">
      Of the pieces originally excluded, {{ d.accounted }} accounted for.
    </p>
    <p v-else-if="d.returning_units || d.missing_units" class="risk">
      {{ d.returning_units }} returning · {{ d.missing_units }} unresolved.
      Stock stays unchanged until inspection.
    </p>
    <template v-if="!editing">
      <p v-for="(part, i) in d.lines" :key="part.line">
        {{ shipped[i].name }} · {{ variant(shipped[i]) }}<br />
        {{ d.accounted ? 'At delivery · ' : '' }}{{ part.accepted }} accepted ·
        {{ part.returning }} returning · {{ part.missing }} unresolved
        <span v-if="d.advanced_promotional && part.accepted > 0">
          · Accepted net {{ money(part.net) }}
        </span>
      </p>
      <p>Agreed delivery · {{ money(d.fee) }}</p>
      <div v-if="d.promotion_adjustment" class="notice">
        <strong>Promotional delivery recalculation</strong>
        <p>
          Retained merchandise {{ money(d.promotion_adjustment.retained_merchandise) }}
          <span v-if="d.promotion_adjustment.discount_retained">
            (after {{ money(d.promotion_adjustment.discount_retained) }} retained offer saving)
          </span>
        </p>
        <p v-if="d.promotion_adjustment.would_increase_liability && d.promotion_adjustment.liability_increase_suppressed > 0">
          Safeguard applied: suppressed {{ money(d.promotion_adjustment.liability_increase_suppressed) }} liability increase so customer is not charged more than originally agreed.
        </p>
      </div>
      <p v-if="replacement?.has_committed_child" class="hint">
        A later return depends on this replacement delivery. Earlier outcome
        facts stay locked.
      </p>
      <button
        v-if="
          !dependent && !replacement?.back.some((b) => b.received || b.lost)
        "
        @click="editing = true"
      >
        Correct outcome
      </button>
    </template>
    <form
      v-else
      @submit.prevent="record('outcome')"
      @input="dirty = outcomeDirty = true"
    >
      <label
        >Delivery outcome
        <select v-model="mode" @change="select">
          <option value="delivered">All accepted</option>
          <option value="partial">Partially accepted</option>
          <option value="failed">Failed or refused</option>
        </select>
      </label>
      <label
        >Actual date<input
          type="date"
          required
          v-model="day"
          :min="d.earliest"
          :max="d.today"
          @input="invalidatePreview"
      /></label>
      <template v-if="mode !== 'delivered'">
        <div v-for="(l, i) in shipped" :key="d.shipped[i]" class="quantity">
          <strong>{{ l.name }} · {{ variant(l) }} × {{ l.quantity }}</strong>
          <p v-if="usesServerOutcome">
            {{
              outcomePreview
                ? 'Server-calculated accepted net · ' + money(outcomePreview.lines[i]?.net ?? 0)
                : 'Regular unit price ' + money(l.unit_price) + ' · server calculates promotional total on preview'
            }}
          </p>
          <p v-else-if="runFor(i) && total !== null">
            Accepted value · {{ money(acceptedValue(i, lines[i].accepted)) }}
            <small v-if="runFor(i)?.extra">First {{ runFor(i)?.extra }} include an extra ৳1 saving each.</small>
          </p>
          <p v-else>Original price · {{ money(l.unit_price) }} each</p>
          <label v-if="mode === 'partial'"
            >Accepted<input
              type="number"
              inputmode="numeric"
              v-model.number="quantities[i].accepted"
              required
              min="0"
              :max="l.quantity"
              @input="invalidatePreview"
          /></label>
          <label
            >Missing or unresolved<input
              type="number"
              inputmode="numeric"
              v-model.number="quantities[i].missing"
              required
              min="0"
              :max="l.quantity"
              @input="invalidatePreview"
          /></label>
          <p>
            {{
              lines[i].returning >= 0
                ? lines[i].returning + ' returning'
                : 'Check quantities'
            }}
          </p>
        </div>
        <p>Returning pieces stay out of stock until inspection.</p>
      </template>
      <details :open="mode !== 'delivered' || !!d.outcome">
        <summary>
          Delivery charge · {{ fee === null ? 'Check fee' : money(fee) }}
        </summary>
        <label
          >Agreed delivery in taka<input
            v-model="charge"
            inputmode="numeric"
            @input="invalidatePreview"
        /></label>
      </details>

      <p v-if="!quantitiesValid" class="risk">
        Check quantities and use whole taka for delivery.
      </p>

      <template v-else-if="requiresServerPreview">
        <button
          type="button"
          class="full"
          @click="previewOutcome"
        >
          {{ outcomePreview ? 'Recalculate server total' : 'Calculate retained-basket total' }}
        </button>

        <div
          v-if="outcomePreview"
          id="outcomePreview"
          tabindex="-1"
          class="previewBox"
        >
          <strong>Authoritative revised liability</strong>
          <div class="split">
            Retained merchandise <span>{{ money(outcomePreview.merchandise) }}</span>
          </div>
          <div class="split">
            Agreed delivery charge <span>{{ money(outcomePreview.fee) }}</span>
          </div>
          <div class="split total">
            Revised customer liability <span>{{ money(outcomePreview.total) }}</span>
          </div>
          <p>
            Previous total {{ money(outcomePreview.previous_total) }} · Change
            {{
              outcomePreview.delta === 0
                ? '৳0'
                : (outcomePreview.delta > 0 ? '+' : '−') + money(Math.abs(outcomePreview.delta))
            }}
          </p>
          <p v-if="outcomePreview.promotion_adjustment">
            <span v-if="outcomePreview.promotion_adjustment.original_merchandise !== undefined">
              Original merchandise {{ money(outcomePreview.promotion_adjustment.original_merchandise) }} ·
            </span>
            Retained gross {{ money(outcomePreview.promotion_adjustment.gross_retained ?? 0) }} ·
            Retained offer saving {{ money(outcomePreview.promotion_adjustment.discount_retained ?? 0) }}
          </p>
          <p
            v-if="
              outcomePreview.promotion_adjustment?.would_increase_liability &&
              outcomePreview.promotion_adjustment.liability_increase_suppressed > 0
            "
            class="risk"
          >
            Safeguard active: re-pricing the accepted pieces alone would have added
            {{ money(outcomePreview.promotion_adjustment.liability_increase_suppressed) }} above the original merchandise total. That increase is suppressed.
          </p>
          <p v-if="outcomePreview.refund > 0" class="risk">
            Verified payments {{ money(outcomePreview.paid_net) }} → Refund due {{ money(outcomePreview.refund) }}
          </p>
          <p v-else>
            Verified payments {{ money(outcomePreview.paid_net) }} → Remaining due {{ money(outcomePreview.due) }}
          </p>
          <p class="hint">Actual courier cash collection is verified separately below.</p>
        </div>
      </template>

      <template v-else-if="total !== null">
        <p>
          <strong>Agreed total · {{ money(total) }}</strong>
        </p>
        <p v-if="!replacement && total < order.balance.net">
          Refund due · {{ money(order.balance.net - total) }}
        </p>
        <p v-else-if="!replacement">
          After verified payments · {{ money(total - order.balance.net) }}
        </p>
      </template>

      <label v-if="changed && (!requiresServerPreview || outcomePreview)">
        <input type="checkbox" required v-model="agreed" />
        The customer agreed to these accepted quantities, delivery charge, and revised total.
      </label>
      <button
        class="primary full"
        :disabled="
          !quantitiesValid ||
          (requiresServerPreview && !outcomePreview) ||
          total === null ||
          (changed && !agreed)
        "
      >
        {{ d.outcome ? 'Save corrected outcome' : 'Confirm verified outcome' }}
      </button>
      <button
        v-if="d.outcome"
        type="button"
        @click="emit('go', '/order/' + order.id, '')"
      >
        Back to saved outcome
      </button>
    </form>

    <h3>Courier collection (verified separately)</h3>
    <p>
      {{ outcomeDirty ? 'Before these changes' : 'Expected gross' }} ·
      {{ money(d.expected) }}
    </p>
    <p v-if="d.gross === null" class="risk">Amount unverified</p>
    <template v-else>
      <p>Verified gross · {{ money(d.gross) }}</p>
      <p v-if="d.expected !== d.gross" class="risk">
        {{ money(Math.abs(d.expected - d.gross)) }}
        {{ d.expected > d.gross ? 'below' : 'above' }} expected
      </p>
    </template>
    <p v-if="dependent && d.collection">
      {{
        replacement
          ? 'Replacement receipt linked to later return history.'
          : 'Original receipt linked to return history.'
      }}
      <a href="/settlements">Review REDX corrections</a>
    </p>
    <button v-else-if="!collection" @click="collection = true">
      {{ d.collection ? 'Correct collection' : 'Record collection separately' }}
    </button>
    <form
      v-else
      @submit.prevent="record('collection')"
      @input="dirty = cashDirty = true"
    >
      <p>
        Enter the verified total collected from the customer before fees. Leave
        blank if unknown.
      </p>
      <label v-if="!withdraw"
        >Actual gross in taka<input
          v-model="gross"
          required
          autocomplete="off"
          inputmode="decimal"
          placeholder="Unknown"
      /></label>
      <p v-if="gross && amount === null" class="risk">
        Use up to two decimal places.
      </p>
      <label v-if="d.gross !== null"
        ><input type="checkbox" v-model="withdraw" /> Withdraw incorrect
        verification and mark unknown</label
      >
      <button
        class="full"
        :disabled="!withdraw && (amount === null || amount === d.gross)"
      >
        {{
          withdraw
            ? 'Mark unverified'
            : 'Verify collection' +
              (amount !== null ? ' · ' + money(amount) : '')
        }}
      </button>
    </form>
    <details v-if="!replacement && order.balance.reports.length">
      <summary>Parcel history</summary>
      <p v-for="r in order.balance.reports" :key="r.entry">
        Entry {{ r.entry }} · {{ when(r.created_at) }}<br />
        {{
          r.kind === 'outcome'
            ? r.state + ' · ' + r.details.day
            : r.kind === 'collection'
              ? 'Gross collected'
              : r.kind
        }}
        · {{ r.amount === null ? 'Unknown' : money(r.amount) }}
        <small v-if="r.details.previous"
          >Corrects entry {{ r.details.previous }}</small
        >
      </p>
    </details>
  </div>
</template>
<style scoped>
form,
.quantity,
h3 {
  margin-block: 18px;
  border-top: 1px solid #d5d9cd;
  padding-top: 12px;
}
.delivery {
  overflow-wrap: anywhere;
}
button {
  margin-block: 8px;
}
.previewBox {
  background: #f8f7f1;
  border: 1px solid var(--line);
  border-radius: 10px;
  padding: 12px;
  margin: 12px 0;
}
.previewBox .split > :last-child {
  white-space: nowrap;
  flex-shrink: 0;
}
.hint {
  font-size: 13px;
  color: #596252;
}
</style>
