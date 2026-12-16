export type Item = { sku: number; quantity: number }
export type Variant = {
  sku: number
  colour: string
  size: string
  photo: string
  status: string
}
export type Piece = {
  name: string
  url: string
  price: number
  variants: Variant[]
}
export type SelectedOffer = {
  campaign: number
  version: number
  name?: string | null
  type: string
  scope: string
  repetitions: number
  discount: number
  coupon: boolean
}
export type ScenarioLine = {
  sku: number
  edition: number
  qty: number
  gross: number
  discount: number
  net: number
}
export type CustomerOffer = {
  label: string
  scope: string
  discount: number
  repetitions: number
  coupon: boolean
}
export type Scenario = {
  campaign: number | null
  campaigns?: number[]
  version: number | null
  selected?: SelectedOffer[]
  lines?: ScenarioLine[]
  offers?: CustomerOffer[]
  coupon: boolean
  discount: number
  delivery: number
  gross_fee: number
  net: number
  fee: number
  total: number
  units: { sku: number; edition: number; qty: number; price: number; extra: number }[]
}
export function savings(parent: HTMLElement, price: Scenario[]) {
  if (!price.some((p) => p.campaign || p.discount > 0 || p.delivery > 0)) return
  const values = price.map((p) => p.discount + p.delivery)
  const diff =
    price.length === 2 &&
    JSON.stringify(price[0].campaigns ?? [price[0].campaign]) !==
      JSON.stringify(price[1].campaigns ?? [price[1].campaign])
  if (!diff && price[0].offers?.length) {
    for (const offer of price[0].offers) {
      const title =
        offer.label + (offer.repetitions > 1 ? ' · ' + offer.repetitions + '×' : '')
      line(parent, title, '−' + money(offer.discount), 'offerRow')
    }
  }
  line(parent, 'You save', range(Math.min(...values), Math.max(...values)))
  if (diff) {
    parent.append(node('small', 'The best offer depends on your delivery area.'))
  } else {
    if (price[0].discount > 0) line(parent, 'After discount', money(price[0].net))
    if (price[0].delivery > 0)
      parent.append(
        node('small', 'Delivery savings of ' + money(price[0].delivery) + ' are included below.'),
      )
  }
  parent.append(
    node('p', 'Limited offers are secured at confirmation, subject to availability.', 'note'),
  )
}
export function showGuidance(parent: HTMLElement, guidance?: string[]) {
  if (!guidance?.length) return
  for (const text of guidance) {
    parent.append(node('p', text, 'note offerHint'))
  }
}
export type Collection = { csrf?: string; pieces: Piece[]; fees: number[]; open: boolean }
// Existing basket validation bound, independent of inventory.
export const maxUnits = 9999
const bagKey = 'inverno.bag'
export function read<T>(key: string, valid: (v: T) => boolean): T[] {
  try {
    const value = JSON.parse(localStorage.getItem(key) || '[]')
    if (Array.isArray(value) && value.every((v) => v && valid(v))) return value
  } catch {}
  return []
}
export function store(key: string, rows: unknown[]) {
  try {
    localStorage.setItem(key, JSON.stringify(rows))
    return true
  } catch {
    return false
  }
}
export function bag() {
  return read<Item>(
    bagKey,
    (v) =>
      Number.isSafeInteger(v.sku) &&
      v.sku > 0 &&
      Number.isInteger(v.quantity) &&
      v.quantity > 0 &&
      v.quantity <= maxUnits,
  )
}
export function saveBag(rows: Item[], submitted?: string) {
  return (
    rows.length <= 100 &&
    rows.reduce((n, v) => n + v.quantity, 0) <= maxUnits &&
    store(
      bagKey,
      rows.map(({ sku, quantity }) => ({ sku, quantity, submitted })),
    )
  )
}
export function decimal(amount: number) {
  if (!Number.isSafeInteger(amount) || amount < 0) throw new RangeError()
  const digits = String(amount).padStart(3, '0')
  return digits.slice(0, -2) + (amount % 100 ? '.' + digits.slice(-2) : '')
}
export const money = (amount: number) =>
  '৳' + decimal(amount).replace(/\B(?=(\d{3})+(?!\d))/g, ',')
export const range = (a: number, b: number) =>
  money(Math.min(a, b)) + (a === b ? '' : ' – ' + money(Math.max(a, b)))
export function node<K extends keyof HTMLElementTagNameMap>(
  tag: K,
  value = '',
  style = '',
) {
  const el = document.createElement(tag)
  if (value) el.textContent = value
  if (style) el.className = style
  return el
}
export function line(
  parent: HTMLElement,
  label: string,
  amount: string,
  style = '',
) {
  const row = node('div', '', 'sumRow ' + style)
  row.append(node('span', label), node('span', amount))
  parent.append(row)
}
export const choice = (v: Variant) =>
  [v.colour, v.size].filter(Boolean).join(' · ') || 'Single option'
export function productUrl(url: string, colour: string) {
  return url + (colour ? '?colour=' + encodeURIComponent(colour) : '')
}
