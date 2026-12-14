// A design is a house; the artist's pictures and words are the furniture (owner rule, 5 Oct 2026).
// Every page of every design is its own page. Whatever the artist wrote and uploaded shows on it, the editor draws the same page the website shows,
// and moving into another design changes how the page looks but never what it says.
// Runs against the disposable acceptance fixture:
//   WEBSITE_TESTS=microsite_design_own_pages_browser_test.cjs php tests/website_editor_acceptance_fixture.php
// The pages each design starts with are read from the editor itself, so this test names no design's layout and a new design is covered by adding it to the chooser.
const assert=require('node:assert/strict'),fs=require('node:fs');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
if(!process.env.MICROSITE_QA_FIXTURE)throw Error('Set MICROSITE_QA_FIXTURE to the disposable local fixture JSON');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8').replace(/^﻿/,''));
assert.equal(fixture.origin,'http://127.0.0.1:8919');const origin=fixture.origin;
const SCREENS=(process.env.OWN_SCREENS||'home,about,exhibitions,press,contact').split(',');
// Original gallery comes last so that every design, including the one a new website starts with, is chosen for real.
const DESIGNS=(process.env.OWN_DESIGNS||'rowan,editorial,nocturne,panorama,classic').split(',');
// What the artist wrote, section by section. Alignment, width and position are the arrangement of the furniture, not the furniture.
const WORDS=['body','secondary_body','quote','summary','description','author','publication','date','title','secondary_heading','venue','dates','caption','heading','mentions'];
// Controls the editor draws on top of the page. They are not part of the artist's page.
const CHROME='.ms-section-select,.ms-insert-line,.ms-add-extra';

// The artist's words, one per line, exactly as written.
const wordsOf=props=>{
 const found=[];
 for(const field of WORDS){
  const value=props[field];
  for(const item of Array.isArray(value)?value:[value])if(typeof item==='string')for(const line of item.split(/\n+/)){const text=line.trim().replace(/^[-*•]\s+/,'');if(text.length>2)found.push(text);}
 }
 return found;
};

// Runs inside the page being looked at (the editor's page area, or the website itself). Tells what a visitor can see inside `root`.
async function lookAt({root,chrome,words}){
 const norm=text=>text.replace(/[‘’]/g,"'").replace(/[“”]/g,'"').replace(/\s+/g,' ').trim().toLowerCase();
 const area=document.querySelector(root);if(!area)return {found:false};
 const pictures=[...area.querySelectorAll('img')];
 for(const picture of pictures)picture.loading='eager';
 await Promise.all(pictures.map(picture=>picture.complete?null:picture.decode().catch(()=>null)));
 const seen=element=>{if(!element.checkVisibility({checkOpacity:true,checkVisibilityCSS:true}))return false;const box=element.getBoundingClientRect();return box.width>1&&box.height>1;};
 const hidden=[],parts=[];
 for(const element of area.querySelectorAll('*')){
  if(element.closest(chrome)||['SCRIPT','STYLE','NOSCRIPT','TEMPLATE'].includes(element.tagName))continue;
  const hasWords=[...element.childNodes].some(node=>node.nodeType===3&&node.textContent.trim());
  if((hasWords||element.tagName==='IMG')&&!seen(element))hidden.push(element.tagName.toLowerCase()+(typeof element.className==='string'&&element.className?'.'+element.className.split(' ')[0]:'')+(hasWords?' "'+element.textContent.trim().slice(0,40)+'"':''));
 }
 const walker=document.createTreeWalker(area,NodeFilter.SHOW_TEXT);let node;
 while(node=walker.nextNode()){const parent=node.parentElement;if(parent&&!parent.closest(chrome)&&node.textContent.trim()&&seen(parent))parts.push(node.textContent);}
 const text=norm(parts.join(' ')),count=(whole,part)=>{let found=0,at=0;while((at=whole.indexOf(part,at))>-1){found++;at+=part.length;}return found;};
 const wanted=new Map();for(const word of words){const key=norm(word);wanted.set(key,(wanted.get(key)||0)+1);}
 const missing=[...wanted].filter(([key,times])=>count(text,key)<times).map(([key])=>key);
 const first=area.querySelector('h1,h2,h3,p'),style=first?getComputedStyle(first):null;
 return {found:true,missing,hidden:[...new Set(hidden)].slice(0,6),pictures:pictures.length,picturesSeen:pictures.filter(seen).length,
  // Only what does not depend on how wide the window is: the editor's page area is narrower than the preview window.
  look:style?[style.fontFamily,style.color,style.fontWeight,style.textTransform].join(' | '):''};
}
// Hides one piece of the page the way an old design did, so the test can prove that it would notice.
function breakIt({root,chrome,what}){
 const area=document.querySelector(root);if(!area)return false;
 const target=what==='picture'?area.querySelector('img'):[...area.querySelectorAll('*')].find(element=>!element.closest(chrome)&&[...element.childNodes].some(node=>node.nodeType===3&&node.textContent.trim().length>2)&&element.checkVisibility());
 if(!target)return false;
 target.setAttribute('data-test-was',target.hasAttribute('style')?target.getAttribute('style'):'\u0000');
 target.style.setProperty(what==='picture'?'visibility':'display',what==='picture'?'hidden':'none','important');return true;
}
function mend(){
 for(const target of document.querySelectorAll('[data-test-was]')){const was=target.getAttribute('data-test-was');if(was==='\u0000')target.removeAttribute('style');else target.setAttribute('style',was);target.removeAttribute('data-test-was');}
}

(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});
 const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage();
 page.setDefaultTimeout(20000);
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 let checks=0;const check=(ok,label,detail)=>{assert(ok,label+(ok||!detail?'':'  =>  '+detail));checks++;console.log('PASS '+label);};
 try{
  await page.goto(origin+'/?page=login');
  await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  const openDesign=async()=>{await page.goto(origin+'/?page=microsite&screen=design');await page.locator('details.ms-design-accordion').first().waitFor();await page.evaluate(()=>document.querySelectorAll('#microsite-design-form details, details.ms-preset-accordion, details.ms-design-accordion').forEach(d=>d.open=true));};
  const bootOf=()=>page.evaluate(()=>JSON.parse(document.getElementById('microsite-editor-data').textContent));
  // The page's own stylesheets have arrived and the fonts are ready, so a rule that hides something has had its chance to.
  const settle=target=>target.evaluate(async()=>{await document.fonts.ready;const start=Date.now();while([...document.querySelectorAll('link[rel=stylesheet]')].some(link=>!link.sheet)&&Date.now()-start<8000)await new Promise(done=>setTimeout(done,50));});
  const layoutOf=target=>target.evaluate(()=>{const found=document.body.matches('[class*=artist-layout-]')&&!document.querySelector('.ms-page-canvas')?document.body:document.querySelector('.ms-page-canvas [class*=artist-layout-]');return found?(found.className.match(/artist-layout-[\w-]+/)||[''])[0]:'';});
  const openPreview=async()=>{
   await page.getByRole('button',{name:/^Preview( your website)?$/}).first().click();await page.locator('.ms-full-preview[open] iframe').waitFor();
   const frame=await(await page.locator('.ms-full-preview iframe').elementHandle()).contentFrame();
   await frame.locator('body[data-museum-artist-site]').waitFor();await settle(frame);return frame;
  };
  const closePreview=async()=>{await page.getByRole('button',{name:'← Back to editing',exact:true}).click();await page.locator('.ms-full-preview[open]').waitFor({state:'hidden'});};
  const surfaces={editor:'.ms-page-canvas .artist-page-content',preview:'main'};
  const baseline={};let proved=false;
  for(const design of DESIGNS){
   await openDesign();
   const card=page.locator('button[data-site-design='+design+']');
   if(await card.getAttribute('data-current-design')!=='true'){await card.click();await Promise.all([page.waitForNavigation(),page.locator('.ms-save-draft').first().click()]);}
   for(const screen of SCREENS){
    const label=design+' / '+screen;
    await page.goto(origin+'/?page=microsite&screen='+screen);await page.locator('.ms-page-canvas .artist').waitFor();await settle(page);
    const boot=await bootOf();
    check(boot.design&&boot.design.key===design,label+': the editor knows which design the website uses');
    const own=boot.design.layouts[screen];
    check(typeof own==='string'&&own.length>0&&boot.site.draft.pages[screen].root.props.layout===own,label+': this page is the design’s own page ('+own+')');
    // The furniture: every section, every word, every picture.
    const sections=boot.site.draft.pages[screen].content,shown=sections.filter(section=>!section.props.hidden);
    const words=shown.flatMap(section=>wordsOf(section.props));
    check(shown.length>=1&&words.length>=1,label+': the page has sections and words to look for ('+shown.length+' sections, '+words.length+' lines)');
    const signature=JSON.stringify(sections.map(section=>({type:section.type,hidden:!!section.props.hidden,words:WORDS.map(field=>section.props[field]??null),media:section.props.media??null,works:section.props.artwork_ids??null})));
    if(baseline[screen]===undefined)baseline[screen]=signature;
    check(signature===baseline[screen],label+': moving into this design left every section, word and picture exactly as it was');
    // The editor's page area.
    const edit={root:surfaces.editor,chrome:CHROME,words};
    const inEditor=await page.evaluate(lookAt,edit);
    check(inEditor.found,label+': the editor shows the page');
    check(await layoutOf(page)==='artist-layout-'+own,label+': the editor draws the design’s own page');
    check(inEditor.missing.length===0,label+': the editor shows every word you wrote',inEditor.missing.slice(0,3).join(' | '));
    check(inEditor.hidden.length===0,label+': nothing you wrote or uploaded is hidden in the editor',inEditor.hidden.join(' | '));
    check(inEditor.picturesSeen===inEditor.pictures,label+': every picture shows in the editor ('+inEditor.picturesSeen+' of '+inEditor.pictures+')');
    // Proof that the test would notice: hide a piece the way an old design did, in the editor.
    const prove=!proved&&screen===(SCREENS.includes('about')?'about':SCREENS[0]);
    if(prove){
     for(const what of ['text','picture']){
      check(await page.evaluate(breakIt,{...edit,what}),label+': (control) hid one '+what+' in the editor');
      const broken=await page.evaluate(lookAt,edit);
      check(what==='text'?broken.hidden.length>0:broken.picturesSeen<broken.pictures,label+': (control) the test notices a hidden '+what+' in the editor');
      await page.evaluate(mend);
     }
     const mended=await page.evaluate(lookAt,edit);
     check(mended.hidden.length===0&&mended.missing.length===0&&mended.picturesSeen===mended.pictures,label+': (control) the editor is back as it was');
    }
    // The website the visitor sees, in the owner’s preview.
    const frame=await openPreview(),live={root:surfaces.preview,chrome:CHROME,words};
    const inPreview=await frame.evaluate(lookAt,live);
    check(inPreview.found,label+': the website shows the page');
    check(await layoutOf(frame)==='artist-layout-'+own,label+': the website draws the design’s own page');
    check(inPreview.missing.length===0,label+': the website shows every word you wrote',inPreview.missing.slice(0,3).join(' | '));
    check(inPreview.hidden.length===0,label+': nothing you wrote or uploaded is hidden on the website',inPreview.hidden.join(' | '));
    check(inPreview.picturesSeen===inPreview.pictures,label+': every picture shows on the website ('+inPreview.picturesSeen+' of '+inPreview.pictures+')');
    check(inEditor.look===inPreview.look,label+': the editor and the website use the same type and colour',inEditor.look+'  vs  '+inPreview.look);
    if(prove){
     for(const what of ['text','picture']){
      check(await frame.evaluate(breakIt,{...live,what}),label+': (control) hid one '+what+' on the website');
      const broken=await frame.evaluate(lookAt,live);
      check(what==='text'?broken.hidden.length>0:broken.picturesSeen<broken.pictures,label+': (control) the test notices a hidden '+what+' on the website');
      await frame.evaluate(mend);
     }
     proved=true;
    }
    await closePreview();
   }
  }
  check(proved,'the test proved that it notices hidden words and pictures');
  assert.deepEqual(errors,[],'no page errors: '+errors.join(' | '));
  console.log('PASS microsite_design_own_pages_browser_test: '+checks+' checks');
 }finally{await browser.close();}
})().catch(e=>{console.error(e&&e.stack||e);process.exit(1);});
