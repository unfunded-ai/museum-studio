const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const origin = process.env.PAGINATION_ORIGIN || 'http://127.0.0.1:8924';
const fixture = origin + '/tests/microsite_work_pagination_browser_fixture.php';
const previewFixture = fixture + '?site_preview=draft-token&preview=1';
const out = path.resolve(__dirname, '../docs/microsite-evidence/work-pagination-20260913');
fs.mkdirSync(out, { recursive: true });

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const errors = [];
  const checks = [];
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
    page.on('response', response => { if (response.status() >= 400) errors.push(response.status() + ' ' + response.url()); });

    await page.goto(previewFixture);
    assert.equal(await page.locator('.gallery-work').count(), 24);
    assert.equal((await page.locator('.gallery-page-status').textContent()).trim(), 'Page 1 of 3');
    assert.equal(await page.getByText('Previous', { exact: true }).getAttribute('aria-disabled'), 'true');
    const desktopGeometry = await page.locator('.gallery-pagination').evaluate(element => {
      const style = getComputedStyle(element);
      const box = element.getBoundingClientRect();
      const previous = element.querySelector('.gallery-page-previous').getBoundingClientRect();
      const status = element.querySelector('.gallery-page-status').getBoundingClientRect();
      const next = element.querySelector('.gallery-page-next').getBoundingClientRect();
      return {
        borderTopStyle: style.borderTopStyle,
        display: style.display,
        width: box.width,
        previousHeight: previous.height,
        statusOffset: Math.abs((status.left + status.width / 2) - (box.left + box.width / 2)),
        nextRightOffset: Math.abs(next.right - box.right),
      };
    });
    assert.equal(desktopGeometry.borderTopStyle, 'solid', 'Pagination must be visually separated from the artwork grid.');
    assert.equal(desktopGeometry.display, 'grid', 'Pagination must keep Previous, status and Next aligned.');
    assert(desktopGeometry.previousHeight >= 44, 'Pagination controls must have a comfortable target.');
    assert(desktopGeometry.statusOffset < 1, 'Page status must be centered.');
    assert(desktopGeometry.nextRightOffset < 1, 'Next must align to the right edge.');
    checks.push('desktop page-one layout');
    await page.screenshot({ path: path.join(out, 'desktop-page-1.png'), fullPage: true });

    await page.getByRole('link', { name: 'Next', exact: true }).click();
    assert.equal(new URL(page.url()).searchParams.get('work_page'), '2');
    assert.equal(new URL(page.url()).searchParams.get('site_preview'), 'draft-token');
    assert.equal(new URL(page.url()).searchParams.get('preview'), '1');
    assert.equal(await page.locator('.gallery-work').count(), 24);
    assert.equal((await page.locator('.gallery-work h2').first().textContent()).trim(), 'Work 25');
    assert.equal((await page.locator('.gallery-work h2').last().textContent()).trim(), 'Work 48');
    assert.equal((await page.locator('.gallery-page-status').textContent()).trim(), 'Page 2 of 3');
    await page.goBack();
    assert.equal((await page.locator('.gallery-page-status').textContent()).trim(), 'Page 1 of 3');
    checks.push('next and browser-back navigation');

    await page.getByRole('link', { name: 'Paintings', exact: true }).click();
    assert.equal(new URL(page.url()).searchParams.get('kind'), 'painting');
    assert.equal(new URL(page.url()).searchParams.has('work_page'), false);
    assert.equal(new URL(page.url()).searchParams.get('site_preview'), 'draft-token');
    assert.equal(await page.locator('.gallery-work').count(), 24);
    assert.equal((await page.locator('.gallery-page-status').textContent()).trim(), 'Page 1 of 2');
    await page.getByRole('link', { name: 'Next', exact: true }).click();
    assert.equal(await page.locator('.gallery-work').count(), 6);
    assert.equal((await page.locator('.gallery-work h2').first().textContent()).trim(), 'Work 25');
    assert.equal((await page.locator('.gallery-work h2').last().textContent()).trim(), 'Work 30');
    assert.equal(await page.getByText('Next', { exact: true }).getAttribute('aria-disabled'), 'true');
    checks.push('filter-aware pagination');

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(previewFixture + '&work_page=2');
    const phoneGeometry = await page.locator('.gallery-pagination').evaluate(element => {
      const box = element.getBoundingClientRect();
      return {
        left: box.left,
        right: box.right,
        viewport: innerWidth,
        controlHeights: [...element.querySelectorAll('.gallery-page-link')].map(item => item.getBoundingClientRect().height),
        documentWidth: document.documentElement.scrollWidth,
      };
    });
    assert(phoneGeometry.left >= 0 && phoneGeometry.right <= phoneGeometry.viewport, 'Phone pagination must remain inside the viewport.');
    assert(phoneGeometry.controlHeights.every(height => height >= 44), 'Phone Previous and Next controls must remain easy to tap.');
    assert(phoneGeometry.documentWidth <= 390, 'Pagination must not introduce horizontal overflow.');
    checks.push('phone layout and touch targets');
    await page.screenshot({ path: path.join(out, 'phone-page-2.png'), fullPage: true });

    assert.deepEqual(errors, []);
    fs.writeFileSync(path.join(out, 'result.json'), JSON.stringify({ at: new Date().toISOString(), checks, errors, desktopGeometry, phoneGeometry }, null, 2));
    console.log(JSON.stringify({ checks, errors }));
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
