const {chromium}=require('playwright');
const {spawn}=require('node:child_process');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {setTimeout:delay}=require('node:timers/promises');
const output=process.env.STUDIO_VISUAL_AUDIT_OUTPUT||'studio-full-check-output';
fs.mkdirSync(output,{recursive:true});
const server=spawn('php',['-S','127.0.0.1:8896','-t','.'],{cwd:process.cwd(),stdio:'ignore'});
let browser;
(async()=>{
  try{
    const base='http://127.0.0.1:8896/tests/studio_tax_profile_browser_fixture.php';let ready=false;
    for(let i=0;i<40;i++){try{if((await fetch(base)).ok){ready=true;break;}}catch{}await delay(100);}
    assert(ready,'PHP tax Settings fixture did not start');browser=await chromium.launch({headless:true});
    for(const width of [1280,390,320]){
      const context=await browser.newContext({viewport:{width,height:900}});const page=await context.newPage();const errors=[];const failed=[];
      page.on('pageerror',error=>errors.push(error.message));page.on('requestfailed',request=>failed.push(request.url()));
      await page.goto(base);
      assert.equal(await page.getByRole('dialog').isVisible(),true);
      assert.equal(await page.getByText('Business & tax location',{exact:true}).isVisible(),true);
      assert((await page.getByText('Address verification needed',{exact:true}).count())===1);
      assert.equal(await page.locator('[name="country_code"]').getAttribute('value'),'US');
      assert.equal(await page.locator('[value="United States"]').isEditable(),false);
      assert.equal(await page.locator('[name="state_code"] option').count(),52);
      assert.equal(await page.locator('[name="home_state_registered"]').isChecked(),true);
      if(width<=390){const intro=await page.locator('[data-studio-tax-settings] .set-card').first().locator('.set-card-head .set-sub').boundingBox();const status=await page.locator('[data-studio-tax-settings] .set-card').first().locator('.set-card-head .set-pill').boundingBox();assert(intro&&status&&status.y>=intro.y+intro.height,`tax status crushes the private-address explanation at ${width}`);const tabOverflow=await page.locator('.drawer-tabs').evaluate(el=>el.scrollWidth-el.clientWidth);assert.equal(tabOverflow,0,`Settings tabs scroll sideways at ${width}`);}
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,`tax Settings overflow at ${width}`);
      await page.locator('[name="address_line1"]').fill('999 Changed Street');
      await page.locator('[name="state_code"]').selectOption('NY');
      await page.locator('[name="postal_code"]').fill('10001');
      await page.getByRole('button',{name:'Save changes'}).click();await page.waitForLoadState('networkidle');
      assert.equal(await page.getByRole('status').innerText(),'Sales tax settings saved.');
      await page.reload();
      assert.equal(await page.locator('[name="address_line1"]').inputValue(),'999 Changed Street');
      assert.equal(await page.locator('[name="state_code"]').inputValue(),'NY');
      await page.locator('[name="city"]').fill('');
      await page.getByRole('button',{name:'Save changes'}).click();
      assert.equal(await page.locator('[name="city"]:invalid').isVisible(),true);
      assert.equal(await page.locator('[name="address_line1"]').inputValue(),'999 Changed Street');
      await page.locator('[name="legal_name"]').focus();await page.keyboard.press('Tab');
      assert.equal(await page.evaluate(()=>document.activeElement?.closest('form')!==null),true,'keyboard focus left the Settings form');
      assert.deepEqual(errors,[]);assert.deepEqual(failed,[]);
      await page.locator('.drawer-body').evaluate(element=>{element.scrollTop=0;});
      await page.screenshot({path:path.join(output,`studio-tax-settings-${width}.png`),fullPage:true});
      await context.close();
    }
    const page=await browser.newPage();
    for(const [reason,label] of Object.entries({business_address_needed:'Business address needed',government_tax_data_needed:'Tax connection needed',ready:'Automatic sales tax ready'})){
      await page.goto(base+'?reason='+reason);assert.equal(await page.getByText(label,{exact:true}).isVisible(),true);
    }
    await page.close();
    console.log('Studio Sales tax Settings passed at 1280px, 390px and 320px with save, refresh, validation, focus and readiness states.');
  }finally{if(browser)await browser.close();server.kill();}
})().catch(error=>{console.error(error);process.exitCode=1;});
