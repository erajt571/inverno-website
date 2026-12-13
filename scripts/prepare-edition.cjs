// Offline only. Run from the repository root with sharp available outside application dependencies.
const fs = require('node:fs')
const crypto = require('node:crypto')
const sharp = require('sharp')
const assert = require('node:assert/strict')
const hash = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex')
const base = 'local-only/'
const source = fs.readFileSync(
  base + 'reference/Inverno-Edition-II-Mobile.html',
)
assert.equal(
  hash(source),
  'fbe3e80c214cc55d402a6d83f012f422341258acbef5b51df98ad02b00988803',
)
const html = source.toString()
const inventory = new Map(
  fs
    .readFileSync('docs/edition-ii.tsv', 'utf8')
    .trim()
    .split(/\r?\n/)
    .slice(1)
    .map((line) => {
      const [key, , , sha] = line.split('\t')
      return [sha, key]
    }),
)
const frames = {}
for (const match of html.matchAll(/data:[\w/-]+;base64,([A-Za-z0-9+/=]+)/g)) {
  const bytes = Buffer.from(match[1], 'base64'),
    key = inventory.get(hash(bytes))
  assert.ok(key)
  frames[key] = bytes
}
assert.equal(Object.keys(frames).length, 62)
const library = JSON.parse(fs.readFileSync(base + 'private-sources.json'))
const pairs = JSON.parse(fs.readFileSync(base + 'matches.json'))
const out = 'application/storage/app/edition/'
fs.mkdirSync(out, { recursive: true })
const assets = {}
function put(key, ext, data) {
  const name = hash(data) + '.' + ext
  fs.writeFileSync(out + name, data)
  assets[key] = name
}
for (let i = 0; i < 4; i++) put('font-' + i, 'woff', frames['font-' + i])
put(
  'licences',
  'txt',
  html
    .slice(html.indexOf('<!-- Embedded font licence'))
    .replace(/<!--|-->|<\/html>/g, ''),
)
put('logo', 'png', frames.logo)
for (const key of ['signature', '202', 'poster']) put(key, 'webp', frames[key])
for (const width of [480, 720, 1080]) {
  const bytes = fs.readFileSync(base + 'film/' + width + '.mp4')
  assert.ok(
    bytes.indexOf('moov') > 0 && bytes.indexOf('moov') < bytes.indexOf('mdat'),
  )
  put(width, 'mp4', bytes)
}
async function prepare() {
  const sources = {}
  const path = 'application/storage/app/prepared/'
  fs.mkdirSync(path, { recursive: true })
  for (const [ref, frame] of Object.entries(frames)) {
    if (!/^\d+$/.test(ref)) continue
    let bytes = frame
    if (ref !== '202') {
      const { sha, mae } = pairs[ref]
      assert.ok(mae < 7 && library.some((f) => f.sha256 === sha))
      const original = fs.readFileSync(base + 'library/' + sha)
      assert.equal(hash(original), sha)
      const info = await sharp(frame).metadata()
      const width = Math.min(2000, Math.max(info.width, 1440))
      bytes = await sharp(original)
        .rotate()
        .resize(width, Math.round((width * info.height) / info.width), {
          fit: 'fill',
          withoutEnlargement: true,
        })
        .jpeg({ quality: 94 })
        .toBuffer()
      const sample = (b) =>
        sharp(b).resize(30, 40, { fit: 'fill' }).removeAlpha().raw().toBuffer()
      const [a, b] = await Promise.all([sample(bytes), sample(frame)])
      assert.ok(
        a.reduce((v, x, i) => v + Math.abs(x - b[i]), 0) / a.length < 8,
        'check crop and colour ' + ref,
      )
      sources[ref] = { source: sha, review: hash(frame), prepared: hash(bytes) }
    } else
      sources[ref] = {
        source: hash(frame),
        review: hash(frame),
        prepared: hash(frame),
        origin: 'protected study',
      }
    fs.writeFileSync(path + ref, bytes)
  }
  fs.writeFileSync(path + 'sources.json', JSON.stringify(sources, null, 2))
  fs.writeFileSync(
    out + 'manifest.json',
    JSON.stringify({ rights: 'unverified', assets }, null, 2),
  )
  console.log(Object.keys(sources).length, 'private pictures prepared')
}
prepare().catch((e) => {
  console.error(e)
  process.exitCode = 1
})
