// Add an artwork: the form adds up the chosen pictures against the server's
// real whole-upload limit and says so before sending. If the server still
// refuses, the typed words come back on the returned form.
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');
const {chromium} = require('playwright');

const port = 8913;
const origin = `http://127.0.0.1:${port}`;
const fixture = `${origin}/tests/artwork_new_upload_too_large_browser_fixture.php`;
const message = 'Your pictures were too large to send together. Add them in smaller groups or use smaller files.';
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', '.'], {cwd: process.cwd(), stdio: 'ignore'});
let browser;

async function waitForServer(url) {
  for (let attempt = 0; attempt < 50; attempt += 1) {
    try { if ((await fetch(url)).ok) return; } catch (_) {}
    await delay(100);
  }
  assert.fail(`Fixture did not start: ${url}`);
}

const picture = (name, bytes) => ({name, mimeType: 'image/jpeg', buffer: Buffer.alloc(bytes, 1)});

(async () => {
  await waitForServer(fixture);
  browser = await chromium.launch({headless: true});
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto(fixture, {waitUntil: 'networkidle'});

  // Two pictures, each under the server's 1 MB, together over it.
  await page.locator('input[name="primary_image"]').setInputFiles(picture('front.jpg', 600 * 1024));
  await page.locator('input[name="additional_images[]"]').setInputFiles([picture('side.jpg', 600 * 1024)]);
  assert.equal(await page.locator('[data-image-error]').textContent(), message, 'pictures over the server limit together were not named before sending');
  let sent = false;
  page.on('request', (request) => { if (request.method() === 'POST') sent = true; });
  await page.getByRole('button', {name: 'Save artwork as draft'}).click();
  await delay(300);
  assert.equal(sent, false, 'the form was sent although the pictures are over the server limit');

  // One picture over the server's own per-file limit is named.
  await page.locator('input[name="additional_images[]"]').setInputFiles([]);
  await page.locator('input[name="primary_image"]').setInputFiles(picture('huge.jpg', 1200 * 1024));
  assert.match(await page.locator('[data-image-error]').textContent(), /huge\.jpg is larger than 1 MB\./, 'a picture over the server file limit was not named');

  // Within the limit, the form sends and keeps the typed words for the trip.
  // The server refuses anyway and sends the artist back to the returned form.
  await page.goto(`${fixture}?refuse=1`, {waitUntil: 'networkidle'});
  await page.evaluate(() => { document.querySelector('[data-artwork-form]').action = '?refuse=1'; });
  await page.locator('input[name="primary_image"]').setInputFiles(picture('small.jpg', 200 * 1024));
  assert.equal(await page.locator('[data-image-error]').textContent(), '', 'a picture within the limit was refused');
  await page.locator('input[name="title"]').fill('Night Garden');
  await page.locator('textarea[name="concept_note"]').fill('Painted over one long winter.');
  await page.locator('input[value="Sculpture"]').check();
  await Promise.all([page.waitForURL(/returned=1/), page.getByRole('button', {name: 'Save artwork as draft'}).click()]);
  await page.waitForLoadState('networkidle');

  // The returned form puts the typed words back.
  assert.equal(await page.locator('input[name="title"]').inputValue(), 'Night Garden', 'the title was lost');
  assert.equal(await page.locator('textarea[name="concept_note"]').inputValue(), 'Painted over one long winter.', 'the note was lost');
  assert.equal(await page.locator('input[value="Sculpture"]').isChecked(), true, 'the chosen kind of work was lost');
  assert.equal(await page.locator('input[name="csrf_token"]').inputValue(), 'fixture', 'the fresh security token was overwritten');
  assert.equal(await page.locator('[data-image-error]').textContent(), message, 'the returned form does not say why');

  // The kept words are used once. A later fresh form starts empty.
  await page.goto(`${fixture}?returned=1`, {waitUntil: 'networkidle'});
  assert.equal(await page.locator('input[name="title"]').inputValue(), '', 'kept words were reused a second time');

  const keptKeys = () => page.evaluate(() => Object.keys(sessionStorage).filter((key) => key.startsWith('studio.addArtworkTypedWords')));
  const fillAndSend = async (url, title) => {
    await page.goto(url, {waitUntil: 'networkidle'});
    await page.locator('input[name="primary_image"]').setInputFiles(picture('small.jpg', 200 * 1024));
    await page.locator('input[name="title"]').fill(title);
    await Promise.all([page.waitForLoadState('networkidle'), page.getByRole('button', {name: 'Save artwork as draft'}).click()]);
  };

  // A successful save lands on another page: the kept words are cleared there.
  await fillAndSend(fixture, 'Saved Work');
  await page.waitForSelector('text=SENT');
  assert.deepEqual(await keptKeys(), [], 'kept words stayed behind after a successful save');

  // Any page that is not the returned form clears them, and so does a fresh form.
  await page.evaluate(() => sessionStorage.setItem('studio.addArtworkTypedWords.1', '{"title":"Left behind"}'));
  await page.goto(`${fixture}?plain=1`, {waitUntil: 'networkidle'});
  assert.deepEqual(await keptKeys(), [], 'another page did not clear the kept words');
  await page.evaluate(() => sessionStorage.setItem('studio.addArtworkTypedWords.1', '{"title":"Left behind"}'));
  await page.goto(fixture, {waitUntil: 'networkidle'});
  assert.equal(await page.locator('input[name="title"]').inputValue(), '', 'a fresh form took old kept words');
  assert.deepEqual(await keptKeys(), [], 'a fresh form did not clear the kept words');

  // Words are kept per studio: studio 2's returned form never shows studio 1's words.
  await page.evaluate(() => sessionStorage.setItem('studio.addArtworkTypedWords.1', '{"title":"Studio one words"}'));
  await page.goto(`${fixture}?returned=1&studio=2`, {waitUntil: 'networkidle'});
  assert.equal(await page.locator('input[name="title"]').inputValue(), '', 'another studio\'s kept words appeared');
  assert.deepEqual(await keptKeys(), [], 'another studio\'s kept words were left behind');
  await page.evaluate(() => sessionStorage.setItem('studio.addArtworkTypedWords.2', '{"title":"Studio two words"}'));
  await page.goto(`${fixture}?returned=1&studio=2`, {waitUntil: 'networkidle'});
  assert.equal(await page.locator('input[name="title"]').inputValue(), 'Studio two words', 'the same studio\'s kept words did not come back');

  assert.deepEqual(errors, [], `page errors: ${errors.join('; ')}`);
  console.log('Add an artwork too-large upload browser test passed.');
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
}).finally(async () => {
  if (browser) await browser.close();
  server.kill();
});
