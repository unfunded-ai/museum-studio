const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
(async () => {
  const browser = await chromium.launch({channel:'chrome'});
  const page = await browser.newPage({viewport:{width:1440,height:1000}});
  try {
    await page.setContent('<body class="app-page"><form><input name="record_section" value="delete" type="hidden"><button>Delete artwork entry</button></form></body>');
    await page.addStyleTag({path:path.join(root,'public/assets/destructive-alert-dialog.css')});
    await page.addScriptTag({path:path.join(root,'public/assets/destructive-alert-dialog.js')});
    await page.evaluate(() => {window.submissions=0; document.querySelector('form').addEventListener('submit',e=>{e.preventDefault();window.submissions++;});});
    await page.getByRole('button',{name:'Delete artwork entry',exact:true}).click();
    const dialog=page.getByRole('alertdialog');
    assert.ok(await dialog.locator('#museum-alert-description p').count()>=2,'Deletion warning needs separate paragraphs');
    const confirm=dialog.getByRole('checkbox');
    const remove=dialog.getByRole('button',{name:'Move to Recently deleted',exact:true});
    assert.equal(await confirm.count(),1,'Deletion needs one explicit checkbox');
    assert.equal(await remove.isDisabled(),true);
    await confirm.focus(); await page.keyboard.press('Enter');
    assert.equal(await page.evaluate(()=>window.submissions),0);
    await confirm.check(); assert.equal(await remove.isEnabled(),true);
    await dialog.getByRole('button',{name:'Go back'}).click();
    await page.getByRole('button',{name:'Delete artwork entry',exact:true}).click();
    assert.equal(await confirm.isChecked(),false,'Confirmation must reset when reopened');
    await confirm.check(); await remove.click();
    assert.equal(await page.evaluate(()=>window.submissions),1);
    assert.equal(await page.locator('input[name="confirm_artwork_delete"]').inputValue(),'1');
    console.log('PASS: deletion paragraphs, checkbox, cancel/reset, one confirmed submission');

    const image=(w,h)=>'data:image/svg+xml,'+encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}"><rect width="100%" height="100%" fill="#788774"/></svg>`);
    const publicStyles=fs.readFileSync(path.join(root,'public/assets/app.css'),'utf8')+fs.readFileSync(path.join(root,'public/assets/microsite-public.css'),'utf8');
    const cards=[[400,500,'Portrait'],[800,400,'A landscape painting with a deliberately longer title that wraps'],[400,500,'Second portrait']].map(([w,h,t],i)=>`<a class="gallery-work" href="#"><img src="${image(w,h)}" alt="${t}"><div class="gallery-work-copy"><h2>${t}</h2><p>${i===1?'2026, Mixed media on canvas, 40 × 32 in':'2026'}</p><div class="gallery-work-offer">${i===0?'<span class="gallery-work-status">Sold<span class="artwork-sold-dot" aria-hidden="true"></span></span>':'<strong>$4,000.00</strong>'}</div></div></a>`).join('');
    await page.setContent(`<body class="artist" style="--gallery-columns:3;--gallery-row-gap:46px;--gallery-column-gap:24px"><section class="gallery-grid">${cards}</section></body>`);
    await page.addStyleTag({content:publicStyles});
    await page.evaluate(()=>document.fonts.ready);
    await page.locator('.gallery-work img').evaluateAll(images=>Promise.all(images.map(image=>image.decode())));
    const soldMarker=await page.locator('.artwork-sold-dot').evaluate(dot=>{
      const css=getComputedStyle(dot),rect=dot.getBoundingClientRect(),label=dot.parentElement.getBoundingClientRect();
      return {display:css.display,width:rect.width,height:rect.height,background:css.backgroundColor,radius:css.borderRadius,centerOffset:Math.abs((rect.top+rect.height/2)-(label.top+label.height/2))};
    });
    assert.equal(soldMarker.display,'inline-block','The sold dot must occupy visible inline space beside the word.');
    assert.ok(soldMarker.width>=8&&soldMarker.width<=10&&soldMarker.height>=8&&soldMarker.height<=10,'The sold dot must remain a small 8–10px gallery marker.');
    assert.equal(soldMarker.background,'rgb(196, 0, 0)','The sold marker must use the approved red.');
    assert.equal(soldMarker.radius,'50%','The sold marker must be circular.');
    assert.ok(soldMarker.centerOffset<2,'The sold marker must align with the Sold label.');
    for(const width of [1440,900,390]){
      await page.setViewportSize({width,height:1000});
      const columnCount=await page.locator('.gallery-work').evaluateAll(cards=>new Set(cards.map(card=>Math.round(card.getBoundingClientRect().x))).size);
      assert.equal(columnCount,width===1440?3:2,`${width}: Work page must use the approved desktop/tablet layout and two columns on phones`);
      const rows=await page.locator('.gallery-work').evaluateAll(cards=>cards.map(c=>{
        const y=s=>c.querySelector(s).getBoundingClientRect().top;
        const img=c.querySelector('img'),css=getComputedStyle(img);
        return {imageY:y('img'),titleY:y('h2'),metaY:y('p'),offerY:y('.gallery-work-offer'),fit:css.objectFit,position:css.objectPosition,width:img.width,height:img.height,naturalWidth:img.naturalWidth,naturalHeight:img.naturalHeight};
      }));
      for(const c of rows){
        assert.equal(c.fit,'contain');assert.equal(c.position,'0% 0%');
        assert.ok(Math.abs(c.width-c.height)<2,`Equal image stages preserve the complete artwork with contain at ${width}, received ${c.width} × ${c.height}`);
      }
      const groups=Object.groupBy(rows,c=>Math.round(c.imageY));
      for(const group of Object.values(groups))for(const key of ['titleY','metaY','offerY'])assert.ok(Math.max(...group.map(c=>c[key]))-Math.min(...group.map(c=>c[key]))<2,`${width}: ${key} must align even with wrapped text`);
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
      if(process.env.SCREENSHOT_DIR)await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR,`cards-${width}.png`),fullPage:true});
    }
    console.log('PASS: sold marker and portrait/landscape metadata alignment at desktop/tablet; mobile without overflow');

    for(const width of [1440,390]){
      await page.setViewportSize({width,height:1000});
      await page.setContent(`<body class="artist"><div class="artist-inner"><main class="store"><div class="store-grid"><div class="store-images"><div class="store-main-image"><img src="${image(700,900)}" alt="Sample sculpture"></div></div><div class="store-copy"><div class="store-eyebrow">SCULPTURE, 2026</div><h1>Nulla pariatur</h1><div class="store-specs"><div><div class="store-spec-label">MEDIUM</div><div class="store-spec-value">Mixed media sculpture</div></div><div><div class="store-spec-label">DIMENSIONS</div><div class="store-spec-value">28 × 10 × 9 in</div></div></div><div class="store-availability">SOLD</div><div class="store-unavailable">Sold<span class="artwork-sold-dot" aria-hidden="true"></span></div></div></div></main></div></body>`);
      await page.addStyleTag({content:publicStyles});
      const detail=await page.locator('.store-unavailable').evaluate(status=>{
        const dot=status.querySelector('.artwork-sold-dot'),dotBox=dot.getBoundingClientRect(),statusBox=status.getBoundingClientRect(),dotCss=getComputedStyle(dot);
        return {dotCount:status.querySelectorAll('.artwork-sold-dot').length,background:dotCss.backgroundColor,width:dotBox.width,height:dotBox.height,centerOffset:Math.abs((dotBox.top+dotBox.height/2)-(statusBox.top+statusBox.height/2)),documentWidth:document.documentElement.scrollWidth};
      });
      assert.equal(detail.dotCount,1,'The artwork page status box must contain one sold dot.');
      assert.equal(detail.background,'rgb(196, 0, 0)');
      assert.ok(detail.width>=8&&detail.width<=10&&detail.height>=8&&detail.height<=10);
      assert.ok(detail.centerOffset<2,'The artwork-page dot must align with Sold.');
      assert.ok(detail.documentWidth<=width,'The artwork-page sold marker must not cause horizontal overflow.');
      if(process.env.SCREENSHOT_DIR)await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR,`sold-detail-${width}.png`),fullPage:true});
    }
    console.log('PASS: sold detail status matches the card marker at desktop and phone widths');
  } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
