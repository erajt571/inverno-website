<script setup lang="ts">
import { computed, ref } from 'vue'
import { variant, type Order, type ReturnItem } from './core'
const { order, items, back, wrong } = defineProps<{
  order: Order
  items: ReturnItem[]
  back?: boolean
  wrong?: boolean
}>()
const emit = defineEmits<{ act: [string, object] }>()
const rows = ref(
  items
    .map((i) => ({
      line: i.line,
      name: i.name,
      kind: i.kind,
      colour: i.colour ?? null,
      size: i.size ?? null,
      waiting: i.quantity - i.received - i.lost,
      here: i.received - i.sellable - i.damaged,
      quantity: i.quantity - i.received - i.lost,
      sellable: 0,
      damaged: 0,
      lost: 0,
      actual: 0,
    }))
    .filter((i) => i.waiting + i.here > 0),
)
function rowLabel(r: (typeof rows.value)[number]) {
  if (r.name) {
    return (
      r.name +
      ' · ' +
      variant({
        name: r.name,
        kind: r.kind ?? 'single',
        colour: r.colour,
        size: r.size,
      })
    )
  }
  const orig = order.lines[order.balance.delivery!.shipped.indexOf(r.line)]
  return orig ? orig.name + ' · ' + variant(orig) : 'Returned piece'
}
const mode = ref(rows.value.some((i) => i.here) ? 'inspect' : 'together')
const checked = ref(false)
const confirmed = ref(false)
const lost = ref(false)
const complete = computed(() =>
  rows.value.every(
    (i) => i.sellable + i.damaged + i.lost === i.waiting + i.here,
  ),
)
function submit() {
  if (mode.value === 'receive') {
    emit('act', back ? 'receive_back' : 'receive', {
      items: rows.value
        .filter((i) => i.quantity > 0)
        .map(({ line, quantity }) => ({ line, quantity })),
    })
    return
  }
  const parts = rows.value
    .filter((i) => i.sellable + i.damaged + i.lost > 0)
    .map((i) => ({
      line: i.line,
      sellable: i.sellable,
      damaged: i.damaged,
      lost: i.lost,
      ...(wrong && i.sellable ? { actual_sku: i.actual } : {}),
    }))
  emit('act', back ? 'inspect_back' : 'inspect', {
    items: parts,
    received: mode.value === 'together',
    ...(!back ? { approved: complete.value && confirmed.value } : {}),
  })
}
</script>
<template>
  <form @submit.prevent="submit">
    <h3>{{ back ? 'Returned replacement' : 'Returned pieces' }}</h3>
    <label
      >Action<select v-model="mode" @change="checked = confirmed = false">
        <option value="together">Receive &amp; inspect now</option>
        <option value="receive">Receive only</option>
        <option value="inspect">Inspect received pieces</option>
      </select></label
    >
    <div v-for="r in rows" :key="r.line" @input="checked = confirmed = false">
      <strong v-if="!back">{{ rowLabel(r) }}</strong>
      <p>{{ r.waiting }} expected · {{ r.here }} awaiting inspection</p>
      <label v-if="mode === 'receive'"
        >Received now<input
          type="number"
          inputmode="numeric"
          required
          min="0"
          :max="r.waiting"
          v-model.number="r.quantity"
      /></label>
      <template v-else>
        <label
          >Sellable<input
            type="number"
            inputmode="numeric"
            min="0"
            required
            :max="mode === 'inspect' ? r.here : r.waiting"
            v-model.number="r.sellable"
        /></label>
        <label v-if="wrong && r.sellable"
          >Actual item received<select v-model="r.actual" required>
            <option disabled :value="0">Verify product and size</option>
            <option
              v-for="s in order.choices"
              :disabled="!s.balance"
              :value="s.sku"
            >
              {{ s.name }} · {{ variant(s) }}
            </option>
          </select></label
        >
        <label
          >Unfit or damaged<input
            type="number"
            inputmode="numeric"
            min="0"
            required
            :max="mode === 'inspect' ? r.here : r.waiting"
            v-model.number="r.damaged"
        /></label>
        <details v-if="r.waiting">
          <summary>Confirmed loss</summary>
          <label
            >Lost in transit<input
              type="number"
              inputmode="numeric"
              min="0"
              required
              :max="r.waiting"
              v-model.number="r.lost"
          /></label>
          <label v-if="r.lost"
            ><input type="checkbox" required v-model="lost" /> Loss verified.
            Leave unresolved pieces pending.</label
          >
        </details>
      </template>
    </div>
    <label
      ><input type="checkbox" required v-model="checked" />
      {{
        mode === 'receive'
          ? 'I physically received these pieces.'
          : 'I verified these counts. Restock only inspected, sellable pieces.'
      }}</label
    >
    <label v-if="!back && complete && mode !== 'receive'"
      ><input type="checkbox" v-model="confirmed" /> Approve agreed terms now.
      Any refund is due within 48 hours.</label
    >
    <button class="primary full" :disabled="!checked">
      {{
        mode === 'receive'
          ? 'Record receipt'
          : confirmed && complete
            ? 'Inspect & approve'
            : 'Save inspection'
      }}
    </button>
  </form>
</template>
