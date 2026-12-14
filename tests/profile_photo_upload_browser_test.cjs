const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');
const {chromium} = require('playwright');

const port = 8902;
const origin = `http://127.0.0.1:${port}`;
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', '.'], {
  cwd: process.cwd(),
  stdio: 'ignore',
});
let browser;

async function waitForServer(url) {
  for (let attempt = 0; attempt < 50; attempt += 1) {
    try {
      if ((await fetch(url)).ok) return;
    } catch (_) {}
    await delay(100);
  }
  assert.fail(`Fixture did not start: ${url}`);
}

(async () => {
  const fixture = `${origin}/tests/profile_photo_upload_browser_fixture.php`;
  await waitForServer(fixture);

  browser = await chromium.launch({headless: true});
  const page = await browser.newPage();
  await page.goto(fixture, {waitUntil: 'networkidle'});

  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
    'base64'
  );
  await page.locator('[data-profile-photo-input]').setInputFiles({
    name: 'portrait.png',
    mimeType: 'image/png',
    buffer: png,
  });

  const responsePromise = page.waitForResponse((response) =>
    response.url() === fixture && response.request().method() === 'POST'
  );
  await page.getByRole('button', {name: 'Save photo'}).click();
  const response = await responsePromise;
  await page.waitForLoadState('networkidle');

  assert.equal(response.status(), 200, 'profile photo POST did not succeed');
  const status = page.locator('[data-upload-status]');
  assert.equal(await status.getAttribute('data-upload-status'), 'stored', 'uploaded profile photo was not stored');

  const saved = page.locator('[data-saved-photo]');
  assert.equal(await saved.count(), 1, 'stored profile photo was not rendered');
  assert.equal(
    await saved.evaluate((image) => image.complete && image.naturalWidth > 0),
    true,
    'stored profile photo could not be loaded by the browser'
  );

  const storedName = await status.getAttribute('data-file-name');
  assert.match(storedName || '', /^[a-f0-9]{40}\.png$/, 'stored profile photo did not receive a safe generated filename');
  await page.goto(`${fixture}?cleanup=${encodeURIComponent(storedName)}`);

  console.log('PASS: a real multipart profile photo upload is stored and rendered.');
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
}).finally(async () => {
  if (browser) await browser.close();
  server.kill();
});
