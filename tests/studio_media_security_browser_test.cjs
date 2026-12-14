const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');
const {chromium} = require('playwright');
const port = Number(process.env.STUDIO_MEDIA_TEST_PORT || (18000 + Math.floor(Math.random() * 20000))); const origin = `http://127.0.0.1:${port}`; const fixture = `${origin}/tests/studio_media_security_browser_fixture.php`;
const phpArgs = process.env.STUDIO_TEST_PHP_EXTENSION_DIR
  ? ['-d', `extension_dir=${process.env.STUDIO_TEST_PHP_EXTENSION_DIR}`, '-d', 'extension=fileinfo']
  : [];
const server = spawn('php',[...phpArgs,'-S',`127.0.0.1:${port}`,'-t','.'],{cwd:process.cwd(),stdio:'ignore'});let browser;
(async()=>{for(let i=0;i<50;i++){try{if((await fetch(fixture)).ok)break;}catch{}await delay(100);}browser=await chromium.launch({headless:true});const request=await browser.newContext();
  for(const [state,status] of [['published',200],['owner',200],['private',404],['deleted',404],['cross',404]]){const response=await request.request.get(`${fixture}?state=${state}`);assert.equal(response.status(),status,`${state} media access was wrong`);if(status===200)assert.equal(response.headers()['content-type'],'image/png');}
  console.log('PASS: browser media delivery enforces publication, deletion and tenant ownership.');
})().catch(error=>{console.error(error);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();server.kill();});
