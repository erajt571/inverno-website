// P5B B1-A: rendered experience, accessibility and film checks on the isolated loopback fixture.
// Run from the repository root after tests/edition.php --commerce and tests/film.php <original>:
//   VISUAL_PORT=18128 node application/tests/experience.mjs
// Automated checks support, not establish, WCAG 2.2 AA; contrast over imagery is listed for manual review.
import { chromium } from 'playwright-core'
import { spawnSync } from 'node:child_process'
import { mkdirSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'
import assert from 'node:assert/strict'
import { local } from './fixtureProxy.mjs'

const site = 'https://shop.inverno.test'
const dest = resolve('local-only/p5b-b1/experience')
mkdirSync(dest, { recursive: true })
const container = process.env.DEV_CONTAINER || 'inverno-p5b-dev'
const browser = await chromium.launch({
  channel: process.env.BROWSER_CHANNEL || 'msedge',
})
const report = { browser: browser.version(), audits: [], keyboard: [], drawer: [], footer: [], film: {}, faults: [] }
const widths = [320, 390, 430, 768, 1440]

async function open(width, path, { mode = 'normal', height = 844 } = {}) {
  const context = await browser.newContext({
    viewport: { width, height: width === 1440 ? 900 : height },
    hasTouch: width < 900,
    reducedMotion: mode === 'reduce' ? 'reduce' : 'no-preference',
  })
  const page = await context.newPage()
  page.setDefaultTimeout(30000)
  const requests = []
  page.on('pageerror', (e) => report.faults.push(path + ' ' + e.message))
  page.on('console', (m) => {
    if (m.type() === 'error') report.faults.push(path + ' ' + m.text().slice(0, 160))
  })
  await context.addInitScript((mode) => {
    if (mode === 'deny')
      HTMLMediaElement.prototype.play = () =>
        Promise.reject(new DOMException('Blocked', 'NotAllowedError'))
    if (mode === 'save')
      Object.defineProperty(navigator, 'connection', {
        value: { saveData: true, addEventListener() {} },
      })
  }, mode)
  await context.route('**/*', async (route) => {
    const r = route.request(),
      url = new URL(r.url())
    if (url.origin !== site) return route.abort()
    requests.push(url.pathname)
    const res = await local(r, url, await r.allHeaders())
    if (res.status >= 400) report.faults.push(url.pathname + ' ' + res.status)
    await route.fulfill(res)
  })
  await page.goto(site + path, { waitUntil: 'load' })
  await page.evaluate(() => document.fonts.ready)
  return { page, context, requests }
}

// Static rendered-DOM audit. Returns findings; the caller decides what fails.
function audit() {
  const shown = (el) => {
    const r = el.getBoundingClientRect(),
      s = getComputedStyle(el)
    return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && !el.closest('[hidden],dialog:not([open])')
  }
  const name = (el) =>
    (el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/)[0] : '') +
      ' "' + (el.getAttribute('aria-label') || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 28) + '"')
  const rgba = (c) => (c.match(/[\d.]+/g) || []).map(Number).concat([1]).slice(0, 4)
  const lum = ([r, g, b]) => {
    const f = (v) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
  }
  const over = (top, under) => {
    const a = top[3]
    return [0, 1, 2].map((i) => top[i] * a + under[i] * (1 - a)).concat([1])
  }
  const out = { lang: document.documentElement.lang, main: document.querySelectorAll('main').length, h1: 0, headings: [], noalt: [], ids: [], small: [], contrast: [], imageText: 0, checked: 0, outline: [], unlabelled: [] }
  for (const img of document.images) if (!img.hasAttribute('alt') && shown(img)) out.noalt.push(img.currentSrc.split('/').slice(-2).join('/'))
  const hs = [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')].filter(shown)
  out.outline = hs.slice(0, 8).map((h) => h.tagName + ' ' + h.textContent.trim().replace(/\s+/g, ' ').slice(0, 24))
  out.h1 = hs.filter((h) => h.tagName === 'H1').length
  let last = 0
  for (const h of hs) {
    const n = +h.tagName[1]
    if (last && n > last + 1) out.headings.push(h.tagName + ' after H' + last + ': ' + h.textContent.trim().slice(0, 30))
    last = n
  }
  const seen = {}
  for (const el of document.querySelectorAll('[id]')) seen[el.id] = (seen[el.id] || 0) + 1
  out.ids = Object.keys(seen).filter((k) => seen[k] > 1)
  const targets = [...document.querySelectorAll('a[href],button,input,select,textarea,summary,[tabindex]')].filter((el) => shown(el) && el.tabIndex >= 0 && !el.closest('[aria-hidden="true"]'))
  for (const el of targets) {
    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(el.tagName) && el.type !== 'hidden') {
      const labelled = el.labels?.length || el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.title
      if (!labelled) out.unlabelled.push(name(el))
    }
    const r = el.getBoundingClientRect()
    // SC 2.5.8 inline exception: links within a sentence.
    if (getComputedStyle(el).display === 'inline' && el.closest('p,li p,td')) continue
    if (r.width >= 24 && r.height >= 24) continue
    // Spacing exception: a 24px circle on the target centre must not reach another target.
    const cx = r.left + r.width / 2,
      cy = r.top + r.height / 2
    const near = targets.some((o) => {
      if (o === el || o.contains(el) || el.contains(o)) return false
      const b = o.getBoundingClientRect()
      const dx = Math.max(b.left - cx, 0, cx - b.right),
        dy = Math.max(b.top - cy, 0, cy - b.bottom)
      return Math.hypot(dx, dy) < 12
    })
    if (near) out.small.push(name(el) + ' ' + Math.round(r.width) + 'x' + Math.round(r.height))
  }
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
  const done = new Set()
  while (walker.nextNode()) {
    const el = walker.currentNode.parentElement
    if (!walker.currentNode.textContent.trim() || done.has(el) || !shown(el)) continue
    done.add(el)
    out.checked++
    const s = getComputedStyle(el)
    if (s.clip === 'rect(0px, 0px, 0px, 0px)' || +s.opacity === 0) continue
    let fg = rgba(s.color),
      bg = null,
      image = false
    const stack = []
    for (let n = el; n; n = n.parentElement) {
      const ns = getComputedStyle(n)
      if (ns.backgroundImage !== 'none') image = true
      const c = rgba(ns.backgroundColor)
      if (c[3] > 0) {
        stack.push(c)
        if (c[3] >= 1) break
      }
      // Text laid over a photograph or film in the same container.
      if (n !== el && [...n.children].some((k) => k !== el && !k.contains(el) && k.matches('picture,img,video,.motion,.heroStill,.plate') && (() => {
        const a = k.getBoundingClientRect(), b = el.getBoundingClientRect()
        return a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom
      })()))
        image = true
    }
    if (image) {
      out.imageText++
      continue
    }
    bg = [255, 255, 255, 1]
    for (const c of stack.reverse()) bg = over(c, bg)
    fg = over(fg, bg)
    const [l1, l2] = [lum(fg), lum(bg)].sort((a, b) => b - a)
    const ratio = (l1 + 0.05) / (l2 + 0.05)
    const size = parseFloat(s.fontSize),
      large = size >= 24 || (size >= 18.66 && +s.fontWeight >= 700)
    if (ratio < (large ? 3 : 4.5)) out.contrast.push(name(el) + ' ' + ratio.toFixed(2) + ':1 ' + size + 'px')
  }
  out.contrast = [...new Set(out.contrast)]
  return out
}

async function unnamed(page) {
  const cdp = await page.context().newCDPSession(page)
  const { nodes } = await cdp.send('Accessibility.getFullAXTree')
  const roles = ['button', 'link', 'textbox', 'combobox', 'checkbox', 'radio', 'menuitem', 'tab', 'switch', 'slider', 'searchbox', 'spinbutton', 'dialog']
  const bad = []
  for (const n of nodes) {
    if (n.ignored || !roles.includes(n.role?.value) || (n.name?.value || '').trim()) continue
    let html = ''
    if (n.backendDOMNodeId) {
      const { object } = await cdp.send('DOM.resolveNode', { backendNodeId: n.backendDOMNodeId })
      const r = await cdp.send('Runtime.callFunctionOn', { objectId: object.objectId, functionDeclaration: 'function(){return this.outerHTML.slice(0,120)}', returnByValue: true })
      html = r.result.value
    }
    bad.push(n.role.value + ' ' + html)
  }
  await cdp.detach()
  return bad
}

// Tab through the page: every stop needs a visible change and must not sit under the sticky header.
async function keyboard(page, label, stops = 45) {
  const seen = []
  for (let i = 0; i < stops; i++) {
    await page.keyboard.press('Tab')
    const stop = await page.evaluate(() => {
      const el = document.activeElement
      if (!el || el === document.body) return null
      window.__stops = window.__stops || []
      const s = getComputedStyle(el)
      const style = [s.outlineStyle, s.outlineWidth, s.outlineColor, s.boxShadow, s.textDecorationLine, s.backgroundColor, s.color, s.borderColor].join('|')
      window.__stops.push([el, style])
      const r = el.getBoundingClientRect()
      const x = Math.min(Math.max(r.left + r.width / 2, 1), innerWidth - 1),
        y = Math.min(Math.max(r.top + r.height / 2, 1), innerHeight - 1)
      const hit = document.elementFromPoint(x, y)
      const obscured = !(hit && (el.contains(hit) || hit.contains(el)))
      return { el: (el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim().replace(/\s+/g, ' ')).slice(0, 40), obscured: obscured && r.bottom > 0 && r.top < innerHeight, offscreen: r.bottom <= 0 || r.top >= innerHeight }
    })
    if (!stop) break
    seen.push(stop)
  }
  // Compare each stop's focused style with its unfocused style.
  const silent = await page.evaluate(() => {
    document.activeElement?.blur()
    return (window.__stops || []).filter(([el, focused]) => {
      const s = getComputedStyle(el)
      return [s.outlineStyle, s.outlineWidth, s.outlineColor, s.boxShadow, s.textDecorationLine, s.backgroundColor, s.color, s.borderColor].join('|') === focused
    }).map(([el]) => (el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim()).slice(0, 40))
  })
  const entry = { label, stops: seen.length, first: seen.slice(0, 6).map((s) => s.el), obscured: seen.filter((s) => s.obscured).map((s) => s.el), offscreen: seen.filter((s) => s.offscreen).map((s) => s.el), noIndicator: [...new Set(silent)] }
  report.keyboard.push(entry)
  return entry
}

async function capture(page, name) {
  await page.screenshot({ path: dest + '/' + name + '.png' })
}

try {
  const piece = await (async () => {
    const { page, context } = await open(390, '/shop')
    const href = await page.locator('a[href^="/products/bolero-set"]').first().getAttribute('href')
    await context.close()
    return href
  })()
  const pages = ['/', '/shop', piece, '/collections', '/collections/line-of-sight', '/care/delivery', '/care/terms', '/order']
  // 1. Static audit of every public page at every width.
  for (const width of widths)
    for (const path of pages) {
      const { page, context } = await open(width, path)
      await page.evaluate(async () => {
        for (let y = 0; y < document.body.scrollHeight; y += innerHeight) {
          scrollTo(0, y)
          await new Promise((r) => setTimeout(r, 40))
        }
        scrollTo(0, 0)
      })
      const result = await page.evaluate(audit)
      result.unnamed = await unnamed(page)
      result.overflow = (await page.evaluate(() => document.documentElement.scrollWidth)) - width
      result.text = /ai[- ]assisted|ai[- ]generated|generated imagery/i.test(await page.evaluate(() => document.body.innerText))
      report.audits.push({ width, path, ...result })
      await context.close()
    }
  // 2. Keyboard order, focus visibility and focus-not-obscured on the home page and a product page.
  for (const width of [390, 1440])
    for (const path of ['/', piece]) {
      const { page, context } = await open(width, path)
      await keyboard(page, width + ' ' + path)
      await context.close()
    }
  // 3. Drawer by keyboard: focus moves in, stays in, chart is the last frame, table shares its source, Escape restores.
  for (const width of [390, 1440]) {
    const { page, context } = await open(width, '/')
    const card = page.locator('#pieces .card').first()
    await card.focus()
    await page.keyboard.press('Enter')
    await page.locator('dialog[open] .info').waitFor()
    const entry = { width }
    entry.focusIn = await page.evaluate(() => document.querySelector('dialog[open]').contains(document.activeElement))
    let inside = true
    for (let i = 0; i < 18; i++) {
      await page.keyboard.press('Tab')
      // Native modal: focus may leave to browser chrome (body), never to page content behind.
      inside &&= await page.evaluate(() => document.activeElement === document.body || document.querySelector('dialog[open]').contains(document.activeElement))
    }
    entry.trapped = inside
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
    entry.disabled = await page.locator('dialog[open] button[data-sku][disabled]').allInnerTexts()
    entry.addDisabled = await page.locator('dialog[open] [data-add]').isDisabled()
    await page.keyboard.press('Escape')
    await page.locator('dialog').waitFor({ state: 'hidden' })
    entry.restored = await card.evaluate((el) => el === document.activeElement)
    entry.url = new URL(page.url()).pathname
    report.drawer.push(entry)
    await context.close()
  }
  // 4. Footer: complete logo, link type and targets, against the approved study at the same width.
  for (const width of widths) {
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
      const a = text.getBoundingClientRect(), b = link.getBoundingClientRect()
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
  for (const width of [390, 1440]) {
    const { page, context } = await open(width, '/')
    await page.locator('#material').scrollIntoViewIfNeeded()
    await page.getByRole('button', { name: 'The silhouette' }).click()
    const frame = page.locator('img[data-pic="202"]')
    await frame.evaluate((img) => {
      img.loading = 'eager'
      return img.decode()
    })
    await page.waitForTimeout(900)
    report.silhouette = report.silhouette || []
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
  // 5. Film: poster first, discreet control, denied autoplay, explicit reduced motion and Save-Data, then withdrawal.
  const film = {}
  for (const mode of ['deny', 'reduce', 'save', 'normal']) {
    const { page, context, requests } = await open(390, '/', { mode })
    await page.waitForTimeout(1500)
    const state = await page.evaluate(() => {
      const v = document.querySelector('#film'),
        play = document.querySelector('#play'),
        hero = document.querySelector('.hero')
      return { poster: hero.classList.contains('posterOnly'), src: !!v?.currentSrc, paused: v?.paused, time: v?.currentTime || 0, control: play && !play.hidden ? play.getAttribute('aria-label') : null, note: document.querySelector('#filmNote')?.textContent || '' }
    })
    state.videoRequests = requests.filter((p) => p.startsWith('/clips/')).length
    if (mode === 'normal') {
      await page.waitForFunction(() => document.querySelector('#film').currentTime > 1)
      await capture(page, '390-film-playing')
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
    } else await capture(page, '390-film-' + mode)
    film[mode] = state
    await context.close()
  }
  const { page: before, context: c1 } = await open(390, '/')
  const clip = await before.evaluate(() => document.querySelector('#film').dataset.film480)
  await c1.close()
  const fetchClip = async (range) => {
    const { page, context } = await open(390, '/care/help')
    const status = await page.evaluate(async ([clip, range]) => (await fetch(clip, range ? { headers: { Range: range } } : {})).status, [clip, range])
    await context.close()
    return status
  }
  film.approved = { direct: await fetchClip(), range: await fetchClip('bytes=0-99') }
  const withdraw = spawnSync('docker', ['exec', container, 'sh', '/app/local-only/p5b.sh', 'php', 'tests/film.php', '--withdraw'], { encoding: 'utf8' })
  assert.equal(withdraw.status, 0, withdraw.stderr)
  const { page: after, context: c2, requests } = await open(390, '/', { mode: 'normal' })
  await after.waitForTimeout(1500)
  film.withdrawn = {
    markup: await after.evaluate(() => document.documentElement.outerHTML.includes('/clips/')),
    poster: await after.evaluate(() => [...document.querySelectorAll('.hero img')].some((i) => i.complete && i.naturalWidth > 0)),
    videoRequests: requests.filter((p) => p.startsWith('/clips/')).length,
  }
  await capture(after, '390-film-withdrawn')
  await c2.close()
  film.withdrawn.direct = await fetchClip()
  film.withdrawn.range = await fetchClip('bytes=0-99')
  report.faults = report.faults.filter((f) => !(f.startsWith(clip + ' 404') || /^\/care\/help Failed to load resource: the server responded with a status of 404/.test(f)))
  report.film = film

  // Assertions: hard requirements only. Lists of advisory findings stay in the report.
  for (const a of report.audits) {
    assert.equal(a.overflow, 0, a.width + ' ' + a.path + ' overflow')
    assert.equal(a.text, false, a.path + ' AI caption')
    assert.equal(a.lang, 'en')
  }
  for (const d of report.drawer) {
    assert.ok(d.focusIn && d.trapped && d.lastIsChart && d.sameSource && d.restored, JSON.stringify(d))
    assert.equal(d.url, '/')
  }
  for (const f of report.footer) {
    assert.ok(f.actual.logo?.complete && f.actual.logo.inside, JSON.stringify(f))
    const c = f.actual.credits
    assert.ok(c && c.float === 'none' && c.sameLine && c.gap < 30, f.width + ' credits ' + JSON.stringify(c))
  }
  for (const s of report.silhouette) {
    assert.deepEqual(s.natural, [768, 1024])
    assert.equal(s.digest, '4caff8d83a46e2fa2e359d60721d8385bc2d308fc76227dfeec516180e8072f1')
    assert.ok(s.alt)
  }
  assert.equal(film.deny.videoRequests >= 0 && film.deny.poster, true)
  assert.equal(film.reduce.videoRequests, 0)
  assert.equal(film.save.videoRequests, 0)
  assert.ok(film.normal.videoRequests > 0 && film.normal.pausedByKey && film.normal.pausedOffscreen)
  assert.deepEqual([film.approved.direct, film.approved.range], [200, 206])
  assert.deepEqual([film.withdrawn.markup, film.withdrawn.videoRequests, film.withdrawn.direct, film.withdrawn.range], [false, 0, 404, 404])
  assert.ok(film.withdrawn.poster)
  assert.deepEqual(report.faults, [])
  console.log('experience checks passed')
} finally {
  writeFileSync(dest + '/report.json', JSON.stringify(report, null, 2))
  await browser.close()
}
