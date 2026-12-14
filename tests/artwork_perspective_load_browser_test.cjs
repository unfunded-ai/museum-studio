const assert=require('node:assert/strict');
const path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(__dirname,'..');
(async()=>{
 const browser=await chromium.launch({channel:process.env.PLAYWRIGHT_CHANNEL||'chrome'});
 try{
  for(const width of [1400,390]){
   const page=await browser.newPage({viewport:{width,height:1000}});
   let release;const gate=new Promise(r=>release=r);
   await page.route('https://fixture.test/sculpture.svg',async route=>{
    await gate;await route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="800" height="1000"><rect width="800" height="1000" fill="#888"/></svg>'});
   });
   await page.setContent('<body class="artist"><div class="artist-inner"><div class="store-grid"><div><button class="store-main-image" data-artwork-lightbox-open><img data-store-main src="https://fixture.test/sculpture.svg"><span class="store-main-perspective" data-store-main-label hidden><span>This could be a</span><strong data-store-main-perspective-line></strong></span></button><button data-store-thumb="https://fixture.test/sculpture.svg" data-store-perspective-line="5th perspective">Fifth</button></div><div class="store-copy" style="min-height:700px"><div class="store-assurances" style="height:700px"></div></div></div></div>',{waitUntil:'domcontentloaded'});
   for(const file of ['app.css','microsite-public.css'])await page.addStyleTag({path:path.join(root,'public/assets',file)});
   await page.addScriptTag({path:path.join(root,'public/assets/app-core.js')});
   await page.getByRole('button',{name:'Fifth',exact:true}).click();release();
   await page.waitForFunction(()=>document.querySelector('[data-store-main]').naturalHeight>0);
   await page.waitForTimeout(100);
   const geometry=()=>page.locator('[data-store-main-label]').evaluate(e=>{const i=document.querySelector('[data-store-main]'),a=i.getBoundingClientRect(),b=e.getBoundingClientRect();return {height:b.height,top:b.top-a.top,bottom:b.bottom-a.top,imageHeight:a.height,imageWidth:a.width,labelWidth:b.width};});
   for(const resized of [false,true]){
    if(resized){await page.setViewportSize({width:width===1400?1000:320,height:1000});await page.waitForTimeout(100);}
    const g=await geometry();assert.ok(g.height>1&&Math.abs(g.top-g.imageHeight*.8)<2&&Math.abs(g.bottom-g.imageHeight)<2,`Label follows loaded/resized artwork: ${JSON.stringify(g)}`);
    assert.ok(g.imageHeight<=600&&Math.abs(g.imageWidth-g.labelWidth)<2);
   }
   await page.close();
  }
  console.log('PASS delayed perspective image and resize at desktop/phone');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
