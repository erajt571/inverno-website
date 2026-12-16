<script setup lang="ts">
import './catalogue.css'
import Nav from './desk/Nav.vue'
import { ref } from 'vue'
import { post } from './studioRequest'

defineProps<{ authenticated: boolean }>()
const busy = ref(false)
const message = ref('')

async function perform(action: 'assertion' | 'backup' | 'logout' | 'revoke-others') {
    if (busy.value) return
    if (action === 'revoke-others' && !confirm('Remove all other passkeys and sign out every session? Keep only the passkey you just used.')) return
    busy.value = true
    message.value = ''
    try {
        if (action === 'assertion' || action === 'backup') {
            const options = await (await post('/' + action + '/options')).json()
            const key = action === 'assertion'
                ? await navigator.credentials.get({ publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(options) })
                : await navigator.credentials.create({ publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(options) })
            if (!(key instanceof PublicKeyCredential)) throw new Error()
            await post('/' + action, key.toJSON())
            location.replace(action === 'assertion' && location.pathname === '/sign-in' ? '/home' : '/session')
        } else {
            await post('/' + action)
            location.replace('/sign-in')
        }
    } catch {
        message.value = 'Could not finish. Check your connection and sign in again with a passkey on a supported device.'
        busy.value = false
    }
}
</script>

<template>
    <div :class="{shell:authenticated}"><Nav v-if="authenticated" active="session"/><main class="account">
        <h1>Inverno Studio</h1>
        <button v-if="!authenticated" :disabled="busy" @click="perform('assertion')">Sign in with a passkey</button>
        <template v-else>
            <p>Signed in</p>
            <p><a href="/insights">Insights &amp; exports</a></p>
            <p><a href="/settings">Settings</a></p>
            <p><a href="/website">Website · Manage products</a></p>
            <p><a href="/payments">Payments · Refunds due</a></p>
            <button :disabled="busy" @click="perform('logout')">Sign out</button>
            <details>
                <summary>Passkey security</summary>
                <p>Verify again before changing passkeys. Use a separate device for a backup.</p>
                <button :disabled="busy" @click="perform('assertion')">Verify again</button>
                <button :disabled="busy" @click="perform('backup')">Add a backup passkey</button>
                <button :disabled="busy" @click="perform('revoke-others')">Remove other passkeys and sign out everywhere</button>
            </details>
        </template>
        <p role="status">{{ message }}</p>
    </main></div>
</template>

<style scoped>
body { background: #f7f5ed; color: #343827; font: 1rem/1.5 system-ui, sans-serif; margin: 0; }
main { max-width: 28rem; margin: 12vh auto; padding: 1.5rem; }
h1 { font: 2rem Georgia, serif; }
summary, button { cursor: pointer; padding: .8rem 0; min-height: 44px; }
button { display: block; width: 100%; font: inherit; background: #424932; color: white; border: 0; margin-bottom: .6rem; padding-inline: 1rem; }
button:disabled { opacity: .65; }
</style>
