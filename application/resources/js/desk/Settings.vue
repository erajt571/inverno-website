<script setup lang="ts">
import { ref } from 'vue'
import { dirty, save } from './core'
export type Reminders = { version: number; pending_hours: number; confirmed_hours: number; low_stock: number }
export type Rates = { version: number; inside: number; outside: number }
const { settings, days, rates } = defineProps<{ settings: Reminders; days: number; rates: Rates | null }>()
const emit = defineEmits<{ go: [url: string, message: string] }>()
const form = ref({ ...settings })
const inside = ref((rates?.inside ?? 8000)/100)
const outside = ref((rates?.outside ?? 12000)/100)
const editing = ref('')
function start(section:string) {
  dirty.value = true
  editing.value = section
}
function reminders() {
  save('settings', form.value, () => emit('go','/settings','Reminder settings saved.'))
}
function fees() {
  if (!rates || !confirm(`Use Tk ${inside.value} inside Dhaka and Tk ${outside.value} outside for new quotes? Existing agreements stay the same.`)) return
  save('rates',{version:rates.version, inside:inside.value*100, outside:outside.value*100},()=>emit('go','/settings','Delivery rates saved for new quotes.'))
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
    <fieldset :disabled="editing === 'fees'">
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
    <fieldset :disabled="editing === 'reminders'">
      <label>Inside Dhaka (Tk)<input type="number" min="0" max="90071992547409" step="1" inputmode="numeric" required v-model.number="inside" /></label>
      <label>Outside Dhaka (Tk)<input type="number" min="0" max="90071992547409" step="1" inputmode="numeric" required v-model.number="outside" /></label>
      <button>Save delivery rates</button>
    </fieldset>
  </form>
  <p v-else>Defaults are Tk 80 inside Dhaka and Tk 120 outside. Editing requires approved order terms.</p>
  <section class="card stack" aria-label="Other settings">
    <a href="/settlements" class="strip"><span>REDX payout follow-up<em>Change in REDX collections</em></span><b>{{ days }} days</b> ↗</a>
    <p>Checkout, payment channels and advanced promotions are protected until launch review.</p>
    <a href="/insights" class="strip">Reports &amp; business export ↗</a>
    <p>Exports and backup passkeys don’t replace data backups. Restore readiness is unverified.</p>
    <a href="/session" class="strip"><span>Account, passkeys &amp; backup sign-in</span> ↗</a>
  </section>
</template>
