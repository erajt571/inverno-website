// Run only against the disposable, loopback-only Edition II commerce fixture.
import { chromium } from 'playwright-core'
import { mkdirSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'
const studio = 'https://studio.inverno.test',
  shop = 'https://shop.inverno.test'
const dir = 'local-only/p3e/'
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
    ['exec', '-i', 'inverno-e-visual', 'sh', '-c', '. /tmp/visual && ' + cmd],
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
    if (!/^\/(build|edition|photos)\//.test(url.pathname)) {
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
        '.private:visible, input:not([type=checkbox]):visible,textarea:visible',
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
  await guest.reload()
  await guest.locator('#privateLink').waitFor()
  assert.equal(
    await guest.evaluate(
      () => JSON.parse(localStorage.getItem('inverno.bag'))[0].quantity,
    ),
    2,
  )
  const link = await guest.locator('#privateLink').inputValue()
  await guest.goto(link)
  await guest.waitForURL(shop + '/order/status')
  await other.close()
  console.log('lost response, second-tab recovery and unrelated bag passed')
}
async function manual(direct, index = 1) {
  await p.goto(studio + '/edit')
  for (const [name, value] of Object.entries({
    'Full name': 'Sample Owner',
    Mobile: '01700000000',
    District: 'Sample',
    Area: 'Garden',
    'Delivery address': 'Test lane',
  }))
    await label(name).fill(value)
  await p.getByLabel('Delivery fee').selectOption('inside')
  await p.getByLabel('Product and option').selectOption({ index })
  await click('Review order')
  await wait('Review with customer')
  if (!direct) await shot('03-instagram', true)
  await p.getByLabel(/customer agreed/).check()
  await click(
    direct
      ? 'Create & confirm · reserve stock'
      : 'Save pending · no reservation',
  )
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
try {
  await setup(p)
  await setup(guest)
  await enrol()
  if (!process.argv.includes('ops')) {
    await website()
    await webFlow()
    await resize(320)
    await manual(false)
    await click('Cancel order')
    await wait('Cancelled before dispatch. No stock held.')
  }
  await operations()
  assert.deepEqual(faults, [])
} finally {
  await browser.close()
}
