const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const origin='http://127.0.0.1:8919',out=path.resolve(__dirname,'../docs/microsite-evidence/design-actions');
if(!process.env.MICROSITE_TEST_EMAIL||!process.env.MICROSITE_TEST_PASSWORD)throw Error('Disposable account required');
(async()=>{
 fs.mkdirSync(out,{recursive:true});const browser=await chromium.launch({headless:true,channel:'chrome'}),checks=[],errors=[],failed=[];
 const check=(ok,label)=>{assert.ok(ok,label);checks.push(label);console.log('PASS '+label);};
 try{
  const context=await browser.newContext({viewport:{width:1440,height:1100}}),page=await context.newPage(),visitor=await browser.newPage({viewport:{width:1440,height:1050}});
  for(const p of [page,visitor]){p.on('pageerror',e=>errors.push(e.message));p.on('requestfailed',r=>{if(!r.failure()?.errorText.includes('ERR_ABORTED'))failed.push(r.url());});p.on('response',r=>{if(r.status()>=500)failed.push(r.url()+': '+r.status());});}
  const publish=()=>page.getByRole('button',{name:'Publish changes',exact:true}),save=()=>page.getByRole('button',{name:'Save as draft',exact:true});
  const submit=async(button,text)=>{await Promise.all([page.waitForNavigation(),button.click()]);await page.getByText(text,{exact:true}).waitFor();};
  await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(process.env.MICROSITE_TEST_EMAIL);await page.locator('[name=password]').fill(process.env.MICROSITE_TEST_PASSWORD);await page.getByRole('button',{name:'Sign in',exact:true}).click();
  await page.goto(origin+'/?page=settings&section=you');const reference=await page.locator('.settings-save .button--primary').evaluate(e=>({background:getComputedStyle(e).backgroundColor,color:getComputedStyle(e).color}));
  await page.goto(origin+'/?page=microsite&screen=design');
  check(await publish().count()===2&&await save().count()===2,'separate Publish changes and Save as draft at both ends');
  const initialSpacing=await page.locator('[name=spacing]').inputValue();await page.locator('[name=spacing]').selectOption(initialSpacing==='roomy'?'tight':'roomy');
  const geometry=await page.evaluate(()=>{const r=s=>document.querySelector(s).getBoundingClientRect();return {intro:r('.ms-design-scope').bottom,actions:r('.ms-design-actions-top').top,actionsBottom:r('.ms-design-actions-top').bottom,header:r('.ms-header-settings').top,right:r('.ms-header-settings').right,buttons:[...document.querySelectorAll('.ms-publish')].map(e=>({right:e.getBoundingClientRect().right,form:e.form?.id,background:getComputedStyle(e).backgroundColor,color:getComputedStyle(e).color}))};});
  check(geometry.actions>geometry.intro&&geometry.actionsBottom<geometry.header,'actions are below introduction and directly above header');
  check(geometry.buttons.every(b=>Math.abs(b.right-geometry.right)<1&&b.form==='microsite-design-form'&&b.background===reference.background&&b.color===reference.color),'right-aligned orange Publish matches native Settings primary action');
  await page.screenshot({path:path.join(out,'publish-current-changes.png')});await page.reload();
  const draftUrl=new URL(await page.locator('[data-design-preview]').first().getAttribute('href'),origin),slug=draftUrl.searchParams.get('site'),publicUrl=origin+'/?page=microsite-public&site='+slug+'&site_page=contact';
  const original=await page.locator('[name=accent]').inputValue(),change=original==='#a15131'?'#9b4521':'#a15131';
  await visitor.goto(publicUrl);const before=await visitor.locator('.artist').evaluate(e=>getComputedStyle(e).getPropertyValue('--gallery-accent').trim());
  await page.locator('[name=accent]').fill(change);
  check(await publish().first().isEnabled()&&(await page.locator('[data-design-status]').first().innerText()).includes('unsaved'),'unsaved design enables Publish with explicit state');
  check(await page.locator('[data-design-preview]').first().getAttribute('aria-disabled')==='true'&&(await page.locator('[data-design-guidance]').first().innerText()).includes('Save as draft first'),'preview explains which snapshot is available');
  await submit(save().first(),'Draft saved. Your published website is unchanged.');await page.reload();
  check(await page.locator('[name=accent]').inputValue()===change&&await publish().first().isEnabled()&&(await page.locator('[data-design-status]').first().innerText()).includes('ready to publish'),'draft persists through refresh and stays ready to publish');
  await visitor.reload();check(await visitor.locator('.artist').evaluate(e=>getComputedStyle(e).getPropertyValue('--gallery-accent').trim())===before,'Save as draft leaves public site unchanged');
  await visitor.goto(new URL(await page.locator('[data-design-preview]').first().getAttribute('href'),origin).href);check(await visitor.locator('.artist').evaluate(e=>getComputedStyle(e).getPropertyValue('--gallery-accent').trim())===change,'private preview shows the saved draft');
  // A second edit is deliberately NOT saved first: the orange button must include it.
  const direct=change==='#b26242'?'#a25c38':'#b26242';await page.locator('[name=accent]').fill(direct);await submit(publish().first(),'Your website changes are published.');
  await page.reload();await visitor.goto(publicUrl);
  check(await page.locator('[name=accent]').inputValue()===direct&&await visitor.locator('.artist').evaluate(e=>getComputedStyle(e).getPropertyValue('--gallery-accent').trim())===direct,'Publish directly saves and publishes current unsaved settings');
  check(await publish().first().isVisible()&&await publish().first().isDisabled()&&(await page.locator('[data-design-status]').first().innerText())==='All changes are published.','Publish stays visible and explains up-to-date state');
  await page.locator('[name=menu_size]').selectOption('larger');await page.locator('[name=menu_size]').selectOption('largest');
  // Restore the value if the fixture had a different baseline; a no-op must not appear dirty.
  await page.reload();const oldSize=await page.locator('[name=header_size]').inputValue();await page.locator('[name=header_size]').selectOption(oldSize==='small'?'large':'small');await page.locator('[name=header_size]').selectOption(oldSize);
  check(await publish().first().isDisabled(),'reverting an edit clears unsaved state');
  const help=page.locator('#microsite-design-form .help-dot');check(await help.count()===21,'all twenty-one design choice groups have native gray help');
  const helpDetails=await help.evaluateAll(es=>es.map(e=>({label:e.getAttribute('aria-label'),body:document.getElementById(e.getAttribute('aria-describedby'))?.textContent,color:getComputedStyle(e).backgroundColor})));
  check(helpDetails.every(h=>h.body&&h.body.length>45&&h.color==='rgb(222, 217, 209)'),'each native help card has choice-specific guidance');
  const dot=page.locator('[data-help-label="About header size"]');await dot.hover();const bubble=page.locator('#'+await dot.getAttribute('aria-describedby'));await bubble.waitFor({state:'visible'});check(await bubble.evaluate(e=>e.classList.contains('is-visible')),'help opens on mouseover');
  await page.waitForFunction(id=>getComputedStyle(document.getElementById(id)).opacity==='1',await dot.getAttribute('aria-describedby'));await page.screenshot({path:path.join(out,'header-size-help.png')});await page.mouse.move(5,5);check(!await bubble.evaluate(e=>e.classList.contains('is-visible')),'help closes on mouse off');await dot.focus();check(await bubble.evaluate(e=>e.classList.contains('is-visible')),'help opens with keyboard focus');await page.keyboard.press('Escape');check(!await bubble.evaluate(e=>e.classList.contains('is-visible')),'Escape closes help');
  await page.locator('.ms-layout-options').scrollIntoViewIfNeeded();await page.locator('.ms-layout-options').screenshot({path:path.join(out,'layout-choices.png')});
  const ratios=await page.locator('.ms-design-preview').evaluateAll(es=>es.map(e=>{const cols=getComputedStyle(e).gridTemplateColumns.split(' ').map(parseFloat);return cols[0]/cols[1];}));
  check(Math.abs(ratios[0]-1.35)<.02&&Math.abs(ratios[1]-1)<.02,'layout previews use the real public image/text proportions');
  check((await page.locator('.ms-layout-allocation').allTextContents()).join('|')==='Image · 58%|Text · 42%|Image · 50%|Text · 50%','previews label their different space allocations');
  check(await page.locator('.ms-layout-image img').evaluateAll(es=>es.every(e=>e.complete&&e.naturalWidth>0&&getComputedStyle(e).objectFit==='contain')),'preview artwork loads without cropping');
  await page.locator('[name=accent]').fill(original);await submit(save().last(),'Draft saved. Your published website is unchanged.');await submit(publish().last(),'Your website changes are published.');check(await publish().last().isDisabled(),'bottom draft and publish actions work and restore fixture colour');
  await page.evaluate(()=>scrollTo(0,0));await page.screenshot({path:path.join(out,'design-actions-top.png')});await page.locator('.ms-design-actions-bottom').scrollIntoViewIfNeeded();await page.screenshot({path:path.join(out,'design-actions-bottom.png')});
  await page.getByRole('button',{name:'Page help',exact:true}).click();await page.getByText('The orange button stays visible; when all changes are published it is inactive until you make a change.',{exact:false}).waitFor();check(true,'Page help explains current Publish and Save as draft workflow');await page.screenshot({path:path.join(out,'page-help.png')});
  await page.goto(origin+'/?page=microsite&screen=design');await page.setViewportSize({width:1024,height:900});check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'desktop design controls fit narrower shell');await page.screenshot({path:path.join(out,'design-1024.png')});
  await page.setViewportSize({width:390,height:844});check(await page.locator('.ms-desktop-note a').isVisible()&&await publish().first().isHidden(),'phone retains saved preview without inaccessible design actions');
  check(errors.length===0&&failed.length===0,'no JavaScript errors or failed requests');fs.writeFileSync(path.join(out,'result.json'),JSON.stringify({at:new Date().toISOString(),checks,geometry,ratios,helpDetails,errors,failed},null,2));
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
