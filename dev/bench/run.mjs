// P5B B2 benchmark driver (docs/p5b-performance.md). Runs on the host from the repository root, after
// dev/bench/prepare.sh. Sequences the workloads, restarts the server for cold readings, runs the race
// stages and the invariant checks, and keeps every log under local-only/p5b-b2/perf/<BENCH_RUN>/.
//   node dev/bench/run.mjs <step> [...]
// Steps: serve, cold, browse (W10 W25 W50), steady, burst, races, overlap, controls.
// BENCH_SCALE (0, 1] shortens durations and race rounds for a smoke run; only 1 is a measurement.
import { spawnSync, spawn } from 'node:child_process'
import { mkdirSync, writeFileSync, appendFileSync, readFileSync } from 'node:fs'
import { request } from 'node:http'
import assert from 'node:assert/strict'
import { provenance, settle } from '../../application/tests/provenance.mjs'

const run = process.env.BENCH_RUN || 'adhoc'
assert.match(run, /^[\w.-]+$/)
const scale = Number(process.env.BENCH_SCALE || 1)
assert.ok(scale > 0 && scale <= 1)
const dir = 'local-only/p5b-b2/perf/' + run
mkdirSync(dir, { recursive: true })
const compose = ['compose', '-f', 'dev/bench/bench.yaml']
const log = (line) => (appendFileSync(dir + '/driver.log', line + '\n'), console.log(line))
const docker = (args, opts = {}) => spawnSync('docker', args, { encoding: 'utf8', maxBuffer: 1 << 28, env: { ...process.env, MSYS_NO_PATHCONV: '1' }, ...opts })
const app = (...args) => docker([...compose, 'exec', '-T', 'app', ...args])
const load = (...args) => docker([...compose, 'exec', '-T', '-e', 'BENCH_RUN=' + run, '-e', 'BENCH_SCALE=' + scale, 'load', 'node', '/bench/load.mjs', ...args])
const json = (r, label) => {
  assert.equal(r.status, 0, label + ' exited ' + r.status + ': ' + r.stderr + r.stdout.slice(-2000))
  return JSON.parse(r.stdout.trim().split('\n').at(-1))
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

// Guard: the stack must be the bench project, publishing its app port on loopback only.
const id = docker([...compose, 'ps', '-q', 'app']).stdout.trim()
assert.ok(id, 'bench app container is not running')
assert.equal(docker(['inspect', '-f', '{{index .Config.Labels "com.docker.compose.project"}}', id]).stdout.trim(), 'inverno-bench')
assert.match(docker(['port', id, '8080']).stdout, /^127\.0\.0\.1:18148$/m, 'bench port must be published on loopback only')
const health = () =>
  new Promise((done) => {
    const call = request({ hostname: '127.0.0.1', port: 18148, path: '/health', headers: { host: 'shop.inverno.test' }, timeout: 5000 }, (res) => (res.resume(), done(res.statusCode)))
    call.on('error', () => done(0))
    call.on('timeout', () => (call.destroy(), done(0)))
    call.end()
  })

async function serve() {
  app('sh', '-c', 'kill $(grep -la "0.0.0.0:8080.tests/route[r].php" /proc/[0-9]*/cmdline | cut -d/ -f3) 2>/dev/null; true')
  for (let i = 0; i < 50 && (await health()) === 200; i++) await sleep(100)
  docker([...compose, 'exec', '-d', 'app', 'php', '-S', '0.0.0.0:8080', 'tests/router.php'])
  for (let i = 0; i < 100 && (await health()) !== 200; i++) await sleep(100)
  assert.equal(await health(), 200, 'bench server did not start')
}

const invariants = (label, extra = []) => {
  const r = app('php', '/bench/invariants.php', 'all', ...extra)
  const out = JSON.parse(r.stdout.trim().split('\n').at(-1))
  log('INVARIANTS ' + label + ' exit ' + r.status + ' ' + JSON.stringify(out))
  return { status: r.status, ...out }
}
const browse = (name, ...args) => {
  const r = load(name, ...args)
  writeFileSync(dir + '/' + name + '.log', r.stdout + r.stderr)
  assert.equal(r.status, 0, name + ' generator exited ' + r.status + ': ' + r.stderr.slice(-2000))
  return JSON.parse(r.stdout.split('\n').find((l) => l.startsWith('SUMMARY ')).slice(8))
}

const record = provenance('bench')
record.run = run
record.scale = scale
record.steps = []
let failure = null
try {
  for (const step of process.argv.slice(2)) {
    log('STEP ' + step + ' ' + new Date().toISOString())
    const result = { step }
    if (step === 'serve') await serve()
    else if (step === 'cold') {
      result.cold = []
      for (let i = 0; i < 5; i++) {
        await serve()
        const r = load('cold')
        assert.equal(r.status, 0, r.stderr)
        result.cold.push(JSON.parse(r.stdout.split('\n').find((l) => l.startsWith('COLD ')).slice(5)))
      }
    } else if (step === 'browse') for (const w of ['W10', 'W25', 'W50']) result[w] = browse(w)
    else if (step === 'steady' || step === 'burst') result[step] = browse(step)
    else if (step === 'races') {
      const rounds = Math.max(1, Math.round(10 * scale))
      result.rounds = []
      for (let buyers = 1; buyers <= 5; buyers++)
        for (let round = 0; round < rounds; round++) {
          const units = buyers === 1 ? 1 : buyers - 1
          const made = app('php', '/bench/race.php', 'sku', String(units))
          assert.equal(made.status, 0, made.stderr)
          const sku = Number(made.stdout.trim())
          const before = json(app('php', '/bench/invariants.php', 'sku', String(sku)), 'sku before')
          const place = load('place', String(sku), String(buyers))
          assert.equal(place.status, 0, place.stderr)
          const placed = JSON.parse(place.stdout.split('\n').find((l) => l.startsWith('PLACE ')).slice(6))
          const staged = json(app('php', '/bench/invariants.php', 'sku', String(sku)), 'sku after placement')
          const refs = json(app('php', '/bench/race.php', 'orders', String(sku)), 'orders')
          const confirmed = json(app('php', '/bench/race.php', 'confirm', ...refs), 'confirm')
          const after = json(app('php', '/bench/invariants.php', 'sku', String(sku)), 'sku after confirmation')
          app('php', '/bench/race.php', 'retire', String(sku))
          const ok = {
            placedAll: placed.every((b) => b.checkout === 200 && b.csrf && b.quote === 200 && b.place === 204),
            replayedOnce: placed.every((b) => b.replay === 204) && refs.length === buyers,
            stage1Unchanged: staged.physical === before.physical && staged.reserved === 0 && staged.stockEvents === before.stockEvents && staged.orders.pending === buyers,
            confirmedUnits: confirmed.filter((c) => c.status === 'confirmed').length === units,
            refusedRest: confirmed.filter((c) => c.status === 'refused').length === buyers - units && !confirmed.some((c) => c.status === 'error'),
            stage2Reserved: after.reserved === units && after.reservations === units && after.available === before.physical - units && (after.orders.confirmed || 0) === units && (after.orders.pending || 0) === buyers - units,
          }
          const row = { buyers, round, units, sku, ok: Object.values(ok).every(Boolean), checks: ok, placed, confirmed, before, staged, after }
          appendFileSync(dir + '/races.jsonl', JSON.stringify(row) + '\n')
          result.rounds.push({ buyers, round, ok: row.ok, checks: ok })
          log('RACE ' + buyers + '/' + round + ' ' + (row.ok ? 'ok' : 'FAILED ' + JSON.stringify(ok)))
        }
      const rows = readFileSync(dir + '/races.jsonl', 'utf8').trim().split('\n').map((l) => JSON.parse(l))
      result.placeMs = rows.flatMap((r) => r.placed.map((b) => b.placeMs))
      result.confirmMs = rows.flatMap((r) => r.confirmed.map((c) => c.ms))
      assert.ok(result.rounds.every((r) => r.ok), 'a race round failed its checks')
    } else if (step === 'overlap') {
      const made = app('php', '/bench/race.php', 'sku', '10')
      assert.equal(made.status, 0, made.stderr)
      const sku = made.stdout.trim()
      const child = spawn('docker', [...compose, 'exec', '-T', '-e', 'BENCH_RUN=' + run, '-e', 'BENCH_SCALE=' + scale, 'load', 'node', '/bench/load.mjs', 'overlap', sku], { env: { ...process.env, MSYS_NO_PATHCONV: '1' } })
      let out = ''
      child.stdout.on('data', (c) => (out += c))
      child.stderr.on('data', (c) => (out += c))
      const closed = new Promise((r) => child.on('close', r))
      await sleep(Math.round(120000 * scale))
      const t0 = Date.now()
      const backup = app('php', 'artisan', 'ops:backup')
      result.backup = { status: backup.status, ms: Date.now() - t0, output: backup.stdout.trim().split('\n').slice(-3) }
      const t1 = Date.now()
      const film = app('php', 'artisan', 'catalogue:film')
      result.film = { status: film.status, ms: Date.now() - t1, output: film.stdout.trim().split('\n').slice(-3) }
      const status = await closed
      writeFileSync(dir + '/overlap.log', out)
      assert.equal(status, 0, 'overlap generator exited ' + status)
      result.overlap = JSON.parse(out.split('\n').find((l) => l.startsWith('SUMMARY ')).slice(8))
      const verify = app('sh', '-c', 'APP_CONFIG_CACHE=/tmp/bench-uncached-config.php BACKUP_SECRET_KEY="$(cat /app/storage/bench-offline.key)" php artisan ops:restore "$(ls -d /app/storage/bench-backups/*/ | grep -v partial | tail -1)" --verify-only')
      result.verify = { status: verify.status, output: verify.stdout.trim().split('\n').slice(-3) }
      app('php', '/bench/race.php', 'retire', sku)
    } else if (step === 'controls') {
      // The checker must fail on each perturbed reading, and pass on the real one.
      result.controls = []
      for (const p of ['negative-available', 'over-reserved', 'pending-reservation', 'missing-revision', 'empty-revision', 'confirmed-unreserved', 'history-writable']) {
        const r = invariants('perturb ' + p, ['--perturb=' + p])
        result.controls.push({ perturb: p, status: r.status, failures: r.failures, ok: r.status === 1 && r.failures.length > 0 })
      }
      assert.ok(result.controls.every((c) => c.ok), 'an invariant negative control passed')
    } else throw new Error('unknown step ' + step)
    if (!['serve', 'controls'].includes(step)) {
      result.invariants = invariants('after ' + step)
      assert.equal(result.invariants.status, 0, 'invariants failed after ' + step)
    }
    writeFileSync(dir + '/' + step + '.result.json', JSON.stringify(result, null, 2))
    record.steps.push({ step, ok: true })
  }
} catch (e) {
  failure = e
  process.exitCode = 1
  log('FAILED ' + e.message)
} finally {
  settle(record, failure)
  writeFileSync(dir + '/provenance-' + Date.now() + '.json', JSON.stringify(record, null, 2))
}
