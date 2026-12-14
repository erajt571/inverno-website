<script setup lang="ts">
import { ref } from 'vue'
import { type Item, variant, save, dirty, when, short } from './core'
const { item: s } = defineProps<{ item: Item }>()
const emit = defineEmits<{ go: [string, string] }>()
const action = ref(s.balance ? 'restock' : 'initialize'),
  quantity = ref<number>(),
  note = ref(''),
  independent = ref(false),
  verified = ref(false)
const titles: Record<string, string> = {
  initialize: 'First count',
  restock: 'Restock',
  correct: 'Count correction',
  dispatch: 'Dispatched',
}
function record() {
  if (
    !confirm(
      action.value === 'restock'
        ? 'Add ' + quantity.value + ' to physical stock?'
        : 'Set physical stock to ' +
            quantity.value +
            '? Reservations will stay in place.',
    )
  )
    return
  save(
    'count',
    {
      action: action.value,
      sku: s.sku,
      product: s.product,
      product_revision: s.product_revision,
      revision: s.balance?.revision || 0,
      quantity: quantity.value,
      note: note.value,
      ...(!s.balance
        ? { verified: verified.value, independent: independent.value }
        : {}),
    },
    () => emit('go', '/item/' + s.sku, 'Count recorded.'),
  )
}
</script>
<template>
  <small>{{ variant(s) }}</small>
  <h1>{{ s.name }}</h1>
  <div class="columns">
    <div>
      <div class="card">
        <div class="stats">
          <span
            >Physical<b>{{ s.balance?.physical ?? '—' }}</b></span
          ><span
            >Reserved<b>{{ s.held }}</b></span
          ><span
            >Available<b>{{ s.balance?.available ?? '—' }}</b></span
          >
        </div>
        <p v-if="s.blocked" class="risk">
          Stock allocation is unverified. Check whether these units are shared
          before continuing. Do not count them twice.
        </p>
        <p v-else-if="s.issue" class="risk">
          {{ s.balance?.shortage }} short. Check your count or agree changes
          with affected customers. Reservations stay in place.
        </p>
        <h2 v-if="s.commitments.length">Reserved for</h2>
        <a v-for="o in s.commitments" class="strip" :href="'/order/' + o.id"
          ><span class="private">{{ short(o) }}</span
          >{{ o.status }} · {{ o.quantity }} ↗</a
        >
        <a :href="'/website/' + s.product">Open product ↗</a>
      </div>
      <details class="card">
        <summary>Count history</summary>
        <div class="strip" v-for="e in s.events">
          <span
            >{{ titles[e.action] }}<em>{{ when(e.created_at) }} · Owner</em
            ><em class="private">{{ e.note }}</em
            ><a v-if="e.order_id" :href="'/order/' + e.order_id"
              >Order ↗</a
            ></span
          >{{ e.previous ?? '—' }} → {{ e.physical }}
        </div>
        <p v-if="!s.events.length">No count recorded yet.</p>
      </details>
    </div>
    <form
      v-if="!s.blocked && (s.active || s.held)"
      class="card"
      @submit.prevent="record"
      @input="dirty = true"
    >
      <h2>{{ titles[action] }}</h2>
      <label v-if="s.balance"
        >Change<select v-model="action" @change="quantity = undefined">
          <option value="restock">Add stock</option>
          <option value="correct">Correct physical count</option>
        </select></label
      >
      <p v-if="action !== 'restock'">
        Count sellable units, including reserved pieces. Count a factory-packed
        set as one.
      </p>
      <label
        >{{ action === 'restock' ? 'Units to add' : 'Actual physical count'
        }}<input
          required
          type="number"
          inputmode="numeric"
          :min="action === 'restock' ? 1 : 0"
          max="4294967295"
          v-model.number="quantity"
      /></label>
      <p
        class="risk"
        v-if="action === 'correct' && quantity != null && quantity < s.held"
      >
        Below reserved stock. Packing and dispatch will be blocked.
      </p>
      <template v-if="!s.balance">
        <label
          ><input required type="checkbox" v-model="independent" /> These units
          are separate and never counted under another option or set.</label
        >
        <label
          ><input required type="checkbox" v-model="verified" /> I verified this
          physical count.</label
        ></template
      >
      <label
        >Note · optional<input
          maxlength="255"
          v-model.trim="note"
          placeholder="No customer details"
      /></label>
      <button class="primary full">Save count</button>
    </form>
  </div>
</template>
