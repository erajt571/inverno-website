<script setup lang="ts">
import Arrange from './Arrange.vue'
const ids = defineModel<number[]>({required:true})
const { products, limit } = defineProps<{ products:{id:number;name:string}[];limit:number }>()
function add(event:Event){
  const el=event.target as HTMLSelectElement
  if(el.value)ids.value.push(Number(el.value))
  el.value=''
}
function move(i:number,delta:number){
  ids.value.splice(i+delta,0,...ids.value.splice(i,1))
}
const name=(id:number)=>products.find(p=>p.id===id)?.name || 'Unavailable · remove this piece'
</script>
<template>
  <div v-for="(id,i) in ids" :key="id" class="orderLine">
    <strong>{{i+1}}. {{name(id)}}</strong>
    <Arrange :index="i" :total="ids.length" :label="name(id)" @move="move(i,$event)" @remove="ids.splice(i,1)"/>
  </div>
  <label v-if="ids.length<limit">Add a piece
    <select @change="add">
      <option value="">Choose a published product</option>
      <option v-for="p in products" :key="p.id" :value="p.id" :disabled="ids.includes(p.id)">{{p.name}}</option>
    </select>
  </label>
  <p v-if="!products.length">Publish a product first in <a href="/website">Products</a>.</p>
</template>
