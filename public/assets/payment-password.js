// Payments asks for the Studio password in a pop-up, only when it is needed
// (owner decision, 15 October 2026): choosing PayPal, or
// pressing Connect or Disconnect. The field lives inside the payment form,
// so the password travels with the next connect or disconnect request.
(() => {
  const form = document.querySelector('.paid-form');
  const dialog = document.getElementById('payment-password');
  if (!form || !dialog) return;
  const field = dialog.querySelector('[data-payment-password]');
  let pending = null;
  const ask = (next) => {
    pending = next || null;
    if (!dialog.open) dialog.showModal();
    window.setTimeout(() => field.focus(), 30);
  };
  const proceed = () => {
    if (field.value === '') { field.focus(); return; }
    dialog.close();
    const next = pending; pending = null;
    if (next) next.click();
  };
  form.addEventListener('change', (event) => {
    const radio = event.target;
    if (radio.name === 'provider' && radio.checked && radio.hasAttribute('data-needs-password') && field.value === '') ask(null);
  });
  form.addEventListener('click', (event) => {
    const button = event.target.closest('button[data-needs-password]');
    if (!button || field.value !== '') return;
    event.preventDefault();
    event.stopImmediatePropagation();
    ask(button);
  }, true);
  dialog.querySelector('[data-payment-password-continue]').addEventListener('click', proceed);
  field.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); proceed(); } });
  dialog.addEventListener('close', () => { if (field.value === '') pending = null; });
  const eye = dialog.querySelector('[data-payment-eye]');
  if (eye) eye.addEventListener('click', () => {
    const show = field.type === 'password';
    field.type = show ? 'text' : 'password';
    eye.classList.toggle('is-shown', show);
    eye.setAttribute('aria-pressed', String(show));
    eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    field.focus({ preventScroll: true });
  });
})();
