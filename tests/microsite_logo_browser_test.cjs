/* Actual local upload, draft/publication and hostile-input boundaries. Synthetic account only. */
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const origin='http://127.0.0.1:8919',out=path.resolve(__dirname,'../docs/microsite-evidence/header-logo');fs.mkdirSync(out,{recursive:true});
if(!process.env.MICROSITE_TEST_EMAIL||!process.env.MICROSITE_TEST_PASSWORD)throw Error('A disposable visual account is required.');
(async()=>{
 const browser=await chromium.launch({headless:true,channel:process.env.PLAYWRIGHT_CHANNEL||'chrome'}),errors=[],failures=[],checks=[];
 const check=(ok,label)=>{assert.ok(ok,label);checks.push(label);console.log('PASS '+label);};
 try{
  const owner=await browser.newContext({viewport:{width:1440,height:1050}}),anon=await browser.newContext(),page=await owner.newPage(),visitor=await anon.newPage();
  for(const p of [page,visitor]){p.on('pageerror',e=>errors.push(e.message));p.on('requestfailed',r=>failures.push(r.url()));}
  await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(process.env.MICROSITE_TEST_EMAIL);await page.locator('[name=password]').fill(process.env.MICROSITE_TEST_PASSWORD);await page.getByRole('button',{name:'Sign in',exact:true}).click();
  const submit=async(name,message)=>{await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:name==='Save draft'?'Save as draft':name,exact:true}).first().click()]);await page.getByText(message,{exact:true}).waitFor();};
  const getBoot=async()=>{await page.goto(origin+'/?page=microsite&screen=about');return JSON.parse(await page.locator('#microsite-editor-data').textContent());};
  let boot=await getBoot();const original=structuredClone(boot.site.draft),slug=boot.site.slug;
  const api=async(draft,action='save',csrf=boot.csrf,revision=boot.site.revision)=>{const r=await owner.request.post(new URL(boot.endpoint,origin).href,{data:{csrf,revision,action,mode:'desktop',site_page:'about',draft}});return {status:r.status(),body:await r.json()};};
  const baseline=structuredClone(original);baseline.settings.header='name';baseline.settings.logo=null;
  let result=await api(baseline,'publish');check(result.status===200,'name baseline published in disposable account');boot.site=result.body.site;
  await page.goto(origin+'/?page=microsite&screen=design');
  check(await page.locator('.ms-menu-choice').count()===3,'three graphical menu positions including centered');
  check(await page.locator('[name=header][value=name]').isChecked(),'name is default without a logo');
  await page.locator('[name=header_size]').selectOption('small');
  const small=await page.locator('.ms-header-live [data-header-name]').evaluate(e=>getComputedStyle(e).fontSize);
  await page.locator('[name=header_size]').selectOption('large');
  const large=await page.locator('.ms-header-live [data-header-name]').evaluate(e=>getComputedStyle(e).fontSize);
  check(parseFloat(large)>parseFloat(small),'live artist-name preview responds to header size');
  await page.locator('[name=heading_font]').selectOption('Lora');
  check(await page.locator('.ms-header-live [data-header-name]').evaluate(e=>getComputedStyle(e).fontFamily.includes('Lora')),'live header preview responds to chosen font');
  await page.locator('[name=navigation_alignment][value=center]').check();
  check(await page.locator('.ms-header-live').evaluate(e=>e.classList.contains('artist-nav-center')),'centered menu choice updates live preview');
  const data=await page.evaluate(()=>{const c=document.createElement('canvas');c.width=1000;c.height=200;const g=c.getContext('2d');g.fillStyle='#202a25';g.font='500 120px Georgia';g.fillText('SG',0,142);g.fillStyle='#ab6547';g.fillRect(207,44,3,104);g.fillStyle='#202a25';g.font='36px Arial';g.fillText('STUDIO',248,118);return c.toDataURL('image/png');});
  const logo=Buffer.from(data.split(',')[1],'base64');
  await page.locator('[name=logo_file]').setInputFiles({name:'studio-logo.png',mimeType:'image/png',buffer:logo});
  check(await page.locator('[name=header][value=logo]').isChecked(),'choosing a file selects logo and updates layout samples');
  await page.locator('[name=navigation_alignment][value=right]').check();await page.locator('[name=header_size]').selectOption('medium');
  await submit('Save draft','Draft saved. Your published website is unchanged.');
  await page.reload();check(await page.locator('.ms-saved-logo img').evaluate(i=>i.complete&&i.naturalWidth>0),'uploaded logo survives refresh');
  const ownerLogo=new URL(await page.locator('.ms-saved-logo img').getAttribute('src'),origin),asset=ownerLogo.searchParams.get('asset');
  const publicLogo=new URL(ownerLogo);publicLogo.searchParams.delete('draft');
  let response=await anon.request.get(publicLogo.href);check(response.status()===404,'saved draft logo not served publicly');
  response=await anon.request.get(ownerLogo.href);check(response.status()===403,'draft logo requires owner authorization');
  response=await owner.request.get(ownerLogo.href);const image=await response.body();check(response.status()===200&&response.headers()['content-type']==='image/png'&&response.headers()['x-content-type-options']==='nosniff'&&image.slice(0,8).equals(Buffer.from([137,80,78,71,13,10,26,10])),'approved PNG served with explicit image security headers');
  const cross=new URL(ownerLogo);cross.searchParams.set('site','alex-rowan');check((await owner.request.get(cross.href)).status()===403,'foreign owner cannot read another studio draft logo');
  await page.locator('.ms-header-settings').screenshot({path:path.join(out,'header-controls.png')});
  const preview=new URL(await page.getByRole('link',{name:'Preview your website',exact:true}).first().getAttribute('href'),origin);
  await visitor.goto(preview.href);check(await visitor.locator('.artist-logo').evaluate(i=>i.complete&&i.naturalWidth>0),'signed preview displays the unpublished logo');
  const signedLogo=new URL(await visitor.locator('.artist-logo').getAttribute('src'),origin);signedLogo.searchParams.set('site_preview','invalid');check((await anon.request.get(signedLogo.href)).status()===403,'forged logo preview token rejected');
  boot=await getBoot();const revision=boot.site.revision;
  // Attacks below use real API/form boundaries, not browser mocks.
  for(const [label,mutate] of [
   ['script in body',d=>{d.pages.about.content=[{type:'Text',props:{id:'attack',heading:'',body:'<script>window.__attacked=1</script>'}}];}],
   ['event handler in image text',d=>{d.pages.about.content=[{type:'Image',props:{id:'attack',media:null,alt:'<img src=x onerror=alert(1)>',caption:''}}];}],
   ['unapproved HTML section',d=>{d.pages.about.content=[{type:'HTML',props:{id:'attack',html:'<script>1</script>'}}];}],
   ['CSS injection in colour',d=>{d.settings.accent='#fff; background:url(https://evil.test)';}],
   ['foreign or missing logo',d=>{d.settings.logo='a'.repeat(32);}],
   ['prototype field',d=>{d.pages.about.content=[{type:'Text',props:{id:'attack',body:'',heading:'',constructor:{prototype:{polluted:true}}}}];}]
  ]){const attack=structuredClone(boot.site.draft);mutate(attack);result=await api(attack);check(result.status===422,label+' rejected by server');}
  check((await api(boot.site.draft,'save','bad-csrf')).status===419,'forged save CSRF rejected');
  check((await api(boot.site.draft,'save',boot.csrf,revision-1)).status===409,'stale save rejected');
  const formUrl=origin+'/?page=microsite&screen=design';
  response=await owner.request.post(formUrl,{multipart:{csrf_token:boot.csrf,revision:String(revision),action:'design',logo_file:{name:'logo.png',mimeType:'image/png',buffer:Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')}}});
  check((await response.text()).includes('Choose a valid PNG, JPEG or WebP image'),'SVG disguised as PNG rejected by actual upload');
  boot=await getBoot();check(boot.site.revision===revision&&boot.site.draft.settings.logo===asset,'rejected attacks preserve saved draft and logo');
  const literal=structuredClone(boot.site.draft);literal.pages.about.content=[{type:'Text',props:{id:'literal',heading:'Plain text',body:'&lt;img src=x onerror="window.__attacked=1"&gt; "quoted"'}}];
  result=await api(literal);check(result.status===200,'encoded markup remains allowed as literal text');boot.site=result.body.site;
  await visitor.goto(new URL(result.body.preview_url,origin).href);check(await visitor.locator('.artist-text').innerText().then(t=>t.includes('&lt;img'))&&!await visitor.evaluate(()=>window.__attacked),'encoded markup displayed as text, never executed');
  const restore=structuredClone(boot.site.draft);restore.pages=original.pages;result=await api(restore,'publish');check(result.status===200,'logo published with preserved original page content');boot.site=result.body.site;
  response=await anon.request.get(publicLogo.href);check(response.status()===200,'published logo accessible anonymously');
  const publicUrl=type=>origin+'/?page=microsite-public&site='+encodeURIComponent(slug)+'&site_page='+type;
  for(const width of [1440,390,320]){
   await visitor.setViewportSize({width,height:1000});const metrics=[];
   for(const type of ['home','work','about','exhibitions','contact']){
    await visitor.goto(publicUrl(type));await visitor.locator('.artist-logo').waitFor();
    metrics.push(await visitor.locator('.artist-header').evaluate(h=>{const i=h.querySelector('.artist-logo'),box=i.getBoundingClientRect(),s=getComputedStyle(i);return {header:h.getBoundingClientRect().height,w:box.width,h:box.height,fit:s.objectFit,loaded:i.complete&&i.naturalWidth>0,overflow:document.documentElement.scrollWidth>innerWidth};}));
    if(['home','work'].includes(type))await visitor.screenshot({path:path.join(out,type+'-'+width+'.png'),fullPage:true});
   }
   check(metrics.every(m=>m.loaded&&!m.overflow&&m.w<=220&&m.h===40&&m.fit==='contain'),'bounded proportional logo on all five pages at '+width);
   check(new Set(metrics.map(m=>m.header)).size===1,'same header height across pages at '+width);
  }
  await visitor.goto(publicUrl('work'));const art=await visitor.locator('.gallery-work').first().getAttribute('href');await visitor.goto(new URL(art,origin).href);check(await visitor.locator('.artist-logo').evaluate(i=>i.complete&&i.naturalWidth>0),'artwork detail inherits published logo');
  await getBoot();check(await page.locator('.ms-editor-preview .artist-logo,.ms-editor-canvas .artist-logo,.artist .artist-logo').first().evaluate(i=>i.complete&&i.naturalWidth>0),'editor displays saved logo');
  await page.goto(formUrl);await page.locator('[name=navigation_alignment][value=left]').check();await submit('Save draft','Draft saved. Your published website is unchanged.');
  const leftPreview=await page.getByRole('link',{name:'Preview your website',exact:true}).first().getAttribute('href');await visitor.setViewportSize({width:1440,height:1000});await visitor.goto(new URL(leftPreview,origin).href);check(await visitor.locator('body').evaluate(b=>b.classList.contains('artist-nav-left')),'menu beside identity choice reaches preview');
  await submit('Remove logo','Draft saved. Your published website is unchanged.');check(await page.locator('[name=header][value=name]').isChecked(),'remove logo returns draft to artist name without a permanent-deletion warning');
  check((await anon.request.get(publicLogo.href)).status()===200,'draft logo removal leaves live logo unchanged');
  await submit('Publish changes','Your website changes are published.');check((await anon.request.get(publicLogo.href)).status()===404,'publishing removal revokes public logo access');
  // Finish with the visible logo example restored, using a fresh real upload.
  await page.locator('[name=logo_file]').setInputFiles({name:'studio-logo.png',mimeType:'image/png',buffer:logo});await page.locator('[name=navigation_alignment][value=center]').check();await submit('Save draft','Draft saved. Your published website is unchanged.');await submit('Publish changes','Your website changes are published.');
  await page.locator('.ms-header-settings').screenshot({path:path.join(out,'header-controls-centered.png')});
  for(const width of [1440,390,320]){
   await visitor.setViewportSize({width,height:1000});const metrics=[];
   for(const type of ['home','work','about','exhibitions','contact']){
    await visitor.goto(publicUrl(type));metrics.push(await visitor.locator('.artist-header').evaluate(h=>{const n=h.querySelector('.artist-nav').getBoundingClientRect(),i=h.querySelector('.artist-logo').getBoundingClientRect(),r=h.getBoundingClientRect();return {height:r.height,centered:Math.abs((i.x+i.width/2)-(r.x+r.width/2))<1&&Math.abs((n.x+n.width/2)-(r.x+r.width/2))<1,above:i.bottom<=n.top,overflow:document.documentElement.scrollWidth>innerWidth};}));
   }
   check(metrics.every(m=>m.centered&&m.above&&!m.overflow)&&new Set(metrics.map(m=>m.height)).size===1,'centered logo above centered menu, uniform across pages at '+width);
   await visitor.screenshot({path:path.join(out,'centered-contact-'+width+'.png'),fullPage:true});
  }
  await page.goto(origin+'/?page=microsite');check(await page.evaluate(()=>document.querySelector('.ms-setup').getBoundingClientRect().bottom<document.querySelector('.ms-list').getBoundingClientRect().top),'Website setup cards appear above editable pages');await page.screenshot({path:path.join(out,'website-pages.png'),fullPage:true});
  check(errors.length===0,'no browser JavaScript errors');check(failures.length===0,'no failed browser requests');
  fs.writeFileSync(path.join(out,'result.json'),JSON.stringify({at:new Date().toISOString(),checks,errors,failures,scope:'local synthetic account only'},null,2));
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
