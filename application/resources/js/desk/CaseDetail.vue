<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  command,
  dirty,
  financialChange,
  variant,
  money,
  poisha,
  when,
  stages,
  type ServiceCase,
  type Order,
} from './core'
import Delivery from './Delivery.vue'
import Inspection from './Inspection.vue'

const { order, item: c } = defineProps<{ order: Order; item: ServiceCase }>()
const emit = defineEmits<{ go: [string, string] }>()
const reasons: Record<string, string> = {
  fit: 'Fit or preference',
  mind: 'Change of mind',
  wrong: 'Wrong item',
  defect: 'Defect',
  refused: 'Refused',
  transit: 'Courier return or loss',
}
const closed = ['resolved', 'cancelled', 'declined'].includes(c.stage)
const free = ['wrong', 'defect'].includes(c.reason)
const replacement = ref(0)
const quantity = ref(1)
const fee = ref('0')
const exception = ref(false)
const agree = ref(false)
const promo = c.source === 'accepted' && !!order.price[0]?.campaign
const originalNet = ref(false)
const selected = computed(() =>
  order.choices?.find((row) => row.sku === replacement.value),
)
const total = computed(() => {
  const delivery = poisha(fee.value)
  if (
    delivery === null ||
    delivery % 100 ||
    !Number.isSafeInteger(quantity.value) ||
    quantity.value < 1
  )
    return null
  const n = (selected.value?.price || 0) * quantity.value + delivery
  return Number.isSafeInteger(n) ? n : null
})
const tracking = ref('')
const exact = ref(false)
const held = c.line && order.replacementBalances?.[c.line.sku_id]
const shortage =
  c.line &&
  (!held || held.shortage > 0) &&
  ['approved', 'reserved', 'packed'].includes(c.stage)
const cancellable =
  ['requested', 'approved'].includes(c.stage) &&
  !c.items.some((i) => i.received || i.lost)
function act(step: string, payload: object = {}) {
  const question: Record<string, string> = {
    decline: 'Decline after reviewing applicable rights?',
    cancel: 'Cancel and release any unused reservation?',
    release:
      'Customer agreed to cancel the unsent replacement and remove its charge? The inspected return stays recorded.',
    tracking: 'Correct the replacement tracking shown to the customer?',
  }
  if (question[step] && !confirm(question[step])) return
  financialChange(
    order,
    {
      ...command(order, 'case'),
      case_no: c.number,
      step,
      verified: true,
      payload,
    },
    () => emit('go', '/order/' + order.id + '#cases', 'Case updated.'),
  )
}
function approve() {
  const s = selected.value
  act('approve', {
    fee: poisha(fee.value),
    agreed: agree.value,
    ...(promo && originalNet.value ? { treatment: 'original_net' } : {}),
    ...(c.late ? { exception: exception.value } : {}),
    ...(s ? { sku: s.sku, price: s.price, quantity: quantity.value } : {}),
  })
}
</script>
<template>
  <details
    class="case"
    :data-case="c.number"
    :open="!closed"
    @input="dirty = true"
  >
    <summary>Case {{ c.number }} · {{ stages[c.stage] }}</summary>
    <p>
      {{ reasons[c.reason] }} ·
      {{
        c.source === 'accepted'
          ? 'Customer return'
          : 'Already excluded from delivery'
      }}
    </p>
    <p v-for="i in c.items">
      {{ order.lines[order.balance.delivery!.shipped.indexOf(i.line)].name }} ×
      {{ i.quantity }}
      <small v-if="i.received || i.lost"
        >{{ i.received }} received · {{ i.sellable }} sellable ·
        {{ i.damaged }} unfit · {{ i.lost }} lost</small
      >
    </p>
    <details>
      <summary>Request details</summary>
      <p>
        {{ c.source === 'accepted' ? 'Received' : 'Delivery attempt' }} ·
        {{ when(c.received_at) }}<br />Requested · {{ when(c.requested_at) }}
      </p>
      <p v-if="c.source === 'accepted'">
        72 hours · {{ when(c.window)
        }}<span v-if="c.exception"> · Exception approved</span>
      </p>
      <p>Original item credit · {{ money(c.credit) }}</p>
      <p v-if="c.shipment" class="private">
        Replacement · {{ c.tracking }} · {{ c.delivery?.state }}
      </p>
      <p v-for="event in c.history">
        {{ when(event.created_at) }} · {{ event.step.replaceAll('_', ' ') }}
        <span v-if="event.step === 'collection'">{{
          event.gross === null ? 'Unknown' : money(event.gross)
        }}</span>
      </p>
    </details>
    <template v-if="!closed">
      <p class="risk" v-if="shortage">
        Replacement stock needs attention. Check the count or cancel the unused
        reservation by agreement.
      </p>
      <p v-if="c.refund" class="risk">
        Refund {{ money(c.refund) }} by {{ when(c.deadline!) }}<br /><a
          href="#payments"
          >Record completed refund ↗</a
        >
      </p>
      <p v-if="c.line && !c.released">
        Replacement · {{ c.line.name }} · {{ variant(c.line) }} ×
        {{ c.line.quantity }}<br />{{ money(c.line.line_total) }} +
        {{ money(c.fee) }} delivery
      </p>
      <p v-if="c.due">Still due · {{ money(c.due) }}</p>
      <form v-if="c.stage === 'requested'" @submit.prevent="approve">
        <label v-if="c.late" class="risk"
          ><input type="checkbox" required v-model="exception" /> Outside 72
          hours. I checked applicable rights and approve this exception.</label
        >
        <label
          >Replacement<select v-model="replacement" @change="agree = false">
            <option :value="0">No replacement</option>
            <option
              v-for="s in order.choices"
              :value="s.sku"
              :disabled="!s.balance?.available"
            >
              {{ s.name }} · {{ variant(s) }} · {{ money(s.price) }} ·
              {{ s.balance?.available || 0 }} available
            </option>
          </select></label
        >
        <label v-if="replacement"
          >Replacement quantity<input
            type="number"
            inputmode="numeric"
            min="1"
            :max="selected?.balance?.available"
            v-model.number="quantity"
            required
            @input="agree = false"
        /></label>
        <p v-if="free">Inverno covers delivery.</p>
        <label v-else
          >Agreed additional delivery in taka
          <input
            v-model="fee"
            required
            inputmode="numeric"
            @input="agree = false"
          />
          <small>{{
            c.source === 'accepted'
              ? 'Customer pays agreed delivery where lawful.'
              : 'Only recover a lawful charge by agreement.'
          }}</small>
        </label>
        <p v-if="total !== null">
          Credit {{ money(c.credit) }} · New charges {{ money(total) }}<br />
          <strong
            >{{ total > c.credit ? 'Additional charge' : 'Reduction' }} ·
            {{ money(Math.abs(total - c.credit)) }}</strong
          >
        </p>
        <label v-if="promo">
          <input type="checkbox" required v-model="originalNet" />
          I checked the customer’s rights and approve the original discounted credit of {{ money(c.credit) }}. Keep the saving on other pieces.
        </label>
        <label
          ><input type="checkbox" required v-model="agree" /> Customer agreed to
          the terms and charges.</label
        >
        <button class="primary full" :disabled="total === null">
          {{ replacement ? 'Approve & reserve' : 'Approve return' }}
        </button>
        <button type="button" @click="act('decline')">Decline</button>
      </form>
      <template v-if="c.stage === 'approved'">
        <Inspection
          v-if="!c.inspected"
          :order="order"
          :items="c.items"
          :wrong="c.reason === 'wrong'"
          @act="act"
        />
        <button
          v-else
          class="primary full"
          @click="act('finalize', { agreed: true })"
        >
          Approve inspected terms
        </button>
      </template>
      <button
        class="primary full"
        v-if="c.stage === 'reserved'"
        :disabled="!!shortage"
        @click="act('pack')"
      >
        Checked &amp; packed replacement
      </button>
      <form
        v-if="c.stage === 'packed'"
        @submit.prevent="
          act('dispatch', {
            tracking,
            cod: c.due,
            handed_over: true,
            exact_agreed: exact,
          })
        "
      >
        <strong>Replacement COD · {{ money(c.due) }}</strong>
        <p v-if="order.balance.delivery?.gross === null" class="risk">
          Verify original collection first, including zero.
        </p>
        <label
          >Replacement tracking<input
            v-model.trim="tracking"
            required
            maxlength="80"
            autocomplete="off"
        /></label>
        <label v-if="c.due % 100"
          ><input type="checkbox" required v-model="exact" /> Exact collection
          agreed and supported.</label
        >
        <label
          ><input type="checkbox" required /> Courier has this replacement
          parcel.</label
        >
        <button
          class="primary full"
          :disabled="!!shortage || order.balance.delivery?.gross === null"
        >
          Record replacement handover
        </button>
      </form>
      <button v-if="cancellable" @click="act('cancel')">Cancel request</button>
      <button
        v-if="['packed', 'reserved'].includes(c.stage)"
        @click="act('release', { agreed: true })"
      >
        Cancel unsent replacement
      </button>
      <template v-if="c.stage === 'shipped' && c.delivery">
        <p>Booked COD · {{ money(c.cod!) }}</p>
        <p class="risk" v-if="c.delivery.gross === null && c.cod !== c.due">
          Check the booking before collection. Current due · {{ money(c.due) }}
        </p>
        <p>
          Replacement tracking · <span class="private">{{ c.tracking }}</span>
        </p>
        <details>
          <summary>Correct replacement tracking</summary>
          <form @submit.prevent="act('tracking', { tracking })">
            <label
              >New tracking<input
                v-model.trim="tracking"
                required
                maxlength="80" /></label
            ><button>Update tracking</button>
          </form>
        </details>
        <Delivery
          :order="order"
          :delivery="c.delivery"
          :replacement="c"
          @go="(url, message) => emit('go', url, message)"
        />
        <Inspection
          v-if="!c.back_complete"
          :order="order"
          :items="c.back"
          back
          @act="act"
        />
      </template>
      <template v-if="['shipped', 'review'].includes(c.stage)">
        <p v-if="order.balance.delivery?.gross === null">
          Check original collection before closing.
        </p>
        <button
          v-else-if="
            !c.due &&
            !c.refund &&
            (!c.delivery ||
              (c.delivery.outcome &&
                c.delivery.gross !== null &&
                c.back_complete))
          "
          class="primary full"
          @click="act('resolve')"
        >
          Resolve case
        </button>
      </template>
    </template>
  </details>
</template>
<style scoped>
.case {
  margin-top: 16px;
  padding-top: 8px;
  border-top: 1px solid #deded4;
  overflow-wrap: anywhere;
}
button {
  margin-block: 8px;
}
select {
  max-width: 100%;
  text-overflow: ellipsis;
}
</style>
