const {chromium}=require('playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const seed=JSON.parse(fs.readFileSync(process.env.PURPOSE_TEST_FIXTURE||'tests/.visit-runtime.json','utf8'));
const origin=process.env.VISIT_TEST_URL||'http://127.0.0.1:8101';
const url=q=>origin+'/?'+new URLSearchParams(q);
const settings=['profile','studio','appearance','selling','shipping','billing','account'];
const artTabs=['facts','words','images','price','interest','selling','paperwork','history'];
const routes=[
 ...['dashboard','artworks','artwork-new','contacts','private-prices','sales','getting-paid','lookbooks','gallery','migrations','account'].map(page=>({name:page,q:{page},kind:'main'})),
 {name:'messages',q:{page:'contacts',view:'messages'},kind:'main'},
 ...settings.map(section=>({name:'settings-'+section,q:{page:'artworks',settings:1,section},kind:'settings'})),
 {name:'statistics',q:{page:'sales',stats:1},kind:'stats'},
 ...artTabs.map(tab=>({name:'artwork-'+tab,q:{page:'artwork',id:seed.ids[0],tab},kind:'main'})),
 ...['works','look','share'].map(tab=>({name:'lookbook-'+tab,q:{page:'lookbooks',id:seed.lookbook_id,tab},kind:'main'})),
 ...['pages','home','work','about','exhibitions','press','contact','design','address','sharing'].map(screen=>({name:'website-'+screen,q:{page:'microsite',screen},kind:'main'})),
];
if(process.env.PURPOSE_TEST_WEBSITE_ONLY)routes.splice(0,routes.length,...routes.filter(route=>route.q.page==='microsite'));
fs.mkdirSync('test-results',{recursive:true});
let checks=0;const check=(ok,message)=>{assert(ok,message);checks++;};
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHANNEL?{channel:process.env.PLAYWRIGHT_CHANNEL}:{})});
 try{
  const context=await browser.newContext({viewport:{width:1440,height:1000},...(process.env.PURPOSE_TEST_SESSION?{storageState:process.env.PURPOSE_TEST_SESSION}:{})}),page=await context.newPage();
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  if(!process.env.PURPOSE_TEST_SESSION){
  await page.goto(url({page:'login'}));
  check(await page.locator('.studio-purpose-trigger').count()===0,'Login has no CMS guidance');
  await page.locator('[name=email]').fill(process.env.PURPOSE_TEST_EMAIL||'visits-owner-1@example.test');
  await page.locator('[name=password]').fill(process.env.PURPOSE_TEST_PASSWORD||'Visit-fixture-only-2026!');
  await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.waitForLoadState('networkidle');
  }
  await page.goto(url({page:'dashboard'}));
  check(await page.locator('main.workspace-main').count()===1,'Signed into isolated real CMS');
  if(await page.locator('[data-fvo-close]').isVisible()){
    await page.locator('[data-fvo-close]').click();await page.locator('[data-first-value-onboarding]').waitFor({state:'hidden'});
  }
  for(const width of [1440,1024,390]){
   await page.setViewportSize({width,height:1000});
   for(const route of routes){
    await page.goto(url(route.q));await page.waitForLoadState('networkidle');
    if(await page.locator('[data-studio-plan-close]').isVisible())await page.locator('[data-studio-plan-close]').click();
    const prefix=width+' '+route.name;
    console.log('Reviewing '+prefix);
    const trigger=page.locator(`[data-studio-purpose="${route.kind}"]`);
    check(await trigger.count()===1,prefix+': exactly one contextual button');
    check(await trigger.isVisible(),prefix+': button visible');
    check(await trigger.innerText()==='Page help',prefix+': exact label');
    const style=await trigger.evaluate(n=>{const s=getComputedStyle(n);return {background:s.backgroundColor,height:n.getBoundingClientRect().height};});
    check(style.background==='rgb(221, 161, 6)',prefix+': exact Gallery yellow');
    check(style.height>=(width===390?44:24),prefix+': control size');
    if(width===390){
     const heading=page.locator('.studio-purpose-heading').first();
     if(await heading.count())check(await heading.evaluate(n=>getComputedStyle(n.firstElementChild).flexBasis==='auto'),prefix+': mobile header does not inherit a fixed desktop basis as blank height');
    }
    check(!(await page.locator('.studio-purpose-dialog').isVisible()),prefix+': no expanded guide while closed');
    const candidate=page.locator(route.kind==='settings'?'[data-drawer=settings] input:is(:not([type]),[type=text],[type=email],[type=url]):not([disabled]):not([readonly])':'main input[type=search]').first();
    const hasField=await candidate.count()>0&&await candidate.isVisible();let before;
    if(hasField){before=await candidate.inputValue();await candidate.fill('Unsaved purpose test');}
    const startUrl=page.url();
    await trigger.focus();await page.keyboard.press('Enter');
    const dialog=page.getByRole('dialog').filter({has:page.locator('#studio-page-purpose-title')});
    check(await dialog.isVisible(),prefix+': keyboard opens dialog');
    check(await dialog.locator('h2').innerText()!=='',prefix+': page-specific title');
    const helpText=await dialog.innerText();
    check(!helpText.includes('Website control:'),prefix+': no unrelated global website paragraph');
    if(route.name==='lookbook-works')check(helpText.includes('Save the new order'),prefix+': explains saving the selection order');
    if(route.name==='lookbook-look')check(helpText.includes('General settings')&&helpText.includes('Portrait')&&helpText.includes('Landscape')&&helpText.includes('Save settings'),prefix+': orientation controls and saving');
    if(route.name==='lookbook-share')check(helpText.includes('Is it live?')&&helpText.includes('Save')&&helpText.includes('Send')&&helpText.includes('Messages')&&!helpText.includes('mail program'),prefix+': private link, Send from the studio and answers in Messages (issue #710)');
    if(route.name==='website-address')check(!helpText.includes('Enter the domain')&&helpText.includes('not available'),prefix+': does not offer unavailable custom domains');
    if(route.kind==='main'&&route.q.page!=='microsite')check(!/red means offline|green means online|coming-soon page/.test(helpText),prefix+': website visibility instructions stay in Website');
    check(await dialog.locator('.studio-purpose-kicker').evaluate(n=>getComputedStyle(n).color)==='rgb(98, 98, 98)',prefix+': legible neutral-gray eyebrow on every page');
    check(await dialog.locator('.studio-purpose-steps li').count()===3,prefix+': original three cards');
    check(await dialog.locator('.studio-purpose-start').count()===1,prefix+': original Start here line');
    check(await dialog.locator('.studio-purpose-explanation').count()===1,prefix+': additional explanation');
    check(await dialog.locator('.studio-purpose-original').evaluate(n=>parseFloat(getComputedStyle(n).fontSize))===13,prefix+': Gallery benchmark body text');
    check(await dialog.locator('.studio-purpose-step-detail').first().evaluate(n=>parseFloat(getComputedStyle(n).fontSize))===13,prefix+': Gallery benchmark card text');
    const closeControl=dialog.getByRole('button',{name:'Close',exact:true});
    check(await closeControl.innerText()===''&&await closeControl.locator('svg path').getAttribute('d')==='M6 6l12 12M18 6L6 18',prefix+': standard SVG cross with accessible Close name');
    check(await closeControl.evaluate(n=>n.classList.contains('sale-refund-close')&&getComputedStyle(n).borderRadius==='50%'),prefix+': existing refund/archive circular control');
    await closeControl.hover();
    check(await closeControl.evaluate(n=>getComputedStyle(n).backgroundColor==='rgb(244, 242, 239)'&&getComputedStyle(n).color==='rgb(26, 26, 25)'),prefix+': shared light-gray hover and darker cross');
    check(await dialog.locator('.studio-purpose-footer').innerText()==='Need more help? Open Museum.Studio Support.',prefix+': exact benchmark footer');
    const footerStyle=await dialog.locator('.studio-purpose-footer a').evaluate(n=>({color:getComputedStyle(n).color,decoration:getComputedStyle(n).textDecorationLine}));
    check(footerStyle.color==='rgb(176, 64, 13)'&&footerStyle.decoration==='none',prefix+': amber Support link without underline');
    check(await dialog.locator('.studio-purpose-footer a').isVisible(),prefix+': always-visible support guide');
    check(await dialog.evaluate(n=>n.parentElement===document.body),prefix+': outside clipping containers');
    const box=await dialog.boundingBox();check(box.x>=-1&&box.y>=-1&&box.x+box.width<=width+1&&box.y+box.height<=1001,prefix+': dialog fits viewport');
    if(width>=1024)check(box.width===650*1.2,prefix+': window is 20 percent wider than Gallery reference');
    check(await dialog.evaluate(n=>n.scrollWidth<=n.clientWidth+1),prefix+': no horizontal modal overflow');
    const links=await dialog.locator('a').evaluateAll(nodes=>nodes.map(n=>({href:n.href,target:n.target,rel:n.rel})));
    check(links.length===1&&links.every(l=>l.href.startsWith('https://support.museum.studio/')&&l.target==='_blank'&&l.rel.includes('noopener')),prefix+': published Support destination on every page');
    await page.keyboard.press('Shift+Tab');check(await dialog.evaluate(n=>n.contains(document.activeElement)),prefix+': backwards focus stays in modal');
    await page.keyboard.press('Tab');check(await dialog.evaluate(n=>n.contains(document.activeElement)),prefix+': forwards focus stays in modal');
    if(['dashboard','artwork-price','settings-shipping','gallery','lookbook-works'].includes(route.name))await page.screenshot({path:`test-results/purpose-${width}-${route.name}-open.png`,fullPage:false});
    await page.keyboard.press('Escape');
    check(!(await dialog.isVisible()),prefix+': Escape closes help');
    check(await trigger.evaluate(n=>document.activeElement===n),prefix+': focus restored');
    check(page.url()===startUrl,prefix+': no navigation from help');
    if(route.kind!=='main')check(await page.locator(`[data-drawer="${route.kind}"]`).isVisible(),prefix+': underlying drawer stays open');
    if(hasField){check(await candidate.inputValue()==='Unsaved purpose test',prefix+': unsaved field preserved');await candidate.fill(before);}
    await trigger.click();await dialog.getByRole('button',{name:'Close',exact:true}).click();
    check(!(await dialog.isVisible()),prefix+': close button works');
    if(['dashboard','artwork-price','settings-shipping','gallery','lookbook-works'].includes(route.name))await page.screenshot({path:`test-results/purpose-${width}-${route.name}-closed.png`,fullPage:false});
   }
  }
  if(!process.env.PURPOSE_TEST_WEBSITE_ONLY){
  // Dynamic/cached record tabs must open the current tab's guide, not Facts.
  await page.goto(url({page:'artwork',id:seed.ids[0],tab:'facts'}));await page.waitForLoadState('networkidle');
  for(const tab of ['price','images','facts','price']){
   // Tabs load asynchronously and only then update the URL used by Page help.
   // An already-idle document does not prove that the new tab has finished.
   await Promise.all([
    page.waitForURL(current=>current.searchParams.get('tab')===tab),
    page.locator('.record-tabs a[href*="tab='+tab+'"]').click(),
   ]);
   await page.locator('[data-studio-purpose=main]').click();
   const title=await page.locator('#studio-page-purpose-title').innerText();
   check(title.includes(tab==='price'?'price':tab==='images'?'photographs':'facts'),'Dynamic tab uses current '+tab+' guide');
   await page.keyboard.press('Escape');
  }
  }
  await page.goto(url({page:'public-artwork',studio:seed.studios[0].slug,id:seed.ids[0]}));await page.waitForLoadState('networkidle');
  check(await page.locator('.studio-purpose-trigger').count()===0,'Public collector page has no CMS help');
  check(errors.length===0,'No browser errors: '+errors.join('\n'));
  await context.close();
  console.log(checks+' Studio page-purpose checks passed across '+routes.length+' page/tab/drawer cases at1440/1024/390, current-tab help, focus, unsaved values and public/auth boundaries.');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
