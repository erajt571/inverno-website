import './edition.css'
import './shop.css'
import './shopping.css'
import './guest.css'
import { bag, saveBag, node, line, money, range } from './bag'

const find = <T extends HTMLElement = HTMLElement>(id: string) =>
  document.getElementById(id) as T
const csrf = document.querySelector<HTMLMetaElement>(
  'meta[name="csrf-token"]',
)!.content
const post = (url: string, body: string) =>
  fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
    body,
    cache: 'no-store',
    referrer: '',
    signal: AbortSignal.timeout(20000),
  })
const receipt = () => location.replace('/receipt')
const screen = document.body.dataset.screen
window.addEventListener('pageshow', (e) => {
  if (e.persisted) location.reload()
})

type Quote = {
  lines: {
    name: string
    colour: string | null
    size: string | null
    quantity: number
    line_total: number
  }[]
  fingerprint: string
  terms: {
    terms: string
    delivery_agreed: boolean
    subtotal: number
    fee_min: number
    fee_max: number
    total_min: number
    total_max: number
  }
}
function checkout(form: HTMLFormElement) {
  const contents = () => bag().map(({ sku, quantity }) => ({ sku, quantity }))
  const items = contents()
  let submitted: string | undefined
  const field = (key: string) =>
    form.elements.namedItem('contact[' + key + ']') as HTMLInputElement
  const place = find<HTMLButtonElement>('place')
  const agree = form.elements.namedItem('agree') as HTMLInputElement
  const message = find('message'),
    summary = find('quotation')
  const retry = find<HTMLButtonElement>('retry')
  const quick = form.querySelector<HTMLAnchorElement>('.quickTotal')!
  let current: Quote | undefined,
    version = 0,
    timer = 0,
    submitting = false
  function clear() {
    version++
    clearTimeout(timer)
    agree.checked = false
    agree.disabled = place.disabled = retry.hidden = true
    current = undefined
    quick.hidden = true
    message.textContent = ''
  }
  function explain(text: string, action?: () => void) {
    message.textContent = text
    retry.hidden = !action
    if (action) retry.onclick = action
  }
  function display(quote: Quote) {
    current = quote
    const t = quote.terms
    summary.replaceChildren()
    for (const item of quote.lines) {
      const row = node('div', '', 'quotedPiece')
      line(row, item.name + ' × ' + item.quantity, money(item.line_total))
      row.append(
        node('small', [item.colour, item.size].filter(Boolean).join(' · ')),
      )
      summary.append(row)
    }
    line(summary, 'Subtotal', money(t.subtotal))
    line(summary, 'Delivery', range(t.fee_min, t.fee_max))
    line(
      summary,
      t.delivery_agreed ? 'Total' : 'Estimated total',
      range(t.total_min, t.total_max),
      'total',
    )
    quick.hidden = false
    quick.textContent =
      (t.delivery_agreed ? 'Total' : 'Estimated total') +
      '  ·  ' +
      range(t.total_min, t.total_max) +
      '  ↓'
    summary.append(node('p', t.terms, 'note'))
    if (!t.delivery_agreed)
      summary.append(
        node(
          'p',
          'We’ll agree the delivery fee with you before confirmation.',
          'note',
        ),
      )
    agree.checked = false
    agree.disabled = place.disabled = false
  }
  const same = () => JSON.stringify(items) === JSON.stringify(contents())
  async function refresh() {
    const ticket = version
    summary.textContent = 'Checking your pieces…'
    if (!items.length || !same()) {
      summary.textContent = items.length
        ? 'Your bag changed. Reload to review it.'
        : 'Your bag is empty.'
      return
    }
    try {
      const result = await post(
        '/checkout/quote',
        JSON.stringify({
          items,
          district: field('district').value,
          area: field('area').value,
        }),
      )
      const data = await result.json()
      if (ticket !== version) return
      if (result.ok) display(data)
      else if ([409, 422].includes(result.status)) {
        summary.textContent =
          'A piece or quantity is unavailable. Please review your bag.'
        const back = node('a', 'Edit bag ↗', 'link')
        back.href = '/shop#bag'
        summary.append(back)
      } else throw new Error()
    } catch {
      if (ticket !== version) return
      summary.textContent = ''
      explain('We couldn’t check this quotation. Try again shortly.', () => {
        clear()
        void refresh()
      })
    }
  }
  function revise() {
    if (submitting) return
    clear()
    summary.textContent = 'Checking delivery…'
    timer = window.setTimeout(refresh, 450)
  }
  form.hidden = false
  field('area').oninput = field('district').oninput = revise
  window.addEventListener('storage', () => {
    if (!same()) revise()
  })
  clear()
  void refresh()
  function busy(active: boolean) {
    submitting = active
    form
      .querySelectorAll<HTMLInputElement>('input,textarea')
      .forEach((el) => (el.disabled = active))
    place.disabled = active
    place.textContent = active ? 'Submitting…' : 'Submit order ↗'
  }
  async function send(bytes: string) {
    busy(true)
    explain('')
    try {
      const result = await post('/checkout', bytes)
      if (result.ok) {
        receipt()
        return
      }
      if (result.status >= 500) throw new Error()
      if (result.status === 419) {
        explain(
          'This checkout expired or another tab started an order. Check your receipt or contact us before ordering again.',
          receipt,
        )
        retry.textContent = 'Check receipt'
        return
      }
      const data = await result.json()
      busy(false)
      if (result.status === 409 && data.quote) {
        display(data.quote)
        explain(
          'Your quotation changed. Review the new details and agree again.',
        )
      } else if (result.status === 409 && data.unavailable) {
        clear()
        summary.replaceChildren()
        const edit = node('a', 'Edit bag ↗', 'link')
        edit.href = '/shop#bag'
        summary.append(edit)
        explain(
          'Your selection is no longer available. Review your bag or check again.',
          () => {
            clear()
            void refresh()
          },
        )
      } else if (result.status === 409 || result.status === 403) {
        clear()
        explain('Check your receipt before ordering again.', receipt)
        retry.textContent = 'Check receipt'
      } else if (result.status === 422) {
        explain(
          'Check your name, Bangladesh mobile number and delivery address.',
        )
      } else if (result.status === 429)
        explain('Please wait a minute before trying again.')
      else
        explain(
          'This checkout expired. Reload and check for a receipt before trying again.',
        )
    } catch {
      // Preserve exactly the same bytes until delivery is known. A reload
      // checks for a committed operation before it even requests a quote.
      place.textContent = 'Awaiting receipt'
      explain(
        'We lost the response. Retry safely with the same order or reload to check your receipt.',
        () => void send(bytes),
      )
    }
  }
  form.onsubmit = (e) => {
    e.preventDefault()
    if (submitting || !current || !agree.checked) return
    if (!same()) {
      revise()
      return
    }
    const contact = Object.fromEntries(
      ['name', 'phone', 'district', 'area', 'address', 'note'].map((k) => [
        k,
        field(k).value,
      ]),
    )
    if (
      !/^(?:[+]880|0)1[3-9][0-9]{8}$/.test(
        contact.phone.replace(/[ ()\s-]/g, ''),
      )
    ) {
      explain('Use a Bangladesh mobile number starting with 01 or +8801.')
      field('phone').focus()
      return
    }
    // No proof, address, quote or bearer goes into browser storage.
    if (
      bag().some((row) => 'submitted' in row && row.submitted !== submitted) &&
      !confirm(
        'This bag may have been submitted. Check your saved link or contact us first. Submit as a new order?',
      )
    )
      return
    const bagRevision = crypto.randomUUID()
    if (!saveBag(items, bagRevision)) {
      explain('Please enable browser storage before submitting your order.')
      return
    }
    submitted = bagRevision
    void send(
      JSON.stringify({
        items,
        contact,
        bagRevision,
        fingerprint: current.fingerprint,
        agreed: true,
      }),
    )
  }
}
const form = find<HTMLFormElement>('checkout')
if (form && form.hidden) checkout(form)
if (screen === 'receipt') {
  const rows = bag()
  const revision =
    document.querySelector<HTMLElement>('[data-bag]')?.dataset.bag
  if (
    revision &&
    rows.length &&
    rows.every((row) => 'submitted' in row && row.submitted === revision)
  )
    saveBag([])
  history.replaceState(null, '', '/receipt')
  const copy = find<HTMLButtonElement>('copy')
  const input = find<HTMLInputElement>('privateLink')
  copy.hidden = false
  copy.onclick = async () => {
    try {
      await navigator.clipboard.writeText(input.value)
      find('copied').textContent = 'Link copied. Keep it somewhere private.'
    } catch {
      input.select()
      find('copied').textContent =
        'Copy the selected link and save it privately.'
    }
  }
}
const next = find<HTMLFormElement>('restart')
if (next)
  next.onsubmit = async (e) => {
    e.preventDefault()
    try {
      const result = await post('/checkout/next', '{}')
      if (result.ok) {
        location.replace('/checkout')
        return
      }
    } catch {}
    next.querySelector('button')!.textContent =
      'Couldn’t start a new order. Try again.'
  }
const redeem = find<HTMLFormElement>('redeem')
if (redeem) {
  const code = location.hash.slice(1)
  history.replaceState(null, '', '/order')
  async function openOrder(code: string) {
    const button = redeem.querySelector('button')!
    button.disabled = true
    try {
      const result = await post('/order', JSON.stringify({ code }))
      if (result.ok) {
        location.replace('/order/status')
        return
      }
      if (result.status === 429)
        find('invalid').textContent = 'Please wait a minute and try again.'
    } catch {
      find('invalid').textContent =
        'Couldn’t connect. Open your saved link to try again.'
    }
    button.disabled = false
    find('invalid').hidden = false
  }
  redeem.onsubmit = (e) => {
    e.preventDefault()
    const field = redeem.elements.namedItem('code') as HTMLInputElement
    void openOrder(field.value)
    field.value = ''
  }
  // A saved replacement can open on the existing clean recovery page.
  window.addEventListener('hashchange', () => {
    const replacement = location.hash.slice(1)
    history.replaceState(null, '', '/order')
    if (replacement) void openOrder(replacement)
  })
  if (code) void openOrder(code)
}
