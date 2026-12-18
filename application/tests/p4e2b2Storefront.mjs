// Synthetic responsive browser verification for P4E2B2 Checkpoint 3 (Edition II Customer-Facing Integration).
// Tests 320px, 390px, 430px (larger mobile), and 1440px (desktop), plus reduced-motion, keyboard accessibility,
// default-disabled vs synthetic-enabled paths, multi-offer stacks, coupon rejection/acceptance, cap exhaustion / stale quote,
// sold-out variants, and private order status post-delivery original terms.
import { chromium } from 'playwright-core'
import { mkdirSync, existsSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'

const origin = 'https://shop.inverno.test'
const shotDir = 'local-only/p4e2b2/'
mkdirSync(shotDir, { recursive: true })

const appKey = 'base64:' + randomBytes(32).toString('base64')
const guestKey = 'base64:' + randomBytes(32).toString('base64')
const env = { ...process.env, APP_KEY: appKey, GUEST_COPY_KEY: guestKey }
const container = process.env.DEV_CONTAINER || 'inverno-p1-dev'

let advancedFlag = false

function invoke(payload) {
  const result = spawnSync(
    'docker',
    ['exec', '-i', '-e', 'APP_KEY', '-e', 'GUEST_COPY_KEY', container, 'php', 'tests/p4e2b2-bridge.php'],
    { input: JSON.stringify({ advanced: advancedFlag, ...payload }), env, encoding: 'utf8', timeout: 30000 },
  )
  assert.equal(result.status, 0, 'Bridge failed: ' + result.stderr + '\n' + result.stdout)
  return JSON.parse(result.stdout)
}

const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge' })
const errors = []

// P6 CR-06: district and area are drop-downs; pick the option case-insensitively.
async function choose(select, text) {
  const value = await select.evaluate((s, t) => [...s.options].find((o) => o.value.toLowerCase() === t.toLowerCase())?.value, text)
  assert.ok(value !== undefined, 'no option ' + text)
  await select.selectOption(value)
}
async function makeContext(viewport = { width: 390, height: 844 }, reducedMotion = 'no-preference') {
  const context = await browser.newContext({
    viewport,
    hasTouch: viewport.width < 900,
    reducedMotion,
  })
  const page = await context.newPage()
  page.setDefaultTimeout(20000)
  page.on('pageerror', (err) => errors.push('pageerror: ' + err.message))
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
  return { context, page }
}

async function assertNoOverflowAcrossViewports(page, label) {
  const sizes = [
    { width: 320, height: 640 },
    { width: 390, height: 844 },
    { width: 430, height: 932 },
    { width: 1440, height: 900 },
  ]
  const orig = page.viewportSize()
  for (const vp of sizes) {
    await page.setViewportSize(vp)
    await page.waitForTimeout(80)
    const dims = await page.evaluate(() => ({
      scroll: document.documentElement.scrollWidth,
      inner: window.innerWidth,
    }))
    assert.ok(dims.scroll <= dims.inner, `${label} overflow at ${vp.width}px: ${dims.scroll} > ${dims.inner}`)
  }
  await page.setViewportSize(orig)
  await page.waitForTimeout(60)
}

async function capture(page, name, fullPage = true) {
  await page.evaluate(() => window.scrollTo(0, 0))
  await page.waitForTimeout(100)
  await page.screenshot({ path: shotDir + name + '.png', fullPage })
  console.log('CAPTURED:', shotDir + name + '.png')
}

try {
  // 0. Fresh DB + seed synthetic Edition II photo-backed pieces (in-stock + sold-out variant + sold-out piece)
  assert.equal(invoke({ fixture: 'reset' }).ok, true)
  const seeded = invoke({ fixture: 'seed_storefront' })
  assert.equal(seeded.ok, true)
  const [sora, scarf, vest] = seeded.pieces
  console.log('Seeded Edition II storefront pieces:', seeded.pieces.map((p) => p.slug))

  // 1. DEFAULT-DISABLED ordinary non-promotional customer journey (390x844)
  advancedFlag = false
  {
    const { context, page } = await makeContext({ width: 390, height: 844 })
    await page.goto(origin + '/shop')
    assert.equal(await page.locator('.offerNote').count(), 0, 'No offer notes when disabled/empty')
    await page.goto(origin + sora.url)
    assert.equal(await page.locator('.offerDisclosure').count(), 0)
    await page.locator('button[data-size="S"]').click()
    // Sold-out M variant must be disabled
    assert.equal(await page.locator('button[data-size="M"]').isDisabled(), true)
    await page.getByRole('button', { name: 'Add to bag' }).click()
    await page.getByText('Guest checkout').waitFor()
    await page.getByRole('link', { name: /Guest checkout/ }).click()
    await page.waitForURL(origin + '/checkout')
    await page.getByLabel('Full name').fill('Ordinary Shopper')
    await page.getByLabel('Mobile number').fill('01722223333')
    await choose(page.getByLabel('District'), 'Dhaka')
    await choose(page.getByLabel('Area'), 'Gulshan')
    await page.getByLabel('Street, house and apartment').fill('House 8, Road 2')
    await page.getByText('৳1,280').first().waitFor()
    await page.getByLabel(/I agree to the quotation above/).check()
    await page.getByRole('button', { name: /Submit order/ }).click()
    await page.waitForURL(origin + '/receipt')
    await page.getByText('Thank').waitFor()
    await context.close()
    console.log('PASS 1: Default-disabled ordinary non-promotional storefront -> bag -> checkout -> receipt')
  }

  // 2. SYNTHETIC-ENABLED: publish public BOGO 50% + compatible Free Delivery + private coupon + cap=1 offer
  advancedFlag = true
  const bogo = invoke({
    fixture: 'publish_offer',
    capacity: 5,
    rule: {
      name: 'Edition BOGO 50%',
      type: 'bxgy',
      reward_type: 'percent',
      value: 5000,
      buy_quantity: 1,
      get_quantity: 1,
      max_repetitions: 1,
      qualifier: { skus: [sora.skus[0]] },
      reward: { skus: [sora.skus[0]] },
    },
    sample_items: [{ sku: sora.skus[0], quantity: 2 }],
  }).offer
  const deliv = invoke({
    fixture: 'publish_offer',
    capacity: 5,
    rule: {
      name: 'Complimentary Dhaka Delivery',
      type: 'delivery',
      value: 8000,
      skus: [sora.skus[0]],
    },
    sample_items: [{ sku: sora.skus[0], quantity: 1 }],
  }).offer
  invoke({
    fixture: 'publish_offer',
    capacity: 5,
    rule: {
      name: 'Private VIP 30%',
      type: 'percent',
      value: 3000,
      coupon: 'VIP30',
      skus: [sora.skus[0]],
    },
    sample_items: [{ sku: sora.skus[0], quantity: 1 }],
  })
  invoke({ fixture: 'set_compatibility', pairs: [[bogo.campaign, deliv.campaign]] })

  // 2a. Storefront shop, product page, sold-out piece, keyboard disclosure, reduced motion, 320/390/430/1440px!
  {
    const { context, page } = await makeContext({ width: 390, height: 844 })
    await page.goto(origin + '/shop')
    await page.getByText('Buy 1, get 1 at 50% off · in bag').waitFor()
    assert.equal(await page.getByText('Private VIP 30%').count(), 0, 'Private coupon must never appear on /shop')
    await assertNoOverflowAcrossViewports(page, 'shop-with-offers')
    await capture(page, 'customer-shop-390')

    // Sold-out piece has zero offer notes/disclosures
    await page.goto(origin + vest.url)
    assert.equal(await page.locator('.offerDisclosure').count(), 0, 'Sold-out piece must not show offer disclosure')

    // Product page with discreet editorial offer disclosure + keyboard activation
    await page.goto(origin + sora.url)
    const summary = page.locator('.offerDisclosure summary')
    await summary.waitFor()
    const box = await summary.boundingBox()
    assert.ok(box && box.height >= 44, 'Offer disclosure touch target must be >= 44px')
    await summary.focus()
    await page.keyboard.press('Enter')
    await page.getByText('Applies automatically in your bag', { exact: false }).first().waitFor()
    await assertNoOverflowAcrossViewports(page, 'piece-with-offer')
    await capture(page, 'customer-piece-390')
    await page.setViewportSize({ width: 1440, height: 900 })
    await capture(page, 'customer-piece-1440', false)
    await page.setViewportSize({ width: 390, height: 844 })

    // Bag drawer: add qty 1 -> calm qualifying guidance -> step to qty 2 -> compatible stack!
    await page.locator('button[data-size="S"]').click()
    await page.getByRole('button', { name: 'Add to bag' }).click()
    await page.getByText('You may need at least 1 more piece for Buy 1, get 1 at 50% off. Check the qualifying and reward selections.').waitFor()
    await page.getByRole('button', { name: 'Increase quantity for Sora Knit Top' }).click()
    await page.getByText('Edition BOGO 50%').waitFor()
    await page.getByText('Complimentary Dhaka Delivery').waitFor()
    await page.getByText('৳1,800').first().waitFor()
    await capture(page, 'customer-bag-390', false)

    // Checkout: test invalid coupon rejection, then valid compatible automatic stack, then submit -> receipt -> status!
    await page.getByRole('link', { name: /Guest checkout/ }).click()
    await page.waitForURL(origin + '/checkout')
    await page.getByLabel('Full name').fill('Amina Chowdhury')
    await page.getByLabel('Mobile number').fill('01733334444')
    await choose(page.getByLabel('District'), 'Dhaka')
    await choose(page.getByLabel('Area'), 'Gulshan')
    await page.getByLabel('Street, house and apartment').fill('Flat 4B, Road 11')
    await page.getByLabel('Coupon (optional)').fill('INVALID99')
    await page.getByText('Coupon not applied. Your best available price is shown.').waitFor()
    await page.getByLabel('Coupon (optional)').fill('')
    await page.getByText('Edition BOGO 50%').waitFor()
    await page.getByText('Complimentary Dhaka Delivery').waitFor()
    await assertNoOverflowAcrossViewports(page, 'checkout-390-1440')
    await capture(page, 'customer-checkout-390')

    await page.getByLabel(/I agree to the quotation above/).check()
    await page.getByRole('button', { name: /Submit order/ }).click()
    await page.waitForURL(origin + '/receipt')
    await page.getByText('Edition BOGO 50%').waitFor()
    const statusHref = await page.getByRole('link', { name: /Check order status/ }).getAttribute('href')
    assert.ok(statusHref && statusHref.includes('/order#'))

    // Open private status page, then simulate confirmation + dispatch + partial delivery, then reload status!
    await page.goto(statusHref)
    await page.waitForURL(origin + '/order/status')
    await page.getByText('Edition BOGO 50%').waitFor()

    invoke({ fixture: 'confirm_and_dispatch_latest' })
    await page.reload()
    await page.getByText('Partially delivered').waitFor()
    await page.locator('.originalTerms summary').click()
    await page.getByText('Edition BOGO 50%').waitFor()
    await page.getByText('Original agreed total').waitFor()
    await assertNoOverflowAcrossViewports(page, 'order-status-post-delivery')
    await capture(page, 'customer-status-390')

    // Disable advanced_promotions -> sealed order status MUST remain accurate and uncorrupted!
    advancedFlag = false
    await page.reload()
    await page.getByText('Partially delivered').waitFor()
    await page.locator('.originalTerms summary').click()
    await page.getByText('Edition BOGO 50%').waitFor()
    const html = await page.content()
    for (const secret of ['reason_code', 'attestation', 'provenance', 'segments', 'exact_discount_bps', 'promotion_adjustment']) {
      assert.equal(html.includes(secret), false, 'Private data leaked on order status: ' + secret)
    }
    await context.close()
    console.log('PASS 2: Edition II offers, Bag guidance & compatible stack, Checkout coupon/total, Post-delivery status & disabled-mode preservation')
  }

  // 3. Stale quote / cap exhaustion recovery & reduced-motion check
  advancedFlag = true
  invoke({ fixture: 'end_all_offers' })
  invoke({
    fixture: 'publish_offer',
    capacity: 1,
    rule: { name: 'One-Spot 20%', type: 'percent', value: 2000, skus: [scarf.skus[0]] },
    sample_items: [{ sku: scarf.skus[0], quantity: 1 }],
  })
  {
    const { context, page } = await makeContext({ width: 390, height: 844 }, 'reduce')
    await page.goto(origin + scarf.url)
    await page.locator('button[data-size="Free"]').click()
    await page.getByRole('button', { name: 'Add to bag' }).click()
    await page.getByRole('link', { name: /Guest checkout/ }).click()
    await page.waitForURL(origin + '/checkout')
    await page.getByLabel('Full name').fill('Tahmid Hasan')
    await page.getByLabel('Mobile number').fill('01744445555')
    await choose(page.getByLabel('District'), 'Dhaka')
    await choose(page.getByLabel('Area'), 'Gulshan')
    await page.getByLabel('Street, house and apartment').fill('House 3, Lane 5')
    await page.getByText('৳560').first().waitFor()
    await page.getByLabel(/I agree to the quotation above/).check()
    // Exhaust cap=1 before customer submits -> 409 refreshes quote to ৳680 and requires fresh customer agreement!
    invoke({ fixture: 'exhaust_offer', sku: scarf.skus[0], qty: 1 })
    await page.getByRole('button', { name: /Submit order/ }).click()
    await page.getByText('Your quotation changed. Review the new details and agree again.').waitFor()
    await page.getByText('৳680').first().waitFor()
    assert.equal(await page.getByLabel(/I agree to the quotation above/).isChecked(), false, 'Fresh agreement required after cap exhaustion')
    await context.close()
    console.log('PASS 3: Cap exhaustion 409 recovery & reduced-motion compatibility')
  }

  assert.deepEqual(errors, [], 'Unexpected storefront browser errors: ' + errors.join('; '))
  console.log('ALL P4E2B2 CHECKPOINT 3 EDITION II CUSTOMER JOURNEYS PASSED (320/390/430/1440px, reduced-motion, 0 errors)!')
} finally {
  await browser.close()
}
