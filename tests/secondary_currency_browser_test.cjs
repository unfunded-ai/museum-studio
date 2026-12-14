const {chromium}=require('playwright');
const fs=require('fs');
const path=require('path');
const assert=require('assert/strict');
(async()=>{
const file='/tmp/secondary-currency-browser-rates.json';
if(fs.existsSync(file))throw Error('Fixture cache already exists; refuse overwrite');
// Synthetic browser rates are deliberately old to exercise owner's last-known-rate requirement.
fs.writeFileSync(file,JSON.stringify({source:'ECB',date:'2026-10-13',rates:{EUR:1,USD:1.25,DKK:15},rate_dates:{EUR:'2026-10-13',USD:'2020-01-01',DKK:'2026-10-13'},pairs:{'EUR/USD':{rate:1.25,date:'2020-01-01'}}}));
const output=path.resolve('claude/secondary_currency_evidence_2026-10-13');fs.mkdirSync(output,{recursive:true});
const browser=await chromium.launch({executablePath:'/usr/bin/chromium',headless:true,args:['--no-sandbox']});
try{
for(const viewport of [{width:1440,height:1100},{width:390,height:844}]){
const page=await browser.newPage({viewport});const errors=[];page.on('pageerror',e=>errors.push(e.message));
async function visit(url){const response=await page.goto(url);assert.equal(response.status(),200,url);const html=await response.text();assert.doesNotMatch(html,/Fatal error:|Uncaught Error:|Warning:/,url);assert.match(html,/<\/html>/i,`Complete HTML: ${url}`);}
for(const view of ['artwork','gallery','artwork&design=rowan','gallery&design=rowan']){
await visit('http://127.0.0.1:9135/tests/secondary_currency_browser_fixture.php?view='+view);
await page.waitForSelector('.public-secondary-currency');
assert.equal(await page.locator('.public-secondary-currency').first().innerText(),'(USD 4,750)');
assert.match(await page.locator('.public-secondary-currency').first().getAttribute('title'),/2020-01-01/);
const geometry=await page.locator('.public-secondary-currency').first().evaluate(el=>{
const primary=el.previousElementSibling;const a=el.getBoundingClientRect(),b=primary.getBoundingClientRect();return {below:a.top>=b.bottom-1,beside:a.left>=b.right-1&&a.top<b.bottom&&a.bottom>b.top,smaller:parseFloat(getComputedStyle(el).fontSize)<parseFloat(getComputedStyle(primary).fontSize)};
});
// Owner decision 13 Oct 2026: beside the price in gallery lists, under it on the artwork page, always in parentheses.
assert.ok((view.startsWith('gallery')?geometry.beside:geometry.below)&&geometry.smaller,view+' '+JSON.stringify(geometry));
assert.doesNotMatch(await page.content(),/\u2248/,'No approximately sign on public pages');
await page.screenshot({path:path.join(output,`${view}-${viewport.width}.png`),fullPage:true});
}
for(const query of ['enabled=0','status=sold','hidden=1','secondary=EUR','secondary=AED']){
await visit('http://127.0.0.1:9135/tests/secondary_currency_browser_fixture.php?'+query);
assert.equal(await page.locator('.public-secondary-currency').count(),0,query);
}
await visit('http://127.0.0.1:9135/tests/secondary_currency_browser_fixture.php?minor=400000');
assert.equal(await page.locator('.public-secondary-currency').innerText(),'(USD 5,000)');
await visit('http://127.0.0.1:9135/tests/settings_drawer_audit_fixture.php?section=selling');
assert.equal(await page.locator('[name=secondary_currency_enabled]').isChecked(),false);
for(const code of ['USD','CAD','EUR','GBP','DKK','SEK'])assert.equal(await page.locator(`[name=currency_code] option[value=${code}]`).count(),1);
assert.equal(await page.locator('[name=secondary_currency_code] option[value=AED]').count(),0);
await page.locator('.drawer-panel').evaluate(el=>Promise.all(el.getAnimations().map(animation=>animation.finished)));
await page.screenshot({path:path.join(output,`settings-${viewport.width}.png`),fullPage:true});
await visit('http://127.0.0.1:9135/tests/secondary_currency_settings_browser_fixture.php?currency=CAD');
assert.equal(await page.locator('[name=currency_code]').inputValue(),'CAD');
assert.equal(await page.locator('[name=country_code]').inputValue(),'CA');
assert.equal(await page.locator('[name=secondary_currency_enabled]').isChecked(),true);
assert.match(await page.locator('[role=status]').innerText(),/choice is saved/);
await page.locator('.drawer-panel').evaluate(el=>Promise.all(el.getAnimations().map(animation=>animation.finished)));
await page.screenshot({path:path.join(output,`settings-pending-${viewport.width}.png`),fullPage:true});
await visit('http://127.0.0.1:9135/tests/secondary_currency_settings_browser_fixture.php?currency=ZZZ');
assert.equal(await page.locator('[name=currency_code]').inputValue(),'ZZZ');
assert.deepEqual(errors,[],`No browser errors at ${viewport.width}px`);await page.close();
}
console.log('PASS desktop/mobile actual public gallery and artwork renderers, placement, smaller typography, default-off Settings, currency choices, sold/hidden/off/same/unsupported states and current-price recalculation with old rates.');
}finally{await browser.close();fs.unlinkSync(file);}
})().catch(e=>{console.error(e);process.exit(1)});
