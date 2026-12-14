const {chromium}=require('playwright');
const assert=require('node:assert/strict');
const path=require('node:path');
const root=path.resolve(__dirname,'..');
// Questions are asked in Studio's own popup, never the browser's box (owner, 24 Oct 2026).
const studioPopup=async(p,words,yes)=>{const layer=p.locator('.museum-alert-layer');await layer.waitFor({state:'visible'});const text=await layer.innerText();for(const w of words)assert.match(text,w);await p.locator(yes?'.museum-alert-action':'.museum-alert-footer [data-alert-cancel]').click();await layer.waitFor({state:'hidden'});await p.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>setTimeout(r,0))));};
const field=(name,value)=>`<input type="hidden" name="${name}" value="${value}">`;
const cases=[
 ['long item name',field('module_action','delete')+field('lookbook_id',15),'<button>Delete lookbook</button>','Long Lookbook title '.repeat(25),/cannot be undone/i],
 ['writing draft',field('record_section','ai_discard')+field('draft_id',7),'<button>Discard this draft</button>','the AI draft',/cannot be undone/i],
 ['lookbook item',field('module_action','remove-item')+field('lookbook_id',1)+field('artwork_id',2),'<button title="Take it out"><svg></svg></button>','Saffron Weather',/add it again/i],
 ['website logo','', '<button name="remove_logo" value="1">Remove logo</button>','website logo',/upload/i],
 ['lookbook logo',field('module_action','save')+'<input type="checkbox" name="remove_logo" checked>', '<button>Save settings</button>','Lookbook logo',/upload/i,true],
 ['profile photo','', '<button name="remove_profile_photo" value="1" data-destructive="remove">Remove photo</button>','profile photo',/cannot be undone/i],
 ['person',field('module_action','delete')+field('contact_id',3),'<button>Remove</button>','Ada Example',/cannot be undone/i],
 ['offer',field('module_action','delete')+field('private_price_id',4),'<button>Remove</button>','Offer for Saffron Weather',/cannot be undone/i],
 ['lookbook',field('module_action','delete')+field('lookbook_id',5),'<button>Delete lookbook</button>','Spring selection',/cannot be undone/i],
 ['artwork',field('record_section','delete'),'<button>Delete artwork entry</button>','Saffron Weather',/Recently deleted/],
 ['images',field('record_section','images')+'<input type="checkbox" name="remove_images[]" value="9" checked>','<button>Save image details</button>','Photographs of Saffron Weather',/cannot be undone/i],
];
(async()=>{const browser=await chromium.launch({channel:'chrome'});let checks=0;
try{for(const width of [1440,390])for(const [name,fields,button,label,consequence,inModal] of cases){
 const page=await browser.newPage({viewport:{width,height:900}});
 await page.setContent(`<body class="app-page">${inModal?'<dialog id="settings">':''}<form data-delete-label="${label}">${fields}${button}</form>${inModal?'</dialog>':''}</body>`);
 await page.addStyleTag({path:path.join(root,'public/assets/destructive-alert-dialog.css')});
 await page.addScriptTag({path:path.join(root,'public/assets/destructive-alert-dialog.js')});
 await page.evaluate(modal=>{window.submissions=0;document.querySelector('form').addEventListener('submit',e=>{e.preventDefault();window.submissions++});if(modal)document.querySelector('dialog').showModal()},inModal);
 const trigger=page.locator('form button'),popup=page.getByRole('alertdialog');
 await trigger.click();assert(await popup.isVisible(),name+' must confirm before removal');
 assert.match(await popup.innerText(),new RegExp(label),name+' must name the item');
 assert.match(await popup.innerText(),consequence,name+' must explain recovery');
 const bounds=await popup.boundingBox();assert(bounds.y>=0&&bounds.y+bounds.height<=900,name+' warning must fit the viewport');
 assert.equal(await page.evaluate(()=>window.submissions),0);
 await popup.getByRole('button',{name:'Go back',exact:true}).click();assert.equal(await page.evaluate(()=>window.submissions),0);
 assert(await trigger.evaluate(el=>el===document.activeElement));
 await page.locator('form').evaluate(form=>form.requestSubmit(form.querySelector('button')));assert(await popup.isVisible(),name+' keyboard submit must confirm');
 if(await popup.getByRole('checkbox').isVisible())await popup.getByRole('checkbox').check();
 await popup.locator('[data-alert-action]').click();assert.equal(await page.evaluate(()=>window.submissions),1,name+' exactly one confirmed submission');
 await trigger.click();assert(await popup.isVisible(),name+' asks again every time');await page.keyboard.press('Escape');
 assert.equal(await page.evaluate(()=>window.submissions),1);assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
 if(process.env.SCREENSHOT_DIR){await trigger.click();await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR,`${name.replaceAll(' ','-')}-${width}.png`)});}
 checks++;await page.close();
}
 const page=await browser.newPage();
 await page.setContent('<body class="app-page"><button type="button" data-token-remove>Oil paint<span>×</span></button></body>');
 await page.addScriptTag({path:path.join(root,'public/assets/destructive-alert-dialog.js')});
 await page.locator('[data-token-remove]').evaluate(el=>el.addEventListener('click',()=>el.remove()));
 page.on('dialog',d=>{d.dismiss();throw new Error('browser pop-up: '+d.message())});await page.locator('[data-token-remove]').click();await studioPopup(page,[/Oil paint/],false);assert.equal(await page.locator('[data-token-remove]').count(),1);
 await page.locator('[data-token-remove]').click();await studioPopup(page,[],true);assert.equal(await page.locator('[data-token-remove]').count(),0);checks++;
 await page.setContent(`<div data-wall-view data-primary-artwork="1"><div data-wall-stage style="width:500px;height:400px"><img data-wall-room><div data-wall-placements></div><svg data-wall-calibration><line/><circle data-point="start"/><circle data-point="end"/></svg></div><input data-wall-measurement value="100"><select data-wall-unit><option>in</option></select><p data-wall-instruction></p><button data-wall-reset>Reset measurement</button><form data-wall-save></form><button data-wall-toggle="1"><span data-toggle-label></span></button></div>`);
 await page.locator('[data-wall-view]').evaluate(el=>{el.dataset.artworks=JSON.stringify([{id:1,title:'Saffron Weather',width:20,height:30,dimension_unit:'in',primary_image:''}]);el.dataset.placements=JSON.stringify([{artwork_id:1,x:.4,y:.3}]);el.dataset.calibration=JSON.stringify({start:{x:0,y:0},end:{x:1,y:0}})});
 await page.addStyleTag({path:path.join(root,'public/assets/destructive-alert-dialog.css')});await page.addScriptTag({path:path.join(root,'public/assets/destructive-alert-dialog.js')});
 await page.addScriptTag({path:path.join(root,'public/assets/wall-view.js')});
 const toggle=page.locator('[data-wall-toggle]');assert.equal(await toggle.getAttribute('aria-pressed'),'true');
 await toggle.click();await studioPopup(page,[/Saffron Weather/],false);assert.equal(await toggle.getAttribute('aria-pressed'),'true');
 await toggle.click();await studioPopup(page,[],true);assert.equal(await toggle.getAttribute('aria-pressed'),'false');await toggle.click();assert.equal(await toggle.getAttribute('aria-pressed'),'true');checks++;
 console.log(JSON.stringify({checks,passed:true}));}finally{await browser.close()}})().catch(e=>{console.error(e);process.exitCode=1});
