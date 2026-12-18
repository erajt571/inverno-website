// P5B B1-B owner task scripts, run through tests/p4x1Studio.mjs with P5B_TASKS=320 or 390.
// A synthetic guest places a website order; the owner then handles it, records its REDX
// settlement and creates a manual Instagram order from Studio Home, as an independent tester
// would. Counting follows B07: each task starts on Home; a screen is a distinct path; a tap is a
// click or tick, and a native select is two (open, choose); typed item, address, verification and
// amount data are counted separately, not as taps. Private links stay unlogged.
// Every visited screen is audited (tests/a11y.mjs) and checked for horizontal overflow, and any
// browser page or console error on the guest or Studio page fails the run.
import assert from 'node:assert/strict'
import { writeFileSync } from 'node:fs'
import { inspect, enforce } from './a11y.mjs'
import { provenance, settle } from './provenance.mjs'

// P6 CR-06: district and area are drop-downs; pick the option case-insensitively.
async function choose(select, text) {
  const value = await select.evaluate((s, t) => [...s.options].find((o) => o.value.toLowerCase() === t.toLowerCase())?.value, text)
  assert.ok(value !== undefined, 'no option ' + text)
  await select.selectOption(value)
}

export async function journey({ page, browser, studioOrigin, shopOrigin, viewport, width, skus, errors, httpFailures, wireOriginRoute, shotDir }) {
  const record = provenance('owner-tasks-' + width, process.env.P5B_FIXTURE ? JSON.parse(process.env.P5B_FIXTURE) : { bridge: 'tests/p4e2b2-bridge.php reset + seed_products' })
  const results = [],
    notes = {},
    audits = []
  let task = null
  const where = (u) => {
    const url = new URL(u)
    return url.pathname + url.search
  }
  const check = async (p, label) => {
    await p.waitForLoadState('networkidle')
    const a = await inspect(p, viewport.width)
    audits.push({ label, width, ...a })
    enforce(width + ' ' + label, a)
  }
  page.on('framenavigated', (f) => {
    if (task && f === page.mainFrame()) task.screens.add(where(f.url()))
  })
  const begin = async (name) => {
    await page.goto(studioOrigin + '/home')
    await page.getByText('Today in Studio').waitFor()
    task = { name, screens: new Set(['/home']), taps: 0, entries: 0 }
  }
  const end = async (done, label) => {
    await done.waitFor()
    await page.screenshot({ path: shotDir + 'task-' + results.length + '-' + width + '.png' })
    results.push({ task: task.name, screens: task.screens.size, taps: task.taps, entries: task.entries, path: [...task.screens] })
    task = null
    if (label) await check(page, label)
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
  guest.on('console', (m) => {
    if (m.type() === 'error') errors.push('guest console.error: ' + m.text())
  })
  await wireOriginRoute(guestCtx, guest, shopOrigin)
  await guest.goto(shopOrigin + '/checkout')
  await guest.evaluate((sku) => localStorage.setItem('inverno.bag', JSON.stringify([{ sku, quantity: 1 }])), skus.a)
  await guest.reload()
  await guest.locator('[name="contact[name]"]').waitFor()
  await check(guest, 'checkout')
  for (const [field, value] of Object.entries({ name: 'Fixture Guest', phone: '01700000000', district: 'Dhaka', area: 'Gulshan', address: 'Test lane 1' }))
    if (field === 'district' || field === 'area') await choose(guest.locator('[name="contact[' + field + ']"]'), value)
    else await guest.locator('[name="contact[' + field + ']"]').fill(value)
  await guest.locator('.agreement input:enabled').waitFor()
  await guest.locator('.agreement input').check()
  await guest.locator('#place').click()
  await guest.locator('#privateLink').waitFor()
  assert.equal(new URL(guest.url()).pathname, '/receipt')
  await check(guest, 'receipt')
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
  await check(guest, 'order status')

  // T1. Confirm the new website order.
  await begin('Confirm a new website order')
  // N-02 negative control only (P5B_FAULT=studio): a Studio console error must fail the run, as
  // the guest-side control (B1-R G) showed for the guest page. Never set for evidence runs.
  if (process.env.P5B_FAULT === 'studio') await page.evaluate(() => console.error('P5B negative control: Studio console error'))
  await check(page, 'home')
  await tap(page.locator('a[href^="/order/"]').first())
  await page.getByRole('heading', { name: 'Confirm order' }).waitFor()
  await check(page, 'order to confirm')
  const order = Number(new URL(page.url()).pathname.split('/').pop())
  await tick(page.getByLabel(/customer agreed to the items/))
  await tap(button('Confirm & reserve'))
  await end(page.getByRole('heading', { name: 'Pack this order' }), 'order to pack')

  // T2. Pack it from the Ready to pack queue.
  await begin('Pack a confirmed order')
  await tap(link(/Ready to pack/))
  await page.locator('a[href="/order/' + order + '"]').first().waitFor()
  await check(page, 'ready to pack queue')
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await page.getByRole('heading', { name: 'Pack this order' }).waitFor()
  for (const box of await page.locator('#nextAction input[type=checkbox]').all()) await tick(box)
  await tap(button('Mark packed'))
  await end(page.getByRole('heading', { name: 'Handover' }), 'handover')

  // T3. Record the REDX handover.
  await begin('Record the REDX handover')
  await tap(link(/Handover/))
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await type(page.getByLabel('REDX tracking ID'), 'P5B-TASK-1')
  await tick(page.getByLabel(/REDX has collected/))
  await tap(button('Mark dispatched'))
  await end(button('Confirm verified outcome'), 'dispatched order')

  // T4. Record the delivery outcome from Check deliveries.
  await begin('Record a delivery outcome')
  await tap(link(/Check deliveries/))
  await page.locator('a[href="/order/' + order + '"]').first().waitFor()
  await check(page, 'deliveries')
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await tap(button('Confirm verified outcome'))
  await end(page.getByText('Delivery outcome saved.'))

  // T5. Verify the courier collection for that parcel.
  await begin('Verify the courier collection')
  await tap(link(/Check deliveries/))
  await tap(page.locator('a[href="/order/' + order + '"]').first())
  await type(page.getByLabel('Actual gross in taka'), '1280')
  await tap(page.getByRole('button', { name: /^Verify collection/ }))
  await end(page.getByText('Courier record saved.'), 'collection saved')

  // T7. Record the REDX bank settlement for that verified collection: ৳1,200 received after
  // ৳80 of verified deductions covers the ৳1,280 gross exactly, so it allocates in full.
  await begin('Record the REDX settlement')
  await tap(link(/REDX outstanding now/))
  await page.getByRole('heading', { name: 'REDX settlements' }).waitFor()
  await check(page, 'settlements')
  const parcel = page.locator('.choices label').filter({ hasText: '৳1,280' })
  assert.equal(await parcel.count(), 1, 'one verified ৳1,280 parcel awaiting settlement')
  await tick(parcel.locator('input[type=checkbox]'))
  await type(page.getByLabel(/Actual bank receipt/), '1200')
  await type(page.getByLabel(/Verified deductions/), '80')
  await page.getByText('Exact match · ৳1,280').waitFor()
  await tap(button('Save receipt'))
  await end(page.getByText('Bank record saved.'), 'settlement saved')
  notes.settledParcelGone = (await page.locator('.choices label').filter({ hasText: '৳1,280' }).count()) === 0

  // T6. Create and confirm a manual Instagram order.
  await begin('Create a manual Instagram order')
  await tap(link(/Instagram order/))
  await page.getByLabel('Full name').waitFor()
  await check(page, 'instagram order form')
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
  console.log('AUDITED', width, audits.map((a) => a.label + (a.h1 ? '' : ' (no h1)')).join(', '))
  let failure = null
  try {
    assert.ok(Object.values(notes).every(Boolean), JSON.stringify(notes))
    assert.deepEqual(errors, [], 'browser errors: ' + errors.join('; '))
    // N-03: no response of 400 or above anywhere in the journeys; a refusal would be a finding.
    assert.deepEqual(httpFailures, [], 'HTTP failures: ' + httpFailures.join('; '))
  } catch (e) {
    failure = e
    throw e
  } finally {
    settle(record, failure)
    console.log('PROVENANCE ' + JSON.stringify(record))
    // Sanitized: synthetic names and numbers only; private links and tokens are never recorded.
    writeFileSync(shotDir + 'tasks-' + width + '.json', JSON.stringify({ provenance: record, width, results, notes, audits, errors, httpFailures }, null, 2))
  }
  await guestCtx.close()
}
