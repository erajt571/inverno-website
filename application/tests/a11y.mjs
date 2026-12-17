// Shared WCAG 2.2 AA browser checks for the P5B experience and owner task harnesses.
// Automated checks support, not establish, conformance. Findings are enforced by enforce();
// anything that needs judgement is returned with its disposition instead of being dropped.
import assert from 'node:assert/strict'

// Runs in the page. Marks text over imagery with data-a11y-image for overlays().
export function audit() {
  // Painted: not hidden, transparent or inert, and a non-empty box after clipping by every
  // ancestor that clips its overflow (gallery frames, scroll strips, collapsed panels).
  const shown = (el) => {
    if (el.closest('[hidden],dialog:not([open]),[inert]') || !el.checkVisibility({ opacityProperty: true, visibilityProperty: true, contentVisibilityAuto: true })) return false
    let { left, top, right, bottom } = el.getBoundingClientRect()
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      const s = getComputedStyle(p)
      if (s.overflowX === 'visible' && s.overflowY === 'visible' && s.clipPath === 'none') continue
      const c = p.getBoundingClientRect()
      left = Math.max(left, c.left)
      top = Math.max(top, c.top)
      right = Math.min(right, c.right)
      bottom = Math.min(bottom, c.bottom)
      if (right - left < 1 || bottom - top < 1) return false
    }
    return right - left >= 1 && bottom - top >= 1
  }
  const name = (el) =>
    el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/)[0] : '') +
    ' "' + (el.getAttribute('aria-label') || el.textContent || el.value || '').trim().replace(/\s+/g, ' ').slice(0, 28) + '"'
  const rgba = (c) => (c.match(/[\d.]+/g) || []).map(Number).concat([1]).slice(0, 4)
  const lum = ([r, g, b]) => {
    const f = (v) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
  }
  const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3])).concat([1])
  const out = { lang: document.documentElement.lang, main: document.querySelectorAll('main,[role="main"]').length, h1: 0, skipped: [], noalt: [], ids: [], small: [], userAgentSized: [], inlineExempt: [], contrast: [], imageText: [], checked: 0, outline: [], unlabelled: [] }
  for (const img of document.images) if (!img.hasAttribute('alt') && shown(img)) out.noalt.push(img.currentSrc.split('/').slice(-2).join('/'))
  const hs = [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')].filter(shown)
  out.outline = hs.map((h) => h.tagName + ' ' + h.textContent.trim().replace(/\s+/g, ' ').slice(0, 24))
  out.h1 = hs.filter((h) => h.tagName === 'H1').length
  let last = 0
  for (const h of hs) {
    const n = +h.tagName[1]
    if (n > (last || 1) + 1) out.skipped.push(h.tagName + ' after ' + (last ? 'H' + last : 'start') + ': ' + h.textContent.trim().slice(0, 30))
    last = n
  }
  const seen = {}
  for (const el of document.querySelectorAll('[id]')) seen[el.id] = (seen[el.id] || 0) + 1
  out.ids = Object.keys(seen).filter((k) => seen[k] > 1)
  const targets = [...document.querySelectorAll('a[href],button,input,select,textarea,summary,[tabindex]')].filter(
    (el) => shown(el) && el.tabIndex >= 0 && !el.disabled && !el.closest('[aria-hidden="true"]') && el.type !== 'hidden',
  )
  for (const el of targets)
    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(el.tagName) && !(el.labels?.length || el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.title)) out.unlabelled.push(name(el))
  // SC 2.5.8. Undersized: either side under 24px. A 24px circle centred on an undersized target
  // must not intersect another target, nor the circle of another undersized target.
  const box = (el) => {
    const r = el.getBoundingClientRect()
    return { el, r, cx: r.left + r.width / 2, cy: r.top + r.height / 2 }
  }
  const all = targets.map(box)
  // Inline exception: an inline target inside a sentence, i.e. with other text in the same
  // block. A lone inline link (a list of links, a link alone in a cell) is checked like any other.
  const inline = (el) => {
    const host = getComputedStyle(el).display === 'inline' && el.closest('p,li,td,dd,figcaption,label')
    return !!host && host.textContent.replace(el.textContent, '').trim().length > 0
  }
  const small = all.filter((t) => t.r.width < 24 || t.r.height < 24)
  for (const t of small) if (inline(t.el)) out.inlineExempt.push(name(t.el))
  const undersized = small.filter((t) => !inline(t.el))
  for (const t of undersized) {
    const s = getComputedStyle(t.el)
    // User-agent exception: a native control at the browser's own size, not resized by the author
    // (inline style or stylesheet). Chromium draws an unstyled checkbox or radio at 13x13.
    if (['checkbox', 'radio'].includes(t.el.type) && s.appearance !== 'none' && Math.round(t.r.width) === 13 && Math.round(t.r.height) === 13) {
      out.userAgentSized.push(name(t.el))
      continue
    }
    const clash = all.find((o) => {
      if (o.el === t.el || o.el.contains(t.el) || t.el.contains(o.el)) return false
      const dx = Math.max(o.r.left - t.cx, 0, t.cx - o.r.right),
        dy = Math.max(o.r.top - t.cy, 0, t.cy - o.r.bottom)
      if (Math.hypot(dx, dy) < 12) return true
      return undersized.includes(o) && Math.hypot(o.cx - t.cx, o.cy - t.cy) < 24
    })
    if (clash) out.small.push(name(t.el) + ' ' + Math.round(t.r.width) + 'x' + Math.round(t.r.height) + ' near ' + name(clash.el))
  }
  // Media boxes anywhere in the document: text overlapping one is image-backed.
  const media = [...document.querySelectorAll('img,video,picture,canvas,*')].filter((el) => {
    if (!shown(el)) return false
    if (['IMG', 'VIDEO', 'CANVAS'].includes(el.tagName)) return true
    // Any background image (url, image-set or gradient): its pixels decide in overlays().
    return getComputedStyle(el).backgroundImage !== 'none'
  }).map((el) => el.getBoundingClientRect())
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
  const done = new Set()
  let n = 0
  while (walker.nextNode()) {
    const el = walker.currentNode.parentElement
    if (!walker.currentNode.textContent.trim() || done.has(el) || !shown(el)) continue
    done.add(el)
    const s = getComputedStyle(el)
    if (s.clip === 'rect(0px, 0px, 0px, 0px)' || +s.opacity === 0 || el.closest('svg')) continue
    out.checked++
    const b = el.getBoundingClientRect()
    const area = b.width * b.height
    const imaged = media.some((m) => {
      const w = Math.min(m.right, b.right) - Math.max(m.left, b.left),
        h = Math.min(m.bottom, b.bottom) - Math.max(m.top, b.top)
      return w > 0 && h > 0 && w * h >= area * 0.25
    })
    if (imaged) {
      el.dataset.a11yImage = String(n++)
      out.imageText.push(name(el))
      continue
    }
    const stack = []
    for (let p = el; p; p = p.parentElement) {
      const c = rgba(getComputedStyle(p).backgroundColor)
      if (c[3] > 0) {
        stack.push(c)
        if (c[3] >= 1) break
      }
    }
    let bg = [255, 255, 255, 1]
    for (const c of stack.reverse()) bg = over(c, bg)
    const fg = over(rgba(s.color), bg)
    const [l1, l2] = [lum(fg), lum(bg)].sort((x, y) => y - x)
    const ratio = (l1 + 0.05) / (l2 + 0.05)
    const size = parseFloat(s.fontSize),
      large = size >= 24 || (size >= 18.66 && +s.fontWeight >= 700)
    if (ratio < (large ? 3 : 4.5)) out.contrast.push(name(el) + ' ' + ratio.toFixed(2) + ':1 ' + size + 'px')
  }
  out.contrast = [...new Set(out.contrast)]
  return out
}

// Accessible names from the browser's accessibility tree.
export async function unnamed(page) {
  const cdp = await page.context().newCDPSession(page)
  const { nodes } = await cdp.send('Accessibility.getFullAXTree')
  const roles = ['button', 'link', 'textbox', 'combobox', 'checkbox', 'radio', 'menuitem', 'tab', 'switch', 'slider', 'searchbox', 'spinbutton', 'dialog', 'listbox']
  const bad = []
  for (const n of nodes) {
    if (n.ignored || !roles.includes(n.role?.value) || (n.name?.value || '').trim()) continue
    let html = ''
    if (n.backendDOMNodeId) {
      const { object } = await cdp.send('DOM.resolveNode', { backendNodeId: n.backendDOMNodeId })
      html = (await cdp.send('Runtime.callFunctionOn', { objectId: object.objectId, functionDeclaration: 'function(){return this.outerHTML.slice(0,120)}', returnByValue: true })).result.value
    }
    bad.push(n.role.value + ' ' + html)
  }
  await cdp.detach()
  return bad
}

// Contrast of image-backed text against the rendered pixels behind it. Every image-backed
// text is hidden while each box is captured, so the backdrop is the real image, overlay and
// gradient, never the fallback background colour. Hiding the glyphs alone would leave their
// text-shadow, decoration and stroke painted into the backdrop (a dark shadow behind light text
// would inflate the ratio), so those are suppressed too and recorded per sample. Reports the
// minimum, 5th-percentile and median ratio over every pixel of the box, each expected sample
// either captured or listed as skipped with its reason, and samples whose minimum is below the
// requirement. Limits: the box is the element's rectangle, not its glyph outlines; stacking
// above the text is captured as backdrop; a film shows one frame; percentiles are heuristics.
export async function overlays(page) {
  const ids = await page.$$eval('[data-a11y-image]', (els) => els.map((e) => e.dataset.a11yImage))
  const out = [],
    skipped = []
  for (const id of ids) {
    const el = page.locator('[data-a11y-image="' + id + '"]')
    await el.scrollIntoViewIfNeeded()
    // Decode every image in view first, so a lazy image never leaves its fallback colour behind.
    const pending = await page.evaluate(async () => {
      const inView = [...document.images].filter((i) => {
        const r = i.getBoundingClientRect()
        return r.width > 0 && r.bottom > 0 && r.top < innerHeight && r.right > 0 && r.left < innerWidth
      })
      await Promise.all(inView.map((i) => ((i.loading = 'eager'), i.decode().catch(() => {}))))
      return inView.filter((i) => !(i.complete && i.naturalWidth > 0)).length
    })
    await page.waitForTimeout(150)
    const info = await el.evaluate((e) => {
      const s = getComputedStyle(e),
        r = e.getBoundingClientRect()
      return { color: s.color, size: parseFloat(s.fontSize), weight: +s.fontWeight, text: e.textContent.trim().replace(/\s+/g, ' ').slice(0, 40), shadow: s.textShadow !== 'none', decoration: s.textDecorationLine !== 'none', clip: { x: Math.max(r.left, 0), y: Math.max(r.top, 0), width: Math.min(r.width, innerWidth - Math.max(r.left, 0)), height: Math.min(r.height, innerHeight - Math.max(r.top, 0)) } }
    })
    if (info.clip.width < 2 || info.clip.height < 2) {
      skipped.push({ text: info.text, reason: 'clipped to ' + Math.round(info.clip.width) + 'x' + Math.round(info.clip.height) + ' in the viewport' })
      continue
    }
    const hidden = ['color', '-webkit-text-fill-color', 'text-shadow', 'text-decoration-color', '-webkit-text-stroke-color']
    await page.evaluate((hidden) => {
      for (const e of document.querySelectorAll('[data-a11y-image], [data-a11y-image] *'))
        for (const p of hidden) e.style.setProperty(p, p === 'text-shadow' ? 'none' : 'transparent', 'important')
    }, hidden)
    const png = (await page.screenshot({ clip: info.clip })).toString('base64')
    await page.evaluate((hidden) => {
      for (const e of document.querySelectorAll('[data-a11y-image], [data-a11y-image] *')) for (const p of hidden) e.style.removeProperty(p)
    }, hidden)
    const stats = await page.evaluate(async ([png, color]) => {
      // Decoded from bytes: the page's CSP rightly refuses data: fetches.
      const bitmap = await createImageBitmap(new Blob([Uint8Array.from(atob(png), (c) => c.charCodeAt(0))], { type: 'image/png' }))
      const canvas = new OffscreenCanvas(bitmap.width, bitmap.height)
      const ctx = canvas.getContext('2d')
      ctx.drawImage(bitmap, 0, 0)
      const data = ctx.getImageData(0, 0, bitmap.width, bitmap.height).data
      const f = (v) => ((v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
      const lum = (r, g, b) => 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
      const [r, g, b, a = 1] = (color.match(/[\d.]+/g) || []).map(Number)
      const ratios = []
      for (let i = 0; i < data.length; i += 4) {
        const fg = lum(r * a + data[i] * (1 - a), g * a + data[i + 1] * (1 - a), b * a + data[i + 2] * (1 - a)),
          bg = lum(data[i], data[i + 1], data[i + 2])
        ratios.push((Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05))
      }
      ratios.sort((x, y) => x - y)
      const at = (q) => +ratios[Math.floor(q * (ratios.length - 1))].toFixed(2)
      return { min: at(0), p05: at(0.05), median: at(0.5) }
    }, [png, info.color])
    const large = info.size >= 24 || (info.size >= 18.66 && info.weight >= 700)
    const required = large ? 3 : 4.5
    out.push({ text: info.text, size: info.size, required, pending, shadow: info.shadow, decoration: info.decoration, ...stats, minBelow: stats.min < required })
  }
  return { expected: ids.length, samples: out, skipped, belowMin: out.filter((o) => o.minBelow).map((o) => o.text + ' min ' + o.min + ':1 (needs ' + o.required + ')') }
}

// Tab from the top until focus leaves the document or wraps, so completion is explicit.
// Every stop must show a focus change and must not sit under sticky content (SC 2.4.7, 2.4.11).
export async function traverse(page, { limit = 800, region = 'footer, .ending' } = {}) {
  await page.evaluate(() => {
    window.__visited = new Set()
    window.__styles = []
  })
  const stops = []
  let completed = false
  for (let i = 0; i < limit && !completed; i++) {
    await page.keyboard.press('Tab')
    const stop = await page.evaluate(() => {
      const el = document.activeElement
      if (!el || el === document.body || el === document.documentElement) return 'left'
      if (window.__visited.has(el)) return 'wrapped'
      window.__visited.add(el)
      const read = (s) => [s.outlineStyle, s.outlineWidth, s.outlineColor, s.boxShadow, s.textDecorationLine, s.backgroundColor, s.color, s.borderColor].join('|')
      window.__styles.push([el, read(getComputedStyle(el))])
      const r = el.getBoundingClientRect()
      const x = Math.min(Math.max(r.left + r.width / 2, 1), innerWidth - 1),
        y = Math.min(Math.max(r.top + r.height / 2, 1), innerHeight - 1)
      const hit = document.elementFromPoint(x, y)
      return { el: (el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim().replace(/\s+/g, ' ')).slice(0, 40), obscured: !(hit && (el.contains(hit) || hit.contains(el))) && r.bottom > 0 && r.top < innerHeight, offscreen: r.bottom <= 0 || r.top >= innerHeight }
    })
    if (typeof stop === 'string') completed = stop
    else stops.push(stop)
  }
  const after = await page.evaluate((region) => {
    document.activeElement?.blur()
    const read = (s) => [s.outlineStyle, s.outlineWidth, s.outlineColor, s.boxShadow, s.textDecorationLine, s.backgroundColor, s.color, s.borderColor].join('|')
    const silent = window.__styles.filter(([el, focused]) => read(getComputedStyle(el)) === focused).map(([el]) => (el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim()).slice(0, 40))
    const visible = (el) => el.getBoundingClientRect().width > 0 && getComputedStyle(el).visibility !== 'hidden' && el.tabIndex >= 0 && !el.disabled
    const area = [...document.querySelectorAll(region)].flatMap((r) => [...r.querySelectorAll('a[href],button,input,select,textarea,summary')]).filter(visible)
    return { silent: [...new Set(silent)], region: area.length, missed: area.filter((el) => !window.__visited.has(el)).map((el) => (el.tagName + ' ' + el.textContent.trim()).slice(0, 40)) }
  }, region)
  return { stops: stops.length, completed, first: stops.slice(0, 6).map((s) => s.el), last: stops.at(-1)?.el, obscured: stops.filter((s) => s.obscured).map((s) => s.el), offscreen: stops.filter((s) => s.offscreen).map((s) => s.el), noIndicator: after.silent, region: after.region, missed: after.missed }
}

// Hard requirements. Headings: no skipped level and at most one h1; a page that starts at h2
// is recorded (h1 === 0) as an advisory disposition, not a failure (WCAG requires neither).
export function enforce(label, a) {
  assert.equal(a.lang, 'en', label + ' lang')
  assert.equal(a.main, 1, label + ' main landmark')
  assert.ok(a.h1 <= 1, label + ' more than one h1')
  assert.deepEqual(a.skipped, [], label + ' skipped heading level')
  assert.deepEqual(a.noalt, [], label + ' missing alt')
  assert.deepEqual(a.ids, [], label + ' duplicate ids')
  assert.deepEqual(a.unlabelled, [], label + ' unlabelled fields')
  assert.deepEqual(a.unnamed, [], label + ' unnamed controls')
  assert.deepEqual(a.small, [], label + ' target spacing')
  assert.deepEqual(a.contrast, [], label + ' contrast')
  const o = a.overlays
  assert.equal(o.expected, a.imageText.length, label + ' image-backed text marked vs sampled')
  assert.equal(o.samples.length + o.skipped.length, o.expected, label + ' image-backed samples unaccounted for')
  assert.ok(o.skipped.every((s) => s.reason.startsWith('clipped')), label + ' skipped samples ' + JSON.stringify(o.skipped))
  for (const s of o.samples) assert.ok(s.pending === 0 && s.p05 >= s.required, label + ' image-backed text ' + JSON.stringify(s))
  assert.equal(a.overflow, 0, label + ' horizontal overflow')
}

export function enforceKeys(label, k) {
  assert.ok(k.completed, label + ' traversal did not complete')
  assert.deepEqual(k.missed, [], label + ' footer stops not reached')
  assert.deepEqual(k.noIndicator, [], label + ' focus not visible')
  assert.deepEqual(k.obscured, [], label + ' focus obscured')
  assert.deepEqual(k.offscreen, [], label + ' focus left outside the viewport')
  assert.ok(k.stops > 0, label + ' no keyboard stops')
}

// One call for a rendered page: DOM audit, AX names, overflow and image-backed text.
export async function inspect(page, width) {
  const result = await page.evaluate(audit)
  result.unnamed = await unnamed(page)
  result.overflow = Math.max(0, (await page.evaluate(() => document.documentElement.scrollWidth)) - width)
  result.overlays = await overlays(page)
  return result
}
