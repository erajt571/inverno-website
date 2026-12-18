import './edition.css'
import './shop.css'
import './shopping.css'
import './guest.css'
import { bag, saveBag, node, line, money, range, savings, showGuidance, type Scenario } from './bag'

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
    redirect: 'error',
    referrer: '',
    signal: AbortSignal.timeout(20000),
  })
const receipt = () => location.replace('/receipt')
// Only a non-authorizing bag UUID survives navigation. Edits detach the
// selections from the receipt, but must not erase the outstanding warning.
const marker = 'inverno.submission'
function withBag(action: () => void | Promise<void>) {
  return navigator.locks
    ? navigator.locks.request('inverno.bag', action)
    : action()
}
const screen = document.body.dataset.screen
window.addEventListener('pageshow', (e) => {
  if (e.persisted) location.reload()
})

type Quote = {
  price: Scenario[]
  guidance?: string[]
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
  const checkReceipt = find('checkReceipt')
  let previous: string | null
  try {
    previous = localStorage.getItem(marker)
  } catch {
    previous = null
  }
  const field = (key: string) =>
    form.elements.namedItem('contact[' + key + ']') as HTMLInputElement
  const coupon = find<HTMLInputElement>('coupon')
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
    retry.textContent = 'Try again'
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
    if (coupon.value.trim())
      summary.append(node('p', quote.price.some((p) => p.coupon)
        ? 'Coupon applied where it saves you the most.'
        : 'Coupon not applied. Your best available price is shown.', 'note'))
    savings(summary, quote.price)
    showGuidance(summary, quote.guidance)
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
    if (!coupon.checkValidity()) {
      summary.textContent = 'Use letters, numbers, a dash or underscore for the coupon.'
      return
    }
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
          coupon: coupon.value,
          district: field('district').value,
          area: field('area').value,
        }),
      )
      const data = await result.json()
      if (ticket !== version) return
      if (result.ok) display(data)
      else if (data.paused) {
        summary.textContent = ''
        explain('Checkout is paused. Your bag is saved.', () => {
          clear()
          void refresh()
        })
      } else if (result.status === 419) {
        summary.textContent = ''
        checkReceipt.hidden = false
        explain(
          'This checkout expired or changed in another tab. Check your receipt before starting again.',
        )
      } else if ([409, 422].includes(result.status)) {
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
  // P6 CR-06: ask for an area only when the chosen district lists areas.
  const district = field('district') as unknown as HTMLSelectElement
  const area = field('area') as unknown as HTMLSelectElement
  const groups = [...area.querySelectorAll('optgroup')]
  function areas() {
    const group = groups.find((g) => g.label === district.value)
    const options = group ? [...group.children].map((o) => o.cloneNode(true)) : []
    const keep = area.value
    area.replaceChildren(new Option('Choose area', ''), ...options)
    area.value = options.some((o) => (o as HTMLOptionElement).value === keep) ? keep : ''
    area.required = !!group
    find('areaField').hidden = !group
  }
  areas()
  coupon.oninput = area.oninput = revise
  district.oninput = () => {
    areas()
    revise()
  }
  window.addEventListener('storage', () => {
    if (!same()) revise()
  })
  clear()
  void refresh()
  function busy(active: boolean) {
    submitting = active
    form
      .querySelectorAll<HTMLInputElement>('input,textarea,select')
      .forEach((el) => (el.disabled = active))
    place.disabled = active
    place.textContent = active ? 'Submitting…' : 'Submit order ↗'
  }
  function resolved(id: string) {
    void withBag(() => {
      if (localStorage.getItem(marker) === id) {
        localStorage.removeItem(marker)
        previous = null
      }
      const rows = bag()
      if (
        rows.length &&
        rows.every((r) => 'submitted' in r && r.submitted === id)
      )
        saveBag(rows)
    })
  }
  async function send(bytes: string, id: string) {
    busy(true)
    explain('')
    try {
      const result = await post('/checkout', bytes)
      if (result.status === 204) return receipt()
      const data = await result.json()
      if (data.withdrawn || data.conflict) return receipt()
      // Only explicit application responses from inside the operation are
      // authoritative. A proxy failure or middleware refusal proves nothing.
      if (result.status === 503 && data.paused) {
        resolved(id)
        busy(false)
        explain(
          'Checkout is paused. This order was not placed. Try again later.',
        )
      } else if (result.status === 419 && data.expiring) {
        resolved(id)
        checkReceipt.hidden = false
        place.textContent = 'Checkout expiring'
        explain(
          'No new order was placed. Wait five minutes and check your receipt before restarting.',
        )
      } else if (result.status === 409 && data.quote) {
        resolved(id)
        busy(false)
        display(data.quote)
        explain(
          'Your quotation changed. Review the new details and agree again.',
        )
      } else if (result.status === 409 && data.unavailable) {
        resolved(id)
        busy(false)
        clear()
        summary.replaceChildren()
        const edit = node('a', 'Edit bag ↗', 'link')
        edit.href = '/shop#bag'
        summary.append(edit)
        explain(
          'Your selection is no longer available. Review your bag or check again.',
          refresh,
        )
      } else if (result.status === 422 && data.invalid) {
        resolved(id)
        busy(false)
        explain(
          'Check your name, Bangladesh mobile number and delivery address.',
        )
      } else if (result.status === 429) {
        uncertain('Please wait a minute. The result is still unknown.')
      } else if (result.status === 419 || result.status === 403) {
        uncertain(
          'This checkout expired or changed. Check your receipt or contact us before ordering again.',
        )
      } else throw new Error()
    } catch {
      uncertain(
        'We lost the response. Retry safely with the same order or check your receipt.',
      )
    }
    function uncertain(text: string) {
      place.textContent = 'Awaiting receipt'
      checkReceipt.hidden = false
      explain(text, () => void send(bytes, id))
      retry.textContent = 'Retry safely'
    }
  }
  form.onsubmit = async (e) => {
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
    const fingerprint = current.fingerprint
    busy(true)
    explain('')
    try {
      const check = await post('/checkout/check', '{}')
      if (check.status !== 204) {
        const data = await check.json()
        if (data.committed) return receipt()
        busy(false)
        checkReceipt.hidden = false
        explain(
          data.paused
            ? 'Checkout is paused. Try again later.'
            : data.expiring
              ? 'Checkout expires shortly. Wait five minutes and check your receipt before restarting.'
              : check.status === 419
                ? 'This checkout expired or changed. Check your receipt before starting again.'
                : 'Please wait a minute and try again. No order was sent.',
        )
        return
      }
      await withBag(() => {
        if (!same()) {
          busy(false)
          revise()
          return
        }
        const outstanding = localStorage.getItem(marker)
        if (outstanding && outstanding !== previous) {
          busy(false)
          checkReceipt.hidden = false
          explain(
            'Another tab submitted an order. Check your receipt before starting again.',
          )
          return
        }
        const prior = outstanding || bag().some((r) => 'submitted' in r)
        if (
          prior &&
          !confirm(
            'A previous submission may still be pending. Check your receipt or contact us first. Have you verified it and want a different order?',
          )
        ) {
          busy(false)
          checkReceipt.hidden = false
          explain('Check your receipt before ordering again.')
          return
        }
        const bagRevision = crypto.randomUUID()
        localStorage.setItem(marker, bagRevision)
        previous = bagRevision
        if (!saveBag(items, bagRevision)) throw new Error()
        void send(
          JSON.stringify({
            items,
            contact,
            bagRevision,
            coupon: coupon.value,
            fingerprint,
            agreed: true,
          }),
          bagRevision,
        )
      })
    } catch {
      busy(false)
      explain(
        'Couldn’t verify checkout. Check browser storage and your connection. No order was sent.',
      )
    }
  }
}
const form = find<HTMLFormElement>('checkout')
if (form && form.hidden) checkout(form)
if (screen === 'receipt') {
  void withBag(() => {
    const rows = bag()
    const revision =
      document.querySelector<HTMLElement>('[data-bag]')?.dataset.bag
    if (!revision) return
    if (
      rows.length &&
      rows.every((row) => 'submitted' in row && row.submitted === revision)
    )
      saveBag([])
    try {
      if (localStorage.getItem(marker) === revision)
        localStorage.removeItem(marker)
    } catch {}
  })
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
