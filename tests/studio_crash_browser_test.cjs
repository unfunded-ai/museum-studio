const {chromium}=require('playwright');
const {spawn}=require('node:child_process');
const fs=require('node:fs');const path=require('node:path');const net=require('node:net');const os=require('node:os');const assert=require('node:assert/strict');
// Fetch obeys Content-Length: 0 and hides an illegal shutdown flush. Inspect the wire.
function rawResponse(port,requestPath){return new Promise((resolve,reject)=>{
 const socket=net.createConnection({host:'127.0.0.1',port});const chunks=[];
 socket.setTimeout(3000,()=>socket.destroy(new Error('Crash buffer cleanup did not finish')));
 socket.on('connect',()=>socket.write(`GET ${requestPath} HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n`));
 socket.on('data',chunk=>chunks.push(chunk));socket.on('error',reject);
 socket.on('end',()=>resolve(Buffer.concat(chunks).toString('utf8')));
});}
(async()=>{
 const root=path.resolve(__dirname,'..');const out=process.env.STUDIO_CRASH_SCREENSHOTS||(process.env.CI?path.join(root,'studio-full-check-output','studio-crash-captures'):'/tmp/studio-crash-captures');fs.mkdirSync(out,{recursive:true});
 const port=await new Promise(resolve=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>resolve(p));});});
 const markerDir=fs.mkdtempSync(path.join(os.tmpdir(),'studio-crash-shutdown-'));const marker=path.join(markerDir,'cleanup-ran');
 let logs='';const server=spawn('php',['-S',`127.0.0.1:${port}`,'-t',root],{stdio:['ignore','ignore','pipe'],env:{...process.env,STUDIO_CRASH_SHUTDOWN_MARKER:marker}});server.stderr.on('data',d=>logs+=d);
 let browser;const origin=`http://127.0.0.1:${port}`;
 try{
  for(let n=0;n<40;n++){try{await fetch(origin+'/tests/studio_crash_fixture.php');break;}catch{await new Promise(r=>setTimeout(r,50));}}
  browser=await chromium.launch({headless:true,...(process.env.CHROMIUM_PATH?{executablePath:process.env.CHROMIUM_PATH}:{})});
  const manifest=[];
  for(const width of [1440,375]){
   const page=await browser.newPage({viewport:{width,height:900}});
   const failedAssets=[];page.on('response',r=>{if(['stylesheet','font','image'].includes(r.request().resourceType())&&r.status()>=400)failedAssets.push(r.url());});
   for(const fault of ['exception','fatal','entity','renderer','anonymous','cache']){
    const response=await page.goto(origin+'/tests/studio_crash_fixture.php?fault='+fault);assert.equal(response.status(),500);
    const headers=response.headers();assert.match(headers['cache-control'],/private, no-store/);assert.match(headers['x-robots-tag'],/noindex/);assert.equal(headers['referrer-policy'],'no-referrer');
    assert.match(headers['content-type'],/text\/html/);assert(!headers['content-length']);assert(!headers['content-disposition']);assert(!headers.location);
    const html=await page.content();assert(!html.includes('SYNTHETIC_PRIVATE'));assert(!html.includes('secret@example.test'));assert(!html.includes('Stack trace'));
    assert(!html.includes('We’ve been told'),'No notification or response claim without receiver evidence');
    if(fault==='renderer'){
      assert.equal(await page.locator('h1').innerText(),'This site is not available right now.');assert.match(headers['content-security-policy'],/font-src data:/);
      await page.evaluate(()=>document.fonts.ready);assert(await page.evaluate(()=>Array.from(document.fonts).some(f=>f.family==='Inter'&&f.status==='loaded')));
    }
    else {assert.equal(await page.locator('h1').innerText(),'Something went wrong.');assert.equal(await page.getByRole('link',{name:'Back to your studio',exact:true}).count(),1);}
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
    await page.evaluate(()=>document.fonts.ready);assert(await page.evaluate(()=>Array.from(document.fonts).some(f=>f.family==='Inter'&&f.status==='loaded')),'Crash shell Inter really loaded');
    assert.deepEqual(failedAssets,[],'Crash captures must not hide missing assets');
    const file=`crash-${fault}-${width}.png`;await page.screenshot({path:path.join(out,file),fullPage:true});manifest.push({fault,width,status:500,file});
   }
   const response=await page.goto(origin+'/public/unavailable.html');assert.equal(response.status(),200);assert.match(await page.locator('h1').innerText(),/This site is not available right now/);assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
   const file=`maintenance-${width}.png`;await page.screenshot({path:path.join(out,file),fullPage:true});manifest.push({fault:'static',width,status:200,file});await page.close();
  }
  const blocked=await fetch(origin+'/tests/studio_crash_fixture.php?fault=buffer',{signal:AbortSignal.timeout(3000)});assert.equal(blocked.status,500);assert.equal(await blocked.text(),'');
  for(const fault of ['buffer','uncleanable-buffer','throwing-buffer']){
   const raw=await rawResponse(port,'/tests/studio_crash_fixture.php?fault='+fault);
   assert.match(raw,/^HTTP\/1\.[01] 500/);assert(!raw.includes('SYNTHETIC_PRIVATE'),'Private output must not flush on the wire during shutdown');
   assert.equal(raw.split('\r\n\r\n').slice(1).join('\r\n\r\n'),'','Blocked cleanup returns an actually empty 500');
  }
  for(const fault of ['warning','suppressed-warning','masked-warning']){
   const response=await fetch(origin+'/tests/studio_crash_fixture.php?fault='+fault);
   assert.equal(response.status,200);assert.equal(await response.text(),'DIAGNOSTIC_OK');
  }
  assert.equal((logs.match(/STUDIO_DIAGNOSTIC [^\n]*"type":"nonfatal:512"/g)||[]).length,1,'Log reportable warnings as bounded metadata; respect @ and error_reporting');
  assert(!logs.includes('SYNTHETIC_PRIVATE_WARNING'));
  fs.writeFileSync(path.join(out,'server.log'),logs);
  assert(logs.includes('STUDIO_CRASH'));assert(!logs.includes('SYNTHETIC_PRIVATE_ERROR'));assert(!logs.includes('secret@example.test'));
  assert(!logs.includes(root));assert(!logs.includes('\\u0000'));
  assert(logs.includes('CACHE_CLEAN_STATUS:500'));assert(!logs.includes('CACHE_CLEAN_STATUS:200'));
  const shutdown=await rawResponse(port,'/tests/studio_crash_fixture.php?fault=shutdown');
  assert.match(shutdown,/^HTTP\/1\.[01] 500/);assert(shutdown.includes('Something went wrong.'));
  assert(!shutdown.includes('SYNTHETIC_PRIVATE'),'Later shutdown output must remain private');
  assert.equal(fs.readFileSync(marker,'utf8'),'cleanup-ran','Fatal rendering must allow subsequent application cleanup callbacks');
  fs.writeFileSync(path.join(out,'shutdown-cleanup.txt'),fs.readFileSync(marker));
  // The CLI server separately appends compiler details to its access summary.
  // The application controls its structured events, not that SAPI logger.
  for(const line of logs.split('\n').filter(line=>line.includes('STUDIO_CRASH ')||line.includes('STUDIO_DIAGNOSTIC '))){
   assert(!line.includes(root));assert(!line.includes('SYNTHETIC_PRIVATE'));assert(!line.includes('secret@example.test'));
  }
  fs.writeFileSync(path.join(out,'manifest.json'),JSON.stringify(manifest,null,2));fs.writeFileSync(path.join(out,'server.log'),logs);
  console.log(`PASS: exception/fatal500 privacy, stale-header cleanup, renderer failure and anonymous-class log redaction; static maintenance, 1440/375px (${manifest.length} captures)`);
 }finally{if(browser)await browser.close();server.kill();fs.rmSync(markerDir,{recursive:true,force:true});}
})().catch(e=>{console.error(e);process.exitCode=1;});
