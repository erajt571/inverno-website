// Run only against the disposable, loopback-only Edition II commerce fixture.
import { chromium } from 'playwright-core'
import { mkdirSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'
const studio = 'https://studio.inverno.test',
  shop = 'https://shop.inverno.test'
const corrections = process.argv.includes('exit')
const payments = process.argv.includes('payments')
const deliveries = process.argv.includes('deliveries')
const cases = process.argv.includes('cases')
const settlements = process.argv.includes('settlements')
const promotions = process.argv.includes('promotions')
const dir = promotions ? 'local-only/p4d/' : settlements
  ? 'local-only/p4c/'
  : cases
    ? 'local-only/p4b2/'
    : deliveries
      ? 'local-only/p4b1/'
      : payments
        ? 'local-only/p4a/'
        : corrections
          ? 'local-only/p3f/'
          : 'local-only/p3e/'
mkdirSync(dir, { recursive: true })
const browser = await chromium.launch({
  channel: process.env.BROWSER_CHANNEL || 'msedge',
})
const faults = []
let lose = '',
  lost = false
function cli(cmd, input) {
  const r = spawnSync(
    'docker',
    [
      'exec',
      '-i',
      promotions || corrections || payments || deliveries || cases || settlements
        ? 'fweb'
        : 'inverno-e-visual',
      'sh',
      '-c',
      '. /tmp/visual && ' + cmd,
    ],
    { input, encoding: 'utf8' },
  )
  assert.equal(r.status, 0)
  return r.stdout
}
async function setup(p) {
  p.setDefaultTimeout(18000)
  p.on('pageerror', (e) => faults.push(e.name))
  p.on('dialog', (d) => d.accept())
  await p.route('**/*', async (route) => {
    const req = route.request(),
      url = new URL(req.url())
    if (![studio, shop].includes(url.origin)) return route.abort()
    const headers = await req.allHeaders()
    if (
      url.hash ||
      headers.referer?.includes('#') ||
      /01700|Fixture|token=/.test(url.search)
    )
      faults.push('private URL')
    const res = await local(req, url, headers)
    if (url.origin === shop && /^\/(shop$|products\/)/.test(url.pathname)) {
      if (
        !res.headers['cache-control']?.includes('must-revalidate') ||
        res.headers['set-cookie']
      )
        faults.push('public cache or cookie')
    } else if (!/^\/(build|edition|photos)\//.test(url.pathname)) {
      if (
        !res.headers['cache-control']?.includes('no-store') ||
        res.headers['referrer-policy'] !== 'no-referrer' ||
        !res.headers['x-robots-tag']?.includes('noindex')
      )
        faults.push('headers')
      if (res.status >= 400) console.log(req.method(), url.pathname, res.status)
    }
    if (lose === url.pathname && req.method() === 'POST' && res.status < 300) {
      lose = ''
      lost = true
      return route.abort('failed')
    }
    await route.fulfill(res)
  })
}
const p = await (
  await browser.newContext({
    viewport: { width: 390, height: 844 },
    hasTouch: true,
  })
).newPage()
const guest = await (
  await browser.newContext({
    viewport: { width: 390, height: 844 },
    hasTouch: true,
  })
).newPage()
const click = (text) => p.getByText(text, { exact: true }).first().click()
const label = (name) => p.getByLabel(name, { exact: true })
const wait = async (text) =>
  p.getByText(text, { exact: true }).first().waitFor()
const resize = (width) =>
  p.setViewportSize({ width, height: width > 800 ? 900 : 844 })
async function shot(name, fullPage = false) {
  await p.evaluate(() => {
    scrollTo(0, 0)
    document.activeElement?.blur()
  })
  await p.waitForTimeout(120)
  assert.ok(
    await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
    name + ' overflow',
  )
  const viewport = p.viewportSize()
  if (fullPage)
    await p.setViewportSize({
      ...viewport,
      height: await p.evaluate(() => document.documentElement.scrollHeight),
    })
  await p.screenshot({
    path: dir + name + '.png',
    mask: [
      p.locator(
        '.private:visible, input:not([type=checkbox]):not([type=radio]):visible,textarea:visible',
      ),
    ],
    maskColor: '#dddcd3',
  })
  if (fullPage) await p.setViewportSize(viewport)
  console.log(name, 'passed')
}
async function enrol() {
  const cdp = await p.context().newCDPSession(p)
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
  assert.equal(cli('php tests/browser.php', '{"fixture":"reset"}'), 'true')
  const grant = cli('php artisan studio:enrol --no-ansi', 'yes\n').match(
    /^[\w-]{43}$/m,
  )?.[0]
  assert.ok(grant)
  await p.goto(studio + '/enrol')
  await label('Setup code').fill(grant)
  await click('Continue')
  await click('Create passkey')
  await click('Sign in with a passkey')
  await wait('Today in Studio')
}
async function promotionChecks() {
  const width = async (page) => assert.ok(await page.evaluate(() =>
    document.documentElement.scrollWidth <= innerWidth))
  await click('Promotions ↗')
  await wait('New offer')
  if (!process.argv.includes('published')) {
    await click('New offer')
    await label('Offer name').fill('December sample')
    await p.getByRole('textbox', {name:'Percentage off'}).fill('15')
    await click('Minimums, dates & limits')
    await label('Confirmed order limit').fill('1')
    await shot('creator-390')
    await click('Save draft & preview')
    await wait('Try a basket')
    await resize(320)
    await label('Quantity').fill('9')
    await click('Preview price')
    await p.locator('#deskError').getByText(/Not enough stock/).waitFor()
    await label('Quantity').fill('1')
    await click('Preview price')
    await p.getByText(/With this offer/).waitFor()
    await shot('preview-320', true)
    await p.getByLabel(/I checked the saving/).check()
    lose = '/desk/offer'
    await click('Publish offer')
    await click('Retry safely')
    await wait('Offer published in the test shop.')
    assert.ok(lost)
  }
  await resize(320)
  if (await p.getByText('Resume', { exact:true }).count()) await click('Resume')
  await wait('Pause')
  await guest.goto(shop + '/shop')
  await guest.evaluate(async () => {
    const bag = await (await fetch('/bag')).json()
    const sku = bag.pieces.find(v => v.name === 'Pointelle cardigan').variants[0].sku
    localStorage.setItem('inverno.bag',JSON.stringify([{sku,quantity:1}]))
  })
  await guest.locator('[data-panel="bag"]').click()
  await guest.locator('.bagFoot').getByText('You save').waitFor()
  await width(guest)
  await guest.locator('.bagFoot a').click()
  for (const [field, value] of Object.entries({
    name: 'Fixture', phone: '01700000000', district: 'Sample', area: 'Garden', address: 'Test lane',
  })) await guest.locator('[name="contact[' + field + ']"]').fill(value)
  await guest.locator('#coupon').fill('MISSING')
  await guest.getByText(/Coupon not applied/).waitFor()
  await guest.locator('#quotation').getByText('৳930', {exact:true}).waitFor()
  await width(guest)
  await guest.setViewportSize({width:320,height:844})
  await guest.locator('.agreement input').check()
  await click('Pause')
  await wait('Resume')
  await guest.locator('#place').click()
  await guest.getByText(/Your quotation changed/).waitFor()
  assert.ok(!await guest.locator('.agreement input').isChecked())
  await width(guest)
  await click('Resume')
  await wait('Pause')
  await guest.locator('#coupon').fill('')
  await guest.locator('#quotation').getByText('৳930', {exact:true}).waitFor()
  await guest.locator('.agreement input').check()
  lose = '/checkout'
  lost = false
  await guest.locator('#place').click()
  await guest.locator('#retry').click()
  await guest.locator('#privateLink').waitFor()
  assert.ok(lost)
  await guest.getByText('Offer savings').waitFor()
  await width(guest)
  await guest.goto(await guest.locator('#privateLink').inputValue())
  await guest.waitForURL(shop+'/order/status')
  await guest.getByText('Offer savings').waitFor()
  await width(guest)
  await manual(true)
  await shot('instagram-320',true)
  await resize(390)
  await p.goto(studio+'/orders?state=pending')
  await p.locator('.orderRow a').first().click()
  await wait('Confirm order')
  await p.getByLabel(/customer agreed/).check()
  await click('Confirm & reserve')
  await p.getByText(/has reached its limit/).waitFor()
  await shot('limit-390')
  console.log('Promotion preview, cap, lost response, bag, stale agreement, receipt and status passed')
}
async function website() {
  await guest.goto(shop + '/checkout')
  const sku = await guest.evaluate(async () => {
    const bag = await (await fetch('/bag')).json()
    return bag.pieces.find((v) => v.name === 'Pointelle cardigan').variants[0]
      .sku
  })
  await guest.evaluate(
    (sku) =>
      localStorage.setItem(
        'inverno.bag',
        JSON.stringify([{ sku, quantity: 1 }]),
      ),
    sku,
  )
  await guest.reload()
  for (const [field, value] of Object.entries({
    name: 'Fixture',
    phone: '01700000000',
    district: 'Sample',
    area: 'Garden',
    address: 'Test lane',
  }))
    await guest.locator('[name="contact[' + field + ']"]').fill(value)
  await guest.locator('#quotation').getByText('৳80', { exact: true }).waitFor()
  const other = await guest.context().newPage()
  await setup(other)
  await other.goto(shop + '/checkout')
  await guest.locator('.agreement input').check()
  lose = '/checkout'
  await guest.locator('#place').click()
  await guest.locator('#retry').waitFor()
  assert.ok(lost)
  if (corrections) {
    for (const message of [
      /lost the response/,
      /wait a minute/,
      /expired or changed/,
    ]) {
      await guest.locator('#retry').click()
      await guest.locator('#message').filter({ hasText: message }).waitFor()
      assert.ok(await guest.locator('#place').isDisabled())
      assert.ok(
        (await guest.getByLabel('Full name').inputValue()) === 'Fixture',
      )
    }
    await guest.screenshot({
      path: dir + 'checkout-recovery.png',
      fullPage: true,
      maskColor: '#dddcd3',
      mask: [guest.locator('input, textarea')],
    })
  }
  await other.reload()
  await other.locator('#privateLink').waitFor()
  assert.ok(
    await other.evaluate(() => localStorage.getItem('inverno.bag') === '[]'),
  )
  await other.evaluate(
    (sku) =>
      localStorage.setItem(
        'inverno.bag',
        JSON.stringify([{ sku, quantity: 2, submitted: crypto.randomUUID() }]),
      ),
    sku,
  )
  if (corrections) await guest.locator('#retry').click()
  else await guest.reload()
  await guest.locator('#privateLink').waitFor()
  assert.equal(
    await guest.evaluate(
      () => JSON.parse(localStorage.getItem('inverno.bag'))[0].quantity,
    ),
    2,
  )
  if (corrections) {
    await guest.screenshot({
      path: dir + 'original.png',
      fullPage: true,
      maskColor: '#dddcd3',
      mask: [guest.locator('.reference, input')],
    })
    await other.locator('#restart button').click()
    await other.locator('#place').waitFor()
    assert.equal(
      await other.evaluate(
        () => JSON.parse(localStorage.getItem('inverno.bag'))[0].quantity,
      ),
      2,
    )
  }
  const link = await guest.locator('#privateLink').inputValue()
  await guest.goto(link)
  await guest.waitForURL(shop + '/order/status')
  await other.close()
  console.log('lost response, second-tab recovery and unrelated bag passed')
}
async function manual(direct, index = 1, zone = 'inside', quantity = 1) {
  await p.goto(studio + '/edit')
  for (const [name, value] of Object.entries({
    'Full name': 'Sample Owner',
    Mobile: '01700000000',
    District: 'Sample',
    Area: 'Garden',
    'Delivery address': 'Test lane',
  }))
    await label(name).fill(value)
  await p.getByLabel('Delivery fee').selectOption(zone)
  if (corrections) {
    await p.locator('.jump').press('Enter')
    assert.ok(await p.evaluate(() => document.activeElement?.id === 'pieces'))
    const choices = await p.getByLabel('Product and option').innerText()
    assert.match(choices, /Sample Plain · Single option/)
    assert.match(choices, /Sample Colour · Wine/)
    assert.match(choices, /Sample Recorded · One size/)
  }
  await p.getByLabel('Product and option').selectOption({ index })
  if (quantity !== 1) await label('Qty').fill(String(quantity))
  await click('Review order')
  await wait('Review with customer')
  if (!direct && !corrections && !payments) await shot('03-instagram', true)
  await p.getByLabel(/customer agreed/).check()
  await click(
    direct
      ? 'Create & confirm · reserve stock'
      : 'Save pending · no reservation',
  )
  if (corrections && direct && (lose || lost)) {
    await click('Retry safely')
    await p.getByText(/wait a minute/).waitFor()
    assert.ok(await p.getByText(/Create & confirm/).isDisabled())
    await shot('studio-recovery')
    await click('Retry safely')
    await p.getByText(/session ended/).waitFor()
    await p.context().clearCookies()
    await click('Sign in & retry safely')
  }
  if (corrections && !direct) {
    await click('Retry safely')
    await p.getByText(/wait a minute/).waitFor()
    await click('Retry safely')
  }
  await wait(direct ? 'Pack this order' : 'Confirm order')
}
async function webFlow() {
  await p.goto(studio + '/home')
  await wait('Pointelle cardigan')
  await shot('01-home')
  await p.locator('.orderRow a').first().click()
  await wait('Confirm order')
  await shot('02-request', true)
  await p.getByLabel(/customer agreed/).check()
  lose = '/desk/change'
  lost = false
  await click('Confirm & reserve')
  await click('Retry safely')
  assert.ok(lost)
  await wait('Pack this order')
  await p.getByLabel(/Pointelle cardigan/).check()
  await click('Mark packed')
  await wait('Handover')
  await label('REDX tracking ID').fill('TEST-TRACK')
  await p.getByLabel(/REDX has collected/).check()
  await shot('04-handover', true)
  await click('Mark dispatched')
  await wait('With REDX')
  await click('Correct tracking')
  await label('New tracking ID').fill('TEST-CORRECTED')
  await click('Save tracking')
  await wait('TEST-CORRECTED')
  await guest.reload()
  await guest.getByText(/TEST-CORRECTED/).waitFor()
  await p
    .locator('summary')
    .filter({ hasText: 'Private customer link' })
    .click()
  await p.getByLabel(/verified the customer/).check()
  await click('Reveal to copy')
  await label('Private link').waitFor()
  const first = await label('Private link').inputValue()
  await click('Hide')
  await p.getByLabel(/verified the customer/).check()
  await click('Replace link')
  await label('Private link').waitFor()
  const second = await label('Private link').inputValue()
  assert.ok(first !== second)
  assert.equal((await guest.reload()).status(), 403)
  await guest.goto(second)
  await guest.waitForURL(shop + '/order/status')
  await click('Hide')
  await shot('05-link-controls', true)
  await click('Revoke link')
  await wait('Link revoked.')
  assert.equal((await guest.reload()).status(), 403)
  console.log('dispatch, status, fresh copy, rotation and revoke passed')
}
async function operations() {
  await resize(430)
  if (!process.argv.includes('batch')) {
    await manual(true, 3)
    await p.getByLabel(/Argyle cardigan/).check()
    await click('Mark packed')
    await wait('Handover')
    await click('Edit order ↗')
    await label('Qty').fill('2')
    await click('Review order')
    await wait('New agreement')
    await shot('06-edit', true)
    await p.getByLabel(/customer agreed/).check()
    await click('Save agreed changes')
    await wait('Pack this order')
    await manual(true, 7)
  }
  await resize(1440)
  await p.goto(studio + '/orders?state=confirmed&source=instagram')
  await p.locator('.orderRow a').first().waitFor()
  await shot('07-orders')
  const boxes = p.locator('.orderRow input')
  await boxes.first().check()
  await boxes.nth(1).check()
  await click('Review 2')
  await wait('Packing review')
  for (const c of await p.locator('.batchGrid input[type=checkbox]').all())
    await c.check()
  await click('Check final details')
  await wait('Mark packed · 2')
  const other = await p.context().newPage()
  await setup(other)
  await other.setViewportSize({ width: 430, height: 844 })
  await other.goto(studio + '/stock')
  const argyle = other.locator('section').filter({ hasText: 'Argyle cardigan' })
  await argyle.locator('a.levels').first().click()
  await other.getByRole('combobox', { name: 'Change' }).selectOption('correct')
  await other.getByLabel('Actual physical count').fill('1')
  await other.getByText('Save count').click()
  await other.getByText('Count recorded.').waitFor()
  await click('Mark packed · 2')
  await wait('Saved · Packed')
  await p.getByText(/1 saved · 1 need attention/).waitFor()
  await shot('08-mixed')
  await other.getByText(/1 short/).waitFor()
  await other.screenshot({
    path: dir + '09-shortage.png',
    mask: [other.locator('.private:visible')],
    maskColor: '#dddcd3',
  })
  await other.getByLabel('Units to add').fill('3')
  await other.getByText('Save count').click()
  await other.getByLabel('Units to add').waitFor()
  await other.locator('.stats b').first().filter({ hasText: /^4$/ }).waitFor()
  await other.close()
  await click('Check final details')
  await click('Mark packed · 1')
  await p.getByText(/2 saved · 0 need attention/).waitFor()
  await p.goto(studio + '/orders?state=packed')
  await boxes.first().check()
  await boxes.nth(1).check()
  await click('Review 2')
  await wait('Handover review')
  const cards = p.locator('.batchGrid section')
  await cards.first().getByLabel('REDX tracking ID').fill('TEST-SECOND')
  await cards.nth(1).getByLabel('Tracking unavailable').check()
  await cards
    .nth(1)
    .getByLabel(/Why is tracking/)
    .fill('Awaiting printed ID')
  await cards
    .nth(1)
    .getByLabel(/verified this exception/)
    .check()
  for (const c of await p.getByLabel(/REDX has collected/).all())
    await c.check()
  await click('Check final details')
  await wait('Dispatch · 2')
  await shot('10-batch')
  await click('Dispatch · 2')
  await p.getByText(/2 saved · 0 need attention/).waitFor()
  await p.goto(studio + '/stock')
  await wait('Inventory')
  await shot('11-inventory')
  await resize(320)
  await p.goto(studio + '/stock?show=issues')
  await p.getByText(/No matching options/).waitFor()
  await shot('12-empty')
  console.log(
    'edit, repack, shortage between preview and pack, mixed results, retry, tracking and verified exception passed',
  )
}

// Inject a lost response only after the real server has saved it. Never log bodies.
function interrupt(page, path, refusals) {
  let original
  return page.route('**' + path, async (route) => {
    const req = route.request()
    if (req.method() !== 'POST') return route.fallback()
    if (!original) {
      original = req.postData()
      const result = await local(
        req,
        new URL(req.url()),
        await req.allHeaders(),
      )
      assert.ok(result.status < 300)
      lost = true
      lose = ''
      return route.abort('failed')
    }
    assert.ok(original === req.postData(), 'retry changed the original body')
    const status = refusals.shift()
    if (status) return route.fulfill({ status, json: {} })
    return route.fallback()
  })
}

async function dimensions() {
  const plain = await (
    await browser.newContext({
      javaScriptEnabled: false,
      viewport: { width: 320, height: 740 },
    })
  ).newPage()
  await setup(plain)
  await guest.goto(shop + '/shop')
  const pieces = await guest.evaluate(
    async () => (await (await fetch('/bag')).json()).pieces,
  )
  for (const name of [
    'Sample Plain',
    'Sample Colour',
    'Sample Recorded',
    'Pointelle cardigan',
    'Argyle cardigan',
  ]) {
    const item = pieces.find((v) => v.name === name)
    assert.ok(item)
    assert.ok(item.variants.every((x) => !('limit' in x)))
    const v = item.variants.find((x) => x.status === 'Available')
    await guest.goto(shop + item.url)
    const button = guest.locator('[data-add]')
    await button.waitFor()
    if (item.variants.length === 1) {
      assert.ok(await button.isEnabled())
      assert.equal(
        (await guest.locator('.info').innerText()).includes('One size'),
        name === 'Sample Recorded',
      )
    } else {
      assert.ok(await button.isDisabled())
      await guest.locator('[data-sku="' + v.sku + '"]').press('Enter')
    }
    if (name === 'Sample Plain') {
      await button.scrollIntoViewIfNeeded()
      await guest.screenshot({ path: dir + 'single-option.png' })
    }
    await button.click()
    await guest.locator('.bagLine').waitFor()
    assert.equal(
      (
        await guest.locator('.bagLine select option:checked').innerText()
      ).includes('One size'),
      name === 'Sample Recorded',
    )
    await guest.goto(shop + '/checkout')
    await guest.locator('.quotedPiece').waitFor()
    assert.equal(
      (await guest.locator('#quotation').innerText()).includes('One size'),
      name === 'Sample Recorded',
    )
    await guest.evaluate(() => localStorage.removeItem('inverno.bag'))
    await plain.goto(shop + item.url)
    const select = plain.locator('.plainBuy select')
    if (item.variants.length > 1) await select.selectOption(String(v.sku))
    assert.equal(await select.inputValue(), String(v.sku))
    await plain.locator('.plainBuy button').click()
    await plain.locator('#quotation').waitFor()
    assert.equal(
      (await plain.locator('#quotation').innerText()).includes('One size'),
      name === 'Sample Recorded',
    )
  }
  await plain.context().clearCookies()
  for (const [field, value] of Object.entries({
    name: 'Sample',
    phone: '01700000000',
    district: 'Sample',
    area: 'Garden',
    address: 'Test lane',
  }))
    await plain.locator('[name="contact[' + field + ']"]').fill(value)
  await plain.locator('.agreement input').check()
  await plain.locator('#place').click()
  await plain.getByText(/couldn’t verify this request/).waitFor()
  await plain.close()
  console.log('optional dimensions and no-script expiry passed')
}

async function exitChecks() {
  if (!process.argv.includes('ops')) {
    await dimensions()
    await interrupt(guest, '/checkout', [503, 429, 419])
    await website()
    await p.goto(studio + '/orders?state=pending&source=website')
    await p.locator('.orderRow a').first().click()
    await click('Edit order ↗')
    await label('Qty').fill('2')
    await p.getByLabel('Delivery fee').selectOption('outside')
    await click('Review order')
    await wait('New agreement')
    await p.getByLabel(/customer agreed/).check()
    await click('Save agreed changes')
    await wait('Confirm order')
    await guest.reload()
    await guest.getByText('৳2,120', { exact: true }).waitFor()
    await guest.getByText(/Pointelle cardigan × 2/).waitFor()
    await click('Cancel order')
    await wait('Cancelled before dispatch. No stock held.')
    await guest.reload()
    await guest.getByText('No payment due.', { exact: true }).waitFor()
    await guest.screenshot({
      path: dir + 'customer-cancellation.png',
      fullPage: true,
      maskColor: '#dddcd3',
      mask: [guest.locator('.reference')],
    })
  }
  lost = false
  await interrupt(p, '/desk/direct', [429, 401])
  lose = '/desk/direct'
  await manual(true)
  assert.ok(lost)
  await p.unroute('**/desk/direct')
  lost = false
  await manual(true)
  await resize(1440)
  await p.goto(studio + '/orders?state=confirmed&source=instagram')
  const boxes = p.locator('.orderRow input')
  await boxes.first().waitFor()
  assert.equal(await boxes.count(), 2)
  await boxes.first().check()
  await boxes.nth(1).check()
  await click('Review 2')
  await wait('Packing review')
  for (const c of await p.locator('.batchGrid input').all()) await c.check()
  await click('Check final details')
  await wait('Mark packed · 2')
  let missing
  await p.route('**/desk/batch', async (route) => {
    const req = route.request()
    const rows = req.postDataJSON().data.rows
    if (missing) {
      assert.ok(rows.length === 1 && JSON.stringify(rows[0]) === missing)
      return route.fallback()
    }
    const res = await local(req, new URL(req.url()), await req.allHeaders())
    const data = JSON.parse(res.body)
    assert.ok(data.rows.every((r) => r.ok))
    missing = JSON.stringify(rows[1])
    data.rows[1] = { ok: false, code: 503 }
    await route.fulfill({ ...res, body: JSON.stringify(data) })
  })
  await click('Mark packed · 2')
  await wait('Saved · Packed')
  await shot('batch-recovery')
  await click('Retry safely')
  await p.getByText(/2 saved · 0 need attention/).waitFor()
  await resize(320)
  await interrupt(p, '/desk/pending', [429])
  await manual(false)
  await p.locator('.jump').press('Enter')
  assert.ok(await p.evaluate(() => document.activeElement?.id === 'nextAction'))
  await click('Cancel order')
  await wait('Cancelled before dispatch. No stock held.')
  await wait('No payment due.')
  await shot('cancelled', true)
  await p.goto(studio + '/stock')
  await wait('Sample Plain')
  await p.getByText('Sample Plain', { exact: true }).scrollIntoViewIfNeeded()
  assert.ok(
    await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
  )
  await p.screenshot({ path: dir + 'stock.png', mask: [p.locator('.private')] })
  for (const page of process.argv.includes('ops') ? [p] : [guest, p])
    assert.ok(
      await page.evaluate(
        () =>
          !/Fixture|Sample Owner|01700|Test lane|order#|csrf/i.test(
            JSON.stringify([localStorage, sessionStorage]),
          ),
      ),
    )
  console.log(
    'direct loss, throttle, real session loss, passkey replay, partial batch, cancelled order passed',
  )
}

async function settlementChecks() {
  if (process.argv.includes('reopened')) {
    await p.goto(studio + '/settlements')
    await resize(320)
    const original = p.locator('.card').filter({ hasText: 'Batch 1 ·' })
    await original.getByText('Allocation & charges').click()
    await original.getByText('Earlier entries').click()
    await original.getByText(/Gross matched ৳1,080/).waitFor()
    await p
      .locator('.card')
      .filter({ hasText: 'Batch 5 ·' })
      .getByText('Review batch')
      .click()
    await p.locator('.choices input[type=checkbox]').first().check()
    await label('Partial payout').check()
    await label('Gross to cover').fill('32.01')
    await wait('Exact match · ৳32.01')
    await click('Update batch')
    await wait('Batch updated.')
    await p.locator('#review').getByText('৳1,047.98', { exact: true }).waitFor()
    await shot('residual', true)
    console.log(
      'Previous bank evidence and partial match to an existing receipt passed',
    )
    return
  }
  if (!process.argv.includes('shipped')) {
    await manual(true)
    await p.locator('#nextAction input[type=checkbox]').check()
    await click('Mark packed')
    await label('REDX tracking ID').fill('BANK-TEST')
    await p.getByLabel(/REDX has collected/).check()
    await click('Mark dispatched')
    await click('Confirm verified outcome')
    await wait('Delivery outcome saved.')
    await label('Actual gross in taka').fill('1080')
    await click('Verify collection · ৳1,080')
    await wait('Courier record saved.')
  }
  await p.goto(studio + '/payments')
  await p.locator('a[href="/settlements"]').click()
  await p.locator('.choices input[type=checkbox]').first().check()
  await label('Actual bank receipt · ৳').fill('1000')
  await wait('Unexplained · ৳80')
  await shot('receipt', true)
  await interrupt(p, '/desk/settle', [429])
  await click('Save receipt')
  await click('Retry safely')
  await p.getByText(/wait a minute/).waitFor()
  await click('Retry safely')
  await wait('Bank record saved.')
  await p.unroute('**/desk/settle')
  assert.equal(await p.getByText('Review batch', { exact: true }).count(), 1)
  await click('Review batch')
  await click('Review an unresolved difference')
  await label('I reviewed this difference').check()
  await p.getByLabel(/I attribute/).check()
  await click('Update batch')
  await wait('Batch updated.')
  await wait('Estimated charges · ৳80 · unverified')
  await resize(320)
  await shot('estimate', true)
  await click('Review batch')
  await label('Verified deductions · optional').fill('80')
  await wait('Exact match · ৳1,080')
  await click('Update batch')
  await p
    .getByText(/· Verified$/)
    .first()
    .waitFor()
  await label('Include fully covered and zero gross').check()
  await click('Gross, costs & corrections')
  await click('Correct gross')
  await label('Corrected total gross · ৳').fill('1079.99')
  await label('I checked the actual evidence').check()
  await click('Review & correct gross')
  await wait('Gross corrected. Review affected batches.')
  await wait('Unallocated bank receipt · ৳1,000')
  await shot('reopened', true)
  await label('Actual bank receipt · ৳').fill('32.01')
  await click('Save receipt')
  await wait('Bank record saved.')
  await wait('Unallocated bank receipt · ৳32.01')
  console.log(
    'Mobile bank receipt, identical retry after loss and 429, estimate, verification, reopening and unmatched receipt passed',
  )
}

async function caseChecks() {
  await manual(true)
  await p.locator('#nextAction input[type=checkbox]').check()
  await click('Mark packed')
  await label('REDX tracking ID').fill('ORIGINAL-TEST')
  await p.getByLabel(/REDX has collected/).check()
  await click('Mark dispatched')
  await click('Confirm verified outcome')
  await wait('Delivery outcome saved.')
  await label('Actual gross in taka').fill('1080')
  await click('Verify collection · ৳1,080')
  await wait('Courier record saved.')
  await click('New return or exchange')
  await p.getByRole('combobox', { name: 'Reason' }).selectOption('fit')
  const requested = await p
    .locator('#cases input[type=datetime-local]')
    .inputValue()
  await p.locator('#cases input[type=time]').fill(requested.slice(-5))
  await click('Save request')
  await wait('Return request saved.')
  const casePath = new URL(p.url()).pathname + '#cases'
  await p.goto(studio + '/cases')
  await p.locator('a[href="' + casePath + '"]').getByText('Review request', { exact: true }).click()
  const area = p.locator('.case')
  await area
    .getByRole('combobox', { name: 'Replacement' })
    .selectOption({ index: 1 })
  await area.getByLabel(/Agreed additional delivery/).fill('80')
  await area.getByLabel(/checked the customer’s rights/).check()
  await shot('approve', true)
  await click('Approve & reserve')
  await area.getByLabel('Sellable', { exact: true }).fill('1')
  await area.getByLabel(/I verified these counts/).check()
  await area.getByLabel(/Approve agreed terms now/).check()
  await interrupt(p, '/desk/change', [429])
  await click('Inspect & approve')
  await click('Retry safely')
  await p.getByText(/wait a minute/).waitFor()
  await click('Retry safely')
  await wait('Checked & packed replacement')
  await p.unroute('**/desk/change')
  await click('Checked & packed replacement')
  await resize(320)
  await wait('Replacement COD · ৳80')
  await area
    .getByLabel('Replacement tracking', { exact: true })
    .fill('REPLACEMENT-TEST')
  await area.getByLabel(/Courier has this replacement/).check()
  await shot('replacement', true)
  await click('Record replacement handover')
  await area.getByText('Confirm verified outcome', { exact: true }).click()
  await area.getByLabel('Actual gross in taka').fill('80')
  await area.getByText('Verify collection · ৳80', { exact: true }).click()
  await click('Resolve case')
  await area
    .locator('summary')
    .first()
    .filter({ hasText: 'Resolved' })
    .waitFor()
  assert.equal(
    await p.getByText('New return or exchange', { exact: true }).count(),
    1, // The accepted replacement remains eligible after resolution.
  )
  await manual(true)
  await p.locator('#nextAction input[type=checkbox]').check()
  await click('Mark packed')
  await label('REDX tracking ID').fill('RETURN-TEST')
  await p.getByLabel(/REDX has collected/).check()
  await click('Mark dispatched')
  await click('Confirm verified outcome')
  await wait('Delivery outcome saved.')
  await label('Actual gross in taka').fill('1080')
  await click('Verify collection · ৳1,080')
  await wait('Courier record saved.')
  await click('New return or exchange')
  await p.getByRole('combobox', { name: 'Reason' }).selectOption('defect')
  await p
    .locator('#cases input[type=time]')
    .fill(
      (await p.locator('#cases input[type=datetime-local]').inputValue()).slice(
        -5,
      ),
    )
  await click('Save request')
  await wait('Inverno covers delivery for wrong or defective items.')
  await area.getByLabel(/checked the customer’s rights/).check()
  await click('Approve return')
  await area.getByLabel('Unfit or damaged').fill('1')
  await area.getByLabel(/I verified these counts/).check()
  await area.getByLabel(/Approve agreed terms now/).check()
  await click('Inspect & approve')
  await wait('Refund due · ৳1,000')
  await shot('refund-deadline', true)
  await click('Refund case 5 · ৳1,000')
  await label('Amount in taka').fill('999.99')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('bank')
  await p.getByLabel(/Customer agreed to the exact/).check()
  await click('I refunded ৳999.99')
  await wait('Refund due · ৳0.01')
  await click('Refund case 5 · ৳0.01')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('bank')
  await p.getByLabel(/Customer agreed to the exact/).check()
  await click('I refunded ৳0.01')
  await click('Resolve case')
  await area
    .locator('summary')
    .first()
    .filter({ hasText: 'Resolved' })
    .waitFor()
  assert.ok(
    !/REPLACEMENT-TEST|Fixture|Test lane/.test(
      await p.evaluate(() => JSON.stringify([localStorage, sessionStorage])),
    ),
  )
  console.log(
    'Mobile return, reservation, inspection loss with 429 and identical retry, replacement COD, delivery, collection and closure passed',
  )
}

async function deliveryChecks() {
  await manual(true, 1, 'inside', 3)
  await p.locator('#nextAction input[type=checkbox]').check()
  await click('Mark packed')
  await label('REDX tracking ID').fill('TEST-DELIVERY')
  await p.getByLabel(/REDX has collected/).check()
  await click('Mark dispatched')
  await wait('With REDX')
  const mode = p.getByRole('combobox', { name: 'Delivery outcome' })
  assert.equal(await mode.inputValue(), 'delivered')
  await mode.selectOption('partial')
  await label('Accepted').fill('2')
  await wait('1 returning')
  await wait('Agreed total · ৳2,080')
  await p.getByLabel(/customer agreed to these/).check()
  await shot('partial', true)
  await interrupt(p, '/desk/change', [429])
  await click('Confirm verified outcome')
  await click('Retry safely')
  await p.getByText(/wait a minute/).waitFor()
  await click('Retry safely')
  await wait('Delivery outcome saved.')
  await p.unroute('**/desk/change')
  await wait('Amount unverified')
  const detail = new URL(p.url()).pathname
  await p.goto(studio + '/home')
  await p.locator('main a[href="/deliveries"]').click()
  await p
    .locator('a[href="' + detail + '"]')
    .filter({ hasText: 'Verify courier collection' })
    .click()
  await resize(320)
  await label('Actual gross in taka').fill('0')
  await click('Verify collection · ৳0')
  await wait('Verified gross · ৳0')
  await click('Correct collection')
  await label('Actual gross in taka').fill('2080.01')
  await interrupt(p, '/desk/change', [])
  await click('Verify collection · ৳2,080.01')
  await click('Retry safely')
  await wait('Verified gross · ৳2,080.01')
  await p.unroute('**/desk/change')
  await wait('Refund due · ৳0.01')
  await shot('gross', true)
  await click('Record refund')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('cash')
  await p.getByLabel(/Customer agreed to the exact/).check()
  await click('I refunded ৳0.01')
  await wait('Refund sent · ৳0.01 recorded.')
  await wait('Original parcel COD · ৳3,080')
  await p
    .getByText(/1 returning · 0 unresolved. Stock stays unchanged/)
    .waitFor()
  assert.equal(await p.getByText('Record refund').count(), 0)
  console.log(
    'Delivery, quantity split, loss and identical retry, unknown, zero, corrected gross, refund and return task passed',
  )
}

async function paymentChecks() {
  await manual(true)
  await click('Record payment')
  await label('Amount in taka').fill('100.001')
  await p.getByText(/two decimal places/).waitFor()
  await label('Amount in taka').fill('100.01')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('cash')
  await interrupt(p, '/desk/change', [429])
  await click('I received ৳100.01')
  await click('Retry safely')
  await p.getByText(/wait a minute/).waitFor()
  assert.ok(await p.getByText('I received ৳100.01').isDisabled())
  await click('Retry safely')
  await wait('Payment received · ৳100.01 recorded.')
  await p.unroute('**/desk/change')
  await click('Payment history')
  await click('Correct recording')
  await label('Amount recorded in error').fill('0.01')
  await label('Total actually received for this entry').fill('100')
  await label('Private verification reference').fill('Synthetic check')
  await click('Preview correction')
  await p.getByLabel(/I verified the error/).check()
  await click('Confirm correction')
  await wait('Recording corrected. No money moved.')
  await click('Cancel order')
  await wait('Refund due · ৳100')
  const detail = new URL(p.url()).pathname
  await p.goto(studio + '/home')
  await p.locator('main a.risk[href="/payments"]').first().click()
  await p
    .locator('a[href="' + detail + '"]')
    .filter({ hasText: '৳100 ↗' })
    .click()
  await resize(320)
  await click('Record refund')
  assert.equal(await label('Amount in taka').inputValue(), '100')
  await label('Amount in taka').fill('40.25')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('bank')
  await p.getByLabel(/Customer agreed to the exact/).check()
  await shot('refund', true)
  await click('I refunded ৳40.25')
  await wait('Refund due · ৳59.75')
  await click('Record refund')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('bank')
  await p.getByLabel(/Customer agreed to the exact/).check()
  await click('I refunded ৳59.75')
  await wait('Refund sent · ৳59.75 recorded.')
  await click('Payment history')
  await shot('history', true)
  assert.equal(await p.getByText('Record refund').count(), 0)
  await manual(false, 1, 'unknown')
  await wait('Agree delivery to confirm the balance.')
  await click('Cancel order')
  await wait('No payment due.')
  await resize(390)
  await manual(true)
  await click('Record payment')
  await label('Amount in taka').fill('100.01')
  await p.getByRole('combobox', { name: 'Method' }).selectOption('bank')
  await click('I received ৳100.01')
  await wait('Payment received · ৳100.01 recorded.')
  await p.locator('#nextAction input[type=checkbox]').check()
  await click('Mark packed')
  await wait('Collect on delivery · ৳979.99')
  await label('REDX tracking ID').fill('SYNTHETIC')
  await p.getByLabel(/REDX has collected/).check()
  await p.getByLabel(/customer agreed and the courier/).check()
  await shot('handover', true)
  await click('Mark dispatched')
  await wait('Original parcel COD · ৳979.99')
  assert.ok(
    !/100\.01|Fixture|Test lane/.test(
      await p.evaluate(() => JSON.stringify([localStorage, sessionStorage])),
    ),
  )
  console.log(
    'Payment loss, identical retry after 429, reversal, cancellation, queue and manual refunds passed',
  )
}

try {
  await setup(p)
  await setup(guest)
  await enrol()
  if (promotions) await promotionChecks()
  else if (settlements) await settlementChecks()
  else if (cases) await caseChecks()
  else if (deliveries) await deliveryChecks()
  else if (payments) await paymentChecks()
  else if (corrections) await exitChecks()
  else if (!process.argv.includes('ops')) {
    await website()
    await webFlow()
    await resize(320)
    await manual(false)
    await click('Cancel order')
    await wait('Cancelled before dispatch. No stock held.')
  }
  if (!promotions && !corrections && !payments && !deliveries && !cases && !settlements)
    await operations()
  assert.deepEqual(faults, [])
} finally {
  await browser.close()
}
