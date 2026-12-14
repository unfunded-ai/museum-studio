const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const seed = JSON.parse(fs.readFileSync('tests/.visit-runtime.json','utf8'));
const origin = process.env.VISIT_TEST_URL || 'http://127.0.0.1:8101';
const pathFor = (n,extra={}) => '/?'+new URLSearchParams({page:'public-artwork',studio:seed.studios[n].slug,id:seed.ids[n],...extra});
const inspect = () => JSON.parse(execFileSync('php',['tests/visit_inquiry_seed.php','inspect'],{encoding:'utf8'}));
const preset = "I'd love to see this artwork in person. Could we arrange a visit to your studio?";
fs.mkdirSync('test-results',{recursive:true});
(async()=>{
 const browser=await chromium.launch({headless:true});
 let checks=0;
 const check=(value,message)=>{assert(value,message);checks++;};
 try {
  for (const width of [1440,1024,390,320]) {
   for (const variant of [0,1]) {
    const context=await browser.newContext({viewport:{width,height:1000}});
    const page=await context.newPage();
    const errors=[];page.on('pageerror',e=>errors.push(e.message));
    await page.goto(origin+pathFor(variant)); await page.waitForLoadState('networkidle');
    const visit=page.getByRole('link',{name:'Request a studio visit',exact:true});
    const form=page.locator('[data-inquiry-form]'), message=form.locator('[name=message]');
    check(await visit.count()===1,'One visit link beside Share');
    check(await page.locator('.store-visit-links [data-share]').count()===1,'Share preserved next to visit');
    check(await visit.locator('svg[aria-hidden="true"]').count()===1,'Visit has a decorative outline icon');
    check(!/artist will|wait for the artist/i.test(await page.locator('body').innerText()),'No promised artist response');
    const presentation=()=>page.locator('.store-visit-links').evaluate(group=>Array.from(group.querySelectorAll('a')).map(el=>{const s=getComputedStyle(el),icon=el.querySelector('svg');return {decoration:s.textDecorationLine,border:s.borderBottomWidth,color:s.color,font:s.fontSize,weight:s.fontWeight,iconWidth:icon.getBoundingClientRect().width,iconHeight:icon.getBoundingClientRect().height,stroke:icon.getAttribute('stroke-width')};}));
    let styles=await presentation();
    check(styles.every(s=>s.decoration==='none'&&s.border==='0px'),'Neither action is underlined');
    check(JSON.stringify(styles[0])===JSON.stringify(styles[1]),'Both action labels and icons share styling');
    await visit.hover();styles=await presentation();
    check(styles[0].decoration==='none'&&styles[0].border==='0px','Visit stays un-underlined on hover');
    check(await page.locator('.store-wall-view,a[href*="public-wall-view"]').count()===0,'Deferred wall entry absent');
    check(!(await page.locator('body').innerText()).includes('PRIVATE ADDRESS'),'No private address');
    await visit.focus(); await page.keyboard.press('Enter');
    check(await form.isVisible(),'Keyboard opens visit form');
    check(await message.inputValue()===preset,'Visit prefill');
    check(await form.locator('[data-visit-notice]').isVisible(),'Not-confirmed notice');
    check(await form.locator('[data-visit-notice]').innerText()==='Sending this request does not confirm a visit.','Notice makes no promise for the artist');
    styles=await presentation();check(styles[0].decoration==='none'&&styles[0].border==='0px','Visit stays un-underlined with keyboard focus');
    check(await form.locator('[name=name]').evaluate(el=>document.activeElement===el),'Focus skips hidden CSRF');
    await form.locator('[name=name]').fill('Visitor '+width);
    await form.locator('[name=email]').fill('visit-'+width+'-'+variant+'@example.test');
    const edited='Could we arrange a visit? <script>literal text</script> '+width;
    await message.fill(edited);
    const normal=variant===0?page.getByRole('button',{name:'Inquire about this work',exact:true}):page.getByRole('link',{name:'Inquire about this work',exact:true});
    await normal.click();
    check(await message.inputValue()==='I am interested in Quiet <Light> & Blue.','Regular inquiry remains distinct');
    await message.fill('My regular inquiry draft');
    await visit.click();
    check(await message.inputValue()===edited,'Visit draft survives mode switches');
    check(await form.locator('[name=name]').inputValue()==='Visitor '+width,'Contact details retained');
    await visit.click();check(!(await form.isVisible()),'Same link closes form');
    await visit.click();check(await message.inputValue()===edited,'Reopen retains draft');
    check(!(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth)),'No horizontal overflow');
    const vbox=await visit.boundingBox(), sbox=await page.locator('[data-share]').boundingBox();
    const actionGroup=await page.locator('.store-visit-links').boundingBox();
    const sameActionRow=Math.abs(vbox.y-sbox.y)<8;
    if(sameActionRow){
     check(vbox.x+vbox.width<=sbox.x+1,'Visit remains before Share');
     check(sbox.x-vbox.x-vbox.width>=31,'At least32px separates adjacent actions');
    }else{
     // Make an offer sits between Visit and Share (issue #814), so the row wraps when all its actions cannot fit, not only these two.
     const actionWidths=await page.locator('.store-visit-links > a').evaluateAll(links=>links.map(link=>link.getBoundingClientRect().width));
     check(actionWidths.reduce((sum,w)=>sum+w,0)+32*(actionWidths.length-1)>actionGroup.width+1,'Visit and Share wrap only when their action group cannot fit them');
     check(vbox.y+vbox.height<=sbox.y+1,'Wrapped Visit remains before Share');
    }
    check(vbox.x>=0&&vbox.x+vbox.width<=width&&sbox.x>=0&&sbox.x+sbox.width<=width,'Visit and Share remain inside the viewport');
    // Make an offer (issue #814): in the same row, between Visit and Share, styled exactly like them, with the tag icon.
    const offer=page.getByRole('link',{name:'Make an offer',exact:true});
    check(await offer.count()===1,'One Make an offer link');
    check(await page.locator('.store-visit-links > a').evaluateAll(links=>links.map(link=>link.textContent.trim()).join('|'))==='Request a studio visit|Make an offer|Share','Make an offer sits between Visit and Share');
    await page.mouse.move(0,0);const rowStyles=await presentation();
    check(rowStyles.length===3&&new Set(rowStyles.map(s=>JSON.stringify(s))).size===1,'Make an offer shares the row styling and icon size');
    check((await offer.getAttribute('href')).includes('offer=1')&&(await offer.getAttribute('href')).endsWith('#artwork-offer'),'Make an offer keeps its target');
    const obox=await offer.boundingBox();check(obox.x>=0&&obox.x+obox.width<=width,'Make an offer remains inside the viewport');
    if(variant===0&&sameActionRow){const row=await page.locator('.store-links').boundingBox();check(Math.abs(vbox.x-row.x)<1,'Visit replaces the old sentence at the left edge');check(Math.abs(sbox.x+sbox.width-row.x-row.width)<1,'Share stays at the right edge');}
    await page.screenshot({path:'test-results/visit-'+width+'-'+variant+'.png',fullPage:true});
    await form.getByRole('button',{name:'Send visit request',exact:true}).click();
    await page.waitForLoadState('networkidle');
    check((await page.locator('body').innerText()).includes('This is not a confirmed appointment.'),'No automatic confirmation or response promise');
    const saved=inspect();
    const row=saved.inquiries.at(-1);
    check(row.message===edited&&+row.studio_id===+seed.studios[variant].id&&+row.artwork_id===seed.ids[variant],'Real request saved to correct studio/work');
    check(saved.emails.at(-1).status==='not_configured','Saved despite unavailable email provider');
    check(saved.contacts.at(-1).email==='visit-'+width+'-'+variant+'@example.test','Contact saved');
    check(saved.interests.length===saved.inquiries.length,'Artwork interest attached');
    check(errors.length===0,errors.join('\n'));
    await context.close();
   }
  }
  const context=await browser.newContext();
  const page=await context.newPage();
  await page.goto(origin+pathFor(0,{visit:1,inquire:1}));await page.waitForLoadState('networkidle');
  const form=page.locator('[data-inquiry-form]');
  check(await form.isVisible(),'The visit URL opens the form');
  const csrf=await form.locator('[name=csrf_token]').inputValue();
  const before=inspect().inquiries.length;
  let response=await context.request.post(origin+pathFor(0),{form:{csrf_token:csrf,name:'Keep my name',email:'invalid',message:'Keep my edited message',inquiry_type:'visit'},maxRedirects:0});
  check(response.status()===303||response.status()===302,'Invalid request redirects safely');
  await page.goto(origin+response.headers().location.replace(/^\.\//,'/'));
  check(await page.locator('[name=message]').inputValue()==='Keep my edited message','Invalid submission preserves message');
  check(await page.locator('[name=name]').inputValue()==='Keep my name','Invalid submission preserves name');
  check(await page.locator('[data-visit-notice]').isVisible(),'Invalid request retains visit mode');
  response=await context.request.post(origin+pathFor(0),{form:{name:'No CSRF',email:'invalid@example.test',message:'Blocked'},maxRedirects:0});
  check(response.status()===419||response.status()===403,'CSRF required');
  check(inspect().inquiries.length===before,'Invalid submissions save nothing');
  response=await context.request.get(origin+pathFor(1,{id:seed.ids[0]}));
  check(response.status()===404,'Cross-tenant artwork unavailable');
  response=await context.request.get(origin+pathFor(0,{id:seed.ids[0]+1}));
  check(response.status()===404,'Draft artwork unavailable');
  for (const method of ['get','post']) {
   response=await context.request[method](origin+'/?page=public-wall-view&studio='+seed.studios[0].slug+'&artwork_id='+seed.ids[0]);
   check(response.status()===410,'Old wall '+method+' route is gated');
   check(!(await response.text()).includes('<form'),'No wall upload/create UI');
  }
  await page.goto(origin+'/?page=public-lookbook&token='+seed.lookbook);
  check(await page.locator('a[href*="public-wall-view"],.store-wall-view').count()===0,'No lookbook wall entry');
  check(inspect().wall_count===1,'Existing saved wall data retained');
  await context.close();
  const nojs=await browser.newContext({javaScriptEnabled:false});
  const plain=await nojs.newPage();await plain.goto(origin+pathFor(0));
  await plain.getByRole('link',{name:'Request a studio visit',exact:true}).click();
  check(await plain.locator('[name=message]').inputValue()===preset,'Visit link works without JavaScript');
  check(await plain.locator('[data-inquiry-form]').isVisible(),'No-JS form visible');
  await nojs.close();
  console.log(checks+' real-route visit inquiry checks passed across 1440/1024/390/320, two checkout variants, icon/alignment/styles, neutral copy, validation, persistence, privacy, no-JS and deferred wall routes.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
