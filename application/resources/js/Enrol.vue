<script setup lang="ts">
import { ref, shallowRef } from 'vue'
import { post } from './studioRequest'

const grant = ref('')
const options = shallowRef<PublicKeyCredentialCreationOptions>()
const busy = ref(false)
const message = ref('')

async function start() {
    if (busy.value) return
    busy.value = true
    message.value = ''
    try {
        const response = post('/enrol/options', { grant: grant.value.trim() })
        grant.value = ''
        options.value = PublicKeyCredential.parseCreationOptionsFromJSON(await (await response).json())
    } catch {
        message.value = 'Setup could not start. Check the code with your custodian or ask for a new one.'
    } finally {
        busy.value = false
    }
}

async function create() {
    if (!options.value || busy.value) return
    busy.value = true
    try {
        const key = await navigator.credentials.create({ publicKey: options.value })
        if (!(key instanceof PublicKeyCredential)) throw new Error()
        await post('/enrol', key.toJSON())
        location.replace('/sign-in')
    } catch {
        options.value = undefined
        message.value = 'Setup did not finish. Ask your custodian for a new code and try again.'
        busy.value = false
    }
}
</script>

<template>
    <main>
        <p class="brand">Inverno Studio</p>
        <h1>Set up your passkey</h1>
        <template v-if="options">
            <p>Tap below within a minute. Follow the prompts to save your passkey, then use it to sign in.</p>
            <button :disabled="busy" @click="create">Create passkey</button>
        </template>
        <form v-else @submit.prevent="start">
            <p>Paste the one-time code from your custodian. It expires in 10 minutes.</p>
            <label for="grant">Setup code</label>
            <input id="grant" v-model="grant" type="password" autocomplete="off" autocapitalize="none"
                spellcheck="false" required :disabled="busy">
            <button :disabled="busy || !grant.trim()">Continue</button>
        </form>
        <p role="status">{{ message }}</p>
    </main>
</template>

<style scoped>
:global(body) { margin: 0; background: #f7f5ed; color: #343827; font: 1rem/1.5 system-ui, sans-serif; }
main { max-width: 25rem; margin: 10vh auto; padding: 1.5rem; }
.brand { font-size: .8rem; letter-spacing: .12em; text-transform: uppercase; }
h1 { font: 2rem Georgia, serif; }
label { display: block; margin-top: 1.5rem; font-weight: 600; }
input, button { box-sizing: border-box; width: 100%; padding: .85rem 1rem; border: 1px solid #424932; font: inherit; }
input { margin: .4rem 0 1rem; }
button { background: #424932; color: white; cursor: pointer; }
button:disabled { opacity: .65; }
</style>
