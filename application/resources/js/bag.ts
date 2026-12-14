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
export type Collection = { pieces: Piece[]; fees: number[]; open: boolean }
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
