// P5B B2 lab readings (docs/p5b-performance.md 1.2a): lab LCP, CLS, an interaction-latency proxy,
// initial transfer and public JavaScript, against the bench server only. Host side, from the
// repository root, after dev/bench/prepare.sh and `node dev/bench/run.mjs serve`:
//   node dev/bench/lab.mjs
// Output: local-only/p5b-b2/perf/<BENCH_RUN>/lab.json.
import { chromium } from '../../application/node_modules/playwright-core/index.mjs'
import { spawnSync } from 'node:child_process'
import { request } from 'node:http'
import { mkdirSync, writeFileSync } from 'node:fs'
import { gzipSync, brotliCompressSync, constants } from 'node:zlib'
import assert from 'node:assert/strict'
import { provenance, settle } from '../../application/tests/provenance.mjs'

const run = process.env.BENCH_RUN || 'adhoc'
assert.match(run, /^[\w.-]+$/)
const dir = 'local-only/p5b-b2/perf/' + run
mkdirSync(dir, { recursive: true })
const PORT = 18148
const site = 'https://shop.inverno.test'
const docker = (args) => spawnSync('docker', args, { encoding: 'utf8', env: { ...process.env, MSYS_NO_PATHCONV: '1' } })
const id = docker(['compose', '-f', 'dev/bench/bench.yaml', 'ps', '-q', 'app']).stdout.trim()
assert.ok(id, 'bench app container is not running')
assert.equal(docker(['inspect', '-f', '{{index .Config.Labels "com.docker.compose.project"}}', id]).stdout.trim(), 'inverno-bench')
assert.match(docker(['port', id, '8080']).stdout, /^127\.0\.0\.1:18148$/m, 'bench port only')

// Straight to the bench server: no response cache, so every load transfers what a new visitor would.
const fetchLocal = (method, url, headers, body) =>
  new Promise((done, fail) => {
    const h = { ...headers, host: url.hostname }
    delete h['accept-encoding']
    const call = request({ hostname: '127.0.0.1', port: PORT, path: url.pathname + url.search, method, headers: h }, (res) => {
      const chunks = []
      res.on('data', (c) => chunks.push(c))
      res.on('end', () => {
        const out = { ...res.headers }
        delete out.connection
        delete out['transfer-encoding']
        if (out['set-cookie']) out['set-cookie'] = out['set-cookie'].join('\n')
        done({ status: res.statusCode, headers: out, body: Buffer.concat(chunks) })
      })
    })
    call.on('error', fail)
    call.end(body || undefined)
  })
const textual = (type = '') => /text\/|javascript|json|svg|xml/.test(type)
const sizes = (body, type) =>
  textual(type)
    ? { raw: body.length, gzip6: gzipSync(body, { level: 6 }).length, br5: brotliCompressSync(body, { params: { [constants.BROTLI_PARAM_QUALITY]: 5 } }).length, br11: brotliCompressSync(body, { params: { [constants.BROTLI_PARAM_QUALITY]: 11 } }).length }
    : { raw: body.length, gzip6: body.length, br5: body.length, br11: body.length }

const PROFILES = {
  mobile: { viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true, cpu: 4 },
  desktop: { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1, isMobile: false, hasTouch: false, cpu: 1 },
  'desktop-2x': { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2, isMobile: false, hasTouch: false, cpu: 1 },
}
const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge' })

async function load(profile, path, interact) {
  const { cpu, ...options } = PROFILES[profile]
  const context = await browser.newContext(options)
  const page = await context.newPage()
  const responses = []
  const errors = []
  let pending = 0
  let last = Date.now()
  page.on('pageerror', (e) => errors.push(e.message))
  await context.addInitScript(() => {
    window.__lcp = null
    window.__cls = 0
    window.__events = []
    new PerformanceObserver((l) => l.getEntries().forEach((e) => (window.__lcp = e.startTime))).observe({ type: 'largest-contentful-paint', buffered: true })
    new PerformanceObserver((l) => l.getEntries().forEach((e) => (!e.hadRecentInput ? (window.__cls += e.value) : 0))).observe({ type: 'layout-shift', buffered: true })
    new PerformanceObserver((l) => l.getEntries().forEach((e) => window.__events.push({ name: e.name, duration: e.duration }))).observe({ type: 'event', durationThreshold: 16, buffered: true })
  })
  await context.route('**/*', async (route) => {
    const r = route.request()
    const url = new URL(r.url())
    if (url.origin !== site) return route.abort()
    pending++
    try {
      const res = await fetchLocal(r.method(), url, await r.allHeaders(), r.postDataBuffer())
      responses.push({ path: url.pathname, type: res.headers['content-type'] || '', status: res.status, film: url.pathname.startsWith('/clips/'), ...sizes(res.body, res.headers['content-type']) })
      await route.fulfill(res)
    } finally {
      pending--
      last = Date.now()
    }
  })
  const cdp = await context.newCDPSession(page)
  await cdp.send('Emulation.setCPUThrottlingRate', { rate: cpu })
  await page.goto(site + path, { waitUntil: 'load' })
  // Network idle: no request in flight for 500 ms (at most 10 s).
  for (const until = Date.now() + 10000; Date.now() < until && (pending > 0 || Date.now() - last < 500); ) await page.waitForTimeout(50)
  const initial = responses.length
  const reading = { profile, path, lcp: null, cls: null, interaction: null, errors }
  if (interact) {
    const card = page.locator('#pieces .card').first()
    await card.scrollIntoViewIfNeeded()
    await page.evaluate(() => (window.__events = []))
    if (options.hasTouch) await card.tap()
    else await card.click()
    await page.locator('dialog[open] .info').waitFor()
    await page.keyboard.press('Escape')
    await page.locator('dialog').waitFor({ state: 'hidden' })
    await page.waitForTimeout(300)
    const events = await page.evaluate(() => window.__events)
    reading.interaction = { events, max: events.length ? Math.max(...events.map((e) => e.duration)) : null }
  }
  // LCP is final once the user interacts; read it after the interaction, CLS likewise.
  Object.assign(reading, await page.evaluate(() => ({ lcp: window.__lcp, cls: window.__cls })))
  const counted = responses.slice(0, initial).filter((r) => !r.film)
  const sum = (k) => counted.reduce((n, r) => n + r[k], 0)
  reading.transfer = { requests: counted.length, raw: sum('raw'), gzip6: sum('gzip6'), br5: sum('br5'), br11: sum('br11'), film: responses.filter((r) => r.film).reduce((n, r) => n + r.raw, 0) }
  reading.responses = responses.slice(0, initial)
  reading.scripts = responses.filter((r) => /javascript/.test(r.type))
  await context.close()
  return reading
}

const record = provenance('bench-lab')
record.run = run
const result = { profiles: PROFILES, browser: browser.version(), loads: [], scripts: {}, summary: {} }
let failure = null
try {
  for (const profile of Object.keys(PROFILES)) {
    await load(profile, '/', false) // discarded: warms the server
    for (let i = 0; i < 5; i++) {
      const r = await load(profile, '/', true)
      result.loads.push({ i, ...r })
      console.log('LOAD ' + JSON.stringify({ profile, i, lcp: r.lcp, cls: r.cls, inp: r.interaction?.max, transfer: r.transfer, errors: r.errors.length }))
    }
  }
  // Public JavaScript on the storefront pages, each script counted once.
  for (const path of ['/', '/shop', '/collections', '/collections/line-of-sight'])
    for (const s of (await load('desktop', path, false)).scripts) result.scripts[s.path] = s
  const scriptTotal = (k) => Object.values(result.scripts).reduce((n, s) => n + s[k], 0)
  const by = (p) => result.loads.filter((l) => l.profile === p)
  const median = (v) => [...v].sort((a, b) => a - b)[Math.floor(v.length / 2)]
  for (const p of Object.keys(PROFILES)) {
    const l = by(p)
    result.summary[p] = {
      lcp: { median: median(l.map((x) => x.lcp)), max: Math.max(...l.map((x) => x.lcp)) },
      cls: { median: median(l.map((x) => x.cls)), max: Math.max(...l.map((x) => x.cls)) },
      interaction: { median: median(l.map((x) => x.interaction.max)), max: Math.max(...l.map((x) => x.interaction.max)) },
      transfer: { gzip6Max: Math.max(...l.map((x) => x.transfer.gzip6)), br5Max: Math.max(...l.map((x) => x.transfer.br5)), rawMax: Math.max(...l.map((x) => x.transfer.raw)) },
      errors: l.reduce((n, x) => n + x.errors.length, 0),
    }
  }
  result.summary.publicJs = { files: Object.keys(result.scripts).length, raw: scriptTotal('raw'), gzip6: scriptTotal('gzip6'), br5: scriptTotal('br5'), br11: scriptTotal('br11') }
  console.log('SUMMARY ' + JSON.stringify(result.summary))
} catch (e) {
  failure = e
  process.exitCode = 1
  console.error(e)
} finally {
  await browser.close()
  settle(record, failure)
  result.provenance = record
  writeFileSync(dir + '/lab.json', JSON.stringify(result, null, 2))
}
