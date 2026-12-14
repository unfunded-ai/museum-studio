async page => {
  const base='http://127.0.0.1:8896/tests/studio_tax_profile_browser_fixture.php';
  const pageErrors=[];const failedRequests=[];
  page.on('pageerror',error=>pageErrors.push(error.message));
  page.on('requestfailed',request=>failedRequests.push(request.url()));
  for(const width of [1280,390,320]){
    await page.setViewportSize({width,height:900});
    await page.goto(base,{waitUntil:'networkidle'});
    if(!await page.getByRole('dialog').isVisible())throw new Error(`drawer missing at ${width}`);
    if(!await page.getByText('Business & tax location',{exact:true}).isVisible())throw new Error(`heading missing at ${width}`);
    if(await page.locator('[name="state_code"] option').count()!==52)throw new Error(`state list incomplete at ${width}`);
    if(!await page.locator('[name="home_state_registered"]').isChecked())throw new Error(`tax default off at ${width}`);
    if(width<=390){const intro=await page.locator('[data-studio-tax-settings] .set-card').first().locator('.set-card-head .set-sub').boundingBox();const status=await page.locator('[data-studio-tax-settings] .set-card').first().locator('.set-card-head .set-pill').boundingBox();if(!intro||!status||status.y<intro.y+intro.height)throw new Error(`tax status crushes the private-address explanation at ${width}`);const tabOverflow=await page.locator('.drawer-tabs').evaluate(el=>el.scrollWidth-el.clientWidth);if(tabOverflow!==0)throw new Error(`Settings tabs scroll sideways at ${width}`);}
    if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth))throw new Error(`horizontal overflow at ${width}`);
    await page.locator('[name="address_line1"]').fill('999 Changed Street');
    await page.locator('[name="state_code"]').selectOption('NY');
    await page.locator('[name="postal_code"]').fill('10001');
    await page.getByRole('button',{name:'Save changes'}).click();await page.waitForLoadState('networkidle');
    if(await page.getByRole('status').innerText()!=='Sales tax settings saved.')throw new Error(`save status missing at ${width}`);
    await page.reload({waitUntil:'networkidle'});
    if(await page.locator('[name="address_line1"]').inputValue()!=='999 Changed Street')throw new Error(`save not retained at ${width}`);
    await page.locator('[name="city"]').fill('');
    await page.getByRole('button',{name:'Save changes'}).click();
    if(!await page.locator('[name="city"]:invalid').isVisible())throw new Error(`required validation missing at ${width}`);
    if(await page.locator('[name="address_line1"]').inputValue()!=='999 Changed Street')throw new Error(`invalid values not retained at ${width}`);
    await page.locator('[name="legal_name"]').focus();await page.keyboard.press('Tab');
    if(!await page.evaluate(()=>document.activeElement?.closest('form')!==null))throw new Error(`focus escaped form at ${width}`);
    await page.locator('.drawer-body').evaluate(element=>{element.scrollTop=0;});
    await page.screenshot({path:`studio-full-check-output/studio-tax-settings-${width}.png`,fullPage:true});
  }
  for(const [reason,label] of Object.entries({business_address_needed:'Business address needed',government_tax_data_needed:'Government tax data needed',ready:'Automatic sales tax ready'})){
    await page.goto(base+'?reason='+reason,{waitUntil:'networkidle'});
    if(!await page.getByText(label,{exact:true}).isVisible())throw new Error(`${reason} status missing`);
  }
  if(pageErrors.length)throw new Error('page errors: '+pageErrors.join(' | '));
  if(failedRequests.length)throw new Error('failed requests: '+failedRequests.join(' | '));
  return {widths:[1280,390,320],saveRefresh:true,validation:true,focus:true,statuses:true,pageErrors:0,failedRequests:0};
}
