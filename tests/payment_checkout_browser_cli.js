async page => {
  const base='http://127.0.0.1:8895/tests/payment_checkout_browser_fixture.php?state=pending';
  const pageErrors=[];const failedRequests=[];
  page.on('pageerror',error=>pageErrors.push(error.message));
  page.on('requestfailed',request=>failedRequests.push(request.url()));
  for(const width of [1280,390]){
    await page.setViewportSize({width,height:900});
    await page.goto(base,{waitUntil:'networkidle'});
    const enabled=page.locator('[data-state="enabled"] form');
    if(await enabled.getAttribute('method')!=='post')throw new Error(`enabled checkout form missing at ${width}`);
    if(!(await enabled.getAttribute('action')||'').includes('payment-checkout-start'))throw new Error(`checkout action missing at ${width}`);
    if(await page.locator('[data-state="inquiry"] button[data-inquiry-toggle]').innerText()!=='INQUIRE ABOUT THIS WORK')throw new Error(`inquiry fallback missing at ${width}`);
    if(!(await page.locator('[data-state="embed-inquiry"] a').getAttribute('href')||'').includes('inquire=1'))throw new Error(`embedded inquiry fallback missing at ${width}`);
    if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth))throw new Error(`payment action overflow at ${width}`);
  }
  if(pageErrors.length)throw new Error('page errors: '+pageErrors.join(' | '));
  if(failedRequests.length)throw new Error('failed requests: '+failedRequests.join(' | '));
  return {widths:[1280,390],checkoutForm:true,inquiryFallback:true,embeddedInquiryFallback:true,pageErrors:0,failedRequests:0};
}
