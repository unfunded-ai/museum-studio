const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const origin=process.env.STUDIO_ORIGIN||'http://127.0.0.1:8919';
const out=process.env.STUDIO_EVIDENCE_DIR;assert.ok(out&&process.env.STUDIO_SESSION,'Provide evidence directory and authenticated browser fixture');fs.mkdirSync(out,{recursive:true});
const checks=[],errors=[];function check(ok,label){assert.ok(ok,label);checks.push(label)}
(async()=>{const browser=await chromium.launch({channel:'chrome'});let ctx,original;
try{
ctx=await browser.newContext({storageState:process.env.STUDIO_SESSION,viewport:{width:1600,height:1000}});const p=await ctx.newPage();p.on('dialog',d=>d.accept());
p.on('pageerror',e=>errors.push(e.message));p.on('response',r=>{if(r.status()>=400)errors.push(r.status()+' '+new URL(r.url()).pathname)});
const go=async url=>{await p.goto(new URL(url,origin).href);await p.evaluate(()=>document.fonts.ready);};
await go('/?page=artworks');await p.locator('[data-work-row]').first().waitFor();
check(await p.locator('[data-work-row]').count()===20,'Alex still has all 20 works');
const rows=await p.locator('[data-work-row]').evaluateAll(es=>es.map(e=>({id:e.dataset.workId,title:e.querySelector('.artwork-name strong').textContent.trim(),status:e.querySelector('.col-status').textContent.trim()})));original=rows.map(e=>e.id);
const geometry=await p.locator('[data-work-row]').evaluateAll(es=>es.map(e=>[...e.querySelectorAll('.table-label')].map(l=>l.getBoundingClientRect().y)));
check(geometry.every(ys=>ys.length===4&&Math.max(...ys)-Math.min(...ys)<1),'All four labels align across all 20 desktop rows');
const logo=p.locator('.studio-sidebar-logo'),logoStyle=await logo.evaluate(e=>{const b=e.querySelector('b'),s=e.querySelector('small'),c=getComputedStyle(b);return {font:c.fontFamily,size:c.fontSize,weight:c.fontWeight,orange:getComputedStyle(e.querySelector('em')).color,byline:getComputedStyle(s).fontSize,padding:getComputedStyle(e).paddingTop,width:b.getBoundingClientRect().width,available:e.getBoundingClientRect().width}});
check(logoStyle.size==='18px'&&logoStyle.weight==='900'&&logoStyle.orange==='rgb(176, 64, 13)'&&logoStyle.byline==='10px'&&logoStyle.padding==='7px','Approved logo typography, colour and position');
check(logoStyle.width<=logoStyle.available,'Logo fits the sidebar');
await logo.focus();check(await logo.evaluate(e=>getComputedStyle(e).outlineStyle)==='solid','Logo has a visible keyboard focus');await p.screenshot({path:path.join(out,'works-desktop.png')});const today=new URL(await logo.getAttribute('href'),origin).href;await p.keyboard.press('Enter');await p.waitForURL(today);check(!new URL(p.url()).searchParams.has('page'),'Logo opens Today');
await p.setViewportSize({width:390,height:844});await go('/?page=artworks');await p.locator('.mobile-menu').click();await p.waitForFunction(()=>document.querySelector('.sidebar').getBoundingClientRect().left>=0);check(await logo.isVisible(),'Phone navigation shows the logo');await p.screenshot({path:path.join(out,'logo-phone.png')});await logo.click();await p.waitForURL(today);check(!new URL(p.url()).searchParams.has('page'),'Phone logo opens Today');
await p.setViewportSize({width:1600,height:1000});
const read=async()=>{const r=await ctx.request.get(origin+'/?page=microsite&screen=contact');return JSON.parse((await r.text()).match(/<script id="microsite-editor-data" type="application\/json">([\s\S]*?)<\/script>/)[1]);};
const boot=await read();check(boot.site.slug==='alex-rowan','Correct Alex Rowan CMS');
const appearance=async label=>{const btn=p.locator('.artist-contact-form button');await btn.scrollIntoViewIfNeeded();await p.mouse.move(1,1);await p.waitForTimeout(200);check(await btn.isDisabled(),label+' cannot send messages');check(await btn.evaluate(e=>getComputedStyle(e).opacity)==='1',label+' uses normal button appearance');await btn.hover({force:true});await p.waitForTimeout(220);check(await btn.evaluate(e=>Number(getComputedStyle(e).opacity))<.9,label+' shows rollover');await p.mouse.move(1,1);await p.waitForTimeout(220);check(await btn.evaluate(e=>getComputedStyle(e).opacity)==='1',label+' restores appearance after mouseout');await p.locator('.artist-contact').screenshot({path:path.join(out,label+'.png')});};
await go(boot.preview_url);await appearance('saved-contact-preview');
const r=await ctx.request.post(new URL(boot.endpoint,origin).href,{data:{action:'preview',csrf:boot.csrf,revision:boot.site.revision,draft:boot.site.draft,mode:'desktop',site_page:'contact'}});check(r.ok(),'Unsaved preview opens');await go((await r.json()).preview_url);await appearance('unsaved-contact-preview');
const after=await read();check(JSON.stringify(boot.site.draft)===JSON.stringify(after.site.draft)&&JSON.stringify(boot.site.published)===JSON.stringify(after.site.published),'Preview changes no saved or published content');
await go('/?page=microsite-public&site=alex-rowan&site_page=contact');check(await p.locator('.artist-contact-form button').isEnabled(),'Published contact form remains enabled');
await go('/?page=public-artwork&studio=alex-rowan&site=alex-rowan&slug=starter-quiet-orbit');check(await p.locator('.store-also-grid>a:visible').count()===3,'Desktop shows three related works');
const related=await p.locator('.store-also-grid>a').evaluateAll(es=>es.map(e=>e.href));check(new Set(related).size===3&&related.every(s=>!s.includes('starter-quiet-orbit')),'Suggestions stay unique and exclude current work');
for(const width of [390,620]){await p.setViewportSize({width,height:844});check(await p.locator('.store-also-grid>a:visible').count()===2,'Phone '+width+' shows exactly two related works');check(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Phone '+width+' has no horizontal overflow');}
await p.setViewportSize({width:390,height:844});await p.locator('.store-also').screenshot({path:path.join(out,'related-phone.png')});
await p.setViewportSize({width:1600,height:1000});check(await p.locator('.store-also-grid>a:visible').count()===3,'Desktop restores third related work after resizing');await p.locator('.store-also').screenshot({path:path.join(out,'related-desktop.png')});
// Exercise the actual arrange control locally; never reorder the live owner's catalogue in a check.
let expected=rows.map(r=>r.title);
if(process.env.STUDIO_TEST_REORDER==='1'){
 check(new URL(origin).hostname==='127.0.0.1','Order mutation restricted to local test fixture');
 await go('/?page=artworks');await p.locator('[data-catalogue-arrange] summary').click();const moved=rows.findLast(r=>r.status.includes('Sold'));assert.ok(moved);
 await p.locator('[data-work-id="'+moved.id+'"] [data-order-select]').check();await p.locator('[data-order-place]').selectOption('first');await p.getByRole('button',{name:'Save new order',exact:true}).click();await p.locator('.alert').filter({hasText:'order was saved'}).waitFor();await p.reload();
 expected=[moved.title,...expected.filter(t=>t!==moved.title)];assert.deepEqual(await p.locator('[data-work-row] .artwork-name strong').allTextContents(),expected);checks.push('Saving and refreshing preserves a sold work placed first');
}
let standalone;
for(const destination of ['/?page=gallery','standalone','/?page=microsite-public&site=alex-rowan&site_page=work']){
 const route=destination==='standalone'?standalone:destination;assert.ok(route);
 await go(route);if(destination==='/?page=gallery')standalone=await p.locator('.gal-open').getAttribute('href');const selector=route.includes('page=gallery')?'.gal-work-title':'.gallery-work h2';
 let titles=(await p.locator(selector).allTextContents()).map(t=>t.trim());
 if(!titles.length)titles=(await p.locator('.gallery-grid h2,.gallery-preview-grid h2').allTextContents()).map(t=>t.trim());
 check(titles.length>0,'Works present: '+route);assert.deepEqual(titles,expected.filter(t=>titles.includes(t)));checks.push('Saved order matches '+route);
 if(!route.includes('page=gallery')){const filter=p.getByRole('link',{name:'Sculptures',exact:true});if(await filter.count()){await filter.click();const filtered=await p.locator('.gallery-work:visible h2').allTextContents();assert.deepEqual(filtered,expected.filter(t=>filtered.includes(t)));checks.push('Filtering preserves order: '+route);}}
 await p.screenshot({path:path.join(out,route.includes('microsite')?'ordered-microsite.png':route.includes('public-gallery')?'ordered-standalone.png':'ordered-cms.png')});
}
check(errors.length===0,'No page errors or failed network responses');
fs.writeFileSync(path.join(out,'verification.json'),JSON.stringify({at:new Date().toISOString(),origin,checks,errors,logoStyle,geometry},null,2));console.log(checks.length+' checks passed');
}finally{
if(ctx&&original&&process.env.STUDIO_TEST_REORDER==='1'){
 const r=await ctx.request.get(origin+'/?page=artworks'),html=await r.text();const csrf=html.match(/name="csrf_token" value="([^"]+)"/),version=html.match(/name="artwork_order_version" value="([^"]+)"/);assert.ok(csrf&&version,'Restore tokens present');
 const restored=await ctx.request.post(origin+'/?page=artworks',{form:{csrf_token:csrf[1],artwork_order_version:version[1],artwork_order:original.join(',')}});assert.ok(restored.ok(),'Restored original order');
}
await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
