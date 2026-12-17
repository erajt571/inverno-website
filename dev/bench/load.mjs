// P5B B2 load generator (docs/p5b-performance.md 1.3 and 1.5). Runs only inside the bench `load`
// container, against the bench `app` service only. Closed-loop virtual users, each a distinct
// synthetic customer (its own X-Forwarded-For address from the documentation ranges, its own visit).
//   node /bench/load.mjs <W10|W25|W50|steady|burst|overlap|cold>
//   node /bench/load.mjs place <sku> <buyers>      checkout race stage 1, prints JSON
// Raw timings: /out/<BENCH_RUN>/<workload>.jsonl, summary alongside. BENCH_SCALE shortens every
// duration for a smoke run of the harness; any scale other than 1 is marked as not a measurement.
import http from 'node:http'
import { existsSync, mkdirSync, writeFileSync, appendFileSync } from 'node:fs'
import assert from 'node:assert/strict'

const target = new URL(process.env.BENCH_TARGET || 'http://app:8080')
assert.ok(target.hostname === 'app' && target.port === '8080' && target.protocol === 'http:', 'bench target only')
assert.ok(existsSync('/.dockerenv') && existsSync('/bench/load.mjs') && existsSync('/out'), 'bench generator container only')
const HOST = 'shop.inverno.test'
const ORIGIN = 'https://' + HOST
const scale = Number(process.env.BENCH_SCALE || 1)
assert.ok(scale > 0 && scale <= 1, 'BENCH_SCALE in (0, 1]')
const run = process.env.BENCH_RUN || 'adhoc'
assert.match(run, /^[\w.-]+$/)
const agent = new http.Agent({ keepAlive: true, maxSockets: 256 })
const epoch = performance.now()
const now = () => performance.now() - epoch
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

function call(method, path, { ip, cookie, body, csrf, json = true } = {}) {
  return new Promise((done) => {
    const headers = { host: HOST, 'x-forwarded-for': ip || '192.0.2.250', 'user-agent': 'inverno-bench' }
    if (cookie) headers.cookie = cookie
    if (method !== 'GET') {
      headers.origin = ORIGIN
      if (json) headers['content-type'] = 'application/json'
      if (csrf) headers['x-csrf-token'] = csrf
    }
    const t0 = now()
    let ttfb = null
    const req = http.request({ host: target.hostname, port: target.port, path, method, headers, agent, timeout: 10000 }, (res) => {
      ttfb = now() - t0
      const chunks = []
      res.on('data', (c) => chunks.push(c))
      res.on('end', () => done({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks), t0, ttfb, total: now() - t0 }))
    })
    req.on('timeout', () => req.destroy(new Error('timeout')))
    req.on('error', (e) => done({ status: 0, error: e.message, headers: {}, body: Buffer.alloc(0), t0, ttfb, total: now() - t0 }))
    req.end(body)
  })
}

const ipFor = (i) => ['192.0.2.', '198.51.100.', '203.0.113.'][Math.floor(i / 250) % 3] + ((i % 250) + 1)
const isError = (r) => r.status === 0 || r.status === 429 || r.status >= 500

// Pages and images actually linked from the storefront, so the mix follows the real site.
async function discover() {
  const grab = async (path) => (await call('GET', path)).body.toString()
  const html = (await grab('/')) + (await grab('/shop')) + (await grab('/collections'))
  const unique = (re) => [...new Set([...html.matchAll(re)].map((m) => m[1].replace(/&amp;/g, '&')))]
  const found = {
    home: ['/'],
    shop: ['/shop'],
    product: unique(/href="(?:https:\/\/shop\.inverno\.test)?(\/products\/[^"#]+)"/g),
    collection: unique(/href="(?:https:\/\/shop\.inverno\.test)?(\/collections\/[^"#?]+)"/g),
    care: unique(/href="(?:https:\/\/shop\.inverno\.test)?(\/care\/[^"#?]+)"/g),
    image: unique(/(?:src|srcset)="(?:https:\/\/shop\.inverno\.test)?(\/photos\/[^" ,]+)/g),
  }
  for (const [k, v] of Object.entries(found)) assert.ok(v.length > 0, 'discovered no ' + k + ' links')
  return found
}

const MIX = [['home', 25], ['shop', 20], ['product', 25], ['collection', 15], ['care', 5], ['image', 10]]
const pick = (links) => {
  let r = Math.random() * 100
  for (const [kind, w] of MIX) if ((r -= w) < 0) return [kind, links[kind][Math.floor(Math.random() * links[kind].length)]]
  return ['home', '/']
}
const think = () => sleep(1000 + Math.random() * 2000)

function percentile(sorted, p) {
  return sorted.length ? +sorted[Math.max(0, Math.ceil(p * sorted.length) - 1)].toFixed(1) : null
}
function stats(rows, field = 'ttfb') {
  const v = rows.filter((r) => r[field] !== null).map((r) => r[field]).sort((a, b) => a - b)
  return { count: rows.length, errors: rows.filter(isError).length, min: percentile(v, 0), p50: percentile(v, 0.5), p90: percentile(v, 0.9), p95: percentile(v, 0.95), p99: percentile(v, 0.99), max: v.length ? +v.at(-1).toFixed(1) : null }
}

function output(name) {
  const dir = '/out/' + run
  mkdirSync(dir, { recursive: true })
  const raw = dir + '/' + name + '.jsonl'
  writeFileSync(raw, '')
  return { dir, raw, write: (row) => appendFileSync(raw, JSON.stringify(row) + '\n') }
}

// Closed loop: `active(t)` says how many of the users may work at time t (ms since start).
async function browse(name, users, warmup, duration, active = () => users, extra = null) {
  const links = await discover()
  const out = output(name)
  const rows = []
  const start = now()
  const end = start + warmup + duration
  const worker = async (i) => {
    await sleep(Math.random() * 3000)
    while (now() < end) {
      if (i >= active(now() - start)) {
        await sleep(250)
        continue
      }
      const [kind, path] = pick(links)
      const r = await call('GET', path, { ip: ipFor(i) })
      const row = { vu: i, kind, path, t: +(r.t0 - start).toFixed(1), ttfb: r.ttfb === null ? null : +r.ttfb.toFixed(1), total: +r.total.toFixed(1), status: r.status, bytes: r.body.length, phase: r.t0 - start < warmup ? 'warmup' : 'measured', error: r.error }
      out.write(row)
      rows.push(row)
      await think()
    }
  }
  await Promise.all([...Array(users).keys()].map(worker).concat(extra ? [extra(start, end, out, rows)] : []))
  const measured = rows.filter((r) => r.phase === 'measured')
  const dynamic = measured.filter((r) => r.kind !== 'image' && !r.kind.startsWith('checkout'))
  const summary = {
    workload: name, users, scale, measurement: scale === 1, warmupMs: warmup, durationMs: duration,
    requests: rows.length, warmupRequests: rows.length - measured.length,
    dynamic: stats(dynamic), cacheable: stats(measured.filter((r) => r.kind === 'image')),
    byKind: Object.fromEntries(MIX.map(([k]) => [k, stats(measured.filter((r) => r.kind === k))])),
    checkout: stats(measured.filter((r) => r.kind === 'checkout-place')),
    statuses: measured.reduce((m, r) => ((m[r.status] = (m[r.status] || 0) + 1), m), {}),
    links: Object.fromEntries(Object.entries(links).map(([k, v]) => [k, v.length])),
  }
  writeFileSync(out.dir + '/' + name + '.summary.json', JSON.stringify(summary, null, 2))
  console.log('SUMMARY ' + JSON.stringify(summary))
  return summary
}

// One synthetic buyer: its own visit cookie and CSRF token, a quote, then a placement.
async function buyer(i, sku, barrier) {
  const ip = ipFor(200 + i)
  const page = await call('GET', '/checkout', { ip })
  const cookie = (page.headers['set-cookie'] || []).map((c) => c.split(';')[0]).join('; ')
  const csrf = (page.body.toString().match(/<meta name="csrf-token" content="([^"]+)"/) || [])[1]
  const items = [{ sku, quantity: 1 }]
  const quote = await call('POST', '/checkout/quote', { ip, cookie, csrf, body: JSON.stringify({ items, district: 'Sample', area: 'Example' }) })
  const fingerprint = quote.status === 200 ? JSON.parse(quote.body).fingerprint : null
  const body = JSON.stringify({ items, fingerprint, agreed: true, contact: { name: 'Bench Guest ' + i, phone: '0171100' + String(1000 + i).slice(-4), district: 'Sample', area: 'Example', address: 'House ' + (i + 1) + ', Bench Road', note: '' } })
  if (barrier) await barrier()
  const place = await call('POST', '/checkout', { ip, cookie, csrf, body })
  const replay = await call('POST', '/checkout', { ip, cookie, csrf, body })
  const receipt = await call('GET', '/receipt', { ip, cookie })
  return { buyer: i, checkout: page.status, csrf: !!csrf, quote: quote.status, place: place.status, placeMs: +place.total.toFixed(1), replay: replay.status, replayMs: +replay.total.toFixed(1), receipt: receipt.status }
}

const [mode, ...args] = process.argv.slice(2)
const s = (ms) => Math.round(ms * scale)
if (mode === 'W10' || mode === 'W25' || mode === 'W50') await browse(mode, Number(mode.slice(1)), s(30000), s(300000))
else if (mode === 'steady') await browse('steady', 25, s(30000), s(900000))
else if (mode === 'burst') {
  // 0 to 50 at once for 60 s, then 5 users for 60 s, three times.
  await browse('burst', 50, 0, s(360000), (t) => (Math.floor(t / s(60000)) % 2 === 0 ? 50 : 5))
} else if (mode === 'overlap') {
  // 25 users browsing and two checkouts a minute; the driver runs a backup and a film pass meanwhile.
  const sku = Number(args[0])
  assert.ok(sku > 0, 'overlap needs an in-stock SKU')
  await browse('overlap', 25, s(30000), s(600000), undefined, async (start, end, out, rows) => {
    let i = 0
    while (now() < end) {
      await sleep(s(30000))
      if (now() >= end) break
      const t0 = now()
      const b = await buyer(1000 + i++, sku, null)
      const row = { vu: 'checkout', kind: 'checkout-place', t: +(t0 - start).toFixed(1), ttfb: b.placeMs, total: b.placeMs, status: b.place, phase: t0 - start < s(30000) ? 'warmup' : 'measured', detail: b }
      out.write(row)
      rows.push(row)
    }
  })
} else if (mode === 'cold') {
  // First requests after the driver restarted the server: one of each kind, in order, then again.
  const links = await discover()
  const sequence = []
  for (const round of ['first', 'second'])
    for (const [kind] of MIX) {
      const r = await call('GET', links[kind][0])
      sequence.push({ round, kind, path: links[kind][0], status: r.status, ttfb: +r.ttfb.toFixed(1), total: +r.total.toFixed(1) })
    }
  console.log('COLD ' + JSON.stringify(sequence))
} else if (mode === 'place') {
  const sku = Number(args[0])
  const buyers = Number(args[1])
  assert.ok(sku > 0 && buyers >= 1 && buyers <= 5, 'place <sku> <1-5 buyers>')
  // Everyone quotes first, then all placements leave together.
  let release
  const gate = new Promise((r) => (release = r))
  let ready = 0
  const barrier = () => (++ready === buyers && release(), gate)
  console.log('PLACE ' + JSON.stringify(await Promise.all([...Array(buyers).keys()].map((i) => buyer(i, sku, barrier)))))
} else throw new Error('unknown mode ' + mode)
agent.destroy()
