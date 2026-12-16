// Synthetic mobile-browser end-to-end verification for P4E2B2 Checkpoint 2 (Inverno Studio).
// Runs against isolated inverno_testing DB via tests/p4e2b2-bridge.php (never production).
import { chromium } from 'playwright-core'
import { mkdirSync, existsSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'

const origin = 'https://studio.inverno.test'
const shotDir = 'local-only/p4e2b2/'
mkdirSync(shotDir, { recursive: true })

const appKey = 'base64:' + randomBytes(32).toString('base64')
const guestKey = 'base64:' + randomBytes(32).toString('base64')
const env = { ...process.env, APP_KEY: appKey, GUEST_COPY_KEY: guestKey }
const container = process.env.DEV_CONTAINER || 'inverno-p1-dev'

let advancedFlag = true

function invoke(payload) {
  const result = spawnSync(
    'docker',
    ['exec', '-i', '-e', 'APP_KEY', '-e', 'GUEST_COPY_KEY', container, 'php', 'tests/p4e2b2-bridge.php'],
    { input: JSON.stringify({ advanced: advancedFlag, ...payload }), env, encoding: 'utf8', timeout: 30000 },
  )
  assert.equal(result.status, 0, 'Bridge failed: ' + result.stderr + '\n' + result.stdout)
  return JSON.parse(result.stdout)
}

async function checkLayout(page, label, checkNarrow = false) {
  await page.evaluate(() => {
    window.scrollTo(0, 0)
  })
  await page.waitForTimeout(100)
  const w390 = await page.evaluate(() => ({
    scroll: document.documentElement.scrollWidth,
    inner: window.innerWidth,
  }))
  assert.ok(w390.scroll <= w390.inner, `${label} overflow at 390px: ${w390.scroll} > ${w390.inner}`)

  if (checkNarrow) {
    await page.setViewportSize({ width: 320, height: 640 })
    await page.waitForTimeout(80)
    const w320 = await page.evaluate(() => ({
      scroll: document.documentElement.scrollWidth,
      inner: window.innerWidth,
    }))
    assert.ok(w320.scroll <= w320.inner, `${label} overflow at 320px: ${w320.scroll} > ${w320.inner}`)
    await page.setViewportSize({ width: 390, height: 844 })
    await page.waitForTimeout(80)
  }
}

async function capture(page, name) {
  await checkLayout(page, name, true)
  const vp = page.viewportSize()
  const fullHeight = await page.evaluate(() => document.documentElement.scrollHeight)
  await page.setViewportSize({ width: vp.width, height: fullHeight })
  await page.waitForTimeout(80)
  await page.screenshot({ path: shotDir + name + '.png' })
  await page.setViewportSize(vp)
  await page.waitForTimeout(60)
  console.log('CAPTURED:', shotDir + name + '.png')
}

async function fillCustomer(page, name = 'Ayesha Rahman') {
  await page.getByLabel('Full name').fill(name)
  await page.getByLabel('Mobile').fill('01712345678')
  await page.getByLabel('District').fill('Dhaka')
  await page.getByLabel('Area').fill('Gulshan')
  await page.getByLabel('Delivery address').fill('House 12, Road 4, Block C')
}

const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge' })
const errors = []

try {
  const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true })
  const page = await context.newPage()
  page.setDefaultTimeout(20000)
  page.on('pageerror', (err) => errors.push('pageerror: ' + err.message))
  page.on('dialog', (d) => d.accept())

  await page.route('**/*', async (route) => {
    const req = route.request()
    const url = new URL(req.url())
    if (url.origin !== origin) return route.abort()
    if (/^\/build\/assets\/[\w-]+\.(css|js)$/.test(url.pathname)) {
      const assetPath = fileURLToPath(new URL('../public' + url.pathname, import.meta.url))
      if (existsSync(assetPath)) return route.fulfill({ path: assetPath })
    }
    const cookies = Object.fromEntries(
      (await context.cookies(origin)).map((c) => [c.name, decodeURIComponent(c.value)]),
    )
    const response = invoke({
      url: url.href,
      method: req.method(),
      body: req.postData() || '',
      cookies,
      headers: await req.allHeaders(),
    })
    await route.fulfill({
      status: response.status,
      headers: response.headers,
      body: Buffer.from(response.body, 'base64'),
    })
  })

  // 0. Virtual WebAuthn passkey enrollment + login at 390x844
  const cdp = await context.newCDPSession(page)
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
    ['exec', '-i', '-e', 'APP_KEY', '-e', 'GUEST_COPY_KEY', container, 'php', 'artisan', 'studio:enrol', '--no-ansi'],
    { input: 'yes\n', env, encoding: 'utf8', timeout: 15000 },
  )
  assert.equal(enrolCmd.status, 0, enrolCmd.stderr)
  const grant = enrolCmd.stdout.match(/^[\w-]{43}$/m)?.[0]
  assert.ok(grant, 'No enrolment grant')

  await page.goto(origin + '/enrol')
  await page.getByLabel('Setup code').fill(grant)
  await page.getByRole('button', { name: 'Continue' }).click()
  await page.getByRole('button', { name: 'Create passkey' }).click()
  await page.waitForURL(origin + '/sign-in')
  await page.getByRole('button', { name: 'Sign in with a passkey' }).click()
  await page.getByText('Today in Studio').waitFor()
  const seeded = invoke({ fixture: 'seed_products' })
  assert.equal(seeded.ok, true)
  const { a: skuA, b: skuB } = seeded.skus
  console.log('Seeded synthetic SKUs:', seeded.skus)
  console.log('PASS 0: Virtual passkey Studio sign-in on 390x844')

  // 1. Default-disabled check first: verify advanced templates & override controls stay hidden!
  advancedFlag = false
  await page.goto(origin + '/offers')
  await page.getByRole('button', { name: 'New offer' }).click()
  assert.equal(await page.getByText('Buy X, get Y').count(), 0, 'Advanced template leaked when disabled')
  await page.goto(origin + '/edit')
  await page.getByText('New order').waitFor()
  assert.equal(await page.getByText('Offer & price adjustment').count(), 0, 'Override UI leaked when disabled')
  console.log('PASS 1: Default-disabled boundary hides advanced templates & overrides')

  // Switch to isolated synthetic-enabled mode for P4E2B2 Studio journeys
  advancedFlag = true

  // 2. Promotion Creator: create BxGy, preview INELIGIBLE & ELIGIBLE basket, publish, compatibility, schedule/pause/end
  await page.goto(origin + '/offers')
  await page.getByRole('button', { name: 'New offer' }).click()
  await page.getByText('Buy X, get Y').click()
  await page.getByLabel('Offer name').fill('Synthetic BOGO 50%')
  await page.getByLabel('Buy quantity').fill('1')
  await page.getByLabel('Get quantity').fill('1')
  await page.getByLabel('Percentage off (e.g. 50 or 100)').fill('50')
  await page.getByLabel('Max times per order').fill('1')
  await page.locator('summary', { hasText: 'Qualifying pieces · All pieces' }).first().click()
  await page.locator('label', { hasText: 'Sora Knit Top · Ivory · M' }).first().click()
  await page.getByRole('button', { name: 'Save draft & preview' }).click()
  await page.getByText('Try a sample basket').waitFor()

  // Preview INELIGIBLE basket (qty 1) -> honest server reason, no publish button
  await page.getByLabel('Quantity').fill('1')
  await page.getByRole('button', { name: 'Preview price' }).click()
  await page.getByText('Needs at least 1 qualifying and 1 reward', { exact: false }).waitFor()
  assert.equal(await page.getByRole('button', { name: 'Publish offer' }).count(), 0)

  // Preview ELIGIBLE basket (qty 2) -> exact ৳600 saving & publish!
  await page.getByLabel('Quantity').fill('2')
  await page.getByRole('button', { name: 'Preview price' }).click()
  await page.getByText('Qualifies 1× (Buy 1 Get 1), saving ৳600', { exact: false }).waitFor()
  await page.getByLabel('I checked the saving, sample prices, conditions and dates.').check()
  await capture(page, 'studio-promo-preview-390')
  await page.getByRole('button', { name: 'Publish offer' }).click()
  await page.getByText('Offer published in the test shop.').waitFor()

  // Publish Free Delivery & a Scheduled Mix-and-Match via bridge/UI to test compatibility + schedule/pause/end
  const delivRes = invoke({
    fixture: 'publish_offer',
    rule: { name: 'Free Dhaka Delivery', type: 'delivery', value: 8000, skus: [skuA] },
    sample_items: [{ sku: skuA, quantity: 1 }],
  })
  const futureStart = new Date(Date.now() + 48 * 3600 * 1000 + 6 * 3600 * 1000).toISOString().slice(0, 16)
  invoke({
    fixture: 'publish_offer',
    rule: {
      name: 'Scheduled Mix 2 Save 150',
      type: 'mix_match',
      reward_type: 'fixed',
      value: 15000,
      bundle_quantity: 2,
      max_repetitions: 2,
      skus: [skuB],
      start: futureStart,
    },
    sample_items: [{ sku: skuB, quantity: 2 }],
  })

  await page.goto(origin + '/offers')
  await page.getByRole('heading', { name: 'Scheduled Mix 2 Save 150' }).waitFor()
  await page.getByText('Scheduled', { exact: true }).first().waitFor()
  await page.locator('summary', { hasText: 'Allowed automatic combinations' }).click()
  await page.locator('label', { hasText: 'Synthetic BOGO 50%' }).filter({ hasText: 'Free Dhaka Delivery' }).first().click()
  await page.getByRole('button', { name: 'Save allowed combinations' }).click()
  await page.getByText('Allowed automatic combinations updated.').waitFor()
  await capture(page, 'studio-offers-390')

  // Pause -> Resume -> End scheduled Mix & Match offer
  const mixCardSel = () =>
    page.locator('section.card').filter({ has: page.getByRole('heading', { name: 'Scheduled Mix 2 Save 150' }) })
  await mixCardSel().getByRole('button', { name: 'Pause' }).click()
  await page.getByText('Offer updated.').waitFor()
  await mixCardSel().getByRole('button', { name: 'Resume' }).click()
  await page.getByText('Offer updated.').waitFor()
  await mixCardSel().getByRole('button', { name: 'End' }).click()
  await page.getByText('Offer updated.').waitFor()
  console.log('PASS 2: Advanced BxGy + Preview ineligible/eligible + Publish + Compatibility + Schedule/Pause/Resume/End')

  // 3. Automatic Instagram orders (Direct confirmed + Pending) for later D4 tests!
  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Nadia Karim')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByLabel('Qty').fill('2')
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.locator('.total', { hasText: '৳1,800' }).first().waitFor()
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  const bogoOrder1 = Number(page.url().split('/').pop())

  // Create a second confirmed BOGO order (for voluntary return) and third (for merchant-fault return)
  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Farhana Islam')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByLabel('Qty').fill('2')
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  const bogoOrder2 = Number(page.url().split('/').pop())

  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Samira Haque')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByLabel('Qty').fill('2')
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  const bogoOrder3 = Number(page.url().split('/').pop())

  // Pending order with unknown delivery zone
  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Tania Sultana')
  await page.getByLabel('Delivery fee').selectOption('unknown')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.getByLabel('The customer agreed to these details and estimated range.').check()
  await page.getByRole('button', { name: 'Save pending · no reservation' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  await page.getByText('Saved as pending. No stock held.').waitFor()
  console.log('PASS 3: Automatic Instagram orders (direct confirmed + pending)')

  // 4. R1 / R2 / D3 Override journeys:
  // End BOGO + Delivery temporarily and publish C1 (20% off A) and C2 (10% off A) for the mandatory R1 regression!
  invoke({ fixture: 'end_all_offers' })
  invoke({
    fixture: 'publish_offer',
    rule: { name: 'C1 Best 20% Off', type: 'percent', value: 2000, skus: [skuA] },
    sample_items: [{ sku: skuA, quantity: 1 }],
  })
  invoke({
    fixture: 'publish_offer',
    rule: { name: 'C2 Alt 10% Off', type: 'percent', value: 1000, skus: [skuA] },
    sample_items: [{ sku: skuA, quantity: 1 }],
  })

  // 4a. Alternative single-campaign override with higher-payable consent
  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Razia Begum')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.locator('.total', { hasText: '৳1,040' }).first().waitFor()
  await page.locator('summary', { hasText: 'Offer & price adjustment' }).click()
  await page.getByText('Choose one alternative eligible campaign').click()
  await page.getByText('C2 Alt 10% Off', { exact: false }).first().click()
  await page.getByLabel('Reason for adjustment').selectOption('customer_request')
  await page.getByRole('button', { name: 'Preview adjusted offer' }).click()
  await page.getByText('Proposed total is ৳120 higher than automatic best pricing.').waitFor()
  await capture(page, 'studio-override-alt-390')
  assert.ok(await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).isDisabled())
  await page.getByLabel(/disclosed that this offer costs up to ৳120 more/i).check()
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  const altOrderId = Number(page.url().split('/').pop())
  await page.getByText('Alternative campaign override').first().waitFor()

  // 4b. Preserved historical override amendment (+ unrelated Product B) + Truthful R1 comparison + Live comparison + Reprice!
  await page.getByText('Edit order ↗').click()
  await page.getByText('Edit order', { exact: true }).waitFor()
  await page.getByLabel('Product and option').selectOption(String(skuB))
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.getByText('Preserved historical override · not a new automatic quote').waitFor()
  await page.getByText('Prior ৳1,160 → Proposed ৳1,760').waitFor()
  await page.getByText('Automatic ৳1,640 vs Preserved ৳1,760').waitFor()
  await page.getByRole('button', { name: 'Compare with today’s live automatic offers' }).click()
  await page.getByText('Today’s live automatic alternative (separate calculation)').waitFor()
  await capture(page, 'studio-preserved-r1-390')
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Save agreed changes' }).click()
  await page.waitForURL(new RegExp('/order/' + altOrderId + '$'))
  await page.getByText('Agreed changes saved.').waitFor()
  await page.locator('.total', { hasText: '৳1,760' }).first().waitFor()

  // Verify explicit reprice path on edit
  await page.getByText('Edit order ↗').click()
  await page.locator('summary', { hasText: 'Offer & price adjustment' }).click()
  await page.getByText('Switch to today’s automatic pricing').click()
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.locator('.total', { hasText: '৳1,640' }).first().waitFor()
  console.log('PASS 4a-b: Single-campaign alternative override, higher-payable consent, R1 preserved comparison, live compare & reprice')

  // 4c. Discretionary override + Lost delivery benefit consent (with Free Delivery active)
  invoke({ fixture: 'end_all_offers' })
  invoke({
    fixture: 'publish_offer',
    rule: { name: 'Free Delivery Active', type: 'delivery', value: 8000, skus: [skuA] },
    sample_items: [{ sku: skuA, quantity: 1 }],
  })
  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Meherun Nesa')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.locator('.total', { hasText: '৳1,200' }).first().waitFor()
  await page.locator('summary', { hasText: 'Offer & price adjustment' }).click()
  await page.getByText('Discretionary whole-taka discount').click()
  await page.getByLabel('Discretionary merchandise discount (whole taka)').fill('50')
  await page.getByLabel('Reason for adjustment').selectOption('loyalty_goodwill')
  await page.getByRole('button', { name: 'Preview adjusted offer' }).click()
  await page.getByText('Removes ৳80 automatic delivery saving.').waitFor()
  await page.getByLabel(/disclosed that this offer costs up to ৳30 more/i).check()
  await page.getByLabel(/disclosed that this removes up to ৳80 in automatic delivery savings/i).check()
  await page.getByLabel('The customer agreed to these details and total.').check()
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.waitForURL(/\/order\/\d+$/)
  const discOrderId = Number(page.url().split('/').pop())
  console.log('PASS 4c: Discretionary override + higher-payable + lost-delivery-benefit consent')

  // 4d. Stale proposal recovery (capacity=1 exhausted between quote and submit -> 409 refreshes quote in place!)
  invoke({ fixture: 'end_all_offers' })
  invoke({
    fixture: 'publish_offer',
    capacity: 1,
    rule: { name: 'Limited 1 Spot 15%', type: 'percent', value: 1500, skus: [skuA] },
    sample_items: [{ sku: skuA, quantity: 1 }],
  })
  await page.goto(origin + '/edit')
  await fillCustomer(page, 'Nusrat Jahan')
  await page.getByLabel('Delivery fee').selectOption('inside')
  await page.getByLabel('Product and option').selectOption(String(skuA))
  await page.getByRole('button', { name: 'Review order' }).click()
  await page.locator('.total', { hasText: '৳1,100' }).first().waitFor()
  await page.getByLabel('The customer agreed to these details and total.').check()
  // Exhaust the 1 spot in background!
  invoke({ fixture: 'exhaust_offer', sku: skuA, qty: 1 })
  await page.getByRole('button', { name: 'Create & confirm · reserve stock' }).click()
  await page.getByText('Prices or delivery terms changed. Review the order again.').waitFor()
  await page.locator('.total', { hasText: '৳1,280' }).first().waitFor()
  assert.equal(await page.getByLabel('The customer agreed to these details and total.').isChecked(), false, 'Agreement must reset on stale quote')
  assert.equal(await page.getByLabel('Full name').inputValue(), 'Nusrat Jahan', 'Customer input must be preserved')
  console.log('PASS 4d: Stale proposal 409 recovery resets consent, preserves inputs & updates authoritative quote')

  // 5. D4 Partial delivery acceptance on BOGO 50% order!
  invoke({ fixture: 'dispatch_order', order_id: bogoOrder1 })
  await page.goto(origin + '/order/' + bogoOrder1)
  await page.getByLabel('Delivery outcome').selectOption('partial')
  await page.getByRole('spinbutton', { name: 'Accepted' }).fill('1')
  await page.getByRole('button', { name: 'Calculate retained-basket total' }).click()
  await page.getByText('Authoritative revised liability').waitFor()
  await page.getByText('Retained merchandise', { exact: false }).first().waitFor()
  await capture(page, 'studio-d4-delivery-390')
  await page.getByLabel(/customer agreed to these accepted quantities/i).check()
  await page.getByRole('button', { name: 'Confirm verified outcome' }).click()
  await page.getByText('Delivery outcome saved.').waitFor()
  await page.getByText('Promotional delivery recalculation').waitFor()
  console.log('PASS 5: D4 partial delivery acceptance server preview, safeguard disclosure & commit')

  // 6. D4 Voluntary return (eligible retained-basket option) on BOGO 50% order!
  invoke({ fixture: 'dispatch_order', order_id: bogoOrder2 })
  invoke({ fixture: 'deliver_and_request_return', order_id: bogoOrder2, reason: 'mind', qty: 1 })
  await page.goto(origin + '/order/' + bogoOrder2)
  await page.getByText('Return credit treatment').waitFor()
  await page.getByText('Original allocated net (default)').waitFor()
  await page.getByText('Safeguarded retained-basket').waitFor()
  await page.getByText('Safeguarded retained-basket').click()
  await capture(page, 'studio-d4-return-voluntary-390')
  await page.getByLabel(/checked the customer’s rights/i).check()
  await page.getByRole('button', { name: 'Approve return' }).click()
  await page.getByText('Case updated.').waitFor()
  console.log('PASS 6: D4 voluntary return preview + safeguarded retained-basket approval')

  // 7. D4 Merchant-fault return protection (wrong/defect disables retained-basket!)
  invoke({ fixture: 'dispatch_order', order_id: bogoOrder3 })
  invoke({ fixture: 'deliver_and_request_return', order_id: bogoOrder3, reason: 'defect', qty: 1 })
  await page.goto(origin + '/order/' + bogoOrder3)
  await page.getByText('Merchant-fault protection: wrong or defective returns always keep original allocated net credit.').waitFor()
  const retainedRadio = page.locator('input[type="radio"][value="retained_basket"]')
  assert.equal(await retainedRadio.isDisabled(), true, 'Retained-basket radio must be disabled for merchant-fault returns')
  await page.getByLabel(/checked the customer’s rights/i).check()
  await page.getByRole('button', { name: 'Approve return' }).click()
  await page.getByText('Case updated.').waitFor()
  console.log('PASS 7: D4 merchant-fault protection blocks retained-basket and preserves original-net')

  // 8. Discretionary override voluntary return NEVER exposes retained-basket!
  invoke({ fixture: 'dispatch_order', order_id: discOrderId })
  invoke({ fixture: 'deliver_and_request_return', order_id: discOrderId, reason: 'mind', qty: 1 })
  await page.goto(origin + '/order/' + discOrderId)
  await page.getByText('Unconditional discretionary or legacy discount: uses original allocated net credit only.').waitFor()
  assert.equal(await page.locator('input[type="radio"][value="retained_basket"]').count(), 0, 'Retained-basket must NOT be rendered for discretionary overrides')
  console.log('PASS 8: Discretionary override return exposes original-net only (never retained-basket)')

  assert.deepEqual(errors, [], 'Unexpected browser errors: ' + errors.join('; '))
  console.log('ALL P4E2B2 CHECKPOINT 2 STUDIO MOBILE JOURNEYS PASSED (390x844 & 320x640, 0 errors)!')
} finally {
  await browser.close()
}
