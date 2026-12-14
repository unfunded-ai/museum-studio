'use strict';
/* Real browser: Tab goes from "Artwork title" to "Series", skipping the grey "?" marks,
   and the help card still opens on hover. Covers the app script and the sign-up script. */
const assert = require('node:assert/strict'), path = require('node:path');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '..');

const form = `<form>
 <label>Artwork title <span class="help-dot" title="Enter the final title exactly as it should appear.">?</span> <input name="title"></label>
 <label>Series <span class="help-dot" title="A group of works made together.">?</span> <input name="series"></label>
 <label>Price <span class="help-dot" title="What you are asking.">?</span> <input name="price"></label>
 <h2>Page title <span class="helpmark"><button type="button" class="helpmark-q" tabindex="-1" aria-label="What is this?">?</button><span class="helpmark-pop" role="tooltip">Page level help.</span></span></h2>
 <label>Notes <input name="notes"></label>
</form>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    for (const script of ['public/assets/app-core.js', 'public/assets/signup-help.js']) {
      const page = await browser.newPage();
      await page.setContent('<!doctype html><html><body>' + form + '</body></html>');
      await page.addScriptTag({ path: path.join(root, script) });
      await page.focus('input[name=title]');
      const seen = [];
      for (let i = 0; i < 3; i++) {
        await page.keyboard.press('Tab');
        seen.push(await page.evaluate(() => document.activeElement.name || document.activeElement.className));
      }
      assert.deepEqual(seen, ['series', 'price', 'notes'], `${script}: Tab must go field to field, got ${seen}`);
      if (script.endsWith('app-core.js')) {
        // Hover (and a click on the page-title mark) still show the card, as before.
        const dot = page.locator('.help-dot').first();
        await dot.hover();
        assert(await page.locator('.help-bubble.is-visible').count() === 1, 'hover opens the card');
        await page.mouse.move(0, 0);
        assert(await page.locator('.help-bubble.is-visible').count() === 0, 'leaving closes the card');
        const mark = page.locator('.helpmark-q');
        await mark.hover();
        assert(await page.locator('.help-bubble.is-visible').count() === 1, 'page-title mark opens on hover');
        await page.mouse.move(0, 0);
        await mark.click();
        assert(await page.locator('.help-bubble.is-visible').count() === 1, 'page-title mark opens on click');
      }
      console.log('PASS ' + script + ': Tab skips the help marks');
      await page.close();
    }
  } finally { await browser.close(); }
})().catch((e) => { console.error(e); process.exitCode = 1; });
