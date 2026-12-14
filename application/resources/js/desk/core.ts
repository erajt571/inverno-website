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
export type Quote = { lines: Line[]; terms: Terms; fingerprint: string }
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
  created_at: string
  possible_duplicate: boolean
}
export type Row = Header & {
  name: string
  total_min: number
  total_max: number
  delivery_agreed: boolean
}
export type Order = Header & {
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
  tracking: string
  handed_over: boolean
  exception: string
  manual: boolean
  exception_verified: boolean
}
export const parcel = (): Parcel => ({
  tracking: '',
  manual: false,
  handed_over: false,
  exception: '',
  exception_verified: false,
})
export const handover = (p: Parcel) => ({
  handed_over: p.handed_over,
  ...(p.manual
    ? { exception: p.exception, exception_verified: p.exception_verified }
    : { tracking: p.tracking }),
})
export const variant = (line: Variant) =>
  [line.colour, line.size, line.kind === 'set' ? 'Set' : '']
    .filter(Boolean)
    .join(' · ') || 'Single option'
export const short = (o: Header) => '#' + o.reference.slice(0, 8).toUpperCase()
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
  'Stale order': 'This order changed. Refresh and review the latest details.',
  'Review changed terms':
    'Prices or delivery terms changed. Review the order again.',
  'Stock shortage or unverified mapping':
    'Stock needs attention. Check the reserved items before packing or dispatch.',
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
class Declined extends Error {}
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
    )
  return json
}
export function warn(message: string) {
  error.value = message
  void nextTick(() => document.getElementById('deskError')?.focus())
}
let retry: (() => void) | undefined
export function retryLast() {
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
    locked.value = write && !(e instanceof Declined)
    retry = locked.value ? () => void run(work, done, write) : undefined
    warn(
      e instanceof Declined
        ? e.message
        : locked.value
          ? 'No clear response. Retry this exact action to check the result before making other changes.'
          : 'Couldn’t connect. Check your connection and try again.',
    )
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
  const operation = key(),
    snapshot = JSON.parse(JSON.stringify(data))
  return run(() => request<T>(task, snapshot, operation, zone), done, true)
}
