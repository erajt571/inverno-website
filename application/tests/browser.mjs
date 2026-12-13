import { chromium } from 'playwright-core'
import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import assert from 'node:assert/strict'

const origin = 'https://studio.inverno.test'
const env = { ...process.env, APP_KEY: 'base64:' + randomBytes(32).toString('base64') }
function invoke(input) {
    const result = spawnSync('docker', ['exec', '-i', '-e', 'APP_KEY', 'inverno-p1-dev', 'php', 'tests/browser.php'],
        { input: JSON.stringify(input), env, encoding: 'utf8', timeout: 15000 })
    assert.equal(result.status, 0, result.stderr)
    return JSON.parse(result.stdout)
}

const browser = await chromium.launch({channel: process.env.BROWSER_CHANNEL || 'msedge'})
try {
    const page = await browser.newPage({viewport: {width: 390, height: 844}})
    const errors = []
    page.on('pageerror', error => errors.push(error.name))
    page.on('console', msg => { if (msg.type() === 'error') errors.push(msg.text().slice(0,100)) })
    await page.route('**/*', async route => {
        const request = route.request()
        const url = new URL(request.url())
        if (url.origin !== origin) return route.abort()
        if (/^\/build\/assets\/[\w-]+\.(css|js)$/.test(url.pathname)) {
            return route.fulfill({path: fileURLToPath(new URL('../public' + url.pathname, import.meta.url))})
        }
        const cookies = Object.fromEntries((await page.context().cookies(origin)).map(c => [c.name, decodeURIComponent(c.value)]))
        const response = invoke({url: url.href, method: request.method(), body: request.postData() || '',
            cookies, headers: await request.allHeaders()})
        console.log(request.method(), url.pathname, response.status)
        await route.fulfill(response)
    })
    const cdp = await page.context().newCDPSession(page)
    await cdp.send('WebAuthn.enable')
    await cdp.send('WebAuthn.addVirtualAuthenticator', {options: {
        protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true,
        isUserVerified: true, automaticPresenceSimulation: true,
    }})
    const options = invoke({fixture: 'options'})
    await page.goto(origin + '/sign-in')
    const credential = await page.evaluate(async options => {
        const key = await navigator.credentials.create({publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(options)})
        return key.toJSON()
    }, options)
    assert.equal(invoke({fixture: 'enrol', credential, options}), true)
    page.setDefaultTimeout(10000)
    await page.getByRole('button', { name: 'Sign in with a passkey' }).click()
    await page.getByRole('button', { name: 'Sign out', exact: true }).click()
    await page.waitForURL(origin + '/sign-in')
    assert.deepEqual(errors, [])
    console.log('Desktop virtual passkey login and logout passed at 390x844.')
} finally {
    await browser.close()
}
