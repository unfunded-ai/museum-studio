// No design gets special treatment, part 2 (owner rule, 5 Oct 2026).
// The menu button on computers, the type filters on the Work page and "Also available" under each artwork are
// switches in EVERY design. A design only SUGGESTS where a switch starts. What the artist saves is what the website
// shows, and the full-screen menu is drawn in the website's own colors in every design.
// Runs against the disposable acceptance fixture:
//   WEBSITE_TESTS=microsite_theme_parity_step2_browser_test.cjs php tests/website_editor_acceptance_fixture.php
const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
if(!process.env.MICROSITE_QA_FIXTURE)throw Error('Set MICROSITE_QA_FIXTURE to the disposable local fixture JSON');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8').replace(/^﻿/,''));
assert.equal(fixture.origin,'http://127.0.0.1:8919');const origin=fixture.origin;
const out=process.env.THEME_PARITY_OUT||fs.mkdtempSync(path.join(os.tmpdir(),'theme-parity-2-'));
// Original gallery comes last so that every design, including the one a new website starts with, is chosen for real.
const DESIGNS=['rowan','editorial','nocturne','panorama','classic'];
const SWITCHES=['desktop_hamburger','show_work_filters','show_also_available'];
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});
 const context=await browser.newContext({viewport:{width:1440,height:900}}),page=await context.newPage();
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 try{
  await page.goto(origin+'/?page=login');
  await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  const openDesign=async()=>{
   await page.setViewportSize({width:1440,height:900});
   await page.goto(origin+'/?page=microsite&screen=design');
   await page.locator('details.ms-design-accordion').first().waitFor();
   await page.evaluate(()=>document.querySelectorAll('#microsite-design-form details, details.ms-preset-accordion, details.ms-design-accordion').forEach(d=>d.open=true));
  };
  const switches=()=>page.evaluate(names=>Object.fromEntries(names.map(n=>[n,document.querySelector('input[name='+n+']').checked])),SWITCHES);
  const flip=name=>page.locator('label.set-toggle:has(input[name='+name+']) .set-toggle-track').click();
  const save=()=>Promise.all([page.waitForNavigation(),page.locator('.ms-save-draft').first().click()]);
  const signature=()=>page.evaluate(()=>({
   controls:[...new Set([...document.querySelectorAll('input[name],select[name],textarea[name]')].filter(e=>!e.name.startsWith('csrf')).map(e=>e.name+':'+(e.type||e.tagName.toLowerCase())))].sort(),
   sections:[...document.querySelectorAll('summary h2')].map(e=>e.textContent.trim()),
   helpCards:document.querySelectorAll('.help-dot').length
  }));
  // The small header preview in the builder must show what the website will show.
  const headerPreview=()=>page.evaluate(()=>{
   const live=document.querySelector('.ms-header-live'),button=live.querySelector('.ms-header-live-button'),nav=live.querySelector('.artist-nav');
   return {hamburger:live.classList.contains('is-hamburger'),buttonShown:getComputedStyle(button).display!=='none',linksShown:getComputedStyle(nav).display!=='none'};
  });
  const rgbOf=color=>page.evaluate(c=>{const canvas=document.createElement('canvas');canvas.width=canvas.height=1;const g=canvas.getContext('2d');g.clearRect(0,0,1,1);g.fillStyle='#fff';g.fillStyle=c;g.fillRect(0,0,1,1);const d=g.getImageData(0,0,1,1).data;return [d[0],d[1],d[2],d[3]];},color);
  const luminance=([r,g,b])=>{const f=v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4;};return .2126*f(r)+.7152*f(g)+.0722*f(b);};
  const contrast=(a,b)=>{const x=luminance(a),y=luminance(b);return (Math.max(x,y)+.05)/(Math.min(x,y)+.05);};
  const go=async(href,name,viewport)=>{
   await page.setViewportSize(viewport);
   const u=new URL(href);u.searchParams.set('site_page',name);await page.goto(u.toString());await page.locator('header.artist-header').waitFor();await page.waitForTimeout(150);
  };
  const menuState=()=>page.evaluate(()=>{
   const header=document.querySelector('.artist-site-header'),toggle=document.querySelector('.artist-menu-toggle'),nav=document.querySelector('#artist-site-menu');
   const box=nav.getBoundingClientRect(),visible=e=>{const s=getComputedStyle(e),r=e.getBoundingClientRect();return s.display!=='none'&&s.visibility!=='hidden'&&Number(s.opacity)>0&&r.width>0&&r.height>0;};
   return {
    hamburger:document.body.classList.contains('artist-menu-hamburger'),
    toggleShown:getComputedStyle(toggle).display!=='none',
    open:header.classList.contains('is-menu-open'),
    navFixed:getComputedStyle(nav).position==='fixed',
    navVisible:visible(nav),
    links:[...nav.querySelectorAll('a')].filter(visible).length,
    covers:Math.abs(box.width-innerWidth)<=2&&Math.abs(box.height-innerHeight)<=2,
    layerColor:getComputedStyle(nav).backgroundColor,
    pageColor:getComputedStyle(document.body).backgroundColor,
    linkColor:getComputedStyle(nav.querySelector('a')).color
   };
  });
  let firstSignature=null;
  for(const design of DESIGNS){
   await openDesign();
   const card=page.locator('button[data-site-design="'+design+'"]');
   assert.equal(await card.count(),1,design+' has a design card');
   const suggestion=JSON.parse(await card.getAttribute('data-design-settings'));
   for(const key of SWITCHES)assert.equal(typeof suggestion[key],'boolean',design+' suggests a starting position for '+key);
   assert.notEqual(await card.getAttribute('data-current-design'),'true',design+' is not the design already in use, so choosing it is a real change');
   await card.click();
   const started=await switches();
   for(const key of SWITCHES)assert.equal(started[key],suggestion[key],design+' starts '+key+' where the design suggests');
   for(const pass of ['the design suggestion','the artist turns every switch the other way']){
    const want={...started};
    if(pass!=='the design suggestion'){for(const key of SWITCHES){await flip(key);want[key]=!started[key];}}
    const label=design+' ('+pass+')';
    const preview=await headerPreview();
    assert.equal(preview.hamburger,want.desktop_hamburger,label+': the header preview in the builder follows the menu button switch');
    assert.equal(preview.buttonShown,want.desktop_hamburger,label+': the header preview shows the menu button only when it is on');
    assert.equal(preview.linksShown,!want.desktop_hamburger,label+': the header preview shows the menu links only when the button is off');
    await save();
    await openDesign();
    const saved=await switches();
    for(const key of SWITCHES)assert.equal(saved[key],want[key],label+': the saved '+key+' choice wins over the design suggestion');
    const sig=await signature();
    if(!firstSignature)firstSignature=sig;
    assert.deepEqual(sig,firstSignature,design+' offers exactly the same builder controls as '+DESIGNS[0]);
    for(const key of SWITCHES)assert.equal(await page.locator('label.set-toggle:has(input[name='+key+']) .help-dot').count(),1,label+': '+key+' has its (?) card');
    const href=new URL(await page.locator('.global-preview-button').first().getAttribute('href'),page.url()).toString();

    // Work page: the type filters follow the switch, and a hidden row never narrows the page.
    await go(href,'work',{width:1440,height:900});
    const all=await page.locator('.gallery-work').count();assert(all>=6,label+': the Work page lists the sample works');
    assert.equal(await page.locator('.gallery-filters').count()>0,want.show_work_filters,label+': the type filters follow the switch');
    const kind=new URL(page.url());kind.searchParams.set('kind','sculpture');await page.goto(kind.toString());
    const narrowed=await page.locator('.gallery-work').count();
    if(want.show_work_filters)assert(narrowed>0&&narrowed<all,label+': with the filters on, choosing a type narrows the page');
    else assert.equal(narrowed,all,label+': with the filters off, nothing narrows the page');

    // Artwork page: Also available follows the switch.
    await go(href,'work',{width:1440,height:900});
    await page.locator('.gallery-work').first().click();await page.locator('.store-copy, .store-main-image').first().waitFor();
    assert.equal(await page.locator('.store-also .store-also-title').count()>0,want.show_also_available,label+': Also available follows the switch');

    // The menu: links across the top, or a button that opens a full-screen layer, as the switch says, on a computer and on a phone.
    for(const [name,viewport] of [['computer',{width:1440,height:900}],['tablet',{width:820,height:1000}],['phone',{width:390,height:844}]]){
     await go(href,'home',viewport);
     const closed=await menuState();
     const useButton=want.desktop_hamburger||name==='phone';
     assert.equal(closed.hamburger,want.desktop_hamburger,label+' '+name+': the page carries the menu button choice');
     assert.equal(closed.toggleShown,useButton,label+' '+name+': the menu button is shown '+(useButton?'':'only on phones'));
     if(!useButton){
      assert(closed.navVisible&&!closed.navFixed&&closed.links>=4,label+' '+name+': the menu links sit across the top');
      continue;
     }
     assert.equal(closed.navVisible,false,label+' '+name+': the menu is closed until the button is pressed');
     await page.locator('.artist-menu-toggle').click();await page.waitForTimeout(450);
     const open=await menuState();
     assert.equal(open.open,true,label+' '+name+': the button opens the menu');
     assert(open.links>=4,label+' '+name+': the menu links are visible');
     assert.equal(open.navFixed,want.desktop_hamburger,label+' '+name+': '+(want.desktop_hamburger?'the menu is a full-screen layer':'the phone menu stays a short list under the header'));
     if(want.desktop_hamburger){
      assert(open.covers,label+' '+name+': the layer covers the whole screen');
      // The layer is drawn in the website's own colors: its veil is the page color, and the links stay easy to read.
      const layer=await rgbOf(open.layerColor),pageRgb=await rgbOf(open.pageColor),link=await rgbOf(open.linkColor);
      for(let i=0;i<3;i++)assert(Math.abs(layer[i]-pageRgb[i])<=14,label+' '+name+': the layer uses the website background ('+layer.join(',')+' vs '+pageRgb.join(',')+')');
      assert(contrast(link,pageRgb)>=3,label+' '+name+': the menu links stay readable against the website colors (contrast '+contrast(link,pageRgb).toFixed(1)+')');
     }
     if(name==='computer'&&design===DESIGNS[0])await page.screenshot({path:path.join(out,'menu-'+design+'-'+(want.desktop_hamburger?'button':'links')+'.png')});
     await page.keyboard.press('Escape');await page.waitForTimeout(350);
     assert.equal((await menuState()).open,false,label+' '+name+': Escape closes the menu');
    }
    console.log('PASS '+label+': the website follows the saved choices');
    await openDesign();
   }
   console.log('PASS '+design+': same builder, the artist\'s choice wins in both directions');
  }
  // The (?) cards explain the new switches.
  await openDesign();
  for(const [name,words] of [['desktop_hamburger','small menu button'],['show_work_filters','one type of work'],['show_also_available','other available works']]){
   await page.locator('label.set-toggle:has(input[name='+name+']) .help-dot').hover();
   await page.locator('.help-bubble:visible').filter({hasText:words}).first().waitFor();
  }
  console.log('PASS the (?) cards explain the three switches');
  assert.deepEqual(errors,[]);
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
