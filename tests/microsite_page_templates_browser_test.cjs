const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8')),origin=fixture.origin;
assert.equal(origin,'http://127.0.0.1:8919');
const out=path.resolve(__dirname,'../docs/microsite-evidence/page-templates-20260920');fs.mkdirSync(out,{recursive:true});
const checks=[],errors=[],layoutKeys=new Set(['position','text_align','text_layout','image_width','image_align']);
const catalogs={
 home:['home-letterbox','home-story','home-editorial','black'],
 about:['about-diptych','about-staggered','about-notes','black'],
 exhibitions:['exhibitions-journal','exhibitions-opening','exhibitions-ledger'],
 press:['folio','journal','panorama','black'],
 contact:['folio','contact-letterbox','black']
};
const contentOnly=data=>data.content.map(n=>({...n,props:Object.fromEntries(Object.entries(n.props).filter(([key])=>!layoutKeys.has(key)))}));
const normalized=draft=>{const copy=structuredClone(draft);for(const data of Object.values(copy.pages))if(Array.isArray(data.root.props))data.root.props={};return copy;};
(async()=>{
 const browser=await chromium.launch({headless:true,channel:process.env.PLAYWRIGHT_CHANNEL||undefined}),context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage(),publicPage=await browser.newPage({viewport:{width:1440,height:1000}});
 page.setDefaultTimeout(12000);page.on('pageerror',e=>errors.push(e.message));publicPage.on('pageerror',e=>errors.push(e.message));
 const check=(ok,label)=>{assert(ok,label);checks.push(label);console.log('PASS '+label);};
 const read=async key=>{const html=await(await context.request.get(origin+'/?page=microsite&screen='+key)).text();return JSON.parse(html.match(/<script id="microsite-editor-data" type="application\/json"[^>]*>([\s\S]*?)<\/script>/)[1]).site;};
 const load=async key=>{await page.goto(origin+'/?page=microsite&screen='+key);await page.locator('.ms-page-canvas .artist').waitFor();};
 const action=async name=>{const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('microsite'));await page.getByRole('button',{name,exact:true}).click();const json=await(await response).json();assert(json.ok,JSON.stringify(json));await page.waitForFunction(()=>document.querySelector('.ms-editor').getAttribute('aria-busy')==='false');return json;};
 const preview=async index=>{const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('microsite'));await (index===0?page.locator('.ms-template-restore'):page.locator('.ms-template-card').nth(index-1)).click();const json=await(await response).json();assert(json.ok,JSON.stringify(json));const frame=page.frameLocator('.ms-full-preview iframe');await frame.locator('body[data-museum-artist-site]').waitFor();await frame.locator('body').evaluate(async()=>{if(document.readyState!=='complete')await new Promise(resolve=>window.addEventListener('load',resolve,{once:true}));await document.fonts.ready;});return frame;};
 const geometry=async(target,key,id)=>{
  const hero=target.locator('.artist-hero').first();if(!await hero.count()||!await hero.locator('img').count())return;
  const image=await hero.locator('img').first().boundingBox(),copy=await hero.locator('.artist-copy-stack').boundingBox();
  if(['black','contact-letterbox'].includes(id)||(await hero.boundingBox()).width<=650)assert(image.y+image.height<=copy.y+2,'image above copy');
  else if(id==='about-diptych'&&key==='about')assert(image.y+image.height<=copy.y+2,'paired image above its story');
  else if(id==='about-staggered'&&key==='about')assert(image.x>copy.x,'first studio portrait is on the right');
  else assert(image.x<copy.x,'image is on the left');
 };
 try{
  await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  const original=await read('about');
  for(const key of (process.env.TEMPLATE_PAGES||'home,about,exhibitions,press,contact').split(',')){
   await load(key);await page.getByRole('tab',{name:'Sections',exact:true}).press('ArrowRight');
   check(await page.getByRole('tab',{name:'Templates',exact:true}).getAttribute('aria-selected')==='true','keyboard switches to Templates: '+key);
   check(await page.locator('.ms-template-card,.ms-template-restore').count()===catalogs[key].length+1,'approved miniature layout choices: '+key);
   check(await page.locator('.ms-template-restore').count()===1,'Original is explicitly available: '+key);
   check(await page.locator('.ms-template-mini img').count()===0,'all layout cards use placeholders: '+key);
   check(await page.locator('.ms-template-mini').evaluateAll(nodes=>nodes.every(n=>getComputedStyle(n).backgroundColor==='rgb(255, 255, 255)')),'every layout card is white: '+key);
   await page.screenshot({path:path.join(out,key+'-choices.png')});
   const before=await read(key);await preview(1);await page.getByRole('button',{name:'Cancel',exact:true}).click();assert.deepEqual(await read(key),before);check(await page.locator('[data-testid=changed-count]').innerText()==='0 changes','preview and Cancel leave page unchanged: '+key);
   for(const [index,id] of catalogs[key].entries()){
    const before=await read(key),frame=await preview(index+1);
    check(await frame.locator('body.artist-layout-'+id).count()===1,'real preview uses '+key+'/'+id);
    await geometry(frame,key,id);await page.screenshot({path:path.join(out,key+'-'+id+'-preview.png')});
    await page.getByRole('button',{name:'Phone',exact:true}).click();
    await frame.locator('html').evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    const phoneFit=await frame.locator('html').evaluate(e=>({width:innerWidth,scroll:e.scrollWidth,overflow:[...document.querySelectorAll('body *')].filter(n=>n.getBoundingClientRect().right>innerWidth+1).slice(0,6).map(n=>({class:n.className,width:n.getBoundingClientRect().width,right:n.getBoundingClientRect().right}))}));
    check(phoneFit.scroll<=phoneFit.width,'phone preview fits '+key+'/'+id+' '+JSON.stringify(phoneFit));await page.getByRole('button',{name:'Desktop',exact:true}).click();
    assert.deepEqual(await read(key),before);
    await page.getByRole('button',{name:'Use this layout',exact:true}).click();await page.locator('.ms-page-canvas .artist-layout-'+id).waitFor();
    if(key==='home'&&id==='home-story')check(await page.locator('.ms-page-canvas .artist-work-story').count()>0,'visual story artwork descriptions are present in the editing canvas');
    await geometry(page.locator('.ms-page-canvas'),key,id);
    await page.getByRole('button',{name:'Undo',exact:true}).click();check(await page.locator('[data-testid=changed-count]').innerText()==='0 changes','one Undo restores '+key+'/'+id);
    await page.getByRole('button',{name:'Redo',exact:true}).click();await action('Save draft');await load(key);
    const saved=await read(key);assert.equal(saved.draft.pages[key].root.props.layout,id);assert.deepEqual(contentOnly(saved.draft.pages[key]),contentOnly(original.draft.pages[key]));assert.deepEqual(saved.published,before.published);
    for(const other of Object.keys(before.draft.pages))if(other!==key)assert.deepEqual(saved.draft.pages[other],before.draft.pages[other]);
    check(true,'save/reopen preserves content and other pages, publication unchanged: '+key+'/'+id);
    await action('Publish changes');await publicPage.goto(origin+'/?page=microsite-public&site='+fixture.slug+'&site_page='+key);await publicPage.locator('body.artist-layout-'+id).waitFor();await geometry(publicPage,key,id);
    const published=await read(key);assert.deepEqual(normalized(published.draft),normalized(published.published));assert.equal(published.published.pages[key].root.props.layout,id);check(true,'published layout matches saved draft: '+key+'/'+id);
    for(const img of await publicPage.locator('img').all()){if(!await img.isVisible())continue;await img.locator('..').scrollIntoViewIfNeeded();await img.evaluate(e=>{e.loading='eager';return e.decode();});assert(await img.evaluate(e=>e.naturalWidth>0));}
    check(true,'all published images load: '+key+'/'+id);
    if(id==='panorama'&&key!=='exhibitions')check(await publicPage.locator('.artist-hero .artist-copy-stack h2').evaluateAll(nodes=>nodes.every(e=>getComputedStyle(e).color!==getComputedStyle(e.closest('.artist-hero')).backgroundColor)),'dark-panel headings remain visible: '+key);
    assert.deepEqual(saved.draft.settings,before.draft.settings,'page layout never changes Site design settings');
    const design=await publicPage.locator('body').evaluate(body=>{const css=getComputedStyle(body),header=body.querySelector('.artist-site-header');return {background:css.backgroundColor,font:css.getPropertyValue('--gallery-body').trim(),navigation:body.className.match(/artist-nav-\w+/)?.[0],headerFont:getComputedStyle(header.querySelector('.artist-nav')).fontFamily};});
    check(design.background==='rgb(255, 255, 255)'&&design.navigation==='artist-nav-right','every layout respects the white site and right-hand menu: '+key+'/'+id);
    if(key==='home'&&id==='home-letterbox')check(await publicPage.locator('.artist-page-content>.artist-page-item').evaluateAll(nodes=>nodes.filter(n=>getComputedStyle(n).display!=='none').length)===1,'letterbox Home shows only the opening image');
    if(key==='exhibitions'&&id==='panorama'){
     check(await publicPage.locator('.artist-featured-works').evaluate(e=>getComputedStyle(e.closest('.artist-page-item')).display)==='none','In the gallery omits Selected paintings');
     check(await publicPage.locator('.artist-image').evaluate(e=>getComputedStyle(e).backgroundColor)==='rgba(0, 0, 0, 0)','In the gallery removes the image frame');
    }
    if(key==='contact')check(await publicPage.locator('.artist-contact-form').count()===(id==='folio'?0:1),'contact form behavior matches '+id);
    await publicPage.setViewportSize({width:320,height:700});check(await publicPage.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'public layout fits 320: '+key+'/'+id);
    if(id==='black'){
     check(await publicPage.locator('html').evaluate(e=>e.scrollWidth<=innerWidth),'centered column layout preserves phone fit: '+key);
     check(await publicPage.locator('.artist-menu-toggle').evaluate(e=>getComputedStyle(e).color!==getComputedStyle(document.body).backgroundColor),'phone menu remains visible in the chosen site palette');
     await publicPage.screenshot({path:path.join(out,key+'-column-phone.png'),fullPage:true});
    }await publicPage.setViewportSize({width:1440,height:1000});
    await page.getByRole('tab',{name:'Templates',exact:true}).click();
   }
   await preview(0);await page.getByRole('button',{name:'Use this layout',exact:true}).click();await action('Save draft');await load(key);
   const restored=await read(key),restoredPage=restored.draft.pages[key];assert(!restoredPage.root.props.layout);assert.deepEqual(contentOnly(restoredPage),contentOnly(original.draft.pages[key]));
   for(const baseline of restoredPage.root.props.template_original.sections){const node=restoredPage.content.find(n=>n.props.id===baseline.id);for(const [field,value] of Object.entries(baseline.props))assert.deepEqual(node.props[field],value);}
   await action('Publish changes');check(!(await read(key)).published.pages[key].root.props.layout,'Original layout restores, saves, reopens and publishes: '+key);
  }
  for(const width of [1024,390,320]){
   await page.setViewportSize({width,height:844});await load('about');await page.getByRole('button',{name:width>1000?'Sections & templates':'Edit page',exact:true}).click();await page.getByRole('tab',{name:'Templates',exact:true}).click();
   check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'Templates drawer fits '+width);await page.screenshot({path:path.join(out,'templates-drawer-'+width+'.png')});
   const narrowPreview=await preview(0);check(await narrowPreview.locator('html').evaluate(e=>e.scrollWidth<=innerWidth),'actual preview inside drawer fits '+width);await page.getByRole('button',{name:'Cancel',exact:true}).click();check(await page.getByRole('dialog',{name:'Edit this page'}).count()===1,'cancel returns to drawer '+width);
   await preview(1);await page.getByRole('button',{name:'Use this layout',exact:true}).click();check(await page.getByRole('dialog',{name:'Edit this page'}).count()===0,'apply returns to canvas '+width);
   await page.getByRole('button',{name:'Undo',exact:true}).click();check(await page.locator('[data-testid=changed-count]').innerText()==='0 changes','phone Undo restores saved layout '+width);
  }
  await page.goto(origin+'/?page=microsite&screen=work');check(await page.getByRole('tab',{name:'Templates'}).count()===0&&await page.locator('.ms-work-label input:not([type=hidden])').count()===1,'Work remains menu-name-only');
  assert.deepEqual(errors,[]);
 }catch(error){await page.screenshot({path:path.join(out,'failure.png'),fullPage:true});throw error;}
 finally{fs.writeFileSync(path.join(out,process.env.TEMPLATE_PAGES?'browser-'+process.env.TEMPLATE_PAGES.replaceAll(',','-')+'.json':'browser-results.json'),JSON.stringify({at:new Date().toISOString(),checks,errors},null,2));await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
