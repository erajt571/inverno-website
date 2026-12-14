import { request } from 'node:http'
const memo = new Map()
export function local(req, url, headers) {
  const key = url.origin + url.pathname + url.search + (headers.range || '')
  const asset = /^\/(build|photos|edition)\//.test(url.pathname)
  if (asset && memo.has(key)) return memo.get(key)
  const work = new Promise((resolve, reject) => {
    const call = request(
      {
        hostname: '127.0.0.1',
        port: Number(process.env.VISUAL_PORT || 18129),
        path: url.pathname + url.search,
        method: req.method(),
        headers: { ...headers, host: url.hostname },
      },
      (res) => {
        const chunks = []
        res.on('data', (c) => chunks.push(c))
        res.on('end', () => {
          const body = Buffer.concat(chunks),
            out = res.headers
          delete out.connection
          delete out['transfer-encoding']
          if (out['set-cookie'])
            out['set-cookie'] = out['set-cookie'].join('\n')
          resolve({ body, headers: out, status: res.statusCode })
        })
      },
    )
    call.on('error', reject)
    call.end(req.postDataBuffer() || undefined)
  })
  if (asset) memo.set(key, work)
  return work
}
