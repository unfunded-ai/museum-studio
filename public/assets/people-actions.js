(() => {
  if (!document.body?.classList.contains('people-page')) return;

  const csrf = document.querySelector('.people-form input[name="csrf_token"]')?.value
    || document.querySelector('input[name="csrf_token"]')?.value
    || '';

  const header = document.querySelector('.people-row--head');
  if (header && header.children.length === 4) {
    const actionsHeading = document.createElement('span');
    actionsHeading.className = 'people-actions-heading';
    actionsHeading.textContent = 'Actions';
    header.appendChild(actionsHeading);
  }

  document.querySelectorAll('.people-row[data-person]').forEach((row) => {
    if (row.querySelector('.people-row-actions')) return;
    const nameLink = row.querySelector('.people-name[href]');
    if (!nameLink) return;

    let contactId = '';
    try {
      contactId = new URL(nameLink.href, window.location.href).searchParams.get('id') || '';
    } catch (_) {
      return;
    }
    if (!/^\d+$/.test(contactId)) return;

    const actionCell = document.createElement('div');
    actionCell.className = 'people-row-actions';

    const form = document.createElement('form');
    form.method = 'post';
    form.action = nameLink.href.split('?')[0] + '?page=contacts';
    form.className = 'people-row-remove-form';
    form.dataset.deleteLabel = nameLink.textContent.trim() + ' from People';

    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = 'csrf_token';
    token.value = csrf;

    const action = document.createElement('input');
    action.type = 'hidden';
    action.name = 'module_action';
    action.value = 'delete';

    const id = document.createElement('input');
    id.type = 'hidden';
    id.name = 'contact_id';
    id.value = contactId;

    const button = document.createElement('button');
    button.type = 'submit';
    button.className = 'people-row-remove';
    button.textContent = 'Remove';
    button.setAttribute('aria-label', `Remove ${nameLink.textContent.trim()} from People`);

    form.append(token, action, id, button);
    actionCell.appendChild(form);
    row.appendChild(actionCell);
  });

  const formActions = document.querySelector('.people-form-actions');
  if (formActions) {
    const save = formActions.querySelector('.people-save');
    const remove = formActions.querySelector('.set-btn--danger');
    if (save && remove) {
      remove.removeAttribute('onclick');
      formActions.insertBefore(remove, save);
    }
  }
})();
