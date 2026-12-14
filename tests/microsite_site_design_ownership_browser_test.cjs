const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8')),origin=fixture.origin;
assert.equal(origin,'http://127.0.0.1:8919');
const out=path.resolve(__dirname,'../docs/microsite-evidence/site-design-ownership-20260921');fs.mkdirSync(out,{recursive:true});
const contentOnly=page=>page.content.map(n=>({...n,props:Object.fromEntries(Object.entries(n.props).filter(([k])=>!['position','text_align','text_layout','image_width','image_align'].includes(k)))}));
(async()=>{
 const browser=await chromium.launch({headless:true,channel:process.env.PLAYWRIGHT_CHANNEL||undefined});
 const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage();
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 const read=async()=>JSON.parse((await(await context.request.get(origin+'/?page=microsite&screen=about')).text()).match(/<script id="microsite-editor-data" type="application\/json"[^>]*>([\s\S]*?)<\/script>/)[1]).site;
 try{
  await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  const original=await read();var before=original;
  await page.goto(origin+'/?page=microsite&screen=design');
  assert.equal(await page.locator('[data-site-design][aria-pressed=true]').getAttribute('data-site-design'),'classic');
  assert.equal(await page.getByRole('button',{name:'Save as draft',exact:true}).first().isEnabled(),false);
  assert.equal(await page.locator('details[open]').count(),0);
  await page.locator('details.ms-preset-accordion>summary').click();
  assert.equal(await page.locator('details[open]').count(),1);
  for(const style of ['classic','editorial','nocturne','panorama']){
   const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('microsite'));
   await page.locator('[data-preset-preview="'+style+'"]').click();const result=await(await response).json();assert(result.ok,JSON.stringify(result));
   const frame=page.frameLocator('.ms-preset-preview-dialog iframe');await frame.locator('body.artist-style-'+style).waitFor();
   await page.locator('[data-preview-device=phone]').click();await frame.locator('html').evaluate(()=>new Promise(r=>requestAnimationFrame(r)));
   assert(await frame.locator('html').evaluate(e=>e.scrollWidth<=innerWidth),'phone preset fits '+style);
   await page.locator('[data-preview-device=desktop]').click();await page.screenshot({path:path.join(out,'preview-'+style+'.png')});
   await page.locator('[data-close-preset-preview]').click();assert.deepEqual(await read(),original);assert.equal(await page.locator('[name=design_style]').inputValue(),'classic');
  }
  console.log('PASS all four design previews open and fit phone without saving or selecting a design');
  const logoPixels=await page.locator('[data-site-design=classic] img').screenshot();
  await page.locator('[name=logo_file]').setInputFiles({name:'logo.png',mimeType:'image/png',buffer:logoPixels});
  const logoResponse=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('microsite'));await page.locator('[data-preset-preview=classic]').click();assert((await(await logoResponse).json()).ok);
  const logo=page.frameLocator('.ms-preset-preview-dialog iframe').locator('.artist-logo');await logo.waitFor();assert((await logo.getAttribute('src')).startsWith('data:image/png;base64,'));assert(await logo.evaluate(e=>e.decode().then(()=>e.naturalWidth>0)));
  await page.locator('[data-close-preset-preview]').click();assert.deepEqual(await read(),original);await page.reload();console.log('PASS first unsaved logo previews without changing site or publication');
  for(const style of ['editorial','nocturne','panorama','classic']){
   await page.goto(origin+'/?page=microsite&screen=design');
   assert.equal(await page.locator('[data-site-design]').count(),5); // Five designs since Rowan was added.
   await page.locator('details.ms-preset-accordion>summary').click();
   await page.locator('[data-site-design="'+style+'"]').click();
   assert.deepEqual(await read(),before,'choosing a design does not save or publish');
   assert.equal(await page.locator('[name=design_style]').inputValue(),style);
   await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Save as draft',exact:true}).first().click()]);
   var before=await read();
   for(const key of ['home','about','exhibitions','press','contact'])assert.deepEqual(contentOnly(before.draft.pages[key]),contentOnly(original.draft.pages[key]),'preset preserves writing/media '+key);
   assert.equal(before.draft.pages.about.root.props.layout,{classic:'classic',editorial:'about-portrait',nocturne:'black',panorama:'about-staggered'}[style]);
   assert.deepEqual(before.draft.navigation,original.draft.navigation,'preset preserves navigation identity/labels/visibility');
   assert.deepEqual(before.published,original.published,'preset never publishes');
   assert.equal(before.is_online,original.is_online,'preset never changes online status');
   assert.equal(before.draft.settings.design_style,style);
   await page.screenshot({path:path.join(out,'site-design-'+style+'.png'),fullPage:true});
   console.log('PASS choose/save/reload '+style+' applies starting layout and preserves content, navigation, publication and online state');
  }
  // A deliberately light, independently customized website must stay light with
  // the column layout previously called Black. Check the actual server preview.
  await page.locator('details.ms-design-accordion').nth(2).locator('summary').click();
  await page.locator('details.ms-header-settings>summary').click();
  await page.locator('[name=palette]').selectOption('white');
  await page.locator('[name=heading_font]').selectOption('Lora');
  await page.locator('[name=body_font]').selectOption('Georgia');
  await page.locator('[name=menu_font]').selectOption('body');
  await page.locator('[name=navigation_alignment][value=left]').check();
  await page.locator('[name=link_tone]').fill('#325678');
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Save as draft',exact:true}).first().click()]);
  const customized=await read();
  await page.goto(origin+'/?page=microsite&screen=about');await page.locator('.ms-page-canvas .artist').waitFor();
  await page.getByRole('tab',{name:'Templates',exact:true}).click();
  assert.equal(await page.locator('.ms-template-mini img').count(),0);
  await page.getByRole('button',{name:'Preview The reading room',exact:true}).click();
  const frame=page.frameLocator('.ms-full-preview iframe');await frame.locator('body.artist-layout-black').waitFor();
  const design=await frame.locator('body').evaluate(e=>{const c=getComputedStyle(e),n=e.querySelector('.artist-nav');return{background:c.backgroundColor,heading:c.getPropertyValue('--gallery-heading').trim(),body:c.getPropertyValue('--gallery-body').trim(),navigation:e.classList.contains('artist-nav-left'),menu:getComputedStyle(n).fontFamily,link:getComputedStyle(n.querySelector('a')).color};});
  assert.deepEqual(design,{background:'rgb(255, 255, 255)',heading:'Lora',body:'Georgia',navigation:true,menu:'Georgia, sans-serif',link:'rgb(50, 86, 120)'});
  await page.getByRole('button',{name:'Use this layout',exact:true}).click();
  await page.getByRole('button',{name:'Save draft',exact:true}).click();await page.getByText('Saved draft', {exact:false}).first().waitFor().catch(()=>{});
  const saved=await read();assert.deepEqual(saved.draft.settings,customized.draft.settings);assert.deepEqual(saved.published,original.published);
  assert.equal(saved.draft.pages.about.root.props.layout,'black');
  assert.equal(saved.draft.settings.palette,'white');
  await page.reload();await page.locator('.ms-page-canvas .artist-layout-black').waitFor();
  await page.screenshot({path:path.join(out,'light-site-column-layout.png'),fullPage:true});
  assert.deepEqual(errors,[]);console.log('PASS customized white site retains fonts, link colour and left navigation through column preview/apply/save/reload');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
