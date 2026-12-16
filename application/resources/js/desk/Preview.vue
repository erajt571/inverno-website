<script setup lang="ts">
defineProps<{url:string}>()
function preview(url:string,width:number){
  window.open(url+'?screen='+width,'_blank','noopener,popup,width='+width+',height=844')
}
</script>
<template>
  <button type="button" @click="preview(url,390)">Phone preview ↗</button>
  <button type="button" @click="preview(url,1280)">Desktop preview ↗</button>
</template>
