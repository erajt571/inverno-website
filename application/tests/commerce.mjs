// Isolated Edition II fixture only. No private responses are cached or captured.
import { chromium } from 'playwright-core'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'
import { mkdirSync } from 'node:fs'
import { gzipSync } from 'node:zlib'
const origin = 'https://shop.inverno.test'
const dest = 'local-only/p3d'
mkdirSync(dest, { recursive: true })
const browser = await chromium.launch({
  channel: process.env.BROWSER_CHANNEL || 'msedge',
})
const faults = []
let drop = false,
  lost = false,
  transferred = 0,
  js = 0
async function visit(width, height, jsEnabled = true) {
  const p = await browser.newPage({
    viewport: { width, height },
    javaScriptEnabled: jsEnabled,
    hasTouch: width < 900,
    reducedMotion: 'reduce',
  })
  p.setDefaultTimeout(26000)
  p.on('pageerror', (e) => faults.push(e.name))
  await p.route('**/*', async (route) => {
    const r = route.request(),
      u = new URL(r.url()),
      headers = await r.allHeaders()
    if (u.origin !== origin) return route.abort()
    if (
      u.hash ||
      /code=|token=|01700|Fixture/.test(u.search) ||
      headers.referer?.includes('#')
    )
      faults.push('private URL')
    const privatePage = /^\/(checkout|bag|receipt|order)/.test(u.pathname)
    const res = await local(r, u, headers)
    if (privatePage) {
      if (
        !res.headers['cache-control']?.includes('no-store') ||
        !res.headers['x-robots-tag']?.includes('noindex') ||
        res.headers['referrer-policy'] !== 'no-referrer'
      )
        faults.push('private headers')
      if (
        jsEnabled &&
        headers.referer &&
        !headers.referer.startsWith(origin + '/shop') &&
        !headers.referer.startsWith(origin + '/products')
      )
        faults.push('referrer')
    }
    if (res.status >= 400) console.log(r.method(), u.pathname, res.status)
    if (
      drop &&
      u.pathname === '/checkout' &&
      r.method() === 'POST' &&
      res.status === 204
    ) {
      drop = false
      lost = true
      return route.abort('failed')
    }
    if (u.pathname.endsWith('.js')) js += gzipSync(res.body).length
    if (r.resourceType() !== 'media')
      transferred += /script|stylesheet|document/.test(r.resourceType())
        ? gzipSync(res.body).length
        : res.body.length
    await route.fulfill(res)
  })
  return p
}
async function fits(p) {
  await p.evaluate(() => document.fonts.ready)
  assert.ok(
    await p.evaluate(
      () =>
        document.documentElement.scrollWidth <= innerWidth &&
        [...document.querySelectorAll('dialog[open]')].every(
          (d) => d.scrollWidth <= d.clientWidth + 1,
        ),
    ),
  )
}
async function shot(p, name) {
  await fits(p)
  await p
    .locator('dialog[open] img:visible')
    .evaluateAll((imgs) => Promise.all(imgs.map((img) => img.decode())))
  await p.screenshot({
    path: dest + '/' + name + '.png',
    animations: 'disabled',
  })
}
// P6 CR-06: district and area are drop-downs; pick the option case-insensitively.
async function choose(select, text) {
  const value = await select.evaluate((s, t) => [...s.options].find((o) => o.value.toLowerCase() === t.toLowerCase())?.value, text)
  assert.ok(value !== undefined, 'no option ' + text)
  await select.selectOption(value)
}
async function fill(p) {
  for (const [field, value] of Object.entries({
    name: 'Fixture',
    phone: '01700000000',
    district: 'Sample',
    area: 'Garden',
    address: 'Test lane',
  }))
    if (field === 'district' || field === 'area') await choose(p.locator('[name="contact[' + field + ']"]'), value)
    else await p.locator('[name="contact[' + field + ']"]').fill(value)
}
async function shop() {
  const p = await visit(390, 844)
  await p.goto(origin + '/shop')
  const a = p.locator('.card').filter({ hasText: 'Crochet sweater' })
  const href = await a.getAttribute('href')
  await a.click()
  await p.locator('[data-shade="Ivory"]').click()
  assert.ok(
    await p.locator('[data-option="Ivory"][data-size="M"]').isDisabled(),
  )
  await p.locator('[data-option="Ivory"][data-size="S"]').click()
  await p.locator('[data-guide-link]').click()
  await p.locator('#chartPlate .selected').first().waitFor()
  await shot(p, 'chart')
  await p.keyboard.press('ArrowLeft')
  await p.locator('[data-plus]').click()
  await p.locator('[data-save]').click()
  await p.locator('[data-add]').click()
  await p.locator('.bagLine').waitFor()
  assert.equal(await p.locator('.bagLine output').textContent(), '2')
  await p.locator('#select-0').selectOption({ index: 2 })
  // The bag no longer discloses the one remaining unit. The server checks the requested two.
  assert.equal(await p.locator('.bagFoot a').count(), 1)
  assert.equal(await p.locator('.bagLine output').textContent(), '2')
  assert.ok(await p.locator('#plus-0').isEnabled())
  await p.locator('#select-0').selectOption({ index: 0 })
  await p.locator('#minus-0').click()
  await p.locator('#plus-0').click()
  await shot(p, 'bag')
  await p.goBack()
  await p.locator('dialog').waitFor({ state: 'hidden' })
  await p.waitForTimeout(150)
  assert.ok(await a.evaluate((el) => el === document.activeElement))
  await p.reload()
  await p.locator('[data-panel="favourites"]').click()
  await p.locator('.bagLine .pieceTitle').click()
  await p.locator('[data-shade="Black"]').click()
  await p.locator('[data-option="Black"][data-size="S"]').click()
  await p.locator('[data-add]').click()
  await p.locator('#remove-1').click()
  await p.locator('.bagFoot a').click()
  await fill(p)
  await p.locator('#quotation').getByText('৳80', { exact: true }).waitFor()
  await p.locator('.agreement input').check()
  await p.evaluate(() => scrollTo(0, document.body.scrollHeight))
  await shot(p, 'checkout')
  drop = true
  await p.locator('#place').click()
  await p.locator('#retry').waitFor()
  assert.ok(lost)
  assert.equal(await p.getByLabel('Full name').inputValue(), 'Fixture')
  await p.reload()
  await p.locator('#privateLink').waitFor()
  await fits(p)
  await p.screenshot({
    path: dest + '/receipt.png',
    mask: [p.locator('#privateLink'), p.locator('.reference')],
    maskColor: '#eae3d8',
  })
  const link = await p.locator('#privateLink').inputValue()
  assert.ok(link.startsWith(origin + '/order#'))
  assert.ok(
    await p.evaluate(
      () =>
        !JSON.stringify(localStorage).includes('Fixture') &&
        !localStorage.getItem('inverno.bag').includes('sku'),
    ),
  )
  await p.getByText('Check order status', { exact: false }).click()
  await p.waitForURL(origin + '/order/status')
  await p.screenshot({
    path: dest + '/status.png',
    mask: [p.locator('.reference')],
    maskColor: '#eae3d8',
  })
  assert.ok(!(await p.locator('body').innerText()).includes('Test lane'))
  await p.close()
  const other = await visit(430, 932)
  await other.goto(link)
  await other.waitForURL(origin + '/order/status')
  await fits(other)
  assert.ok(
    await other.evaluate(
      () => !location.hash && Object.keys(localStorage).length === 0,
    ),
  )
  await other.close()
  const plain = await visit(320, 640, false)
  await plain.goto(origin + '/order')
  await plain.locator('[name=code]').fill(link)
  await plain.locator('#redeem button').click()
  await plain.waitForURL(origin + '/order/status')
  await plain.goto(origin + href)
  await plain.locator('.plainBuy select').selectOption({ index: 1 })
  await plain.locator('.plainBuy button').click()
  await plain.locator('#quotation').waitFor()
  await fill(plain)
  await plain.locator('.agreement input').check()
  await plain.locator('#place').click()
  await plain.getByText('The quotation changed.', { exact: false }).waitFor()
  assert.equal(await plain.getByLabel('Full name').inputValue(), 'Fixture')
  await plain.locator('.agreement input').check()
  await plain.locator('#place').click()
  await plain.locator('#privateLink').waitFor()
  await plain.close()
  console.log(
    'Quick view, bag, favourites, full product, lost response, receipt, clean cross-browser status and no-script purchase passed',
  )
}
async function layout() {
  const p = await visit(390, 844)
  await p.addInitScript(() => {
    Object.defineProperty(navigator, 'connection', {
      value: { saveData: true, addEventListener() {} },
    })
    window.shift = 0
    new PerformanceObserver((list) => {
      for (const e of list.getEntries())
        if (!e.hadRecentInput) window.shift += e.value
    }).observe({ type: 'layout-shift', buffered: true })
    new PerformanceObserver((list) => {
      window.paint = list.getEntries().at(-1).startTime
    }).observe({ type: 'largest-contentful-paint', buffered: true })
  })
  await p.goto(origin + '/')
  await p.waitForTimeout(1000)
  await fits(p)
  assert.equal(await p.locator('#film').getAttribute('src'), null)
  assert.equal(await p.locator('#company .companyFrames a').count(), 3)
  const mobileCompany = await p.evaluate(() => {
    const frames = document.querySelector('#company .companyFrames')
    const anchors = [...document.querySelectorAll('#company .companyFrames a')]
    return {
      display: getComputedStyle(frames).display,
      boxes: anchors.map((a) => {
        const pic = a.querySelector('picture').getBoundingClientRect()
        return {
          w: Math.round(pic.width),
          top: Math.round(pic.top + scrollY),
          bottom: Math.round(pic.bottom + scrollY),
          spanDisplay: getComputedStyle(a.querySelector('span')).display,
        }
      }),
    }
  })
  assert.equal(mobileCompany.display, 'block')
  for (const box of mobileCompany.boxes) {
    assert.ok(box.w >= 390 * 0.82)
    assert.equal(box.spanDisplay, 'flex')
  }
  assert.ok(mobileCompany.boxes[0].bottom <= mobileCompany.boxes[1].top + 1)
  assert.ok(mobileCompany.boxes[1].bottom <= mobileCompany.boxes[2].top + 1)
  console.log({
    transferred,
    js,
    ...(await p.evaluate(() => ({ cls: window.shift, lcp: window.paint }))),
  })
  assert.ok(js < 150000 && transferred < 600000)
  await p.evaluate(() => (navigator.connection.saveData = false))
  await p.emulateMedia({ reducedMotion: 'no-preference' })
  await p.locator('#film[src]').waitFor()
  await p.waitForFunction(() => !document.querySelector('#film').paused)
  await p.locator('#play').click()
  await p.waitForFunction(() => document.querySelector('#film').paused)
  await p.locator('.card').filter({ hasText: 'Crochet sweater' }).click()
  await p.locator('[data-shade="Ivory"]').click()
  await p.locator('[data-option="Ivory"][data-size="S"]').click()
  for (const [width, height] of [
    [320, 640],
    [667, 375],
    [430, 932],
    [768, 1024],
    [1440, 900],
  ]) {
    await p.setViewportSize({ width, height })
    await fits(p)
  }
  await shot(p, 'desktop')
  await p.locator('[data-add]').click()
  await p.locator('.bagFoot a').click()
  await p.locator('#quotation .total').waitFor()
  await shot(p, 'spread')
  for (const [width, height] of [
    [320, 640],
    [667, 375],
    [430, 932],
    [768, 1024],
  ]) {
    await p.setViewportSize({ width, height })
    await fits(p)
  }
  await p.close()
  console.log(
    'Opening, reduced motion, Save-Data, company, widths and landscape passed',
  )
}
try {
  if (process.argv[2] !== 'shop') await layout()
  if (process.argv[2] !== 'layout') await shop()
  assert.deepEqual(faults, [])
} finally {
  await browser.close()
}
