<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  type Row,
  type Amounts,
  money,
  type Line,
  type Parcel,
  short,
  when,
  range,
  variant,
  command,
  request,
  run,
  parcel,
  handover,
  key,
  problems,
  dirty,
  locked,
  hold,
} from './core'
import Handover from './Handover.vue'
const props = defineProps<{ rows: Row[]; stage?: string; compact?: boolean }>()
const returnUrl = location.pathname + location.search
const action = computed(() =>
  props.stage === 'confirmed'
    ? 'pack'
    : props.stage === 'packed'
      ? 'dispatch'
      : '',
)
type Choice = {
  balance?: Amounts
  order: Row
  key: string
  lines: Line[]
  checked: boolean[]
  parcel: Parcel
  reason: string
  saved: boolean
}
type Result = {
  ok: boolean
  reason?: string
  code?: number
  result?: { lines: Line[]; balance: Amounts }
}
const selected = ref<number[]>([]),
  review = ref<Choice[]>([]),
  validated = ref(false)
const remaining = computed(() =>
  review.value.filter((r) => !r.saved && r.lines.length),
)
function ready() {
  const rows = props.rows
    .filter((row) => selected.value.includes(row.id))
    .map((order) => ({
      order,
      key: key(),
      lines: [],
      checked: [],
      parcel: parcel(),
      reason: '',
      saved: false,
    }))
  const commands = rows.map((row) => ({
    command: command(row.order, action.value),
    key: row.key,
  }))
  run(
    () =>
      request<{ rows: Result[] }>('check', {
        rows: commands,
        action: action.value,
      }),
    (response) => {
      review.value = rows.map((row, i) => {
        const r = response.rows[i]
        return {
          ...row,
          balance: r.result?.balance,
          lines: r.result?.lines || [],
          reason: r.ok
            ? ''
            : problems[r.reason || ''] ||
              'Review the latest order before continuing.',
        }
      })
      dirty.value = true
      window.scrollTo(0, 0)
    },
  )
}
function deferRow(row: Choice) {
  row.lines = []
  validated.value = false
  dirty.value = remaining.value.length > 0
}
function submit() {
  const saving = validated.value
  const active = remaining.value
  const rows = active.map((row) => ({
    key: row.key,
    command: {
      ...command(row.order, action.value),
      ...(action.value === 'pack'
        ? { checked: row.lines.every((_, i) => row.checked[i]) }
        : handover(row.parcel)),
    },
  }))
  function send(targets: Choice[], commands: typeof rows) {
    const operation = key()
    run(
      async () => {
        const result = await request<{ rows: Result[] }>(
          saving ? 'batch' : 'check',
          { action: action.value, rows: commands },
          operation,
        )
        if (
          !Array.isArray(result.rows) ||
          result.rows.length !== targets.length ||
          result.rows.some((r) => typeof r?.ok !== 'boolean')
        )
          throw new Error()
        return result.rows
      },
      (results) => {
        const unknown: number[] = []
        results.forEach((r, i) => {
          const row = targets[i]
          row.saved = saving && r.ok
          const uncertain =
            saving &&
            !r.ok &&
            (![409, 422].includes(r.code || 0) ||
              r.reason === 'Retry key conflict')
          if (uncertain) unknown.push(i)
          row.reason = r.ok
            ? ''
            : uncertain
              ? 'Waiting for confirmation. Keep this page open.'
              : problems[r.reason || ''] || 'Order changed. Open it to review.'
        })
        validated.value = !saving && results.every((r) => r.ok)
        dirty.value = remaining.value.length > 0
        if (unknown.length) {
          hold(
            () =>
              send(
                unknown.map((i) => targets[i]),
                unknown.map((i) => commands[i]),
              ),
            'Check the remaining results with the same details. Saved orders will stay saved.',
            unknown.some((i) => [401, 403, 419].includes(results[i].code || 0)),
          )
        } else document.querySelector<HTMLElement>('#batch')?.focus()
      },
      saving,
    )
  }
  send(active, rows)
}
</script>
<template>
  <template v-if="!review.length">
    <div v-if="!rows.length" class="card">
      {{
        compact
          ? 'No pending orders.'
          : 'No matching orders. Try a different stage or date.'
      }}
    </div>
    <template v-else>
      <div v-if="action" class="split">
        <span>Select orders to {{ action }} together</span
        ><button :disabled="!selected.length" @click="ready">
          Review {{ selected.length || '' }}
        </button>
      </div>
      <p v-else-if="!compact">Choose Confirmed or Packed to work in batches.</p>
      <div class="card stack">
        <div v-for="row in rows" :key="row.id" class="orderRow">
          <label v-if="action"
            ><input
              type="checkbox"
              v-model="selected"
              :value="row.id"
              :aria-label="'Select ' + short(row)"
          /></label>
          <a :href="'/order/' + row.id" class="strip"
            ><span
              ><small
                ><i class="private">{{ short(row) }}</i> ·
                {{ row.source }}</small
              >
              <i :class="{ private: !compact }">{{ row.name }}</i><em>{{
                when(row.created_at)
              }}</em
              ><em class="risk" v-if="row.possible_duplicate"
                >Matching pending order · check first</em
              ></span
            >
            <span class="right"
              ><strong class="pill">{{
                row.delivery_state && row.delivery_state !== 'pending'
                  ? row.delivery_state
                  : row.status
              }}</strong
              ><em v-if="row.refund_due" class="risk"
                >Refund {{ money(row.refund_due) }}</em
              ><em
                >{{
                  row.delivery_state && row.delivery_state !== 'pending'
                    ? 'Original '
                    : row.status === 'cancelled'
                      ? 'Was '
                      : row.delivery_agreed
                        ? ''
                        : 'Est. '
                }}{{ range(row.total_min, row.total_max) }}</em
              ></span
            ></a
          >
        </div>
      </div>
    </template></template
  >
  <form v-else @submit.prevent="submit" @input="validated = false">
    <h2 id="batch" tabindex="-1">
      {{ action === 'pack' ? 'Packing' : 'Handover' }} review
    </h2>
    <p role="status">
      {{ review.filter((r) => r.saved).length }} saved ·
      {{ review.filter((r) => r.reason).length }} need attention.
      {{
        locked
          ? 'Check the result above before continuing.'
          : validated
            ? 'Final details checked. Each order will be checked again when saved.'
            : 'Readiness checks stock and stage only. Check each parcel below.'
      }}
    </p>
    <div class="batchGrid">
      <section v-for="row in review" class="card" :key="row.order.id">
        <a :href="'/order/' + row.order.id" class="private"
          >{{ short(row.order) }} · {{ row.order.name }} ↗</a
        >
        <p v-if="row.reason" class="risk">{{ row.reason }}</p>
        <button
          v-if="!locked && row.reason && row.lines.length"
          type="button"
          @click="deferRow(row)"
        >
          Leave for later
        </button>
        <strong v-if="row.saved"
          >Saved · {{ action === 'pack' ? 'Packed' : 'Dispatched' }}</strong
        >
        <template v-else-if="row.lines.length">
          <template v-for="(line, i) in row.lines"
            ><label v-if="action === 'pack'"
              ><input v-model="row.checked[i]" type="checkbox" required />
              {{ line.name }} · {{ variant(line) }} × {{ line.quantity }}</label
            >
            <p v-else>
              {{ line.name }} · {{ variant(line) }} × {{ line.quantity }}
            </p></template
          >
          <Handover
            v-if="action === 'dispatch' && row.balance"
            :parcel="row.parcel"
            :balance="row.balance"
          />
        </template>
      </section>
    </div>
    <div class="save">
      <a :href="returnUrl">Back to list</a>
      <button v-if="!locked && remaining.length" class="primary">
        {{
          validated
            ? (action === 'pack' ? 'Mark packed' : 'Dispatch') +
              ' · ' +
              remaining.length
            : 'Check final details'
        }}
      </button>
    </div>
  </form>
</template>
