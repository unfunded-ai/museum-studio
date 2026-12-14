const {chromium}=require('playwright');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
// HTML is produced by sample_artwork_preview_test.php against an isolated real database.
const fixtures=process.env.STUDIO_SOLD_RENDER_OUTPUT;
if(!fixtures)throw Error('STUDIO_SOLD_RENDER_OUTPUT must point to freshly rendered PHP fixtures.');
const origin=process.env.STUDIO_SOLD_TEST_ORIGIN||'http://127.0.0.1:8920';
const output=process.env.STUDIO_SOLD_BROWSER_OUTPUT||path.join(fixtures,'screenshots');
fs.mkdirSync(output,{recursive:true});
let checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++};
(async()=>{
 const browser=await chromium.launch({headless:true});
 try{
 const context=await browser.newContext({permissions:['clipboard-read','clipboard-write']});
 const page=await context.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/?sold-fixture=*',route=>route.fulfill({contentType:'text/html',body:fs.readFileSync(path.join(fixtures,new URL(route.request().url()).searchParams.get('sold-fixture')+'.html'))}));
 for(const width of [1400,800,390,320])for(const variant of ['sold-public','sold-preview','available-preview']){
  await page.setViewportSize({width,height:1000});await page.goto(origin+'/?sold-fixture='+variant,{waitUntil:'networkidle'});
  await page.evaluate(()=>document.fonts.ready);
  check(!await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),`${variant} ${width}: no overflow`);
  check(await page.locator('.private-preview-banner').count()===0,`${variant} ${width}: no large preview banner`);
  const preview=variant.endsWith('preview'),sold=variant.startsWith('sold');
  check(await page.locator('.artist-preview-chip').isVisible()===preview,`${variant} ${width}: correct preview indicator`);
  if(preview){const positions=await page.evaluate(()=>{const a=document.querySelector('.artist-preview-chip').getBoundingClientRect(),b=document.querySelector(innerWidth<=760?'.artist-menu-toggle':'.artist-nav').getBoundingClientRect();return{left:a.right<=b.left+1,top:Math.abs((a.top+a.height/2)-(b.top+b.height/2))<10};});check(positions.left&&positions.top,`${variant} ${width}: chip left of navigation`);}
  if(width<=760){await page.locator('.artist-menu-toggle').click();check(await page.locator('#artist-site-menu').isVisible(),`${variant} ${width}: mobile menu opens`);await page.locator('.artist-menu-toggle').click();}
  if(sold){check(await page.locator('.store-sold-note').isVisible(),`${variant} ${width}: kind note visible`);check(await page.getByText('Request a studio visit',{exact:true}).count()===0,`${variant} ${width}: no sold visit invitation`);}
  await page.screenshot({path:path.join(output,`${variant}-${width}.png`),fullPage:true});
  const trigger=page.getByRole('link',{name:sold?'Ask about similar work':'Request a studio visit',exact:true});
  check(!await page.locator('#artwork-inquiry').isVisible(),`${variant} ${width}: form initially closed`);
  await trigger.click();check(await page.locator('#artwork-inquiry').isVisible(),`${variant} ${width}: contact opens inline`);
  check(await page.locator('[data-inquiry-submit]').isEnabled()===!preview,`${variant} ${width}: preview submission remains disabled`);
  check((await page.locator('textarea[name=message]').inputValue()).includes(sold?'work similar to':'see this artwork in person'),`${variant} ${width}: relevant contact message`);
  check(await page.locator('input[name=name]').evaluate(e=>e===document.activeElement),`${variant} ${width}: contact focus`);
  await page.locator('textarea[name=message]').fill('My saved question');await trigger.click();await trigger.click();check(await page.locator('textarea[name=message]').inputValue()==='My saved question',`${variant} ${width}: draft retained`);
  await page.locator('[data-share]').click();await page.waitForFunction(()=>document.querySelector('[data-share-label]').textContent==='Link copied!');check(await page.evaluate(async()=>await navigator.clipboard.readText()===document.querySelector('[data-share]').href),`${variant} ${width}: Share copies the artwork link`);
 }
 check(errors.length===0,'No browser JavaScript errors');
 console.log(JSON.stringify({checks,errors,output}));
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
