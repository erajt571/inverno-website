import {
  bag,
  maxUnits,
  savings,
  showGuidance,
  type Scenario,
  saveBag,
  store,
  read,
  node,
  line,
  choice,
  productUrl,
  money,
  range,
  type Collection,
  type Variant,
} from './bag'

const savedKey = 'inverno.favourites'
const saved = () =>
  read<{ url: string; colour: string }>(
    savedKey,
    (v) => typeof v.url === 'string' && typeof v.colour === 'string',
  )
const change = (action: () => void, label: string, text: string) => {
  const button = node('button', text)
  button.setAttribute('aria-label', label)
  button.onclick = action
  return button
}
export function updateTools() {
  const count = bag().reduce((n, row) => n + row.quantity, 0)
  const badge = document.querySelector<HTMLElement>('[data-count]')!
  badge.textContent = count
    ? String(Math.min(99, count)) + (count > 99 ? '+' : '')
    : ''
  badge.parentElement!.setAttribute(
    'aria-label',
    'Shopping bag, ' + count + ' items',
  )
  document
    .querySelector('[data-panel="favourites"]')
    ?.classList.toggle('filled', saved().length > 0)
}
export function shopping(root: HTMLElement, open: (name: string) => void) {
  const box = root.querySelector<HTMLElement>('.purchase')
  if (!box) return
  box.hidden = false
  const url = root.dataset.piecePage!
  const find = (key: string) =>
    box.querySelector<HTMLButtonElement>('[data-' + key + ']')!
  const add = find('add'),
    save = find('save'),
    plus = find('plus'),
    minus = find('minus')
  const status = root.querySelector<HTMLElement>('.status')!
  const full = root.querySelector<HTMLAnchorElement>('[data-full]')!
  if (!root.closest('dialog')) full.hidden = true
  return (colour: string, selected?: HTMLElement) => {
    let quantity = 1
    const sku = Number(selected?.dataset.sku)
    const same = (v: { url: string; colour: string }) =>
      v.url === url && v.colour === colour
    full.href = productUrl(url, colour)
    status.textContent = ''
    const sync = () => {
      const remaining =
        maxUnits - bag().reduce((sum, row) => sum + row.quantity, 0)
      const has = saved().some(same)
      save.textContent = has ? 'Remove from favourites' : 'Save to favourites'
      save.setAttribute('aria-pressed', String(has))
      minus.disabled = quantity <= 1
      plus.disabled = !selected || quantity >= remaining
      add.disabled = !selected || quantity > remaining
      box.querySelector('output')!.textContent = String(quantity)
      add.textContent = selected
        ? remaining < 1
          ? 'Bag is full'
          : 'Add to bag'
        : root.querySelector('[data-option]:not([hidden]):enabled')
          ? 'Choose an option'
          : 'Unavailable'
      if (selected)
        status.textContent =
          quantity > remaining ? 'Reduce the quantity or edit your bag.' : ''
    }
    sync()
    minus.onclick = () => {
      quantity--
      sync()
    }
    plus.onclick = () => {
      quantity++
      sync()
    }
    save.onclick = () => {
      const rows = saved()
      if (
        !store(
          savedKey,
          rows.some(same)
            ? rows.filter((v) => !same(v))
            : [...rows, { url, colour }],
        )
      ) {
        status.textContent = 'Enable browser storage to keep favourites.'
        return
      }
      sync()
      updateTools()
    }
    find('share').onclick = async () => {
      try {
        if (navigator.share) await navigator.share({ url: full.href })
        else {
          await navigator.clipboard.writeText(full.href)
          status.textContent = 'Product link copied.'
        }
      } catch (e) {
        if ((e as Error).name !== 'AbortError')
          status.textContent = 'Copy the product address from your browser.'
      }
    }
    add.onclick = () => {
      sync()
      if (add.disabled) return
      const items = bag()
      const row = items.find((v) => v.sku === sku)
      if (row) row.quantity += quantity
      else items.push({ sku, quantity })
      if (!saveBag(items)) {
        status.textContent =
          'Could not save. Check browser storage or reduce the bag.'
        return
      }
      updateTools()
      quantity = 1
      sync()
      open('bag')
    }
  }
}

export async function panel(
  content: HTMLElement,
  name: string,
  current: () => boolean,
) {
  let catalogue: Collection
  const isBag = name === 'bag'
  try {
    const result = await fetch('/bag', { cache: 'no-store', headers: isBag ? { 'X-Bag-Quote': '1' } : {} })
    if (!result.ok) throw new Error()
    catalogue = await result.json()
  } catch {
    if (current())
      content.replaceChildren(
        node('p', 'We couldn’t check availability.'),
        change(
          () => void panel(content, name, current),
          'Try again',
          'Try again ↗',
        ),
      )
    return
  }
  const items = bag().map(({ sku, quantity }) => ({ sku, quantity })),
    favourites = saved()
  const rows = isBag ? items : favourites
  const list = node('div', '', 'selection')
  const feedback = node('p', '', 'note')
  feedback.setAttribute('role', 'status')
  function render(focus?: string) {
    if (!current()) return
    const title = node('h2', isBag ? 'Your ' : '')
    title.append(node('i', isBag ? 'bag.' : 'Favourites.'))
    list.replaceChildren(
      title,
      node(
        'p',
        isBag
          ? 'Saved on this browser. Stock is checked again at checkout.'
          : 'Kept on this browser. Choose a piece to see its options.',
        'note',
      ),
    )
    const full = items.reduce((sum, row) => sum + row.quantity, 0) >= maxUnits
    let subtotal = 0,
      valid = true
    const controls: HTMLElement[] = []
    function edit(i: number, action: string, sku?: number, quantity?: number) {
      if (
        isBag &&
        JSON.stringify(items) !==
          JSON.stringify(bag().map(({ sku, quantity }) => ({ sku, quantity })))
      ) {
        feedback.textContent =
          'Your bag changed in another tab. Reopen it to review.'
        return
      }
      const before = structuredClone(items)
      const prior = favourites.slice()
      if (sku && quantity) {
        const other = items.find((v, j) => j !== i && v.sku === sku)
        if (other) {
          other.quantity += quantity
          items.splice(i, 1)
        } else items[i] = { sku, quantity }
      } else rows.splice(i, 1)
      if (!(isBag ? saveBag(items) : store(savedKey, favourites))) {
        items.splice(0, items.length, ...before)
        favourites.splice(0, favourites.length, ...prior)
        feedback.textContent =
          'Changes could not be saved. Check your browser storage or bag size.'
        render()
        return
      }
      updateTools()
      feedback.textContent = sku ? 'Bag updated.' : 'Removed.'
      render(action + '-' + Math.min(i, rows.length - 1))
    }
    rows.forEach((_, i) => {
      const item = items[i],
        fav = favourites[i]
      const piece = catalogue.pieces.find((p) =>
        isBag ? p.variants.some((v) => v.sku === item.sku) : p.url === fav.url,
      )
      const variant = piece?.variants.find((v) =>
        isBag ? v.sku === item.sku : v.colour === fav.colour,
      )
      const row = node('section', '', 'bagLine')
      const info = node('div')
      const title = piece?.name || 'No longer listed'
      const link = node('a', title, 'pieceTitle')
      if (piece) link.href = productUrl(piece.url, variant?.colour || '')
      info.append(link)
      if (variant?.photo) {
        const photo = node('img')
        photo.alt = ''
        photo.src = variant.photo
        row.append(photo)
      }
      if (piece && variant) {
        const count = isBag ? item.quantity : 1
        if (isBag) {
          const select = node('select')
          select.setAttribute('aria-label', 'Choose option for ' + title)
          piece.variants.forEach((v: Variant) => {
            const option = node(
              'option',
              choice(v) + (v.status === 'Available' ? '' : ' · ' + v.status),
            )
            option.value = String(v.sku)
            option.selected = v.sku === variant.sku
            option.disabled = v.status !== 'Available'
            select.append(option)
          })
          select.onchange = () => edit(i, 'select', Number(select.value), count)
          select.id = 'select-' + i
          info.append(select)
          const step = node('div', '', 'stepper')
          const less = change(
            () => edit(i, 'minus', item.sku, count - 1),
            'Decrease quantity for ' + title,
            '−',
          )
          const more = change(
            () => edit(i, 'plus', item.sku, count + 1),
            'Increase quantity for ' + title,
            '+',
          )
          less.id = 'minus-' + i
          more.id = 'plus-' + i
          less.disabled = count <= 1
          more.disabled = full || variant.status !== 'Available'
          step.append(less, node('output', String(count)), more)
          info.append(step)
          if (variant.status !== 'Available' || piece.price % 100) {
            valid = false
            info.append(
              node(
                'p',
                variant.status !== 'Available'
                  ? variant.status
                  : 'Price needs review',
                'warning',
              ),
            )
          }
          subtotal += piece.price * count
        } else {
          info.append(
            node(
              'p',
              [
                variant.colour,
                piece.variants.some(
                  (v) =>
                    v.colour === variant.colour && v.status === 'Available',
                )
                  ? 'View piece ↗'
                  : 'Unavailable',
              ]
                .filter(Boolean)
                .join(' · '),
              'note',
            ),
          )
        }
        row.append(info, node('span', money(piece.price * count), 'amount'))
      } else {
        valid = false
        info.append(node('p', 'Unavailable', 'warning'))
        row.append(info)
      }
      const remove = change(
        () => edit(i, 'remove'),
        'Remove ' + title,
        'Remove',
      )
      remove.id = 'remove-' + i
      remove.className = 'textAction'
      controls.push(remove)
      row.append(remove)
      list.append(row)
    })
    list.append(feedback)
    if (isBag && rows.length) {
      const summary = node('div', '', 'bagFoot')
      if (valid) {
        line(summary, 'Subtotal', money(subtotal))
        const estimate = node('div')
        summary.append(estimate)
        if (catalogue.open && catalogue.csrf) {
          estimate.textContent = 'Checking offers and delivery…'
          void fetch('/checkout/quote', {
            method: 'POST',
            cache: 'no-store',
            referrer: '',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': catalogue.csrf },
            body: JSON.stringify({ items }),
            signal: AbortSignal.timeout(15000),
          }).then(async (response) => {
            if (!response.ok) throw new Error()
            const {
              price,
              terms,
              guidance,
            }: {
              price: Scenario[]
              terms: Record<string, number>
              guidance?: string[]
            } = await response.json()
            estimate.replaceChildren()
            if (terms.subtotal !== subtotal) {
              estimate.textContent = 'Prices changed. Reopen the bag before ordering.'
              return
            }
            savings(estimate, price)
            showGuidance(estimate, guidance)
            line(estimate, 'Estimated delivery', range(terms.fee_min, terms.fee_max))
            line(estimate, 'Estimated total', range(terms.total_min, terms.total_max))
          }).catch(() => { estimate.textContent = 'Check availability and final prices at checkout.' })
        } else line(estimate, 'Estimated delivery', range(catalogue.fees[0], catalogue.fees[1]))
        const checkout = node('a', 'Guest checkout  ↗', 'primary')
        checkout.href = '/checkout'
        if (catalogue.open) summary.append(checkout)
        else
          summary.append(
            node(
              'p',
              'Online ordering is closed. Your bag will stay here.',
              'warning',
            ),
          )
      } else
        summary.append(
          node(
            'p',
            'Change or remove unavailable pieces to continue.',
            'warning',
          ),
        )
      list.append(summary)
    } else if (!rows.length)
      list.append(
        node('p', isBag ? 'Your bag is empty.' : 'No favourites yet.', 'empty'),
      )
    const browse = node('a', 'Shop all ↗', 'link')
    browse.href = '/shop'
    list.append(browse)
    content.replaceChildren(list)
    if (focus)
      (
        list.querySelector<HTMLElement>('#' + focus + ':not(:disabled)') ||
        controls.at(-1) ||
        browse
      ).focus({ preventScroll: true })
  }
  render()
}
