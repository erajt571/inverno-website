// P5B B2 negative controls for the image-backed contrast harness (M-02). Each control copies the
// experience harness into application/tests/.nc-<name>/, applies one mutation to the copy (the
// committed harness is never touched), runs it through p5bEvidence.mjs on the audit section at the
// selected widths, and requires the stated outcome. "baseline" is the unmutated copy and must pass;
// "shadow-kept" must also pass and is compared with the baseline to show how much an unsuppressed
// text-shadow inflates the measured ratio. Copies are removed afterwards. Run from the repository
// root with the B2 fixture container running (see p5bEvidence.mjs):
//   node dev/b2-harness-controls.mjs [width,...]   (default 1440)
// Output: local-only/p5b-b2/controls/m02/.
import { spawnSync } from 'node:child_process'
import { cpSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import assert from 'node:assert/strict'

const widths = process.argv[2] || '1440'
const out = 'local-only/p5b-b2/controls/m02'
const files = ['experience.mjs', 'a11y.mjs', 'provenance.mjs', 'fixtureProxy.mjs']
const sampler = "    if (info.clip.width < 2 || info.clip.height < 2) {"
const controls = [
  { name: 'baseline', edits: [], expect: 'pass' },
  { name: 'drop-sample', edits: [[sampler, '    if (ids.indexOf(id) === 0) continue\n' + sampler]], expect: 'image-backed samples unaccounted for' },
  { name: 'unclipped-skip', edits: [[sampler, '    if (ids.indexOf(id) === 0 || info.clip.width < 2 || info.clip.height < 2) {'], ["reason: 'clipped to '", "reason: 'not sampled '"]], expect: 'skipped samples' },
  { name: 'unmarked', edits: [['els.map((e) => e.dataset.a11yImage))', 'els.map((e) => e.dataset.a11yImage).slice(1))']], expect: 'image-backed text marked vs sampled' },
  { name: 'below-threshold', edits: [['p05: at(0.05)', 'p05: Math.min(at(0.05), 4.49)']], expect: 'image-backed text {' },
  { name: 'shadow-kept', edits: [["'-webkit-text-fill-color', 'text-shadow', ", "'-webkit-text-fill-color', "]], expect: 'pass' },
]

mkdirSync(out, { recursive: true })
const results = []
const samples = {}
for (const c of controls) {
  const dir = 'application/tests/.nc-' + c.name
  rmSync(dir, { recursive: true, force: true })
  mkdirSync(dir)
  for (const f of files) cpSync('application/tests/' + f, dir + '/' + f)
  let a11y = readFileSync(dir + '/a11y.mjs', 'utf8')
  for (const [from, to] of c.edits) {
    assert.equal(a11y.split(from).length, 2, c.name + ': mutation target not found once: ' + from)
    a11y = a11y.replace(from, to)
  }
  writeFileSync(dir + '/a11y.mjs', a11y)
  const evidence = out + '/' + c.name
  const run = spawnSync(process.execPath, ['application/tests/p5bEvidence.mjs', 'experience'], {
    encoding: 'utf8',
    maxBuffer: 1 << 28,
    env: { ...process.env, P5B_EVIDENCE: evidence, P5B_EXPERIENCE_SCRIPT: dir + '/experience.mjs', EXPERIENCE_SECTIONS: 'audit', EXPERIENCE_WIDTHS: widths },
  })
  rmSync(dir, { recursive: true, force: true })
  const log = run.stdout + run.stderr
  writeFileSync(evidence + '.log', log)
  const ok = c.expect === 'pass' ? run.status === 0 : run.status !== 0 && log.includes(c.expect)
  results.push({ control: c.name, mutation: c.edits, expect: c.expect, status: run.status, ok })
  console.log((ok ? 'PASS ' : 'FAIL ') + c.name + ' (exit ' + run.status + ', expected ' + (c.expect === 'pass' ? 'success' : JSON.stringify(c.expect)) + ')')
  if (c.expect === 'pass' && run.status === 0) {
    const report = JSON.parse(readFileSync(evidence + '/experience/report.json', 'utf8'))
    samples[c.name] = report.audits.flatMap((a) => a.overlays.samples.map((s) => ({ key: a.width + ' ' + a.mode + ' ' + a.path + ' ' + s.text, shadow: s.shadow, min: s.min, p05: s.p05, median: s.median })))
  }
}
// Shadow inflation: the same samples measured with and without the text-shadow suppressed.
const inflation = (samples.baseline || []).filter((b) => b.shadow).map((b) => {
  const k = (samples['shadow-kept'] || []).find((s) => s.key === b.key)
  return { sample: b.key, suppressed: { min: b.min, p05: b.p05 }, kept: k ? { min: k.min, p05: k.p05 } : null }
})
writeFileSync(out + '/results.json', JSON.stringify({ widths, results, inflation }, null, 2))
for (const i of inflation) console.log('SHADOW ' + i.sample + ' suppressed p05 ' + i.suppressed.p05 + ' min ' + i.suppressed.min + ' | kept p05 ' + i.kept?.p05 + ' min ' + i.kept?.min)
process.exitCode = results.every((r) => r.ok) ? 0 : 1
