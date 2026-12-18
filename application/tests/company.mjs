// The browser is scrolling the real page. Capture frames at deterministic
// scroll positions to avoid coupling playback cadence to screenshot latency.
import assert from 'node:assert/strict'
import { mkdirSync, writeFileSync } from 'node:fs'
import { createHash } from 'node:crypto'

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
// P6 CR-04: scroll-linked values ease toward the scroll position; wait until they stop.
const motionState = () =>
  [...document.querySelectorAll('#company .companyFrames a, #diamond')]
    .map((el) => el.style.getPropertyValue('--enter') + el.style.getPropertyValue('--progress'))
    .join()
async function position(page, y) {
  await page.evaluate((y) => window.scrollTo(0, y), Math.round(y))
  await settle(page)
  let last = await page.evaluate(motionState)
  for (let same = 0, i = 0; i < 60 && same < 2; i++) {
    await page.waitForTimeout(50)
    const now = await page.evaluate(motionState)
    same = now === last ? same + 1 : 0
    last = now
  }
}
async function prepare(page, staticPage = false) {
  const section = page.locator('#company')
  await section.evaluate((n) =>
    window.scrollTo(
      0,
      n.offsetTop - document.querySelector('.header').offsetHeight,
    ),
  )
  if (staticPage) {
    assert.ok(
      await section.evaluate((el) =>
        [...el.querySelectorAll('img')].every(
          (i) => i.complete && i.naturalWidth,
        ),
      ),
    )
  } else
    await section.evaluate((el) =>
      Promise.all(
        [...el.querySelectorAll('img')].map((img) => {
          img.loading = 'eager'
          return img.decode()
        }),
      ),
    )
  if (!staticPage) await settle(page)
  return section.evaluate((el) => {
    const points = [...el.querySelectorAll('a')].map((a) => {
      const box = a.querySelector('picture').getBoundingClientRect()
      return {
        top: box.top + scrollY,
        height: box.height,
        href: a.href,
        width: box.width,
        src: a.querySelector('img').currentSrc.split('/').at(-1),
      }
    })
    return {
      start: scrollY,
      points,
      end: document.querySelector('#pieces').offsetTop,
      header: document.querySelector('.header').offsetHeight,
    }
  })
}

export async function companyCheck(page, dest, width, mode = 'actual') {
  const nojs = mode === 'nojs'
  const { start, points, end, header } = await prepare(page, nojs)
  const move = (y) =>
    nojs
      ? page.evaluate((y) => window.scrollTo(0, y), Math.round(y))
      : position(page, y)
  const height = page.viewportSize().height
  const mobile = width <= 720
  const prefix = dest + '/' + width + '-' + mode
  assert.equal(points.length, 3)
  assert.equal(
    await page.evaluate(() => document.documentElement.scrollWidth),
    width,
  )
  const capture = async (label) =>
    page.screenshot({ path: prefix + '-' + label + '.png' })
  await capture('entry')
  console.log(
    'studio edit',
    mode,
    width,
    points.map((p) => p.src),
    end - start,
  )
  if (!mobile) {
    const boxes = await page
      .locator('#company img')
      .evaluateAll((images) => images.map((img) => [img.width, img.height]))
    if (width === 1440)
      assert.deepEqual(boxes, [
        [551, 562],
        [424, 461],
        [305, 302],
      ])
    if (width === 768)
      assert.deepEqual(boxes, [
        [294, 300],
        [226, 255],
        [163, 180],
      ])
  }
  for (const [i, shot] of points.entries()) {
    const ref = [73, 323, 125][i]
    assert.ok(shot.href.endsWith('?frame=' + ref))
    const link = page.locator('#company .study-' + ref)
    if (mobile) {
      assert.ok(shot.width >= width * (width > height ? 0.5 : 0.82))
      await move(shot.top - Math.max(header + 8, (height - shot.height) / 2))
      await capture('frame-' + ref)
    }
    if (mode !== 'actual') {
      assert.equal(
        await link.evaluate((a) => a.style.getPropertyValue('--enter')),
        '',
      )
      continue
    }
    if (![320, 390, 430, 375, 667, 1440].includes(width)) continue
    const prev = await page.evaluate(() => scrollY)
    if (mobile) {
      // A locator click can auto-centre an oversized image before the click.
      // Tap a visible point without moving the page, as a shopper would.
      const box = await link.locator('picture').boundingBox()
      assert.ok(box)
      await page.touchscreen.tap(
        box.x + box.width / 2,
        (Math.max(header, box.y) + Math.min(height, box.y + box.height)) / 2,
      )
    } else {
      // P6 CR-03: desktop frames may start lowered past the screen edge; click a visible point
      // without moving the page (a locator click would scroll first).
      const box = await link.locator('img').boundingBox()
      assert.ok(box)
      await page.mouse.click(box.x + box.width / 2, (Math.max(header, box.y) + Math.min(height, box.y + box.height)) / 2)
    }
    await page.locator('dialog[open] .imagePlate img.gallery').waitFor()
    assert.equal(page.url(), shot.href)
    assert.equal(
      await page
        .locator('dialog .imagePlate img.gallery')
        .getAttribute('data-pic'),
      String(ref),
    )
    if (i === 1) {
      await page
        .locator('dialog img:visible')
        .evaluateAll((els) => Promise.all(els.map((img) => img.decode())))
      await capture('bolero-drawer')
    }
    await page.goBack()
    await page.locator('dialog').waitFor({ state: 'hidden' })
    await settle(page)
    assert.ok(await link.evaluate((a) => a === document.activeElement))
    assert.ok(Math.abs(prev - (await page.evaluate(() => scrollY))) < 3)
  }
  if (mobile) {
    await move(end - height * 0.46)
    if (!nojs)
      await page
        .locator('#pieces .card img')
        .first()
        .evaluate((img) => img.decode())
    await capture('handoff')
    if (mode === 'actual') {
      const y = points[1].top - height * 0.58
      const pose = () =>
        page
          .locator('.study-323 picture')
          .evaluate((n) => getComputedStyle(n).transform)
      await position(page, y)
      const before = await pose()
      await position(page, y + 120)
      assert.notEqual(await pose(), before)
      await position(page, y)
      assert.equal(await pose(), before)
      await position(page, end - header)
      await page.locator('#pieces .card').first().click()
      await page.locator('dialog[open] .info').waitFor()
      await page.goBack()
      await page.locator('dialog').waitFor({ state: 'hidden' })
      await settle(page)
    }
  }
  if (mode === 'nojs') {
    await page.locator('.study-323').click()
    await page.waitForURL(points[1].href)
    assert.ok(await page.locator('.productSpread').count())
    await page.goBack()
  }
}

export async function recordCompany(page, dest) {
  const { start, points, end } = await prepare(page)
  const folder = dest + '/film'
  mkdirSync(folder, { recursive: true })
  for (const y of [start, points[1].top, points[2].top, end]) {
    await position(page, y)
    await page.evaluate(() =>
      Promise.all(
        [...document.images]
          .filter(
            (i) =>
              i.getBoundingClientRect().top < innerHeight &&
              i.getBoundingClientRect().bottom > 0,
          )
          .map((i) => i.decode()),
      ),
    )
  }
  const { height } = page.viewportSize()
  const cdp = await page.context().newCDPSession(page)
  const keys = [
    [0, start - 142],
    [2.4, start],
    [3.6, start + 15],
    [7.1, points[1].top - height * 0.18],
    [8.45, points[1].top - height * 0.155],
    [11.75, points[2].top - height * 0.18],
    [13.1, points[2].top - height * 0.155],
    [16.4, end - 98],
    [18, end - 78],
  ]
  let hash = createHash('sha256')
  for (let index = 0; index < 540; index++) {
    const t = index / 30
    const i = keys.findIndex(([time]) => time > t)
    const [a, y] = keys[i - 1],
      [b, z] = keys[i],
      u = (t - a) / (b - a)
    await position(page, y + (z - y) * u * u * (3 - 2 * u))
    const { data } = await cdp.send('Page.captureScreenshot', {
      format: 'jpeg',
      quality: 94,
      fromSurface: true,
    })
    const bytes = Buffer.from(data, 'base64')
    writeFileSync(folder + '/' + String(index).padStart(4, '0') + '.jpg', bytes)
    hash.update(bytes)
  }
  console.log('540 captured frames', hash.digest('hex'))
}
