// Artwork page: no browser pop-ups (owner, 24 October 2026). Unsaved writing is
// asked about in Studio's own popup, and moving between tabs or following a
// "To publish this work" step never triggers the browser's "Leave site?".
// Self-contained: serves a small artwork page from memory, no server needed.
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '..');
const asset = (name) => fs.readFileSync(path.join(root, 'public/assets', name), 'utf8');

const page = (tab) => `<!doctype html><html><head><meta charset="utf-8"></head><body class="app-page">
<div class="record-editor"><section class="record-body"><header class="record-command">
<div class="record-ready record-ready--steps"><strong>To publish this work</strong><ol class="record-steps">
<li class="is-next"><span>Mark the work For sale.</span><a class="record-step-go" data-record-step-link href="/?page=artwork&id=1&tab=price#record-field-availability_status">Open Price</a></li></ol></div>
<nav class="record-tabs"><a class="${tab === 'words' ? 'is-active' : ''}" href="/?page=artwork&id=1&tab=words">Words</a><a class="${tab === 'price' ? 'is-active' : ''}" href="/?page=artwork&id=1&tab=price">Price</a></nav></header>
<div class="record-tab-content">${tab === 'words'
  ? '<form class="record-tab-form" method="post"><textarea name="public_description"></textarea><button class="record-save">Save words</button></form>'
  : '<form class="record-tab-form" method="post"><select name="availability_status" id="record-field-availability_status"><option>Not set</option></select></form>'}</div>
</section></div>
<script>${asset('destructive-alert-dialog.js')}</script><script>${asset('record-tabs.js')}</script></body></html>`;

(async () => {
  const browser = await chromium.launch({headless: true});
  const context = await browser.newContext({viewport: {width: 1200, height: 800}});
  await context.route('http://studio.test/**', (route) => {
    const tab = new URL(route.request().url()).searchParams.get('tab') || 'words';
    route.fulfill({status: 200, contentType: 'text/html', body: page(tab)});
  });
  const tab = await context.newPage();
  const native = [];
  tab.on('dialog', (dialog) => { native.push(`${dialog.type()}: ${dialog.message()}`); dialog.dismiss(); });
  let checks = 0;
  const check = (ok, label) => { assert.ok(ok, label); checks++; console.log('PASS ' + label); };
  try {
    await tab.goto('http://studio.test/?page=artwork&id=1&tab=words');
    const layer = tab.locator('.museum-alert-layer');

    // Unsaved writing, then a tab: our popup, Keep editing keeps the words.
    await tab.locator('[name=public_description]').fill('My own words.');
    await tab.locator('.record-tabs a', {hasText: 'Price'}).click();
    check(await layer.isVisible(), 'Unsaved writing asks in Studio\'s own popup');
    check((await tab.locator('#museum-alert-title').innerText()) === 'Discard the changes you have not saved on this tab?', 'The popup asks the plain question');
    await tab.getByRole('button', {name: 'Keep editing'}).click();
    check(!(await layer.isVisible()) && (await tab.locator('[name=public_description]').inputValue()) === 'My own words.' && tab.url().includes('tab=words'), 'Keep editing stays on the tab with the words');

    // The to-do step: our popup again, then the tab opens in the page.
    await tab.locator('a[data-record-step-link]').click();
    check(await layer.isVisible(), 'A to-do step with unsaved writing asks in Studio\'s own popup');
    await tab.getByRole('button', {name: 'Discard changes'}).click();
    await tab.locator('#record-field-availability_status').waitFor();
    check(tab.url().includes('tab=price'), 'Discard changes opens the Price tab in the page');

    // Nothing unsaved: tabs switch without any question.
    await tab.locator('.record-tabs a', {hasText: 'Words'}).click();
    await tab.locator('[name=public_description]').waitFor();
    check(!(await layer.isVisible()), 'With nothing unsaved no question is asked');

    check(native.length === 0, 'No browser pop-up appeared at all (' + native.join(' | ') + ')');
    console.log(`Words review popups: ${checks} checks passed.`);
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exit(1); });
