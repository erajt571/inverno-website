// P5B B1-B owner task scripts, run through tests/p4x1Studio.mjs with P5B_TASKS=320 or 390.
// A synthetic guest places a website order; the owner then handles it and a manual Instagram
// order from Studio Home, as an independent tester would. Each task starts on Home and counts
// distinct screens and taps. Typed data (names, phone, address, tracking, amounts) is not a tap,
// as approved; a native select counts as two taps (open, choose). Private links stay unlogged.
import assert from 'node:assert/strict'
import { writeFileSync } from 'node:fs'

export async function journey({ page, browser, studioOrigin, shopOrigin, viewport, width, skus, errors, wireOriginRoute, shotDir }) {
  const results = [],
    notes = {}
  let task = null
  const where = (u) => {
    const url = new URL(u)
    return url.pathname + url.search
  }
  page.on('framenavigated', (f) => {
    if (task && f === page.mainFrame()) task.screens.add(where(f.url()))
  })
  const begin = async (name) => {
    await page.goto(studioOrigin + '/home')
    await page.getByText('Today in Studio').waitFor()
    task = { name, screens: new Set(['/home']), taps: 0, entries: 0 }
  }
  const end = async (done) => {
    await done.waitFor()
    await page.screenshot({ path: shotDir + 'task-' + results.length + '-' + width + '.png' })
    results.push({ task: task.name, screens: task.screens.size, taps: task.taps, entries: task.entries, path: [...task.screens] })
    task = null
  }
  const tap = async (loc) => {
    await loc.click()
    task.taps++
  }
  const tick = async (loc) => {
    await loc.check()
    task.taps++
  }
  const pick = async (loc, value) => {
    await loc.selectOption(value)
    task.taps += 2
  }
  const type = async (loc, value) => {
    await loc.fill(value)
    task.entries++
  }
  const button = (name) => page.getByRole('button', { name, exact: true })
  const link = (name) => page.getByRole('link', { name })

  // Guest: real website checkout, receipt copy, clipboard fallback and private status.
  const guestCtx = await browser.newContext({ viewport, hasTouch: true })
  const guest = await guestCtx.newPage()
  guest.on('pageerror', (e) => errors.push('guest pageerror: ' + e.message))
  await wireOriginRoute(guestCtx, guest, shopOrigin)
  await guest.goto(shopOrigin + '/checkout')
  await guest.evaluate((sku) => localStorage.setItem('inverno.bag', JSON.stringify([{ sku, quantity: 1 }])), skus.a)
  await guest.reload()
  for (const [field, value] of Object.entries({ name: 'Fixture Guest', phone: '01700000000', district: 'Dhaka', area: 'Gulshan', address: 'Test lane 1' }))
    await guest.locator('[name="contact[' + field + ']"]').fill(value)
  await guest.locator('.agreement input:enabled').waitFor()
  await guest.locator('.agreement input').check()
  await guest.locator('#place').click()
  await guest.locator('#privateLink').waitFor()
  assert.equal(new URL(guest.url()).pathname, '/receipt')
  const linkValue = await guest.locator('#privateLink').inputValue()
  await guestCtx.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: shopOrigin })
  await guest.locator('#copy').click()
  await guest.getByText('Link copied. Keep it somewhere private.').waitFor()
  notes.clipboard = (await guest.evaluate(() => navigator.clipboard.readText())) === linkValue
  // Denied clipboard (as in some in-app browsers): the link is selected for manual copy.
  await guest.evaluate(() => {
    navigator.clipboard.writeText = () => Promise.reject(new DOMException('Denied', 'NotAllowedError'))
  })
  await guest.locator('#copy').click()
  await guest.getByText('Copy the selected link and save it privately.').waitFor()
  notes.fallbackSelected = await guest.evaluate(() => {
    const input = document.querySelector('#privateLink')
    return document.activeElement === input && input.selectionStart === 0 && input.selectionEnd === input.value.length
  })
  notes.noToken = !guest.url().includes('#') && !/[?&](code|token)=/.test(guest.url())
  await guest.screenshot({ path: shotDir + 'receipt-' + width + '.png', mask: [guest.locator('#privateLink')], maskColor: '#dddcd3' })
  await guest.goto(linkValue.replace(/^https:\/\/[^/]+/, shopOrigin))
  await guest.waitForURL(shopOrigin + '/order/status')
  notes.statusPending = /pending|received|waiting/i.test(await guest.locator('main').innerText())
  notes.statusCleanUrl = !guest.url().includes('#')

  // T1. Confirm the new website order.
  await begin('Confirm a new website order')
  await tap(page.locator('a[href^="/order/"]').first())
  await page.getByRole('heading', { name: 'Confirm order' }).waitFor()
  const order = Number(new URL(page.url()).pathname.split('/').pop())
  await tick(page.getByLabel(/customer agreed to the items/))
  await tap(button('Confirm & reserve'))
  await end(page.getByRole('heading', { name: 'Pack this order' }))

  // T2. Pack it from the Ready to pack queue.
  await begin('Pack a confirmed order')
  await tap(link(/Ready to pack/))
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await page.getByRole('heading', { name: 'Pack this order' }).waitFor()
  for (const box of await page.locator('#nextAction input[type=checkbox]').all()) await tick(box)
  await tap(button('Mark packed'))
  await end(page.getByRole('heading', { name: 'Handover' }))

  // T3. Record the REDX handover.
  await begin('Record the REDX handover')
  await tap(link(/Handover/))
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await type(page.getByLabel('REDX tracking ID'), 'P5B-TASK-1')
  await tick(page.getByLabel(/REDX has collected/))
  await tap(button('Mark dispatched'))
  await end(button('Confirm verified outcome'))

  // T4. Record the delivery outcome from Check deliveries.
  await begin('Record a delivery outcome')
  await tap(link(/Check deliveries/))
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await tap(button('Confirm verified outcome'))
  await end(page.getByText('Delivery outcome saved.'))

  // T5. Verify the courier collection for that parcel.
  await begin('Verify the courier collection')
  await tap(link(/Check deliveries/))
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await type(page.getByLabel('Actual gross in taka'), '1280')
  await tap(page.getByRole('button', { name: /^Verify collection/ }))
  await end(page.getByText('Courier record saved.'))

  // T6. Create and confirm a manual Instagram order.
  await begin('Create a manual Instagram order')
  await tap(link(/Instagram order/))
  await type(page.getByLabel('Full name'), 'Fixture Instagram')
  await type(page.getByLabel('Mobile'), '01712345678')
  await type(page.getByLabel('District'), 'Dhaka')
  await type(page.getByLabel('Area'), 'Gulshan')
  await type(page.getByLabel('Delivery address'), 'House 14, Road 6')
  await pick(page.getByLabel('Delivery fee'), 'inside')
  await pick(page.getByLabel('Product and option'), String(skus.c))
  await tap(button('Review order'))
  await tick(page.getByLabel('The customer agreed to these details and total.'))
  await tap(button('Create & confirm · reserve stock'))
  await end(page.getByRole('heading', { name: 'Pack this order' }))

  for (const r of results) console.log('TASK', width, JSON.stringify(r))
  console.log('RECEIPT', width, JSON.stringify(notes))
  writeFileSync(shotDir + 'tasks-' + width + '.json', JSON.stringify({ width, results, notes }, null, 2))
  assert.ok(Object.values(notes).every(Boolean), JSON.stringify(notes))
  await guestCtx.close()
}
