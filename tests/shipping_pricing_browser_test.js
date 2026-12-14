// CI regression for the actual PHP shipping form and collector renderer.
const {chromium} = require('playwright');
const {spawn} = require('node:child_process');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {setTimeout:delay} = require('node:timers/promises');
const output = process.env.STUDIO_VISUAL_AUDIT_OUTPUT || 'studio-full-check-output';
fs.mkdirSync(output,{recursive:true});
const server=spawn('php',['-S','127.0.0.1:8897','-t','.'],{cwd:process.cwd(),stdio:'ignore'});
let browser;
(async()=>{
  try{
    const url='http://127.0.0.1:8897/tests/shipping_pricing_browser_fixture.php';
    let ready=false;
    for(let i=0;i<40;i++){try{if((await fetch(url)).ok){ready=true;break;}}catch{}await delay(100);}
    assert(ready,'PHP fixture did not start');
    browser=await chromium.launch({headless:true});
    for(const width of [1280,390]){
      const context=await browser.newContext({viewport:{width,height:900}});
      const page=await context.newPage();await page.goto(url);
      const mode=page.getByRole('combobox',{name:'How shipping is priced ?'});
      const charge=page.getByRole('textbox',{name:'Shipping charged to the buyer ?'});
      const note=page.getByRole('textbox',{name:'Shipping note for the buyer · optional ?'});
      const buyer=page.getByRole('region',{name:'Collector view'});
      const save=page.getByRole('button',{name:'Save price',exact:true});
      assert((await buyer.innerText()).includes('Shipping not included'));
      await mode.selectOption('separate');await charge.fill('125');await note.fill('My own terms. <script>not executable</script>');
      await Promise.all([page.waitForURL(url,{waitUntil:'load'}),save.click()]);
      await page.waitForLoadState('networkidle');
      assert((await buyer.innerText()).includes('$1,125.00'));
      assert((await buyer.innerText()).includes('<script>not executable</script>'));
      assert(!(await buyer.innerText()).includes('$73.00'));
      await mode.selectOption('included');
      await charge.waitFor({state:'hidden'});await save.click();await page.waitForLoadState('networkidle');
      assert((await buyer.innerText()).includes('Shipping included'));
      assert(!(await buyer.innerText()).includes('$1,125.00'));
      await mode.selectOption('separate');await charge.fill('-5');await save.click();await page.waitForLoadState('networkidle');
      assert((await page.getByRole('alert').innerText()).includes('negative'));
      assert((await buyer.innerText()).includes('Shipping included'));
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,'Page overflow');
      await page.screenshot({path:path.join(output,`shipping-pricing-${width}.png`),fullPage:true});
      await context.close();
    }
    console.log('Shipping pricing browser regression passed at 1280px and 390px.');
  }finally{if(browser)await browser.close();server.kill();}
})().catch(e=>{console.error(e);process.exitCode=1;});
