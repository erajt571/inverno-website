<script setup lang="ts">
import { ref } from 'vue'
defineProps<{photos:string[];label:string;current?:string|null}>()
const emit=defineEmits<{pick:[id:string]}>()
const panel=ref<HTMLDetailsElement>()
const count=ref(12)
function pick(id:string){
  emit('pick',id)
  panel.value!.open=false
  panel.value!.querySelector('summary')?.focus()
}
</script>
<template>
  <details ref="panel" class="shelf">
    <summary>{{label}}</summary>
    <p v-if="!photos.length">No approved photos available. Upload a photo first.</p>
    <div class="thumbs" v-if="count">
      <button type="button" v-for="(asset,i) in photos.slice(0,count)" :key="asset" :aria-label="'Choose photo '+(i+1)" :aria-pressed="current===asset" @click="pick(asset)">
        <img loading="lazy" :src="'/photos/'+asset+'/320.webp'" alt="">
      </button>
    </div>
    <button type="button" v-if="photos.length>count" @click="count+=12">Show more photos</button>
  </details>
</template>
<style scoped>
.thumbs{display:grid;grid-template-columns:repeat(auto-fill,minmax(76px,1fr));gap:4px}
.thumbs button{margin:0;padding:3px}
.thumbs img{display:block}
.thumbs [aria-pressed=true]{outline:2px solid var(--olive)}
</style>
