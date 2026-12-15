<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  command,
  dirty,
  financialChange,
  money,
  variant,
  type EligibleReplacement,
  type Order,
} from './core'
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
const originalOptions = (Object.keys(sources) as Source[]).filter((s) =>
  d.shipped.some((id) => (available[id]?.[s] ?? 0) > 0),
)
const replacementOptions = (order.balance.eligible_replacements ?? []).filter(
  (r) => r.remaining > 0,
)
const hasOriginal = originalOptions.length > 0
const hasAnyEligible = hasOriginal || replacementOptions.length > 0

// Parcel target: 'original' or 'replacement:<parent_case>'.
// When only original pieces are eligible (the common case), no extra picker is shown.
const target = ref<string>(
  hasOriginal
    ? 'original'
    : replacementOptions[0]
      ? 'replacement:' + replacementOptions[0].parent_case
      : 'original',
)
const activeReplacement = computed<EligibleReplacement | null>(() => {
  if (!target.value.startsWith('replacement:')) return null
  const parentNo = Number(target.value.slice('replacement:'.length))
  return (
    replacementOptions.find((r) => r.parent_case === parentNo) ?? null
  )
})
const source = ref<Source>(originalOptions[0] ?? 'accepted')
const pieces = computed(() =>
  d.shipped
    .map((line, i) => ({
      line,
      limit: available[line]?.[source.value] ?? 0,
      item: order.lines[i],
    }))
    .filter((p) => p.limit > 0),
)
const qty = ref<Record<number, number>>({})
const repQty = ref(1)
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

const activeDay = computed(() => activeReplacement.value?.day ?? d.day)
const activeSource = computed<Source>(() =>
  activeReplacement.value ? 'accepted' : source.value,
)
const canSubmit = computed(() => {
  if (activeReplacement.value) {
    return (
      Number.isSafeInteger(repQty.value) &&
      repQty.value >= 1 &&
      repQty.value <= activeReplacement.value.remaining
    )
  }
  return Object.values(qty.value).some((q) => q > 0)
})

function replacementOptionLabel(r: EligibleReplacement): string {
  const details = variant({
    name: r.name,
    kind: r.item_kind,
    colour: r.colour,
    size: r.size,
  })
  return `${r.label} · ${r.name} · ${details} · ${r.day} (${r.remaining} eligible)`
}

function chooseTarget() {
  receipt.value = ''
  if (activeReplacement.value) {
    reason.value = ''
    repQty.value = 1
    return
  }
  choose()
}

function choose() {
  reason.value = source.value === 'accepted' ? '' : 'transit'
  qty.value = Object.fromEntries(
    pieces.value.map((p) => [p.line, pieces.value.length === 1 ? 1 : 0]),
  )
}
chooseTarget()

function submit() {
  if (activeReplacement.value) {
    const r = activeReplacement.value
    financialChange(
      order,
      {
        ...command(order, 'case'),
        step: 'request',
        verified: true,
        payload: {
          source: 'accepted',
          reason: reason.value,
          origin: r.origin,
          received_at: r.day + 'T' + receipt.value,
          requested_at: requested.value,
          items: [{ line: r.line, quantity: repQty.value }],
        },
      },
      () => emit('go', '/order/' + order.id + '#cases', 'Return request saved.'),
    )
    return
  }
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
    <details v-if="hasAnyEligible">
      <summary>New return or exchange</summary>
      <form @submit.prevent="submit" @input="dirty = true">
        <label v-if="replacementOptions.length">
          Delivered parcel
          <select v-model="target" @change="chooseTarget">
            <option v-if="hasOriginal" value="original">
              Original delivery · {{ d.day }}
            </option>
            <option
              v-for="r in replacementOptions"
              :key="r.parent_case"
              :value="'replacement:' + r.parent_case"
            >
              {{ replacementOptionLabel(r) }}
            </option>
          </select>
        </label>

        <template v-if="activeReplacement">
          <div class="sourceNote">
            <strong>{{ activeReplacement.label }}</strong> ·
            {{ activeReplacement.name }} ·
            {{
              variant({
                name: activeReplacement.name,
                kind: activeReplacement.item_kind,
                colour: activeReplacement.colour,
                size: activeReplacement.size,
              })
            }}<br />
            Agreed price {{ money(activeReplacement.unit_price) }} each ·
            Delivered {{ activeReplacement.day }} ·
            {{ activeReplacement.remaining }} of {{ activeReplacement.accepted }}
            accepted eligible
          </div>
          <label>
            Quantity to return or exchange
            <input
              type="number"
              inputmode="numeric"
              required
              min="1"
              :max="activeReplacement.remaining"
              v-model.number="repQty"
            />
          </label>
        </template>

        <template v-else>
          <label>
            Pieces from
            <select v-model="source" @change="choose">
              <option v-for="s in originalOptions" :key="s" :value="s">
                {{ sources[s] }}
              </option>
            </select>
          </label>
          <label v-for="p in pieces" :key="p.line">
            {{ p.item.name }} · {{ variant(p.item) }} · {{ p.limit }} eligible
            <input
              type="number"
              inputmode="numeric"
              required
              min="0"
              :max="p.limit"
              v-model.number="qty[p.line]"
            />
          </label>
        </template>

        <label>
          Reason
          <select v-model="reason" required>
            <option disabled value="">Choose reason</option>
            <template v-if="activeSource === 'accepted'">
              <option value="fit">Fit or preference</option>
              <option value="mind">Change of mind</option>
            </template>
            <template v-else>
              <option value="refused">Refused</option>
              <option value="transit">Courier return or loss</option>
            </template>
            <option value="wrong">Wrong item</option>
            <option value="defect">Defect</option>
          </select>
        </label>
        <label>
          {{
            activeSource === 'accepted'
              ? 'Customer receipt'
              : 'Delivery attempt'
          }}
          on {{ activeDay }} · Dhaka
          <input type="time" required v-model="receipt" />
        </label>
        <label>
          Request time · Dhaka
          <input type="datetime-local" required v-model="requested" />
        </label>
        <small v-if="activeSource === 'accepted'">
          {{
            activeReplacement
              ? '72-hour review window from replacement receipt. Always check applicable rights.'
              : '72-hour review window. Always check applicable rights.'
          }}
        </small>
        <p v-else>Already excluded from the order total. No second credit.</p>
        <button class="primary full" :disabled="!canSubmit">
          Save request
        </button>
      </form>
    </details>
    <p v-else>All delivered pieces are accounted for.</p>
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
input,
select {
  min-width: 0;
  max-width: 100%;
  box-sizing: border-box;
}
.sourceNote {
  background: #f8f7f1;
  border: 1px solid var(--line);
  border-radius: 8px;
  padding: 10px 12px;
  margin: 10px 0;
  font-size: 14px;
  overflow-wrap: anywhere;
}
</style>
