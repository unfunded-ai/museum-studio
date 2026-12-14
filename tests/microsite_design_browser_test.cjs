/* Real local Site design form → saved draft → every public page → publication. */
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const headers={};
const origin='http://127.0.0.1:8919';
if(!process.env.MICROSITE_TEST_EMAIL||!process.env.MICROSITE_TEST_PASSWORD)throw Error('Supply a disposable local visual fixture account.');
const out=path.resolve(__dirname,'../docs/microsite-evidence/unified-design');fs.mkdirSync(out,{recursive:true});
(async()=>{const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});const errors=[],failures=[],results=[];let checks=0;
const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
const observe=p=>{p.on('pageerror',e=>errors.push(e.message));p.on('requestfailed',r=>failures.push(r.url()));};
try{
 const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage();observe(page);
 await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(process.env.MICROSITE_TEST_EMAIL);await page.locator('[name=password]').fill(process.env.MICROSITE_TEST_PASSWORD);await page.getByRole('button',{name:'Sign in',exact:true}).click();
 await page.goto(origin+'/?page=microsite&screen=design');
 check(await page.getByRole('button',{name:/Use .*style/}).count()===0,'Site design has no import or competing style source');
 check(await page.locator('[name=content_width]').count()===0,'artists have no content-width control');
 check(await page.locator('[name=heading_font] option').count()===12&&await page.locator('[name=body_font] option').count()===12,'twelve fonts available for headings and body');
 check(await page.locator('.ms-button-choice').count()===8&&await page.locator('.ms-button-demo').count()===8,'eight button styles have graphical choices');
 await page.locator('[name=link_tone]').fill('#ffffff');
 check((await page.locator('[data-link-contrast]').textContent()).includes('Low contrast'),'hex link colour gives a live readability hint');
 for(const font of ['Inter','Helvetica','DM Sans','Manrope','Georgia','Newsreader','Libre Baskerville','Cormorant Garamond','Outfit','Source Sans 3','Lora','Playfair Display']){
  await page.locator('[name=heading_font]').selectOption(font);
  check((await page.locator('[data-font-sample=heading_font]').evaluate(e=>getComputedStyle(e).fontFamily)).includes(font),'font sample updates for '+font);
  if(!['Georgia','Helvetica'].includes(font))check(await page.evaluate(async family=>(await document.fonts.load('32px "'+family+'"')).length>0,font),'web font actually loads: '+font);
 }
 for(const [key,value]of Object.entries({heading_font:'Inter',body_font:'Inter',palette:'white',accent:'#7a8a76',link_tone:'#52654d',heading_size:'medium',body_size:'medium',header_size:'medium',spacing:'roomy',columns:'3',button_style:'solid'})){const field=page.locator('[name='+key+']');if(key==='button_style'||key==='navigation_alignment')await page.locator('[name='+key+'][value='+value+']').check();else if(key==='accent'||key==='link_tone')await field.fill(value);else await field.selectOption(value);};
 await page.getByRole('button',{name:'Save as draft',exact:true}).first().click();await page.getByText('Draft saved. Your published website is unchanged.',{exact:true}).waitFor();
 if(await page.getByRole('button',{name:'Publish changes',exact:true}).first().isEnabled()){await page.getByRole('button',{name:'Publish changes',exact:true}).first().click();await page.getByText('Your website changes are published.',{exact:true}).waitFor();}
 const preview=await page.getByRole('link',{name:'Preview your website',exact:true}).first().getAttribute('href');const slug=new URL(preview,origin).searchParams.get('site');
 const anon=await browser.newContext({viewport:{width:1440,height:1000}}),visitor=await anon.newPage();observe(visitor);
 const publicUrl=type=>origin+'/?page=microsite-public&site='+encodeURIComponent(slug)+'&site_page='+type;
 await visitor.goto(publicUrl('work'));const baseline=await visitor.locator('body').evaluate(e=>getComputedStyle(e).getPropertyValue('--gallery-heading').trim());
 for(const [key,value]of Object.entries({heading_font:'Georgia',body_font:'Georgia',palette:'paper',accent:'#8a7966',link_tone:'#485e6a',heading_size:'large',body_size:'large',header_size:'large',spacing:'normal',columns:'2',button_style:'outlined',navigation_alignment:'right'})){const field=page.locator('[name='+key+']');if(key==='button_style'||key==='navigation_alignment')await page.locator('[name='+key+'][value='+value+']').check();else if(key==='accent'||key==='link_tone')await field.fill(value);else await field.selectOption(value);};
 await page.getByRole('button',{name:'Save as draft',exact:true}).first().click();await page.getByText('Draft saved. Your published website is unchanged.',{exact:true}).waitFor();await page.reload();
 check(await page.locator('[name=heading_font]').inputValue()==='Georgia'&&await page.locator('[name=columns]').inputValue()==='2','design form persists after refresh');
 await visitor.reload();check(await visitor.locator('body').evaluate(e=>getComputedStyle(e).getPropertyValue('--gallery-heading').trim())===baseline,'saved design stays private until publication');
 const draftUrl=new URL(await page.getByRole('link',{name:'Preview your website',exact:true}).first().getAttribute('href'),origin).href;
 const draft=await context.newPage();observe(draft);await draft.goto(draftUrl);
 check((await draft.locator('.artist-page-title').evaluate(e=>getComputedStyle(e).fontFamily)).includes('Georgia'),'signed preview uses the saved global heading font');
 for(const type of ['home','work','about','exhibitions','contact']){
  const url=new URL(draftUrl);url.searchParams.set('site_page',type);await draft.goto(url.href);
  const style=await draft.locator('body').evaluate(e=>{const s=getComputedStyle(e);return {heading:s.getPropertyValue('--gallery-heading').trim(),body:s.fontFamily,background:s.backgroundColor,width:s.getPropertyValue('--gallery-max-width').trim(),columns:s.getPropertyValue('--gallery-columns').trim(),link:s.getPropertyValue('--gallery-link').trim(),accent:s.getPropertyValue('--gallery-accent').trim()};});
  check(style.heading==='Georgia'&&style.body.includes('Georgia')&&style.background==='rgb(243, 235, 222)'&&style.width==='1200px'&&style.columns==='2'&&style.link==='#485e6a'&&style.accent==='#8a7966','one saved design and independent link colour govern '+type);
 }
 await page.getByRole('button',{name:'Publish changes',exact:true}).first().click();await page.getByText('Your website changes are published.',{exact:true}).waitFor();
 for(const type of ['home','work','about','exhibitions','contact']){
  await visitor.goto(publicUrl(type));check((await visitor.locator('.artist-page-title').evaluate(e=>getComputedStyle(e).fontFamily)).includes('Georgia'),'published design reaches '+type);
  for(const width of [1440,390]){await visitor.setViewportSize({width,height:1000});await visitor.evaluate(()=>document.fonts.ready);await visitor.screenshot({path:path.join(out,type+'-'+width+'.png'),fullPage:false});check(await visitor.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'no overflow '+type+' '+width);const geometry=await visitor.locator('.artist-header').evaluate(el=>{const box=el.getBoundingClientRect(),name=el.querySelector('.artist-name');return {top:box.top,height:box.height,nameSize:getComputedStyle(name).fontSize};});
  if(headers[width])check(JSON.stringify(geometry)===JSON.stringify(headers[width]),'uniform header '+type+' '+width);else headers[width]=geometry;
  if(type!=='home')check(await visitor.locator('.artist-page-title').evaluate(el=>el.getBoundingClientRect().top>document.querySelector('.artist-header').getBoundingClientRect().bottom),'headline below header '+type+' '+width);
  results.push({page:type,width,header:geometry});}
 }
 await visitor.goto(publicUrl('work'));await visitor.locator('a.gallery-work').first().click();await visitor.waitForLoadState('load');await visitor.evaluate(()=>document.fonts.ready);
 check((await visitor.locator('.store-copy h1').evaluate(e=>getComputedStyle(e).fontFamily)).includes('Georgia'),'canonical artwork detail follows the same heading font');
 check(await visitor.locator('body').evaluate(e=>getComputedStyle(e).backgroundColor)==='rgb(243, 235, 222)','artwork detail follows the same palette');
 for(const width of [1440,390,320]){await visitor.setViewportSize({width,height:1000});await visitor.screenshot({path:path.join(out,'artwork-'+width+'.png'),fullPage:false});check(await visitor.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'no artwork overflow '+width);}
 await page.goto(origin+'/?page=gallery');const workLink=await page.getByRole('link',{name:'Preview this page',exact:true}).getAttribute('href');
 check(workLink.includes('public-gallery')&&workLink.includes('preview=1'),'View gallery opens the public Work page');
 check(errors.length===0&&failures.length===0,'no JavaScript errors or failed requests');
 fs.writeFileSync(path.join(out,'result.json'),JSON.stringify({at:new Date().toISOString(),checks,results,errors,failures,scope:'Disposable local visual account; no production, email or payment'},null,2));
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
