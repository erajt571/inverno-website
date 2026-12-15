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
const typeLabel: Record<string, string> = {
  percent: 'Percentage off',
  fixed: 'Fixed saving',
  delivery: 'Delivery saving',
  bxgy: 'Buy X get Y',
  mix_match: 'Mix & match',
}
</script>
<template>
  <p v-if="cancelled">
    <strong>{{ refund ? 'Nothing to collect.' : 'No payment due.' }}</strong>
    Previous agreement
  </p>
  <div v-for="line in lines" class="strip" :key="line.sku_id + '-' + line.edition_id">
    <span
      >{{ line.name }} × {{ line.quantity
      }}<em>{{ variant(line) }} · {{ money(line.unit_price) }} each</em>
      <a v-if="stock" :href="'/item/' + line.sku_id">Check stock ↗</a></span
    >{{ money(line.line_total) }}
  </div>
  <div class="split">
    Original subtotal <span>{{ money(terms.subtotal) }}</span>
  </div>
  <template v-for="(offer, idx) in price" :key="idx">
    <details v-if="offer.campaign || offer.discount > 0 || offer.delivery > 0">
      <summary>
        {{ offer.campaign ? 'Save ' : 'Discretionary saving · '
        }}{{ money(offer.discount + offer.delivery) }}
        {{ offer.coupon ? 'with coupon' : '' }}
        {{
          price.length > 1 ? 'on ' + money(offer.gross_fee) + ' delivery' : ''
        }}
      </summary>
      <template v-if="offer.selected?.length">
        <p
          v-for="sel in offer.selected"
          :key="sel.campaign + '-' + sel.version"
        >
          {{ sel.name || 'Offer #' + sel.campaign }} (#{{ sel.campaign }} · v{{
            sel.version
          }}
          · {{ typeLabel[sel.type] || sel.type
          }}{{ sel.repetitions > 1 ? ' · ' + sel.repetitions + '×' : '' }}) −{{
            money(sel.discount)
          }}
        </p>
      </template>
      <p v-else-if="offer.campaign">
        Offer #{{ offer.campaign }} · version {{ offer.version }}
      </p>
      <p v-else>Owner discretionary merchandise discount</p>
      <template v-if="offer.lines?.length">
        <p v-for="l in offer.lines" :key="l.sku + '-' + l.edition">
          {{
            lines.find((x) => x.sku_id === l.sku && x.edition_id === l.edition)
              ?.name || 'Option #' + l.sku
          }}
          × {{ l.qty }} · {{ money(l.net)
          }}<span v-if="l.discount"> (saved {{ money(l.discount) }})</span>
        </p>
      </template>
      <template v-else>
        <p v-for="u in offer.units" :key="u.sku + '-' + u.edition">
          {{
            lines.find((l) => l.sku_id === u.sku && l.edition_id === u.edition)
              ?.name
          }}
          <span v-if="u.extra"
            >{{ u.extra }} × {{ money(u.price - 100) }}</span
          >
          <span v-if="u.extra && u.qty > u.extra"> + </span>
          <span v-if="u.qty > u.extra"
            >{{ u.qty - u.extra }} × {{ money(u.price) }}</span
          >
        </p>
      </template>
      <p>
        Pieces {{ money(offer.net) }} + delivery {{ money(offer.fee) }} =
        {{ money(offer.total) }}
      </p>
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
