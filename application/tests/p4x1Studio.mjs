// Synthetic mobile-browser end-to-end verification for P4X1 (Inverno Studio + Private Customer Status).
// Runs against isolated inverno_testing DB via tests/p4e2b2-bridge.php (never production),
// keeping commerce.advanced_promotions = false (default-disabled guard).
import * as corrections from './p4x2Studio.mjs'
import { chromium } from 'playwright-core'
import { mkdirSync, existsSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'

const studioOrigin = 'https://studio.inverno.test'
const shopOrigin = 'https://shop.inverno.test'
const publishing = Boolean(process.env.P4G_WIDTH)
const reporting = Boolean(process.env.P4F_WIDTH)
const tasks = Boolean(process.env.P5B_TASKS)
const width = Number(process.env.P4G_WIDTH || process.env.P4F_WIDTH || process.env.P4X2_WIDTH || process.env.P5B_TASKS || 0)
const viewport = width > 390 ? {width,height:900} : width === 320 ? { width: 320, height: 640 } : { width: 390, height: 844 }
const shotDir = tasks ? (process.env.P5B_OUT || 'local-only/p5b-tasks') + '/' : publishing ? 'local-only/p4g/' : reporting ? 'local-only/p4f/' : width ? 'local-only/p4x2/' : 'local-only/p4x1/'
mkdirSync(shotDir, { recursive: true })

const appKey = 'base64:' + randomBytes(32).toString('base64')
const guestKey = 'base64:' + randomBytes(32).toString('base64')
const container = process.env.DEV_CONTAINER || 'inverno-p1-dev'
// N-03: the synthetic lookup keys are passed explicitly to every bridge and command call, as the
// suite leaves them, rather than relying on whatever the container happens to export.
const lookupKeys =
  process.env.LOOKUP_KEYS ||
  spawnSync('docker', ['exec', '-w', process.env.DEV_WORKDIR || '/app', container, 'php', '-r', 'echo require "tests/lookupKeys.php";'], { encoding: 'utf8' }).stdout
assert.match(lookupKeys, /^\d+:/, 'synthetic LOOKUP_KEYS unavailable')
const env = { ...process.env, APP_KEY: appKey, GUEST_COPY_KEY: guestKey, LOOKUP_KEYS: lookupKeys }
const keys = ['-e', 'APP_KEY', '-e', 'GUEST_COPY_KEY', '-e', 'LOOKUP_KEYS']
// Every response of 400 or above that the harness serves, by origin and path (tasks mode asserts none).
const httpFailures = []

function invoke(payload) {
  const result = spawnSync(
    'docker',
    ['exec', '-i', '-w', process.env.DEV_WORKDIR || '/app', ...keys, container, 'php', 'tests/p4e2b2-bridge.php'],
    { input: JSON.stringify({ advanced: false, ...payload }), env, encoding: 'utf8', timeout: 30000, maxBuffer: 32 * 1024 * 1024 },
  )
  assert.equal(result.status, 0, 'Bridge failed: ' + result.stderr + '\n' + result.stdout)
  return JSON.parse(result.stdout)
}

async function checkLayout(page, label) {
  await page.evaluate(() => window.scrollTo(0, 0))
  await page.waitForTimeout(80)
  const w390 = await page.evaluate(() => ({
    scroll: document.documentElement.scrollWidth,
    inner: window.innerWidth,
  }))
  assert.ok(w390.scroll <= w390.inner, `${label} overflow at 390px: ${w390.scroll} > ${w390.inner}`)

  await page.setViewportSize({ width: 320, height: 640 })
  await page.waitForTimeout(80)
  const w320 = await page.evaluate(() => ({
    scroll: document.documentElement.scrollWidth,
    inner: window.innerWidth,
  }))
  assert.ok(w320.scroll <= w320.inner, `${label} overflow at 320px: ${w320.scroll} > ${w320.inner}`)

  await page.setViewportSize(viewport)
  await page.waitForTimeout(80)
}

async function capture(page, name) {
  await checkLayout(page, name)
  const vp = page.viewportSize()
  const fullHeight = await page.evaluate(() => document.documentElement.scrollHeight)
  await page.setViewportSize({ width: vp.width, height: fullHeight })
  await page.waitForTimeout(80)
  if (width) name = name.replace(/-390$/, '-' + width)
  await page.screenshot({ path: shotDir + name + '.png' })
  await page.setViewportSize(vp)
  await page.waitForTimeout(60)
  console.log('CAPTURED:', shotDir + name + '.png')
}

async function wireOriginRoute(context, page, allowedOrigin) {
  await page.route('**/*', async (route) => {
    const req = route.request()
    const url = new URL(req.url())
    if (url.origin !== allowedOrigin) return route.abort()
    if (/^\/build\/assets\/[\w-]+\.(css|js)$/.test(url.pathname)) {
      const assetPath = fileURLToPath(new URL('../public' + url.pathname, import.meta.url))
      if (existsSync(assetPath)) return route.fulfill({ path: assetPath })
    }
    const cookies = Object.fromEntries(
      (await context.cookies(allowedOrigin)).map((c) => [c.name, decodeURIComponent(c.value)]),
    )
    const response = invoke({
      url: url.href,
      method: req.method(),
      ...(url.pathname==='/films' && req.method()==='POST' ? {binary:req.postDataBuffer().toString('base64')} : {body:req.postData() || ''}),
      cookies,
      headers: await req.allHeaders(),
    })
    if (response.status >= 400) httpFailures.push(req.method() + ' ' + url.origin.replace('https://', '') + url.pathname + ' ' + response.status)
    await route.fulfill({
      status: response.status,
      headers: response.headers,
      body: Buffer.from(response.body, 'base64'),
    })
  })
}

async function createAndDeliverOrder(page, customerName, skuA, tracking) {
  await page.goto(studioOrigin + '/edit')
  await page.getByLabel('Full name').fill(customerName)
  await page.getByLabel('Mobile').fill('01712345678')
  await page.getByLabel('District').fill('Dhaka')
  await page.getByLabel('Area').fill('Gulshan')
  await page.getByLabel('Delivery address').fill('House 14, Road 6, Block B')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.locator('.total', { hasText: '৳1,280' }).first().waitFor()
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  const orderId = Number(page.url().split('/').pop())
  const direct = width && tracking === 'P4X1-ORIG-1'
  if (direct) await corrections.direct(page)

  // Pack, dispatch, outcome (all accepted), verify collection ৳1,280
  await page.locator('#nextAction input[type=checkbox]').check()
  await page.getByRole('button', { name: 'Mark packed' }).click()
  await page.getByLabel('REDX tracking ID').fill(tracking)
  await page.getByLabel(/REDX has collected/).check()
  await page.getByRole('button', { name: 'Mark dispatched' }).click()
  await page.getByRole('button', { name: 'Confirm verified outcome' }).click()
  await page.getByText('Delivery outcome saved.').waitFor()
  await page.getByLabel('Actual gross in taka').fill(direct ? '0' : '1280')
  await page.getByRole('button', { name: direct ? 'Verify collection · ৳0' : 'Verify collection · ৳1,280' }).click()
  await page.getByText('Courier record saved.').waitFor()

  return orderId
}

async function completeFirstExchange(page, skuB, tracking, { resolve = true } = {}) {
  await page.locator('#cases summary', { hasText: 'New return or exchange' }).click()
  // Ordinary original-order return MUST NOT show extra Delivered parcel selector when no replacements exist yet.
  assert.equal(await page.getByLabel('Delivered parcel').count(), 0, 'Original-only order should stay fast without Delivered parcel selector')
  await page.locator('#cases').getByRole('combobox', { name: 'Reason' }).selectOption('fit')
  const requested = await page.locator('#cases input[type=datetime-local]').inputValue()
  await page.locator('#cases input[type=time]').fill(requested.slice(-5))
  await page.getByRole('button', { name: 'Save request' }).click()
  await page.getByText('Return request saved.').waitFor()

  const parentCase = page.locator('.case').first()
  await parentCase.getByRole('combobox', { name: 'Replacement' }).selectOption(String(skuB))
  await parentCase.getByLabel(/Agreed additional delivery/).fill('80')
  await parentCase.getByLabel(/checked the customer’s rights/).check()
  await parentCase.getByRole('button', { name: 'Approve & reserve' }).click()
  await page.getByText('Case updated.').waitFor()

  await parentCase.getByLabel('Sellable', { exact: true }).fill('1')
  await parentCase.getByLabel(/I verified these counts/).check()
  await parentCase.getByLabel(/Approve agreed terms now/).check()
  await parentCase.getByRole('button', { name: 'Inspect & approve' }).click()
  await page.getByText('Case updated.').waitFor()

  // Refund ৳520 (1,280 paid - 760 obligation = 520)
  await page.locator('#payments').getByRole('button', { name: /Refund case \d+ · ৳520/ }).click()
  await page.locator('#payments').getByLabel('Method').selectOption('cash')
  await page.locator('#payments').getByRole('button', { name: /I refunded/ }).click()
  await page.getByText('Refund sent · ৳520 recorded.').waitFor()

  // Pack, handover (COD ৳0), outcome (accepted 1), verify collection ৳0
  await parentCase.getByRole('button', { name: 'Checked & packed replacement' }).click()
  await page.getByText('Case updated.').waitFor()
  await parentCase.getByText('Replacement COD · ৳0').waitFor()
  await parentCase.getByLabel('Replacement tracking', { exact: true }).fill(tracking)
  await parentCase.getByLabel(/Courier has this replacement/).check()
  await parentCase.getByRole('button', { name: 'Record replacement handover' }).click()
  await page.getByText('Case updated.').waitFor()

  await parentCase.getByRole('button', { name: 'Confirm verified outcome' }).click()
  await page.getByText('Delivery outcome saved.').waitFor()
  await parentCase.getByLabel('Actual gross in taka').fill('0')
  await parentCase.getByRole('button', { name: 'Verify collection · ৳0' }).click()
  await page.getByText('Courier record saved.').waitFor()

  if (resolve) {
    await parentCase.getByRole('button', { name: 'Resolve case' }).click()
    await page.getByText('Case updated.').waitFor()
  }
}

async function revealPrivateLink(page) {
  await page.locator('summary', { hasText: 'Private customer link' }).click()
  await page.getByLabel(/verified the customer/).check()
  await page.getByRole('button', { name: 'Reveal to copy' }).click()
  const rawLink = await page.getByLabel('Private link').inputValue()
  const u = new URL(rawLink)
  return shopOrigin + u.pathname + u.hash
}

const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge' })
const errors = []

try {
  const studioCtx = await browser.newContext({ viewport, hasTouch: true })
  const page = await studioCtx.newPage()
  page.setDefaultTimeout(width ? 45000 : 20000)
  page.on('pageerror', (err) => errors.push('studio pageerror: ' + err.message))
  page.on('console', (msg) => {
    if (msg.type() === 'error') errors.push('studio console.error: ' + msg.text())
  })
  page.on('dialog', (d) => d.accept())
  await wireOriginRoute(studioCtx, publishing ? studioCtx : page, studioOrigin)

  // 0. Virtual WebAuthn passkey enrollment & Studio login
  const cdp = await studioCtx.newCDPSession(page)
  await cdp.send('WebAuthn.enable')
  await cdp.send('WebAuthn.addVirtualAuthenticator', {
    options: {
      protocol: 'ctap2',
      transport: 'internal',
      hasResidentKey: true,
      hasUserVerification: true,
      isUserVerified: true,
      automaticPresenceSimulation: true,
    },
  })

  assert.equal(invoke({ fixture: 'reset' }).ok, true)
  const enrolCmd = spawnSync(
    'docker',
    ['exec', '-i', '-w', process.env.DEV_WORKDIR || '/app', ...keys, container, 'php', 'artisan', 'studio:enrol', '--no-ansi'],
    { input: 'yes\n', env, encoding: 'utf8', timeout: 15000 },
  )
  assert.equal(enrolCmd.status, 0, enrolCmd.stderr)
  const grant = enrolCmd.stdout.match(/^[\w-]{43}$/m)?.[0]
  assert.ok(grant, 'No enrolment grant')

  await page.goto(studioOrigin + '/enrol')
  await page.getByLabel('Setup code').fill(grant)
  await page.getByRole('button', { name: 'Continue' }).click()
  await page.getByRole('button', { name: 'Create passkey' }).click()
  await page.waitForURL(studioOrigin + '/sign-in')
  await page.getByRole('button', { name: 'Sign in with a passkey' }).click()
  await page.getByText('Today in Studio').waitFor()

  if(publishing){
    const {journey}=await import('./p4gStudio.mjs')
    const fixture=invoke({fixture:'seed_storefront'})
    assert.ok(fixture.ok)
    await journey({page,browser,studioOrigin,shopOrigin,width,viewport,errors,fixture,wireOriginRoute,checkLayout,shotDir,invoke})
  } else {
  const seeded = invoke({ fixture: 'seed_products' })
  assert.equal(seeded.ok, true)
  const { a: skuA, b: skuB, c: skuC } = seeded.skus
  console.log('PASS 0: Studio passkey login & synthetic SKUs ready (advanced_promotions=false)')

  // =========================================================================
  if (tasks) {
    const { journey } = await import('./ownerTasks.mjs')
    await journey({ page, browser, studioOrigin, shopOrigin, viewport, width, skus: seeded.skus, errors, httpFailures, wireOriginRoute, shotDir })
  } else if (reporting) {
    const {journey} = await import('./p4fStudio.mjs')
    assert.ok(invoke({fixture:'reminders',sku:skuA}).ok)
    await journey(page,width,errors)
  } else {
  // JOURNEY 1: Subsequent defect return of accepted replacement (resolved parent)
  // =========================================================================
  const order1 = await createAndDeliverOrder(page, 'Nadia Rahman', skuA, 'P4X1-ORIG-1')
  if (width) await corrections.ordinary(page)
  await completeFirstExchange(page, skuB, 'P4X1-REP1-1', { resolve: true })

  // Resolved parent MUST still allow a subsequent return against the accepted replacement!
  await page.locator('#cases summary', { hasText: 'New return or exchange' }).click()
  const parcelSelect = page.getByLabel('Delivered parcel')
  await parcelSelect.waitFor()
  const optText = await parcelSelect.locator('option').first().textContent()
  assert.ok(optText.includes('First replacement'), 'Expected plain-language First replacement label, got: ' + optText)
  assert.ok(optText.includes('Linen Wrap Scarf'), 'Expected product name in selector, got: ' + optText)
  assert.ok(!optText.includes('source_shipment') && !optText.includes('ordinal'), 'No internal schema terms in UI')
  await page.locator('.sourceNote', { hasText: 'Agreed price ৳600 each' }).waitFor()
  await page.locator('.sourceNote', { hasText: '1 of 1 accepted eligible' }).waitFor()

  await page.locator('#cases').getByRole('combobox', { name: 'Reason' }).selectOption('defect')
  const req1 = await page.locator('#cases input[type=datetime-local]').inputValue()
  await page.locator('#cases input[type=time]').fill(req1.slice(-5))
  await capture(page, 'p4x1-request-390')
  await page.getByRole('button', { name: 'Save request' }).click()
  await page.getByText('Return request saved.').waitFor()

  // Open child case MUST appear in /cases queue even though parent case is resolved!
  await page.goto(studioOrigin + '/cases')
  await page.getByText('Review request', { exact: true }).first().waitFor()
  await checkLayout(page, 'p4x1-cases-queue')

  // Return to order and inspect child case approval UI
  await page.goto(studioOrigin + '/order/' + order1 + '#cases')
  const child1 = page.locator('.case').nth(1)
  await child1.locator('.originTag', { hasText: /From First replacement \(Case \d+\) · Delivered/ }).waitFor()
  await child1.getByText('Inverno covers delivery for wrong or defective items.').waitFor()
  await child1.getByText('Credit ৳600 (against first replacement)').waitFor()
  assert.equal(await child1.getByText('Return credit treatment').count(), 0, 'No D4 promo treatment picker on replacement return')
  await capture(page, 'p4x1-approve-390')

  await child1.getByLabel(/checked the customer’s rights/).check()
  await child1.getByRole('button', { name: 'Approve return' }).click()
  await page.getByText('Case updated.').waitFor()

  // Receive & inspect sellable (1) -> Refund due ৳600 (remaining total ৳160)
  await child1.getByText('Linen Wrap Scarf · Olive · Free').first().waitFor()
  await child1.getByLabel('Sellable', { exact: true }).fill('1')
  await child1.getByLabel(/I verified these counts/).check()
  await child1.getByLabel(/Approve agreed terms now/).check()
  await child1.getByRole('button', { name: 'Inspect & approve' }).click()
  await page.getByText('Case updated.').waitFor()
  await page.locator('#payments').getByText('Refund due · ৳600').waitFor()

  // Verify customer-safe guest status page BEFORE recording refund!
  const guestUrl1 = await revealPrivateLink(page)
  const guestCtx = await browser.newContext({ viewport, hasTouch: true })
  {
    const guest = await guestCtx.newPage()
    guest.setDefaultTimeout(width ? 45000 : 20000)
    guest.on('pageerror', (err) => errors.push('guest1 pageerror: ' + err.message))
    guest.on('console', (msg) => {
      if (msg.type() === 'error') errors.push('guest1 console.error: ' + msg.text())
    })
    await wireOriginRoute(guestCtx, guest, shopOrigin)
    await guest.goto(guestUrl1)
    await guest.waitForURL(shopOrigin + '/order/status')
    await guest.getByText('Return of replacement', { exact: true }).waitFor()
    await guest.getByText('Returned piece · Linen Wrap Scarf').waitFor()
    await guest.getByText('Current total').waitFor()
    await guest.getByText('৳160').first().waitFor()
    await guest.getByText('Refund due to you').waitFor()
    await guest.getByText('৳600').first().waitFor()
    const html1 = await guest.content()
    for (const secret of ['case_origins', 'source_liabilities', 'source_shipment', 'source_outcome', 'parent_case', 'origin_seal', 'promotion_adjustment']) {
      assert.equal(html1.includes(secret), false, 'Private data leaked on customer status (Journey 1): ' + secret)
    }
    await capture(guest, 'p4x1-guest-return-390')
  }

  // Complete refund & resolve child case
  await page.locator('#payments').getByRole('button', { name: /Refund case \d+ · ৳600/ }).click()
  await page.locator('#payments').getByLabel('Method').selectOption('cash')
  await page.locator('#payments').getByRole('button', { name: /I refunded/ }).click()
  await page.getByText('Refund sent · ৳600 recorded.').waitFor()
  await child1.getByRole('button', { name: 'Resolve case' }).click()
  await page.getByText('Case updated.').waitFor()
  await page.locator('#cases').getByText('All delivered pieces are accounted for.').waitFor()
  if (width) await corrections.childRefund(page, child1, guestCtx.pages()[0])
  await guestCtx.close()
  console.log('PASS 1: Journey 1 — Accepted-replacement defect return, open queue, customer status & full conservation (৳1,280 -> ৳760 -> ৳160)')

  // =========================================================================
  // JOURNEY 2: Subsequent exchange with second replacement (higher price ৳1,800)
  //            + parent dependency lock + chained lineage + customer status
  // =========================================================================
  const order2 = await createAndDeliverOrder(page, 'Farhana Chowdhury', skuA, 'P4X1-ORIG-2')
  await completeFirstExchange(page, skuB, 'P4X1-REP1-2', { resolve: false })

  // Open subsequent exchange against accepted first replacement while parent is still open
  await page.locator('#cases summary', { hasText: 'New return or exchange' }).click()
  await page.locator('#cases').getByRole('combobox', { name: 'Reason' }).selectOption('fit')
  const req2 = await page.locator('#cases input[type=datetime-local]').inputValue()
  await page.locator('#cases input[type=time]').fill(req2.slice(-5))
  await page.getByRole('button', { name: 'Save request' }).click()
  await page.getByText('Return request saved.').waitFor()

  // Verify parent Delivery.vue locks outcome & collection edits with dependency explanation!
  const parent2 = page.locator('.case').first()
  await parent2.getByText('A later return depends on this replacement delivery. Earlier outcome facts stay locked.').waitFor()
  await parent2.getByText('Replacement receipt linked to later return history.').waitFor()
  assert.equal(await parent2.getByRole('button', { name: 'Correct outcome' }).count(), 0, 'Parent outcome edit must stay locked')
  assert.equal(await parent2.getByRole('button', { name: 'Correct collection' }).count(), 0, 'Parent direct collection edit must stay locked')
  await capture(page, 'p4x1-parent-locked-390')

  // Resolve parent cleanly; child case remains open & actionable!
  await parent2.getByRole('button', { name: 'Resolve case' }).click()
  await page.getByText('Case updated.').waitFor()

  const child2 = page.locator('.case').nth(1)
  await child2.getByRole('combobox', { name: 'Replacement' }).selectOption(String(skuC))
  await child2.getByLabel(/Agreed additional delivery/).fill('80')
  await child2.getByText('Credit ৳600 (against first replacement)').waitFor()
  await child2.getByText('Additional charge · ৳1,280').waitFor()
  await child2.getByLabel(/checked the customer’s rights/).check()
  await child2.getByRole('button', { name: 'Approve & reserve' }).click()
  await page.getByText('Case updated.').waitFor()

  await child2.getByLabel('Sellable', { exact: true }).fill('1')
  await child2.getByLabel(/I verified these counts/).check()
  await child2.getByLabel(/Approve agreed terms now/).check()
  await child2.getByRole('button', { name: 'Inspect & approve' }).click()
  await page.getByText('Case updated.').waitFor()

  await child2.getByRole('button', { name: 'Checked & packed replacement' }).click()
  await page.getByText('Case updated.').waitFor()
  await child2.getByText('Replacement COD · ৳1,280').waitFor()
  await child2.getByLabel('Replacement tracking', { exact: true }).fill('P4X1-REP2-2')
  await child2.getByLabel(/Courier has this replacement/).check()
  await child2.getByRole('button', { name: 'Record replacement handover' }).click()
  await page.getByText('Case updated.').waitFor()

  await child2.getByRole('button', { name: 'Confirm verified outcome' }).click()
  await page.getByText('Delivery outcome saved.').waitFor()
  await child2.getByLabel('Actual gross in taka').fill('1280')
  await child2.getByRole('button', { name: 'Verify collection · ৳1,280' }).click()
  await page.getByText('Courier record saved.').waitFor()
  await child2.getByRole('button', { name: 'Resolve case' }).click()
  await page.getByText('Case updated.').waitFor()

  // Verify chained subsequent replacement is now offered as "Later replacement"!
  await page.locator('#cases summary', { hasText: 'New return or exchange' }).click()
  const chainedOpt = await page.getByLabel('Delivered parcel').locator('option').first().textContent()
  assert.ok(chainedOpt.includes('Later replacement'), 'Expected Later replacement label, got: ' + chainedOpt)
  assert.ok(chainedOpt.includes('Velvet Drape Jacket'), 'Expected second replacement piece, got: ' + chainedOpt)
  await capture(page, 'p4x1-chained-exchange-390')

  // Verify customer status for Order 2
  const guestUrl2 = await revealPrivateLink(page)
  {
    const guestCtx = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true })
    const guest = await guestCtx.newPage()
    guest.setDefaultTimeout(20000)
    guest.on('pageerror', (err) => errors.push('guest2 pageerror: ' + err.message))
    guest.on('console', (msg) => {
      if (msg.type() === 'error') errors.push('guest2 console.error: ' + msg.text())
    })
    await wireOriginRoute(guestCtx, guest, shopOrigin)
    await guest.goto(guestUrl2)
    await guest.waitForURL(shopOrigin + '/order/status')
    await guest.getByText('Exchange of replacement', { exact: true }).waitFor()
    await guest.getByText('Returned piece · Linen Wrap Scarf').waitFor()
    await guest.getByText('Replacement tracking · P4X1-REP2-2').waitFor()
    await guest.getByText('৳2,040').first().waitFor()
    const html2 = await guest.content()
    for (const secret of ['case_origins', 'source_liabilities', 'source_shipment', 'source_outcome', 'parent_case', 'origin_seal', 'promotion_adjustment']) {
      assert.equal(html2.includes(secret), false, 'Private data leaked on customer status (Journey 2): ' + secret)
    }
    await capture(guest, 'p4x1-guest-exchange-390')
    await guestCtx.close()
  }

  console.log('PASS 2: Journey 2 — Subsequent exchange (৳1,800 + ৳80), parent dependency lock, chained replacement & customer status')
  assert.deepEqual(errors, [], 'Unexpected browser errors: ' + errors.join('; '))
  console.log('ALL SYNTHETIC MOBILE BROWSER JOURNEYS PASSED', viewport, '0 errors')
  }
  }
} finally {
  await browser.close()
}
