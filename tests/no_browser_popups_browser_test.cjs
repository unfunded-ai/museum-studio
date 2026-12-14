// No browser pop-ups anywhere in Studio (owner, 24 October 2026). Every
// question is asked in Studio's own popup, and closing the artwork page keeps
// unsent typing instead of showing the browser's "Leave site?" box.
// Self-contained: small pages served from memory with the real Studio scripts.
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '..');
const origin = 'http://studio.test';

const shell = (body, {studio = true, scripts = [], head = ''} = {}) => `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/assets/destructive-alert-dialog.css">${head}</head><body${studio ? ' class="app-page"' : ''}>${body}
<script src="/assets/destructive-alert-dialog.js"></script>${scripts.map((name) => `<script src="/assets/${name}"></script>`).join('')}</body></html>`;

const artwork = (tab) => shell(`<div class="record-editor" data-keep-scope="3-9"><section class="record-body"><header class="record-command">
<nav class="record-tabs"><a class="${tab === 'words' ? 'is-active' : ''}" href="/?page=artwork&id=7&tab=words">Words</a><a class="${tab === 'price' ? 'is-active' : ''}" href="/?page=artwork&id=7&tab=price">Price</a></nav></header>
<div class="record-tab-content">${tab === 'words'
  ? `<form class="record-tab-form" method="post" action="/?page=artwork&id=7&tab=words"><input type="hidden" name="record_section" value="words"><textarea name="public_description">${savedDescription}</textarea><input name="caption"><textarea name="warnings"></textarea>
<div data-token-field><div class="record-token-list"><button type="button" data-token-remove>Oil<span aria-hidden="true">×</span></button></div><input data-token-input aria-label="Style"><input type="hidden" name="style_tags" data-token-value value="Oil"></div><button class="record-save">Save words</button></form>`
  : '<form class="record-tab-form" method="post"><input type="hidden" name="record_section" value="price"><input name="price"></form>'}</div>
</section></div><a href="/?page=dashboard" id="studio-link">Today</a><form method="post" action="./?page=logout"><button id="sign-out">Sign out</button></form>`, {scripts: ['app-core.js', 'record-tabs.js']});
let savedDescription = '';

const editorSite = {studio_id: 1, slug: 'test-artist', revision: 1, published: null, draft: {schema_version: 1, settings: {template: 'gallery', palette: 'white', typography: 'sans', navigation_alignment: 'right'}, navigation: [{page: 'work', label: 'Work', visible: true}, {page: 'about', label: 'About', visible: true}], pages: {home: {root: {props: {}}, content: [{type: 'Text', props: {id: 'intro', heading: 'Test Artist', body: 'Original introduction', hidden: false}}, {type: 'Text', props: {id: 'second', heading: 'Second section', body: 'More words', hidden: false}}]}, about: {root: {props: {}}, content: []}, exhibitions: {root: {props: {}}, content: []}, contact: {root: {props: {}}, content: []}}}};
const editorBoot = {keep_scope: '3-9', site: editorSite, page: 'home', works: [], artist_name: 'Test Artist', design_tokens: {'--gallery-heading': 'Georgia, serif', '--gallery-body': 'Inter, sans-serif', '--gallery-accent': '#a24932', '--artist-section-gap': '48px', '--gallery-text': '#252521', '--gallery-link': '#252521', '--gallery-background': '#ffffff', '--gallery-columns': '3', '--gallery-row-gap': '46px', '--gallery-column-gap': '24px', '--gallery-max-width': '1200px', '--artist-muted': '#6b665e', '--artist-line': '#ddd8d1', '--artist-button-text': '#ffffff'}, csrf: 'fixture', endpoint: '/api', public_css: '/assets/microsite-public.css'};

const pages = {
  '/token': () => shell('<div data-token-field><div class="record-token-list"><button type="button" data-token-remove>Oil paint<span aria-hidden="true">×</span></button></div></div><script>document.querySelector("[data-token-remove]").addEventListener("click",e=>e.currentTarget.remove())</script>'),
  '/lookbook': () => shell('<main class="lb-page"><h1>Spring selection</h1><div class="lb-works-head"><a class="lb-add" href="#">Add works</a></div><form><input type="hidden" name="csrf_token" value="x"></form></main>', {scripts: ['lookbook-actions.js']}),
  '/reply': () => shell(`<form method="post" action="/reply-sent"><label for="m">Your reply</label><textarea id="m" name="message" placeholder="Write a reply"></textarea>
<div class="reply-format" data-reply-format hidden data-link-title="Add a link" data-link-label="Link address" data-link-action="Add link" data-link-prompt="Paste or type the link address. An email address works too." data-link-invalid="Use a link that starts with https:// or an email address." data-empty="Write a reply first.">
<div class="reply-format-box" contenteditable="true" role="textbox"></div><div class="reply-format-bar" role="toolbar" hidden><button class="reply-format-btn" type="button" data-format="link" aria-label="Link">Link</button></div>
<input type="hidden" name="message_html" value=""></div><button type="submit" id="send">Send</button></form>`, {scripts: ['app-core.js']}),
  '/copy': () => shell('<button type="button" id="copy" data-copy-text="https://studio.test/c/abc">Copy the link</button><a id="share" data-share href="https://studio.test/w/7"><span data-share-label>Share</span></a>', {scripts: ['app-core.js']}),
  '/wall': () => shell(`<div data-wall-view data-primary-artwork="1" data-artworks='[{"id":1,"title":"Saffron Weather","width":20,"height":30,"dimension_unit":"in","primary_image":""}]' data-placements='[{"artwork_id":1,"x":0.4,"y":0.3}]' data-calibration='{"start":{"x":0,"y":0},"end":{"x":1,"y":0}}'><div data-wall-stage style="width:500px;height:400px"><img data-wall-room alt=""><div data-wall-placements></div><svg data-wall-calibration><line/><circle data-point="start"/><circle data-point="end"/></svg></div><input data-wall-measurement value="100"><select data-wall-unit><option>in</option></select><p data-wall-instruction></p><button data-wall-reset>Reset measurement</button><form data-wall-save></form><button type="button" data-wall-toggle="1"><span data-toggle-label></span>Saffron Weather</button></div>`, {studio: false, scripts: ['wall-view.js']}),
  '/arrange': () => shell(`<form data-works-order-form method="post"><div class="works-tools"><input data-works-search><button type="submit" hidden>Save order</button></div>
<details data-catalogue-arrange><summary>Arrange</summary><p data-order-selection></p><p data-order-selected-names></p><button type="button" data-order-clear>Clear</button>
<div data-order-destination><select data-order-place><option value=""></option><option value="first">first</option><option value="last">last</option><option value="before">before</option><option value="after">after</option></select>
<div data-order-anchor-picker><input data-order-anchor-search><div data-order-anchor-results></div><p data-order-anchor-hint></p></div></div><p data-order-review></p><button type="submit" data-order-save>Save</button><button type="button" data-order-cancel>Cancel</button></details>
<input type="hidden" data-works-order-value><div data-works-sort>
<div data-work-row data-work-id="1" data-work-created="2026-01-01" data-work-search="one"><span class="artwork-thumb"></span><div class="artwork-name"><a href="/?page=artwork&id=1">One</a><small>R1</small></div></div>
<div data-work-row data-work-id="2" data-work-created="2026-01-02" data-work-search="two"><span class="artwork-thumb"></span><div class="artwork-name"><a href="/?page=artwork&id=2">Two</a><small>R2</small></div></div></div></form>
<a href="/?page=dashboard" id="studio-link">Today</a>`, {scripts: ['catalogue-order.js']}).replace('<details data-catalogue-arrange>', '<details data-catalogue-arrange data-keep-scope="3-9">'),
  '/editor': () => shell(`<a href="/?page=dashboard" id="studio-link">Today</a><div id="microsite-editor"></div><script id="microsite-editor-data" type="application/json">${JSON.stringify(editorBoot)}</script>`, {scripts: ['microsite-editor.js', 'microsite-admin.js'], head: '<link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/microsite-editor.css">'}),
};

(async () => {
  const browser = await chromium.launch({headless: true, channel: process.env.PLAYWRIGHT_CHANNEL || undefined});
  const context = await browser.newContext({viewport: {width: 1440, height: 1000}});
  const posts = [];
  await context.route(`${origin}/**`, (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname.startsWith('/assets/')) {
      const file = path.join(root, 'public', url.pathname);
      if (!fs.existsSync(file)) return route.fulfill({status: 404, body: ''});
      return route.fulfill({status: 200, contentType: file.endsWith('.css') ? 'text/css' : 'application/javascript', body: fs.readFileSync(file)});
    }
    if (url.pathname === '/api') return route.fulfill({status: 200, contentType: 'application/json', body: JSON.stringify({ok: true, site: editorSite, preview_url: '/preview'})});
    if (request.method() === 'POST') posts.push(url.pathname + url.search);
    if (pages[url.pathname]) return route.fulfill({status: 200, contentType: 'text/html', body: pages[url.pathname]()});
    if (url.searchParams.get('page') === 'artwork') return route.fulfill({status: 200, contentType: 'text/html', body: artwork(url.searchParams.get('tab') || 'words')});
    return route.fulfill({status: 200, contentType: 'text/html', body: shell('<h1>Today</h1>')});
  });
  const page = await context.newPage();
  page.setDefaultTimeout(8000);
  const native = [];
  const errors = [];
  page.on('dialog', (dialog) => { native.push(`${dialog.type()}: ${dialog.message()}`); dialog.dismiss().catch(() => {}); });
  page.on('pageerror', (error) => errors.push(error.message));
  let checks = 0;
  const check = (ok, label) => { assert.ok(ok, label); checks++; console.log('PASS ' + label); };
  const layer = page.locator('.museum-alert-layer');
  const title = page.locator('#museum-alert-title');
  const button = (name) => page.getByRole('button', {name, exact: true});

  try {
    // 1. Artwork page: closing the tab keeps the typing, and it is offered back.
    const keyFor = 'studio-unsent|3-9|artwork|7|words';
    const keptNow = (key) => page.evaluate((k) => JSON.parse(localStorage.getItem(k) || 'null'), key);
    await page.goto(`${origin}/?page=artwork&id=7&tab=words`);
    await page.locator('[name=public_description]').fill('Words I have not saved yet.');
    await page.locator('[name=warnings]').fill('A private note to myself');
    await page.locator('[data-token-input]').fill('Ink');
    await page.locator('[data-token-input]').press('Enter');
    await page.waitForTimeout(600);
    const notCancelled = await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', {cancelable: true})));
    check(notCancelled, 'Closing the artwork page never asks the browser\'s Leave site? question');
    const kept = await keptNow(keyFor);
    check(!!kept && kept.changes.map((change) => change.name).sort().join() === 'public_description,style_tags', 'Only the changed fields are kept, per studio, person, artwork and tab');
    check(!JSON.stringify(kept).includes('private note'), 'The note to yourself is never kept in the browser');
    await page.reload();
    await layer.waitFor({state: 'visible'});
    check((await title.innerText()) === 'You have unsaved changes from earlier.', 'Opening the artwork again offers the kept words in Studio\'s own popup');
    await button('Restore them').click();
    check((await page.locator('[name=public_description]').inputValue()) === 'Words I have not saved yet.', 'Restore them puts the words back');
    check((await page.locator('[name=style_tags]').inputValue()) === 'Oil, Ink' && (await page.locator('[data-token-remove]').count()) === 2, 'Restore them puts kept Materials-style words back as their buttons');
    check((await page.locator('[name=warnings]').inputValue()) === '', 'The private note is not restored, because it was never kept');
    await page.locator('#studio-link').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Discard the changes you have not saved on this tab?', 'Restored words still ask before a Studio link leaves');
    await button('Keep editing').click();
    await button('Save words').click();
    await page.waitForURL(/tab=words/);
    await page.locator('[name=public_description]').waitFor();
    check(posts.some((entry) => entry.includes('page=artwork')) && !(await keptNow(keyFor)), 'Saving forgets the kept copy');
    await page.waitForTimeout(100);
    check(!(await layer.isVisible()), 'After saving nothing is offered back');
    await page.locator('[name=caption]').fill('A caption');
    await page.waitForTimeout(600);
    await page.reload();
    await layer.waitFor({state: 'visible'});
    await button('Discard').click();
    check((await page.locator('[name=caption]').inputValue()) === '' && !(await keptNow(keyFor)), 'Discard forgets the kept words');
    // An old kept copy never overwrites something saved since.
    await page.evaluate((k) => localStorage.setItem(k, JSON.stringify({at: Date.now(), section: 'words', changes: [{name: 'public_description', n: 0, was: '', value: 'Old words'}]})), keyFor);
    savedDescription = 'Saved since on another computer';
    await page.reload();
    await page.waitForTimeout(300);
    check(!(await layer.isVisible()) && (await page.locator('[name=public_description]').inputValue()) === savedDescription && !(await keptNow(keyFor)), 'A kept copy older than the saved words is dropped, not offered');
    savedDescription = '';
    // Price is never kept.
    await page.goto(`${origin}/?page=artwork&id=7&tab=price`);
    await page.locator('[name=price]').fill('4800');
    await page.waitForTimeout(600);
    await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    check(!(await page.evaluate(() => Object.keys(localStorage).some((key) => key.includes('|price')))), 'Prices are never kept in the browser');
    // Sign out clears everything kept.
    await page.goto(`${origin}/?page=artwork&id=7&tab=words`);
    await page.locator('[name=caption]').fill('Before signing out');
    await page.waitForTimeout(600);
    check(!!(await keptNow(keyFor)), 'Typing is kept before signing out');
    await page.locator('#sign-out').click();
    await page.waitForURL(/logout/);
    check(!(await page.evaluate(() => Object.keys(localStorage).some((key) => key.startsWith('studio-unsent|')))), 'Signing out clears every kept copy');

    // 2. Removing a word from a field asks in Studio's popup.
    await page.goto(`${origin}/token`);
    await page.locator('[data-token-remove]').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Remove "Oil paint"?', 'Removing a word from a field asks in Studio\'s own popup');
    await button('Go back').click();
    check((await page.locator('[data-token-remove]').count()) === 1, 'Go back keeps the word');
    await page.locator('[data-token-remove]').click();
    await button('Remove').click();
    check((await page.locator('[data-token-remove]').count()) === 0, 'Remove takes the word out');

    // 3. Deleting a Lookbook asks in Studio's popup only.
    await page.goto(`${origin}/lookbook?id=5`);
    check(!(await page.locator('.lb-delete-form').getAttribute('onsubmit')), 'The Lookbook delete form carries no browser question');
    await page.locator('.lb-delete').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Delete this lookbook?', 'Delete lookbook asks in Studio\'s own popup');
    await button('Go back').click();

    // 4. Replies: the link address and the messages use Studio's popup.
    await page.goto(`${origin}/reply`);
    await page.locator('#send').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Write a reply first.', 'An empty reply is explained in Studio\'s own popup');
    await button('OK').click();
    const box = page.locator('.reply-format-box');
    await box.click();
    await page.keyboard.type('See my site');
    await page.keyboard.press('ControlOrMeta+a');
    await page.locator('[data-format=link]').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Add a link' && await page.locator('[data-alert-input]').isVisible(), 'Add a link asks for the address in Studio\'s own popup with a text box');
    await page.locator('[data-alert-input]').fill('example.com');
    await button('Add link').click();
    check((await box.locator('a').getAttribute('href')) === 'https://example.com', 'The typed address becomes the link');
    await box.click();
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.press('ControlOrMeta+k');
    await page.locator('[data-alert-input]').fill('not a link');
    await page.keyboard.press('Enter');
    await layer.waitFor({state: 'visible'});
    check((await title.innerText()) === 'Use a link that starts with https:// or an email address.', 'A wrong address is explained in Studio\'s own popup');
    await button('OK').click();

    // 5. Copying a link when the browser cannot copy: Studio's popup shows it.
    // Copies older than a week are removed on any Studio page.
    await page.goto(`${origin}/copy`);
    await page.evaluate(() => { localStorage.setItem('studio-unsent|3-9|artwork|99|words', JSON.stringify({at: Date.now() - 8 * 864e5, section: 'words', changes: []})); localStorage.setItem('studio-unsent|3-9|artwork|98|words', JSON.stringify({at: Date.now(), section: 'words', changes: []})); });
    await page.reload();
    check(await page.evaluate(() => !localStorage.getItem('studio-unsent|3-9|artwork|99|words') && !!localStorage.getItem('studio-unsent|3-9|artwork|98|words')), 'Kept copies older than a week are removed for every artwork');
    await page.evaluate(() => localStorage.clear());
    await page.evaluate(() => {
      Object.defineProperty(navigator, 'clipboard', {value: {writeText: () => Promise.reject(new Error('blocked'))}});
      document.execCommand = () => false;
    });
    await page.locator('#copy').click();
    await layer.waitFor({state: 'visible'});
    check((await title.innerText()) === 'Copy this link' && (await page.locator('[data-alert-input]').inputValue()) === 'https://studio.test/c/abc', 'A link that cannot be copied is shown in Studio\'s own popup');
    check(await page.locator('[data-alert-input]').evaluate((input) => input.readOnly && input.selectionStart === 0 && input.selectionEnd === input.value.length), 'The link is selected, ready to copy');
    await button('Done').click();
    await page.locator('#share').click();
    await layer.waitFor({state: 'visible'});
    check((await page.locator('[data-alert-input]').inputValue()) === 'https://studio.test/w/7', 'Share uses the same popup when copying is blocked');
    await button('Done').click();

    // 6. The collector's wall view asks in Studio's popup too.
    await page.goto(`${origin}/wall`);
    const toggle = page.locator('[data-wall-toggle]');
    await toggle.click();
    check(await layer.isVisible() && (await page.locator('.museum-alert-description').innerText()).includes('Saffron Weather'), 'Removing a work from the wall asks in Studio\'s own popup');
    await button('Go back').click();
    check((await toggle.getAttribute('aria-pressed')) === 'true', 'Go back keeps the work on the wall');
    await toggle.click();
    await button('Remove from wall').click();
    check((await toggle.getAttribute('aria-pressed')) === 'false', 'Remove from wall takes it off');

    // 7. Arrange works: an unsaved order asks before a Studio link.
    await page.goto(`${origin}/arrange`);
    await page.evaluate(() => {
      const list = document.querySelector('[data-works-sort]');
      list.prepend(list.lastElementChild);
      list.dispatchEvent(new Event('dragend', {bubbles: true}));
    });
    await page.locator('#studio-link').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Leave without saving the new order?', 'An unsaved order asks in Studio\'s own popup');
    await button('Keep arranging').click();
    check(page.url().endsWith('/arrange'), 'Keep arranging stays on the page');
    check(await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', {cancelable: true}))), 'Arrange works never asks the browser\'s Leave site? question');
    await page.waitForTimeout(600);
    await page.reload();
    await layer.waitFor({state: 'visible'});
    check((await title.innerText()) === 'You have an unsaved order from earlier.', 'An unsaved order is offered back after the page closed');
    await button('Restore it').click();
    check((await page.locator('[data-work-row]').first().getAttribute('data-work-id')) === '2', 'Restore it puts the works back in the unsaved order');

    // 8. The Website editor inside Studio asks in Studio's popup.
    await page.goto(`${origin}/editor`);
    await page.locator('.ms-rail-select').first().click();
    const group = page.locator('.ms-inspector-group>button').filter({has: page.getByText('This section', {exact: true})});
    if (await group.getAttribute('aria-expanded') !== 'true') await group.click();
    const sections = page.locator('[data-section-id]');
    const before = await sections.count();
    await button('Delete section').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Delete this section?', 'Delete section asks in Studio\'s own popup');
    check((await page.locator('.museum-alert-description').innerText()).includes('After saving and leaving, this deletion cannot be undone.'), 'The popup says what deleting means');
    await button('Go back').click();
    check((await sections.count()) === before, 'Go back keeps the section');
    await button('Delete section').click();
    await page.locator('.museum-alert-action').click();
    await page.waitForFunction((count) => document.querySelectorAll('[data-section-id]').length === count - 1, before);
    check(true, 'Delete section in the popup deletes it');
    await page.locator('#studio-link').click();
    check(await layer.isVisible() && (await title.innerText()) === 'Leave without saving your changes?', 'Unsaved website edits ask in Studio\'s own popup before a Studio link');
    await button('Keep editing').click();
    check(page.url().endsWith('/editor'), 'Keep editing stays in the editor');
    check(await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', {cancelable: true}))), 'The Website editor never asks the browser\'s Leave site? question');
    await page.waitForTimeout(600);
    check(!!(await keptNow('studio-unsent|3-9|website|home')), 'Unsaved website edits are kept per studio, person and page');
    await page.reload();
    await layer.waitFor({state: 'visible'});
    check((await title.innerText()) === 'You have unsaved changes from earlier.', 'Opening the editor again offers the kept edits in Studio\'s own popup');
    await button('Restore them').click();
    await page.waitForFunction((count) => document.querySelectorAll('[data-section-id]').length === count - 1, before);
    check(true, 'Restore them brings back the unsaved deletion');
    await page.reload();
    await layer.waitFor({state: 'visible'});
    await button('Discard').click();
    await page.waitForTimeout(600);
    check((await sections.count()) === before && !(await keptNow('studio-unsent|3-9|website|home')), 'Discard keeps the saved page and forgets the kept edits');

    check(native.length === 0, 'No browser pop-up appeared at all (' + native.join(' | ') + ')');
    check(errors.length === 0, 'No page errors (' + errors.join(' | ') + ')');
    console.log(`No browser pop-ups: ${checks} checks passed.`);
  } finally {
    await browser.close();
  }
})().catch((error) => { console.error(error); process.exit(1); });
