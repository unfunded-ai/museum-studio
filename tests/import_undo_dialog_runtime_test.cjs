const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'public/app/migrations.php'), 'utf8');
const formHtml = [...source.matchAll(/<form\b[\s\S]*?<\/form>/g)]
  .map(([html]) => html).find(html => html.includes('name="migration_action" value="undo"'));
assert(formHtml, 'Exercise the actual import Undo form, not a module_action fixture.');
const fields = Object.fromEntries([...formHtml.matchAll(/<input[^>]*name="([^"]+)"[^>]*value="([^"]*)"/g)]
  .map(([, name, value]) => [name, {value}]));
fields.import_name.value = 'twenty-pictured-works.csv';
fields.batch_token.value = 'owned-test-batch';

class Element {
  constructor(tag = 'div') { this.tag = tag; this.dataset = {}; this.hidden = false; this.handlers = {}; this.nodes = new Map(); }
  addEventListener(name, fn) { (this.handlers[name] ||= []).push(fn); }
  emit(name, event) { for (const fn of this.handlers[name] || []) fn(event); }
  querySelector(selector) { return this.nodes.get(selector) || null; }
  querySelectorAll() { return []; }
  appendChild() {}
  replaceChildren(...children) { this.children = children; }
  focus() { document.activeElement = this; }
  matches(selector) { return this.tag === 'button' && selector.startsWith('button:not'); }
  closest(selector) {
    if (this.tag === 'button' && selector === 'button, input[type="submit"], input[type="image"]') return this;
    if (this.cancel && selector === '[data-alert-cancel]') return this;
    return null;
  }
  getAttribute() { return null; }
  hasAttribute() { return false; }
}
class Form extends Element {
  constructor() { super('form'); this.elements = {namedItem: name => fields[name] || null}; }
  reportValidity() { return true; }
  requestSubmit(submitter) { submit(submitter); }
}
const layer = new Element();
for (const selector of ['.museum-alert-dialog', '#museum-alert-title', '#museum-alert-description', '.museum-alert-cancel', '[data-alert-action]', '[data-alert-record-sale]', '.museum-alert-confirm', '[data-alert-confirm]']) layer.nodes.set(selector, new Element('button'));
layer.querySelector('.museum-alert-confirm').nodes.set('span', new Element());
layer.querySelector('.museum-alert-cancel').cancel = true;
const classes = new Set(['app-page']);
const body = new Element();
body.classList = {contains: x => classes.has(x), add: x => classes.add(x), remove: x => classes.delete(x)};
let createdLayer = false;
const document = new Element();
document.body = body;
document.contains = () => true;
document.createElement = tag => { if (!createdLayer && tag === 'div') { createdLayer = true; return layer; } return new Element(tag); };
const form = new Form();
const button = new Element('button');
button.form = form;
button.textContent = 'Undo this batch';
let submissions = 0;
const event = (target, submitter) => ({target, submitter, prevented: false, preventDefault() {this.prevented = true;}, stopPropagation() {}, stopImmediatePropagation() {}});
function submit(submitter) { const e = event(form, submitter); document.emit('submit', e); if (!e.prevented) submissions++; }
function clickUndo() { const e = event(button); document.emit('click', e); if (!e.prevented) submit(button); }
vm.runInNewContext(fs.readFileSync(path.join(root, 'public/assets/destructive-alert-dialog.js'), 'utf8'), {
  document, window: {setTimeout: fn => fn()}, Element, HTMLElement: Element, HTMLFormElement: Form,
  requestAnimationFrame: fn => fn(),
});
for (const trigger of [clickUndo, () => submit(null)]) {
  const previous = submissions;
  trigger();
  assert.equal(submissions, previous, 'Undo must not submit before confirmation, including keyboard submission.');
  assert.equal(layer.hidden, false);
  assert.equal(layer.querySelector('#museum-alert-title').textContent, 'Undo import “twenty-pictured-works.csv”?');
  const description = layer.querySelector('#museum-alert-description').children.map(p => p.textContent).join(' ');
  assert.match(description, /Recently deleted for 30 days, with their images/);
  assert.match(description, /earlier works stay as they are/);
  layer.emit('click', event(layer.querySelector('.museum-alert-cancel')));
  assert.equal(submissions, previous, 'Go back must preserve the imported works.');
  assert.equal(layer.hidden, true);
  trigger();
  layer.querySelector('[data-alert-action]').emit('click', event(layer.querySelector('[data-alert-action]')));
  assert.equal(submissions, previous + 1, 'Confirm must submit the original form exactly once.');
  assert.equal(layer.hidden, true);
}
fields.migration_action.value = 'commit';
submit(null);
assert.equal(submissions, 3, 'Import creation must remain a normal non-destructive form submission.');
assert.equal(layer.hidden, true);
console.log('PASS: actual import Undo form requires named confirmation; Go back, Confirm, keyboard and creation paths preserved.');
