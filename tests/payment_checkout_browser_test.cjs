// Responsive regression for the actual public payment renderer and state copy.
const {chromium}=require('playwright');
const {spawn}=require('node:child_process');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {setTimeout:delay}=require('node:timers/promises');
const output=process.env.STUDIO_VISUAL_AUDIT_OUTPUT||'studio-full-check-output';
fs.mkdirSync(output,{recursive:true});
const server=spawn('php',['-S','127.0.0.1:8895','-t','.'],{cwd:process.cwd(),stdio:'ignore'});
let browser;
(async()=>{
  try{
    const base='http://127.0.0.1:8895/tests/payment_checkout_browser_fixture.php';let ready=false;
    for(let i=0;i<40;i++){try{if((await fetch(base)).ok){ready=true;break;}}catch{}await delay(100);}
    assert(ready,'PHP payment fixture did not start');browser=await chromium.launch({headless:true});
    for(const width of [1280,390]){
      const context=await browser.newContext({viewport:{width,height:900}});const page=await context.newPage();const errors=[];const failedRequests=[];
      page.on('pageerror',error=>errors.push(error.message));page.on('requestfailed',request=>failedRequests.push(request.url()));await page.goto(base+'?state=pending');
      const form=page.locator('[data-state="enabled"] form');assert.equal(await form.getAttribute('method'),'post');assert((await form.getAttribute('action')).includes('payment-checkout-start'));
      assert.equal(await form.locator('[name="studio_slug"]').getAttribute('value'),'fixture-studio');assert.equal(await form.locator('[name="artwork_id"]').getAttribute('value'),'27');assert.equal((await form.locator('[name="checkout_request_token"]').getAttribute('value')).length,32);
      for(const field of ['delivery_address_line1','delivery_city','delivery_state_code','delivery_postal_code','delivery_country_code'])assert.equal(await form.locator(`[name="${field}"]`).count(),1,field+' is required for checkout');
      await form.locator('[name="delivery_address_line1"]').fill('100 Main Street');await form.locator('[name="delivery_city"]').fill('Los Angeles');await form.locator('[name="delivery_state_code"]').fill('CA');await form.locator('[name="delivery_postal_code"]').fill('90012');assert.equal(await form.locator('[name="delivery_country_code"]').inputValue(),'US');
      assert.equal(await page.locator('[data-state="inquiry"] button[data-inquiry-toggle]').innerText(),'INQUIRE ABOUT THIS WORK');
      const embedded=page.locator('[data-state="embed-enabled"] a');assert.equal(await embedded.getAttribute('target'),'_blank');assert.equal(await embedded.getAttribute('rel'),'noopener');assert((await embedded.innerText()).includes('PURCHASE'));
      assert((await page.locator('[data-state="embed-inquiry"] a').getAttribute('href')).includes('inquire=1'));
      assert((await page.getByRole('status').innerText()).includes('pending'));assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,'Payment fixture overflow');assert.deepEqual(errors,[]);assert.deepEqual(failedRequests,[]);
      await page.screenshot({path:path.join(output,`payment-checkout-${width}.png`),fullPage:true});await context.close();
    }
    const states={completed:'recorded as sold',paid_unfulfilled:'must review and resolve',failed:'did not confirm',cancelled:'canceled or expired',expired:'canceled or expired'};
    const page=await browser.newPage();for(const [state,copy] of Object.entries(states)){await page.goto(base+'?state='+state);assert((await page.getByRole('status').innerText()).includes(copy),state+' status copy');}await page.close();
    console.log('Payment checkout browser regression passed at 1280px and 390px with terminal-state copy.');
  }finally{if(browser)await browser.close();server.kill();}
})().catch(error=>{console.error(error);process.exitCode=1;});
