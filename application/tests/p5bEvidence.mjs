// P5B B2 evidence runner (M-01, M-04): prepares the isolated synthetic storefront fixture with
// strict success output, then runs each browser harness as its own process, keeping its full log,
// command, exit status and provenance. Run from the repository root (Git Bash shown):
//   docker compose -p inverno-b2 run -d --name inverno-b2-dev -p 127.0.0.1:18138:8080 check sleep infinity
//   docker exec -w /app inverno-b2-dev sh -c 'composer install -n && npm ci --ignore-scripts && npm run build'
//   docker cp <private original film> inverno-b2-dev:/tmp/original.mov
//   node application/tests/p5bEvidence.mjs [experience] [tasks-390] [tasks-320] [visual]
// Needs the authorised local-only prepared images (storage/app/prepared), Edition II cuts
// (storage/app/edition) and reference pages (local-only/reference); none of them is committed.
// Synthetic keys only, generated per run and never written to disk. Output: local-only/p5b-b2/.
import { spawn, spawnSync } from 'node:child_process'
import { mkdirSync, writeFileSync, createWriteStream } from 'node:fs'
import { randomBytes } from 'node:crypto'
import { request } from 'node:http'
import assert from 'node:assert/strict'
import { provenance, settle } from './provenance.mjs'

const container = process.env.DEV_CONTAINER || 'inverno-b2-dev'
const port = Number(process.env.VISUAL_PORT || 18138)
const original = process.env.P5B_ORIGINAL || '/tmp/original.mov'
const out = process.env.P5B_EVIDENCE || 'local-only/p5b-b2/evidence'
// Negative controls only (dev/b2-harness-controls.mjs): a mutated copy of the experience harness
// under application/tests/.nc-*/, recorded as the command it ran.
const experienceScript = process.env.P5B_EXPERIENCE_SCRIPT || 'application/tests/experience.mjs'
assert.match(experienceScript, /^application\/tests\/(\.nc-[a-z0-9-]+\/)?experience\.mjs$/, 'experience script')
const runs = process.argv.slice(2).length ? process.argv.slice(2) : ['experience', 'tasks-390', 'tasks-320']
for (const r of runs) assert.ok(['experience', 'tasks-390', 'tasks-320', 'visual'].includes(r), 'unknown run ' + r)
mkdirSync(out, { recursive: true })
const record = provenance('p5b-evidence')
const keys = {
  APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
  LOOKUP_KEYS: spawnSync('docker', ['exec', '-w', '/app', container, 'php', '-r', 'echo require "tests/lookupKeys.php";'], { encoding: 'utf8' }).stdout,
}
assert.match(keys.LOOKUP_KEYS, /^\d+:/)
const env = { ...process.env, ...keys, DEV_CONTAINER: container, VISUAL_PORT: String(port) }
const exec = (args, opts = {}) => spawnSync('docker', ['exec', '-w', '/app', '-e', 'APP_KEY', '-e', 'LOOKUP_KEYS', container, ...args], { encoding: 'utf8', env, ...opts })
// A fixture step must exit 0 and print exactly the expected lines.
const step = (label, args, expected) => {
  const run = exec(args)
  const lines = run.stdout.trim().split('\n')
  record.steps = [...(record.steps || []), { label, command: 'php ' + args.slice(1).join(' '), status: run.status, last: lines.at(-1) }]
  assert.equal(run.status, 0, label + ' exited ' + run.status + ': ' + run.stderr)
  assert.match(lines.at(-1), expected, label + ' output')
  return lines
}
const sha = (path) => exec(['sha256sum', path]).stdout.split(' ')[0]
const health = () =>
  new Promise((done) => {
    const call = request({ hostname: '127.0.0.1', port, path: '/health', headers: { host: 'shop.inverno.test' } }, (res) => (res.resume(), done(res.statusCode)))
    call.on('error', () => done(0))
    call.end()
  })
const harness = (name, script, extra) =>
  new Promise((done) => {
    const log = createWriteStream(out + '/' + name + '.log')
    const child = spawn(process.execPath, [script], { env: { ...env, ...extra } })
    child.stdout.pipe(log, { end: false })
    child.stderr.pipe(log, { end: false })
    child.stdout.pipe(process.stdout)
    child.stderr.pipe(process.stderr)
    child.on('close', (status) => {
      log.end('\nEXIT ' + status + '\n')
      record.runs.push({ name, command: 'node ' + script, env: Object.keys(extra), status, log: out + '/' + name + '.log' })
      done(status)
    })
  })

let failure = null
let started = false
record.runs = []
try {
  if (runs.includes('experience') || runs.includes('visual')) {
    exec(['php', 'artisan', 'migrate:fresh', '-n'])
    const pieces = step('edition', ['php', 'tests/edition.php', '--commerce'], /^edition ready 12 pieces$/)
    assert.equal(pieces.length, 13, 'twelve pieces then the ready line')
    const [, film, edition] = step('film', ['php', 'tests/film.php', original], /^published ([0-9a-f]{64}) edition (\d+)$/).at(-1).match(/^published ([0-9a-f]{64}) edition (\d+)$/)
    const fixture = {
      film,
      edition: Number(edition),
      originalSha256: sha(original),
      preparedSources: sha('storage/app/prepared/sources.json'),
      editionManifest: sha('storage/app/edition/manifest.json'),
      note: 'Prepared Edition II cuts stand in for the FFmpeg worker; synthetic rights approval only.',
    }
    assert.equal(fixture.originalSha256, film, 'the published film is the supplied original')
    record.fixture = fixture
    if ((await health()) !== 200) {
      started = true
      spawnSync('docker', ['exec', '-d', '-w', '/app', '-e', 'APP_KEY', '-e', 'LOOKUP_KEYS', container, 'php', '-S', '0.0.0.0:8080', 'tests/router.php'], { env })
      for (let i = 0; i < 50 && (await health()) !== 200; i++) await new Promise((r) => setTimeout(r, 200))
    }
    assert.equal(await health(), 200, 'fixture server')
    if (runs.includes('visual')) assert.equal(await harness('visual', 'application/tests/visual.mjs', { VISUAL_FILM: '1', P5B_FIXTURE: JSON.stringify(fixture) }), 0, 'visual')
    if (runs.includes('experience')) {
      const status = await harness('experience', experienceScript, { EXPERIENCE_OUT: out + '/experience', P5B_FIXTURE: JSON.stringify(fixture) })
      // The run withdraws the film; republish it so the fixture is left as it was prepared.
      step('film re-approval', ['php', 'tests/film.php', original], /^published [0-9a-f]{64} edition \d+$/)
      assert.equal(status, 0, 'experience')
    }
  }
  for (const width of ['390', '320'])
    if (runs.includes('tasks-' + width))
      assert.equal(await harness('tasks-' + width, 'application/tests/p4x1Studio.mjs', { P5B_TASKS: width, P5B_OUT: out + '/tasks' }), 0, 'tasks ' + width)
} catch (e) {
  failure = e
  process.exitCode = 1
  console.error(e.message)
} finally {
  // Stop the fixture server only if this run started it; one that was already running is left alone.
  if (started) record.serverStopped = spawnSync('docker', ['exec', container, 'sh', '-c', 'kill $(grep -la "0.0.0.0:8080.tests/route[r].php" /proc/[0-9]*/cmdline | cut -d/ -f3)']).status === 0
  settle(record, failure)
  writeFileSync(out + '/summary.json', JSON.stringify(record, null, 2))
  console.log('SUMMARY ' + JSON.stringify({ head: record.head, exactHead: record.exactHead, result: record.result, runs: record.runs.map((r) => r.name + ' ' + r.status) }))
}
