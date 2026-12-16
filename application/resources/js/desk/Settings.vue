<script setup lang="ts">
import { ref } from 'vue'
import { busy, dirty, key, request, warn } from './core'

export type Reminders = { version: number; pending_hours: number; confirmed_hours: number; low_stock: number }
const { settings, days } = defineProps<{ settings: Reminders; days: number }>()
const emit = defineEmits<{ go: [url: string, message: string] }>()
const form = ref({ ...settings })
// One operation key per intended change, reused on retry.
let operation = key()
async function save() {
  busy.value = true
  try {
    await request('settings', { ...form.value, version: settings.version }, operation)
    operation = key()
    emit('go', '/settings', 'Reminder settings saved.')
  } catch (e) {
    warn(e instanceof Error && e.message ? e.message : 'Couldn’t save. Please retry.')
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <div class="heading">
    <div>
      <small>Reminders only · never cancels or releases anything</small>
      <h1>Settings</h1>
    </div>
  </div>
  <form class="card stack" @submit.prevent="save" @input="dirty = true">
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
    <button>Save reminders</button>
  </form>
  <section class="card stack" aria-label="Fixed settings">
    <p class="strip"><span>REDX payout follow-up<em>Change it from REDX collections</em></span><b>{{ days }} days</b></p>
    <p class="strip"><span>Delivery charges, zones and order terms<em>Approved policy; not edited here</em></span></p>
    <a href="/session" class="strip"><span>Account, passkeys &amp; backup sign-in</span> ↗</a>
  </section>
</template>
