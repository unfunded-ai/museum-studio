(() => {
  'use strict';
  document.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    // Save draft and Issue on the Prepare invoice/receipt form submit; only the other document buttons print.
    if (button.matches('[data-print], .document-tools button:not([name="invoice_action"]), .label-tools button, .coa-tools button')) { window.print(); return; }
    if (button.dataset.dialogOpen) { const dialog = document.getElementById(button.dataset.dialogOpen); if (dialog && !dialog.open) dialog.showModal(); return; }
    if (button.matches('[data-dialog-close]')) { button.closest('dialog')?.close(); return; }
    if (button.matches('.sale-refund-close') || (button.type === 'button' && /^Keep (sale unchanged|it in Active)$/.test(button.textContent.trim()))) { button.closest('dialog')?.close(); return; }
    if (button.matches('.sale-action--refund')) { const dialog = button.closest('.sale-card')?.querySelector('dialog[id^="sale-refund-"]'); if (dialog && !dialog.open) dialog.showModal(); return; }
    if (button.matches('.sale-action--archive')) { const dialog = button.closest('.sale-card')?.querySelector('dialog[id^="sale-archive-"]'); if (dialog && !dialog.open) dialog.showModal(); return; }
    if (button.dataset.breakdownToggle) {
      const toggle = document.getElementById(button.dataset.breakdownToggle);
      if (!toggle) return;
      toggle.checked = !toggle.checked;
      button.setAttribute('aria-expanded', String(toggle.checked));
      return;
    }
    if (button.classList.contains('sale-action') && button.hasAttribute('aria-controls')) {
      const toggle = document.getElementById(button.getAttribute('aria-controls').replace('sale-details-', 'sale-bd-'));
      if (!toggle) return;
      toggle.checked = !toggle.checked;
      button.setAttribute('aria-expanded', String(toggle.checked));
      return;
    }
    if (button.matches('[data-sale-review]')) {
      if (!button.form?.reportValidity()) return;
      button.closest('.sale-refund-step')?.setAttribute('hidden', '');
      button.form?.querySelector('.sale-refund-step--confirm')?.removeAttribute('hidden');
      return;
    }
    if (button.type === 'button' && /^Review (cancellation|full refund)$/.test(button.textContent.trim())) {
      if (!button.form?.reportValidity()) return;
      button.closest('.sale-refund-step')?.setAttribute('hidden', '');
      button.form?.querySelector('.sale-refund-step--confirm')?.removeAttribute('hidden');
      return;
    }
    if (button.matches('[data-sale-back]')) {
      button.closest('.sale-refund-step')?.setAttribute('hidden', '');
      button.form?.querySelector('.sale-refund-step--details')?.removeAttribute('hidden');
    }
    if (button.type === 'button' && button.textContent.trim() === 'Go back') {
      button.closest('.sale-refund-step')?.setAttribute('hidden', '');
      button.form?.querySelector('.sale-refund-step--details')?.removeAttribute('hidden');
    }
  });
  // A link that can open its window on this page does so; without the window it is an ordinary link.
  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[data-dialog-open]');
    if (!link || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey) return;
    const dialog = document.getElementById(link.dataset.dialogOpen);
    if (!(dialog instanceof HTMLDialogElement)) return;
    event.preventDefault();
    if (!dialog.open) dialog.showModal();
  });
  // Calm action menus (owner decision, 15 October 2026): one open at a time, closed by
  // choosing something in it, clicking anywhere else, or Escape.
  document.addEventListener('click', (event) => {
    const inside = event.target.closest('details.ui-menu');
    document.querySelectorAll('details.ui-menu[open]').forEach((menu) => { if (menu !== inside) menu.removeAttribute('open'); });
    if (inside && event.target.closest('.ui-menu-panel a, .ui-menu-panel button')) inside.removeAttribute('open');
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const open = document.querySelector('details.ui-menu[open]');
    if (!open) return;
    open.removeAttribute('open');
    open.querySelector('summary')?.focus();
  });
  document.addEventListener('change', (event) => {
    if (event.target.matches('[data-submit-on-change], #record-site-status')) event.target.form?.requestSubmit();
  });
  const openFromAddress = () => {
    const named = location.hash ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
    const target = named instanceof HTMLDialogElement ? named : document.querySelector('dialog[data-auto-open]');
    if (target && !target.open) target.showModal();
  };
  openFromAddress();
  window.addEventListener('hashchange', openFromAddress);
  document.querySelectorAll('.sale-refund-dialog').forEach((dialog) => {
    dialog.addEventListener('close', () => {
      dialog.querySelector('.sale-refund-step--details')?.removeAttribute('hidden');
      dialog.querySelector('.sale-refund-step--confirm')?.setAttribute('hidden', '');
    });
  });
})();

// Private prices: show Price only for an exact price and Percent off only for a percentage off.
(() => {
  document.querySelectorAll('select[name="pricing_mode"]').forEach((select) => {
    const form = select.form;
    if (!form) return;
    const sync = () => form.querySelectorAll('[data-pricing-field]').forEach((field) => { field.hidden = field.dataset.pricingField !== select.value; });
    select.addEventListener('change', sync);
    sync();
  });
})();
