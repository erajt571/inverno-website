import { companyCheck, recordCompany } from './company.mjs'
import { chromium } from 'playwright-core'
import { request } from 'node:http'
import { mkdirSync, writeFileSync } from 'node:fs'
import { gzipSync } from 'node:zlib'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'
import assert from 'node:assert/strict'

const dest = resolve('local-only/visual')
mkdirSync(dest, { recursive: true })
const site = 'https://shop.inverno.test'
// Set when the isolated fixture published an opening with a rights-approved film.
const film = process.env.VISUAL_FILM === '1'
const memo = new Map()
const browser = await chromium.launch({
  channel: process.env.BROWSER_CHANNEL || 'msedge',
})
const metrics = [],
  faults = []
const sizes = [
  [390, 844],
  [1440, 900],
  [320, 640],
  [375, 568],
  [667, 375],
  [430, 932],
  [768, 1024],
  [844, 390],
]
function local(url, range) {
  const key = url.pathname + url.search + (range || '')
  if (!memo.has(key))
    memo.set(
      key,
      new Promise((resolve, reject) => {
        const call = request(
          {
            hostname: '127.0.0.1',
            port: Number(process.env.VISUAL_PORT || 18128),
            path: url.pathname + url.search,
            headers: { host: url.hostname, ...(range ? { range } : {}) },
          },
          (res) => {
            const data = []
            res.on('data', (part) => data.push(part))
            res.on('end', () => {
              const body = Buffer.concat(data),
                headers = res.headers
              delete headers.connection
              delete headers['transfer-encoding']
              resolve({ status: res.statusCode, headers, body })
            })
          },
        )
        call.on('error', reject)
        call.end()
      }),
    )
  return memo.get(key)
}
async function pageFor(width, height, mode = 'normal') {
  const page = await browser.newPage({
    deviceScaleFactor: mode === 'film' ? 2 : 1,
    viewport: { width, height },
    hasTouch: width < 900,
    javaScriptEnabled: mode !== 'nojs',
    reducedMotion: mode === 'reduce' ? 'reduce' : 'no-preference',
  })
  page.setDefaultTimeout(45000)
  const responses = []
  page.on('pageerror', (err) => faults.push(err.message))
  page.on('console', (msg) => {
    if (msg.type() === 'error') faults.push(msg.text().slice(0, 160))
  })
  await page.route('**/*', async (route) => {
    const r = route.request(),
      url = new URL(r.url())
    if (url.origin !== site) return route.abort()
    const result = await local(url, r.headers().range)
    responses.push([
      url.pathname,
      result.body.length,
      /script|document|stylesheet/.test(r.resourceType())
        ? gzipSync(result.body).length
        : result.body.length,
      result.status,
    ])
    if (result.status >= 400) faults.push(url.pathname + ' ' + result.status)
    await route.fulfill(result)
  })
  await page.addInitScript((mode) => {
    if (mode === 'deny' || mode === 'film')
      HTMLMediaElement.prototype.play = () =>
        Promise.reject(new DOMException('Blocked', 'NotAllowedError'))
    if (mode === 'save')
      Object.defineProperty(navigator, 'connection', {
        value: { saveData: true, addEventListener() {} },
      })
    window.lab = { lcp: null, cls: 0 }
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) window.lab.lcp = e.startTime
    }).observe({ type: 'largest-contentful-paint', buffered: true })
    new PerformanceObserver((list) => {
      for (const e of list.getEntries())
        if (!e.hadRecentInput) window.lab.cls += e.value
    }).observe({ type: 'layout-shift', buffered: true })
  }, mode)
  await page.goto(site, { waitUntil: 'load' })
  if (mode !== 'nojs') await page.evaluate(() => document.fonts.ready)
  await page.waitForTimeout(650)
  return { page, responses }
}
async function shot(page, name) {
  await page.screenshot({
    path: dest + '/' + name + '.jpg',
    quality: 90,
    animations: 'disabled',
  })
}
async function record(page, prefix, width) {
  await shot(page, prefix + '-open')
  const ids = [
    '#diamond',
    '#material',
    '#street',
    '#company',
    '#pieces',
    '.ending',
  ]
  for (const id of ids) {
    const target = page.locator(id)
    await target.evaluate(
      (node, id) =>
        window.scrollTo(
          0,
          node.offsetTop -
            (id === '.ending'
              ? 0
              : document.querySelector('.header').offsetHeight),
        ),
      id,
    )
    await page.waitForTimeout(250)
    await target.evaluate(async (el) =>
      Promise.all(
        [...el.querySelectorAll('img')].map((img) => {
          img.loading = 'eager'
          return img.decode()
        }),
      ),
    )
    if (id === '.ending')
      await page.evaluate(() => scrollTo(0, document.body.scrollHeight))
    await shot(page, prefix + '-' + id.slice(1))
  }
  await page.screenshot({
    path: dest + '/' + prefix + '-full.jpg',
    quality: 87,
    fullPage: true,
  })
  console.log(
    prefix,
    await page.evaluate(() => [
      document.documentElement.scrollWidth,
      document.body.scrollHeight,
      document.querySelectorAll('.card').length,
    ]),
  )
}
try {
  console.log('Chromium', browser.version())
  if (process.argv.includes('--record')) {
    const { page } = await pageFor(390, 844, 'film')
    await recordCompany(page, dest)
    await page.close()
  }
  if (!process.argv.includes('--record')) {
    for (const [width, height] of sizes) {
      const reference = await browser.newPage({
        hasTouch: width < 900,
        viewport: { width, height },
        reducedMotion: 'no-preference',
      })
      await reference.addInitScript(() => {
        HTMLMediaElement.prototype.play = () =>
          Promise.reject(new DOMException('Blocked', 'NotAllowedError'))
      })
      await reference.goto(
        pathToFileURL(
          resolve(
            'local-only/reference/Inverno-' +
              (width === 1440
                ? 'Line-of-Sight-Edition-II'
                : 'Edition-II-Mobile') +
              '.html',
          ),
        ).href,
      )
      await reference.evaluate(async () => {
        await document.fonts.ready
        document.querySelector('video').pause()
      })
      await reference.waitForTimeout(400)
      await record(reference, width + '-reference', width)
      await reference.close()
      const { page, responses } = await pageFor(width, height, 'deny')
      const lab = await page.evaluate(() => window.lab)
      const initial = responses.filter((r) => !r[0].endsWith('.mp4'))
      const entry = {
        width,
        height,
        lab,
        initialBytes: initial.reduce((t, r) => t + r[2], 0),
        requests: initial.length,
      }
      console.log(entry)
      metrics.push(entry)
      writeFileSync(
        dest + '/' + width + '-initial.json',
        JSON.stringify(initial, null, 2),
      )
      assert.equal(await page.locator('.cards .card').count(), 12)
      assert.equal(await page.locator('.posterOnly').count(), 1)
      // Without a rights-approved published film the opening is poster-only (P4 film rights).
      if (film)
        assert.equal(
          await page.locator('#play').getAttribute('aria-label'),
          'Play opening film',
        )
      else assert.equal(await page.locator('video, #play').count(), 0)
      assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth),
        width,
      )
      await record(page, width + '-actual', width)
      await companyCheck(page, dest, width)
      if (width === 390 || width === 1440) {
        await page.locator('#diamond .crochet').scrollIntoViewIfNeeded()
        await page.locator('[data-crochet="204"]').click()
        await page.locator('.crochet').click()
        await page.locator('dialog[open] .info').waitFor()
        await page.locator('[data-shade="Ivory"]').click()
        await page.locator('[data-option="Ivory"][data-size="S"]').click()
        await page.locator('[aria-label="Measurement chart"]').click()
        await page.locator('#chartPlate').waitFor()
        await page.locator('#chartPlate').scrollIntoViewIfNeeded()
        await page
          .locator('#drawer img:visible')
          .evaluateAll((images) =>
            Promise.all(images.map((img) => img.decode())),
          )
        await shot(page, width + '-chart')
        await page.keyboard.press('ArrowLeft')
        await page.locator('#chartPlate').waitFor({ state: 'hidden' })
        await page.goBack()
        await page.locator('dialog').waitFor({ state: 'hidden' })
        await page.waitForTimeout(100)
        assert.ok(
          await page
            .locator('.crochet')
            .evaluate((el) => el === document.activeElement),
        )
        await page.locator('[data-whole="0"]').click()
        assert.equal(await page.locator('.material.whole').count(), 0)
        await page.locator('button[data-look="79"]').click()
        assert.match(
          await page.locator('#sopen').getAttribute('href'),
          /frame=79/,
        )
        await page.locator('#nextStreet').click()
        assert.match(
          await page.locator('#sopen').getAttribute('href'),
          /frame=117/,
        )
      }
      await page.close()
    }
    for (const mode of ['save', 'reduce', 'nojs', 'normal']) {
      const { page, responses } = await pageFor(390, 844, mode)
      if (mode === 'normal' && !film) {
        assert.equal(responses.filter((r) => r[0].endsWith('.mp4')).length, 0)
        assert.ok(
          await page
            .locator('.motion img')
            .evaluate((el) => el.naturalWidth > 0),
        )
      } else if (mode === 'normal') {
        await page.waitForFunction(
          () =>
            !document.querySelector('video').paused &&
            document.querySelector('video').currentTime > 1.7,
        )
        await shot(page, 'motion')
        await page.locator('#play').click()
        assert.equal(
          await page.locator('video').evaluate((v) => v.paused),
          true,
        )
        await page.locator('#play').click()
        await page.locator('#pieces').scrollIntoViewIfNeeded()
        await page.waitForTimeout(300)
        assert.equal(
          await page.locator('video').evaluate((v) => v.paused),
          true,
        )
      } else {
        assert.equal(responses.filter((r) => r[0].endsWith('.mp4')).length, 0)
        assert.ok(
          await page
            .locator('.motion img')
            .evaluate((el) => el.naturalWidth > 0),
        )
        await companyCheck(page, dest, 390, mode)
        if (mode === 'nojs') {
          await page.locator('.card').first().click()
          assert.ok((await page.locator('table').count()) >= 1)
        }
      }
      console.log(mode, 'passed')
      await page.close()
    }
  }
  assert.deepEqual(faults, [])
} finally {
  writeFileSync(
    dest +
      (process.argv.includes('--record') ? '/recording.json' : '/results.json'),
    JSON.stringify({ metrics, faults }, null, 2),
  )
  console.log(faults.slice(0, 6))
  await browser.close()
}
