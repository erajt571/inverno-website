<script setup lang="ts">
import { computed, ref } from 'vue'
import { decimal } from '../bag'
import {
  command, money, poisha, request, run, save, when,
  type Amounts, type Order, type Payment,
} from './core'

const { order, target, clearing } = defineProps<{
  order: Order
  target: Payment
  clearing: boolean
}>()
const emit = defineEmits<{ done: [string]; cancel: [] }>()
type Position = Amounts & {
  obligations: { number: number; due: number | null; refund: number; deadline: string | null }[]
}
type Preview = {
  amount: number
  actual: number
  available: number
  blocked: string | null
  before: Position
  after: Position
  fingerprint: string
}
const labels = {
  paid: 'Received', returned: 'Refunded', net: 'Net paid',
  due: 'Still due', refund: 'Refund due',
}
const amount = ref(decimal(target.review?.amount ?? target.active))
const actual = ref('')
const proof = ref('')
const preview = ref<Preview>()
const verified = ref(false)
const data = computed(() => ({
  ...command(order, clearing ? 'clear_review' : 'reverse'),
  original: target.entry,
  amount: poisha(amount.value),
  actual: poisha(actual.value),
  proof: proof.value,
  verified: true,
  ...(clearing ? { review: target.review?.seq } : {}),
}))
const valid = computed(() => proof.value && data.value.actual !== null &&
  (clearing ? data.value.actual === target.active :
    data.value.amount && data.value.amount <= target.active))
function submit() {
  if (!valid.value) return
  if (!clearing && !preview.value) {
    const input = data.value
    return run(() => request<Preview>('preview', input), result => {
      if (input === data.value) preview.value = result
    })
  }
  if (!verified.value) return
  const blocked = preview.value?.blocked
  save('change', {
    ...data.value,
    ...(!clearing && { fingerprint: preview.value?.fingerprint }),
  }, () => emit('done', clearing ? 'Review complete. Recording kept.' :
    blocked ? 'Review saved. Balances unchanged.' : 'Recording corrected. No money moved.'))
}
</script>

<template>
  <form autocomplete="off" @submit.prevent="submit">
    <h3>{{ clearing ? 'Check recording' : 'Correct recording' }} · Entry {{ target.entry }}</h3>
    <p>
      {{ target.kind === 'receipt' ? 'Received' : 'Refunded' }}
      {{ money(target.amount) }} · {{ when(target.created_at) }}<br />
      Active {{ money(target.active) }} · Available {{ money(target.available) }}
    </p>
    <p v-if="clearing">Keep the active amount only if it matches your transfer record.</p>
    <p v-else>Only correct an amount recorded by mistake. Record new transfers separately.</p>
    <template v-if="!preview">
      <label v-if="!clearing">
        Amount recorded in error
        <input v-model="amount" inputmode="decimal" required />
      </label>
      <p v-if="!clearing && (data.amount ?? 0) > target.active" class="risk">
        Check the active amount.
      </p>
      <label>
        Total actually {{ target.kind === 'receipt' ? 'received' : 'refunded' }} for this entry
        <input v-model="actual" placeholder="0.00" inputmode="decimal" required />
      </label>
      <p v-if="clearing && actual && data.actual !== target.active" class="risk">
        The amounts differ. Check the transfer before closing this review.
      </p>
      <label>
        Private verification reference
        <input v-model.trim="proof" maxlength="80" required spellcheck="false" />
      </label>
    </template>
    <section v-else aria-live="polite">
      <strong>Correction · {{ money(preview.amount) }}</strong>
      <p>Verified transfer · {{ money(preview.actual) }}</p>
      <p v-if="preview.blocked" class="risk">{{ preview.blocked }} Balances stay unchanged.</p>
      <table>
        <thead><tr><th></th><th>Before</th><th>After</th></tr></thead>
        <tbody>
          <tr v-for="(label, field) in labels" :key="field">
            <th>{{ label }}</th>
            <td>{{ preview.before[field] === null ? '—' : money(preview.before[field]) }}</td>
            <td>{{ preview.after[field] === null ? '—' : money(preview.after[field]) }}</td>
          </tr>
        </tbody>
      </table>
      <template v-for="(item, i) in preview.after.obligations" :key="item.number">
        <p v-if="item.due !== preview.before.obligations[i]?.due ||
          item.refund !== preview.before.obligations[i]?.refund">
          {{ item.number ? 'Case ' + item.number : 'Order' }} ·
          {{ item.refund ? 'Refund ' + money(item.refund) : 'Due ' + money(item.due ?? 0) }}
          <span v-if="item.deadline"> by {{ when(item.deadline) }}</span>
          <span v-else-if="preview.before.obligations[i]?.deadline">
            · Previous deadline {{ when(preview.before.obligations[i]!.deadline!) }}
          </span>
        </p>
      </template>
      <button type="button" @click="preview = undefined; verified = false">Edit details</button>
    </section>
    <label v-if="clearing || preview">
      <input type="checkbox" required v-model="verified" />
      {{ clearing ? 'I verified the active recording is correct.' :
        preview?.blocked ? 'Save this for review without changing the recording.' :
        'I verified the error. No money will move.' }}
    </label>
    <p v-if="preview?.blocked && target.review">A review is already open for this entry.</p>
    <button v-else class="primary full" :disabled="!valid">
      {{ clearing ? 'Keep recording and close review' : !preview ? 'Preview correction' :
        preview.blocked ? 'Save for review' : 'Confirm correction' }}
    </button>
    <button type="button" @click="emit('cancel')">Cancel</button>
  </form>
</template>

<style scoped>
table { width: 100%; font-variant-numeric: tabular-nums; table-layout: fixed; overflow-wrap: anywhere; }
th, td { text-align: right; padding-block: 5px; font-size: 14px; }
th:first-child { text-align: left; }
button { margin-top: 12px; }
</style>
