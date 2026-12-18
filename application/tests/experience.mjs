// P5B B1-A: rendered storefront experience, accessibility and film-rights checks on the isolated
// loopback fixture. Automated checks support, not establish, WCAG 2.2 AA conformance.
//
// Prerequisites (synthetic only; run from the repository root, Git Bash shown):
//   docker compose -p inverno-p5b run -d --name inverno-p5b-dev -p 127.0.0.1:18128:8080 check sleep infinity
//   docker exec -w /app inverno-p5b-dev sh -c 'composer install -n && npm ci --ignore-scripts && npm run build'
//   export APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
//   export LOOKUP_KEYS="$(docker exec -w /app inverno-p5b-dev php -r 'echo require "tests/lookupKeys.php";')"
//   E="docker exec -w /app -e APP_KEY -e LOOKUP_KEYS inverno-p5b-dev"
//   $E php artisan migrate:fresh -n
//   $E php tests/edition.php --commerce   # needs the authorised local-only storage/app/prepared images
//   $E php tests/film.php /tmp/<original> # needs storage/app/edition cuts and a private original film
//   docker exec -d -w /app -e APP_KEY -e LOOKUP_KEYS inverno-p5b-dev php -S 0.0.0.0:8080 tests/router.php
//   VISUAL_PORT=18128 node application/tests/experience.mjs
// The run withdraws the film; rerun tests/film.php <original> (it re-approves) before the next run.
// local-only/reference/ must hold the approved Edition II study pages for the footer comparison.
import { chromium } from 'playwright-core'
import { spawnSync } from 'node:child_process'
import { request } from 'node:http'
import { mkdirSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'
import { inspect, traverse, enforce, enforceKeys } from './a11y.mjs'
import { provenance, settle } from './provenance.mjs'

assert.match(process.env.APP_KEY || '', /^base64:/, 'export a synthetic APP_KEY (see the header)')
assert.ok(process.env.LOOKUP_KEYS, 'export the synthetic LOOKUP_KEYS (see the header)')
const site = 'https://shop.inverno.test'
const port = Number(process.env.VISUAL_PORT || 18128)
const dest = resolve(process.env.EXPERIENCE_OUT || 'local-only/p5b-b1/experience')
mkdirSync(dest, { recursive: true })
const container = process.env.DEV_CONTAINER || 'inverno-p5b-dev'
const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge' })
// Refused autoplay is the browser's own policy, which also stops attribute autoplay.
const strict = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge', args: ['--autoplay-policy=user-gesture-required'] })
// Optional focus for negative controls, e.g. EXPERIENCE_SECTIONS=audit EXPERIENCE_WIDTHS=390.
// The default runs everything; only a default run is acceptance evidence. A selection must name
// known sections and widths: an empty, misspelt or unmatched selection stops the run instead of
// passing with nothing checked, and every selected section must show its full coverage.
const SECTIONS = ['audit', 'keyboard', 'drawer', 'footer', 'silhouette', 'film'],
  WIDTHS = [320, 390, 430, 768, 1440]
const choose = (name, all, parse) => {
  if (process.env[name] === undefined) return all
  const picked = process.env[name].split(',').map((v) => v.trim()).filter(Boolean).map(parse)
  assert.ok(picked.length > 0, name + ' selects nothing')
  for (const p of picked) assert.ok(all.includes(p), name + ' names unknown ' + JSON.stringify(p) + '; known: ' + all.join(','))
  return [...new Set(picked)]
}
const sections = choose('EXPERIENCE_SECTIONS', SECTIONS, String)
const widths = choose('EXPERIENCE_WIDTHS', WIDTHS, Number)
const want = (s) => sections.includes(s)
const fixtureIdentity = process.env.P5B_FIXTURE ? JSON.parse(process.env.P5B_FIXTURE) : { note: 'not supplied: fixture prepared by hand' }
const report = { provenance: provenance('experience', fixtureIdentity), selection: { sections, widths, complete: sections.length === SECTIONS.length && widths.length === WIDTHS.length },
  browser: browser.version(), audits: [], keyboard: [], drawer: [], footer: [], silhouette: [], film: {}, faults: [] }
const SILHOUETTE = '4caff8d83a46e2fa2e359d60721d8385bc2d308fc76227dfeec516180e8072f1'

async function open(width, path, { mode = 'normal', height = 844 } = {}) {
  const context = await (mode === 'deny' ? strict : browser).newContext({
    viewport: { width, height: width === 1440 ? 900 : height },
    hasTouch: width < 900,
    reducedMotion: mode === 'reduce' ? 'reduce' : 'no-preference',
  })
  const page = await context.newPage()
  page.setDefaultTimeout(30000)
  const requests = []
  page.on('pageerror', (e) => report.faults.push(width + ' ' + path + ' ' + e.message))
  page.on('console', (m) => {
    if (m.type() === 'error') report.faults.push(width + ' ' + path + ' ' + m.text().slice(0, 160))
  })
  await context.addInitScript((mode) => {
    // Observe, never alter: how each play() settled, and whether the page had user activation then.
    window.__plays = []
    const play = HTMLMediaElement.prototype.play
    HTMLMediaElement.prototype.play = function () {
      const p = play.call(this),
        at = () => Math.round(performance.now()) + (navigator.userActivation.hasBeenActive ? ' active' : '')
      const settle = (s) => (__plays.push(s), console.debug('__play ' + s))
      p.then(() => settle('played ' + at()), (e) => settle(e.name + ' ' + at()))
      return p
    }
    if (mode === 'save') Object.defineProperty(navigator, 'connection', { value: { saveData: true, addEventListener() {} } })
  }, mode)
  await context.route('**/*', async (route) => {
    const r = route.request(),
      url = new URL(r.url())
    if (url.origin !== site) return route.abort()
    requests.push(url.pathname)
    const res = await local(r, url, await r.allHeaders())
    if (res.status >= 400) report.faults.push(width + ' ' + url.pathname + ' ' + res.status)
    await route.fulfill(res)
  })
  // Playwright evaluates scripts as a user gesture, which gives the page user activation. In deny
  // mode nothing is evaluated until the first play() has settled, so the browser's own autoplay
  // policy decides that play() without any activation.
  const firstPlay = mode === 'deny' ? page.waitForEvent('console', { predicate: (m) => m.text().startsWith('__play '), timeout: 20000 }) : null
  await page.goto(site + path, { waitUntil: 'load' })
  if (firstPlay) await firstPlay
  await page.evaluate(() => document.fonts.ready)
  return { page, context, requests }
}

// Direct HTTP to the fixture, outside the browser, so status and headers are the server's own.
const http = (path, headers = {}) =>
  new Promise((done, fail) => {
    const call = request({ hostname: '127.0.0.1', port, path, headers: { host: 'shop.inverno.test', ...headers } }, (res) => {
      res.resume()
      res.on('end', () => done({ status: res.statusCode, cache: res.headers['cache-control'], type: res.headers['content-type'], range: res.headers['content-range'], length: Number(res.headers['content-length']) }))
    })
    call.on('error', fail)
    call.end()
  })
const fixture = (arg) => {
  const run = spawnSync('docker', ['exec', '-w', '/app', '-e', 'APP_KEY', '-e', 'LOOKUP_KEYS', container, 'php', 'tests/film.php', arg], { encoding: 'utf8', env: process.env })
  return { status: run.status, out: run.stdout.trim(), err: run.stderr.trim() }
}
const capture = (page, name) => page.screenshot({ path: dest + '/' + name + '.png' })
const scrollThrough = (page) =>
  page.evaluate(async () => {
    for (let y = 0; y < document.body.scrollHeight; y += innerHeight) {
      scrollTo(0, y)
      await new Promise((r) => setTimeout(r, 40))
    }
    scrollTo(0, 0)
  })

let failure = null
try {
  const piece = await (async () => {
    const { page, context } = await open(390, '/shop')
    const href = await page.locator('a[href^="/products/bolero-set"]').first().getAttribute('href')
    await context.close()
    return href
  })()
  const pages = ['/', '/shop', piece, '/collections', '/collections/line-of-sight', '/care/delivery', '/care/terms', '/order']
  // 1. Every public page at every width; the home page also under reduced motion (poster state).
  if (want('audit')) for (const width of widths)
    for (const [path, mode] of [...pages.map((p) => [p, 'normal']), ['/', 'reduce']]) {
      const { page, context } = await open(width, path, { mode })
      await scrollThrough(page)
      const result = await inspect(page, width)
      result.text = /ai[- ]assisted|ai[- ]generated|generated imagery/i.test(await page.evaluate(() => document.body.innerText))
      report.audits.push({ width, path, mode, ...result })
      await context.close()
    }
  // 2. Full keyboard traversal of the home and product pages, through the footer.
  if (want('keyboard')) for (const width of [390, 1440])
    for (const path of ['/', piece]) {
      const { page, context } = await open(width, path)
      report.keyboard.push({ label: width + ' ' + path, ...(await traverse(page)) })
      await context.close()
    }
  // 3. Drawer: focus visits several dialog controls and never reaches the page behind,
  // the size guide is the last frame, sold-out sizes are disabled and Escape restores focus.
  if (want('drawer')) for (const width of [390, 1440]) {
    const { page, context } = await open(width, '/')
    const card = page.locator('#pieces .card').first()
    await card.focus()
    await page.keyboard.press('Enter')
    await page.locator('dialog[open] .info').waitFor()
    const entry = { width, path: [] }
    const where = () =>
      page.evaluate(() => {
        const el = document.activeElement,
          dialog = document.querySelector('dialog[open]')
        if (!el || el === document.body) return 'body'
        if (!dialog.contains(el)) return 'outside ' + el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 30)
        if (el === dialog) return 'dialog'
        const all = [...dialog.querySelectorAll('*')]
        return 'inside ' + all.indexOf(el) + ' ' + el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 30)
      })
    const opened = await where()
    entry.focusIn = opened.startsWith('inside') || opened === 'dialog'
    // Every descendant the keyboard should reach: rendered, enabled and not removed from the tab order.
    entry.tabbable = await page.evaluate(() => {
      const dialog = document.querySelector('dialog[open]'),
        all = [...dialog.querySelectorAll('*')]
      return all
        // Rendered and reachable: not inert or hidden, and not inside the body of a closed <details>
        // (its summary stays reachable), which keeps layout boxes but is skipped by the browser.
        .filter((el) => el.tabIndex >= 0 && !el.disabled && el.checkVisibility({ contentVisibilityAuto: true, visibilityProperty: true }) && !el.closest('[inert],[hidden]'))
        .filter((el) => { const closed = el.closest('details:not([open])'); return !closed || el.closest('summary')?.parentElement === closed })
        .filter((el) => el.matches('a[href],button,input,select,textarea,summary,[tabindex]') && (el.type !== 'radio' || el.checked || !el.name))
        .map((el) => String(all.indexOf(el)))
    })
    for (const key of [...Array(entry.tabbable.length + 4).fill('Tab'), ...Array(entry.tabbable.length + 4).fill('Shift+Tab')]) {
      await page.keyboard.press(key)
      entry.path.push(await where())
    }
    const reached = new Set(entry.path.filter((p) => p.startsWith('inside')).map((p) => p.split(' ')[1]))
    entry.distinct = reached.size
    entry.dialogFocused = opened === 'dialog' || entry.path.includes('dialog')
    entry.missed = entry.tabbable.filter((i) => !reached.has(i))
    entry.unexpected = [...reached].filter((i) => !entry.tabbable.includes(i))
    entry.outside = entry.path.filter((p) => p.startsWith('outside'))
    // The browser may take focus to its own UI between the last and first dialog control,
    // which leaves document.body active for one step; it must never stay there.
    entry.bodyRuns = entry.path.some((p, i) => p === 'body' && entry.path[i + 1] === 'body')
    const frames = await page.locator('dialog[open] .frameStrip button').count()
    entry.lastIsChart = (await page.locator('dialog[open] .frameStrip button').last().getAttribute('aria-label')) === 'Measurement chart'
    await page.locator('dialog[open] .imagePlate').focus()
    for (let i = 1; i < frames; i++) await page.keyboard.press('ArrowRight')
    await page.locator('#chartPlate').waitFor()
    entry.chartAfterArrows = frames - 1
    entry.sameSource = await page.evaluate(() => {
      const plate = document.querySelector('dialog[open] #chartPlate table'),
        details = [...document.querySelectorAll('dialog[open] details table')].at(-1)
      const text = (t) => t.textContent.replace(/\s+/g, ' ').trim()
      return !!plate && !!details && text(plate) === text(details) && plate.querySelectorAll('th[scope]').length > 0
    })
    await capture(page, width + '-drawer-chart')
    const sizes = page.locator('dialog[open] button[data-sku]')
    entry.soldOut = await page.locator('dialog[open] button[data-sku][disabled]').allInnerTexts()
    entry.addBefore = await page.locator('dialog[open] [data-add]').isDisabled()
    await page.locator('dialog[open] button[data-sku][disabled]').first().click({ force: true })
    entry.addAfterSoldOut = await page.locator('dialog[open] [data-add]').isDisabled()
    await sizes.and(page.locator(':not([disabled])')).first().click()
    entry.addAfterAvailable = await page.locator('dialog[open] [data-add]').isDisabled()
    await page.keyboard.press('Escape')
    // A dialog that ignores Escape is recorded as a failure below, after the focus findings.
    entry.closed = await page.locator('dialog').waitFor({ state: 'hidden', timeout: 5000 }).then(() => true, () => false)
    entry.restored = await card.evaluate((el) => el === document.activeElement)
    entry.url = new URL(page.url()).pathname
    report.drawer.push(entry)
    await context.close()
  }
  // 4. Footer: complete logo, link type and targets, against the approved study at the same width.
  if (want('footer')) for (const width of widths) {
    const read = () => {
      const foot = document.querySelector('footer') || document.querySelector('.ending')
      const logo = foot.querySelector('img')
      const links = [...foot.querySelectorAll('a')].filter((a) => a.getBoundingClientRect().width > 0)
      const r = logo?.getBoundingClientRect()
      return {
        logo: logo ? { complete: logo.complete && logo.naturalWidth > 0, inside: r.left >= 0 && r.right <= innerWidth, width: Math.round(r.width) } : null,
        links: links.length,
        size: [...new Set(links.map((a) => parseFloat(getComputedStyle(a).fontSize)))],
        minHeight: Math.min(...links.map((a) => Math.round(a.getBoundingClientRect().height))),
        labels: links.map((a) => a.textContent.trim()).filter(Boolean),
      }
    }
    const { page, context } = await open(width, '/')
    await page.evaluate(() => scrollTo(0, document.body.scrollHeight))
    await page.waitForTimeout(300)
    const actual = await page.evaluate(read)
    // The credits link stays in its sentence: no float, adjacent to the preceding text.
    actual.credits = await page.evaluate(() => {
      const link = document.querySelector('.colophon > span a')
      if (!link) return null
      const text = document.createRange()
      text.selectNodeContents(link.parentElement.firstChild)
      const a = text.getBoundingClientRect(),
        b = link.getBoundingClientRect()
      return { float: getComputedStyle(link).float, gap: Math.round(b.left - a.right), sameLine: Math.abs(b.top + b.height / 2 - (a.top + a.height / 2)) < 12 }
    })
    await capture(page, width + '-footer')
    await context.close()
    const ref = await browser.newPage({ viewport: { width, height: width === 1440 ? 900 : 844 } })
    await ref.goto(pathToFileURL(resolve('local-only/reference/Inverno-' + (width === 1440 ? 'Line-of-Sight-Edition-II' : 'Edition-II-Mobile') + '.html')).href)
    await ref.evaluate(() => document.fonts.ready)
    const reference = await ref.evaluate(read)
    await ref.close()
    report.footer.push({ width, actual, reference: { size: reference.size, links: reference.links, labels: reference.labels } })
  }
  // 4b. Protected silhouette: the toggle shows the exact approved 768×1024 bytes, never a derivative.
  if (want('silhouette')) for (const width of [390, 1440]) {
    const { page, context } = await open(width, '/')
    await page.locator('#material').scrollIntoViewIfNeeded()
    await page.getByRole('button', { name: 'The silhouette' }).click()
    const frame = page.locator('img[data-pic="202"]')
    await frame.evaluate((img) => {
      img.loading = 'eager'
      return img.decode()
    })
    await page.waitForTimeout(900)
    report.silhouette.push({
      width,
      ...(await frame.evaluate(async (img) => {
        const bytes = await (await fetch(img.currentSrc)).arrayBuffer()
        const digest = [...new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))].map((b) => b.toString(16).padStart(2, '0')).join('')
        return { natural: [img.naturalWidth, img.naturalHeight], digest, alt: img.alt }
      })),
    })
    await capture(page, width + '-silhouette')
    await context.close()
  }
  // 5. Film while approved: refused autoplay and recovery, explicit reduced motion and Save-Data, normal playback.
  const film = {}
  let edition
  if (want('film')) {
  const hero = (page) =>
    page.evaluate(() => {
      const v = document.querySelector('#film'),
        play = document.querySelector('#play'),
        section = document.querySelector('.hero')
      const poster = [...section.querySelectorAll('.heroStill img, .motion img')].some((i) => i.complete && i.naturalWidth > 0)
      return { plays: [...window.__plays], posterOnly: section.classList.contains('posterOnly'), poster, src: v?.hasAttribute('src') ?? null, paused: v?.paused ?? null, time: v?.currentTime || 0, control: play && !play.hidden ? play.getAttribute('aria-label') : null, note: document.querySelector('#filmNote')?.textContent || '', title: section.querySelector('h1')?.textContent || '' }
    })
  for (const mode of ['deny', 'reduce', 'save', 'normal']) {
    const { page, context, requests } = await open(390, '/', { mode })
    // Sample once the opening has settled (refusal noted, or playback under way), never on a fixed delay alone.
    const settled = { deny: () => document.querySelector('#filmNote')?.textContent, normal: () => document.querySelector('#film')?.currentTime > 0 }[mode]
    await page.waitForLoadState('networkidle')
    if (settled) await page.waitForFunction(settled, null, { timeout: 15000 }).catch(() => {})
    await page.waitForTimeout(1500)
    const state = await hero(page)
    state.videoRequests = requests.filter((p) => p.startsWith('/clips/')).length
    await capture(page, '390-film-' + mode)
    if (mode === 'deny') {
      await page.locator('#play').click()
      await page.waitForFunction(() => document.querySelector('#film').currentTime > 0.5)
      state.recovered = await hero(page)
    }
    if (mode === 'normal') {
      // N-02: normal playback may follow Playwright's own user activation (its evaluations count
      // as a gesture); recorded, not claimed as passive autoplay. Only deny mode is passive.
      state.firstPlayActivated = / active$/.test(state.plays[0] || '')
      await page.waitForFunction(() => document.querySelector('#film').currentTime > 1)
      const control = page.locator('#play')
      const box = await control.boundingBox()
      state.controlSize = [Math.round(box.width), Math.round(box.height)]
      await control.focus()
      await page.keyboard.press('Enter')
      state.pausedByKey = await page.evaluate(() => document.querySelector('#film').paused)
      state.label = await control.getAttribute('aria-label')
      await page.keyboard.press('Enter')
      await page.locator('#pieces').scrollIntoViewIfNeeded()
      await page.waitForTimeout(400)
      state.pausedOffscreen = await page.evaluate(() => document.querySelector('#film').paused)
    }
    film[mode] = state
    await context.close()
  }
  const { page: before, context: c1 } = await open(390, '/')
  const clip = await before.evaluate(() => document.querySelector('#film').dataset.film480)
  await c1.close()
  film.clip = clip
  film.approved = { direct: await http(clip), range: await http(clip, { range: 'bytes=0-99' }) }
  // 6. Withdrawal only: no republication. The live edition must stop serving the film at once.
  film.withdraw = fixture('--withdraw')
  edition = (film.withdraw.out.match(/^withdrawn [0-9a-f]{64} edition (\d+)$/) || [])[1]
  {
    const { page, context, requests } = await open(390, '/', { mode: 'normal' })
    await page.waitForTimeout(1500)
    film.withdrawn = {
      ...(await hero(page)),
      markup: await page.evaluate(() => /\/clips\/|id="film"|id="play"/.test(document.documentElement.outerHTML)),
      videoRequests: requests.filter((p) => p.startsWith('/clips/')).length,
      direct: await http(clip),
      range: await http(clip, { range: 'bytes=0-99' }),
    }
    await capture(page, '390-film-withdrawn')
    await context.close()
  }
  // 7. Republishing content that still names the withdrawn film is refused, and nothing reopens.
  film.republish = fixture('--republish')
  film.afterRefusal = await http(clip)
  report.film = film
  }

  // Assertions.
  for (const a of report.audits) {
    enforce(a.width + ' ' + a.path + ' ' + a.mode, a)
    assert.equal(a.text, false, a.path + ' AI caption')
  }
  for (const k of report.keyboard) {
    enforceKeys(k.label, k)
    assert.equal(k.first[0], 'A Skip to content', k.label + ' first stop')
    assert.ok(k.region > 0, k.label + ' no footer controls found')
  }
  for (const d of report.drawer) {
    assert.ok(d.focusIn, d.width + ' focus did not move into the drawer')
    assert.deepEqual(d.outside, [], d.width + ' focus reached the page behind the drawer')
    assert.equal(d.bodyRuns, false, d.width + ' focus stayed on the document body')
    // N-01: every tabbable descendant is reached and nothing else; the dialog element is counted apart.
    assert.ok(d.tabbable.length >= 4, d.width + ' drawer has ' + d.tabbable.length + ' tabbable controls')
    assert.deepEqual(d.missed, [], d.width + ' drawer controls never reached by Tab and Shift+Tab')
    assert.deepEqual(d.unexpected, [], d.width + ' focus reached a drawer element outside the tab order')
    assert.equal(d.distinct, d.tabbable.length)
    assert.ok(d.closed && d.lastIsChart && d.sameSource && d.restored, JSON.stringify(d))
    assert.ok(d.soldOut.some((t) => /Sold out/.test(t)), d.width + ' no disabled sold-out size')
    assert.deepEqual([d.addBefore, d.addAfterSoldOut, d.addAfterAvailable], [true, true, false], d.width + ' add to bag availability')
    assert.equal(d.url, '/')
  }
  for (const f of report.footer) {
    assert.ok(f.actual.logo?.complete && f.actual.logo.inside, JSON.stringify(f))
    const c = f.actual.credits
    assert.ok(c && c.float === 'none' && c.sameLine && c.gap < 30, f.width + ' credits ' + JSON.stringify(c))
    if (f.width < 768) assert.ok(Math.max(...f.actual.size) <= Math.max(...f.reference.size) + 0.5 && f.actual.minHeight >= 44, f.width + ' mobile footer links ' + JSON.stringify(f))
  }
  for (const s of report.silhouette) {
    assert.deepEqual(s.natural, [768, 1024])
    assert.equal(s.digest, SILHOUETTE)
    assert.ok(s.alt)
  }
  if (want('film')) {
  const { deny, reduce, save, normal } = film
  assert.match(deny.plays[0] || '', /^NotAllowedError \d+$/, 'the browser policy refused the first play() without user activation')
  assert.ok(deny.posterOnly && deny.poster && deny.paused, 'refused autoplay keeps the poster ' + JSON.stringify(deny))
  assert.equal(deny.control, 'Play opening film')
  assert.equal(deny.note, 'Film paused. Use play to try again.')
  assert.ok(!deny.recovered.posterOnly && !deny.recovered.paused && deny.recovered.note === '' && deny.recovered.control === 'Pause opening film', 'play recovers ' + JSON.stringify(deny.recovered))
  // P6 CR-01 (supersedes "no control"): the poster with the play control, and no film request
  // until the visitor presses it (tests/p6Device.mjs covers the press).
  for (const [name, s] of [['reduce', reduce], ['save', save]]) {
    assert.equal(s.videoRequests, 0, name + ' video requests')
    assert.ok(s.posterOnly && s.poster && s.control === 'Play opening film' && s.src === false, name + ' ' + JSON.stringify(s))
  }
  assert.ok(normal.videoRequests > 0 && !normal.posterOnly && normal.pausedByKey && normal.pausedOffscreen, JSON.stringify(normal))
  assert.deepEqual(normal.controlSize, [44, 44])
  const a = film.approved
  assert.deepEqual([a.direct.status, a.direct.type, a.direct.cache], [200, 'video/mp4', 'no-store, private'])
  assert.deepEqual([a.range.status, a.range.cache, a.range.length], [206, 'no-store, private', 100])
  assert.match(a.range.range, /^bytes 0-99\/\d+$/)
  assert.equal(film.withdraw.status, 0, 'withdrawal failed ' + film.withdraw.err)
  assert.ok(edition, 'withdrawal output ' + film.withdraw.out)
  const w = film.withdrawn
  assert.ok(w.posterOnly && w.poster && w.title, 'withdrawn opening keeps its poster ' + JSON.stringify(w))
  assert.deepEqual([w.markup, w.videoRequests, w.control], [false, 0, null])
  assert.deepEqual([w.direct.status, w.direct.cache, w.range.status, w.range.cache], [404, 'no-store, private', 404, 'no-store, private'])
  assert.equal(film.republish.status, 0, 'republish check ' + film.republish.out + ' ' + film.republish.err)
  assert.equal(film.republish.out, 'republish refused 422 edition ' + edition)
  assert.equal(film.afterRefusal.status, 404)
  }
  assert.deepEqual(report.faults, [])
  // M-03: every selected section ran in full; nothing passes by having checked nothing.
  const coverage = {
    audit: () => assert.equal(report.audits.length, widths.length * (pages.length + 1), 'audit coverage'),
    keyboard: () => assert.equal(report.keyboard.length, 4, 'keyboard coverage'),
    drawer: () => assert.equal(report.drawer.length, 2, 'drawer coverage'),
    footer: () => assert.equal(report.footer.length, widths.length, 'footer coverage'),
    silhouette: () => assert.equal(report.silhouette.length, 2, 'silhouette coverage'),
    film: () => assert.ok(['deny', 'reduce', 'save', 'normal', 'withdrawn', 'republish', 'afterRefusal'].every((k) => report.film[k]), 'film coverage'),
  }
  for (const s of sections) coverage[s]()
  report.summary = {
    audits: report.audits.length,
    overlaySamples: report.audits.reduce((n, a) => n + a.overlays.samples.length, 0),
    overlaySkipped: report.audits.flatMap((a) => a.overlays.skipped.map((x) => a.width + ' ' + a.path + ' ' + a.mode + ': ' + x.text + ' (' + x.reason + ')')),
    lowestP05: Math.min(...report.audits.flatMap((a) => a.overlays.samples.map((x) => x.p05))),
    lowestMin: Math.min(...report.audits.flatMap((a) => a.overlays.samples.map((x) => x.min))),
    belowMin: report.audits.flatMap((a) => a.overlays.belowMin.map((x) => a.width + ' ' + a.path + ' ' + a.mode + ': ' + x)),
    inlineExempt: [...new Set(report.audits.flatMap((a) => a.inlineExempt))],
    userAgentSized: [...new Set(report.audits.flatMap((a) => a.userAgentSized))],
    noH1: report.audits.filter((a) => a.h1 === 0).map((a) => a.width + ' ' + a.path),
  }
  console.log('experience checks passed')
} catch (e) {
  failure = e
  throw e
} finally {
  settle(report.provenance, failure)
  console.log('PROVENANCE ' + JSON.stringify(report.provenance))
  writeFileSync(dest + '/report.json', JSON.stringify(report, null, 2))
  await browser.close()
  await strict.close()
}
