<script setup lang="ts">
import { computed, ref, reactive, nextTick } from 'vue'
import {
  command,
  money,
  variant,
  request,
  run,
  save,
  dirty,
  warn,
  type Order,
  type Stock,
  type Quote,
  type Contact,
} from './core'
import Summary from './Summary.vue'
const { order, choices } = defineProps<{ order?: Order; choices: Stock[] }>()
const emit = defineEmits<{ go: [string, string] }>()
const contact = reactive<Contact>({
  ...(order?.contact || {
    name: '',
    phone: '',
    district: '',
    area: '',
    address: '',
    note: '',
  }),
})
const coupon = ref('')
const reprice = ref(false)
const zone = ref(order?.terms.zone || 'unknown')
const items = ref<{ sku: number; quantity: number }[]>([])
for (const line of order?.lines || []) {
  const prior = items.value.find((i) => i.sku === line.sku_id)
  if (prior) prior.quantity += line.quantity
  else items.value.push({ sku: line.sku_id, quantity: line.quantity })
}
const original = JSON.stringify({
  contact,
  items: items.value,
  zone: zone.value,
})
const quote = ref<Quote>(),
  agreement = ref(false),
  selection = ref(0),
  query = ref('')
const options = computed(() =>
  choices.filter(
    (c) =>
      !items.value.some((i) => i.sku === c.sku) &&
      (c.name + ' ' + variant(c))
        .toLowerCase()
        .includes(query.value.trim().toLowerCase()),
  ),
)
function option(sku: number) {
  return (
    choices.find((c) => c.sku === sku) ||
    order!.lines.find((l) => l.sku_id === sku)!
  )
}
function revise() {
  quote.value = undefined
  agreement.value = false
  dirty.value = true
}
function removeItem(index: number) {
  items.value.splice(index, 1)
  revise()
}
function add() {
  if (!selection.value) return
  items.value.push({ sku: selection.value, quantity: 1 })
  selection.value = 0
  query.value = ''
  revise()
}
function body() {
  return { items: items.value, contact, ...(coupon.value ? { coupon: coupon.value } : {}), ...(reprice.value ? {reprice: true} : {}) }
}
function edit() {
  return { ...command(order!, 'edit'), ...body(), zone: zone.value }
}
function review() {
  if (!items.value.length) return warn('Choose a product and quantity first.')
  if (order && JSON.stringify({ ...body(), zone: zone.value }) === original)
    return warn('Change an item, delivery fee or contact detail first.')
  if (
    !/^(?:[+]880|0)1[3-9][0-9]{8}$/.test(contact.phone.replace(/[ ()\s-]/g, ''))
  )
    return warn('Enter a Bangladesh mobile starting with 01 or +8801.')
  run(
    async () =>
      order
        ? (await request<{ proposal: Quote }>('preview', edit())).proposal
        : await request<Quote>('quote', body(), undefined, zone.value),
    (value) => {
      quote.value = value
      agreement.value = false
      void nextTick(() => document.getElementById('review')?.focus())
    },
  )
}
function submit(action: string) {
  if (!quote.value || !agreement.value) return
  const data = {
    ...(order ? edit() : body()),
    agreed: true,
    fingerprint: quote.value.fingerprint,
  }
  save<{ id: number }>(
    action,
    data,
    (result) =>
      emit(
        'go',
        '/order/' + (order?.id || result.id),
        order
          ? 'Agreed changes saved.'
          : action === 'direct'
            ? 'Confirmed and reserved.'
            : 'Saved as pending. No stock held.',
      ),
    zone.value,
  )
}
</script>
<template>
  <small>{{ order ? 'Before dispatch' : 'Instagram' }}</small>
  <h1>{{ order ? 'Edit order' : 'New order' }}</h1>
  <a class="jump" href="#pieces">Choose pieces &amp; review ↓</a>
  <form class="columns" @submit.prevent="review" autocomplete="off">
    <div @input="revise">
      <section class="card">
        <h2>Customer</h2>
        <div class="pair">
          <label
            >Full name<input required maxlength="100" v-model="contact.name"
          /></label>
          <label
            >Mobile<input
              type="tel"
              required
              maxlength="32"
              v-model="contact.phone"
          /></label>
        </div>
        <div class="pair">
          <label
            >District<input required maxlength="80" v-model="contact.district"
          /></label>
          <label
            >Area<input required maxlength="120" v-model="contact.area"
          /></label>
        </div>
        <label
          >Delivery address<textarea
            required
            maxlength="500"
            v-model="contact.address"
          />
        </label>
        <label
          >Delivery fee<select v-model="zone">
            <option v-if="!order || order.status === 'pending'" value="unknown">
              Estimate · agree later
            </option>
            <option value="inside">Inside Dhaka</option>
            <option value="outside">Outside Dhaka</option>
          </select></label
        >
        <label>Coupon · optional
          <input v-model="coupon" maxlength="32" autocomplete="off" pattern="[A-Za-z0-9_\-]{1,32}" />
          <small v-if="order">Leave blank to keep the agreed coupon.</small>
        </label>
        <label v-if="order?.status === 'pending' && order.price[0]?.campaign && order.terms.delivery_agreed">
          <input type="checkbox" v-model="reprice" /> Offer limit reached? Review today's price with the customer.
        </label>
        <details :open="!!order?.contact.note">
          <summary>Order note · optional</summary>
          <textarea
            aria-label="Order note"
            maxlength="500"
            v-model="contact.note"
          />
        </details>
      </section>
      <section class="card">
        <h2 id="pieces" tabindex="-1">Pieces</h2>
        <div v-for="(item, i) in items" class="pieceEdit" :key="item.sku">
          <span
            >{{ option(item.sku).name
            }}<em>{{ variant(option(item.sku)) }}</em></span
          >
          <label
            >Qty<input
              type="number"
              inputmode="numeric"
              min="1"
              max="9999"
              v-model.number="item.quantity"
              required
          /></label>
          <button
            type="button"
            :aria-label="'Remove ' + option(item.sku).name"
            @click="removeItem(i)"
          >
            ×
          </button>
        </div>
        <label v-if="choices.length > 8"
          >Find product<input
            type="search"
            v-model="query"
            @input="selection = 0"
            placeholder="Product, size or colour"
        /></label>
        <label
          >Product and option<select v-model="selection" @change="add">
            <option :value="0">Choose to add…</option>
            <option
              v-for="c in options"
              :key="c.sku"
              :value="c.sku"
              :disabled="!c.balance?.available"
            >
              {{ c.name }} · {{ variant(c) }} ·
              {{
                c.balance
                  ? c.balance.available + ' available'
                  : 'Count unverified'
              }}
            </option>
          </select></label
        >
        <p v-if="!options.length">
          No other matching options. Clear your search or check inventory.
        </p>
        <button class="primary full">Review order</button>
      </section>
    </div>
    <div>
      <section v-if="order" class="card">
        <h2>Previous agreement</h2>
        <p class="private">
          {{ order.contact.name }} · {{ order.contact.phone }} ·
          {{ order.contact.address }}, {{ order.contact.area }},
          {{ order.contact.district }}
        </p>
        <Summary :lines="order.lines" :terms="order.terms" :price="order.price" />
      </section>
      <section v-if="quote" class="card">
        <small>Cash on delivery</small>
        <h2 id="review" tabindex="-1">
          {{ order ? 'New agreement' : 'Review with customer' }}
        </h2>
        <p class="private">
          {{ contact.name }} · {{ contact.phone }} · {{ contact.address }},
          {{ contact.area }}, {{ contact.district }}
        </p>
        <Summary :lines="quote.lines" :terms="quote.terms" :price="quote.price" />
        <p v-if="coupon && !quote.price.some(p => p.coupon)">Coupon not applied. Best available price shown.</p>
        <p v-if="quote.price.some(p => p.campaign) && (!order || order.status === 'pending')">A pending order doesn’t reserve an offer.</p>
        <template v-if="order && order.balance.net">
          <p>Already paid after refunds · {{ money(order.balance.net) }}</p>
          <p v-if="!quote.terms.delivery_agreed" class="risk">
            Agree delivery first.
          </p>
          <strong
            v-else-if="order.balance.net > quote.terms.total_max"
            class="risk"
          >
            Refund due after change ·
            {{ money(order.balance.net - quote.terms.total_max) }}
          </strong>
          <strong v-else
            >Remaining after change ·
            {{ money(quote.terms.total_max - order.balance.net) }}</strong
          >
          <p>Check any manual booking before handover.</p>
        </template>
        <p v-if="!quote.terms.delivery_agreed">
          Save pending and agree the exact fee before confirming.
        </p>
        <p v-if="order?.status === 'packed'" class="risk">
          Pack again after saving. Update any REDX booking manually.
        </p>
        <p v-if="order && order.status !== 'pending'">
          Saving updates the reserved quantities together.
        </p>
        <label
          ><input type="checkbox" v-model="agreement" /> The customer agreed to
          these details and
          {{
            quote.terms.delivery_agreed ? 'total' : 'estimated range'
          }}.</label
        >
        <button
          v-if="order"
          type="button"
          class="primary full"
          :disabled="!agreement"
          @click="submit('change')"
        >
          Save agreed changes
        </button>
        <template v-else>
          <button
            v-if="quote.terms.delivery_agreed"
            type="button"
            class="primary full"
            :disabled="!agreement"
            @click="submit('direct')"
          >
            Create &amp; confirm · reserve stock
          </button>
          <button
            type="button"
            class="full"
            :disabled="!agreement"
            @click="submit('pending')"
          >
            Save pending · no reservation
          </button>
        </template>
      </section>
      <section v-else-if="!order" class="card guide">
        <h2>From Instagram</h2>
        <p>
          Choose the exact pieces and review delivery with the customer. Save
          pending if you’re still discussing the fee.
        </p>
        <p>Only confirmation holds stock.</p>
      </section>
    </div>
  </form>
</template>
