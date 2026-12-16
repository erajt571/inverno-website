import { ref, nextTick } from 'vue'
import { post } from '../studioRequest'
export { money, range } from '../bag'
export type Variant = {
  name: string
  kind: string
  colour: string | null
  size: string | null
}
export type Line = Variant & {
  edition_id: number
  sku_id: number
  quantity: number
  unit_price: number
  line_total: number
}
export type Balance = {
  physical: number
  reserved: number
  available: number
  shortage: number
  revision: number
}
export type Terms = {
  zone: string
  terms: string
  delivery_agreed: boolean
  subtotal: number
  fee_min: number
  fee_max: number
  total_min: number
  total_max: number
  pricing_version?: string
}
export type SafeScenarioDetail = {
  merchandise_discount: number
  delivery_benefit: number
  fee: number
  merchandise_net: number
  total: number
  campaigns: number[]
  selected: import('../bag').SelectedOffer[]
}
export type OverrideComparisonRow = {
  gross_fee: number
  merchandise_subtotal: number
  automatic: SafeScenarioDetail
  proposed?: SafeScenarioDetail
  agreed?: SafeScenarioDetail
  payable_delta: number
  higher_payable: boolean
  removes_delivery_benefit: boolean
  delivery_benefit_lost: number
}
export type PriorComparisonRow = {
  gross_fee: number
  prior_total: number
  proposed_total: number
  payable_delta: number
  higher_payable: boolean
}
export type OverrideSummary = {
  is_preserved: boolean
  provenance_kind: string
  selection_mode: string
  mode: 'alternative' | 'discretionary'
  campaigns: number[]
  discretionary_discount: number | null
  reason_code: string
  reason_detail: string | null
  comparison?: OverrideComparisonRow[]
  requires_higher_payable_acknowledgment: boolean
  requires_delivery_benefit_loss_acknowledgment: boolean
  attestation: {
    kind: string
    actor: string
    epoch: number
    recorded_at: string | null
    customer_agreed?: boolean
    higher_payable_agreed?: boolean
    delivery_benefit_loss_agreed?: boolean
  }
  attestation_notice: string
  provenance?: {
    kind: string
    origin_revision: number
    prior_revision: number
    origin_attestation?: {
      kind: string
      actor: string
      epoch: number
      recorded_at: string
      customer_agreed: boolean
      higher_payable_agreed: boolean
      delivery_benefit_loss_agreed: boolean
    }
    amendment_attestation?: {
      kind: string
      actor: string
      epoch: number
      recorded_at: string | null
      commercial_terms_changed: boolean
      renewed_agreement_recorded: boolean
    }
  }
  origin_comparison?: {
    origin_revision: number
    origin_gross: number
    origin_applicable_campaigns: number[]
    comparison: OverrideComparisonRow[]
  }
  prior_comparison?: {
    prior_revision: number
    prior_gross: number
    prior_delivery_agreed: boolean
    prior_total_min: number
    prior_total_max: number
    comparison: PriorComparisonRow[]
  }
  historical_automatic?: {
    status: 'equivalent' | 'basis_differs'
    any_higher_payable: boolean
    any_removes_delivery_benefit: boolean
    comparison: OverrideComparisonRow[] | null
  }
  amendment_attestation?: {
    kind: string
    actor: string
    epoch: number
    recorded_at: string | null
    commercial_terms_changed: boolean
    renewed_agreement_recorded: boolean
  }
}
export type OverrideOptionAlternative = {
  campaigns: number[]
  rules: { campaign: number; version: number; name: string; type: string; scope: string; coupon: boolean }[]
  is_automatic_winner: boolean
  any_higher_payable: boolean
  any_removes_delivery_benefit: boolean
  scenarios: {
    gross_fee: number
    automatic_merchandise_discount: number
    automatic_delivery_benefit: number
    automatic_fee: number
    automatic_net: number
    automatic_total: number
    proposed_merchandise_discount: number
    proposed_delivery_benefit: number
    proposed_fee: number
    proposed_net: number
    proposed_total: number
    payable_delta: number
    higher_payable: boolean
    removes_delivery_benefit: boolean
    delivery_benefit_lost: number
  }[]
}
export type OverrideOptions = {
  eligible_alternatives: OverrideOptionAlternative[]
  max_discretionary_discount: number
  reason_codes: string[]
  attestation_notice: string
}
export type PricingBasis = {
  mode: string
  explicit_reprice_available: boolean
  preserved_campaigns: number[]
  unpriced_added_skus: number[]
}
export type LiveAutomaticAlternative = {
  basis: string
  pricing_version: string
  scenarios: import('../bag').Scenario[]
  comparison: {
    gross_fee: number
    live_automatic_merchandise_discount: number
    live_automatic_delivery_benefit: number
    live_automatic_fee: number
    live_automatic_net: number
    live_automatic_total: number
    live_automatic_campaigns: number[]
    proposed_total: number
    payable_delta: number
    higher_payable: boolean
    removes_delivery_benefit: boolean
    delivery_benefit_lost: number
  }[]
}
export type Quote = {
  price: import('../bag').Scenario[]
  lines: Line[]
  terms: Terms
  fingerprint: string
  selection_mode?: string
  override?: OverrideSummary | null
  override_options?: OverrideOptions
  pricing_basis?: PricingBasis
  live_automatic_alternative?: LiveAutomaticAlternative
}
export type Contact = {
  name: string
  phone: string
  district: string
  area: string
  address: string
  note?: string
}
export type Header = {
  id: number
  source: string
  reference: string
  status: string
  revision: number
  version: number
  finance: number
  created_at: string
  possible_duplicate: boolean
}
export type Row = Header & {
  delivery_state?: string
  refund_due: number
  name: string
  total_min: number
  total_max: number
  delivery_agreed: boolean
}
export type Payment = {
  entry: number
  kind: 'receipt' | 'refund' | 'reverse'
  amount: number
  available: number
  active: number
  reviews: {
    seq: number
    prior: number | null
    decision: 'blocked' | 'applied' | 'cleared'
    reason: string | null
    amount: number
    actual: number
    proof: string
    created_at: string
  }[]
  review: { seq: number; reason: string; amount: number; proof: string } | null
  original?: number
  method?: string
  proof?: string
  revision: number
  created_at: string
}
export type Amounts = {
  total: number | null
  paid: number
  returned: number
  net: number
  due: number | null
  refund: number
}
export type PromotionAdjustment = {
  version: string
  scope: string
  mode?: string
  treatment?: string
  original_merchandise?: number
  merchandise_before?: number
  gross_retained?: number
  discount_retained?: number
  raw_retained_merchandise: number
  retained_merchandise: number
  would_increase_liability: boolean
  liability_increase_suppressed: number
  sealed_winning_campaigns?: { campaign: number; version: number; type: string }[]
  retained_winning_campaigns?: { campaign: number; version: number; type: string; repetitions: number; discount: number }[]
}
export type OutcomePreview = {
  reference: string
  version: number
  revision: number
  finance: number
  previous_total: number
  delta: number
  paid_net: number
  due: number
  refund: number
  fingerprint: string
  day: string
  fee: number
  state: 'delivered' | 'partial' | 'failed'
  lines: { line: number; accepted: number; returning: number; missing: number; net: number }[]
  returning_units: number
  missing_units: number
  merchandise: number
  total: number
  requires_consent: boolean
  fingerprint_required: boolean
  advanced_promotional: boolean
  promotion_adjustment: PromotionAdjustment | null
}
export type CasePromotionOption = {
  allowed: boolean
  blocked_reason: string | null
  treatment: 'original_net' | 'retained_basket' | null
  credit: number
  original_net_credit: number
  remaining_merchandise_liability: number
  raw_retained_merchandise: number
  would_increase_liability: boolean
  liability_increase_suppressed: number
  replacement_merchandise: number
  replacement_fee: number
  replacement_charge: number
  net_order_delta: number
  projected_total: number
  projected_due: number
  projected_refund: number
  projected_total_all_approved: number
  projected_due_all_approved: number
  projected_refund_all_approved: number
  promotion_adjustment: PromotionAdjustment | null
  fingerprint: string | null
}
export type CaseApprovalPreview = {
  reference: string
  version: number
  revision: number
  finance: number
  case_no: number
  source: string
  reason: string
  voluntary: boolean
  late: boolean
  requires_exception: boolean
  advanced_promotional: boolean
  fingerprint_required: boolean
  default_treatment: 'original_net' | null
  is_complete_return: boolean
  merchandise_liability_before: number
  current_order_total: number
  paid_net: number
  pending_approved_credits: number
  pending_approved_charges: number
  replacement_merchandise: number
  replacement_fee: number
  replacement_charge: number
  options: {
    original_net: CasePromotionOption
    retained_basket: CasePromotionOption | null
  }
}
export type Delivery = {
  state: 'pending' | 'delivered' | 'partial' | 'failed'
  day: string | null
  today: string
  earliest: string
  fee: number
  shipped: number[]
  lines: {
    line: number
    accepted: number
    returning: number
    missing: number
    net: number
  }[]
  accounted?: number
  returning_units: number
  missing_units: number
  gross: number | null
  expected: number
  collection: number | null
  outcome: number | null
  advanced_promotional?: boolean
  promotion_adjustment?: PromotionAdjustment | null
}
export type ReturnItem = {
  line: number
  sku: number
  quantity: number
  received: number
  sellable: number
  damaged: number
  lost: number
  credit?: number
  original_net_credit?: number
  name?: string
  kind?: string
  colour?: string | null
  size?: string | null
  unit_details?: {
    from: number
    qty: number
    unit_net: number
    unit_discount: number
    role: string
    campaign: number | null
    version: number | null
  }[]
}
export type EligibleReplacement = {
  parent_case: number
  shipment: number
  outcome: number
  line: number
  order_id: number
  kind: 'replacement'
  label: string
  day: string
  accepted: number
  remaining: number
  depth: number
  sku_id: number
  edition_id: number
  unit_price: number
  name: string
  item_kind: string
  colour: string | null
  size: string | null
  origin: {
    kind: 'replacement'
    order_id: number
    parent_case: number
    shipment: number
    outcome: number
    sku_id: number
    edition_id: number
  }
}
export type ServiceCase = {
  history: { step: string; created_at: string; gross: number | null }[]
  number: number
  stage: string
  payment_review: boolean
  reason: string
  source: string
  items: ReturnItem[]
  back: ReturnItem[]
  credit: number
  original_net_credit?: number
  treatment?: 'original_net' | 'retained_basket'
  promotion_adjustment?: PromotionAdjustment | null
  promotion_options?: {
    default_treatment: 'original_net'
    voluntary: boolean
    is_complete_return: boolean
    original_net: {
      allowed: boolean
      credit: number
      remaining_merchandise_liability: number
    }
    retained_basket: {
      allowed: boolean
      blocked_reason: string | null
      credit: number
      remaining_merchandise_liability: number
      raw_retained_merchandise: number
      would_increase_liability: boolean
      liability_increase_suppressed: number
    }
  }
  charge: number
  fee: number
  line: Line | null
  tracking: string | null
  cod: number | null
  shipment: number | null
  delivery: Delivery | null
  received_at: string
  requested_at: string
  window: string
  late: boolean
  exception: boolean
  released: boolean
  due: number
  refund: number
  deadline: string | null
  inspected: boolean
  back_complete: boolean
  parent_case?: number | null
  source_kind?: 'original' | 'replacement'
  source_label?: string
  source_day?: string | null
  has_committed_child?: boolean
  parent_gross_verified?: boolean
  source_item?: {
    name: string
    kind: string
    colour: string | null
    size: string | null
    unit_price: number
    sku_id: number
    edition_id: number
  }
}
export const stages: Record<string, string> = {
  requested: 'Review request',
  approved: 'Check return',
  reserved: 'Pack replacement',
  packed: 'Handover',
  shipped: 'Check replacement',
  review: 'Review balance',
  declined: 'Declined',
  cancelled: 'Cancelled',
  financial: 'Payment follow-up',
  resolved: 'Resolved',
}
export type Order = Header & {
  price: Quote['price']
  override?: OverrideSummary | null
  choices?: Stock[]
  replacementBalances?: Record<number, Balance>
  balance: Amounts & {
    ordinaryRefund: number
    dependent: boolean
    cases: ServiceCase[]
    eligible: Record<number, Record<string, number>>
    eligible_replacements?: EligibleReplacement[]
    history: Payment[]
    since?: string
    delivery: Delivery | null
    reports: {
      entry: number
      created_at: string
      kind: string
      state: string
      amount: number | null
      details: { previous?: number; day?: string }
    }[]
  }
  contact: Contact
  terms: Terms
  lines: Line[]
  balances: Record<number, Balance>
  payment_state: string
  events: {
    action: string
    revision: number
    created_at: string
    tracking?: string
  }[]
  links: { action: string; created_at: string; contact_verified: boolean }[]
  epoch: number
  linkActive: boolean
  tracking?: string
  exception?: string
  cod?: number
}
export type Stock = Variant & {
  collection: string | null
  price: number
  sku: number
  product: number
  product_revision: number
  balance?: Balance
  issue: boolean
  blocked: boolean
  active: boolean
  held: number
}
export type Item = Stock & {
  commitments: (Header & { quantity: number })[]
  events: {
    action: string
    created_at: string
    physical: number
    previous: number | null
    note?: string
    order_id?: number
  }[]
}
export type Parcel = {
  exact_agreed: boolean
  tracking: string
  handed_over: boolean
  exception: string
  manual: boolean
  exception_verified: boolean
}
export const parcel = (): Parcel => ({
  exact_agreed: false,
  tracking: '',
  manual: false,
  handed_over: false,
  exception: '',
  exception_verified: false,
})
export const handover = (p: Parcel) => ({
  ...(p.exact_agreed ? { exact_agreed: true } : {}),
  handed_over: p.handed_over,
  ...(p.manual
    ? { exception: p.exception, exception_verified: p.exception_verified }
    : { tracking: p.tracking }),
})
export const variant = (line: Variant) =>
  [line.colour, line.size, line.kind === 'set' ? 'Set' : '']
    .filter(Boolean)
    .join(' · ') || 'Single option'
export const short = (o: { reference: string }) =>
  '#' + o.reference.slice(0, 8).toUpperCase()
export const when = (time: string) =>
  new Date(time.replace(' ', 'T').slice(0, 19) + 'Z').toLocaleString('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Dhaka',
  })
export const command = (o: Header, action: string) => ({
  action,
  revision: o.revision,
  version: o.version,
  finance: o.finance,
  reference: o.reference,
})
export const key = () =>
  Array.from(crypto.getRandomValues(new Uint8Array(32)), (n) =>
    n.toString(16).padStart(2, '0'),
  ).join('')
export const dirty = ref(false),
  busy = ref(false),
  error = ref(''),
  notice = ref(''),
  locked = ref(false)
export const problems: Record<string, string> = {
  'Check case dates': 'Use Dhaka time. Check the receipt day and request time.',
  'Quantity already claimed':
    'Check how many pieces are still eligible across all returns.',
  'Check return request': 'Choose a valid reason and the pieces involved.',
  'Check case stage': 'Review the latest case before continuing.',
  'Check inspection': 'Check the received, inspected and outstanding counts.',
  'Verify returned SKU':
    'Identify the actual product received before restocking.',
  'Agree case charges':
    'Check the agreed charges. Inverno covers wrong or defective items.',
  'Review rights':
    'Review the request window and applicable rights before deciding.',
  'Outstanding case work':
    'Check remaining stock, collection and refund tasks before closing.',
  'Case depends on outcome':
    'This parcel has linked returns. Its earlier facts need separate review.',
  'Check replacement COD':
    'Verify the original collection, exact amount and actual replacement handover.',
  'Check outcome date': 'Choose the delivery date between handover and today.',
  'Check delivery details':
    'Check the agreed delivery charge and every shipped line.',
  'Check shipped quantities': 'Account for every piece sent with this parcel.',
  'Agree outcome first': 'Confirm the changed total with the customer.',
  'Check correction': 'Check the latest record and confirm the correction.',
  'Check gross collection':
    'Enter a new verified courier total, including zero if confirmed.',
  'Stale payment': 'Payments changed. Refresh and check the balance first.',
  'Review settlement':
    'Check current gross and allocations in Payments → REDX settlements. Use the parcel review there for linked corrections.',
  'Duplicate reference':
    'This reference is already recorded. Review the saved entry.',
  'Cost already used':
    'Check the existing expense. Unlink a deducted cost from its batch before correcting it.',
  'Check estimate': 'Confirm the estimate and check the remaining difference.',
  'Check bank correction': 'Confirm the corrected bank amount and date.',
  'Check settlement':
    'Check the amounts, parcels, date and reference. Use up to two decimal places.',
  'Check amount': 'Check the exact amount, method and reference.',
  'Agree exact amount': 'Confirm the exact amount including poisha.',
  'Review refund first': 'Resolve the refund due before handing over.',
  'Refund exceeds balance': 'Check the amount still owed to the customer.',
  'Correction exceeds balance':
    'This amount is already used or corrected. Review the payment history.',
  'Stale order': 'This order changed. Refresh and review the latest details.',
  'Offer limit reached. Contact the customer and agree new terms.':
    'This offer has reached its limit. Contact the customer, then use Edit order to review new terms.',
  'Keep agreed offer': 'The agreed offer still has space. Keep the existing price.',
  'Check coupon': 'Use up to 32 letters, numbers, dashes or underscores.',
  'Choose a future end': 'The offer has ended. Choose a future end time.',
  'End must follow start': 'Choose an end time after the start.',
  'Check benefit and conditions': 'Check the saving, minimums and percentage.',
  'Pause another offer first': 'Pause an offer before publishing another. Up to 32 can be published.',
  'Review changes': 'The sample changed. Preview again before publishing.',
  'Refresh offers': 'Another change was saved. Refresh promotions before continuing.',
  'Review changed terms':
    'Prices or delivery terms changed. Review the order again.',
  'Stock shortage or unverified mapping':
    'Stock needs attention. Check the reserved items before packing or dispatch.',
  'Reservation mismatch':
    'Stock held does not match this order. Stop and check the reservation history before continuing.',
  'Reservation revision mismatch':
    'Stock is held for a different revision. Stop and check the reservation history.',
  'SKU identity mismatch':
    'This option no longer matches the order. Stop and check its stock history.',
  'SKU retired':
    'This option is no longer sold. Agree a replacement or cancel.',
  'Insufficient verified stock':
    'Not enough stock. Check inventory or agree a different quantity.',
  'Check tracking identifier':
    'Check tracking. Use letters, numbers, dots, underscores or hyphens.',
  'Tracking or verified exception required':
    'Enter tracking or verify why it is unavailable.',
  'Confirm actual handover': 'Confirm REDX has collected this parcel.',
  'Agree delivery first': 'Agree the delivery fee in Edit order first.',
  'Payment review required': 'Stop here. This payment needs a separate review.',
  'Retry key conflict':
    'This action was already used. Check the saved order before continuing.',
  'Promotional overrides unavailable':
    'Promotional overrides are not enabled in this environment.',
  'Advanced promotions unavailable':
    'Advanced promotions are not enabled in this environment.',
  'Manual alternative overrides support exactly one eligible campaign.':
    'Choose exactly one eligible alternative campaign.',
  'Override terms affected by change. Agree a new override or automatic pricing.':
    'Your basket or delivery change affects the previous override. Choose automatic pricing or agree a new offer below.',
  'Coupon change affects override terms. Agree a new override or automatic pricing.':
    'Changing the coupon affects the previous override. Choose automatic pricing or agree a new offer below.',
  'Resolve delivery zone before committing an override with differing delivery scenarios.':
    'Choose Inside Dhaka or Outside Dhaka before saving this offer override.',
  'Review promotional return treatment':
    'Review the calculated promotional return options before approving.',
  'Review original promotional credit':
    'Confirm the original discounted credit before approving this return.',
  'Merchant-fault returns (wrong or defective item) must preserve original-net credit.':
    'Wrong or defective items always preserve original-net credit.',
  'Discretionary discounts do not support retained-basket return recalculation.':
    'Discretionary discounts use original allocated credit only.',
  'Cannot combine automatic repricing with an override.':
    'Choose either automatic pricing or an override, not both.',
  'Live automatic comparison is available on preview only.':
    'Remove live comparison mode before saving.',
  'Check return source':
    'Choose an eligible delivered piece from this order before saving.',
  'Source order mismatch':
    'This return source belongs to another order. Refresh and review the order.',
  'No accepted replacement units':
    'Only accepted replacement pieces can open a new return or exchange.',
  'Return lineage depth exceeded':
    'This order has reached the maximum linked replacement chain limit.',
  'Child case depends on replacement outcome':
    'A later return depends on this replacement delivery. Earlier outcome facts stay locked.',
  'Replacement returns do not support promotional recalculation':
    'Replacement returns use their agreed replacement price only.',
}
export class Declined extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly resolved: boolean,
    readonly payload?: Record<string, unknown>,
  ) {
    super(message)
  }
}
export const signIn = ref(false)
let csrf = document.querySelector<HTMLMetaElement>(
  'meta[name="csrf-token"]',
)!.content
export async function verify() {
  const options = await (await post('/assertion/options')).json()
  const credential = await navigator.credentials.get({
    publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(options),
  })
  if (!(credential instanceof PublicKeyCredential)) throw new Error()
  const result = await post('/assertion', credential.toJSON())
  csrf = result.headers.get('X-CSRF-TOKEN')!
  document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content =
    csrf
}
export async function request<T>(
  task: string,
  data: unknown,
  operation = key(),
  zone?: string,
): Promise<T> {
  const response = await fetch('/desk/' + task, {
    method: 'POST',
    headers: {
      'X-CSRF-TOKEN': csrf,
      'Content-Type': 'application/json',
      Accept: 'application/json',
    },
    body: JSON.stringify({ data, key: operation, zone }),
    cache: 'no-store',
    redirect: 'error',
    signal: AbortSignal.timeout(25000),
  })
  if (response.status >= 500) throw new Error()
  const json = await response.json()
  if (!response.ok)
    throw new Declined(
      problems[json.reason] ||
        (typeof json.reason === 'string' && json.reason.trim() !== '' && [409, 422].includes(response.status)
          ? json.reason
          : (
              {
                401: 'Your session ended. Sign in again.',
                403: 'Verify your passkey and check whether access has changed.',
                419: 'Your session changed. Sign in and check the saved order.',
                404: 'This record is unavailable.',
                409: 'The details changed or stock is unavailable. Check the latest counts and review again.',
                422: 'Check the mobile number, quantities and required fields.',
                429: 'Please wait a minute and try again.',
              } as Record<number, string>
            )[response.status] || 'Unable to complete this action.'),
      response.status,
      [409, 422].includes(response.status) &&
        typeof json.reason === 'string' &&
        json.reason !== 'Retry key conflict',
      json,
    )
  return json
}
// Owner-only aggregate CSV; the browser saves it, nothing is cached.
export async function download(task: string, data: unknown) {
  const response = await fetch('/desk/' + task, {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', Accept: 'text/csv' },
    body: JSON.stringify({ data, key: key() }),
    cache: 'no-store',
    redirect: 'error',
    signal: AbortSignal.timeout(60000),
  })
  if (!response.ok) throw new Error()
  const name = /filename="([^"]+)"/.exec(response.headers.get('Content-Disposition') || '')?.[1] || 'inverno-insights.csv'
  const url = URL.createObjectURL(await response.blob())
  const a = Object.assign(document.createElement('a'), { href: url, download: name })
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
export function warn(message: string) {
  error.value = message
  void nextTick(() => document.getElementById('deskError')?.focus())
}
let retry: (() => void) | undefined
export function hold(action: () => void, message: string, auth = false) {
  locked.value = true
  signIn.value = auth
  retry = action
  warn(message)
}
export async function retryLast() {
  if (busy.value) return
  if (signIn.value) {
    busy.value = true
    try {
      // Bootstrap the current session without navigating away from the frozen request.
      const page = await fetch('/sign-in', {
        cache: 'no-store',
        redirect: 'error',
      })
      if (!page.ok) throw new Error()
      const meta = new DOMParser()
        .parseFromString(await page.text(), 'text/html')
        .querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
      if (!meta?.content) throw new Error()
      document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
      )!.content = meta.content
      await verify()
      signIn.value = false
    } catch {
      warn('Couldn’t verify your passkey. Keep this page open and try again.')
      return
    } finally {
      busy.value = false
    }
  }
  retry?.()
}
export async function run<T>(
  work: () => Promise<T>,
  done: (value: T) => void,
  write = false,
  onDeclined?: (e: Declined) => boolean | void,
) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  let result: T
  try {
    result = await work()
  } catch (e) {
    busy.value = false
    // A middleware refusal cannot settle an earlier ambiguous write.
    const declined = e instanceof Declined && e.resolved
    if (write && !declined) {
      hold(
        () => void run(work, done, true, onDeclined),
        (e instanceof Declined ? e.message + ' ' : '') +
          'No clear response. Retry this exact action before making other changes.',
        e instanceof Declined && [401, 403, 419].includes(e.status),
      )
    } else {
      locked.value = false
      retry = undefined
      if (e instanceof Declined && onDeclined?.(e) === true) return
      warn(
        e instanceof Declined
          ? e.message
          : 'Couldn’t connect. Check your connection and try again.',
      )
    }
    return
  }
  busy.value = locked.value = false
  retry = undefined
  done(result)
}
export function save<T>(
  task: string,
  data: unknown,
  done: (result: T) => void,
  zone?: string,
  onDeclined?: (e: Declined) => boolean | void,
) {
  if (locked.value) return
  const operation = key(),
    snapshot = JSON.parse(JSON.stringify(data))
  return run(() => request<T>(task, snapshot, operation, zone), done, true, onDeclined)
}

export function poisha(text: string) {
  const match = /^(\d{1,14})(?:\.(\d{1,2}))?$/.exec(text)
  if (!match) return null
  const n = Number(match[1] + (match[2] || '').padEnd(2, '0'))
  return Number.isSafeInteger(n) ? n : null
}

export function financialChange(
  order: Order,
  command: object,
  done: () => void,
) {
  if (locked.value) return
  const operation = key()
  const data = JSON.parse(JSON.stringify(command))
  return run(
    async () => {
      const result = await request<{
        reference: string
        finance: number
        entry: number
      }>('change', data, operation)
      if (
        result.reference !== order.reference ||
        result.finance !== order.finance + 1 ||
        !Number.isSafeInteger(result.entry) ||
        result.entry < 2
      )
        throw new Error()
    },
    done,
    true,
  )
}
