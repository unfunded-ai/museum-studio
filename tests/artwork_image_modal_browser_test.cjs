const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const svg = (fill) => `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="800" height="1000"><rect width="800" height="1000" fill="${fill}"/></svg>`)}`;
const firstImage = svg('#d8d3ca');
const secondImage = svg('#65727d');

let checks = 0;
const failures = [];
const check = (condition, message) => {
  if (!condition) failures.push(message);
  checks += 1;
};

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.setContent(`<!doctype html><html><head><meta charset="utf-8"></head><body class="artist">
      <main class="store">
        <div class="store-grid">
          <div class="store-images">
            <button type="button" class="store-main-image" data-artwork-lightbox-open aria-label="View larger image of Fixture Work">
              <img src="${firstImage}" alt="Fixture Work" data-store-main>
            </button>
            <div class="store-thumbs">
              <button type="button" class="store-thumb is-current" data-store-thumb="${firstImage}" aria-current="true" aria-label="Show image 1 of 2"><img src="${firstImage}" alt=""></button>
              <button type="button" class="store-thumb" data-store-thumb="${secondImage}" aria-label="Show image 2 of 2"><img src="${secondImage}" alt=""></button>
            </div>
          </div>
          <div class="store-copy"><h1>Fixture Work</h1><p>Artwork facts remain beside the image.</p></div>
        </div>
      </main>
      <dialog class="artwork-lightbox" data-artwork-lightbox aria-label="Expanded artwork image">
        <div class="artwork-lightbox-frame">
          <button type="button" class="artwork-lightbox-close" data-artwork-lightbox-close aria-label="Close expanded artwork image">
            <svg viewBox="0 0 44 44" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" aria-hidden="true"><circle cx="22" cy="22" r="16"></circle><line x1="17" y1="17" x2="27" y2="27"></line><line x1="27" y1="17" x2="17" y2="27"></line></svg>
          </button>
          <img class="artwork-lightbox-image" src="${firstImage}" alt="Fixture Work" data-artwork-lightbox-image>
        </div>
      </dialog>
    </body></html>`);
    await page.addStyleTag({ path: path.join(root, 'public/assets/app.css') });
    await page.addStyleTag({ path: path.join(root, 'public/assets/appearance.css') });
    await page.addStyleTag({ path: path.join(root, 'public/assets/microsite-public.css') });
    await page.addScriptTag({ path: path.join(root, 'public/assets/app-core.js') });

    const opener = page.locator('[data-artwork-lightbox-open]');
    const main = page.locator('[data-store-main]');
    const dialog = page.locator('[data-artwork-lightbox]');
    const expanded = page.locator('[data-artwork-lightbox-image]');
    const close = page.locator('[data-artwork-lightbox-close]');
    const secondThumb = page.locator('[data-store-thumb]').nth(1);

    check(!(await dialog.isVisible()), 'Viewer starts closed');
    check(await opener.evaluate((node) => getComputedStyle(node).cursor === 'pointer'), 'Hero image uses a normal pointer cursor');
    await page.mouse.move(1430, 10);
    await page.waitForTimeout(250);
    const heroBeforeHover = await opener.evaluate((node) => Object.fromEntries(
      Array.from(getComputedStyle(node)).map((name) => [name, getComputedStyle(node).getPropertyValue(name)])
    ));
    const heroPixelsBeforeHover = await opener.screenshot();
    await opener.hover();
    await page.waitForTimeout(250);
    check(JSON.stringify(await opener.evaluate((node) => Object.fromEntries(
      Array.from(getComputedStyle(node)).map((name) => [name, getComputedStyle(node).getPropertyValue(name)])
    ))) === JSON.stringify(heroBeforeHover), 'Hero image has no mouse-over computed-style effect');
    check(crypto.createHash('sha256').update(await opener.screenshot()).digest('hex')
      === crypto.createHash('sha256').update(heroPixelsBeforeHover).digest('hex'),
    'Hero image is pixel-identical before and after mouse-over');
    await secondThumb.click();
    check(await main.getAttribute('src') === secondImage, 'Thumbnail changes the hero image');
    await opener.click();
    check(await dialog.isVisible(), 'Hero image opens the viewer');
    check(await expanded.getAttribute('src') === secondImage, 'Viewer opens the currently selected image');
    check(await expanded.getAttribute('alt') === 'Fixture Work', 'Viewer keeps the artwork alternative text');
    check(await close.evaluate((node) => document.activeElement === node), 'Close control receives focus when the viewer opens');
    await page.waitForTimeout(500);
    const desktopBox = await expanded.boundingBox();
    const desktopCloseBox = await close.boundingBox();
    const backdropAlpha = await dialog.evaluate((node) => {
      const color = getComputedStyle(node, '::backdrop').backgroundColor;
      const match = color.match(/rgba?\([^,]+,[^,]+,[^,]+(?:,\s*([\d.]+))?\)/);
      return match?.[1] === undefined ? 1 : Number(match[1]);
    });
    check(desktopBox && desktopBox.width <= 1408 && desktopBox.height <= 896, 'Expanded image remains inside the desktop viewport');
    check(Math.abs(backdropAlpha - 0.4) <= 0.01, 'Viewer background is 60% transparent');
    check(desktopBox && desktopCloseBox
      && Math.abs((desktopCloseBox.x + desktopCloseBox.width) - (desktopBox.x + desktopBox.width)) <= 2
      && desktopBox.y - (desktopCloseBox.y + desktopCloseBox.height) >= 18
      && desktopBox.y - (desktopCloseBox.y + desktopCloseBox.height) <= 22,
    'Close control follows the supplied design above the image edge');
    check(await close.locator('svg').getAttribute('stroke-linecap') === 'round'
      && await close.locator('svg circle').count() === 1
      && await close.locator('svg line').count() === 2,
    'Close icon uses the supplied crisp circle and two-line X');
    if (process.env.ARTWORK_MODAL_SCREENSHOT) await page.screenshot({ path: process.env.ARTWORK_MODAL_SCREENSHOT, fullPage: true });

    await close.click();
    check(!(await dialog.isVisible()), 'Close control closes the viewer');
    check(await opener.evaluate((node) => document.activeElement === node), 'Close control returns focus to the hero image');

    await page.keyboard.press('Enter');
    check(await dialog.isVisible(), 'Keyboard opens the viewer from the hero image');
    await page.keyboard.press('Escape');
    check(!(await dialog.isVisible()), 'Escape closes the viewer');
    check(await opener.evaluate((node) => document.activeElement === node), 'Escape returns focus to the hero image');

    await opener.click();
    await page.mouse.click(4, 4);
    check(!(await dialog.isVisible()), 'Clicking the frosted backdrop closes the viewer');

    await page.setViewportSize({ width: 390, height: 844 });
    await opener.click();
    const phoneBox = await expanded.boundingBox();
    const phoneCloseBox = await close.boundingBox();
    check(phoneBox && phoneBox.x >= 0 && phoneBox.y >= 0 && phoneBox.x + phoneBox.width <= 390 && phoneBox.y + phoneBox.height <= 844, 'Expanded image fits the phone viewport');
    check(phoneCloseBox && phoneCloseBox.x >= 0 && phoneCloseBox.y >= 0 && phoneCloseBox.x + phoneCloseBox.width <= 390 && phoneCloseBox.y + phoneCloseBox.height <= 844, 'Close control remains beside the image inside the phone viewport');
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Viewer creates no horizontal phone overflow');
    check(errors.length === 0, `Viewer produces no browser errors: ${errors.join(' | ')}`);
    assert.deepEqual(failures, [], failures.join(' | '));

    console.log(`${checks} artwork image modal browser checks passed.`);
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
