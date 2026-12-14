// No design gets special treatment (owner rule, 5 Oct 2026).
// The website builder offers exactly the same switches whichever design is chosen. A design only SUGGESTS where
// a switch starts. What the artist saves is what the website shows, in every design.
// Runs against the disposable acceptance fixture:
//   WEBSITE_TESTS=microsite_theme_parity_browser_test.cjs php tests/website_editor_acceptance_fixture.php
const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
if(!process.env.MICROSITE_QA_FIXTURE)throw Error('Set MICROSITE_QA_FIXTURE to the disposable local fixture JSON');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8').replace(/^﻿/,''));
assert.equal(fixture.origin,'http://127.0.0.1:8919');const origin=fixture.origin;
const out=process.env.THEME_PARITY_OUT||fs.mkdtempSync(path.join(os.tmpdir(),'theme-parity-'));
// Original gallery comes last so that every design, including the one a new website starts with, is chosen for real.
const DESIGNS=['rowan','editorial','nocturne','panorama','classic'];
const SWITCHES=['sticky_header','show_footer','contact_socials'];
const ALL_SWITCHES=[...SWITCHES,'show_page_headings'];
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});
 const context=await browser.newContext({viewport:{width:1440,height:900}}),page=await context.newPage();
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 try{
  await page.goto(origin+'/?page=login');
  await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  const openDesign=async()=>{
   await page.goto(origin+'/?page=microsite&screen=design');
   await page.locator('details.ms-design-accordion').first().waitFor();
   await page.evaluate(()=>document.querySelectorAll('#microsite-design-form details, details.ms-preset-accordion, details.ms-design-accordion').forEach(d=>d.open=true));
  };
  const switches=()=>page.evaluate(names=>Object.fromEntries(names.map(n=>[n,document.querySelector('input[name='+n+']').checked])),ALL_SWITCHES);
  const flip=name=>page.locator('label.set-toggle:has(input[name='+name+']) .set-toggle-track').click();
  const save=()=>Promise.all([page.waitForNavigation(),page.locator('.ms-save-draft').first().click()]);
  const signature=()=>page.evaluate(()=>({
   controls:[...new Set([...document.querySelectorAll('input[name],select[name],textarea[name]')].filter(e=>!e.name.startsWith('csrf')).map(e=>e.name+':'+(e.type||e.tagName.toLowerCase())))].sort(),
   sections:[...document.querySelectorAll('summary h2')].map(e=>e.textContent.trim()),
   helpCards:document.querySelectorAll('.help-dot').length
  }));
  const previewLook=async(href,name)=>{
   const u=new URL(href);u.searchParams.set('site_page',name);await page.goto(u.toString());await page.locator('header.artist-header').waitFor();
   return page.evaluate(()=>({
    sticky:document.body.classList.contains('artist-header-sticky'),
    footer:!!document.querySelector('footer.artist-footer:not(.artist-footer-credit-only)'),
    footerSocials:document.querySelectorAll('footer.artist-footer .artist-socials a').length,
    contactSocials:document.querySelectorAll('.artist-contact-socials a').length,
    menu:[...document.querySelectorAll('#artist-site-menu a')].map(a=>a.textContent.trim())
   }));
  };
  // The footer preview in the builder must say what the website will show.
  const footerPreview=()=>page.evaluate(()=>({
   off:document.querySelector('.ms-footer-live').classList.contains('is-off'),
   note:!document.querySelector('[data-footer-off-note]').hidden,
   links:[...document.querySelectorAll('.ms-footer-live [data-social-preview]')].filter(e=>!e.hidden).length
  }));
  const checkPreview=async(label,on,handles)=>{
   const p=await footerPreview();
   assert.equal(p.off,!on.show_footer,label+': the footer preview is dimmed only when the footer is off');
   assert.equal(p.note,!on.show_footer,label+': the footer preview says so when the footer is off');
   assert.equal(p.links>0,handles>0&&!on.contact_socials,label+': the footer preview drops the links the artist moved to Contact');
  };
  let firstSignature=null;
  for(const design of DESIGNS){
   await openDesign();
   const card=page.locator('button[data-site-design="'+design+'"]');
   assert.equal(await card.count(),1,design+' has a design card');
   const suggestion=JSON.parse(await card.getAttribute('data-design-settings'));
   for(const key of ALL_SWITCHES)assert.equal(typeof suggestion[key],'boolean',design+' suggests a starting position for '+key);
   assert.notEqual(await card.getAttribute('data-current-design'),'true',design+' is not the design already in use, so choosing it is a real change');
   await card.click();
   const started=await switches();
   for(const key of ALL_SWITCHES)assert.equal(started[key],suggestion[key],design+' starts '+key+' where the design suggests');
   // The artist overrides every suggestion, whichever design it is.
   const want={};
   for(const key of SWITCHES){await flip(key);want[key]=!started[key];}
   const handles=await page.locator('[data-social-field]').evaluateAll(els=>els.filter(e=>e.value.trim()).length);
   assert(handles>0,'the sample website has social links to show');
   await checkPreview(design+' (before saving)',{...started,...want},handles);
   await save();
   await openDesign();
   const saved=await switches();
   await checkPreview(design+' (after saving)',saved,handles);
   for(const key of SWITCHES)assert.equal(saved[key],want[key],design+': the saved '+key+' choice wins over the design suggestion');
   // The builder looks and offers the same in every design: same controls, same sections, same (?) cards.
   const sig=await signature();
   if(!firstSignature)firstSignature=sig;
   assert.deepEqual(sig,firstSignature,design+' offers exactly the same builder controls as '+DESIGNS[0]);
   for(const key of ALL_SWITCHES)assert.equal(await page.locator('label.set-toggle:has(input[name='+key+']) .help-dot').count(),1,design+': '+key+' has its (?) card');
   // What the website shows follows the saved choice.
   const href=new URL(await page.locator('.global-preview-button').first().getAttribute('href'),page.url()).toString();
   const work=await previewLook(href,'work');
   assert(work.menu.includes('Contact'),design+' keeps Contact in its menu for this check');
   assert.equal(work.sticky,want.sticky_header,design+': header at the top follows the switch');
   assert.equal(work.footer,want.show_footer,design+': footer follows the switch');
   assert.equal(work.footerSocials>0,want.show_footer&&!want.contact_socials,design+': social links sit in the footer unless the artist moved them to Contact');
   const tall=await page.evaluate(()=>document.documentElement.scrollHeight);assert(tall>1600,design+' Work page is tall enough to scroll');
   const header=page.locator('header.artist-header');
   await page.evaluate(()=>window.scrollTo(0,1200));await page.waitForTimeout(250);
   const pinned=(await header.boundingBox()).y;
   if(want.sticky_header)assert(pinned>=0&&pinned<=40,design+': the header stays at the top while scrolling ('+pinned+')');
   else assert(pinned<0,design+': the header scrolls away when the switch is off ('+pinned+')');
   if(want.sticky_header){
    // The menu button still works on top of a pinned header (the full-screen menu of Spatial Restraint, the phone menu elsewhere).
    await page.setViewportSize({width:390,height:844});await page.evaluate(()=>window.scrollTo(0,1200));await page.waitForTimeout(250);
    const phonePinned=(await header.boundingBox()).y;assert(phonePinned>=0&&phonePinned<=40,design+': the header also stays on a phone ('+phonePinned+')');
    await page.locator('.artist-menu-toggle').click();await page.waitForTimeout(250);
    assert.equal(await page.locator('.artist-site-header').evaluate(e=>e.classList.contains('is-menu-open')),true,design+': the menu opens while the header is pinned');
    assert.equal(await page.locator('#artist-site-menu a:visible').count()>=4,true,design+': the menu links are visible');
    await page.keyboard.press('Escape');await page.waitForTimeout(150);
    assert.equal(await page.locator('.artist-site-header').evaluate(e=>e.classList.contains('is-menu-open')),false,design+': Escape closes the menu');
    await page.setViewportSize({width:1440,height:900});
   }
   const contact=await previewLook(href,'contact');
   assert.equal(contact.contactSocials>0,want.contact_socials,design+': the Contact page shows social links only when the artist chose it');
   assert.equal(contact.footerSocials>0,want.show_footer&&!want.contact_socials,design+': social links never appear twice on the Contact page');
   await page.screenshot({path:path.join(out,'parity-'+design+'-contact.png'),fullPage:true});
   console.log('PASS '+design+': same builder, artist choice wins, website follows it');
  }
  // The (?) card of a design switch explains it.
  await openDesign();
  await page.locator('label.set-toggle:has(input[name=sticky_header]) .help-dot').hover();
  await page.locator('.help-bubble:visible').filter({hasText:'stays fixed at the top'}).first().waitFor();
  console.log('PASS the (?) card explains the header switch');
  // The contact form is a choice in every design, including the ones that start without it.
  for(const design of ['rowan','classic']){
   await openDesign();
   const card=page.locator('button[data-site-design="'+design+'"]');
   if(await card.getAttribute('data-current-design')!=='true'){await card.click();await save();}
   await page.goto(origin+'/?page=microsite&screen=contact');
   const form=page.getByLabel('Show contact form',{exact:true});
   await form.waitFor();
   assert((await page.getByLabel('Show this email in contact invitation sections',{exact:true}).count())+(await page.getByLabel('Email to show on your website',{exact:true}).count())===0,design+': the old email switch is gone, the contact form is the only Contact switch');
   for(const wantForm of [true,false]){
    if((await form.isChecked())!==wantForm)await form.setChecked(wantForm);
    await page.getByRole('button',{name:'Save draft',exact:true}).click();
    await page.locator('.ms-save-state').filter({hasText:'Draft saved'}).first().waitFor();
    await openDesign();
    const href=new URL(await page.locator('.global-preview-button').first().getAttribute('href'),page.url()).toString();
    const u=new URL(href);u.searchParams.set('site_page','contact');await page.goto(u.toString());await page.locator('header.artist-header').waitFor();
    assert.equal(await page.locator('.artist-contact-form').count()>0,wantForm,design+': contact form '+(wantForm?'On':'Off')+' is what the Contact page shows');
    await page.goto(origin+'/?page=microsite&screen=contact');await form.waitFor();
   }
   console.log('PASS '+design+': the contact form is the artist\'s choice');
  }
  assert.deepEqual(errors,[]);
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
