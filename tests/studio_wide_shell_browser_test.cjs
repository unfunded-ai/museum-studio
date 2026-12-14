const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const fixture=JSON.parse(fs.readFileSync(process.env.MICROSITE_QA_FIXTURE,'utf8')),origin=fixture.origin;
assert.equal(origin,'http://127.0.0.1:8919');
const out=path.resolve(__dirname,'../docs/microsite-evidence/wide-shell-20260920');fs.mkdirSync(out,{recursive:true});
(async()=>{
 const browser=await chromium.launch({headless:true,channel:process.env.PLAYWRIGHT_CHANNEL||undefined}),page=await browser.newPage({viewport:{width:2560,height:1000}}),checks=[],errors=[];
 page.on('pageerror',e=>errors.push(e.message));const check=(ok,label)=>{assert(ok,label);checks.push(label);console.log('PASS '+label);};
 try{
  await page.goto(origin+'/?page=login');await page.locator('[name=email]').fill(fixture.artist.email);await page.locator('[name=password]').fill(fixture.artist.password);await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Sign in',exact:true}).click()]);
  for(const width of (process.env.SHELL_WIDTHS?process.env.SHELL_WIDTHS.split(',').map(Number):[2560,1920,1440,1280,1249,1024,390,320])){
   await page.setViewportSize({width,height:1000});
   for(const route of ['dashboard','artworks','microsite&screen=about']){
    await page.goto(origin+'/?page='+route);await page.locator('.app-shell').waitFor();if(await page.locator('[data-fvo-close]:visible').count()){await page.locator('[data-fvo-close]:visible').click();await page.locator('[data-fvo-close]').waitFor({state:'hidden'});}
    const shell=await page.locator('.app-shell').evaluate(e=>{const s=getComputedStyle(e),b=e.getBoundingClientRect(),nav=e.querySelector('.sidebar').getBoundingClientRect();return {width:b.width,x:b.x,navWidth:nav.width,navX:nav.x,shadow:s.boxShadow,border:s.borderTopColor,token:s.getPropertyValue('--line').trim(),radius:s.borderRadius,overflow:s.overflow,background:getComputedStyle(document.body).backgroundColor,stone:s.getPropertyValue('--stone').trim(),scroll:document.documentElement.scrollWidth,viewport:document.body.clientWidth};});
    check(Math.abs(shell.width-Math.min(shell.viewport,1920))<1&&Math.abs(shell.x-(shell.viewport-shell.width)/2)<1,'centred fluid shell '+route+' '+width+' '+JSON.stringify(shell));
    check(shell.scroll<=shell.viewport,'no document horizontal scrolling '+route+' '+width);
    check(shell.shadow!=='none'&&shell.radius==='0px'&&shell.border==='rgb(226, 222, 216)','single square bordered shell '+route+' '+width);
    if(width>720)check(shell.navWidth===248&&Math.abs(shell.navX-shell.x-1)<1&&shell.background==='rgb(216, 212, 206)','unchanged sidebar and outer background '+route+' '+width);
    if(route.startsWith('microsite')){
     await page.locator('.ms-editor-workspace').waitFor();
     if(width>=1250){check(await page.locator('.ms-page-tools').count()===1,'section rail visible '+width);await page.locator('.ms-rail-select').first().click();}
     else{await page.getByRole('button',{name:width>1000?'Sections & templates':'Edit page',exact:true}).click();await page.locator('.ms-rail-select').first().click();if(width<=1000)await page.getByRole('button',{name:'Close',exact:true}).click();check(await page.locator('.ms-editor-drawer').count()===0,'section selection returns to preview '+width);}
     if(width>1000){const box=await page.locator('.ms-editor-workspace>.ms-inspector').boundingBox();check(Math.abs(box.width-380)<1,'fixed 380px controls '+width);}
     const preview=await page.locator('.ms-editor-frame').boundingBox();check(preview.width<=900,'preview max 900px '+width);
     if(preview.width<=650){const image=await page.locator('.ms-editor-frame .artist-hero').first().locator('img').boundingBox(),copy=await page.locator('.ms-editor-frame .artist-copy-stack').first().boundingBox();check(copy.y>=image.y+image.height-1&&copy.width>preview.width*.6,'narrow preview keeps readable full-width text '+width);}
     check(await page.locator('.ms-editor-frame,.ms-inspector-controls').evaluateAll(nodes=>nodes.every(e=>getComputedStyle(e).boxShadow==='none')),'no separate panel shadows '+width);
     await page.evaluate(()=>scrollTo(0,0));await page.screenshot({path:path.join(out,'editor-'+width+'.png')});
     if(width===2560||width===1024){await page.evaluate(()=>scrollTo(0,800));const toolbar=await page.locator('.ms-edit-toolbar').boundingBox();const sidebar=await page.locator('.sidebar').boundingBox();check(toolbar.y>=-1&&toolbar.y<80&&sidebar.y>=-1,'document-sticky toolbar/sidebar preserved '+width);}
    }else if(width===2560||width===1440)await page.screenshot({path:path.join(out,route+'-'+width+'.png')});
   }
  }
  check(errors.length===0,'no browser errors');
 }catch(e){await page.screenshot({path:path.join(out,'failure.png'),fullPage:true});throw e;}
 finally{fs.writeFileSync(path.join(out,process.env.SHELL_WIDTHS?'results-'+process.env.SHELL_WIDTHS+'.json':'results.json'),JSON.stringify({at:new Date().toISOString(),checks,errors},null,2));await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
