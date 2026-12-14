const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const svg = (fill, width, height) => `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="${fill}"/></svg>`)}`;
const portraitImage = svg('#d8d3ca', 600, 1800);
const landscapeImage = svg('#65727d', 1800, 600);

let checks = 0;
const check = (condition, message) => {
  assert(condition, message);
  checks += 1;
};

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.setContent(`<!doctype html><html><head><meta charset="utf-8"></head><body class="artist">
      <div class="artist-inner">
        <main class="store">
          <div class="store-grid">
            <div class="store-images">
              <button type="button" class="store-main-image" data-artwork-lightbox-open aria-label="View larger image of Fixture Work">
                <img src="${portraitImage}" alt="Fixture Work" data-store-main>
              </button>
              <div class="store-thumbs">
                <button type="button" class="store-thumb is-current" data-store-thumb="${portraitImage}" aria-current="true" aria-label="Show image 1 of 2"><img src="${portraitImage}" alt=""></button>
                <button type="button" class="store-thumb" data-store-thumb="${landscapeImage}" aria-label="Show image 2 of 2"><img src="${landscapeImage}" alt=""></button>
              </div>
            </div>
            <div class="store-copy">
              <div class="store-eyebrow">SCULPTURE, 2026</div>
              <h1>Fixture Work</h1>
              <p class="store-caption">A focused artwork page fixture.</p>
              <div class="store-specs">
                <div><div class="store-spec-label">MEDIUM</div><div class="store-spec-value">Mixed media</div></div>
                <div><div class="store-spec-label">DIMENSIONS</div><div class="store-spec-value">33 × 11 × 8 in</div></div>
              </div>
              <div class="store-price"><div class="store-amount">$4,600.00</div></div>
              <button type="button" class="store-acquire">Inquire about this work</button>
              <div class="store-links"><span>Request a studio visit</span></div>
              <div class="store-assurances">
                <div><span>Ships with a hand signed certificate of authenticity</span></div>
                <div><span>Ships from Los Angeles, CA, fully insured</span></div>
              </div>
            </div>
          </div>
        </main>
        <dialog class="artwork-lightbox" data-artwork-lightbox aria-label="Expanded artwork image">
          <div class="artwork-lightbox-frame">
            <button type="button" class="artwork-lightbox-close" data-artwork-lightbox-close aria-label="Close expanded artwork image">Close</button>
            <img class="artwork-lightbox-image" src="${portraitImage}" alt="Fixture Work" data-artwork-lightbox-image>
          </div>
        </dialog>
      </div>
    </body></html>`);
    await page.addStyleTag({ path: path.join(root, 'public/assets/app.css') });
    await page.addStyleTag({ path: path.join(root, 'public/assets/appearance.css') });
    await page.addStyleTag({ path: path.join(root, 'public/assets/microsite-public.css') });
    await page.addScriptTag({ path: path.join(root, 'public/assets/app-core.js') });

    const main = page.locator('[data-store-main]');
    const secondThumb = page.locator('[data-store-thumb]').nth(1);
    const assurance = page.locator('.store-assurances');

    await main.evaluate((image) => image.complete || new Promise((resolve) => image.addEventListener('load', resolve, { once: true })));
    await page.waitForTimeout(50);

    const desktopGeometry = async () => {
      const imageBox = await main.boundingBox();
      const imageColumn = await page.locator('.store-images').boundingBox();
      const assuranceBox = await assurance.boundingBox();
      return { imageBox, imageColumn, assuranceBox };
    };

    const portrait = await desktopGeometry();
    check(portrait.imageBox && portrait.imageColumn && Math.abs(portrait.imageBox.x - portrait.imageColumn.x) <= 1, 'Portrait hero is left-aligned with the image column');
    check(await main.evaluate((image) => getComputedStyle(image).objectPosition === '0% 0%'), 'Portrait artwork pixels are anchored to the top left');
    check(portrait.imageBox && portrait.assuranceBox && portrait.imageBox.y + portrait.imageBox.height <= portrait.assuranceBox.y + portrait.assuranceBox.height + 1, 'Portrait hero does not extend below the Ships from line');

    await secondThumb.click();
    await main.evaluate((image) => image.complete || new Promise((resolve) => image.addEventListener('load', resolve, { once: true })));
    await page.waitForTimeout(50);
    const landscape = await desktopGeometry();
    check(await main.getAttribute('src') === landscapeImage, 'Thumbnail selection replaces the hero image');
    check(landscape.imageBox && landscape.imageColumn && Math.abs(landscape.imageBox.x - landscape.imageColumn.x) <= 1, 'Landscape hero remains left-aligned with the image column');
    check(await main.evaluate((image) => getComputedStyle(image).objectPosition === '0% 0%'), 'Landscape artwork pixels remain anchored to the top left');
    check(landscape.imageBox && landscape.assuranceBox && landscape.imageBox.y + landscape.imageBox.height <= landscape.assuranceBox.y + landscape.assuranceBox.height + 1, 'Landscape hero does not extend below the Ships from line');
    if (process.env.ARTWORK_HERO_SCREENSHOT) await page.screenshot({ path: process.env.ARTWORK_HERO_SCREENSHOT, fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForTimeout(50);
    const phoneImage = await main.boundingBox();
    const phoneColumn = await page.locator('.store-images').boundingBox();
    check(phoneImage && phoneColumn && phoneImage.x >= phoneColumn.x - 1 && phoneImage.x + phoneImage.width <= phoneColumn.x + phoneColumn.width + 1, 'Phone hero remains inside its image column');
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Artwork page creates no horizontal phone overflow');
    check(errors.length === 0, `Artwork geometry produces no browser errors: ${errors.join(' | ')}`);

    console.log(`${checks} artwork hero geometry browser checks passed.`);
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
