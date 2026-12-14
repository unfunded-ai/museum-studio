const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const origin = process.env.STUDIO_ORIGIN || 'http://127.0.0.1:8919';
const paintingPath = '/?page=public-artwork&studio=alex-rowan-studio-7ea99af7&slug=held-in-the-margin&site=alex-rowan&site_page=work';
const sculpturePath = '/?page=public-artwork&studio=alex-rowan-studio-7ea99af7&slug=starter-sculpture-09&site=alex-rowan&site_page=work';

function check(condition, label) {
  if (!condition) throw new Error(`FAIL: ${label}`);
  process.stdout.write(`PASS: ${label}\n`);
}

(async () => {
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  const page = await browser.newPage({ viewport: { width: 1400, height: 1000 } });
  const browserErrors = [];
  page.on('pageerror', error => browserErrors.push(error.message));

  try {
    await page.goto(origin + paintingPath, { waitUntil: 'networkidle' });
    const paintingGeometry = await page.evaluate(() => {
      const hero = document.querySelector('[data-store-main]');
      const rail = document.querySelector('.store-thumbs');
      const second = document.querySelectorAll('[data-store-thumb]')[1];
      const heroRect = hero.getBoundingClientRect();
      const railRect = rail.getBoundingClientRect();
      const style = getComputedStyle(hero);
      return {
        heroLeft: heroRect.left,
        heroHeight: heroRect.height,
        railLeft: railRect.left,
        objectFit: style.objectFit,
        objectPosition: style.objectPosition,
        secondTarget: second && second.getAttribute('data-store-thumb'),
      };
    });
    check(Math.abs(paintingGeometry.heroLeft - paintingGeometry.railLeft) <= 1, 'Hero and thumbnail rail share the same left edge');
    check(paintingGeometry.heroHeight <= 600, 'Selected artwork hero never exceeds 600px high');
    check(paintingGeometry.objectFit === 'contain', 'Hero shows the complete artwork');
    check(['0% 0%', 'left top'].includes(paintingGeometry.objectPosition), 'Hero artwork is anchored top-left');

    await page.locator('[data-store-thumb]').nth(1).click();
    check(
      await page.locator('[data-store-main]').getAttribute('src') === paintingGeometry.secondTarget,
      'A genuine alternate photograph still changes the hero'
    );

    await page.goto(origin + sculpturePath, { waitUntil: 'networkidle' });
    const sculptureState = await page.evaluate(() => {
      const interactive = [...document.querySelectorAll('[data-store-thumb]')];
      const placeholders = [...document.querySelectorAll('.store-thumb.has-perspective-label')];
      const widths = placeholders.map(tile => {
        const line = tile.querySelector('.store-thumb-perspective > span');
        const tileWidth = tile.getBoundingClientRect().width;
        return line ? line.getBoundingClientRect().width / tileWidth : 1;
      });
      const lowerPlacement = placeholders.every(tile => {
        const label = tile.querySelector('.store-thumb-perspective');
        const tileRect = tile.getBoundingClientRect();
        const labelRect = label.getBoundingClientRect();
        return labelRect.top >= tileRect.top + tileRect.height * 0.79 && labelRect.bottom <= tileRect.bottom + 1;
      });
      return {
        interactiveCount: interactive.length,
        placeholderCount: placeholders.length,
        placeholderButtons: placeholders.filter(tile => tile.tagName === 'BUTTON').length,
        placeholdersWithTargets: placeholders.filter(tile => tile.hasAttribute('data-store-thumb')).length,
        primarySrc: document.querySelector('[data-store-main]').getAttribute('src'),
        lastTarget: placeholders.at(-1)?.getAttribute('data-store-thumb'),
        maxTextRatio: Math.max(...widths),
        minTextRatio: Math.min(...widths),
        lowerPlacement,
      };
    });
    check(sculptureState.interactiveCount === 5, 'All five sculpture thumbnails are linked controls');
    check(sculptureState.placeholderCount === 4, 'Four perspective placeholders are displayed');
    check(sculptureState.placeholderButtons === 4 && sculptureState.placeholdersWithTargets === 4, 'Every perspective thumbnail is clickable');
    check(sculptureState.lastTarget === sculptureState.primarySrc, 'Perspective thumbnails link to the clean sculpture image');
    check(
      sculptureState.maxTextRatio <= 0.36 && sculptureState.minTextRatio >= 0.27,
      `Perspective wording spans about one third of each thumbnail (measured ${sculptureState.minTextRatio.toFixed(3)}–${sculptureState.maxTextRatio.toFixed(3)})`
    );
    check(sculptureState.lowerPlacement, 'Perspective wording remains in the lower 20%');
    await page.locator('.store-thumb.has-perspective-label').last().click();
    check(await page.locator('.store-thumb.has-perspective-label').last().getAttribute('aria-current') === 'true', 'Clicking a perspective thumbnail visibly selects it');
    check(await page.locator('[data-store-main]').getAttribute('src') === sculptureState.primarySrc, 'Linked perspective view keeps the source bitmap clean');
    const heroPerspective = await page.locator('[data-store-main-label]').evaluate(label => {
      const image = label.closest('.store-main-image').querySelector('[data-store-main]');
      const imageBox = image.getBoundingClientRect();
      const aspect = image.naturalWidth / image.naturalHeight;
      const hero = {
        left: imageBox.left,
        top: imageBox.top,
        width: Math.min(imageBox.width, imageBox.height * aspect),
        height: Math.min(imageBox.height, imageBox.width / aspect),
      };
      hero.bottom = hero.top + hero.height;
      const box = label.getBoundingClientRect();
      const line = label.querySelector('span').getBoundingClientRect();
      return {
        hidden: label.hidden,
        text: label.textContent.replace(/\s+/g, ' ').trim(),
        lower: box.top >= hero.top + hero.height * 0.79 && box.bottom <= hero.bottom + 1,
        lineRatio: line.width / hero.width,
        centered: Math.abs((box.left + box.width / 2) - (hero.left + hero.width / 2)) <= 1,
      };
    });
    check(!heroPerspective.hidden && heroPerspective.text === 'This could be a 5th perspective', 'Clicked perspective opens its CSS label in the hero');
    check(heroPerspective.lower, 'Selected hero label remains in the lower 20%');
    check(
      heroPerspective.lineRatio >= 0.27 && heroPerspective.lineRatio <= 0.36,
      `Selected hero label spans about one third of the image (measured ${heroPerspective.lineRatio.toFixed(3)})`
    );
    check(heroPerspective.centered, 'Selected hero label is horizontally centered on the visible image');
    const desktopCssCenter = await page.locator('[data-store-main-label]').evaluate(label => {
      label.style.removeProperty('left');
      label.style.removeProperty('width');
      const imageElement = label.closest('.store-main-image').querySelector('[data-store-main]');
      const imageBox = imageElement.getBoundingClientRect();
      const visibleWidth = Math.min(imageBox.width, imageBox.height * imageElement.naturalWidth / imageElement.naturalHeight);
      const image = { left: imageBox.left, width: visibleWidth };
      const frame = label.closest('.store-main-image').getBoundingClientRect();
      const box = label.getBoundingClientRect();
      return {
        delta: Math.abs((box.left + box.width / 2) - (image.left + image.width / 2)),
        imageWidth: image.width,
        frameWidth: frame.width,
        labelWidth: box.width,
      };
    });
    check(
      desktopCssCenter.delta <= 1,
      `Desktop hero label is centered by layout even without runtime coordinates (image ${desktopCssCenter.imageWidth}px, frame ${desktopCssCenter.frameWidth}px, label ${desktopCssCenter.labelWidth}px)`
    );
    await page.locator('[data-store-thumb]').first().click();
    check(await page.locator('[data-store-main-label]').getAttribute('hidden') !== null, 'Selecting the clean primary hides the perspective label');

    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload({ waitUntil: 'networkidle' });
    await page.locator('.store-thumb.has-perspective-label').last().click();
    const phoneCenters = await page.locator('[data-store-main-label]').evaluate(label => {
      const imageElement = label.closest('.store-main-image').querySelector('[data-store-main]');
      const imageBox = imageElement.getBoundingClientRect();
      const visibleWidth = Math.min(imageBox.width, imageBox.height * imageElement.naturalWidth / imageElement.naturalHeight);
      const image = { left: imageBox.left, width: visibleWidth };
      const box = label.getBoundingClientRect();
      return Math.abs((box.left + box.width / 2) - (image.left + image.width / 2));
    });
    check(phoneCenters <= 1, 'Phone hero label remains horizontally centered');
    check(browserErrors.length === 0, 'No browser errors occurred');

    process.stdout.write('Sample artwork thumbnail browser checks passed.\n');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error.message || error);
  process.exit(1);
});
