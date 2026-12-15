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
}
export type Quote = { price: import('../bag').Scenario[]; lines: Line[]; terms: Terms; fingerprint: string }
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
}
export type ReturnItem = {
  line: number
  sku: number
  quantity: number
  received: number
  sellable: number
  damaged: number
  lost: number
}
export type ServiceCase = {
  history: { step: string; created_at: string; gross: number | null }[]
  number: number
  stage: string
  reason: string
  source: string
  items: ReturnItem[]
  back: ReturnItem[]
  credit: number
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
  resolved: 'Resolved',
}
export type Order = Header & {
  price: Quote['price']
  choices?: Stock[]
  replacementBalances?: Record<number, Balance>
  balance: Amounts & {
    ordinaryRefund: number
    dependent: boolean
    cases: ServiceCase[]
    eligible: Record<number, Record<string, number>>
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
}
class Declined extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly resolved: boolean,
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
        (
          {
            401: 'Your session ended. Sign in again.',
            403: 'Verify your passkey and check whether access has changed.',
            419: 'Your session changed. Sign in and check the saved order.',
            404: 'This record is unavailable.',
            409: 'The details changed or stock is unavailable. Check the latest counts and review again.',
            422: 'Check the mobile number, quantities and required fields.',
            429: 'Please wait a minute and try again.',
          } as Record<number, string>
        )[response.status] ||
        'Unable to complete this action.',
      response.status,
      [409, 422].includes(response.status) &&
        typeof json.reason === 'string' &&
        json.reason !== 'Retry key conflict',
    )
  return json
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
        () => void run(work, done, true),
        (e instanceof Declined ? e.message + ' ' : '') +
          'No clear response. Retry this exact action before making other changes.',
        e instanceof Declined && [401, 403, 419].includes(e.status),
      )
    } else {
      locked.value = false
      retry = undefined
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
) {
  if (locked.value) return
  const operation = key(),
    snapshot = JSON.parse(JSON.stringify(data))
  return run(() => request<T>(task, snapshot, operation, zone), done, true)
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
