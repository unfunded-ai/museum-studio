async page => {
  const base='http://127.0.0.1:8898/tests/payment_safe_test_browser_fixture.php';
  const pageErrors=[];const failedRequests=[];
  page.on('pageerror',error=>pageErrors.push(error.message));
  page.on('requestfailed',request=>failedRequests.push(request.url()));
  for(const width of [1280,390]){
    await page.setViewportSize({width,height:900});
    await page.goto(base+'?state=taxblocked',{waitUntil:'networkidle'});
    const taxCard=page.locator('[data-tax-readiness="government_tax_data_needed"]');
    if(await taxCard.count()!==1)throw new Error(`tax gate missing at ${width}`);
    if(!(await taxCard.innerText()).includes('collectors can still inquire'))throw new Error(`inquiry fallback missing at ${width}`);
    if(!(await page.locator('.paid-state').innerText()).includes('Sales tax setup is blocking checkout'))throw new Error(`tax status missing at ${width}`);
    const href=await taxCard.getByRole('link',{name:'Open Selling'}).getAttribute('href');
    if(!href||!href.includes('section=selling'))throw new Error(`Selling link missing at ${width}`);
    if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth))throw new Error(`Getting Paid overflow at ${width}`);
    await page.screenshot({path:`studio-full-check-output/payment-tax-gate-${width}.png`,fullPage:true});
  }
  await page.goto(base+'?state=passed',{waitUntil:'networkidle'});
  if(!await page.getByText('Test passed, checkout is switched off',{exact:true}).isVisible())throw new Error('ready provider state changed');
  if(pageErrors.length)throw new Error('page errors: '+pageErrors.join(' | '));
  if(failedRequests.length)throw new Error('failed requests: '+failedRequests.join(' | '));
  return {widths:[1280,390],taxGate:true,inquiryFallback:true,settingsLink:true,pageErrors:0,failedRequests:0};
}
