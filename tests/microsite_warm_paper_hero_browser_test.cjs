const path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');

(async()=>{
 const browser=await chromium.launch({headless:true,channel:process.env.PLAYWRIGHT_CHANNEL||undefined});
 const page=await browser.newPage({viewport:{width:1440,height:1000}});
 try{
  await page.setContent(`<!doctype html><body class="artist artist-style-panorama artist-page-home artist-layout-home-letterbox"><div class="artist-inner"><main class="artist-page-content"><div class="artist-page-item"><section class="artist-image"><figure class="artist-media artist-media-center artist-fit-natural" style="--artist-image-width:100%"><div class="artist-media-box"><img alt="Warm paper hero" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='1000' height='700' viewBox='0 0 1000 700'%3E%3Crect width='1000' height='700' fill='%23d9c7a7'/%3E%3C/svg%3E"></div></figure></section></div></main></div></body>`);
  await page.addStyleTag({path:path.resolve(__dirname,'../public/assets/microsite-public.css')});
  await page.addStyleTag({path:path.resolve(__dirname,'../public/assets/microsite-layouts.css')});
  const image=page.getByAltText('Warm paper hero');await image.evaluate(e=>e.decode());
  const result=await image.evaluate(e=>{const box=e.getBoundingClientRect(),style=getComputedStyle(e);return{naturalRatio:e.naturalWidth/e.naturalHeight,renderedRatio:box.width/box.height,objectFit:style.objectFit,aspectRatio:style.aspectRatio};});
  assert(Math.abs(result.renderedRatio-result.naturalRatio)<0.01,`Warm paper hero is cropped: ${JSON.stringify(result)}`);
  assert.equal(result.objectFit,'contain');
  console.log('PASS Warm paper preview preserves the complete hero image ratio');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
