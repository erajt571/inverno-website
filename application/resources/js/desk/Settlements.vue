<script setup lang="ts">
import { computed, ref, nextTick, watch } from 'vue'
import { decimal } from '../bag'
import { poisha, dirty, money, short, save, warn, when } from './core'

type Shipment = {
  key: string
  order: number
  reference: string
  version: number
  revision: number
  finance: number
  shipment: number
  case_no: number | null
  booked: number
  expected: number
  gross: number | null
  remaining: number | null
  collection: number | null
  day: string | null
  state: string
  checked: string | null
  review: string | null
  overdue: boolean
  blocked: { amount: number | null; reason: string } | null
}
type Evidence = { id: number; proof: string; day: string }
type Batch = Evidence & {
  history: {
    seq: number
    day: string
    net: number
    allocated: number
    applied: number
    fee: number
    linked: number
    adjustment: number
    estimate: number
    status: Batch['status']
  }[]
  net: number
  fee: number
  adjustment: number
  costs: number[]
  linked: number
  targets: Record<string, number>
  coverage: Record<string, number>
  applied: number
  allocated: number
  difference: number
  estimate: number
  acknowledged: boolean
  status: 'open' | 'verified' | 'reviewed' | 'estimated' | 'reopened'
}
type Cost = Evidence & {
  key: string
  amount: number
  type: string
  batch: number | null
}
export type RedxPage = {
  version: number
  days: number
  today: string
  urgent: number
  shipments: Shipment[]
  batches: Batch[]
  costs: Cost[]
}
const { page } = defineProps<{ page: RedxPage }>()
const emit = defineEmits<{ saved: [message: string] }>()
const label = (s: Shipment) =>
  short(s) + (s.case_no ? ' · Replacement ' + s.case_no : ' · Original')
const display = (n: number | null) => (n === null ? 'Unknown' : money(n))
const signed = (n: number) => (n < 0 ? '−' : '') + money(Math.abs(n))
const value = (n: number) =>
  n ? (n < 0 ? '-' : '') + decimal(Math.abs(n)) : ''
const byKey = new Map(page.shipments.map((s) => [s.key, s]))
const batch = ref<Batch>()
const parcel = ref<Shipment>()
const cost = ref<Cost>()
const mode = ref<'bank' | 'cost' | 'gross'>('bank')
const editor = ref<HTMLElement>()
const day = ref(page.today),
  proof = ref(''),
  net = ref(''),
  fee = ref(''),
  adjustment = ref('')
const selected = ref<Record<string, string>>({}),
  costs = ref<number[]>([])
const search = ref(''),
  partial = ref(false),
  apply = ref('')
const ack = ref(false),
  estimate = ref(false),
  correctBank = ref(false)
const costType = ref('return'),
  amount = ref(''),
  withdraw = ref(false)
const days = ref(page.days),
  more = ref(false),
  all = ref(false)
const review = page.batches.filter((b) =>
  ['open', 'reopened'].includes(b.status),
)
const status = {
  open: 'Unmatched',
  verified: 'Verified',
  estimated: 'Estimated only',
  reviewed: 'Reviewed · still open',
  reopened: 'Reopened',
}
function start(b?: Batch, s?: Shipment, c?: Cost, gross = false) {
  if (dirty.value && !confirm('Discard unsaved changes?')) return
  dirty.value = false
  batch.value = b
  parcel.value = s
  cost.value = c
  mode.value = s ? (gross ? 'gross' : 'cost') : 'bank'
  day.value = b?.day ?? c?.day ?? page.today
  proof.value = b?.proof ?? c?.proof ?? ''
  net.value = b ? decimal(b.net) : ''
  fee.value = value(b?.fee ?? 0)
  adjustment.value = value(b?.adjustment ?? 0)
  selected.value = {}
  if (b)
    for (const [key, n] of Object.entries(b.targets)) {
      const row = byKey.get(key)
      if (row && !row.blocked && capacity(row) > 0)
        selected.value[key] = decimal(n)
    }
  costs.value = [...(b?.costs ?? [])]
  partial.value =
    !!b &&
    ((!!b.applied && b.applied < b.net) ||
      Object.keys(selected.value).some(
        (key) => poishaOf(selected.value[key]) !== capacity(byKey.get(key)!),
      ))
  apply.value = b && b.applied < b.net ? value(b.applied) : ''
  ack.value = estimate.value = false
  search.value = ''
  withdraw.value = correctBank.value = false
  costType.value = c?.type ?? (s?.state === 'failed' ? 'failed' : 'return')
  amount.value = c ? decimal(c.amount) : ''
  void nextTick(() => editor.value?.focus())
}
function capacity(s: Shipment) {
  return (s.remaining ?? 0) + (batch.value?.coverage[s.key] ?? 0)
}
const eligible = computed(() =>
  page.shipments.filter((s) => !s.blocked && capacity(s) > 0),
)
const visible = computed(() =>
  eligible.value.filter(
    (s) =>
      s.key in selected.value ||
      label(s).toLowerCase().includes(search.value.toLowerCase()),
  ),
)
function choose(s: Shipment) {
  if (s.key in selected.value) delete selected.value[s.key]
  else selected.value[s.key] = decimal(capacity(s))
}
const lines = computed(() =>
  eligible.value
    .filter((s) => s.key in selected.value)
    .map((s) => ({
      key: s.key,
      finance: s.finance,
      amount: partial.value ? poishaOf(selected.value[s.key]) : capacity(s),
    })),
)
const gross = computed(() => lines.value.reduce((n, l) => n + l.amount, 0))
const linked = computed(() =>
  page.costs.reduce(
    (n, c) => n + (costs.value.includes(c.id) ? c.amount : 0),
    0,
  ),
)
function confirmCurrent(s: Shipment) {
  if (dirty.value) return warn('Save or cancel the current entry first.')
  if (
    confirm(
      'Reject the pending correction and keep the existing verified evidence? Batches stay open for review.',
    )
  )
    write(
      { kind: 'confirm', key: s.key, finance: s.finance },
      'Current evidence confirmed.',
    )
}
function poishaOf(text: string) {
  return poisha(text) ?? NaN
}
const adjustmentValue = computed(() =>
  adjustment.value.startsWith('-')
    ? -poishaOf(adjustment.value.slice(1))
    : poishaOf(adjustment.value || '0'),
)
const budget = computed(() => {
  const received =
    poishaOf(net.value || '0') + poishaOf(fee.value || '0') + linked.value
  return Number.isSafeInteger(received) ? received - adjustmentValue.value : NaN
})
const difference = computed(() => gross.value - budget.value)
const valid = computed(() =>
  [gross.value, budget.value, linked.value, difference.value].every(
    Number.isSafeInteger,
  ),
)
watch(difference, () => {
  ack.value = estimate.value = false
})
watch(ack, (checked) => {
  if (!checked) estimate.value = false
})
const changedBank = computed(
  () =>
    batch.value &&
    (batch.value.net !== poishaOf(net.value) || batch.value.day !== day.value),
)
function write(input: object, message: string) {
  save<{ seq: number }>('settle', { version: page.version, ...input }, () =>
    emit('saved', message),
  )
}
function record() {
  const evidence = { day: day.value, proof: proof.value.trim() || undefined }
  if (mode.value === 'bank') {
    if (
      !valid.value ||
      !net.value ||
      lines.value.some(
        (l) => !l.amount || l.amount > capacity(byKey.get(l.key)!),
      )
    )
      return warn('Check coverage and amounts. Use up to two decimal places.')
    const applied =
      lines.value.length && partial.value && apply.value
        ? poishaOf(apply.value)
        : undefined
    if (
      applied !== undefined &&
      (!applied ||
        applied > poishaOf(net.value) ||
        applied !== poishaOf(net.value) + difference.value)
    )
      return warn(
        'The applied bank amount and documented charges must cover the selected gross exactly.',
      )
    write(
      {
        kind: 'batch',
        id: batch.value?.id,
        ...evidence,
        net: poishaOf(net.value),
        fee: poishaOf(fee.value || '0'),
        adjustment: adjustmentValue.value,
        costs: costs.value,
        lines: lines.value,
        apply: applied,
        acknowledged: difference.value !== 0 && ack.value,
        estimate:
          estimate.value && ack.value && difference.value > 0
            ? difference.value
            : 0,
        correct_bank: correctBank.value,
      },
      batch.value ? 'Batch updated.' : 'Bank record saved.',
    )
    return
  }
  const s = parcel.value!
  const n = poisha(amount.value)
  if (!withdraw.value && n === null) return warn('Check the amount in taka.')
  if (mode.value === 'cost') {
    write(
      {
        kind: 'cost',
        id: cost.value?.id,
        key: s.key,
        finance: s.finance,
        ...evidence,
        type: costType.value,
        amount: n,
      },
      'Courier cost saved.',
    )
    return
  }
  const correction = {
    previous: s.collection,
    reason: 'correction',
    ...(withdraw.value ? { withdraw: true } : { amount: n }),
  }
  save<{ blocked?: boolean }>(
    'change',
    {
      reference: s.reference,
      version: s.version,
      revision: s.revision,
      finance: s.finance,
      verified: true,
      settlement: page.version,
      ...(s.case_no
        ? {
            action: 'case',
            case_no: s.case_no,
            step: 'collection',
            payload: correction,
          }
        : { action: 'collection', ...correction }),
    },
    (r) =>
      emit(
        'saved',
        r.blocked
          ? 'Correction pending. Review the linked transfers below.'
          : 'Gross corrected. Review affected batches.',
      ),
  )
}
</script>

<template>
  <div class="heading">
    <h1>REDX settlements</h1>
    <a href="/payments">Payments</a>
  </div>
  <p v-if="page.urgent">
    <a href="#review"
      >{{ page.urgent }} overdue or blocked · Review parcels ↓</a
    >
  </p>
  <div class="columns redx">
    <section ref="editor" tabindex="-1" class="card">
      <div class="split">
        <h2>
          {{
            mode === 'gross'
              ? 'Correct gross'
              : mode === 'cost'
                ? 'Courier expense'
                : batch
                  ? 'Batch ' + batch.id
                  : 'Bank receipt'
          }}
        </h2>
        <button v-if="batch || parcel" @click="start()">Cancel</button>
      </div>
      <form @submit.prevent="record" @input="dirty = true" autocomplete="off">
        <template v-if="mode === 'bank'">
          <p>Choose covered parcels or save an unmatched receipt.</p>
          <p v-if="batch" class="risk">
            Review the selection before saving. A revision releases the previous
            match and estimate. Unavailable parcels are excluded.
          </p>
          <label v-if="eligible.length > 6"
            >Find parcel<input type="search" v-model="search"
          /></label>
          <div class="choices">
            <div v-for="s in visible" :key="s.key">
              <label
                ><input
                  type="checkbox"
                  :checked="s.key in selected"
                  @change="choose(s)"
                />
                <span
                  >{{ label(s) }}<br /><strong>{{ money(capacity(s)) }}</strong
                  ><small v-if="s.overdue"> · Review due</small></span
                >
              </label>
              <label v-if="partial && s.key in selected"
                >Gross to cover<input
                  inputmode="decimal"
                  v-model="selected[s.key]"
                  required
              /></label>
            </div>
            <p v-if="!visible.length">No matching gross available.</p>
          </div>
          <label v-if="lines.length"
            ><input type="checkbox" v-model="partial" /> Partial payout</label
          >
          <label
            >Actual bank receipt · ৳<input
              inputmode="decimal"
              required
              v-model="net"
              placeholder="0.00"
          /></label>
          <label
            >Verified deductions · optional<input
              inputmode="decimal"
              v-model="fee"
              placeholder="Leave blank if unknown"
          /></label>
          <small
            >Exclude expenses linked below. Enter only confirmed amounts.</small
          >
          <label v-if="partial && lines.length"
            >Bank amount to apply · optional<input
              inputmode="decimal"
              v-model="apply"
              placeholder="Full receipt"
          /></label>
        </template>
        <template v-else-if="parcel">
          <p>{{ label(parcel) }} · {{ parcel.state }}</p>
          <template v-if="mode === 'gross'">
            <p>Current gross · {{ display(parcel.gross) }}</p>
            <p class="risk">
              Changes customer receipts and can reopen case work. All linked
              matches will reopen. Bank receipts and completed refunds stay
              recorded.
            </p>
            <label
              ><input type="checkbox" v-model="withdraw" /> Withdraw
              verification to unknown</label
            >
          </template>
          <label v-else
            >Expense type<select v-model="costType" :disabled="!!cost">
              <option value="failed">Failed delivery</option>
              <option value="return">Return</option>
            </select></label
          >
          <label v-if="!withdraw"
            >{{
              mode === 'gross' ? 'Corrected total gross' : 'Verified expense'
            }}
            · ৳<input inputmode="decimal" required v-model="amount"
          /></label>
          <p v-if="mode === 'cost'">
            Record the total once for this parcel and type. If REDX deducted it,
            link it in the bank batch and exclude it from other deductions.
          </p>
          <label
            ><input type="checkbox" required /> I checked the actual
            evidence</label
          >
        </template>
        <details v-if="mode !== 'gross'" :open="!!batch || !!cost">
          <summary>
            Date, reference{{ mode === 'bank' ? ' & adjustments' : '' }}
          </summary>
          <label
            >Actual date · Dhaka<input
              type="date"
              required
              :max="page.today"
              v-model="day"
          /></label>
          <label
            >Unique reference · optional<input maxlength="80" v-model="proof"
          /></label>
          <template v-if="mode === 'bank'">
            <label
              >Documented adjustment<input
                v-model="adjustment"
                placeholder="0.00"
            /></label>
            <small
              >Positive adds to the bank payout. Use a minus for a
              reduction.</small
            >
            <p v-if="page.costs.length">Link expenses deducted here</p>
            <template v-for="c in page.costs" :key="c.id">
              <label v-if="c.amount && (!c.batch || c.batch === batch?.id)"
                ><input type="checkbox" v-model="costs" :value="c.id" />{{
                  label(byKey.get(c.key)!)
                }}
                · {{ c.type }} · {{ money(c.amount) }}</label
              >
            </template>
          </template>
        </details>
        <template v-if="mode === 'bank' && valid">
          <div class="summary" aria-live="polite">
            <div class="split">
              Selected gross <b>{{ money(gross) }}</b>
            </div>
            <div v-if="linked" class="split">
              Linked expenses <b>{{ money(linked) }}</b>
            </div>
            <strong v-if="!lines.length">{{
              net ? 'Unmatched receipt' : 'No parcels selected'
            }}</strong>
            <strong v-else-if="difference" class="risk"
              >{{ difference > 0 ? 'Unexplained' : 'Excess' }} ·
              {{ money(Math.abs(difference)) }}</strong
            >
            <strong v-else>Exact match · {{ money(gross) }}</strong>
            <p v-if="difference && lines.length">
              {{
                partial && apply
                  ? 'Only the applied amount will be matched.'
                  : 'No allocation until the amounts match. Use Partial payout for a documented share.'
              }}
            </p>
          </div>
          <details v-if="difference && lines.length" :open="ack">
            <summary>Review an unresolved difference</summary>
            <label
              ><input type="checkbox" v-model="ack" /> I reviewed this
              difference</label
            >
            <label v-if="ack && difference > 0"
              ><input type="checkbox" v-model="estimate" /> I attribute
              {{ money(difference) }} to estimated courier charges</label
            >
            <small>Estimates stay unverified. The balance remains open.</small>
          </details>
          <label v-if="changedBank"
            ><input type="checkbox" required v-model="correctBank" /> I verified
            the bank correction</label
          >
        </template>
        <button class="primary full">
          {{
            mode === 'gross'
              ? 'Review & correct gross'
              : mode === 'cost'
                ? 'Save expense'
                : batch
                  ? 'Update batch'
                  : 'Save receipt'
          }}
        </button>
      </form>
    </section>
    <section>
      <h2>Bank batches</h2>
      <p>
        {{ review.length }} to check ·
        {{
          page.batches.filter((b) => b.status !== 'verified').length
        }}
        unresolved · {{ page.batches.length }} recorded
      </p>
      <div
        v-for="b in more
          ? page.batches
          : page.batches.filter((b, i) => i < 3 || b.status !== 'verified')"
        :key="b.id"
        class="card"
      >
        <div class="split">
          <strong>Batch {{ b.id }} · {{ money(b.net) }}</strong
          ><button @click="start(b)">Review batch</button>
        </div>
        <small>{{ b.day }} · {{ status[b.status] }}</small>
        <p
          v-if="
            b.difference &&
            Object.keys(b.targets).length &&
            b.status !== 'reopened'
          "
        >
          {{ b.difference > 0 ? 'Unexplained' : 'Excess' }} ·
          {{ money(Math.abs(b.difference)) }}
        </p>
        <p v-if="b.estimate">
          Estimated charges · {{ money(b.estimate) }} · unverified
        </p>
        <p v-if="b.applied !== b.net">
          Unallocated bank receipt · {{ money(b.net - b.applied) }}
        </p>
        <details>
          <summary>Allocation &amp; charges</summary>
          <p>
            Matched gross · {{ money(b.allocated) }}<br />Verified deductions ·
            {{ money(b.fee) }}<br />Linked costs · {{ money(b.linked)
            }}<br />Adjustment · {{ signed(b.adjustment) }}
          </p>
          <p v-for="(n, k) in b.targets" :key="k">
            {{ label(byKey.get(k)!) }} · {{ money(n) }}
            {{ b.coverage[k] ? 'matched' : 'selected only' }}
          </p>
          <details v-if="b.history.length">
            <summary>Earlier entries</summary>
            <p v-for="h in b.history" :key="h.seq">
              {{ h.day }} · {{ status[h.status] }}<br />
              Bank {{ money(h.net) }} · Applied {{ money(h.applied) }} · Gross
              matched {{ money(h.allocated) }}<br />
              Deductions {{ money(h.fee + h.linked) }} · Adjustment
              {{ signed(h.adjustment) }} · Estimated {{ money(h.estimate) }}
            </p>
          </details>
        </details>
      </div>
      <button v-if="page.batches.length > 3" @click="more = !more">
        {{ more ? 'Show fewer' : 'All bank batches' }}
      </button>
    </section>
  </div>
  <section class="card redx" id="review" tabindex="-1">
    <h2>Parcel review</h2>
    <p>Dhaka time · Review after {{ page.days }} days</p>
    <details>
      <summary>Change review timing</summary>
      <label
        >Days<input type="number" min="1" max="365" v-model.number="days"
      /></label>
      <button
        @click="
          !dirty
            ? write({ kind: 'days', days }, 'Review timing updated.')
            : warn('Save or cancel the current entry first.')
        "
      >
        Save timing
      </button>
    </details>
    <label
      ><input type="checkbox" v-model="all" /> Include fully covered and zero
      gross</label
    >
    <article
      v-for="s in page.shipments.filter(
        (s) => all || s.blocked || s.remaining !== 0,
      )"
      :key="s.key"
    >
      <a :href="'/order/' + s.order">{{ label(s) }} ↗</a>
      <p>
        {{ s.state }} · {{ s.day }} · Outstanding
        <strong>{{ display(s.remaining) }}</strong>
      </p>
      <p v-if="s.review" :class="{ risk: s.overdue }">
        Review {{ s.overdue ? 'overdue' : 'due' }} · {{ s.review }}
      </p>
      <div v-if="s.blocked" class="risk">
        <strong
          >Blocked correction · proposed {{ display(s.blocked.amount) }}</strong
        >
        <p>
          Check the order’s completed refunds and case history. Retry with
          supported evidence. Never reverse an actual payment to make totals
          match.
        </p>
        <button @click="confirmCurrent(s)">Reconfirm current gross</button>
      </div>
      <details :open="!!s.blocked">
        <summary>Gross, costs &amp; corrections</summary>
        <p>
          Booked {{ money(s.booked) }} · Expected {{ money(s.expected) }} ·
          Gross {{ display(s.gross) }}
        </p>
        <p v-if="s.checked">Last check · {{ when(s.checked) }}</p>
        <a v-if="s.gross === null" :href="'/order/' + s.order"
          >Verify collection ↗</a
        >
        <button
          v-if="s.collection"
          @click="start(undefined, s, undefined, true)"
        >
          Correct gross
        </button>
        <button @click="start(undefined, s)">Record courier cost</button>
        <p v-for="c in page.costs.filter((c) => c.key === s.key)" :key="c.id">
          {{ c.type }} · {{ money(c.amount) }} · {{ c.day }}
          <span v-if="c.batch">Deducted in batch {{ c.batch }}</span>
          <button v-else @click="start(undefined, s, c)">
            Correct expense
          </button>
        </p>
      </details>
    </article>
  </section>
</template>

<style scoped>
.redx {
  margin-bottom: 20px;
}
.redx summary {
  cursor: pointer;
  padding: 14px 0;
  font-weight: 600;
}
.redx article,
.choices > div {
  border-top: 1px solid var(--line);
  padding: 12px 0;
}
.choices {
  max-height: 260px;
  overflow: auto;
  margin-bottom: 10px;
}
.choices label {
  margin: 0;
  min-height: 44px;
}
.summary {
  margin: 12px 0;
  padding: 14px;
  background: #f2f2e9;
  border-radius: 10px;
  line-height: 1.6;
}
.summary p {
  margin: 4px 0;
  font-size: 14px;
}
.redx .split {
  flex-wrap: wrap;
}
.redx small {
  line-height: 1.45;
}
</style>
