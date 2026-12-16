<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { variant, type Stock } from './core'
const { rows } = defineProps<{ rows: Stock[] }>()
const params = new URLSearchParams(location.search)
const q = defineModel<string>('query', { required: true })
const show = ref(params.get('show') || 'all'),
  product = ref(Number(params.get('product')))
watch([show, product], (_, [before]) => {
  const url = new URL(location.href)
  url.searchParams.set('show', show.value)
  if (!product.value) url.searchParams.delete('product')
  // Low stock rows come pre-filtered from the server; reload for any other view.
  if (before === 'low' || show.value === 'low') return location.assign(url)
  history.replaceState(null, '', url)
})
const groups = computed(() => {
  const result = new Map<number, Stock[]>()
  for (const s of rows) {
    if (product.value && product.value !== s.product) continue
    if (
      (show.value === 'issues' && !s.issue) ||
      (show.value === 'unknown' && (s.balance || s.blocked || !s.active)) ||
      (show.value === 'all' && !s.active && !s.held)
      // 'low' rows arrive already filtered by the server predicate.
    )
      continue
    if (
      !(s.name + ' ' + variant(s))
        .toLowerCase()
        .includes(q.value.trim().toLowerCase())
    )
      continue
    if (!result.has(s.product)) result.set(s.product, [])
    result.get(s.product)!.push(s)
  }
  return Array.from(result.values())
})
</script>
<template>
  <div class="heading">
    <h1>Inventory</h1>
    <a href="/website">Manage products ↗</a>
  </div>
  <div class="pair">
    <label
      >Find an option<input
        type="search"
        placeholder="Name, size, colour"
        v-model="q"
    /></label>
    <label
      >Show<select v-model="show">
        <option value="all">Current stock</option>
        <option value="issues">Needs attention</option>
        <option value="unknown">First count</option>
        <option value="low">Low stock</option>
        <option value="history">Include retired</option>
      </select></label
    >
  </div>
  <button v-if="product" @click="product = 0">Show all products</button>
  <p>
    Physical includes reserved pieces. A dash means the count isn’t verified.
  </p>
  <div class="batchGrid">
    <section v-for="group in groups" class="card" :key="group[0].product">
      <div class="split">
        <h2>{{ group[0].name }}</h2>
        <a :href="'/website/' + group[0].product">Edit ↗</a>
      </div>
      <small class="levels"
        ><span>Option</span><span>Physical</span><span>Reserved</span
        ><span>Available</span></small
      >
      <a
        v-for="s in group"
        :href="'/item/' + s.sku"
        class="levels"
        :class="{ risk: s.issue }"
      >
        <span
          >{{ variant(s) }}<em v-if="s.blocked">Check mapping</em
          ><em v-else-if="s.issue">{{ s.balance?.shortage }} short</em
          ><em v-else-if="!s.active">Retired</em
          ><em v-else-if="!s.balance">Count now</em></span
        >
        <span>{{ s.balance?.physical ?? '—' }}</span><span>{{ s.held }}</span
        ><strong>{{ s.balance?.available ?? '—' }} ↗</strong>
      </a>
    </section>
  </div>
  <p class="card" v-if="!groups.length">
    No matching options. Clear the filters or add the pieces you sell in
    Website.
  </p>
</template>
