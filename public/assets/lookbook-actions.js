(() => {
  if (!document.querySelector('.lb-page')) return;

  const worksHead = document.querySelector('.lb-works-head');
  if (!worksHead) return;

  const params = new URLSearchParams(window.location.search);
  const bookId = params.get('id');
  const csrf = document.querySelector('form input[name="csrf_token"]');
  if (!bookId || !csrf) return;

  const addWorks = worksHead.querySelector('.lb-add');
  const actions = document.createElement('div');
  actions.className = 'lb-works-actions';

  const form = document.createElement('form');
  form.className = 'lb-delete-form';
  form.dataset.deleteLabel = 'Lookbook "' + (document.querySelector('.lb-page h1')?.textContent.trim() || 'this Lookbook') + '"';
  form.method = 'post';
  form.action = window.location.href;
  // Studio's own popup asks before the delete (destructive-alert-dialog.js
  // knows a lookbook delete), never the browser's box.

  const token = csrf.cloneNode(true);
  const action = document.createElement('input');
  action.type = 'hidden';
  action.name = 'module_action';
  action.value = 'delete';

  const id = document.createElement('input');
  id.type = 'hidden';
  id.name = 'lookbook_id';
  id.value = bookId;

  const button = document.createElement('button');
  button.type = 'submit';
  button.className = 'lb-delete';
  button.innerHTML = `
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <path d="M3 6h18"></path>
      <path d="M8 6V4h8v2"></path>
      <path d="M19 6l-1 14H6L5 6"></path>
      <path d="M10 11v5M14 11v5"></path>
    </svg>
    <span>Delete lookbook</span>
  `;

  form.append(token, action, id, button);
  actions.appendChild(form);

  if (addWorks) {
    addWorks.replaceWith(actions);
    actions.appendChild(addWorks);
  } else {
    worksHead.appendChild(actions);
  }
})();

// Send it: the switch's words follow the switch, before Save is pressed.
(() => {
  document.querySelectorAll('.lb-share .set-toggle').forEach((toggle) => {
    const box = toggle.querySelector('input[type="checkbox"]');
    const words = toggle.querySelector('[data-on][data-off]');
    if (!box || !words) return;
    box.addEventListener('change', () => { words.textContent = box.checked ? words.dataset.on : words.dataset.off; });
  });
})();
