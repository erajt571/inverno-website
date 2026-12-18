// Built-asset storefront regression guard for AG-01 (In Good Company cascade),
// AG-02 (Explore menu closure/scroll/history/focus) and AG-03 (search Enter kind preservation).
// Runs either against the ephemeral Docker container (CI default) or a local loopback fixture (--loopback).
import { chromium } from 'playwright-core'
import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { mkdirSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'

const origin = 'https://shop.inverno.test'
const useLoopback =
  process.argv.includes('--loopback') || process.env.STOREFRONT_LOOPBACK === '1'
const captureDir = process.env.STOREFRONT_EVIDENCE_DIR || ''
const container = process.env.STOREFRONT_CONTAINER || 'inverno-p1-dev'
const env = {
  ...process.env,
  APP_KEY: process.env.APP_KEY || 'base64:' + randomBytes(32).toString('base64'),
}
const assetMemo = new Map()

function invoke(input) {
  const result = spawnSync(
    'docker',
    ['exec', '-i', '-e', 'APP_KEY', container, 'php', 'tests/storefront.php'],
    { input: JSON.stringify(input), env, encoding: 'utf8', timeout: 25000 },
  )
  assert.equal(result.status, 0, result.stderr || result.stdout)
  return JSON.parse(result.stdout)
}

// P6 CR-04: scroll-linked motion eases toward the scroll position, so wait until it stops.
async function rest(page, read) {
  let last = null
  for (let same = 0, i = 0; i < 80 && same < 3; i++) {
    await page.waitForTimeout(60)
    const now = await read()
    same = now === last ? same + 1 : 0
    last = now
  }
  return last
}

async function settle(page) {
  await page.evaluate(
    () =>
      new Promise((done) =>
        requestAnimationFrame(() =>
          requestAnimationFrame(() => requestAnimationFrame(done)),
        ),
      ),
  )
}

const browser = await chromium.launch({
  channel: process.env.BROWSER_CHANNEL || 'msedge',
})
const faults = []
const report = { mode: useLoopback ? 'loopback' : 'ci-bridge', ag01: {}, ag02: {}, ag03: {} }
let createdManifest = false

async function makePage({
  width = 390,
  height = 844,
  dpr = 2,
  jsEnabled = true,
  reducedMotion = 'no-preference',
} = {}) {
  const page = await browser.newPage({
    viewport: { width, height },
    deviceScaleFactor: dpr,
    hasTouch: width < 900,
    javaScriptEnabled: jsEnabled,
    reducedMotion,
  })
  page.setDefaultTimeout(25000)
  page.on('pageerror', (err) => faults.push('pageerror: ' + err.message))
  page.on('console', (msg) => {
    if (msg.type() !== 'error') return
    const text = msg.text().slice(0, 140)
    // Private .woff binaries are intentionally absent in Git CI; real HTTP errors are checked in route().
    if (!useLoopback && text.includes('status of 404 (Not Found)')) return
    faults.push('console: ' + text)
  })
  await page.route('**/*', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    if (url.origin !== origin) return route.abort()
    if (useLoopback) {
      const res = await local(request, url, await request.allHeaders())
      if (res.status >= 400 && url.pathname !== '/favicon.ico') {
        faults.push(`http ${res.status}: ${url.pathname}`)
      }
      return route.fulfill(res)
    }
    if (/^\/build\/assets\/[\w-]+\.(css|js)$/.test(url.pathname)) {
      return route.fulfill({
        path: fileURLToPath(new URL('../public' + url.pathname, import.meta.url)),
      })
    }
    const cacheable = /^\/(photos|edition)\//.test(url.pathname) && request.method() === 'GET'
    const key = url.pathname + url.search
    if (cacheable && assetMemo.has(key)) {
      return route.fulfill(assetMemo.get(key))
    }
    const cookies = Object.fromEntries(
      (await page.context().cookies(origin)).map((c) => [c.name, decodeURIComponent(c.value)]),
    )
    const response = invoke({
      url: url.href,
      method: request.method(),
      body: request.postData() || '',
      cookies,
      headers: await request.allHeaders(),
    })
    const expectedPrivateMissing =
      response.status === 404 &&
      (/^\/edition\/[a-f0-9]{64}\.woff$/.test(url.pathname) || url.pathname === '/favicon.ico')
    if (response.status >= 400 && !expectedPrivateMissing) {
      faults.push(`http ${response.status}: ${url.pathname}`)
    }
    const fulfilled = { ...response, body: Buffer.from(response.body, 'base64') }
    if (cacheable && response.status === 200) assetMemo.set(key, fulfilled)
    await route.fulfill(fulfilled)
  })
  return page
}

async function verifyCompanyViewports() {
  const cases = [
    [320, 640, 2],
    [375, 667, 2],
    [390, 844, 3],
    [430, 932, 3],
    [667, 375, 2],
    [768, 1024, 2],
    [1440, 900, 1],
  ]
  for (const [width, height, dpr] of cases) {
    const mobile = width <= 720
    const landscape = width > height
    const page = await makePage({ width, height, dpr })
    await page.goto(origin + '/', { waitUntil: 'load' })
    await page.evaluate(() => document.fonts.ready)
    await settle(page)
    const info = await page.evaluate(() => {
      const links = [...document.querySelectorAll('link[rel="stylesheet"]')].map((l) =>
        l.getAttribute('href'),
      )
      const section = document.querySelector('#company')
      const frames = document.querySelector('#company .companyFrames')
      const h2 = document.querySelector('#company h2')
      const anchors = [...document.querySelectorAll('#company .companyFrames a')]
      return {
        links,
        scrollWidth: document.documentElement.scrollWidth,
        innerWidth: window.innerWidth,
        companyPadding: getComputedStyle(section).padding,
        h2FontSize: parseFloat(getComputedStyle(h2).fontSize),
        framesDisplay: getComputedStyle(frames).display,
        items: anchors.map((a) => {
          const pic = a.querySelector('picture').getBoundingClientRect()
          const imgEl = a.querySelector('img')
          const img = imgEl.getBoundingClientRect()
          const span = a.querySelector('span')
          const cs = getComputedStyle(span)
          return {
            cls: a.className,
            href: a.getAttribute('href'),
            picW: Math.round(pic.width),
            picH: Math.round(pic.height),
            imgW: Math.round(img.width),
            imgH: Math.round(img.height),
            top: Math.round(pic.top + scrollY),
            bottom: Math.round(pic.bottom + scrollY),
            objectPosition: getComputedStyle(imgEl).objectPosition,
            spanDisplay: cs.display,
            spanBefore: getComputedStyle(span, '::before').content,
            spanAfterW: parseFloat(getComputedStyle(span, '::after').width) || 0,
            bg: getComputedStyle(a).backgroundImage,
          }
        }),
      }
    })
    assert.ok(
      info.links.some((href) => /^https:\/\/shop\.inverno\.test\/build\/assets\/.+\.css$/.test(href || '')),
      'Expected built Vite stylesheet',
    )
    assert.equal(info.scrollWidth, width, `Horizontal overflow at ${width}x${height}@${dpr}`)
    assert.equal(info.items.length, 3)
    assert.deepEqual(
      info.items.map((x) => x.cls),
      ['study-73', 'study-323', 'study-125'],
    )
    for (const [i, ref] of [73, 323, 125].entries()) {
      assert.ok(info.items[i].href?.endsWith('?frame=' + ref))
    }

    if (mobile) {
      assert.equal(info.framesDisplay, 'block', `Mobile companyFrames must be block at ${width}x${height}`)
      const minRatio = landscape ? 0.5 : 0.82
      for (const [i, item] of info.items.entries()) {
        assert.ok(
          item.picW >= width * minRatio,
          `Frame ${item.cls} width ${item.picW} < ${Math.round(width * minRatio)} at ${width}x${height}`,
        )
        assert.ok(item.picH >= 140, `Frame ${item.cls} height ${item.picH} too small at ${width}x${height}`)
        assert.equal(item.spanDisplay, 'flex', `Mobile caption must be flex at ${width}x${height}`)
        assert.equal(item.spanBefore, `"0${i + 1}"`)
      }
      assert.ok(info.items[0].bottom <= info.items[1].top + 1, 'Frames 1 and 2 must stack vertically')
      assert.ok(info.items[1].bottom <= info.items[2].top + 1, 'Frames 2 and 3 must stack vertically')
      assert.deepEqual(
        info.items.map((x) => x.objectPosition),
        ['50% 9%', '50% 66%', '50% 58%'],
      )
      assert.match(info.items[1].bg, /rgb\(81,\s*37,\s*44\)/)
      assert.match(info.items[2].bg, /rgb\(81,\s*37,\s*44\)/)
      if (!landscape) {
        const expectedScale = height <= 640 ? width * 0.18 : width * 0.213
        assert.ok(
          Math.abs(info.h2FontSize - expectedScale) < 2,
          `Mobile h2 fontSize ${info.h2FontSize} vs ${expectedScale} at ${width}x${height}`,
        )
      }
      if (width === 390) {
        // Verify reversible scroll motion on study-323
        const y = Math.max(0, info.items[1].top - height * 0.58)
        const pose = () =>
          page.locator('.study-323 picture').evaluate((n) => getComputedStyle(n).transform)
        await page.evaluate((pos) => window.scrollTo(0, pos), Math.round(y))
        const before = await rest(page, pose)
        await page.evaluate((pos) => window.scrollTo(0, pos), Math.round(y + 120))
        const moved = await rest(page, pose)
        assert.notEqual(moved, before, 'Expected reversible scroll transform on study-323')
        await page.evaluate((pos) => window.scrollTo(0, pos), Math.round(y))
        assert.equal(await rest(page, pose), before, 'Expected study-323 transform to reverse cleanly')
        if (captureDir) {
          mkdirSync(captureDir, { recursive: true })
          await page.locator('#company').scrollIntoViewIfNeeded()
          await settle(page)
          await page.screenshot({ path: captureDir + '/ag01-390-after.png' })
        }
      }
    } else {
      assert.equal(info.framesDisplay, 'grid', `Desktop companyFrames must be grid at ${width}x${height}`)
      assert.deepEqual(
        info.items.map((x) => x.spanDisplay),
        ['block', 'block', 'block'],
      )
      assert.deepEqual(
        info.items.map((x) => x.spanBefore),
        ['none', 'none', 'none'],
      )
      assert.deepEqual(
        info.items.map((x) => x.objectPosition),
        ['50% 12%', '50% 29%', '50% 29%'],
      )
      const boxes = info.items.map((x) => [x.imgW, x.imgH])
      if (width === 1440) {
        assert.deepEqual(boxes, [
          [551, 562],
          [424, 461],
          [305, 302],
        ])
        // P6 CR-03: desktop pins the frames; they start lowered, the third lowest, and settle.
        const at = (q) =>
          page.evaluate((q) => {
            const c = document.querySelector('#company'),
              pin = c.querySelector('.companyPin')
            const pad = parseFloat(getComputedStyle(c).paddingTop) || 0
            return c.getBoundingClientRect().top + scrollY + pad - parseFloat(pin.style.top) + q * 0.8 * Math.round(innerHeight * 1.1)
          }, q)
        const lowered = () =>
          page.evaluate(() =>
            [...document.querySelectorAll('#company .companyFrames a')]
              .map((a) => Math.round(new DOMMatrix(getComputedStyle(a).transform).f))
              .join(),
          )
        const travel = await page.evaluate(() => {
          const c = document.querySelector('#company')
          return c.offsetHeight - c.querySelector('.companyPin').offsetHeight
        })
        assert.ok(travel >= height, `Expected a pinned Company distance, got ${travel}`)
        await page.evaluate((y) => window.scrollTo(0, y), Math.round(await at(0)))
        const start = (await rest(page, lowered)).split(',').map(Number)
        assert.ok(start[0] > 0 && start[0] < start[1] && start[1] < start[2], `Expected lowered frames, got ${start}`)
        await page.evaluate((y) => window.scrollTo(0, y), Math.round(await at(1.1)))
        assert.equal(await rest(page, lowered), '0,0,0', 'Expected the frames to settle in place')
        report.ag01.companyDesktop = { travel, start }
      }
      if (width === 768) {
        assert.deepEqual(boxes, [
          [294, 300],
          [226, 255],
          [163, 180],
        ])
      }
    }
    report.ag01[`${width}x${height}@${dpr}`] = info
    await page.close()
  }

  // Verify reduced-motion and no-JS keep mobile Company layout intact without scroll transforms
  for (const variant of ['reduce', 'nojs']) {
    const page = await makePage({
      width: 390,
      height: 844,
      dpr: 2,
      jsEnabled: variant !== 'nojs',
      reducedMotion: variant === 'reduce' ? 'reduce' : 'no-preference',
    })
    await page.goto(origin + '/', { waitUntil: 'load' })
    const check = await page.evaluate(() => {
      const frames = document.querySelector('#company .companyFrames')
      const items = [...document.querySelectorAll('#company .companyFrames a')]
      return {
        scrollWidth: document.documentElement.scrollWidth,
        framesDisplay: getComputedStyle(frames).display,
        widths: items.map((a) => Math.round(a.querySelector('picture').getBoundingClientRect().width)),
        enters: items.map((a) => a.style.getPropertyValue('--enter')),
      }
    })
    assert.equal(check.scrollWidth, 390)
    assert.equal(check.framesDisplay, 'block')
    for (const w of check.widths) assert.ok(w >= 390 * 0.82)
    assert.deepEqual(check.enters, ['', '', ''])
    report.ag01['390-' + variant] = check
    await page.close()
  }
}

async function verifyMenuClosure() {
  const page = await makePage({ width: 390, height: 844, dpr: 2, jsEnabled: true })
  await page.goto(origin + '/shop', { waitUntil: 'load' })
  await page.goto(origin + '/#pieces', { waitUntil: 'load' })
  await page.evaluate(() => {
    const maxY = Math.max(0, document.documentElement.scrollHeight - window.innerHeight)
    window.scrollTo(0, Math.min(1200, maxY))
  })
  await settle(page)
  const before = await page.evaluate(() => ({
    scrollY: Math.round(window.scrollY),
    hash: location.hash,
    historyLen: history.length,
  }))
  assert.ok(before.scrollY >= 300, `Expected scrolled page, got scrollY=${before.scrollY}`)
  assert.equal(before.hash, '#pieces')

  // Open via click and close via Close ×
  await page.locator('#menu').click()
  const opened = await page.evaluate(() => ({
    visible: getComputedStyle(document.getElementById('explore')).display,
    expanded: document.getElementById('menu').getAttribute('aria-expanded'),
    activeId: document.activeElement?.id || null,
    scrollY: Math.round(window.scrollY),
    hash: location.hash,
    historyLen: history.length,
  }))
  assert.equal(opened.visible, 'grid')
  assert.equal(opened.expanded, 'true')
  assert.equal(opened.activeId, 'hideMenu')
  assert.ok(Math.abs(opened.scrollY - before.scrollY) <= 1)
  assert.equal(opened.hash, '#pieces')
  assert.equal(opened.historyLen, before.historyLen)

  await page.locator('#hideMenu').click()
  const afterClose = await page.evaluate(() => ({
    visible: getComputedStyle(document.getElementById('explore')).display,
    expanded: document.getElementById('menu').getAttribute('aria-expanded'),
    activeId: document.activeElement?.id || null,
    scrollY: Math.round(window.scrollY),
    hash: location.hash,
    historyLen: history.length,
  }))
  assert.equal(afterClose.visible, 'none')
  assert.equal(afterClose.expanded, 'false')
  assert.equal(afterClose.activeId, 'menu')
  assert.ok(Math.abs(afterClose.scrollY - before.scrollY) <= 1)
  assert.equal(afterClose.hash, '#pieces')
  assert.equal(afterClose.historyLen, before.historyLen)

  // Open via keyboard Enter on #menu and close via Escape
  await page.keyboard.press('Enter')
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'grid',
  )
  await page.keyboard.press('Escape')
  const afterEsc = await page.evaluate(() => ({
    visible: getComputedStyle(document.getElementById('explore')).display,
    expanded: document.getElementById('menu').getAttribute('aria-expanded'),
    activeId: document.activeElement?.id || null,
    scrollY: Math.round(window.scrollY),
    hash: location.hash,
    historyLen: history.length,
  }))
  assert.equal(afterEsc.visible, 'none')
  assert.equal(afterEsc.expanded, 'false')
  assert.equal(afterEsc.activeId, 'menu')
  assert.ok(Math.abs(afterEsc.scrollY - before.scrollY) <= 1)
  assert.equal(afterEsc.hash, '#pieces')
  assert.equal(afterEsc.historyLen, before.historyLen)

  // Browser Back must navigate to /shop, NOT reopen #explore
  await Promise.all([page.waitForURL(origin + '/shop'), page.goBack()])
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'none',
  )

  // Direct hash entry /#explore opens immediately and closes cleanly without #top or Back-reopen
  await page.goto(origin + '/#explore', { waitUntil: 'load' })
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'grid',
  )
  await page.locator('#hideMenu').click()
  const afterDirect = await page.evaluate(() => ({
    visible: getComputedStyle(document.getElementById('explore')).display,
    hash: location.hash,
    activeId: document.activeElement?.id || null,
  }))
  assert.equal(afterDirect.visible, 'none')
  assert.equal(afterDirect.hash, '')
  assert.equal(afterDirect.activeId, 'menu')
  await Promise.all([page.waitForURL(origin + '/shop'), page.goBack()])

  // Menu link navigation still works cleanly
  await page.locator('#menu').click()
  await Promise.all([
    page.waitForURL(origin + '/shop?kind=set'),
    page.locator('#explore a[href="/shop?kind=set"]').click(),
  ])
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'none',
  )

  // Product quick-view and bag drawer coexistence & history
  const card = page.locator('#pieces .card').first()
  await card.scrollIntoViewIfNeeded()
  await settle(page)
  const cardScroll = await page.evaluate(() => Math.round(window.scrollY))
  await page.locator('#menu').click()
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'grid',
  )
  await page.locator('[data-panel="bag"]').click()
  await page.locator('dialog[open]').waitFor()
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'none',
  )
  await page.keyboard.press('Escape')
  await page.locator('dialog').waitFor({ state: 'hidden' })
  await settle(page)
  assert.equal(
    await page.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'none',
  )
  await card.click()
  await page.locator('dialog[open] .productSpread').waitFor()
  await page.goBack()
  await page.locator('dialog').waitFor({ state: 'hidden' })
  await settle(page)
  assert.ok(await card.evaluate((el) => el === document.activeElement))
  assert.ok(Math.abs(cardScroll - (await page.evaluate(() => Math.round(window.scrollY)))) <= 3)

  report.ag02 = { before, opened, afterClose, afterEsc, afterDirect }
  await page.close()

  // No-JS fallback for Explore menu
  const plain = await makePage({ width: 390, height: 844, dpr: 2, jsEnabled: false })
  await plain.goto(origin + '/shop', { waitUntil: 'load' })
  await plain.locator('#menu').click()
  assert.equal(
    await plain.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'grid',
  )
  await plain.locator('#hideMenu').click()
  assert.equal(
    await plain.evaluate(() => getComputedStyle(document.getElementById('explore')).display),
    'none',
  )
  report.ag02.nojs = 'passed'
  await plain.close()
}

async function verifySearchAndFilters() {
  for (const jsEnabled of [true, false]) {
    const mode = jsEnabled ? 'js' : 'nojs'
    const page = await makePage({ width: 390, height: 844, dpr: 2, jsEnabled })

    // 1. /shop?kind=set -> Enter search preserves kind=set with no duplicate kind
    await page.goto(origin + '/shop?kind=set', { waitUntil: 'load' })
    await page.locator('#search').fill('Bolero')
    await Promise.all([page.waitForNavigation(), page.locator('#search').press('Enter')])
    let u = new URL(page.url())
    assert.equal(u.pathname, '/shop')
    assert.deepEqual(u.searchParams.getAll('kind'), ['set'])
    assert.equal(u.searchParams.get('q'), 'Bolero')
    assert.equal(await page.locator('#filters button[aria-pressed="true"]').textContent(), 'Sets')
    assert.ok((await page.locator('.cards .card').filter({ hasText: 'Bolero set' }).count()) >= 1)

    // 2. /shop?kind=single&sort=low&available=1 -> Enter search preserves kind=single + sort + available
    await page.goto(origin + '/shop?kind=single&sort=low&available=1', { waitUntil: 'load' })
    await page.locator('#search').fill('Mesh')
    await Promise.all([page.waitForNavigation(), page.locator('#search').press('Enter')])
    u = new URL(page.url())
    assert.deepEqual(u.searchParams.getAll('kind'), ['single'])
    assert.equal(u.searchParams.get('q'), 'Mesh')
    assert.equal(u.searchParams.get('sort'), 'low')
    assert.equal(u.searchParams.get('available'), '1')
    assert.equal(await page.locator('#filters button[aria-pressed="true"]').textContent(), 'Singles')
    assert.ok((await page.locator('.cards .card').filter({ hasText: 'Mesh shirt' }).count()) >= 1)

    // 3. Explicit tab change Singles -> Sets and Sets -> Shop all without duplicate kind
    await Promise.all([
      page.waitForNavigation(),
      page.locator('#filters button', { hasText: 'Sets' }).click(),
    ])
    u = new URL(page.url())
    assert.deepEqual(u.searchParams.getAll('kind'), ['set'])
    assert.equal(await page.locator('#filters button[aria-pressed="true"]').textContent(), 'Sets')

    await page.locator('#search').fill('')
    await page.locator('select[name="sort"]').selectOption('high')
    await Promise.all([
      page.waitForNavigation(),
      page.locator('.facets button', { hasText: 'Apply' }).click(),
    ])
    u = new URL(page.url())
    assert.deepEqual(u.searchParams.getAll('kind'), ['set'])
    assert.equal(u.searchParams.get('sort'), 'high')

    await Promise.all([
      page.waitForNavigation(),
      page.locator('#filters button', { hasText: 'Shop all' }).click(),
    ])
    u = new URL(page.url())
    assert.deepEqual(u.searchParams.getAll('kind'), [''])
    assert.equal(await page.locator('#filters button[aria-pressed="true"]').textContent(), 'Shop all')

    // 4. Clear link resets to /shop
    await Promise.all([
      page.waitForNavigation(),
      page.locator('.facets a', { hasText: 'Clear' }).click(),
    ])
    u = new URL(page.url())
    assert.equal(u.pathname, '/shop')
    assert.equal(u.search, '')

    // 5. Collections route preserves kind=set on Enter
    await page.goto(origin + '/collections/line-of-sight?kind=set', { waitUntil: 'load' })
    await page.locator('#search').fill('Bolero')
    await Promise.all([page.waitForNavigation(), page.locator('#search').press('Enter')])
    u = new URL(page.url())
    assert.equal(u.pathname, '/collections/line-of-sight')
    assert.deepEqual(u.searchParams.getAll('kind'), ['set'])
    assert.equal(u.searchParams.get('q'), 'Bolero')

    // 6. Sale route preserves kind=single on Enter
    await page.goto(origin + '/sale?kind=single', { waitUntil: 'load' })
    await page.locator('#search').fill('Mesh')
    await Promise.all([page.waitForNavigation(), page.locator('#search').press('Enter')])
    u = new URL(page.url())
    assert.equal(u.pathname, '/sale')
    assert.deepEqual(u.searchParams.getAll('kind'), ['single'])
    assert.equal(u.searchParams.get('q'), 'Mesh')

    // 7. Home route submits cleanly to /shop without duplicate kind
    await page.goto(origin + '/', { waitUntil: 'load' })
    await page.locator('#search').fill('Bolero')
    await Promise.all([page.waitForNavigation(), page.locator('#search').press('Enter')])
    u = new URL(page.url())
    assert.equal(u.pathname, '/shop')
    assert.ok(u.searchParams.getAll('kind').length <= 1)
    assert.equal(u.searchParams.get('q'), 'Bolero')

    // 8. Hidden default submitter is skipped in keyboard tab order
    const hiddenAttrs = await page.locator('form.browse > button.defaultSubmit').evaluate((el) => ({
      tabIndex: el.tabIndex,
      ariaHidden: el.getAttribute('aria-hidden'),
    }))
    assert.deepEqual(hiddenAttrs, { tabIndex: -1, ariaHidden: 'true' })

    report.ag03[mode] = 'passed'
    await page.close()
  }
}

try {
  if (!useLoopback) {
    const seeded = invoke({ fixture: 'seed' })
    assert.equal(seeded.seeded, true)
    createdManifest = Boolean(seeded.createdManifest)
  }
  await verifyCompanyViewports()
  await verifyMenuClosure()
  await verifySearchAndFilters()
  assert.deepEqual(faults, [])
  if (captureDir) {
    mkdirSync(captureDir, { recursive: true })
    writeFileSync(captureDir + '/report.json', JSON.stringify(report, null, 2))
  }
  console.log(
    `Storefront regression guard (${report.mode}) passed AG-01 (7 viewports + DPR + reduce/nojs), AG-02 (Close/Escape/direct/drawer/nojs) and AG-03 (Enter/tabs/Apply/Clear/routes/nojs).`,
  )
} finally {
  if (!useLoopback && createdManifest) {
    try {
      invoke({ fixture: 'cleanup', createdManifest: true })
    } catch {}
  }
  await browser.close()
}
