const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '..');
const modules = fs.readFileSync(path.join(root, 'public/app/modules.php'), 'utf8');
const runtime = fs.readFileSync(path.join(root, 'public/assets/destructive-alert-dialog.js'), 'utf8');
const cspActions = fs.readFileSync(path.join(root, 'public/assets/csp-actions.js'), 'utf8');
const forms = [...modules.matchAll(/<form class="sale-refund-form"[\s\S]*?<\/form>/g)]
  .map(([html]) => html.replace(/<\?(?:php|=)[\s\S]*?\?>/g, ''));

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    for (const width of [390, 1280]) {
      for (const action of ['cancel', 'refund']) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const form = forms.find(html => html.includes(`name="module_action" value="${action}"`));
        assert.ok(form, `Real ${action} form must exist`);
        await page.setContent(`<body class="app-page"><dialog class="sale-refund-dialog">${form}</dialog></body>`);
        await page.addScriptTag({ content: runtime });
        await page.addScriptTag({ content: cspActions });
        await page.evaluate(() => {
          window.submissions = 0;
          document.querySelector('form').addEventListener('submit', event => {
            event.preventDefault();
            window.submissions++;
          });
          document.querySelector('dialog').showModal();
        });
        await page.getByRole('button', { name: action === 'cancel' ? 'Review cancellation' : 'Review full refund', exact: true }).click();
        assert.equal(await page.locator('.sale-refund-step--confirm').isVisible(), false, 'Unchecked confirmation must not advance');
        await page.locator(`[name="${action}_confirmed"]`).check();
        await page.getByRole('button', { name: action === 'cancel' ? 'Review cancellation' : 'Review full refund', exact: true }).click();
        await page.getByRole('button', { name: action === 'cancel' ? 'Yes, cancel sale' : 'Yes, record full refund', exact: true }).click();
        assert.equal(await page.evaluate(() => window.submissions), 1, `${action} final confirmation must submit once at ${width}px`);
        assert.equal(await page.locator('.museum-alert-layer').isVisible(), false, 'No second confirmation may hide behind the modal');
        assert.deepEqual(errors, [], 'Sales actions must not throw JavaScript errors');
        await page.close();
      }
    }

    // A missing page-provided translation must retain the English explanation.
    for (const suppliedCopy of [null, '', 'Translated cancellation explanation.']) {
      const copyPage = await browser.newPage();
      await copyPage.route('**/*', route => route.abort());
      const copyScript = suppliedCopy === null ? '' : `<script type="application/json" data-cancel-sale-copy="${suppliedCopy}"></script>`;
      await copyPage.setContent(`<body class="app-page">${copyScript}<form><input name="module_action" value="cancel" type="hidden"><input name="sale_id" value="1" type="hidden"><button type="submit">Cancel unpaid sale</button></form></body>`);
      await copyPage.addScriptTag({ content: runtime });
      await copyPage.getByRole('button', { name: 'Cancel unpaid sale', exact: true }).click();
      const expectedCopy = suppliedCopy || 'The unpaid sale will be canceled and kept in your history. No refund is recorded, and the artwork becomes available again.';
      assert.equal(await copyPage.locator('.museum-alert-description').textContent(), expectedCopy, 'Cancellation keeps fallback copy and prefers page-provided translations');
      await copyPage.close();
    }

    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent('<body class="app-page"><form data-destructive="mark-paid"><input name="module_action" value="mark-paid" type="hidden"><input name="sale_id" value="1" type="hidden"><button type="submit">Payment received</button></form></body>');
    await page.addScriptTag({ content: runtime });
    await page.evaluate(() => {
      window.submissions = 0;
      document.querySelector('form').addEventListener('submit', event => { event.preventDefault(); window.submissions++; });
    });
    await page.getByRole('button', { name: 'Payment received', exact: true }).click();
    assert.equal(await page.evaluate(() => window.submissions), 0, 'Payment must still require confirmation');
    assert.equal(await page.locator('.museum-alert-title').textContent(), 'Record this payment as received?');
    await page.getByRole('button', { name: 'Yes, payment arrived', exact: true }).click();
    assert.equal(await page.evaluate(() => window.submissions), 1, 'Confirmed payment must submit once');
    assert.deepEqual(errors, [], 'Form-level destructive markers must work');

    await page.setContent('<body class="app-page"><form><input name="module_action" value="save" type="hidden"><input name="csrf_token" value="test-token" type="hidden"><button type="submit" formaction="./?page=payment-test-start" data-alert-dialog="none">Test and refund 1.00 USD</button></form></body>');
    await page.addScriptTag({ content: runtime });
    await page.evaluate(() => {
      window.submissions = 0;
      document.querySelector('form').addEventListener('submit', event => { event.preventDefault(); window.submissions++; });
    });
    await page.getByRole('button', { name: 'Test and refund 1.00 USD', exact: true }).click();
    assert.equal(await page.evaluate(() => window.submissions), 1, 'Safe payment/refund tests must submit directly with their original form context');
    assert.equal(await page.locator('.museum-alert-layer').isVisible(), false, 'Safe payment/refund tests must not be mislabeled as destructive sale refunds');
    assert.deepEqual(errors, [], 'Safe payment/refund submission must not throw JavaScript errors');

    await page.setContent('<body class="app-page"><form><input name="module_action" value="undo" type="hidden"><input name="batch_token" value="fixture" type="hidden"><button type="submit">Undo this batch</button></form></body>');
    await page.addScriptTag({ content: runtime });
    await page.evaluate(() => {
      window.submissions = 0;
      document.querySelector('form').addEventListener('submit', event => { event.preventDefault(); window.submissions++; });
    });
    await page.getByRole('button', { name: 'Undo this batch', exact: true }).click();
    assert.equal(await page.locator('.museum-alert-title').textContent(), 'Undo this import?');
    await page.getByRole('button', { name: 'Move imported works to Recently deleted', exact: true }).click();
    assert.equal(await page.evaluate(() => window.submissions), 1, 'Confirmed import undo must submit once without a second native confirmation');
    assert.deepEqual(errors, [], 'Import undo confirmation must not throw JavaScript errors');
    console.log('Sales cancel/refund dialogs pass at mobile and desktop widths; payment confirmation remains protected.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
