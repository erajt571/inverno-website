<script setup lang="ts">
import { money, range, variant, type Terms, type Line } from './core'
defineProps<{
  lines: Line[]
  terms: Terms
  stock?: boolean
  cancelled?: boolean
  refund?: number
}>()
</script>
<template>
  <p v-if="cancelled">
    <strong>{{ refund ? 'Nothing to collect.' : 'No payment due.' }}</strong>
    Previous agreement
  </p>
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
    {{ cancelled ? 'Previous ' : ''
    }}{{ terms.delivery_agreed ? 'Total' : 'Estimate' }}
    <span>{{ range(terms.total_min, terms.total_max) }}</span>
  </div>
  <p v-if="!cancelled">{{ terms.terms }}</p>
</template>
