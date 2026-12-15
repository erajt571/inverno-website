<script setup lang="ts">
import { money, range, variant, type Terms, type Line } from './core'
defineProps<{
  lines: Line[]
  terms: Terms
  price: import('../bag').Scenario[]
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
    Original subtotal <span>{{ money(terms.subtotal) }}</span>
  </div>
  <template v-for="offer in price">
    <details v-if="offer.campaign">
      <summary>Save {{ money(offer.discount + offer.delivery) }} {{ offer.coupon ? 'with coupon' : '' }}
        {{ price.length > 1 ? 'on ' + money(offer.gross_fee) + ' delivery' : '' }}</summary>
      <p>Offer #{{ offer.campaign }} · version {{ offer.version }}</p>
      <p v-for="u in offer.units">
        {{ lines.find(l => l.sku_id === u.sku && l.edition_id === u.edition)?.name }}
        <span v-if="u.extra">{{ u.extra }} × {{ money(u.price - 100) }}</span>
        <span v-if="u.extra && u.qty > u.extra"> + </span>
        <span v-if="u.qty > u.extra">{{ u.qty - u.extra }} × {{ money(u.price) }}</span>
      </p>
      <p>Pieces {{ money(offer.net) }} + delivery {{ money(offer.fee) }} = {{ money(offer.total) }}</p>
    </details>
  </template>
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
