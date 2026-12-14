<script setup lang="ts">
import { money, range, variant, type Terms, type Line } from './core'
defineProps<{ lines: Line[]; terms: Terms; stock?: boolean }>()
</script>
<template>
  <div v-for="line in lines" class="strip">
    <span
      >{{ line.name }} × {{ line.quantity
      }}<em>{{ variant(line) }} · {{ money(line.unit_price) }} each</em>
      <a v-if="stock" :href="'/item/' + line.sku_id">Check stock ↗</a></span
    >{{ money(line.line_total) }}
  </div>
  <div class="split">
    Subtotal <span>{{ money(terms.subtotal) }}</span>
  </div>
  <div class="split">
    Delivery {{ terms.delivery_agreed ? '' : 'estimate' }}
    <span>{{ range(terms.fee_min, terms.fee_max) }}</span>
  </div>
  <div class="split total">
    {{ terms.delivery_agreed ? 'Total' : 'Estimate' }}
    <span>{{ range(terms.total_min, terms.total_max) }}</span>
  </div>
  <p>{{ terms.terms }}</p>
</template>
