<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import {
  command,
  dirty,
  financialChange,
  variant,
  money,
  poisha,
  request,
  when,
  stages,
  type CaseApprovalPreview,
  type CasePromotionOption,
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

const isReplacementReturn = c.source_kind === 'replacement'
const grossReady =
  c.parent_gross_verified ?? order.balance.delivery?.gross !== null
const isAdvancedReturn = computed(
  () =>
    !isReplacementReturn &&
    c.source === 'accepted' &&
    (!!order.balance.delivery?.advanced_promotional || !!c.promotion_options),
)
const isPromoOrDiscretionary = computed(
  () =>
    !isReplacementReturn &&
    c.source === 'accepted' &&
    (isAdvancedReturn.value ||
      !!order.price[0]?.campaign ||
      (order.price[0]?.campaigns?.length ?? 0) > 0 ||
      (order.price[0]?.discount ?? 0) > 0),
)
function itemName(i: ServiceCase['items'][number]) {
  if (i.name) {
    const details = variant({
      name: i.name,
      kind: i.kind ?? 'single',
      colour: i.colour ?? null,
      size: i.size ?? null,
    })
    return details ? i.name + ' · ' + details : i.name
  }
  const orig = order.lines[order.balance.delivery!.shipped.indexOf(i.line)]
  return orig ? orig.name : 'Piece'
}

const originalNet = ref(false)
const treatment = ref<'original_net' | 'retained_basket'>('original_net')
const preview = ref<CaseApprovalPreview>()
const previewStale = ref(false)
const previewLoading = ref(false)
const previewError = ref('')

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

const chosenOption = computed<CasePromotionOption | null>(() => {
  if (!preview.value) return null
  if (
    treatment.value === 'retained_basket' &&
    preview.value.advanced_promotional &&
    preview.value.options.retained_basket?.allowed
  ) {
    return preview.value.options.retained_basket
  }
  return preview.value.options.original_net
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

function markPreviewStale() {
  agree.value = false
  if (isPromoOrDiscretionary.value) {
    previewStale.value = true
  }
}

async function loadPreview() {
  const delivery = poisha(fee.value)
  if (delivery === null || delivery % 100 || total.value === null) return
  const s = selected.value
  previewLoading.value = true
  previewError.value = ''
  try {
    const result = await request<CaseApprovalPreview>('preview', {
      ...command(order, 'case'),
      case_no: c.number,
      step: 'approve',
      payload: {
        fee: delivery,
        ...(s ? { sku: s.sku, price: s.price, quantity: quantity.value } : {}),
      },
    })
    preview.value = result
    previewStale.value = false
    if (
      treatment.value === 'retained_basket' &&
      (!result.advanced_promotional || !result.options.retained_basket?.allowed)
    ) {
      treatment.value = 'original_net'
    }
    agree.value = false
  } catch (e) {
    previewError.value =
      e instanceof Error && e.message
        ? e.message
        : 'Could not load return preview. Tap below to retry.'
  } finally {
    previewLoading.value = false
  }
}

onMounted(() => {
  if (c.stage === 'requested' && isPromoOrDiscretionary.value) {
    loadPreview()
  }
})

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
  if (isPromoOrDiscretionary.value) {
    if (!preview.value || previewStale.value || !chosenOption.value) {
      loadPreview()
      return
    }
    const opt = chosenOption.value
    act('approve', {
      fee: poisha(fee.value),
      agreed: agree.value,
      ...(opt.treatment ? { treatment: opt.treatment } : {}),
      ...(opt.fingerprint ? { fingerprint: opt.fingerprint } : {}),
      ...(c.late ? { exception: exception.value } : {}),
      ...(s ? { sku: s.sku, price: s.price, quantity: quantity.value } : {}),
    })
    return
  }
  act('approve', {
    fee: poisha(fee.value),
    agreed: agree.value,
    ...(originalNet.value ? { treatment: 'original_net' } : {}),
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
    <summary>
      Case {{ c.number }} · {{ stages[c.stage] }}
      <span v-if="isReplacementReturn"> · {{ c.source_label }}</span>
    </summary>
    <p v-if="isReplacementReturn" class="originTag">
      From {{ c.source_label }} (Case {{ c.parent_case }}) · Delivered
      {{ c.source_day }}
    </p>
    <p>
      {{ reasons[c.reason] }} ·
      {{
        isReplacementReturn
          ? 'Accepted replacement return'
          : c.source === 'accepted'
            ? 'Customer return'
            : 'Already excluded from delivery'
      }}
    </p>
    <p v-for="i in c.items" :key="i.line">
      {{ itemName(i) }} ×
      {{ i.quantity }}
      <small v-if="i.received || i.lost">
        {{ i.received }} received · {{ i.sellable }} sellable ·
        {{ i.damaged }} unfit · {{ i.lost }} lost
      </small>
      <small v-if="i.unit_details?.length">
        <br />
        <span v-for="(seg, idx) in i.unit_details" :key="idx">
          {{ idx > 0 ? ' + ' : '' }}{{ seg.qty }} × {{ money(seg.unit_net) }}
          <span v-if="seg.unit_discount > 0"> (saved {{ money(seg.unit_discount) }})</span>
        </span>
      </small>
    </p>
    <details>
      <summary>Request details</summary>
      <p>
        {{ c.source === 'accepted' ? 'Received' : 'Delivery attempt' }} ·
        {{ when(c.received_at) }}<br />Requested · {{ when(c.requested_at) }}
      </p>
      <p v-if="c.source === 'accepted'">
        72 hours · {{ when(c.window) }}
        <span v-if="c.exception"> · Exception approved</span>
      </p>
      <p>
        Return credit · {{ money(c.credit) }}
        <span v-if="c.treatment">
          ({{ c.treatment === 'retained_basket' ? 'Safeguarded retained-basket' : 'Original allocated net' }})
        </span>
      </p>
      <p
        v-if="
          c.promotion_adjustment?.would_increase_liability &&
          c.promotion_adjustment.liability_increase_suppressed > 0
        "
      >
        Safeguard applied: suppressed
        {{ money(c.promotion_adjustment.liability_increase_suppressed) }} liability increase.
      </p>
      <p v-if="c.shipment" class="private">
        Replacement · {{ c.tracking }} · {{ c.delivery?.state }}
      </p>
      <p v-for="(event, ei) in c.history" :key="ei">
        {{ when(event.created_at) }} · {{ event.step.replaceAll('_', ' ') }}
        <span v-if="event.step === 'collection'">
          {{ event.gross === null ? 'Unknown' : money(event.gross) }}
        </span>
      </p>
    </details>
    <template v-if="!closed">
      <p class="risk" v-if="shortage">
        Replacement stock needs attention. Check the count or cancel the unused
        reservation by agreement.
      </p>
      <p v-if="c.stage === 'financial'">
        Payment follow-up only. Delivery and inspection are complete.
        <a v-if="c.due" href="#payments">Record a verified payment ↗</a>
      </p>
      <p v-if="c.payment_review" class="risk">
        <a href="#payments">Check payment evidence before closing ↗</a>
      </p>
      <p v-if="c.refund" class="risk">
        Refund {{ money(c.refund) }} by {{ when(c.deadline!) }}<br />
        <a href="#payments">Record completed refund ↗</a>
      </p>
      <p v-if="c.line && !c.released">
        Replacement · {{ c.line.name }} · {{ variant(c.line) }} ×
        {{ c.line.quantity }}<br />{{ money(c.line.line_total) }} +
        {{ money(c.fee) }} delivery
      </p>
      <p v-if="c.due">Still due · {{ money(c.due) }}</p>

      <form v-if="c.stage === 'requested'" @submit.prevent="approve">
        <label v-if="c.late" class="risk">
          <input type="checkbox" required v-model="exception" />
          Outside 72 hours. I checked applicable rights and approve this exception.
        </label>
        <label>
          Replacement
          <select v-model="replacement" @change="markPreviewStale">
            <option :value="0">No replacement</option>
            <option
              v-for="s in order.choices"
              :key="s.sku"
              :value="s.sku"
              :disabled="!s.balance?.available"
            >
              {{ s.name }} · {{ variant(s) }} · {{ money(s.price) }} ·
              {{ s.balance?.available || 0 }} available
            </option>
          </select>
        </label>
        <label v-if="replacement">
          Replacement quantity
          <input
            type="number"
            inputmode="numeric"
            min="1"
            :max="selected?.balance?.available"
            v-model.number="quantity"
            required
            @input="markPreviewStale"
          />
        </label>
        <p v-if="free">Inverno covers delivery for wrong or defective items.</p>
        <label v-else>
          Agreed additional delivery in taka
          <input
            v-model="fee"
            required
            inputmode="numeric"
            @input="markPreviewStale"
          />
          <small>
            {{
              c.source === 'accepted'
                ? 'Customer pays agreed delivery where lawful.'
                : 'Only recover a lawful charge by agreement.'
            }}
          </small>
        </label>

        <!-- Authoritative D4 Promotional Return Preview & Treatment Picker -->
        <template v-if="isPromoOrDiscretionary">
          <p v-if="previewLoading">Calculating authoritative return options…</p>
          <p v-if="previewError" class="risk">{{ previewError }}</p>
          <button
            v-if="!preview || previewStale || previewError"
            type="button"
            class="full"
            :disabled="total === null || previewLoading"
            @click="loadPreview"
          >
            {{ preview ? 'Update return preview' : 'Load authoritative return preview' }}
          </button>

          <div v-if="preview && !previewStale" class="promoBox">
            <strong>Return credit treatment</strong>
            <p v-if="free" class="notice">
              Merchant-fault protection: wrong or defective returns always keep original allocated net credit.
            </p>
            <p v-else-if="!preview.advanced_promotional">
              Unconditional discretionary or legacy discount: uses original allocated net credit only. Retained-basket recalculation does not apply.
            </p>

            <div class="treatList">
              <label class="treatChoice">
                <input
                  type="radio"
                  :name="'treat-' + c.number"
                  value="original_net"
                  v-model="treatment"
                  @change="agree = false"
                />
                <span>
                  <strong>Original allocated net (default)</strong>
                  <em>
                    Return credit {{ money(preview.options.original_net.credit) }} ·
                    Remaining merchandise liability {{ money(preview.options.original_net.remaining_merchandise_liability) }}
                  </em>
                  <em>
                    Projected order total {{ money(preview.options.original_net.projected_total) }}
                    <span v-if="preview.options.original_net.projected_refund > 0">
                      · Refund due {{ money(preview.options.original_net.projected_refund) }}
                    </span>
                    <span v-else-if="preview.options.original_net.projected_due > 0">
                      · Remaining due {{ money(preview.options.original_net.projected_due) }}
                    </span>
                  </em>
                </span>
              </label>

              <label
                v-if="preview.advanced_promotional && preview.options.retained_basket"
                class="treatChoice"
                :class="{ blocked: !preview.options.retained_basket.allowed }"
              >
                <input
                  type="radio"
                  :name="'treat-' + c.number"
                  value="retained_basket"
                  v-model="treatment"
                  :disabled="!preview.options.retained_basket.allowed"
                  @change="agree = false"
                />
                <span>
                  <strong>Safeguarded retained-basket</strong>
                  <em v-if="!preview.options.retained_basket.allowed" class="risk">
                    Not available: {{ preview.options.retained_basket.blocked_reason }}
                  </em>
                  <template v-else>
                    <em>
                      Return credit {{ money(preview.options.retained_basket.credit) }} ·
                      Remaining merchandise liability {{ money(preview.options.retained_basket.remaining_merchandise_liability) }}
                    </em>
                    <em>
                      Projected order total {{ money(preview.options.retained_basket.projected_total) }}
                      <span v-if="preview.options.retained_basket.projected_refund > 0">
                        · Refund due {{ money(preview.options.retained_basket.projected_refund) }}
                      </span>
                      <span v-else-if="preview.options.retained_basket.projected_due > 0">
                        · Remaining due {{ money(preview.options.retained_basket.projected_due) }}
                      </span>
                    </em>
                    <em
                      v-if="
                        preview.options.retained_basket.would_increase_liability &&
                        preview.options.retained_basket.liability_increase_suppressed > 0
                      "
                      class="risk"
                    >
                      Safeguard caps liability: {{ money(preview.options.retained_basket.liability_increase_suppressed) }} potential increase suppressed.
                    </em>
                  </template>
                </span>
              </label>
            </div>

            <div v-if="chosenOption" class="summaryRows">
              <div class="split">
                Return credit <span>−{{ money(chosenOption.credit) }}</span>
              </div>
              <div v-if="chosenOption.replacement_charge > 0" class="split">
                Replacement &amp; delivery (separate)
                <span>+{{ money(chosenOption.replacement_charge) }}</span>
              </div>
              <div class="split total">
                Projected customer liability
                <span>{{ money(chosenOption.projected_total) }}</span>
              </div>
              <p>
                Verified receipts so far: {{ money(preview.paid_net) }}
                <span v-if="chosenOption.projected_refund > 0">
                  · Refund due after approval: <strong>{{ money(chosenOption.projected_refund) }}</strong>
                </span>
                <span v-else-if="chosenOption.projected_due > 0">
                  · Balance due after approval: <strong>{{ money(chosenOption.projected_due) }}</strong>
                </span>
              </p>
              <p class="hint">Actual refunds and courier receipts are recorded separately in Payments.</p>
            </div>
          </div>
        </template>

        <template v-else>
          <p v-if="total !== null">
            Credit {{ money(c.credit) }}
            <span v-if="isReplacementReturn">
              (against {{ (c.source_label || 'replacement').toLowerCase() }})
            </span>
            · New charges {{ money(total) }}<br />
            <strong>
              {{ total > c.credit ? 'Additional charge' : 'Reduction' }} ·
              {{ money(Math.abs(total - c.credit)) }}
            </strong>
          </p>
        </template>

        <label>
          <input type="checkbox" required v-model="agree" />
          I checked the customer’s rights, and the customer agreed to these return terms and charges.
        </label>
        <button
          class="primary full"
          :disabled="
            total === null ||
            (isPromoOrDiscretionary && (!preview || previewStale || !chosenOption?.allowed)) ||
            !agree
          "
        >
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
        <p v-if="!grossReady" class="risk">
          {{
            isReplacementReturn
              ? 'Verify earlier delivery collections first, including zero.'
              : 'Verify original collection first, including zero.'
          }}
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
          :disabled="!!shortage || !grossReady"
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
      <template v-if="['shipped', 'review', 'financial'].includes(c.stage)">
        <p v-if="!grossReady">
          {{
            isReplacementReturn
              ? 'Check earlier delivery collections before closing.'
              : 'Check original collection before closing.'
          }}
        </p>
        <button
          v-else-if="
            !c.payment_review &&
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
.promoBox {
  background: #f8f7f1;
  border: 1px solid var(--line);
  border-radius: 10px;
  padding: 12px;
  margin: 12px 0;
}
.treatList {
  display: grid;
  gap: 8px;
  margin: 10px 0;
}
.treatChoice {
  display: flex !important;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border: 1px solid #dddcd3;
  border-radius: 8px;
  cursor: pointer;
  min-height: 44px;
  margin: 0 !important;
}
.treatChoice:has(input[type='radio']:checked) {
  background: #eff1eb;
  border-color: #414b36;
}
.treatChoice.blocked {
  opacity: 0.72;
  cursor: not-allowed;
}
.treatChoice input[type='radio'] {
  width: 1.15rem;
  height: 1.15rem;
  min-height: 0;
  margin-top: 2px;
  flex-shrink: 0;
  accent-color: #414b36;
}
.summaryRows {
  border-top: 1px solid var(--line);
  margin-top: 10px;
  padding-top: 8px;
}
.summaryRows .split > :last-child {
  white-space: nowrap;
  flex-shrink: 0;
}
.hint {
  font-size: 13px;
  color: #596252;
}
.originTag {
  font-size: 13px;
  color: #414b36;
  background: #f3f4ee;
  border-radius: 6px;
  padding: 6px 10px;
  margin: 6px 0 8px;
}
</style>
