<script setup lang="ts">
defineProps<{ authenticated?: boolean }>()
</script>

<template>
    <main>
        <h1>Inverno Studio</h1>
        <p v-if="authenticated">Signed in</p>
    </main>
</template>
