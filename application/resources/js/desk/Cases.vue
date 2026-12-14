<script setup lang="ts">
import { computed, ref } from 'vue'
import { command, dirty, financialChange, variant, type Order } from './core'
import CaseDetail from './CaseDetail.vue'

const { order } = defineProps<{ order: Order }>()
const emit = defineEmits<{ go: [string, string] }>()
const d = order.balance.delivery!
const available = order.balance.eligible
const sources = {
  accepted: 'Accepted by customer',
  returning: 'Already returning',
  missing: 'Missing or unresolved',
}
type Source = keyof typeof sources
const options = (Object.keys(sources) as Source[]).filter((s) =>
  d.shipped.some((id) => available[id][s] > 0),
)
const source = ref<Source>(options[0])
const pieces = computed(() =>
  d.shipped
    .map((line, i) => ({
      line,
      limit: available[line][source.value],
      item: order.lines[i],
    }))
    .filter((p) => p.limit),
)
const qty = ref<Record<number, number>>({})
const reason = ref('')
const receipt = ref('')
const date = new Intl.DateTimeFormat('sv-SE', {
  timeZone: 'Asia/Dhaka',
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
  hour: '2-digit',
  minute: '2-digit',
  hourCycle: 'h23',
})
  .format(new Date())
  .replace(' ', 'T')
const requested = ref(date)
function choose() {
  reason.value = source.value === 'accepted' ? '' : 'transit'
  qty.value = Object.fromEntries(
    pieces.value.map((p) => [p.line, pieces.value.length === 1 ? 1 : 0]),
  )
}
choose()
function submit() {
  const items = pieces.value
    .filter((p) => qty.value[p.line] > 0)
    .map((p) => ({ line: p.line, quantity: qty.value[p.line] }))
  financialChange(
    order,
    {
      ...command(order, 'case'),
      step: 'request',
      verified: true,
      payload: {
        source: source.value,
        reason: reason.value,
        received_at: d.day + 'T' + receipt.value,
        requested_at: requested.value,
        items,
      },
    },
    () => emit('go', '/order/' + order.id + '#cases', 'Return request saved.'),
  )
}
</script>
<template>
  <section class="card" id="cases" tabindex="-1">
    <h2>Returns &amp; exchanges</h2>
    <details v-if="options.length">
      <summary>New return or exchange</summary>
      <form @submit.prevent="submit" @input="dirty = true">
        <label
          >Pieces from<select v-model="source" @change="choose">
            <option v-for="s in options" :value="s">{{ sources[s] }}</option>
          </select></label
        >
        <label v-for="p in pieces" :key="p.line"
          >{{ p.item.name }} · {{ variant(p.item) }} · {{ p.limit }} eligible
          <input
            type="number"
            inputmode="numeric"
            required
            min="0"
            :max="p.limit"
            v-model.number="qty[p.line]"
          />
        </label>
        <label
          >Reason<select v-model="reason" required>
            <option disabled value="">Choose reason</option>
            <template v-if="source === 'accepted'">
              <option value="fit">Fit or preference</option>
              <option value="mind">Change of mind</option>
            </template>
            <template v-else>
              <option value="refused">Refused</option>
              <option value="transit">Courier return or loss</option>
            </template>
            <option value="wrong">Wrong item</option>
            <option value="defect">Defect</option>
          </select></label
        >
        <label
          >{{
            source === 'accepted' ? 'Customer receipt' : 'Delivery attempt'
          }}
          on {{ d.day }} · Dhaka
          <input type="time" required v-model="receipt" />
        </label>
        <label
          >Request time · Dhaka<input
            type="datetime-local"
            required
            v-model="requested"
        /></label>
        <small v-if="source === 'accepted'"
          >72-hour review window. Always check applicable rights.</small
        >
        <p v-else>Already excluded from the order total. No second credit.</p>
        <button
          class="primary full"
          :disabled="!Object.values(qty).some((q) => q > 0)"
        >
          Save request
        </button>
      </form>
    </details>
    <p v-else>All original pieces are accounted for.</p>
    <CaseDetail
      v-for="c in order.balance.cases"
      :key="c.number"
      :order="order"
      :item="c"
      @go="(url, message) => emit('go', url, message)"
    />
  </section>
</template>
<style scoped>
button {
  margin-top: 16px;
}
input {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
</style>
