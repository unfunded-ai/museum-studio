const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/assets/app-core.js'), 'utf8');
const code = source.slice(source.indexOf('/* Copy the lookbook share link. */'), source.indexOf('/* The manual sale form opens in a window'));
assert.ok(code.length > 100, 'Shipped share controller found');
// Issue #710: Send it sends from the studio. No mail-program draft is left in the controller.
assert.ok(!code.includes('mailto:') && !code.includes('lb-mailto'), 'No mailto draft in the Send it controller');
function field(value = '') {
  return {value, textContent:value, dataset:{}, listeners:{}, addEventListener(name, fn){(this.listeners[name] ||= []).push(fn);}, removeAttribute(name){delete this[name];}, fire(name, event = {}){for (const fn of this.listeners[name] || []) fn(event);}};
}
for (const live of [false, true]) {
  const fields = Object.fromEntries(['lb-to','lb-person','lb-subject','lb-message','lb-send','lb-link'].map(id => [id,field()]));
  const form = field();
  form.dataset.live = live ? '1' : '0';
  fields['lb-send'].dataset.sending = 'Sending…';
  fields['lb-send'].textContent = 'Send';
  fields['lb-link'].textContent = 'https://example.test/private-lookbook';
  fields['lb-subject'].value = 'A selection & a note';
  fields['lb-message'].value = 'Two works\nWith care.';
  const copyLink = field(), copyMessage = field();
  copyLink.disabled = copyMessage.disabled = !live;
  const copied = [];
  const document = {getElementById:id=>fields[id],querySelector:selector=>selector==='form[data-lb-send]'?form:null,querySelectorAll:selector=>selector==='[data-copy-link]'?[copyLink]:selector==='[data-copy-message]'?[copyMessage]:[]};
  vm.runInNewContext(code,{document,navigator:{clipboard:{writeText(value){copied.push(value);return Promise.resolve();}}},setTimeout:fn=>fn()});
  fields['lb-person'].value = 'collector+test@example.test';
  fields['lb-person'].fire('change');
  assert.equal(fields['lb-to'].value,'collector+test@example.test','People choice fills recipient');
  let prevented = 0;
  form.fire('submit',{preventDefault(){prevented++;}});
  if (live) {
    assert.equal(prevented,0,'A live Lookbook sends on the first press');
    assert.equal(fields['lb-send'].disabled,true,'Send is disabled while it is on its way');
    assert.equal(fields['lb-send'].textContent,'Sending…','Send says it is on its way, in the page\'s words');
    form.fire('submit',{preventDefault(){prevented++;}});
    assert.equal(prevented,1,'A second press sends nothing (no double send on double click)');
  } else {
    assert.equal(prevented,1,'A Lookbook whose link is off cannot be sent');
  }
  fields['lb-to'].value = 'another@example.test';
  fields['lb-to'].fire('input');
  assert.equal(fields['lb-person'].value,'','Manual address clears old person selection');
  copyLink.fire('click');copyMessage.fire('click');
  assert.deepEqual(copied,live?['https://example.test/private-lookbook','Two works\nWith care.']:[],'Only a live Lookbook can be copied');
}
console.log('Lookbook live/off copying, Send once, People selection and manual email passed.');
