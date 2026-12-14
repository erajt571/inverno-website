<script setup lang="ts">
import { ref } from 'vue'
import { type Order, save, verify, busy, warn, notice, when } from './core'
const { order } = defineProps<{ order: Order }>()
const active = ref(order.linkActive),
  epoch = ref(order.epoch),
  verified = ref(false),
  link = ref(''),
  input = ref<HTMLInputElement>()
const actions = ref(order.links.slice())
async function manage(action: string) {
  if (
    busy.value ||
    !confirm(
      action === 'revoke'
        ? 'Disable this link and all open status sessions?'
        : action === 'replace'
          ? 'Invalidate the old link and issue a new private link?'
          : 'Reveal this link only for the verified customer?',
    )
  )
    return
  link.value = ''
  busy.value = true
  try {
    await verify()
  } catch {
    warn(
      'Could not verify. Check your connection and use your Studio passkey again.',
    )
    return
  } finally {
    busy.value = false
  }
  save<{ link: string | null }>(
    'link',
    {
      action,
      verified: action !== 'revoke' && verified.value,
      reference: order.reference,
      epoch: epoch.value,
      revision: order.revision,
    },
    (result) => {
      if (action !== 'copy') epoch.value++
      active.value = !!result.link
      verified.value = false
      link.value = result.link || ''
      actions.value.unshift({
        action,
        created_at: new Date().toISOString(),
        contact_verified: action !== 'revoke',
      })
      notice.value = active.value
        ? 'Verified. Copy only to the customer.'
        : 'Link revoked.'
    },
  )
}
function clearAccess() {
  link.value = ''
  verified.value = false
}
async function copy() {
  try {
    await navigator.clipboard.writeText(link.value)
    link.value = ''
    notice.value = 'Private link copied.'
  } catch {
    input.value?.select()
    notice.value = 'Copy the selected private link.'
  }
}
</script>
<template>
  <details
    class="card"
    @toggle="clearAccess"
  >
    <summary>
      Private customer link · {{ active ? 'Active' : 'Inactive' }}
    </summary>
    <p>
      Verify the requester privately against known order details. If unsure,
      call the registered mobile. Replace a lost or exposed link. A passkey is
      required.
    </p>
    <label
      ><input type="checkbox" v-model="verified" /> I verified the customer’s
      identity</label
    >
    <button v-if="active" :disabled="!verified" @click="manage('copy')">
      Reveal to copy
    </button>
    <button :disabled="!verified" @click="manage('replace')">
      Replace link
    </button>
    <button v-if="active" @click="manage('revoke')">Revoke link</button>
    <div v-if="link" class="private">
      <input
        aria-label="Private link"
        readonly
        :value="link"
        ref="input"
      /><button @click="copy">Copy private link</button
      ><button @click="link = ''">Hide</button>
    </div>
    <p v-for="a in actions">
      {{ when(a.created_at) }} ·
      {{
        a.action === 'copy'
          ? 'Revealed'
          : a.action === 'replace'
            ? 'Replaced'
            : 'Revoked'
      }}
      {{ a.contact_verified ? '· Contact verified' : '' }}
    </p>
  </details>
</template>
