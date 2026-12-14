// Read-only visual regression: render published artwork pages with this checkout's stylesheet.
// NODE_PATH may point to an installed Playwright package. No production content is changed.
const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const out = process.env.HEADING_EVIDENCE_DIR || path.join(root, 'var', 'work-heading-evidence');
fs.mkdirSync(out, { recursive: true });
const css = fs.readFileSync(path.join(root, 'public/assets/app.css'), 'utf8');
async function measure(page) {
  return page.evaluate(() => {
    const inspect = selector => {
      const el = document.querySelector(selector);
      if (!el) return null;
      const s = getComputedStyle(el), r = el.getBoundingClientRect();
      return { text: el.textContent, size: parseFloat(s.fontSize), family: s.fontFamily,
        color: s.color, x: r.x, y: r.y + scrollY, width: r.width, height: r.height };
    };
    return { heading: inspect('.store-about .store-about-label'),
      body: inspect('.store-about-copy'), title: inspect('.store-copy h1'),
      related: inspect('.store-also .store-about-label'), hero: inspect('.store-main-image'),
      content: document.body.innerText,
      links: [...document.querySelectorAll('a')].map(a => a.href),
      overflow: document.documentElement.scrollWidth > innerWidth };
  });
}
(async () => {
  const browser = await chromium.launch({ headless: true });
  const results = [];
  try {
    for (const host of ['alexrowanone', 'alexrowantwo', 'alexrowanthree']) {
      const context = await browser.newContext();
      try {
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.goto(`https://${host}.example.com/?page=microsite-public&site=${host}&site_page=work`, { waitUntil: 'networkidle' });
        const matching = page.locator('a[href*="slug=saffron-weather"]');
        const url = await (await matching.count() ? matching : page.locator('a[href*="public-artwork"]')).first().getAttribute('href');
        assert.ok(url, `${host}: Published artwork link`);
        const artwork = new URL(url, `https://${host}.example.com/`).href;
        for (const width of [1779, 390]) {
          await page.unroute('**/assets/app.css*');
          await page.unroute(artwork);
          await page.setViewportSize({ width, height: 1000 });
          const response = await page.goto(artwork, { waitUntil: 'networkidle' });
          const html = await response.text();
          await page.evaluate(() => document.fonts.ready);
          const before = await measure(page);
          let replaced = false;
          // Keep randomized related-artwork choices identical for the before/after comparison.
          await page.route(artwork, route => route.fulfill({ status: 200, contentType: 'text/html', body: html }));
          await page.route('**/assets/app.css*', route => {
            replaced = true;
            return route.fulfill({ status: 200, contentType: 'text/css', body: css });
          });
          await page.reload({ waitUntil: 'networkidle' });
          await page.evaluate(() => document.fonts.ready);
          const after = await measure(page);
          assert.ok(replaced, 'Checkout stylesheet actually loaded');
          assert.equal(after.heading.size, 28);
          assert.ok(after.heading.size > after.body.size, 'Section heading larger than description');
          assert.ok(after.heading.size < after.title.size, 'Section heading smaller than artwork title');
          assert.equal(after.heading.family, before.heading.family, 'Existing font preserved');
          assert.equal(after.heading.color, before.heading.color, 'Existing color preserved');
          assert.deepEqual(after.title, before.title, 'Artwork title geometry preserved');
          assert.deepEqual(after.hero, before.hero, 'Artwork geometry preserved');
          assert.equal(after.related?.size, before.related?.size, 'Related heading unchanged');
          assert.equal(after.body.size, before.body.size, 'Description size preserved');
          assert.equal(after.heading.x, before.heading.x, 'Left alignment preserved');
          assert.equal(after.body.width, before.body.width, 'Description width preserved');
          assert.equal(after.content, before.content, 'All page text preserved');
          assert.deepEqual(after.links, before.links, 'All navigation preserved');
          assert.equal(after.overflow, false, 'No horizontal overflow');
          assert.deepEqual(errors, [], 'No page JavaScript errors');
          await page.locator('.store-about').scrollIntoViewIfNeeded();
          await page.screenshot({ path: path.join(out, `${host}-${width}.png`) });
          // The smallest supported title reaches 26px on phones. Keep the hierarchy there too.
          await page.evaluate(() => document.body.style.setProperty('--artist-responsive-heading-size', '26px'));
          const smallTitle = await measure(page);
          assert.ok(smallTitle.heading.size < smallTitle.title.size, 'Small-title setting keeps title hierarchy');
          assert.ok(smallTitle.heading.size > smallTitle.body.size, 'Small-title setting still exceeds body text');
          results.push({ host, width, url: artwork, before, after });
        }
      } finally { await context.close(); }
    }
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(results, null, 2));
    console.log(`PASS: ${results.length} desktop/phone comparisons; browser contexts closed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
