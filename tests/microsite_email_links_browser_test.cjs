// Email links (owner rule, 5 Oct 2026): select any words, choose Insert link, type mailto: and an address (or just the address),
// and the words become an email link on the saved draft and on the published page. No special email switch is involved.
// Runs against the disposable acceptance fixture:
//   WEBSITE_TESTS=microsite_email_links_browser_test.cjs php tests/website_editor_acceptance_fixture.php
const assert=require('node:assert/strict'),fs=require('node:fs');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
if(!process.env.MICROSITE_QA_FIXTURE)throw Error('Set MICROSITE_QA_FIXTURE to the disposable local fixture JSON');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8').replace(/^﻿/,''));
assert.equal(fixture.origin,'http://127.0.0.1:8919');const origin=fixture.origin;
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});
 const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage(),publicPage=await context.newPage();
 page.setDefaultTimeout(15000);publicPage.setDefaultTimeout(15000);
 const errors=[];page.on('pageerror',e=>errors.push(e.message));publicPage.on('pageerror',e=>errors.push(e.message));
 let checks=0;const check=(ok,label)=>{assert(ok,label);checks++;console.log('PASS '+label);};
 const action=async name=>{const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('microsite'));await page.getByRole('button',{name,exact:true}).click();const json=await(await response).json();assert(json.ok,JSON.stringify(json));await page.waitForFunction(()=>document.querySelector('.ms-editor').getAttribute('aria-busy')==='false');return json;};
 const bootOf=()=>page.evaluate(()=>JSON.parse(document.getElementById('microsite-editor-data').textContent));
 try{
  await page.goto(origin+'/?page=login');
  await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);
  await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  await page.goto(origin+'/?page=microsite&screen=about');await page.locator('.ms-page-canvas .artist').waitFor();
  await page.locator('.ms-rail-select').first().click();
  const field=page.locator('.ms-inspector').getByLabel('Text',{exact:true}),dialog=page.locator('.ms-link-dialog');
  await field.waitFor();
  const words='Write to Alex about a studio visit.';
  await field.fill('');await field.fill(words);
  await field.evaluate(e=>{e.focus();e.setSelectionRange(0,13);});
  await page.getByRole('button',{name:'Insert link',exact:true}).first().click();
  check(await dialog.getByLabel('Text to show').inputValue()==='Write to Alex','the words chosen are offered as the text to show');
  check((await dialog.innerText()).includes('mailto:'),'the box says how to make an email link');
  const apply=()=>dialog.getByRole('button',{name:'Insert link',exact:true}).click();
  for(const unsafe of ['javascript:alert(1)','mailto:studio@example.com?subject=Hello','mailto:studio','ftp://example.com/file']){
   await dialog.getByLabel('Web address').fill(unsafe);await apply();await dialog.getByRole('alert').waitFor();
   check(await page.locator('.artist-inline-link').count()===0,'not accepted as a link: '+unsafe);
  }
  check((await dialog.getByRole('alert').innerText()).includes('mailto:'),'the message mentions the email link');
  await dialog.getByLabel('Web address').fill('mailto:studio@example.com');await apply();await dialog.waitFor({state:'hidden'});
  const canvasLink=page.locator('.ms-page-canvas .artist-inline-link');
  check(await canvasLink.getAttribute('href')==='mailto:studio@example.com'&&await canvasLink.innerText()==='Write to Alex','the words become an email link on the page being edited');
  // The plain address works too, for any other words.
  await field.evaluate((e,text)=>{e.focus();const start=e.value.indexOf(text);e.setSelectionRange(start,start+text.length);},'studio visit');
  await page.getByRole('button',{name:'Insert link',exact:true}).first().click();
  await dialog.getByLabel('Web address').fill('hello@example.org');await apply();await dialog.waitFor({state:'hidden'});
  check(await page.locator('.ms-page-canvas .artist-inline-link').evaluateAll(links=>links.map(a=>a.getAttribute('href')).join(' '))==='mailto:studio@example.com mailto:hello@example.org','a plain address is made into an email link');
  await action('Save draft');await page.reload();await page.locator('.ms-page-canvas .artist').waitFor();
  const saved=(await bootOf()).site.draft.pages.about.content[0].props;
  check(JSON.stringify(saved.body_links.map(l=>l.url))===JSON.stringify(['mailto:studio@example.com','mailto:hello@example.org']),'both email links are in the saved draft');
  await action('Publish changes');
  await publicPage.goto(origin+'/?page=microsite-public&site='+fixture.slug+'&site_page=about');
  const links=await publicPage.locator('.artist-inline-link').evaluateAll(nodes=>nodes.map(a=>({href:a.getAttribute('href'),target:a.getAttribute('target'),text:a.textContent})));
  const mail=links.filter(l=>l.href&&l.href.startsWith('mailto:'));
  check(mail.length===2&&mail[0].text==='Write to Alex'&&mail[1].text==='studio visit','the published page has both email links, on the words the artist chose');
  check(mail.every(l=>l.target===null),'an email link opens the email program, not a new tab');
  assert.deepEqual(errors,[],'no page errors: '+errors.join(' | '));
  console.log('PASS microsite_email_links_browser_test: '+checks+' checks');
 }finally{await browser.close();}
})().catch(e=>{console.error(e&&e.stack||e);process.exit(1);});
