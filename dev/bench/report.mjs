// P5B B2 benchmark report (docs/p5b-performance.md section 4). Reads the raw results of one measured
// run and one lab run and prints the tables, applying the declared rules (1.3, 1.4) mechanically:
// "met" at or under the budget, "met with headroom" at or under 70 % of it, any error fails the run.
//   node dev/bench/report.mjs <run> <lab run>
import { readFileSync, existsSync, statSync } from 'node:fs'
import assert from 'node:assert/strict'

const [run, labRun] = process.argv.slice(2)
assert.ok(run && labRun, 'report.mjs <run> <lab run>')
const dir = 'local-only/p5b-b2/perf/' + run
const read = (path) => JSON.parse(readFileSync(path, 'utf8'))
const result = (step) => (existsSync(dir + '/' + step + '.result.json') ? read(dir + '/' + step + '.result.json') : null)
const lab = read('local-only/p5b-b2/perf/' + labRun + '/lab.json')

const verdict = (value, budget, errors = 0) =>
  errors > 0 ? 'not counted: ' + errors + ' errors' : value === null || value === undefined ? 'no reading' : value <= 0.7 * budget ? 'met with headroom' : value <= budget ? 'met, without headroom' : 'not met'
const ms = (v) => (v === null || v === undefined ? '—' : v.toFixed(1))
const out = []
const table = (head, rows) => {
  out.push('| ' + head.join(' | ') + ' |', '|' + head.map(() => '---').join('|') + '|')
  for (const r of rows) out.push('| ' + r.join(' | ') + ' |')
  out.push('')
}

// Server timings under load.
const loads = []
for (const [step, names] of [['browse', ['W10', 'W25', 'W50']], ['steady', ['steady']], ['burst', ['burst']], ['overlap', ['overlap']], ['clip', ['clip']]]) {
  const r = result(step)
  if (!r) continue
  for (const n of names) loads.push([n, step === 'overlap' ? r.overlap : step === 'clip' ? r.clip : r[n]])
}
out.push('### Server timing under load (TTFB, ms)', '')
table(['Workload', 'Users', 'Requests (measured)', 'Errors', 'Dynamic p50', 'Dynamic p95', 'Dynamic max', 'Dynamic p95 vs 600 ms', 'Cacheable p95', 'Cacheable p95 vs 300 ms'],
  loads.map(([n, s]) => [n, s.users, s.requests - s.warmupRequests, s.dynamic.errors + s.cacheable.errors, ms(s.dynamic.p50), ms(s.dynamic.p95), ms(s.dynamic.max), verdict(s.dynamic.p95, 600, s.dynamic.errors), ms(s.cacheable.p95), verdict(s.cacheable.p95, 300, s.cacheable.errors)]))

const cold = result('cold')
if (cold) {
  out.push('### Cold and warm (TTFB, ms, five restarts)', '')
  const kinds = cold.cold[0].filter((x) => x.round === 'first').map((x) => x.kind)
  table(['Kind', 'First after restart (5 readings)', 'Second request (5 readings)'],
    kinds.map((k) => [k, cold.cold.map((seq) => ms(seq.find((x) => x.round === 'first' && x.kind === k).ttfb)).join(', '), cold.cold.map((seq) => ms(seq.find((x) => x.round === 'second' && x.kind === k).ttfb)).join(', ')]))
}

// Checkout writes.
const races = result('races')
const nearest = (values, q) => {
  const v = [...values].sort((a, b) => a - b)
  return v.length ? v[Math.min(v.length - 1, Math.ceil(q * v.length) - 1)] : null
}
if (races) {
  out.push('### Checkout writes (ms)', '')
  const overlap = result('overlap')
  const rows = [['Placement, race stage 1 (1–5 at once)', races.placeMs], ['Confirmation, race stage 2 (1–5 at once)', races.confirmMs]]
  table(['Write', 'Count', 'p50', 'p95', 'max', 'p95 vs 1.5 s'], [
    ...rows.map(([n, v]) => [n, v.length, ms(nearest(v, 0.5)), ms(nearest(v, 0.95)), ms(Math.max(...v)), verdict(nearest(v, 0.95), 1500)]),
    ...(overlap ? [['Placement during overlap (every 30 s)', overlap.overlap.checkout.count, ms(overlap.overlap.checkout.p50), ms(overlap.overlap.checkout.p95), ms(overlap.overlap.checkout.max), verdict(overlap.overlap.checkout.p95, 1500, overlap.overlap.checkout.errors)]] : []),
  ])
  const byBuyers = {}
  for (const r of races.rounds) (byBuyers[r.buyers] ??= []).push(r.ok)
  out.push('Race rounds: ' + Object.entries(byBuyers).map(([b, v]) => b + ' buyers ' + v.filter(Boolean).length + '/' + v.length + ' passed').join(', ') + '.', '')
}

// Lab readings.
out.push('### Lab readings (home page, five loads per profile, budget on the maximum)', '')
const s = lab.summary
table(['Profile', 'LCP median', 'LCP max', 'LCP vs 2.5 s', 'CLS max', 'CLS vs 0.1', 'Interaction max', 'Interaction vs 200 ms', 'Errors'],
  Object.keys(lab.profiles).map((p) => [p, ms(s[p].lcp.median), ms(s[p].lcp.max), verdict(s[p].lcp.max, 2500, s[p].errors), s[p].cls.max.toFixed(4), verdict(s[p].cls.max, 0.1, s[p].errors), ms(s[p].interaction.max), verdict(s[p].interaction.max, 200, s[p].errors), s[p].errors]))
out.push('### Transfer (bytes; 1 KB = 1,000 bytes)', '')
// The 480 cut as prepared (authorised local-only asset, never committed), read from its manifest.
const cut = read('application/storage/app/edition/manifest.json').assets['480']
const film = statSync('application/storage/app/edition/' + cut).size
table(['Item', 'Raw', 'gzip-6', 'Brotli-5', 'Brotli-11', 'Budget', 'Verdict (gzip-6 / Brotli-5)'], [
  ...Object.keys(lab.profiles).map((p) => {
    const t = lab.loads.filter((l) => l.profile === p).map((l) => l.transfer)
    const max = (k) => Math.max(...t.map((x) => x[k]))
    return ['Initial transfer, ' + p, max('raw'), max('gzip6'), max('br5'), max('br11'), '600 KB', verdict(max('gzip6'), 600000) + ' / ' + verdict(max('br5'), 600000)]
  }),
  ['Public JavaScript (' + s.publicJs.files + ' files)', s.publicJs.raw, s.publicJs.gzip6, s.publicJs.br5, s.publicJs.br11, '150 KB', verdict(s.publicJs.gzip6, 150000) + ' / ' + verdict(s.publicJs.br5, 150000)],
  ['Mobile film cut (480, prepared real asset ' + cut.slice(0, 12) + '…)', film, '—', '—', '—', '1.5 MB', verdict(film, 1500000)],
])
const filmLoads = lab.loads.map((l) => l.transfer.film)
out.push('Film bytes fetched during the lab loads, counted separately from initial transfer: ' + [...new Set(filmLoads)].join(', ') + '.', '')
console.log(out.join('\n'))
