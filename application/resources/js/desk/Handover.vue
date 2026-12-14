<script setup lang="ts">
import { money, type Parcel, type Amounts } from './core'
defineProps<{ parcel: Parcel; balance: Amounts }>()
</script>
<template>
  <p v-if="balance.refund" class="risk">Resolve the refund before handover.</p>
  <template v-else-if="balance.due !== null">
    <p>
      <strong>Collect on delivery · {{ money(balance.due) }}</strong>
    </p>
    <label v-if="balance.due % 100"
      ><input type="checkbox" required v-model="parcel.exact_agreed" /> The
      customer agreed and the courier can collect exactly
      {{ money(balance.due) }}.</label
    >
  </template>
  <label v-if="!parcel.manual"
    >REDX tracking ID<input
      v-model.trim="parcel.tracking"
      required
      maxlength="80"
      pattern="[A-Za-z0-9][A-Za-z0-9._\-]{0,79}"
      autocomplete="off"
      autocapitalize="none"
  /></label>
  <label
    ><input type="checkbox" v-model="parcel.manual" /> Tracking
    unavailable</label
  >
  <template v-if="parcel.manual"
    ><label
      >Why is tracking missing? No personal details.<input
        v-model.trim="parcel.exception"
        required
        minlength="8"
        maxlength="255"
    /></label>
    <label
      ><input type="checkbox" required v-model="parcel.exception_verified" /> I
      verified this exception</label
    ></template
  >
  <label
    ><input type="checkbox" required v-model="parcel.handed_over" /> REDX has
    collected this parcel</label
  >
</template>
