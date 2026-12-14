/* Browser regression check: evaluate this file in an authenticated Studio page.
   Run against the local synthetic fixture only; no writes or network calls. */
(() => {
  const assert = (ok, message) => { if (!ok) throw new Error(message); };
  assert(document.body.classList.contains('studio-purpose-enabled'), 'Expected the Studio CMS, not a login or public page');
  const visible = e => e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
  const links = [...document.querySelectorAll('a')].filter(visible);
  const defaults = links.filter(e => ['rgb(0, 0, 238)', 'rgb(85, 26, 139)'].includes(getComputedStyle(e).color));
  assert(defaults.length === 0, 'Browser-default links: ' + defaults.map(e => e.textContent.trim()).join(', '));
  const intros = [...document.querySelectorAll('.workspace-main > .page-heading > div > p:last-child,.workspace-main > .intake-heading > p:last-child,.workspace-main > .record-heading > div > p:last-child')].filter(visible);
  assert(intros.every(e => getComputedStyle(e).fontSize === '15px'), 'CMS introduction must use the approved 15px size');
  if (innerWidth > 720) {
    const actions = [...document.querySelectorAll('.sale-action')].filter(visible);
    assert(actions.every(e => getComputedStyle(e).fontSize === '12px'), 'Desktop sale actions must match the approved 12px actions');
  }
  for (const box of [...document.querySelectorAll('.sale-breakdown-panel .sale-lines')].filter(visible)) {
    assert(box.getBoundingClientRect().width <= 441, 'Sale label/value pairs spread beyond the compact breakdown');
  }
  return {passed: true, links: links.length, introductions: intros.length};
})()

