// Reset option (owner rule, 5 Oct 2026). On every screen of every design the Templates list offers that design's own page first,
// the artist can ruin the page with another template and come back with Reset, and the pictures and words never change.
// Runs against the disposable acceptance fixture:
//   WEBSITE_TESTS=microsite_design_reset_browser_test.cjs php tests/website_editor_acceptance_fixture.php
// The pages each design starts with are read from the editor itself, so this test names no design's layout.
const assert=require('node:assert/strict'),fs=require('node:fs');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
if(!process.env.MICROSITE_QA_FIXTURE)throw Error('Set MICROSITE_QA_FIXTURE to the disposable local fixture JSON');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8').replace(/^﻿/,''));
assert.equal(fixture.origin,'http://127.0.0.1:8919');const origin=fixture.origin;
const SCREENS=(process.env.RESET_SCREENS||'home,about,exhibitions,press,contact').split(',');
// Original gallery comes last so that every design, including the one a new website starts with, is chosen for real.
const DESIGNS=(process.env.RESET_DESIGNS||'rowan,editorial,nocturne,panorama,classic').split(',');
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});
 const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage();
 page.setDefaultTimeout(15000);
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 let checks=0;const check=(ok,label)=>{assert(ok,label);checks++;console.log('PASS '+label);};
 try{
  await page.goto(origin+'/?page=login');
  await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  const openDesign=async()=>{await page.goto(origin+'/?page=microsite&screen=design');await page.locator('details.ms-design-accordion').first().waitFor();await page.evaluate(()=>document.querySelectorAll('#microsite-design-form details, details.ms-preset-accordion, details.ms-design-accordion').forEach(d=>d.open=true));};
  const bootOf=()=>page.evaluate(()=>JSON.parse(document.getElementById('microsite-editor-data').textContent));
  const preview=async locator=>{
   const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('microsite'));
   await locator.click();const json=await(await response).json();assert(json.ok,JSON.stringify(json).slice(0,300));
   const frame=page.frameLocator('.ms-full-preview iframe');await frame.locator('body[data-museum-artist-site]').waitFor();return frame;
  };
  const canvasLayout=()=>page.evaluate(()=>{const found=document.querySelector('.ms-page-canvas [class*=artist-layout-]');return found?(found.className.match(/artist-layout-[\w-]+/)||[''])[0]:'';});
  const canvasWords=()=>page.evaluate(()=>document.querySelector('.ms-page-canvas').innerText.replace(/\s+/g,' ').trim());
  for(const design of DESIGNS){
   await openDesign();
   const card=page.locator('button[data-site-design='+design+']');
   const designName=(await card.innerText()).replace(/\s+/g,' ');
   if(await card.getAttribute('data-current-design')!=='true'){await card.click();await Promise.all([page.waitForNavigation(),page.locator('.ms-save-draft').first().click()]);}
   for(const screen of SCREENS){
    const label=design+' / '+screen;
    await page.goto(origin+'/?page=microsite&screen='+screen);await page.locator('.ms-page-canvas .artist').waitFor();
    const boot=await bootOf();
    check(boot.design&&boot.design.key===design,label+': the editor knows which design the website uses');
    check(typeof boot.design.layouts[screen]==='string'&&boot.design.layouts[screen].length>0,label+': the design says which page it starts this screen with');
    check(designName.includes(boot.design.name),label+': the design is called what the chooser calls it');
    const resetId=boot.design.layouts[screen];
    check(boot.site.draft.pages[screen].root.props.layout===resetId,label+': choosing the design gave this screen that page, and trying templates saves nothing');
    await page.getByRole('tab',{name:'Templates',exact:true}).click();await page.locator('.ms-template-choices').waitFor();
    const list=await page.evaluate(()=>{
     const box=document.querySelector('.ms-template-choices'),buttons=[...box.children].filter(e=>e.tagName==='BUTTON');
     return {firstIsReset:buttons[0]&&buttons[0].classList.contains('ms-template-reset'),resets:box.querySelectorAll('.ms-template-reset').length,
      resetText:buttons[0]?buttons[0].innerText.replace(/\s+/g,' '):'',resetTag:(box.querySelector('.ms-template-reset-tag')||{}).innerText||'',resetPicture:!!box.querySelector('.ms-template-reset .ms-template-mini'),
      cardNames:[...box.querySelectorAll('.ms-template-card .ms-template-caption strong')].map(e=>e.innerText.trim()).filter(Boolean),cards:box.querySelectorAll('.ms-template-card').length,
      restore:box.querySelectorAll('.ms-template-restore').length,restoreText:(box.querySelector('.ms-template-restore')||{}).innerText||''};
    });
    check(list.firstIsReset&&list.resets===1,label+': the Reset card is first, and there is one');
    check(list.resetTag.toLowerCase()==='reset'&&list.resetText.includes(boot.design.name+' page')&&list.resetText.includes('Your pictures and words stay.'),label+': it is named after the design and says the pictures and words stay');
    check(list.resetPicture,label+': it shows a small picture of the page');
    check(list.cardNames.length>=2&&!list.cardNames.some(name=>list.resetText.includes(name+'. Back to the page')),label+': a design page that is also a template is not shown twice');
    check(list.cards>=2&&list.restore===1&&/before templates|default layout/i.test(list.restoreText),label+': the other templates and the way back to your layout from before templates are still there');
    // Ruin the page with another template.
    const words=await canvasWords();
    await preview(page.locator('.ms-template-card').first());
    await page.getByRole('button',{name:'Use this layout',exact:true}).click();await page.waitForTimeout(400);
    const ruined=await canvasLayout();
    check(ruined!==''&&ruined!=='artist-layout-'+resetId,label+': another template changes the page ('+ruined+')');
    // Put it back with Reset.
    const tab=page.getByRole('tab',{name:'Templates',exact:true});if(await tab.getAttribute('aria-selected')!=='true')await tab.click();
    const frame=await preview(page.locator('.ms-template-reset'));
    check(await frame.locator('body.artist-layout-'+resetId).count()===1,label+': the Reset preview is the design page ('+resetId+')');
    await page.getByRole('button',{name:'Use this layout',exact:true}).click();await page.waitForTimeout(400);
    check(await canvasLayout()==='artist-layout-'+resetId,label+': Reset puts the design page back');
    check(await canvasWords()===words,label+': every word and picture caption is exactly as before');
   }
  }
  assert.deepEqual(errors,[],'no page errors: '+errors.join(' | '));
  console.log('PASS microsite_design_reset_browser_test: '+checks+' checks');
 }finally{await browser.close();}
})().catch(e=>{console.error(e&&e.stack||e);process.exit(1);});
