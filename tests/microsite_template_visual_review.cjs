// Focused local design review: render choices, never save or publish them.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8')),origin=fixture.origin;
assert.equal(origin,'http://127.0.0.1:8919');
const out=path.resolve(__dirname,'../docs/microsite-evidence/page-templates-20260920/expanded-design');fs.mkdirSync(out,{recursive:true});
const catalogs={
 home:['original','home-letterbox','home-story','home-editorial','black'],
 about:['original','folio','journal','about-portrait','about-staggered','black'],
 exhibitions:['original','journal','panorama','exhibitions-opening','exhibitions-ledger','black'],
 press:['original','folio','journal','panorama','black'],
 contact:['original','folio','contact-letterbox','black']
};
(async()=>{
 const browser=await chromium.launch({headless:true,channel:process.env.PLAYWRIGHT_CHANNEL||undefined});const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage(),visual=await context.newPage();
 const results=[],errors=[];page.on('pageerror',e=>errors.push(e.message));visual.on('pageerror',e=>errors.push(e.message));
 try{
  await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  for(const key of (process.env.TEMPLATE_PAGES||'home,about,exhibitions,press,contact').split(',')){
   await page.goto(origin+'/?page=microsite&screen='+key);await page.getByRole('tab',{name:'Templates',exact:true}).click();await page.screenshot({path:path.join(out,key+'-choices.png'),fullPage:true});
   for(const [index,id] of catalogs[key].entries()){
    await page.locator('.ms-template-card').nth(index).click();await page.locator('.ms-full-preview[open] iframe').waitFor();
    const source=await page.locator('.ms-full-preview iframe').getAttribute('src');await visual.goto(new URL(source,origin).href);await visual.evaluate(()=>document.fonts.ready);
    for(const width of [1440,390]){
     await visual.setViewportSize({width,height:1000});for(const img of await visual.locator('img').all()){if(!await img.isVisible())continue;await img.locator('..').scrollIntoViewIfNeeded();await img.evaluate(e=>{e.loading='eager';return e.decode();});assert(await img.evaluate(e=>e.naturalWidth>0),'Image must decode before capture');}
     await visual.screenshot({path:path.join(out,key+'-'+id+'-'+width+'.png'),fullPage:true});
     const size=await visual.evaluate(()=>({viewport:innerWidth,scroll:document.documentElement.scrollWidth}));assert(size.scroll<=size.viewport,JSON.stringify({key,id,...size}));
     const presentation=await visual.locator('.artist-hero h2,.artist-copy-follow.artist-text-style-quote,.artist-bullets').evaluateAll(nodes=>nodes.map(e=>({tag:e.tagName,color:getComputedStyle(e).color,width:e.getBoundingClientRect().width,textAlign:getComputedStyle(e).textAlign})));
     results.push({page:key,layout:id,width,fits:true,presentation});
    }
    await page.getByRole('button',{name:'Cancel',exact:true}).click();assert.equal(await page.locator('[data-testid=changed-count]').innerText(),'0 changes');
   }
  }
  assert.deepEqual(errors,[]);console.log('PASS local layout renders captured; previews left all pages unchanged');
 }finally{fs.writeFileSync(path.join(out,'results.json'),JSON.stringify({at:new Date().toISOString(),results,errors},null,2));await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
