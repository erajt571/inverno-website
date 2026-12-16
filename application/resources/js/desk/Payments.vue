<script setup lang="ts">
import { computed, ref, nextTick } from 'vue'
import Correction from './Correction.vue'
import { decimal } from '../bag'
import {
  command,
  dirty,
  money,
  poisha,
  locked,
  financialChange,
  when,
  type Order,
  type Payment,
} from './core'

const { order } = defineProps<{ order: Order }>()
const emit = defineEmits<{ go: [string, string]; editing: [boolean] }>()
const balance = order.balance
const caseNo = ref(0)
const linked = computed(() =>
  balance.cases.find((c) => c.number === caseNo.value),
)
const refundable = computed(
  () => linked.value?.refund ?? balance.ordinaryRefund,
)
const methods = {
  cash: 'Cash',
  bank: 'Bank',
  bkash: 'bKash',
  other: 'Other direct',
}
const titles = {
  receipt: 'Payment received',
  refund: 'Refund sent',
  reverse: 'Correction',
}
const action = ref<Payment['kind']>()
const target = ref<Payment>()
const clearing = ref(false)
const reviews = computed(() => balance.history.filter(row => row.review))
const amount = ref(''),
  method = ref(''),
  proof = ref(''),
  agreed = ref(false)
const field = ref<HTMLInputElement>()
const value = computed(() => poisha(amount.value) ?? 0)
const limit = computed(
  () =>
    (action.value === 'refund' ? refundable.value : Number.MAX_SAFE_INTEGER),
)
const fractional = computed(
  () =>
    action.value === 'refund' &&
    !!(refundable.value % 100 || value.value % 100),
)
function open(kind?: Payment['kind'], event?: Payment, number = 0, clear = false) {
  if (
    kind &&
    dirty.value &&
    !confirm('Leave your other unsaved changes to record a payment?')
  )
    return
  caseNo.value = number
  action.value = kind
  target.value = event
  clearing.value = clear
  amount.value =
    kind === 'refund'
      ? decimal(refundable.value)
      : ''
  method.value = proof.value = ''
  agreed.value = false
  dirty.value = !!kind
  emit('editing', !!kind)
  if (kind) void nextTick(() => {
    if (event) document.querySelector<HTMLElement>('#payments form')?.scrollIntoView()
    else field.value?.focus()
  })
}
function record() {
  const kind = action.value
  if (
    locked.value ||
    !kind ||
    kind === 'reverse' ||
    !value.value ||
    value.value > limit.value ||
    (fractional.value && !agreed.value)
  )
    return
  const data = {
    ...command(order, kind),
    amount: value.value,
    verified: true,
    ...(kind === 'refund' && caseNo.value ? { case_no: caseNo.value } : {}),
    ...(balance.delivery && kind === 'receipt' ? { reason: 'late' } : {}),
    method: method.value,
    ...(proof.value ? { proof: proof.value } : {}),
    ...(fractional.value ? { exact_agreed: agreed.value } : {}),
  }
  financialChange(order, data, () =>
    emit(
      'go',
      '/order/' + order.id,
      titles[kind] + ' · ' + money(data.amount) + ' recorded.',
    ),
  )
}
</script>
<template>
  <section class="card" id="payments" tabindex="-1">
    <h2>Payments</h2>
    <div v-if="balance.paid" class="split">
      Received <strong>{{ money(balance.paid) }}</strong>
    </div>
    <div v-if="balance.returned" class="split">
      Refunded <strong>{{ money(balance.returned) }}</strong>
    </div>
    <div v-if="balance.refund" class="risk">
      <strong>Refund due · {{ money(balance.refund) }}</strong>
      <p v-if="balance.since">Due by {{ when(balance.since) }}</p>
    </div>
    <p v-else-if="balance.due === null">
      Agree delivery to confirm the balance.
    </p>
    <div v-else-if="order.status !== 'cancelled'" class="split">
      {{
        balance.delivery
          ? balance.delivery.gross === null
            ? 'Before courier verification'
            : 'Balance remaining'
          : 'Remaining on delivery'
      }}
      <strong>{{ money(balance.due) }}</strong>
    </div>
    <template v-if="!action">
      <article v-for="row in reviews" :key="row.entry" class="paymentRow"
        tabindex="-1" :id="'review-' + row.entry">
        <strong>Check entry {{ row.entry }} · {{ titles[row.kind] }} {{ money(row.amount) }}</strong>
        <p class="risk">{{ row.review!.reason }}</p>
        <p class="private">Reference · {{ row.review!.proof }}</p>
        <button v-if="row.active" @click="open('reverse', row)">Correct recording</button>
        <button @click="open('reverse', row, 0, true)">Verify and keep recording</button>
      </article>
      <button
        v-for="c in balance.cases.filter((c) => c.refund)"
        :key="c.number"
        class="primary full"
        @click="open('refund', undefined, c.number)"
      >
        Refund case {{ c.number }} · {{ money(c.refund) }}
      </button>
      <button
        v-if="balance.ordinaryRefund"
        class="primary full"
        @click="open('refund')"
      >
        Record refund{{
          balance.cases.length ? ' · ' + money(balance.ordinaryRefund) : ''
        }}
      </button>
      <button v-if="order.status !== 'cancelled'" @click="open('receipt')">
        {{ balance.delivery ? 'Record late direct payment' : 'Record payment' }}
      </button>
      <details v-if="balance.history.length">
        <summary>Payment history</summary>
        <div v-for="row in balance.history" :key="row.entry" class="paymentRow">
          <strong>{{ titles[row.kind] }} · {{ money(row.amount) }}</strong>
          <p>{{ when(row.created_at) }} · Agreement {{ row.revision }}</p>
          <p v-if="row.method">
            {{ methods[row.method as keyof typeof methods] }}
            <span class="private">{{ row.proof }}</span>
          </p>
          <p v-else>Against entry {{ row.original }} <span class="private">{{ row.proof }}</span></p>
          <p v-if="row.method && row.active !== row.amount">Active · {{ money(row.active) }}</p>
          <details v-if="row.reviews.length">
            <summary>Review history</summary>
            <p v-for="item in row.reviews" :key="item.seq">
              {{ when(item.created_at) }} ·
              {{ item.decision === 'blocked' ? 'Flagged' : item.decision === 'applied' ? 'Corrected' : 'Kept' }}
              · {{ money(item.amount) }}
              <br />Verified transfer {{ money(item.actual) }}
              <span class="private">{{ item.proof }}</span>
              <br v-if="item.reason" />{{ item.reason }}
            </p>
          </details>
          <small>Entry {{ row.entry }}</small>
          <button v-if="row.active && !row.review" @click="open('reverse', row)">
            Correct recording
          </button>
        </div>
      </details>
    </template>
    <Correction v-else-if="target" :order="order" :target="target" :clearing="clearing"
      @cancel="open()" @done="emit('go', '/order/' + order.id + '#payments', $event)" />
    <form v-else @submit.prevent="record" autocomplete="off">
      <p v-if="linked">
        Case {{ linked.number }} · Due by {{ when(linked.deadline!) }}
      </p>
      <p>
        {{
          action === 'receipt'
            ? 'Only direct payments you verified. Exclude requests and courier collections.'
            : 'Send the refund manually first. Recording it here moves no money.'
        }}
      </p>
      <label v-if="balance.delivery && action !== 'refund'">
        <input type="checkbox" required />
        I verified this direct payment separately from courier cash.
      </label>
      <label
        >Amount in taka
        <input
          ref="field"
          inputmode="decimal"
          v-model="amount"
          required
          placeholder="0.00"
          @input="agreed = false"
        />
      </label>
      <p v-if="amount && !value" class="risk">
        Enter a positive amount with up to two decimal places.
      </p>
      <p v-if="value > limit" class="risk">Available · {{ money(limit) }}</p>
      <p
        v-if="
          action === 'receipt' && balance.due !== null && value > balance.due
        "
        class="risk"
      >
        This will increase the refund due by {{ money(value - balance.due) }}.
      </p>
      <template v-if="action !== 'reverse'">
        <label
          >Method
          <select required v-model="method">
            <option value="" disabled>Choose method</option>
            <option v-for="(title, key) in methods" :value="key">
              {{ title }}
            </option>
          </select>
        </label>
        <details>
          <summary>Optional reference</summary>
          <label
            >Transaction reference<input
              v-model.trim="proof"
              maxlength="80"
              spellcheck="false"
          /></label>
        </details>
      </template>
      <label v-if="fractional"
        ><input type="checkbox" required v-model="agreed" /> Customer agreed to
        the exact refund and remaining balance of
        {{ money(Math.max(0, refundable - value)) }}.
      </label>
      <button class="primary full" :disabled="!value || value > limit">
        {{
          action === 'receipt' ? 'I received' : 'I refunded'
        }}
        {{ value ? money(value) : '' }}
      </button>
      <button type="button" @click="open()">Discard entry</button>
    </form>
  </section>
</template>
<style scoped>
.paymentRow {
  border-top: 1px solid #deded4;
  padding-block: 16px;
  overflow-wrap: anywhere;
}
.paymentRow p {
  margin: 4px 0;
}
button {
  margin-top: 12px;
}
form {
  margin-top: 16px;
}
</style>
