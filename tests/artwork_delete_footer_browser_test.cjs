const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');

const rendered = spawnSync('php', [path.join(__dirname, 'artwork_delete_footer_browser_fixture.php')], {
  cwd: root,
  encoding: 'utf8',
});
assert.equal(rendered.status, 0, rendered.stderr || 'The real artwork delete footer fixture did not render.');

module.exports = async function runArtworkDeleteFooterBrowserTest(page) {
  const errors = [];
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('console', message => {
    if (message.type() === 'error') errors.push(`console: ${message.text()}`);
  });

  await page.setContent(rendered.stdout);
  await page.addStyleTag({ path: path.join(root, 'public', 'assets', 'app.css') });
  await page.addStyleTag({ path: path.join(root, 'public', 'assets', 'studio-layout.css') });
  await page.addStyleTag({ path: path.join(root, 'public', 'assets', 'mobile.css') });
  await page.addStyleTag({ path: path.join(root, 'public', 'assets', 'destructive-alert-dialog.css') });
  await page.addScriptTag({ path: path.join(root, 'public', 'assets', 'destructive-alert-dialog.js') });
  await page.evaluate(() => {
    window.submissions = 0;
    document.querySelector('.record-delete-zone form').addEventListener('submit', event => {
      event.preventDefault();
      window.submissions += 1;
    });
  });

  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: width === 1440 ? 900 : 844 });
    const placement = await page.locator('.record-delete-zone').evaluate(zone => {
      const button = zone.querySelector('button');
      const save = document.querySelector('.record-save');
      const add = document.querySelector('#add-artwork-geometry');
      const body = document.querySelector('.record-body');
      const zoneBox = zone.getBoundingClientRect();
      const buttonBox = button.getBoundingClientRect();
      const saveBox = save.getBoundingClientRect();
      const bodyBox = body.getBoundingClientRect();
      const zoneStyle = getComputedStyle(zone);
      const buttonStyle = getComputedStyle(button);
      const saveStyle = getComputedStyle(save);
      const addStyle = getComputedStyle(add);
      const content = document.querySelector('.record-tab-content');
      const geometry = style => ({
        minHeight: style.minHeight,
        paddingTop: style.paddingTop,
        paddingRight: style.paddingRight,
        paddingBottom: style.paddingBottom,
        paddingLeft: style.paddingLeft,
        borderRadius: style.borderRadius,
        fontWeight: style.fontWeight,
      });
      return {
        afterContent: Boolean(content && (content.compareDocumentPosition(zone) & Node.DOCUMENT_POSITION_FOLLOWING)),
        borderTopWidth: zoneStyle.borderTopWidth,
        borderTopStyle: zoneStyle.borderTopStyle,
        justifyContent: zoneStyle.justifyContent,
        rightGap: Math.abs(zoneBox.right - buttonBox.right),
        saveShellGap: Math.abs(bodyBox.right - saveBox.right),
        deleteShellGap: Math.abs(bodyBox.right - buttonBox.right),
        saveDeleteGap: Math.abs(saveBox.right - buttonBox.right),
        addGeometry: geometry(addStyle),
        saveGeometry: geometry(saveStyle),
        deleteGeometry: geometry(buttonStyle),
        saveBackground: saveStyle.backgroundColor,
        buttonBackground: buttonStyle.backgroundColor,
        buttonColor: buttonStyle.color,
        overflow: document.documentElement.scrollWidth > innerWidth,
      };
    });
    assert.equal(placement.afterContent, true, `${width}: delete control must follow the complete artwork tab content.`);
    assert.equal(placement.borderTopWidth, '1px', `${width}: delete control needs a 1px horizontal rule.`);
    assert.equal(placement.borderTopStyle, 'solid', `${width}: delete control rule must be solid.`);
    assert.equal(placement.justifyContent, 'flex-end', `${width}: delete button must be right-aligned.`);
    assert.ok(placement.rightGap < 1.1, `${width}: delete button must finish on the right edge of its row.`);
    assert.ok(placement.saveShellGap < 1.1, `${width}: Save must finish on the right edge of the artwork shell.`);
    assert.ok(placement.deleteShellGap < 1.1, `${width}: Delete must finish on the right edge of the artwork shell.`);
    assert.ok(placement.saveDeleteGap < 1.1, `${width}: Save and Delete must share one geometric right edge.`);
    assert.deepEqual(placement.saveGeometry, placement.addGeometry, `${width}: Save must use the Add artwork button geometry.`);
    assert.deepEqual(placement.deleteGeometry, placement.addGeometry, `${width}: Delete must use the Add artwork button geometry.`);
    assert.equal(placement.saveBackground, 'rgb(77, 112, 73)', `${width}: Save must use the app green.`);
    assert.equal(placement.buttonBackground, 'rgb(198, 40, 40)', `${width}: delete button must be true red, not orange.`);
    assert.equal(placement.buttonColor, 'rgb(255, 255, 255)', `${width}: delete label must remain readable on red.`);
    assert.equal(placement.overflow, false, `${width}: delete footer must not cause horizontal overflow.`);
    if (process.env.SCREENSHOT_DIR) {
      fs.mkdirSync(process.env.SCREENSHOT_DIR, { recursive: true });
      await page.screenshot({ path: path.join(process.env.SCREENSHOT_DIR, `artwork-delete-footer-${width}.png`), fullPage: true });
    }
  }

  const button = page.getByRole('button', { name: 'Delete artwork entry', exact: true });
  assert.equal(await page.locator('.record-ready').count(), 0, 'A complete artwork must not show the redundant green readiness container.');
  assert.equal(await button.count(), 1, 'The artwork page must expose exactly one visible delete entry control.');
  await button.click();
  const dialog = page.getByRole('alertdialog');
  await dialog.waitFor({ state: 'visible' });
  await dialog.evaluate(element => Promise.all(element.getAnimations().map(animation => animation.finished)));
  assert.equal(await dialog.locator('.museum-alert-title').textContent(), 'Delete this artwork entry?');
  const warning = await dialog.locator('#museum-alert-description').textContent();
  assert.match(warning, /A Letter Left Open/);
  assert.match(warning, /Are you sure\?/);
  assert.match(warning, /Recently deleted for 30 days/);
  assert.match(warning, /Restore brings it back as a private draft/);
  if (process.env.SCREENSHOT_DIR) {
    await page.screenshot({ path: path.join(process.env.SCREENSHOT_DIR, 'artwork-delete-warning-390.png'), fullPage: true });
  }
  const confirm = dialog.getByRole('checkbox');
  const action = dialog.getByRole('button', { name: 'Move to Recently deleted', exact: true });
  assert.equal(await confirm.count(), 1, 'Artwork deletion must require the standard explicit confirmation checkbox.');
  assert.equal(await action.isDisabled(), true, 'The destructive action must start disabled.');
  await dialog.getByRole('button', { name: 'Go back', exact: true }).click();
  assert.equal(await page.evaluate(() => window.submissions), 0, 'Cancel must leave the artwork untouched.');

  await button.click();
  assert.equal(await confirm.isChecked(), false, 'The confirmation must reset after cancellation.');
  await confirm.check();
  await action.click();
  assert.equal(await page.evaluate(() => window.submissions), 1, 'One confirmed click must submit exactly once.');
  assert.equal(await page.locator('input[name="confirm_artwork_delete"]').inputValue(), '1');
  assert.deepEqual(errors, [], 'The artwork delete footer and warning must not produce browser errors.');

  return { checks: 42 };
};

if (require.main === module) {
  const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
  (async () => {
    const browser = await chromium.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
      const result = await module.exports(page);
      console.log(`PASS artwork bottom delete control and warning (${result.checks} checks)`);
    } finally {
      await browser.close();
    }
  })().catch(error => {
    console.error(error);
    process.exitCode = 1;
  });
}
