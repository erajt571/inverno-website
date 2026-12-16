<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  type Order,
  parcel,
  command,
  save,
  dirty,
  money,
  variant,
  handover,
  range,
  when,
  short,
  notice,
} from './core'
import Summary from './Summary.vue'
import Handover from './Handover.vue'
import Links from './Links.vue'
import Cases from './Cases.vue'
import Payments from './Payments.vue'
import Delivery from './Delivery.vue'
const { order: o } = defineProps<{ order: Order }>()
const emit = defineEmits<{ go: [string, string] }>()
const entering = ref(false)
const editable =
  ['pending', 'confirmed', 'packed'].includes(o.status) &&
  o.payment_state === 'none'
const reasonLabels: Record<string, string> = {
  customer_request: 'Customer request',
  loyalty_goodwill: 'Loyalty or goodwill',
  price_match: 'Price match',
  bundle_adjustment: 'Bundle or mix adjustment',
  service_recovery: 'Service recovery',
  other: 'Other reason',
}
const actions: Record<string, string> = {
  confirm: 'Confirmed',
  pack: 'Packed',
  cancel: 'Cancelled',
  dispatch: 'Dispatched',
  edit: 'Agreement updated',
  correct_tracking: 'Tracking corrected',
}
const p = ref(parcel()),
  checked = ref<boolean[]>([]),
  agree = ref(false),
  tracking = ref(''),
  fallback = ref('')
const address = [o.contact.address, o.contact.area, o.contact.district].join(
  ', ',
)
const conflicts = computed(() =>
  o.lines.filter((l, i) => {
    const balance = o.balances[l.sku_id]
    return (
      i === o.lines.findIndex((t) => t.sku_id === l.sku_id) &&
      (!balance ||
        balance.shortage > 0 ||
        (o.status === 'pending' &&
          balance.available <
            o.lines
              .filter((t) => t.sku_id === l.sku_id)
              .reduce((sum, t) => sum + t.quantity, 0)))
    )
  }),
)
function apply(action: string, fields: object = {}) {
  if (
    action === 'cancel' &&
    !confirm(
      'Cancel this order free of charge and release any reservation?' +
        (o.balance.net
          ? ' Refund ' + money(o.balance.net) + ' immediately.'
          : ''),
    )
  )
    return
  if (
    action === 'correct_tracking' &&
    !confirm('Update tracking on the customer’s status page?')
  )
    return
  save('change', { ...command(o, action), ...fields }, () =>
    emit('go', '/order/' + o.id, actions[action] + '.'),
  )
}
async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    notice.value = 'Copied.'
    fallback.value = ''
  } catch {
    fallback.value = text
  }
}
const pieces = o.lines
  .map((l) => l.name + ' · ' + variant(l) + ' × ' + l.quantity)
  .join('\n')
const booking = [
  o.contact.name,
  o.contact.phone,
  address,
  pieces,
  o.balance.due === null
    ? 'Agree delivery first'
    : 'COD ' + money(o.balance.due),
].join('\n')
function copyDelivery() {
  const delivery = o.balance.delivery!
  if (o.balance.cases.length) {
    return void copy(
      [
        o.reference,
        'Current total ' + money(o.balance.total!),
        ...(o.balance.refund ? ['Refund due ' + money(o.balance.refund)] : []),
        'Check your private order page for delivery and return details.',
      ].join('\n'),
    )
  }
  const rows = delivery.lines.map((part, i) => {
    const line = o.lines[i]
    return (
      line.name + ' · ' + variant(line) + ' · ' + part.accepted + ' accepted'
    )
  })
  void copy(
    [
      o.reference,
      ...rows,
      'Total ' + money(o.balance.total!),
      ...(delivery.gross === null ? ['Courier payment under review'] : []),
      ...(o.balance.refund
        ? ['Refund due ' + money(o.balance.refund)]
        : delivery.gross === null
          ? []
          : ['Remaining ' + money(o.balance.due!)]),
    ].join('\n'),
  )
}
</script>
<template>
  <div class="heading">
    <div>
      <small>{{ o.source }} · {{ when(o.created_at) }}</small>
      <h1>
        Order <span class="private">{{ short(o) }}</span>
      </h1>
    </div>
    <strong class="pill">{{
      o.balance.delivery?.outcome ? o.balance.delivery.state : o.status
    }}</strong>
  </div>
  <a
    v-if="o.balance.delivery && !entering"
    style="margin-right: 16px"
    class="jump"
    :href="o.balance.refund ? '#payments' : '#nextAction'"
  >
    {{ o.balance.refund ? 'Review refund' : 'Check delivery & collection' }} ↓
  </a>
  <a
    v-if="editable && !entering"
    class="jump"
    :href="o.balance.refund ? '#payments' : '#nextAction'"
    >{{
      o.balance.refund
        ? 'Review refund'
        : conflicts.length
          ? 'Check stock'
          : o.status === 'pending'
            ? 'Review confirmation'
            : o.status === 'confirmed'
              ? 'Check packing'
              : 'Review handover'
    }}
    ↓</a
  >
  <a v-if="o.balance.delivery?.outcome && !entering" class="jump" href="#cases"
    >Returns &amp; exchanges ↓</a
  >
  <p v-if="o.possible_duplicate" class="risk">
    Another pending order has the same mobile and pieces. Check before
    confirming.
  </p>
  <div class="columns">
    <div>
      <section class="card">
        <div class="split">
          <h2 class="private">{{ o.contact.name }}</h2>
          <a v-if="editable" :href="'/edit/' + o.id">Edit order ↗</a>
        </div>
        <a class="private" :href="'tel:' + o.contact.phone">{{
          o.contact.phone
        }}</a>
        <p class="private">{{ address }}</p>
        <p class="private" v-if="o.contact.note">{{ o.contact.note }}</p>
        <p v-if="o.balance.delivery?.outcome">
          <strong>Original agreement</strong>
        </p>
        <Summary
          :lines="o.lines"
          :terms="o.terms" :price="o.price"
          :cancelled="o.status === 'cancelled'"
          :refund="o.balance.refund"
        />
        <details v-if="o.override" class="overrideInfo">
          <summary>
            {{
              o.override.is_preserved
                ? 'Preserved historical override'
                : o.override.mode === 'discretionary'
                  ? 'Discretionary override'
                  : 'Alternative campaign override'
            }}
            · {{ reasonLabels[o.override.reason_code] || o.override.reason_code }}
          </summary>
          <p v-if="o.override.reason_detail">Note: {{ o.override.reason_detail }}</p>
          <template v-if="o.override.is_preserved">
            <p v-if="o.override.attestation.recorded_at">
              Original owner attestation: {{ when(o.override.attestation.recorded_at) }}
              (revision {{ o.override.provenance?.origin_revision }}, epoch {{ o.override.attestation.epoch }}).
            </p>
            <p v-if="o.override.amendment_attestation?.recorded_at">
              Preserved amendment recorded: {{ when(o.override.amendment_attestation.recorded_at) }}
              ({{ o.override.amendment_attestation.commercial_terms_changed ? 'commercial change attested' : 'pricing terms unchanged' }},
              epoch {{ o.override.amendment_attestation.epoch }}).
            </p>
            <p v-if="o.override.historical_automatic">
              {{
                o.override.historical_automatic.status === 'equivalent'
                  ? 'Equivalent historical automatic comparison is preserved alongside the sealed original agreement.'
                  : 'Commercial basis differs from original automatic offers; original sealed comparison is preserved separately.'
              }}
            </p>
          </template>
          <template v-else-if="o.override.comparison">
            <p v-for="(row, idx) in o.override.comparison" :key="'det-ov-' + idx">
              Automatic {{ money(row.automatic.total) }} → Agreed {{ money((row.proposed ?? row.agreed)!.total) }}
              <span v-if="row.higher_payable"> (+{{ money(row.payable_delta) }} disclosed &amp; agreed)</span>
              <span v-if="row.removes_delivery_benefit"> · removed {{ money(row.delivery_benefit_lost) }} delivery saving</span>
            </p>
            <p v-if="o.override.attestation.recorded_at">
              Owner attestation recorded {{ when(o.override.attestation.recorded_at) }} (epoch {{ o.override.attestation.epoch }}).
            </p>
          </template>
          <p><small>{{ o.override.attestation_notice }}</small></p>
        </details>
        <details>
          <summary>Reference &amp; sharing</summary>
          <p class="private">{{ o.reference }}</p>
          <button v-if="o.balance.delivery?.outcome" @click="copyDelivery">
            Copy order summary
          </button>
          <button
            v-else
            @click="
              copy(
                o.reference +
                  '\n' +
                  pieces +
                  '\n' +
                  (o.status === 'cancelled' ? 'Cancelled · Previous ' : '') +
                  (o.terms.delivery_agreed ? 'Total ' : 'Estimate ') +
                  range(o.terms.total_min, o.terms.total_max) +
                  (o.balance.refund
                    ? '\nRefund due ' + money(o.balance.refund)
                    : o.balance.net && o.balance.due !== null
                      ? '\nRemaining ' + money(o.balance.due)
                      : ''),
              )
            "
          >
            Copy order summary
          </button>
        </details>
        <button
          v-if="
            ['confirmed', 'packed'].includes(o.status) &&
            editable &&
            !o.balance.refund
          "
          @click="copy(booking)"
        >
          Copy for REDX
        </button>
        <p v-if="o.status === 'packed' && !o.balance.refund">
          Check the COD on your manual booking before handover.
        </p>
        <textarea
          v-if="fallback"
          class="private"
          aria-label="Select and copy"
          readonly
          :value="fallback"
          @focus="($event.target as HTMLTextAreaElement).select()"
        />
      </section>
      <Payments
        v-if="o.payment_state === 'none'"
        :order="o"
        @go="(url, message) => emit('go', url, message)"
        @editing="entering = $event"
      />
    </div>
    <div>
      <section
        v-if="!entering"
        class="card next"
        id="nextAction"
        tabindex="-1"
        @input="dirty = true"
      >
        <template v-if="editable">
          <div class="risk" v-if="conflicts.length">
            <strong>Check stock before continuing</strong>
            <a v-for="l in conflicts" :href="'/item/' + l.sku_id"
              >{{ l.name }} · {{ variant(l) }} ·
              {{
                !o.balances[l.sku_id]
                  ? 'Unverified'
                  : o.balances[l.sku_id].shortage
                    ? o.balances[l.sku_id].shortage + ' short'
                    : o.balances[l.sku_id].available + ' left'
              }}
              ↗</a
            >
            <p>Check the count or contact the customer to agree changes.</p>
          </div>
          <template v-else-if="o.status === 'pending'">
            <h2>Confirm order</h2>
            <template v-if="o.terms.delivery_agreed"
              ><label
                ><input type="checkbox" v-model="agree" /> The customer agreed
                to the items, address and total.</label
              >
              <button
                class="primary full"
                :disabled="!agree"
                @click="apply('confirm', { agreed: agree })"
              >
                Confirm &amp; reserve
              </button></template
            >
            <template v-else
              ><p>Agree delivery with the customer first.</p>
              <a class="cta" :href="'/edit/' + o.id"
                >Resolve delivery ↗</a
              ></template
            >
          </template>
          <template v-else-if="o.status === 'confirmed'"
            ><h2>Pack this order</h2>
            <label v-for="(l, i) in o.lines"
              ><input type="checkbox" v-model="checked[i]" /> {{ l.name }} ·
              {{ variant(l) }} × {{ l.quantity }}</label
            >
            <button
              class="primary full"
              :disabled="!o.lines.every((_, i) => checked[i])"
              @click="apply('pack', { checked: true })"
            >
              Mark packed
            </button></template
          >
          <p v-else-if="o.balance.refund" class="risk">
            Record the refund before handover.
          </p>
          <form v-else @submit.prevent="apply('dispatch', handover(p))">
            <h2>Handover</h2>
            <Handover :parcel="p" :balance="o.balance" />
            <button class="primary full">Mark dispatched</button>
          </form>
        </template>
        <template
          v-else-if="
            o.status === 'dispatched' &&
            o.payment_state === 'none' &&
            o.balance.delivery
          "
        >
          <Delivery
            :order="o"
            :delivery="o.balance.delivery"
            @go="(url, message) => emit('go', url, message)"
          />
          <p>Original parcel COD · {{ money(o.cod!) }}</p>
          <p v-if="o.tracking" class="private">{{ o.tracking }}</p>
          <p v-else class="private">Tracking exception · {{ o.exception }}</p>
          <button v-if="o.tracking" @click="copy(o.tracking)">
            Copy tracking
          </button>
          <details>
            <summary>{{ o.tracking ? 'Correct' : 'Add' }} tracking</summary>
            <form @submit.prevent="apply('correct_tracking', { tracking })">
              <label
                >New tracking ID<input
                  required
                  maxlength="80"
                  v-model.trim="tracking" /></label
              ><button>Save tracking</button>
            </form>
          </details></template
        >
        <p v-else>
          {{
            o.status === 'cancelled'
              ? 'Cancelled before dispatch. No stock held.'
              : 'Payment review required.'
          }}
        </p>
      </section>
      <Cases
        v-if="
          !entering && o.balance.delivery?.outcome && o.payment_state === 'none'
        "
        :order="o"
        @go="(url, message) => emit('go', url, message)"
      />
      <Links v-if="!entering" :order="o" />
      <details class="card">
        <summary>Order history</summary>
        <p v-for="event in o.events">
          {{ when(event.created_at) }} · {{ actions[event.action] }} · Agreement
          {{ event.revision }} <span class="private">{{ event.tracking }}</span>
        </p>
        <p v-if="o.exception" class="private">
          Handover exception · {{ o.exception }}
        </p>
        <p>{{ when(o.created_at) }} · Order received</p>
      </details>
      <button
        class="cancel"
        v-if="editable && !entering"
        @click="apply('cancel')"
      >
        Cancel order
      </button>
    </div>
  </div>
</template>
