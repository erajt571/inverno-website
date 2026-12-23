<script setup lang="ts">
import { ref } from 'vue'
import { dirty, save } from './core'
export type Reminders = { version: number; pending_hours: number; confirmed_hours: number; low_stock: number }
export type Rates = { version: number; inside: number; outside: number }
type DeliveryRow = { district: string; area: string; zone: 'inside' | 'outside' }
export type OrderPolicy = { version: number; terms: string; zones: DeliveryRow[] }
const { settings, days, rates, policy } = defineProps<{
  settings: Reminders; days: number; rates: Rates | null; policy: OrderPolicy
}>()
const emit = defineEmits<{ go: [url: string, message: string] }>()
const form = ref({ ...settings })
const inside = ref((rates?.inside ?? 8000)/100)
const outside = ref((rates?.outside ?? 12000)/100)
const editing = ref('')
const terms = ref(policy.terms)
const policyError = ref('')
let nextRow = policy.zones.length
const zones = ref(policy.zones.map((zone, id) => ({ ...zone, id })))
function start(section:string) {
  dirty.value = true
  editing.value = section
  if (section === 'policy') policyError.value = ''
}
function reminders() {
  save('settings', form.value, () => emit('go','/settings','Reminder settings saved.'))
}
function fees() {
  if (!rates || !confirm(`Use Tk ${inside.value} inside Dhaka and Tk ${outside.value} outside for new quotes? Existing agreements stay the same.`)) return
  save('rates',{version:rates.version, inside:inside.value*100, outside:outside.value*100},()=>emit('go','/settings','Delivery rates saved for new quotes.'))
}
function addZone() {
  start('policy')
  zones.value.push({ id: nextRow++, district: '', area: '', zone: 'outside' })
}
function removeZone(index: number) {
  start('policy')
  zones.value.splice(index, 1)
}
function savePolicy() {
  const data = {
    version: policy.version,
    terms: terms.value,
    zones: zones.value.map(({ district, area, zone }) => ({ district, area, zone })),
  }
  const bytes = new TextEncoder().encode(JSON.stringify({ data, key: '0'.repeat(64) })).length
  if (bytes > 65536) {
    policyError.value = 'This delivery map and order terms are too large to save together. Shorten them before saving.'
    return
  }
  const message = zones.value.length
    ? 'Save these terms and delivery zones for new orders? Existing agreements keep their saved terms.'
    : 'Save an empty delivery map? Checkout requires at least one mapped district or area.'
  if (!confirm(message)) return
  save('policy', data, () => emit('go', '/settings', 'Order terms and delivery zones saved.'))
}
</script>
<template>
  <div class="heading">
    <div>
      <small>Store operations</small>
      <h1>Settings</h1>
    </div>
  </div>
  <a v-if="editing" href="/settings">Discard edits</a>
  <a href="/content">Public store details &amp; pages ↗</a>
  <h2>Reminders</h2>
  <p>Reminders never cancel orders or release stock.</p>
  <form class="card stack" @submit.prevent="reminders" @input="start('reminders')">
    <fieldset :disabled="editing !== '' && editing !== 'reminders'">
    <label
      >Remind me about new orders after (hours)<input
        type="number"
        min="1"
        max="168"
        required
        v-model.number="form.pending_hours"
    /></label>
    <label
      >Remind me about confirmed orders not packed after (hours)<input
        type="number"
        min="1"
        max="336"
        required
        v-model.number="form.confirmed_hours"
    /></label>
    <label
      >Low stock when available is at or below<input
        type="number"
        min="0"
        max="20"
        required
        v-model.number="form.low_stock"
    /></label>
    <button>Save reminders</button></fieldset>
  </form>
  <h2>Delivery rates</h2>
  <p>New quotes only. The district and area must match exactly. Other addresses get an estimate until confirmed.</p>
  <form v-if="rates" class="card stack" @submit.prevent="fees" @input="start('fees')">
    <fieldset :disabled="editing !== '' && editing !== 'fees'">
      <label>Inside Dhaka (Tk)<input type="number" min="0" max="90071992547409" step="1" inputmode="numeric" required v-model.number="inside" /></label>
      <label>Outside Dhaka (Tk)<input type="number" min="0" max="90071992547409" step="1" inputmode="numeric" required v-model.number="outside" /></label>
      <button>Save delivery rates</button>
    </fieldset>
  </form>
  <p v-else>Defaults are Tk 80 inside Dhaka and Tk 120 outside. Editing requires approved order terms.</p>
  <h2>Order terms and delivery zones</h2>
  <form class="card stack" @submit.prevent="savePolicy" @input="start('policy')">
    <fieldset :disabled="editing !== '' && editing !== 'policy'" class="stack">
      <label>
        Order terms shown at checkout
        <textarea v-model="terms" rows="5" maxlength="6000" required />
      </label>
      <p>Leave Area blank to cover a whole district. For a district with different rates by area, add a row for each covered area. Unmapped addresses get an estimate.</p>
      <fieldset v-for="(row, index) in zones" :key="row.id" class="stack">
        <legend>Delivery row {{ index + 1 }}</legend>
        <label>District <input v-model="row.district" required maxlength="80" /></label>
        <label>Area <input v-model="row.area" maxlength="120" /></label>
        <label>
          Delivery rate
          <select v-model="row.zone">
            <option value="inside">Inside Dhaka</option>
            <option value="outside">Outside Dhaka</option>
          </select>
        </label>
        <button type="button" @click="removeZone(index)">Remove row {{ index + 1 }}</button>
      </fieldset>
      <button type="button" :disabled="zones.length >= 1000" @click="addZone">Add district or area</button>
      <p v-if="policyError" role="alert">{{ policyError }}</p>
      <button>Save order terms and delivery zones</button>
    </fieldset>
  </form>
  <section class="card stack" aria-label="Other settings">
    <a href="/settlements" class="strip"><span>REDX payout follow-up<em>Change in REDX collections</em></span><b>{{ days }} days</b> ↗</a>
    <p>Checkout, payment channels and advanced promotions are protected until launch review.</p>
    <a href="/insights" class="strip">Reports &amp; business export ↗</a>
    <p>Exports and backup passkeys don’t replace data backups. Restore readiness is unverified.</p>
    <a href="/session" class="strip"><span>Account, passkeys &amp; backup sign-in</span> ↗</a>
  </section>
</template>
