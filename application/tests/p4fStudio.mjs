// P4F_WIDTH=320, 390 or 1366 via p4x1Studio.mjs. Synthetic SQL only.
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

export async function journey(page,width,errors) {
  const origin='https://studio.inverno.test'
  page.setDefaultTimeout(45000)
  const button = name => page.getByRole('button',{name})
  const link = name => page.getByRole('link',{name}).first()
  const text = name => page.getByText(name,{exact:true}).first().waitFor()
  async function check(label) {
    const [inner,scroll,unlabelled] = await page.evaluate(()=>[
      innerWidth, document.documentElement.scrollWidth,
      [...document.querySelectorAll('select,input:not([type=hidden])')].filter(x=>!x.labels.length && !x.getAttribute('aria-label')).length
    ])
    assert.equal(inner,width)
    assert.ok(scroll<=width,label+' overflow '+scroll)
    assert.equal(unlabelled,0)
    await page.screenshot({path:'local-only/p4f/'+label+'-'+width+'.png',fullPage:true})
    console.log('PASS',label,width)
  }
  try {
    const started = Date.now()
    await page.reload()
    await link(/New orders waiting/).waitFor()
    await check('home')
    await button('Mark reminders seen').focus()
    await page.keyboard.press('Enter')
    await text('Reminders marked seen.')
    await link(/New orders waiting/).waitFor()
    assert.equal(await button('Mark reminders seen').count(),0)
    for(const [label,filter] of [[/New orders waiting/,'pending'],[/Confirmed, not packed/,'confirmed']]){
      await link(label).click()
      await page.locator('.orderRow').first().waitFor()
      assert.match(page.url(),new RegExp('state='+filter+'&overdue=1'))
      await check(filter)
      await link('Home').click()
      await text('Today in Studio')
    }
    for(const [label,filter,piece] of [[/Low stock/,'low','Archive Crochet Vest'],[/first count/,'unknown','First count sample'],[/Stock needs attention/,'issues','Sora Knit Top']]){
      await link(label).click()
      await text(piece)
      assert.equal(await page.getByRole('combobox',{name:/Show/}).inputValue(),filter)
      assert.equal(await page.locator('a.levels').count(),1)
      await check(filter)
      await link('Home').click()
      await text('Today in Studio')
    }
    await link('Settings').click()
    const hours = page.getByLabel(/new orders after/)
    await hours.fill('25')
    await button('Save reminders').click()
    await text('Reminder settings saved.')
    assert.equal(await hours.inputValue(),'25')
    const rate = page.getByLabel(/Inside Dhaka/)
    assert.equal(await rate.inputValue(),'80')
    await rate.fill('85')
    await button('Save delivery rates').click()
    await text('Delivery rates saved for new quotes.')
    assert.equal(await rate.inputValue(),'85')
    await check('settings')
    await link(/Reports & business export/).click()
    await page.getByRole('heading',{name:'Insights',exact:true}).waitFor()
    await page.getByRole('combobox',{name:/Period/}).selectOption('custom')
    await page.getByLabel('From',{exact:true}).fill('2020-01-01')
    await button('Show').click()
    await page.getByRole('alert').waitFor()
    assert.equal(await page.evaluate(()=>document.activeElement.id),'deskError')
    await page.getByRole('combobox',{name:/Period/}).selectOption('7d')
    await page.getByRole('combobox',{name:/Source/}).selectOption('instagram')
    const reportStart=Date.now()
    await button('Show').click()
    await page.getByText(/Dhaka time · instagram/).waitFor()
    console.log('Report request ms (including CLI bridge)',Date.now()-reportStart)
    await text('First listing unknown')
    assert.equal(await page.getByText('First listed this period',{exact:true}).count(),0)
    await check('insights')
    await page.getByRole('combobox',{name:/Source/}).selectOption('website')
    for(const [name,task] of [['Download CSV','export'],[/Business export/,'business']]){
      const [file,response] = await Promise.all([page.waitForEvent('download'),page.waitForResponse(r=>r.url()===origin+'/desk/'+task),button(name).click()])
      assert.match(response.headers()['cache-control'],/no-store/)
      assert.equal(response.request().postDataJSON().data.source,'instagram')
      const csv=readFileSync(await file.path(),'utf8')
      assert.match(csv,/instagram/)
      if(task==='export')assert.match(csv,/,0,"Unknown","No"/)
      assert.doesNotMatch(csv,/01711112222|Exhaustion Fixture|Road 1|Gulshan|proof|guest_key|tracking|https?:/i)
      console.log('PASS',task,file.suggestedFilename())
    }
    assert.deepEqual(errors,[])
    console.log('PASS all',width,'no browser errors',Date.now()-started,'ms')
  } catch(e) {
    console.error(errors,await page.locator('body').innerText())
    throw e
  }
}
