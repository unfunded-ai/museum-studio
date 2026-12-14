const { chromium } = require('playwright');
const { spawn, spawnSync } = require('node:child_process');
const path = require('node:path');
const fs = require('node:fs');
const assert = require('node:assert/strict');

(async () => {
  const root = path.resolve(__dirname, '..');
  const output = path.join(root, 'var/invoice-tax-evidence');
  fs.mkdirSync(output, { recursive: true });
  const php = process.env.PHP_BINARY || 'php';
  const fixture = spawnSync(php, ['tests/invoice_tax_document_database_test.php'], {
    cwd: root, encoding: 'utf8', env: { ...process.env, INVOICE_TAX_EVIDENCE_DIR: output }
  });
  fs.writeFileSync(path.join(output, 'regional-database-checks.txt'), fixture.stdout + fixture.stderr);
  assert.equal(fixture.status, 0, fixture.stdout + fixture.stderr);
  const port = 19000 + Math.floor(Math.random() * 1000);
  const server = spawn(php, ['-S', `127.0.0.1:${port}`, '-t', root], { cwd: root, stdio: 'ignore' });
  let browser;
  try {
    browser = await chromium.launch({ headless: true, ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE } : {}) });
    for (let attempt = 0; attempt < 30; attempt++) {
      try { await fetch(`http://127.0.0.1:${port}/tests/settings_drawer_audit_fixture.php?section=selling&country=DK&currency=DKK`); break; }
      catch { await new Promise(resolve => setTimeout(resolve, 100)); }
    }
    for (const width of [1280, 390]) {
      const page = await browser.newPage({ viewport: { width, height: 950 } });
      await page.goto(`http://127.0.0.1:${port}/tests/settings_drawer_audit_fixture.php?section=selling&country=DK&currency=DKK`);
      assert.equal(await page.locator('input[name=tax_label]').count(), 1);
      assert.equal(await page.locator('input[name=legal_name]').getAttribute('maxlength'), '120'); // Settings, Selling: the business name is the invoice name.
      assert.equal(await page.locator('input[name=invoice_payment_terms]').getAttribute('maxlength'), '240');
      assert.equal(await page.locator('input[name=tax_number]').getAttribute('maxlength'), '120');
      assert.equal(await page.locator('input[name=tax_label]').getAttribute('maxlength'), '40');
      await page.locator('input[name=tax_label]').fill('VAT');
      await page.locator('input[name=tax_number]').fill('DK 12345678');
      await page.locator('input[name=tax_jurisdiction]').fill('Denmark');
      await page.locator('input[name=tax_jurisdiction]').scrollIntoViewIfNeeded();
      await page.locator('.drawer-body').evaluate(el => { el.scrollTop = el.scrollHeight; });
      assert.equal(await page.evaluate(() => document.querySelector('input[name=tax_jurisdiction]').getBoundingClientRect().bottom < document.querySelector('.settings-save').getBoundingClientRect().top), true, 'Registration fields remain reachable above Save changes');
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Selling fits ${width}px`);
      await page.screenshot({ path: path.join(output, `selling-${width}.png`), fullPage: true });
      await page.goto(`http://127.0.0.1:${port}/var/invoice-tax-evidence/prepare-invoice.html`);
      assert.equal(await page.locator('details').first().getAttribute('open'), null);
      await page.locator('summary').first().click();
      assert.equal(await page.locator('input[name=buyer_tax_id]').isVisible(), true);
      await page.locator('input[name=buyer_tax_id]').fill('BUYER-CA');
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Preparation fits ${width}px`);
      await page.screenshot({ path: path.join(output, `prepare-${width}.png`), fullPage: true });
      await page.goto(`http://127.0.0.1:${port}/var/invoice-tax-evidence/canada-hst.html`);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Invoice fits ${width}px`);
      await page.screenshot({ path: path.join(output, `canada-hst-${width}.png`), fullPage: true });
      await page.goto(`http://127.0.0.1:${port}/var/invoice-tax-evidence/legacy-invoice.html`);
      assert.match(await page.locator('.document-sheet').innerText(), /Historical document record[\s\S]*not retained/i);
      assert.equal(await page.locator('.document-sheet table').count(), 0, 'Historical record never presents reconstructed money');
      await page.screenshot({ path: path.join(output, `legacy-${width}.png`), fullPage: true });
      if (width === 1280) {
        for (const type of ['invoice', 'receipt']) {
          await page.goto(`http://127.0.0.1:${port}/var/invoice-tax-evidence/${type}.html`);
          assert.match(await page.locator('.document-sheet').innerText(), /VAT registration number: DK 12345678/);
          assert.match(await page.locator('table').innerText(), /EUR 1\.581,47/);
          await page.screenshot({ path: path.join(output, `${type}-${width}.png`), fullPage: true });
          await page.pdf({ path: path.join(output, `${type}.pdf`), format: 'A4', printBackground: true });
        }
        for (const fixture of ['us-usd','canada-gst','canada-hst','germany-vat','france-vat']) {
          await page.goto(`http://127.0.0.1:${port}/var/invoice-tax-evidence/${fixture}.html`);
          assert.match(await page.locator('.document-sheet').innerText(), /Issue date:.*\nSale date: 2026-10-10/);
          await page.screenshot({ path: path.join(output, `${fixture}.png`), fullPage: true });
          await page.pdf({ path: path.join(output, `${fixture}.pdf`), format: 'A4', printBackground: true });
        }
      }
      await page.close();
    }
    console.log('PASS: actual Selling drawer at 1280/390px, invoice and receipt render and print to PDF.');
  } finally {
    if (browser) await browser.close();
    server.kill();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
