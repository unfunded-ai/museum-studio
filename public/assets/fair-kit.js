(() => {
  // Print labels (issue #759). The words come from the page, so this file holds none.
  // The sheet can arrive later with the Paperwork tab, so everything listens on the document.
  const render = (form) => {
    const count = form.querySelector('[data-fair-kit-count]');
    const download = form.querySelector('[data-fair-kit-download]');
    const ticked = form.querySelectorAll('[data-fair-kit-work]:checked').length;
    count.textContent = ticked === 0 ? count.dataset.none : ticked === 1 ? count.dataset.one : count.dataset.many.replace('{count}', String(ticked));
    download.disabled = ticked === 0;
  };
  const renderAll = () => {
    document.querySelectorAll('[data-fair-kit-form]').forEach(render);
    // Opened from Search, or from a link that asks for the sheet: show it at once.
    const sheet = document.querySelector('dialog#fair-kit[data-fair-kit-open]');
    if (sheet && !sheet.open) sheet.showModal();
  };
  document.addEventListener('change', (event) => {
    const form = event.target.closest?.('[data-fair-kit-form]');
    if (form) render(form);
  });
  // On Your works, works already ticked under Arrange works come along when the sheet opens with nothing ticked.
  document.addEventListener('click', (event) => {
    if (!event.target.closest?.('[data-dialog-open="fair-kit"]')) return;
    const form = document.querySelector('[data-fair-kit-form]');
    if (!form) return;
    const boxes = Array.from(form.querySelectorAll('[data-fair-kit-work]'));
    if (boxes.some(box => box.checked)) return;
    const arranged = new Set(Array.from(document.querySelectorAll('[data-work-row]')).filter(row => row.querySelector('[data-order-select]')?.checked).map(row => row.dataset.workId));
    boxes.forEach(box => { if (arranged.has(box.value)) box.checked = true; });
    render(form);
  }, true);
  document.addEventListener('studio:record-tab-loaded', renderAll);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', renderAll);
  else renderAll();
})();
