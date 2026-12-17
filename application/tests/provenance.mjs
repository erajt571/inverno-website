// P5B B2 M-01: provenance for browser-harness evidence. Records the exact tested commit and
// whether the tracked tree differed from it (a dirty or pre-commit run is never exact-head
// evidence), the compiled build identity, the fixture identity the harness was given, the
// command, the relevant environment (never key values) and the final result. Run from the
// repository root, as every harness header documents.
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const git = (...args) => {
  try {
    return execFileSync('git', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim()
  } catch {
    return null
  }
}
const sha256 = (path) => (existsSync(path) ? createHash('sha256').update(readFileSync(path)).digest('hex') : null)

// Names only: a variable that holds a key is recorded as set or unset, never by value.
const SECRET = /KEY|TOKEN|SECRET|PASSWORD/

export function provenance(harness, fixture = {}) {
  const dirty = (git('status', '--porcelain', '--untracked-files=no') || '').split('\n').filter(Boolean)
  const env = {}
  for (const name of Object.keys(process.env).sort())
    if (/^(VISUAL_|EXPERIENCE_|P5B_|P4[A-Z0-9]*_|DEV_|BROWSER_)/.test(name) || ['APP_KEY', 'LOOKUP_KEYS', 'GUEST_COPY_KEY'].includes(name))
      env[name] = SECRET.test(name) || name === 'LOOKUP_KEYS' ? 'set' : process.env[name]
  return {
    harness,
    head: git('rev-parse', 'HEAD'),
    tree: git('rev-parse', 'HEAD^{tree}'),
    dirty,
    exactHead: dirty.length === 0,
    build: { manifest: sha256(resolve('application/public/build/manifest.json')) },
    fixture,
    command: ['node', ...process.argv.slice(1).map((a) => a.replace(/^.*[\\/](application[\\/])/, '$1'))].join(' '),
    node: process.version,
    platform: process.platform,
    env,
    started: new Date().toISOString(),
    result: 'incomplete',
  }
}

// Sets the final result once the harness's assertions have run.
export function settle(record, error) {
  record.finished = new Date().toISOString()
  record.result = error ? 'failed: ' + String(error.message || error).split('\n')[0].slice(0, 300) : 'passed'
  return record
}
