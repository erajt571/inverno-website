<script setup lang="ts">
const props = defineProps<{ index:number; total:number; label:string }>()
const emit = defineEmits<{move:[delta:number]; remove:[]}>()
</script>
<template>
  <span class="arrange">
    <button type="button" :aria-label="'Move ' + label + ' up'" :disabled="!props.index" @click="emit('move',-1)">↑</button>
    <button type="button" :aria-label="'Move ' + label + ' down'" :disabled="index===total-1" @click="emit('move',1)">↓</button>
    <button type="button" :aria-label="'Remove ' + label" @click="emit('remove')">Remove</button>
  </span>
</template>
