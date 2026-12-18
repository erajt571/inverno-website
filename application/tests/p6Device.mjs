// P6 device-qualification corrections (CR-01..CR-05, DF-01, DF-02, favicon) on the isolated
// loopback fixture with the authorised prepared Edition II media. Synthetic data only.
//
// Prerequisites: the experience.mjs header (container, migrate:fresh, tests/edition.php
// --commerce, tests/film.php <original>, php -S tests/router.php), then from the repository root:
//   VISUAL_PORT=<port> node application/tests/p6Device.mjs
// The film is not withdrawn by this run. Browser: BROWSER_CHANNEL (default chrome).
// 200% text is emulated as Chrome on Android applies it, as page zoom: the layout viewport of
// a 412 x 915 phone becomes 206 x 457 CSS px. Real-device confirmation stays with the owner.
import { chromium } from 'playwright-core'
import { request } from 'node:http'
import { mkdirSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'
import { provenance, settle } from './provenance.mjs'

const site = 'https://shop.inverno.test'
const port = Number(process.env.VISUAL_PORT || 18168)
const dest = resolve(process.env.P6_DEVICE_OUT || 'local-only/p6/device-corrections')
mkdirSync(dest, { recursive: true })
const channel = process.env.BROWSER_CHANNEL || 'chrome'
const browser = await chromium.launch({ channel })
// Refused autoplay: Edge applies this policy to muted autoplay too (experience.mjs); Chrome does not.
const strict = await chromium.launch({ channel: process.env.DENY_CHANNEL || 'msedge', args: ['--autoplay-policy=user-gesture-required'] })
const report = { provenance: provenance('p6Device'), browser: browser.version(), faults: [] }
const failures = []
const check = (ok, message) => {
  if (!ok) failures.push(message)
}

async function open({ width, height, dpr = 2, reduce = false, save = false, deny = false }) {
  const context = await (deny ? strict : browser).newContext({
    viewport: { width, height },
    deviceScaleFactor: dpr,
    hasTouch: width < 900,
    reducedMotion: reduce ? 'reduce' : 'no-preference',
    extraHTTPHeaders: save ? { 'Save-Data': 'on' } : {},
  })
  if (save)
    await context.addInitScript(() =>
      Object.defineProperty(navigator, 'connection', { value: { saveData: true, addEventListener() {} } }),
    )
  // CR-05: the resting layout must not arrive as a layout shift.
  await context.addInitScript(() => {
    window.shift = 0
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) if (!e.hadRecentInput) window.shift += e.value
    }).observe({ type: 'layout-shift', buffered: true })
  })
  const page = await context.newPage()
  page.setDefaultTimeout(30000)
  const requests = []
  const tag = `${width}x${height}${reduce ? ' reduce' : ''}${save ? ' save' : ''}`
  page.on('pageerror', (e) => report.faults.push(tag + ' ' + e.message))
  page.on('console', (m) => {
    if (m.type() === 'error') report.faults.push(tag + ' ' + m.text().slice(0, 160))
  })
  await context.route('**/*', async (route) => {
    const r = route.request(),
      url = new URL(r.url())
    if (url.origin !== site) return route.abort()
    requests.push(url.pathname)
    const res = await local(r, url, await r.allHeaders())
    if (res.status >= 400) report.faults.push(tag + ' ' + url.pathname + ' ' + res.status)
    await route.fulfill(res)
  })
  // Playwright evaluations count as user activation: in deny mode nothing is evaluated until the
  // browser's own autoplay policy has settled the first play().
  if (deny)
    await context.addInitScript(() => {
      const play = HTMLMediaElement.prototype.play
      HTMLMediaElement.prototype.play = function () {
        const p = play.call(this)
        p.then(() => console.debug('__play played'), (e) => console.debug('__play ' + e.name))
        return p
      }
    })
  const firstPlay = deny ? page.waitForEvent('console', { predicate: (m) => m.text().startsWith('__play '), timeout: 20000 }) : null
  await page.goto(site + '/', { waitUntil: 'load' })
  if (firstPlay) report.firstPlay = (await firstPlay).text()
  await page.evaluate(() => document.fonts.ready)
  return { page, context, requests }
}
const shot = (page, name) => page.screenshot({ path: dest + '/' + name + '.png' })
const jump = (page, y) =>
  page.evaluate((top) => {
    scrollTo({ top, behavior: 'instant' })
    return scrollY
  }, Math.round(y))
// Wait until a value read in the page stops changing (smoothing has caught up).
async function rest(page, read, ms = 4000) {
  let last = null,
    same = 0
  const end = Date.now() + ms
  while (Date.now() < end) {
    const now = JSON.stringify(await page.evaluate(read))
    same = now === last ? same + 1 : 0
    if (same >= 3) return JSON.parse(now)
    last = now
    await page.waitForTimeout(60)
  }
  return JSON.parse(last)
}
const http = (path, host = 'shop.inverno.test') =>
  new Promise((done, fail) => {
    const call = request({ hostname: '127.0.0.1', port, path, headers: { host } }, (res) => {
      res.resume()
      res.on('end', () => done({ status: res.statusCode, type: res.headers['content-type'] }))
    })
    call.on('error', fail)
    call.end()
  })

// In-page readers.
function heroState() {
  const v = document.querySelector('#film'),
    play = document.querySelector('#play'),
    hero = document.querySelector('.hero')
  const box = (el) => {
    const r = el.getBoundingClientRect()
    return [Math.round(r.left), Math.round(r.right), Math.round(r.width)]
  }
  return {
    posterOnly: hero.classList.contains('posterOnly'),
    posterRest: hero.classList.contains('posterRest'),
    control: play && !play.hidden && play.checkVisibility() ? play.getAttribute('aria-label') : null,
    src: v?.hasAttribute('src') ?? null,
    time: v?.currentTime || 0,
    paused: v?.paused ?? null,
    reveal: hero.style.getPropertyValue('--reveal'),
    still: box(hero.querySelector('.heroStill')),
    motion: box(hero.querySelector('.motion')),
    stillImg: box(hero.querySelector('.heroStill img')),
    motionImg: box(hero.querySelector('.motion img')),
    width: innerWidth,
    shift: Number(window.shift.toFixed(4)),
  }
}
function diamondState() {
  const d = document.querySelector('#diamond'),
    pin = d.querySelector('.pin')
  const scale = (img) => {
    if (!img) return null
    const t = getComputedStyle(img).transform
    return t === 'none' ? 1 : Number(t.match(/^matrix\(([^,]+)/)[1])
  }
  const r = pin.getBoundingClientRect()
  return {
    progress: d.style.getPropertyValue('--progress'),
    left: scale(d.querySelector('.a img')),
    right: scale(d.querySelector('.crochet img')),
    leftTransform: d.querySelector('.a img') ? getComputedStyle(d.querySelector('.a img')).transform : null,
    pic: d.querySelector('.crochet img')?.dataset.pic,
    travel: d.offsetHeight - pin.offsetHeight,
    inlineHeight: d.style.height,
    sticky: getComputedStyle(pin).position,
    pinTop: Math.round(r.top),
    pinBottom: Math.round(r.bottom),
    inner: innerHeight,
  }
}
// Scroll position at which a pinned section's shown progress would be q (public.ts pinned()).
function pinnedAt([selector, pinSelector, q]) {
  const s = document.querySelector(selector),
    pin = s.querySelector(pinSelector)
  const pad = parseFloat(getComputedStyle(s).paddingTop) || 0
  const top = parseFloat(pin.style.top || getComputedStyle(pin).top) || 0
  return s.getBoundingClientRect().top + scrollY + pad - top + q * 0.8 * Math.round(innerHeight * 1.1)
}
function companyState() {
  const c = document.querySelector('#company')
  const frames = [...c.querySelectorAll('.companyFrames a')]
  const m = (el) => {
    const t = getComputedStyle(el).transform
    if (t === 'none') return { a: 1, e: 0, f: 0 }
    const v = t.match(/^matrix\((.+)\)$/)[1].split(',').map(Number)
    return { a: v[0], e: v[4], f: v[5] }
  }
  return {
    enter: frames.map((a) => a.style.getPropertyValue('--enter')),
    frame: frames.map((a) => m(a)),
    picture323: m(c.querySelector('.study-323 picture')),
    img125: m(c.querySelector('.study-125 img')),
    inlineHeight: c.style.height,
    travel: c.offsetHeight - (c.querySelector('.companyPin')?.offsetHeight || 0),
  }
}
// Samples after an instant jump: [ms since the jump, shown value] until it is final.
function sampleAfterJump([kind, top, limit]) {
  const read = () =>
    kind === 'diamond'
      ? parseFloat(document.querySelector('#diamond').style.getPropertyValue('--progress'))
      : parseFloat([...document.querySelectorAll('#company .companyFrames a')][Number(kind.slice(-1))].style.getPropertyValue('--enter'))
  return new Promise((done) => {
    const start = performance.now()
    scrollTo({ top, behavior: 'instant' })
    const scrolled = scrollY
    const samples = []
    const tick = (now) => {
      samples.push([Math.round(now - start), read()])
      if (now - start < limit) requestAnimationFrame(tick)
      else done({ scrolled, samples })
    }
    requestAnimationFrame(tick)
  })
}
const finishedAt = (samples, goal) => {
  const i = samples.findIndex(([, v]) => Math.abs(v - goal) < 0.0005)
  return i < 0 ? null : samples[i][0]
}

// Each part records an exception as a failure and the run goes on, so a negative control
// reports every item.
async function part(name, run) {
  try {
    await run()
  } catch (e) {
    failures.push(name + ': ' + String(e.message).split('\n')[0])
  }
}

let failure
try {
  // CR-01: conserve preferences keep the poster with the play control and request nothing
  // until the visitor presses it; the film then plays. CR-05: in that resting state the poster
  // sits beside the still on phones, never under it.
  await part('CR-01 film', async () => {
  report.film = []
  for (const [width, height] of [[390, 844], [320, 640], [1440, 900]])
    for (const mode of ['reduce', 'save']) {
      const { page, context, requests } = await open({ width, height, reduce: mode === 'reduce', save: mode === 'save' })
      await page.waitForTimeout(2000)
      const before = await page.evaluate(heroState)
      before.clips = requests.filter((p) => p.startsWith('/clips/')).length
      await shot(page, `cr01-${width}-${mode}-poster`)
      if (before.control) await page.locator('#play').click()
      await page.waitForFunction(() => document.querySelector('#film').currentTime > 0.3, null, { timeout: before.control ? 15000 : 1000 }).catch(() => {})
      const after = await page.evaluate(heroState)
      after.clips = requests.filter((p) => p.startsWith('/clips/')).length
      report.film.push({ width, mode, before, after })
      const tag = `CR-01 ${width} ${mode}`
      check(before.posterOnly && before.posterRest, tag + ': poster resting state ' + JSON.stringify(before))
      check(before.control === 'Play opening film', tag + ': visible labelled play control, got ' + before.control)
      check(before.src === false && before.clips === 0, tag + ': no film requested before play ' + before.clips)
      check(after.clips > 0 && after.time > 0.3 && !after.paused, tag + ': plays after the press ' + JSON.stringify(after))
      check(!after.posterOnly && !after.posterRest && after.control === 'Pause opening film', tag + ': playing state ' + JSON.stringify(after))
      if (mode === 'reduce') check(after.reveal === '1', tag + ': no reveal animation under reduced motion, --reveal ' + after.reveal)
      if (width <= 720) {
        // The visible poster is the picture; its box moves with a transform and is clipped by the hero.
        const [, stillRight] = before.still,
          [motionLeft, motionRight, motionWidth] = before.motionImg
        check(motionLeft >= stillRight - 1, `CR-05 ${width} ${mode}: poster starts after the still (${motionLeft} < ${stillRight})`)
        check(motionRight <= width + 1 && motionWidth <= width * 0.5, `CR-05 ${width} ${mode}: poster within the right half ${JSON.stringify(before.motionImg)}`)
        check(before.shift < 0.01, `CR-05 ${width} ${mode}: no layout shift into the resting layout (${before.shift})`)
        check(after.motion[2] >= width - 1, `CR-05 ${width} ${mode}: film plays full width ${JSON.stringify(after.motion)}`)
      }
      await context.close()
    }
  // Refused autoplay also rests side by side; normal autoplay starts from the unchanged opening.
  {
    const { page, context } = await open({ width: 390, height: 844, deny: true })
    await page.waitForFunction(() => document.querySelector('#filmNote')?.textContent, null, { timeout: 15000 }).catch(() => {})
    const s = await page.evaluate(heroState)
    report.filmDeny = s
    check(report.firstPlay === '__play NotAllowedError', 'the browser refused the first play() ' + report.firstPlay)
    check(s.posterRest && s.control === 'Play opening film' && s.motionImg[0] >= s.still[1] - 1 && s.shift < 0.01, 'CR-05 refused autoplay rests side by side ' + JSON.stringify(s))
    await context.close()
  }
  {
    const { page, context } = await open({ width: 390, height: 844 })
    const first = await page.evaluate(heroState)
    await page.waitForFunction(() => document.querySelector('#film').currentTime > 1, null, { timeout: 15000 }).catch(() => {})
    const s = await page.evaluate(heroState)
    report.filmNormal = { first, playing: s }
    check(!first.posterRest, 'CR-05 the opening before autoplay is unchanged ' + JSON.stringify(first))
    check(s.time > 1 && !s.posterOnly && s.motion[2] >= 389, 'CR-01 normal autoplay plays full width ' + JSON.stringify(s))
    await context.close()
  }
  })

  // CR-02/CR-04/DF-02: diamond. The right photograph mirrors the left (left + right = 2.82),
  // from 1.82 down to 1, for both crochet colours; progress follows scrolling at a capped rate.
  await part('diamond', async () => {
  report.diamond = []
  const viewports = [
    ['390', 390, 844],
    ['320', 320, 640],
    ['1440', 1440, 900],
    ['zoom200', 206, 457],
    ['zoom257', 160, 356],
  ]
  for (const [name, width, height] of viewports) {
    const { page, context } = await open({ width, height })
    const entry = { name, colours: {} }
    await page.locator('#diamond').scrollIntoViewIfNeeded()
    await page.waitForFunction(() => document.querySelector('#diamond .crochet img'))
    for (const colour of ['201', '204']) {
      if (colour === '204') await page.locator('#diamond [data-crochet="204"]').click()
      const points = []
      for (const q of [0, 0.25, 0.5, 0.75, 1]) {
        await jump(page, await page.evaluate(pinnedAt, ['#diamond', '.pin', q]))
        points.push(await rest(page, diamondState))
      }
      entry.colours[colour] = points
      const tag = `diamond ${name} ${colour}`
      check(points.every((p) => p.pic === colour), tag + ': colour shown ' + points.map((p) => p.pic))
      check(points.every((p) => p.inlineHeight && p.sticky === 'sticky'), tag + ': pinned and sized ' + JSON.stringify(points[0]))
      for (const [i, q] of [0, 0.25, 0.5, 0.75, 1].entries()) {
        const p = points[i]
        check(Math.abs(parseFloat(p.progress) - q) < 0.02, `${tag}: progress ${p.progress} at ${q}`)
        check(Math.abs(p.left + p.right - 2.82) < 0.004, `CR-02 ${tag}: mirror left ${p.left} right ${p.right} at ${q}`)
      }
      check(Math.abs(points[0].right - 1.82) < 0.004 && Math.abs(points[4].right - 1) < 0.004, `CR-02 ${tag}: right 1.82 -> 1, got ${points[0].right} -> ${points[4].right}`)
      check(Math.abs(points[4].left - 1.82) < 0.004, `CR-02 ${tag}: left reaches 1.82, got ${points[4].left}`)
      check(points[2].pinBottom <= points[2].inner + 1, `DF-02 ${tag}: the pinned photographs stay on screen ${JSON.stringify(points[2])}`)
      check(points[2].travel >= points[2].inner, `CR-04 ${tag}: pinned distance ${points[2].travel} >= viewport ${points[2].inner}`)
    }
    // CR-04: a fast flick from before the section to its end still plays out, about a second.
    await jump(page, (await page.evaluate(pinnedAt, ['#diamond', '.pin', 0])) - height)
    await rest(page, diamondState)
    // Just past the end of the sequence, inside the hold at the end of the pinned distance.
    const target = await page.evaluate(pinnedAt, ['#diamond', '.pin', 1.1])
    const flick = await page.evaluate(sampleAfterJump, ['diamond', target, 2600])
    const at100 = flick.samples.find(([t]) => t >= 100)?.[1]
    const done = finishedAt(flick.samples, 1)
    entry.flick = { scrolled: flick.scrolled, target: Math.round(target), at100, done }
    check(Math.abs(flick.scrolled - Math.round(target)) <= 1, `CR-04 diamond ${name}: scrolling not held (${flick.scrolled} vs ${Math.round(target)})`)
    check(at100 > 0 && at100 < 0.5, `CR-04 diamond ${name}: still playing 100 ms after a flick, ${at100}`)
    check(done !== null && done >= 600 && done <= 1800, `CR-04 diamond ${name}: finishes about a second after the flick, ${done} ms`)
    await shot(page, `diamond-${name}-end`)
    report.diamond.push(entry)
    await context.close()
  }
  })

  // CR-03: company. Desktop pins the frames, which rise in turn; phones move about twice as far.
  await part('CR-03 company desktop', async () => {
  report.company = []
  for (const [width, height] of [[1440, 900], [768, 1024]]) {
    const { page, context } = await open({ width, height })
    await page.locator('#company').scrollIntoViewIfNeeded()
    const at = []
    for (const q of [0, 0.5, 1]) {
      await jump(page, await page.evaluate(pinnedAt, ['#company', '.companyPin', q]))
      at.push(await rest(page, companyState))
    }
    await jump(page, (await page.evaluate(pinnedAt, ['#company', '.companyPin', 0])) - height)
    await rest(page, companyState)
    const flick = await page.evaluate(sampleAfterJump, ['company0', await page.evaluate(pinnedAt, ['#company', '.companyPin', 1.1]), 2600])
    const at100 = flick.samples.find(([t]) => t >= 100)?.[1]
    const done = finishedAt(flick.samples, 0)
    report.company.push({ width, at, flick: { at100, done } })
    const tag = `CR-03 company ${width}`
    check(at[0].frame[2].f > 0.3 * height && at[0].frame[0].f > 0, tag + ': frames start lowered ' + JSON.stringify(at[0].frame))
    check(at[2].frame.every((f) => Math.abs(f.f) < 0.5), tag + ': frames settle in place ' + JSON.stringify(at[2].frame))
    check(at[1].frame[0].f < at[1].frame[1].f && at[1].frame[1].f < at[1].frame[2].f, tag + ': frames rise in turn ' + JSON.stringify(at[1].frame))
    check(at[1].travel >= height, `CR-04 company ${width}: pinned distance ${at[1].travel}`)
    check(at100 > 0 && at100 < 1, `CR-04 company ${width}: still moving 100 ms after a flick, ${at100}`)
    check(done !== null && done <= 1800, `CR-04 company ${width}: finishes after the flick, ${done} ms`)
    await context.close()
  }
  })
  await part('CR-03 company phones', async () => {
  for (const [width, height] of [[390, 844], [320, 640]]) {
    const { page, context } = await open({ width, height })
    const top = await page.evaluate(() => document.querySelector('.study-323').getBoundingClientRect().top + scrollY)
    await jump(page, top - height * 0.95)
    const low = await rest(page, companyState)
    await jump(page, top - height * 0.1)
    const high = await rest(page, companyState)
    await jump(page, top - height * 0.95)
    await rest(page, companyState)
    const flick = await page.evaluate(sampleAfterJump, ['company1', Math.round(top - height * 0.1), 2600])
    const at100 = flick.samples.find(([t]) => t >= 100)?.[1]
    report.company.push({ width, low, high, flick: { at100, done: finishedAt(flick.samples, parseFloat(high.enter[1])) } })
    const tag = `CR-03 company ${width}`
    const shift = low.picture323.e - high.picture323.e
    check(shift > 0.09 * width, `${tag}: Bolero frame travels ${shift.toFixed(1)} px (> 9vw)`)
    check(low.img125.a - high.img125.a > 0.15 || low.img125.a > 1.25, `${tag}: Mesh frame zoom ${low.img125.a} -> ${high.img125.a}`)
    check(at100 > parseFloat(high.enter[1]) + 0.02, `CR-04 ${tag}: still moving 100 ms after a flick, ${at100}`)
    check(!low.inlineHeight, `${tag}: phones are not pinned`)
    await context.close()
  }
  })

  // Static presentations: reduced motion; landscape phones; company under Save-Data.
  await part('static', async () => {
  report.static = []
  for (const [name, opts] of [
    ['reduce-390', { width: 390, height: 844, reduce: true }],
    ['reduce-1440', { width: 1440, height: 900, reduce: true }],
    ['landscape-844', { width: 844, height: 390 }],
    ['save-1440', { width: 1440, height: 900, save: true }],
    ['save-390', { width: 390, height: 844, save: true }],
  ]) {
    const { page, context } = await open(opts)
    await page.locator('#company').scrollIntoViewIfNeeded()
    await page.waitForTimeout(600)
    await page.locator('#diamond').scrollIntoViewIfNeeded()
    await page.waitForTimeout(600)
    const d = await page.evaluate(diamondState),
      c = await page.evaluate(companyState)
    report.static.push({ name, d, c })
    if (!name.startsWith('save')) {
      check(d.sticky === 'static' && !d.inlineHeight && d.leftTransform === 'none' && d.right === 1, `static ${name}: diamond ${JSON.stringify(d)}`)
    } else {
      check(d.inlineHeight && d.sticky === 'sticky', `static ${name}: Save-Data keeps the diamond sequence as before ${JSON.stringify(d)}`)
    }
    check(!c.inlineHeight && c.enter.every((e) => e === ''), `static ${name}: company ${JSON.stringify(c)}`)
    await context.close()
  }
  })

  // DF-01: the arrows and the rest of the street text keep one place for all five pieces; the
  // co-ords colours sit to the right of the arrows and show only on the co-ords photograph.
  await part('DF-01 street', async () => {
  report.street = []
  for (const [width, height] of [[390, 844], [320, 640], [1440, 900], [768, 1024]]) {
    const { page, context } = await open({ width, height })
    await page.locator('#street').scrollIntoViewIfNeeded()
    const read = () => {
      const r = (s) => {
        const b = document.querySelector(s).getBoundingClientRect()
        return [b.left, b.top, b.width, b.height].map((v) => Math.round(v * 2) / 2)
      }
      const looks = document.querySelector('#locationLooks')
      return {
        prev: r('#prevStreet'),
        next: r('#nextStreet'),
        open: r('#sopen'),
        h2: r('.street h2'),
        title: r('#stitle').slice(1, 2),
        text: r('.street .stext'),
        figure: r('.street figure'),
        looks: r('#locationLooks'),
        shown: looks.checkVisibility({ visibilityProperty: true }),
        focusable: [...looks.querySelectorAll('button')].some((b) => b.checkVisibility({ visibilityProperty: true })),
        count: document.querySelector('#scount').textContent,
        overflow: document.documentElement.scrollWidth - innerWidth,
      }
    }
    const states = [await page.evaluate(read)]
    for (let i = 0; i < 5; i++) {
      await page.locator('#nextStreet').click()
      states.push(await page.evaluate(read))
    }
    report.street.push({ width, states })
    const tag = `DF-01 street ${width}`
    for (const key of ['prev', 'next', 'open', 'h2', 'title', 'text', 'figure', 'looks'])
      check(states.every((s) => JSON.stringify(s[key]) === JSON.stringify(states[0][key])), `${tag}: ${key} moved ${states.map((s) => JSON.stringify(s[key])).join(' ')}`)
    check(states.map((s) => s.count).join() === '1 / 5,2 / 5,3 / 5,4 / 5,5 / 5,1 / 5', tag + ': five pieces then back ' + states.map((s) => s.count))
    check(states.every((s) => s.shown === (s.count === '1 / 5') && s.focusable === s.shown), tag + ': colours only on co-ords ' + states.map((s) => s.shown + '/' + s.focusable))
    const [nx, ny, nw, nh] = states[0].next,
      [lx, ly, , lh] = states[0].looks
    check(lx >= nx + nw && Math.abs(ly + lh / 2 - (ny + nh / 2)) < 6, `${tag}: colours to the right of the arrows ${JSON.stringify(states[0].next)} ${JSON.stringify(states[0].looks)}`)
    check(states.every((s) => s.overflow <= 0), tag + ': no horizontal overflow')
    await shot(page, `df01-${width}-coords`)
    await context.close()
  }
  })

  // Favicon on both host names (served from public/ by the host; tests/router.php here).
  report.favicon = { shop: await http('/favicon.ico'), studio: await http('/favicon.ico', 'studio.inverno.test') }
  for (const [host, r] of Object.entries(report.favicon)) check(r.status === 200 && r.type === 'image/x-icon', `favicon ${host} ${JSON.stringify(r)}`)

  report.faults = [...new Set(report.faults)]
  check(report.faults.length === 0, 'page faults ' + JSON.stringify(report.faults))
  report.failures = failures
  assert.deepEqual(failures, [])
  console.log('p6 device correction checks passed')
} catch (e) {
  failure = e
  report.failures = failures
  throw e
} finally {
  settle(report.provenance, failure)
  console.log('PROVENANCE ' + JSON.stringify(report.provenance))
  writeFileSync(dest + '/report.json', JSON.stringify(report, null, 2))
  if (failures.length) console.log('FAILURES\n' + failures.join('\n'))
  await browser.close()
  await strict.close()
}
