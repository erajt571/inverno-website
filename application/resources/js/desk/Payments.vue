<script setup lang="ts">
import { computed, ref, nextTick } from 'vue'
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
const amount = ref(''),
  method = ref(''),
  proof = ref(''),
  agreed = ref(false)
const field = ref<HTMLInputElement>()
const value = computed(() => poisha(amount.value) ?? 0)
const limit = computed(
  () =>
    target.value?.available ??
    (action.value === 'refund' ? balance.refund : Number.MAX_SAFE_INTEGER),
)
const fractional = computed(
  () =>
    action.value === 'refund' && !!(balance.refund % 100 || value.value % 100),
)
function open(kind?: Payment['kind'], event?: Payment) {
  if (
    kind &&
    dirty.value &&
    !confirm('Leave your other unsaved changes to record a payment?')
  )
    return
  action.value = kind
  target.value = event
  amount.value =
    kind === 'refund'
      ? decimal(balance.refund)
      : event
        ? decimal(event.available)
        : ''
  method.value = proof.value = ''
  agreed.value = false
  dirty.value = !!kind
  emit('editing', !!kind)
  if (kind) void nextTick(() => field.value?.focus())
}
function record() {
  const kind = action.value
  if (
    locked.value ||
    !kind ||
    !value.value ||
    value.value > limit.value ||
    (fractional.value && !agreed.value)
  )
    return
  const data = {
    ...command(order, kind),
    amount: value.value,
    verified: true,
    ...(balance.delivery && kind !== 'refund'
      ? { reason: kind === 'receipt' ? 'late' : 'correction' }
      : {}),
    ...(target.value
      ? { original: target.value.entry }
      : { method: method.value }),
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
      <p v-if="balance.since">Due since {{ when(balance.since) }}</p>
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
      <button
        v-if="balance.refund"
        class="primary full"
        @click="open('refund')"
      >
        Record refund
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
          <p v-else>Against entry {{ row.original }}</p>
          <small>Entry {{ row.entry }}</small>
          <button v-if="row.available" @click="open('reverse', row)">
            Correct entry {{ row.entry }}
          </button>
        </div>
      </details>
    </template>
    <form v-else @submit.prevent="record" autocomplete="off">
      <p v-if="target">
        Correct entry {{ target.entry }} · {{ titles[target.kind] }}
        {{ money(target.amount) }}. Reverse only the amount recorded in error.
        No money moves.
      </p>
      <p v-else>
        {{
          action === 'receipt'
            ? 'Only direct payments you verified. Exclude requests and courier collections.'
            : 'Send the refund manually first. Recording it here moves no money.'
        }}
      </p>
      <label v-if="balance.delivery && action !== 'refund'">
        <input type="checkbox" required />
        {{
          target
            ? 'I verified the original entry was wrong.'
            : 'I verified this direct payment separately from courier cash.'
        }}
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
      <template v-if="!target">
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
        {{ money(Math.max(0, balance.refund - value)) }}.
      </label>
      <button class="primary full" :disabled="!value || value > limit">
        {{
          target
            ? 'Reverse'
            : action === 'receipt'
              ? 'I received'
              : 'I refunded'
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
