// Run with P4X2_WIDTH=320 or 390 via p4x1Studio.mjs. Share the real
// virtual-passkey and synthetic fixtures with the replacement regressions.
import assert from 'node:assert/strict'

const width = Number(process.env.P4X2_WIDTH)
const payments = page => page.locator('#payments')
const button = (scope, name) => scope.getByRole('button', { name })

async function capture(page, locator, name) {
  assert.equal(await page.evaluate(() => innerWidth), width)
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
  const viewport = page.viewportSize()
  const height = await page.evaluate(() => document.documentElement.scrollHeight)
  await page.setViewportSize({ width, height: height + 100 })
  await locator.screenshot({ path: `local-only/p4x2/${name}-${width}.png` })
  await page.setViewportSize(viewport)
}

async function preview(page, amount, actual) {
  const p = payments(page)
  await p.locator('summary', { hasText: 'Payment history' }).click()
  await button(p, 'Correct recording').first().click()
  await p.getByLabel('Amount recorded in error').fill(amount)
  await p.getByLabel(/Total actually/).fill(actual)
  await p.getByLabel('Private verification reference').fill('PRIVATE-X2')
  await button(p, 'Preview correction').click()
  await p.getByText('Before', { exact: true }).waitFor()
}

async function confirm(page) {
  const p = payments(page)
  await p.getByLabel(/I verified the error/).check()
  await button(p, 'Confirm correction').click()
  await page.getByText('Recording corrected. No money moved.').waitFor()
}

export async function direct(page) {
  const p = payments(page)
  await button(p, 'Record payment').click()
  await p.getByLabel('Method').selectOption('bank')
  await p.getByLabel('Amount in taka').fill('1280')
  await button(p, /I received/).click()
  await page.getByText('Payment received · ৳1,280 recorded.').waitFor()
}

export async function ordinary(page) {
  const p = payments(page)
  await preview(page, '100', '1180')
  await p.locator('tr', { hasText: 'Net paid' }).getByText('৳1,180').waitFor()
  await capture(page, p, 'receipt')
  await confirm(page)
  await button(p, 'Record late direct payment').click()
  await p.getByLabel(/I verified this direct payment/).check()
  await p.getByLabel('Amount in taka').fill('100')
  await p.getByLabel('Method').selectOption('bkash')
  await button(p, /I received/).click()
  await page.getByText('Payment received · ৳100 recorded.').waitFor()
  console.log('PASS receipt correction and verified late payment', width)
}

export async function childRefund(page, child, guest) {
  const p = payments(page)
  await preview(page, '100', '600')
  await p.getByText(/verified transfer would change/).waitFor()
  await capture(page, p, 'blocked')
  await p.getByLabel(/Save this for review/).check()
  await button(p, 'Save for review').click()
  await page.getByText('Review saved. Balances unchanged.').waitFor()
  await page.goto('https://studio.inverno.test/payments')
  const task = page.locator('a[href*="#review-"]')
  await task.waitFor()
  assert.equal(await task.count(), 1)
  await task.click()
  await button(p, 'Verify and keep recording').click()
  await p.getByLabel(/Total actually/).fill('600')
  await p.getByLabel('Private verification reference').fill('RECHECK-X2')
  await p.getByLabel(/I verified the active recording/).check()
  await button(p, 'Keep recording and close review').click()
  await page.getByText('Review complete. Recording kept.').waitFor()
  await preview(page, '100', '500')
  await p.locator('tr', { hasText: 'Net paid' }).getByText('৳260').waitFor()
  await capture(page, p, 'refund')
  await confirm(page)
  await child.getByText(/Payment follow-up only/).waitFor()
  assert.equal(await child.locator('button').count(), 0)
  await capture(page, child, 'financial')
  await guest.reload()
  await guest.getByText(/Payment follow-up/).waitFor()
  await guest.getByText(/refund due by/).waitFor()
  assert.doesNotMatch(await guest.content(), /PRIVATE-X2|RECHECK-X2|payment_corrections|payment_review|case_no|source_liabilities|operation_id/)
  await capture(guest, guest.locator('body'), 'customer')
  await button(p, /Refund case .*100/).click()
  await p.getByLabel('Method').selectOption('cash')
  await button(p, /I refunded/).click()
  await button(child, 'Resolve case').click()
  await child.locator('summary', { hasText: 'Resolved' }).waitFor()
  console.log('PASS blocked review, child correction, private status and financial resolution', width)
}
