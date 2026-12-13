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
        await route.fulfill({...response,body:Buffer.from(response.body,'base64')})
    })
    const cdp = await page.context().newCDPSession(page)
    await cdp.send('WebAuthn.enable')
    await cdp.send('WebAuthn.addVirtualAuthenticator', {options: {
        protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true,
        isUserVerified: true, automaticPresenceSimulation: true,
    }})
    assert.equal(invoke({fixture: 'reset'}), true)
    const command = spawnSync('docker', ['exec', '-i', '-e', 'APP_KEY', 'inverno-p1-dev',
        'php', 'artisan', 'studio:enrol', '--no-ansi'], { input: 'yes\n', env, encoding: 'utf8', timeout: 15000 })
    assert.equal(command.status, 0)
    const grant = command.stdout.match(/^[\w-]{43}$/m)?.[0]
    assert.ok(grant)
    page.setDefaultTimeout(15000)
    await page.goto(origin + '/enrol')
    await page.getByLabel('Setup code').fill(grant)
    await page.getByRole('button', {name: 'Continue'}).click()
    await page.getByRole('button', {name: 'Create passkey'}).click()
    await page.waitForURL(origin + '/sign-in')
    await page.getByRole('button', { name: 'Sign in with a passkey' }).click()
    await page.getByText('Website · Manage products').click()
    if(!await page.getByText('Start with Crochet and Crewneck').isVisible())await page.locator('summary').filter({hasText:'Set up your catalogue'}).click()
    await page.getByText('Start with Crochet and Crewneck').click()
    await page.getByText('Import drafts').waitFor()
    assert.ok(await page.getByText('Multicolour Crewneck ·',{exact:false}).count()>0)
    await page.getByRole('button', { name: 'Add new product' }).click()
    await page.getByLabel('Product name').fill('Browser sample')
    await page.getByLabel('Price').fill('1200.09')
    await page.getByLabel('Proposed').fill('0')
    if(process.env.STUDIO_SHOTS) {
        await page.evaluate(()=>scrollTo(0,0))
        await page.screenshot({path:'local-only/visual/studio-390.png'})
    }
    await page.getByRole('button',{name:'Save draft'}).click()
    await page.waitForURL(/website\/\d+$/)
    assert.equal(await page.getByLabel('Price').inputValue(),'1200.09')
    assert.equal(await page.getByLabel('Proposed').inputValue(),'0')
    assert.ok(await page.getByRole('button',{name:'Publish',exact:true}).isDisabled())
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth),390)
    await page.setViewportSize({width:1440,height:900})
    if(process.env.STUDIO_SHOTS) await page.screenshot({path:'local-only/visual/studio-1440.png',fullPage:true})
    await page.getByText('Account',{exact:true}).click()
    await page.getByRole('button', { name: 'Sign out', exact: true }).click()
    await page.waitForURL(origin + '/sign-in')
    assert.deepEqual(errors, [])
    console.log('Desktop virtual passkey enrolment, login and logout passed at 390x844.')
} finally {
    await browser.close()
}
