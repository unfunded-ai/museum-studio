const { chromium } = require('playwright');
const path = require('path');
const fs = require('fs');

const project = process.cwd();
const output = process.env.STUDIO_VISUAL_AUDIT_OUTPUT || '/tmp/studio-help-alignment-audit';
fs.mkdirSync(output, { recursive: true });

const help = (label) => `${label} <span class="help-dot" title="Helpful explanation for ${label}. This text is deliberately long enough to wrap onto several lines near a viewport edge." data-help-label="Help for ${label}">?</span>`;
const pageHelp = (label) => `<span class="helpmark"><button class="helpmark-q" type="button" aria-label="Help for ${label}">?</button><span class="helpmark-pop" role="tooltip">Helpful page-level explanation for ${label}. This is also long enough to exercise viewport-edge wrapping.</span></span>`;
const control = (type, label) => type === 'textarea'
  ? `<textarea rows="3" aria-label="${label}"></textarea>`
  : type === 'select'
    ? `<select aria-label="${label}"><option>Example choice</option></select>`
    : `<input type="${type || 'text'}" aria-label="${label}" value="Example">`;
const field = (label, type = 'text', withHelp = true, classes = '', note = '') => `<label class="${classes}">${withHelp ? help(label) : label}${control(type, label)}${note ? `<small>${note}</small>` : ''}</label>`;
const fields = (items) => items.map((item) => field(item[0], item[1], item[2] !== false, item[3] || '', item[4] || '')).join('');
const toggle = (label, withHelp = true, note = 'Supporting explanation stays aligned below the setting.') => `<label class="set-toggle"><input type="checkbox"><span class="set-toggle-track"><span></span></span><span class="set-toggle-text"><span>${withHelp ? help(label) : label}</span>${note ? `<small>${note}</small>` : ''}</span></label>`;
const card = (title, content) => `<section class="set-card"><div class="set-h16 set-gap">${title}</div>${content}</section>`;

const settings = {
  you: [
    card('You', `<div class="set-grid2">${fields([
      ['Name you exhibit under','text',true,'set-span2'],['Email','email',false,'set-span2'],['Phone'],['Born'],['City','text',false],['Country','text',false]
    ])}</div>`),
    card(help('Artist statement'), field('Artist statement','textarea',false,'set-bare')),
    card('Where else you are', `<div class="set-rows">${['Website','Instagram','Other shop','Represented by'].map((label) => `<div class="set-row"><span class="set-row-label">${help(label)}</span>${control('text',label)}</div>`).join('')}</div>`)
  ],
  studio: [
    card('Your studio', `<div class="set-grid2">${fields([
      ['Studio name','text',false,'set-span2'],['Studio address','text',true,'set-span2'],['Reference numbers start with','text',true,'','Existing numbers are never changed.'],['Next number','text',true,'','Museum.Studio sets this, not AI.'],['City','text',false],['State or region','text',false],['Postcode','text',false],['Studio email','email',false],['Studio phone','text',false]
    ])}</div>`),
    card('How things work by default', `<div class="set-grid2">${fields([
      ['Measurements','select'],['Currency','select',false],['Ships within'],['Ships from','text',true,'','Shown on every public artwork page. Leave it empty to say nothing.']
    ])}</div><div class="set-checks">${toggle('Include shipping in the price collectors see')}${toggle('Send a certificate of authenticity with every sale')}</div>`)
  ],
  appearance: [
    card('What shows under each work', `<div class="set-checks">${['Price','Status','Year','Medium','Dimensions'].map((label) => toggle(label,false)).join('')}</div>`)
  ],
  regional: [card('Where you work from', `<div class="set-grid2">${fields([['Country','select'],['Currency you price in','select'],['Dates','select',false],['Numbers','select',false],['Sales tax or VAT number'],['Where you are registered']])}</div>`)],
  shipping: [
    card(help('How shipping is handled'), `<div class="set-segment">${['Included in the price','Worked out per order','Ask me for a quote'].map((label) => `<label><input type="radio" name="shipping">${label}</label>`).join('')}</div>`),
    card('Where it ships from, and to', `<div class="set-grid2">${fields([['Ships from'],['Destinations you serve','select'],['Carriers you use'],['Crate or freight above']])}</div>`),
    card('How work is packed by default', `<div class="set-grid3">${fields([['Packaging','select'],['Packed size adds'],['Packed weight adds']])}</div><div class="set-checks">${toggle('Always insure for the full sale price')}${toggle('Require a signature on delivery')}</div>`),
    card('For international sales', `<div class="set-grid2">${fields([['Customs description'],['Tariff code']])}</div>`)
  ],
  subscription: [
    card('Choose your plan', `<div class="set-plans"><label class="set-plan"><input type="radio"><span class="set-plan-top"><span><b>Studio</b><em>Everything needed to run the studio</em></span><span class="set-plan-price"><b>$29</b><em>per month</em></span></span></label></div>`),
    card('Invoices and payment method', field('Billing email','email'))
  ],
  account: [card('Signing in', `<div class="set-grid2">${fields([['Email','email'],['Password','password',false]])}</div><div class="set-inset set-gap"><div><div class="set-inset-title">${help('Ask for a code when I sign in')}</div><div class="set-sub">A second step, so a stolen password is not enough.</div></div>${toggle('',false,'')}</div>`), card('Your records', '<div class="set-actions"><button class="set-btn">Download my records</button></div>')]
};

const artistPages = {
  add_work: `<div class="form-grid">${fields([['Artwork title'],['Category','select',false],['Series'],['What it shows'],['Year','number'],['Dimension unit','select'],['Price'],['Height'],['Width'],['Depth'],['Medium and materials'],['Support or surface'],['Edition'],['Weight'],['Weight unit','select'],['Base diameter'],['Paper or image size'],['Style'],['Your note about this work','textarea']])}</div>`,
  people: `<div class="set-grid2">${fields([['Name','text',false,'set-span2'],['Email','email',false,'set-span2'],['Phone','text',true,'set-span2'],['Address','text',false,'set-span2'],['Address line 2','text',false,'set-span2'],['City','text',false],['State or region','text',false],['Postcode','text',false],['Country','text',false],['Remind me to follow up on','date',true,'set-span2'],['Who are they?','select'],['Best way to reach them','select']])}</div><div class="people-permission">${toggle('They are happy to hear from me personally about new work')}${toggle('They signed up for my newsletter')}</div>${field('How did they find you?')}${field('Notes','textarea')}`,
  private_prices: `<div class="quotes-fields">${fields([['Who is it for?','select'],['Which work?','select']])}<div class="quotes-price-row">${fields([['How are you pricing it?','select'],['Price'],['Percent off'],['Shipping']])}</div>${field('Good until','date')}${field('Note to yourself','textarea')}</div>`,
  sales: `<div class="form-grid">${fields([['Artwork','select'],['Collector','select'],['Artwork amount'],['Shipping'],['Tax'],['Payment state','select'],['Sold on','date'],['Payment provider'],['Provider reference'],['Private note','textarea',true,'set-span2']])}</div><div class="sale-fulfilment">${fields([['Shipping status','select'],['Carrier'],['Tracking']])}<button class="button">Update</button></div>`,
  getting_paid: `<div class="set-checks">${toggle('Turn on direct checkout')}${toggle('Add sales tax at checkout')}</div><div class="set-grid2">${fields([['Selling currency','select'],['Collector button text']])}</div>`,
  lookbooks: `<div class="lb-email-grid">${fields([['Name'],['Introduction','textarea'],['Name shown','text',false],['Contact email','email',false],['Phone','text',false],['Closing line'],['Who is it for','email'],['Subject','text',false]])}</div>${field('Email message','textarea',false)}${field('Words in the footer','textarea',false)}${field('Logo','file',false)}`,
  view_gallery: `<div class="gal-pausefields">${field('What collectors see instead')}${field('Back by','date')}<button class="button">Save</button></div>`,
  support: `${field('Subject')}${field('What is it about?','select',false)}${field('Message','textarea',false)}${toggle('Send a copy of what is on my screen')}`,
  record_facts: `<div class="record-fields record-fields--two">${fields([['Title'],['Series'],['Your reference number'],['Year made','number'],['Kind of work','select'],['What it shows']])}</div><div class="record-fields record-fields--four">${fields([['Height'],['Width'],['Depth'],['Measured in','select']])}</div><div class="record-fields record-fields--three">${fields([['Medium or materials'],['Support or surface'],['Style or movement']])}</div>`,
  record_words: `<div class="record-fields record-fields--two">${fields([['Catalog caption','textarea'],['Description','textarea'],['Public specifications','textarea'],['Page address'],['Search keywords'],['Title shown in search results'],['Description shown in search results','textarea']])}</div>`,
  record_price: `<div class="record-fields record-fields--three">${fields([['Asking price'],['Special price'],['What shipping costs you'],['How it can be bought','select'],['Right now it is','select'],['In my catalogue it is','select']])}</div><div class="record-check-stack">${toggle('Show this work on my website')}${toggle('I have a high-resolution file of this work')}</div>`,
  record_shipping: `<div class="record-fields record-fields--four">${fields([['Packed in','select'],['Weight'],['Base diameter'],['Number of panels','number']])}</div><div class="record-check-stack">${toggle('Ready to hang straight out of the box')}${toggle('Has a decorative frame')}</div>`
};

const shell = (name, content, isSettings) => `<!doctype html><html><head><meta charset="utf-8"><title>${name}</title></head><body class="app-page"><main class="audit-page">${isSettings ? `<aside class="drawer-panel audit-drawer"><header class="drawer-head"><div class="drawer-head-left"><div class="audit-logo">example.com</div><div class="drawer-head-title"><span class="icon">⚙</span><div><h1>Settings</h1><p>Everything about you, your studio and your account.</p></div></div></div><button class="drawer-close-round">×</button></header><div class="drawer-body"><h1>${name.replaceAll('_',' ')} ${pageHelp(name)}</h1><form class="settings-approved module-form"><div class="set-stack">${content}</div></form></div></aside>` : `<h1>${name.replaceAll('_',' ')} ${pageHelp(name)}</h1><section class="audit-surface module-form record-panel">${content}</section>`}</main></body></html>`;

async function inspect(page, name, expectedHelp) {
  const result = await page.evaluate(() => {
    const issues = [];
    const viewport = { width: innerWidth, height: innerHeight };
    const visible = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; };
    const surfaces = [...document.querySelectorAll('.audit-surface,.drawer-body,.set-card')];
    if (document.documentElement.scrollWidth > viewport.width + 1) issues.push(`document overflow ${document.documentElement.scrollWidth}/${viewport.width}`);
    for (const el of surfaces) if (el.scrollWidth > el.clientWidth + 1) issues.push(`${el.className} overflow ${el.scrollWidth}/${el.clientWidth}`);
    const controls = [...document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]),select,textarea')].filter(visible);
    const headerParts = [...document.querySelectorAll('.drawer-head .audit-logo,.drawer-head-title>.icon,.drawer-head-title h1')].filter(visible);
    if (headerParts.length === 3) {
      const tops = headerParts.map((el) => el.getBoundingClientRect().top);
      if (Math.max(...tops) - Math.min(...tops) > 4) issues.push('misaligned Settings header logo, gear and title');
    }
    for (const el of controls) {
      const r = el.getBoundingClientRect();
      const owner = el.closest('.audit-surface,.drawer-body');
      const o = owner?.getBoundingClientRect();
      if (o && (r.left < o.left - 1 || r.right > o.right + 1)) issues.push(`${el.getAttribute('aria-label') || el.name || el.tagName} outside surface`);
    }
    for (const grid of document.querySelectorAll('.set-grid2,.set-grid3')) {
      const columnCount = getComputedStyle(grid).gridTemplateColumns.split(' ').length;
      if (columnCount < 2) continue;
      const labels = [...grid.children].filter((el) => el.matches('label') && visible(el));
      const rows = [];
      let row = [], used = 0;
      for (const label of labels) {
        const span = label.classList.contains('set-span2') ? Math.min(2, columnCount) : 1;
        if (used + span > columnCount) { rows.push(row); row = []; used = 0; }
        row.push(label); used += span;
        if (used === columnCount) { rows.push(row); row = []; used = 0; }
      }
      if (row.length) rows.push(row);
      for (const row of rows) {
        if (row.length < 2) continue;
        const labelTops = row.map((label) => label.getBoundingClientRect().top);
        if (Math.max(...labelTops) - Math.min(...labelTops) > 2) issues.push(`misaligned labels in ${grid.className}`);
        const rowControls = row.map((label) => label.querySelector('input:not([type=checkbox]):not([type=radio]),select,textarea')).filter(Boolean);
        if (rowControls.length !== row.length) continue;
        const controlBoxes = rowControls.map((el) => el.getBoundingClientRect());
        if (Math.max(...controlBoxes.map((box) => box.top)) - Math.min(...controlBoxes.map((box) => box.top)) > 2) issues.push(`misaligned controls in ${grid.className}`);
        if (rowControls.every((el) => !el.matches('textarea')) && Math.max(...controlBoxes.map((box) => box.height)) - Math.min(...controlBoxes.map((box) => box.height)) > 2) issues.push(`unequal control heights in ${grid.className}`);
      }
    }
    for (const dot of document.querySelectorAll('.help-dot')) {
      const anchor = dot.closest('.field-help-anchor');
      if (!anchor) { issues.push(`unanchored help dot: ${dot.getAttribute('aria-label')}`); continue; }
      const a = anchor.getBoundingClientRect();
      const d = dot.getBoundingClientRect();
      if (Math.abs((a.top + a.height / 2) - (d.top + d.height / 2)) > 2) issues.push(`off-baseline help dot: ${dot.getAttribute('aria-label')}`);
      if (d.top >= a.bottom - 1) issues.push(`help dot below text: ${dot.getAttribute('aria-label')}`);
    }
    return { issues, controls: controls.length, dots: document.querySelectorAll('.help-dot').length, helpmarks: document.querySelectorAll('.helpmark-q').length };
  });
  if (result.dots + result.helpmarks !== expectedHelp) result.issues.push(`expected ${expectedHelp} help controls, found ${result.dots + result.helpmarks}`);
  const helpCount = result.dots + result.helpmarks;
  for (let index = 0; index < helpCount; index++) {
    const trigger = index < result.dots
      ? page.locator('.help-dot').nth(index)
      : page.locator('.helpmark-q').nth(index - result.dots);
    await trigger.hover();
    const box = await page.locator('.help-bubble.is-visible').boundingBox();
    if (!box) { result.issues.push(`help ${index + 1} did not open on hover`); continue; }
    if (box.x < 11 || box.y < 11 || box.x + box.width > page.viewportSize().width - 11 || box.y + box.height > page.viewportSize().height - 11) result.issues.push(`help ${index + 1} escaped viewport: ${JSON.stringify(box)}`);
    await page.mouse.move(0, 0);
    if (await page.locator('.help-bubble.is-visible').count()) result.issues.push(`help ${index + 1} stayed open after hover ended`);
    await trigger.click();
    await page.mouse.move(0, 0);
    if (await page.locator('.help-bubble.is-visible').count()) result.issues.push(`help ${index + 1} became a click toggle`);
  }
  return result;
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  const report = [];
  const variants = [{ name: 'desktop', width: 1706, height: 900 }, { name: 'narrow', width: 760, height: 900 }, { name: 'mobile', width: 390, height: 844 }];
  for (const variant of variants) {
    for (const [name, content] of [...Object.entries(artistPages), ...Object.entries(settings).map(([key, cards]) => [`settings_${key}`, cards.join('')])]) {
      const isSettings = name.startsWith('settings_');
      const page = await browser.newPage({ viewport: { width: variant.width, height: variant.height } });
      await page.setContent(shell(name, content, isSettings));
      await page.addStyleTag({ path: path.join(project, 'public/assets/app.css') });
      await page.addStyleTag({ content: `.audit-page{box-sizing:border-box;min-height:100vh;padding:${isSettings ? '0' : '32px'};font-family:Inter,Arial,sans-serif;background:#f4f2ef}.audit-page>h1{${isSettings ? 'position:absolute;left:30px;top:20px' : 'margin:0 0 24px'};text-transform:capitalize}.audit-surface{box-sizing:border-box;max-width:1080px;margin:0 auto;padding:24px;background:#fff}.audit-drawer{animation:none;box-shadow:none}.audit-drawer .drawer-body{padding-top:24px}.audit-logo{width:132px;font-size:20px;font-weight:700;line-height:25px}.drawer-head-title>.icon{line-height:25px}.drawer-head-title h1{line-height:25px}input,select,textarea{font-family:inherit}.sale-fulfilment label{min-width:120px}` });
      await page.addScriptTag({ path: path.join(project, 'public/assets/app-core.js') });
      const expectedHelp = await page.locator('.help-dot,.helpmark-q').count();
      const result = await inspect(page, name, expectedHelp);
      report.push({ variant: variant.name, page: name, ...result });
      await page.screenshot({ path: path.join(output, `${variant.name}-${name}.png`), fullPage: true });
      await page.close();
    }
  }
  await browser.close();
  fs.writeFileSync(path.join(output, 'report.json'), JSON.stringify(report, null, 2));
  const failures = report.filter((entry) => entry.issues.length);
  console.log(JSON.stringify({ pages: report.length, controls: report.reduce((n, r) => n + r.controls, 0), helpChecks: report.reduce((n, r) => n + r.dots + r.helpmarks, 0), failures }, null, 2));
  process.exit(failures.length ? 1 : 0);
})().catch((error) => { console.error(error); process.exit(1); });
