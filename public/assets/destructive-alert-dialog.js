(() => {
  if (!document.body) return;
  // Studio pages get the whole layer, including the questions before a form
  // deletes something. Any other page that loads this file (the collector's
  // wall view) gets only the popup itself: museumConfirm, museumNotice and
  // museumInput. Owner, 24 October 2026: never the browser's own pop-ups.
  const studioPage = document.body.classList.contains('app-page');

  // Visible words added for the no-browser-pop-ups work, kept together for translation.
  const words = {
    goBack: 'Go back',
    ok: 'OK',
    removeTokenTitle: 'Remove "{name}"?',
    removeTokenLine: 'You are about to remove "{name}" from this field. You can add it again before saving.',
    removeTokenAction: 'Remove',
    thisItem: 'this item',
  };
  const fill = (text, values) => String(text).replace(/\{(\w+)\}/g, (all, key) => (key in values ? values[key] : all));

  const cancelSaleCopy = document.querySelector('script[data-cancel-sale-copy]')?.dataset.cancelSaleCopy || 'The unpaid sale will be canceled and kept in your history. No refund is recorded, and the artwork becomes available again.';
  const approvedForms = new WeakSet();
  let pending = null;
  let lastFocused = null;

  const layer = document.createElement('div');
  layer.className = 'museum-alert-layer';
  layer.hidden = true;
  layer.innerHTML = `
    <div class="museum-alert-backdrop" data-alert-cancel aria-hidden="true"></div>
    <section class="museum-alert-dialog" role="alertdialog" aria-modal="true" aria-labelledby="museum-alert-title" aria-describedby="museum-alert-description">
      <div class="museum-alert-header">
        <div class="museum-alert-media" aria-hidden="true">
          <svg viewBox="0 0 24 24"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9L2.6 17.2A2 2 0 004.3 20h15.4a2 2 0 001.7-2.8L13.7 3.9a2 2 0 00-3.4 0z"/></svg>
        </div>
        <div>
          <h2 class="museum-alert-title" id="museum-alert-title"></h2>
          <div class="museum-alert-description" id="museum-alert-description"></div>
          <label class="museum-alert-confirm" hidden><input type="checkbox" data-alert-confirm><span></span></label>
          <label class="museum-alert-field" hidden><span></span><input type="text" data-alert-input autocomplete="off" spellcheck="false"></label>
        </div>
      </div>
      <div class="museum-alert-footer">
        <button class="museum-alert-button museum-alert-cancel" type="button" data-alert-cancel>Go back</button>
        <button class="museum-alert-button museum-alert-action" type="button" data-alert-action></button>
        <button class="museum-alert-button museum-alert-cancel" type="button" data-alert-record-sale hidden>Record the sale now</button>
      </div>
    </section>
  `;
  document.body.appendChild(layer);

  const dialog = layer.querySelector('.museum-alert-dialog');
  const title = layer.querySelector('#museum-alert-title');
  const description = layer.querySelector('#museum-alert-description');
  const cancelButton = layer.querySelector('.museum-alert-cancel');
  const actionButton = layer.querySelector('[data-alert-action]');
  const recordSaleButton = layer.querySelector('[data-alert-record-sale]');
  const confirmation = layer.querySelector('.museum-alert-confirm');
  const confirmationInput = layer.querySelector('[data-alert-confirm]');
  // The text box is optional: without it the popup still asks yes-or-no questions.
  const field = layer.querySelector('.museum-alert-field');
  const fieldInput = layer.querySelector('[data-alert-input]');
  const hasField = !!(field && fieldInput);

  const fieldValue = (form, name) => {
    const field = form?.elements?.namedItem(name);
    if (!field) return '';
    if (typeof RadioNodeList !== 'undefined' && field instanceof RadioNodeList) return String(field.value || '').trim();
    return String(field.value || '').trim();
  };

  const checkedImageRemovals = (form) => Array.from(form?.querySelectorAll('input[name="remove_images[]"]:checked') || []);

  const actionFromForm = (form, submitter = null) => {
    const direct = [
      fieldValue(form, 'module_action'),
      fieldValue(form, 'migration_action'),
      fieldValue(form, 'record_section'),
      fieldValue(form, 'action'),
      String(submitter?.name || '').trim(),
      String(submitter?.value || '').trim(),
    ].map((value) => value.toLowerCase()).filter(Boolean);

    if (checkedImageRemovals(form).length) return 'remove-images';
    if (submitter?.name === 'remove_logo' || form?.querySelector('input[name="remove_logo"]:checked')) return 'remove-logo';
    if (submitter?.name === 'remove_profile_photo') return 'remove-profile-photo';
    if (direct.includes('remove-item')) return 'remove-item';
    if (direct.includes('ai_discard')) return 'discard-draft';
    if (direct.includes('cancel_renewal')) return 'cancel-renewal';
    for (const value of direct) {
      if (['delete', 'remove', 'cancel', 'refund', 'void', 'destroy', 'undo'].includes(value)) return value;
    }

    const marker = submitter?.closest?.('[data-destructive], [data-alert-dialog="destructive"]')
      || (form?.matches?.('[data-destructive], [data-alert-dialog="destructive"]') ? form : null);
    if (marker) return String(marker.dataset.destructive || marker.dataset.alertDialog || 'delete').toLowerCase();

    const text = String(submitter?.textContent || submitter?.value || '').trim().toLowerCase();
    if (/\b(delete|remove|cancel|refund|void)\b/.test(text)) {
      const match = text.match(/\b(delete|remove|cancel|refund|void)\b/);
      return match ? match[1] : '';
    }

    const inlineConfirm = String(form?.getAttribute('onsubmit') || '').toLowerCase();
    if (inlineConfirm.includes('confirm(')) return 'delete';
    return '';
  };

  const destructiveCopy = (form, action, submitter = null) => {
    // Words written by the page itself (issue #693): the item is named and the consequence said there.
    if (form?.dataset.alertTitle) return {
      title: form.dataset.alertTitle,
      description: String(form.dataset.alertDescription || '').split('\n').filter(Boolean),
      action: form.dataset.alertAction || 'Delete',
    };
    if (action === 'discard-draft') return {
      title: 'Discard this AI draft?',
      description: 'This writing draft will be discarded. This cannot be undone. Your saved artwork description is kept.',
      action: 'Discard draft',
    };
    if (action === 'undo' && fieldValue(form, 'migration_action') === 'undo') return {
      title: `Undo import “${fieldValue(form, 'import_name') || 'this batch'}”?`,
      description: 'Only unchanged works created by this import move to Recently deleted for 30 days, with their images. Your earlier works stay as they are. Restore brings a work back as a private draft.',
      action: 'Undo this import',
    };
    if (action === 'remove-item') return {
      title: 'Remove this work from the Lookbook?',
      description: 'This changes only the Lookbook selection. The artwork stays in Your works, and you can add it again.',
      action: 'Remove from Lookbook',
    };
    if (action === 'remove-logo') return {
      title: 'Remove this logo?',
      description: 'The saved logo will be removed from this design. You can upload it again. Other changes in this form will also be saved.',
      action: 'Remove logo',
    };
    if (action === 'remove-profile-photo') return {
      title: 'Remove your profile photo?',
      description: 'Your saved profile photo will be deleted. This cannot be undone. You can upload a new photo afterwards.',
      action: 'Remove photo',
    };
    if (form?.hasAttribute('data-signup-sample-clear')) return {
      title: 'Remove the sample content?',
      description: [
        (() => { const r = Number(form.dataset.sampleRemovable) || 0, k = Number(form.dataset.sampleRetained) || 0; return `${r} unchanged sample ${r === 1 ? 'record' : 'records'} can be removed. ${k} ${k === 1 ? 'artwork' : 'artworks'} will be kept because ${k === 1 ? 'it was' : 'they were'} changed or ${k === 1 ? 'has' : 'have'} linked history.`; })(),
        'This removes only sample artworks and example records that can be verified as unchanged. Edited records and anything needed by your own records are kept.',
        'Your website writing, design and photographs are kept. Links to artworks that are removed are cleared. Records from older sample sets are kept when their original content cannot be verified.',
        'You can add the original examples again from Today. Your personal content will not be replaced.'
      ],
      confirmation: 'I understand which sample records will be removed.',
      confirmationField: 'confirm_sample_delete',
      action: 'Remove sample content',
    };
    const imageCount = checkedImageRemovals(form).length;
    if (action === 'remove-images' && imageCount) {
      return imageCount === 1
        ? {
            title: 'Remove this image?',
            description: 'The image will be permanently removed from this artwork when you save. This cannot be undone.',
            action: 'Remove image',
          }
        : {
            title: `Remove these ${imageCount} images?`,
            description: 'These images will be permanently removed from this artwork when you save. This cannot be undone.',
            action: 'Remove images',
          };
    }

    if (fieldValue(form, 'record_section').toLowerCase() === 'delete') {
      return {
        title: 'Delete this artwork entry?',
        description: ['This immediately takes the work off your catalog, website, Lookbooks and open offers.', 'The record, images and history wait in Recently deleted for 30 days.', 'Restore brings it back as a private draft. Old offers stay closed.'],
        confirmation: 'I understand this work will move to Recently deleted.',
        confirmationField: 'confirm_artwork_delete',
        action: 'Move to Recently deleted',
      };
    }

    if (action === 'undo' && fieldValue(form, 'batch_token')) {
      return {
        title: 'Undo this import?',
        description: 'Only artworks created by this batch will move to Recently deleted, where they can be restored for 30 days.',
        action: 'Move imported works to Recently deleted',
      };
    }

    if (fieldValue(form, 'module_action').toLowerCase() === 'delete') {
      if (fieldValue(form, 'contact_id')) {
        return {
          title: 'Remove this person?',
          description: 'This person will be removed from your studio records. This cannot be undone.',
          action: 'Remove person',
        };
      }
      if (fieldValue(form, 'private_price_id')) {
        return {
          title: 'Remove this offer?',
          description: 'The private offer will disappear from your records. This cannot be undone. The person is not changed. If it was taken, its hold on the work is released.',
          action: 'Remove offer',
        };
      }
      if (fieldValue(form, 'lookbook_id')) {
        return {
          title: 'Delete this lookbook?',
          description: 'The lookbook and its private link will be permanently deleted. This cannot be undone. The artworks inside it are not changed.',
          action: 'Delete lookbook',
        };
      }
    }

    if (action === 'cancel' && fieldValue(form, 'sale_id')) {
      return {
        title: 'Cancel this sale?',
        description: cancelSaleCopy,
        action: 'Cancel sale',
      };
    }

    if (action === 'refund' && fieldValue(form, 'sale_id')) {
      return {
        title: 'Record the full refund?',
        description: 'The sale will be marked refunded, the full amount will be recorded as returned, and the sale will remain in your history.',
        action: 'Record refund',
      };
    }

    if (action === 'accepted' && fieldValue(form, 'private_price_id')) {
      return {
        title: 'Mark this offer as taken?',
        description: 'This marks the offer as taken. Choose Record the sale now to open the filled-in sale form, or record it later from Private prices. No payment is taken here.',
        action: 'Yes, they took it',
      };
    }

    if (action === 'mark-paid' && fieldValue(form, 'sale_id')) {
      return {
        title: 'Record this payment as received?',
        description: 'The sale will count as paid, the artwork will be marked sold, and a receipt will become available. Use this only after the money has arrived.',
        action: 'Yes, payment arrived',
      };
    }

    if (action === 'disconnect-payment') return {
      title: 'Disconnect this payment account?',
      description: 'Checkout will switch off immediately. Museum.Studio will ask the payment company to remove its access. Your existing sales stay saved.',
      action: 'Disconnect account',
    };
    if (action === 'website-offline') return {
      title: 'Take your website offline?',
      description: 'Visitors will see your coming-soon page. Your pages, published version and website address will be kept.',
      action: 'Take website offline',
    };

    const generic = {
      delete: ['Delete this?', 'This will permanently delete the selected item. This cannot be undone.', 'Delete'],
      remove: ['Remove this?', 'This will permanently remove the selected item. This cannot be undone.', 'Remove'],
      cancel: ['Cancel this?', 'This cancellation changes the record immediately after you confirm.', 'Cancel it'],
      refund: ['Record this refund?', 'This will change the sale record and record money as returned.', 'Record refund'],
      void: ['Void this?', 'This will void the selected record after you confirm.', 'Void it'],
      destroy: ['Delete this?', 'This will permanently delete the selected item. This cannot be undone.', 'Delete'],
      undo: ['Undo this?', 'This change will be reversed after you confirm.', 'Undo'],
    };
    const values = generic[action] || generic.delete;
    return { title: values[0], description: values[1], action: values[2] };
  };

  const resetButtons = () => {
    cancelButton.textContent = words.goBack;
    actionButton.hidden = false;
    if (!hasField) return;
    field.hidden = true;
    fieldInput.readOnly = false;
    fieldInput.value = '';
  };

  // The popup sits on top of an open modal window (a link window, for
  // example), or it could not be clicked.
  const showLayer = () => {
    let open = [];
    try { open = document.querySelectorAll('dialog:modal'); } catch (_) {
      try { open = document.querySelectorAll('dialog[open]'); } catch (__) { open = []; }
    }
    const modals = Array.from(open || []).filter((node) => !(layer.contains && layer.contains(node)));
    (modals[modals.length - 1] || document.body).appendChild(layer);
    layer.hidden = false;
    document.body.classList.add('museum-alert-open');
  };

  // Information only: the same popup with a single OK button.
  const notice = (titleText, lines) => {
    if (pending?.answer) pending.answer(pending.input ? null : false);
    resetButtons();
    lastFocused = document.activeElement;
    pending = null;
    title.textContent = titleText;
    description.replaceChildren(...(Array.isArray(lines) ? lines : [lines]).map(text => {
      const paragraph = document.createElement('p');
      paragraph.textContent = text;
      return paragraph;
    }));
    confirmation.hidden = true;
    recordSaleButton.hidden = true;
    actionButton.hidden = true;
    cancelButton.textContent = words.ok;
    showLayer();
    requestAnimationFrame(() => cancelButton.focus());
  };
  window.museumNotice = notice;

  // A question in the same popup, for pages that must ask before something
  // happens that is not a form submit (owner, 24 October 2026: no browser
  // pop-ups). Resolves true for the action button, false for Go back.
  const ask = ({ title: titleText, lines, action, cancel }) => new Promise((resolve) => {
    if (pending?.answer) pending.answer(pending.input ? null : false);
    resetButtons();
    lastFocused = document.activeElement;
    pending = { answer: resolve };
    title.textContent = titleText;
    description.replaceChildren(...(Array.isArray(lines) ? lines : [lines]).map(text => {
      const paragraph = document.createElement('p');
      paragraph.textContent = text;
      return paragraph;
    }));
    confirmation.hidden = true;
    recordSaleButton.hidden = true;
    actionButton.disabled = false;
    actionButton.textContent = action;
    if (cancel) cancelButton.textContent = cancel;
    showLayer();
    requestAnimationFrame(() => cancelButton.focus());
  });
  window.museumConfirm = ask;

  // The same popup with one text box, in place of the browser's prompt box.
  // Resolves with the typed text, or null for Go back. With readonly it only
  // shows the text, selected, ready to copy, and one button that closes it.
  const askText = ({ title: titleText, lines, label, value, placeholder, action, cancel, readonly }) => new Promise((resolve) => {
    if (!hasField) { resolve(null); return; }
    if (pending?.answer) pending.answer(pending.input ? null : false);
    resetButtons();
    lastFocused = document.activeElement;
    pending = { answer: resolve, input: true };
    title.textContent = titleText;
    description.replaceChildren(...(Array.isArray(lines) ? lines : [lines]).filter(Boolean).map(text => {
      const paragraph = document.createElement('p');
      paragraph.textContent = text;
      return paragraph;
    }));
    confirmation.hidden = true;
    recordSaleButton.hidden = true;
    field.hidden = false;
    field.querySelector('span').textContent = label || '';
    fieldInput.setAttribute('aria-label', label || titleText);
    fieldInput.placeholder = placeholder || '';
    fieldInput.value = value || '';
    fieldInput.readOnly = !!readonly;
    actionButton.disabled = false;
    actionButton.hidden = !!readonly;
    actionButton.textContent = action || words.ok;
    cancelButton.textContent = cancel || (readonly ? words.ok : words.goBack);
    showLayer();
    requestAnimationFrame(() => { fieldInput.focus(); fieldInput.select(); });
  });
  window.museumInput = askText;

  document.addEventListener('click', (event) => {
    if (!studioPage || !event.target.closest?.('[data-artwork-preview-needs-save]')) return;
    event.preventDefault();
    notice('Save the artwork first', ['The gallery preview shows your saved entry. Save it as a draft, then use Preview this artwork on the next page.']);
  });

  const close = () => {
    const answer = pending?.answer;
    const typed = !!pending?.input;
    resetButtons();
    layer.hidden = true;
    document.body.classList.remove('museum-alert-open');
    pending = null;
    document.body.appendChild(layer);
    const focusTarget = lastFocused;
    lastFocused = null;
    if (focusTarget && document.contains(focusTarget)) focusTarget.focus();
    if (answer) answer(typed ? null : false);
  };

  const open = (form, submitter, action) => {
    resetButtons();
    const copy = destructiveCopy(form, action, submitter);
    const target = submitter?.dataset.deleteLabel || form.querySelector('input[name="remove_logo"]:checked')?.dataset.deleteLabel || form.dataset.deleteLabel;
    if (target) copy.description = [`You are about to remove ${target}. Are you sure?`, ...(Array.isArray(copy.description) ? copy.description : [copy.description])];
    pending = { form, submitter, confirmationField: copy.confirmationField };
    recordSaleButton.hidden = action !== 'accepted';
    form.querySelector('input[name="record_sale_now"]')?.remove();
    lastFocused = document.activeElement;
    title.textContent = copy.title;
    description.replaceChildren(...(Array.isArray(copy.description) ? copy.description : [copy.description]).map(text => {
      const paragraph = document.createElement('p');
      paragraph.textContent = text;
      return paragraph;
    }));
    confirmation.hidden = !copy.confirmation;
    confirmationInput.checked = false;
    confirmation.querySelector('span').textContent = copy.confirmation || '';
    actionButton.disabled = !!copy.confirmation;
    if (copy.confirmationField) form.querySelector(`input[name="${copy.confirmationField}"]`)?.remove();
    actionButton.textContent = copy.action;
    // Keep the confirmation interactive when the triggering form is inside
    // an open native dialog (for example Lookbook General settings).
    (submitter?.closest('dialog[open]') || form.closest('dialog[open]') || document.body).appendChild(layer);
    layer.hidden = false;
    document.body.classList.add('museum-alert-open');
    requestAnimationFrame(() => cancelButton.focus());
  };

  const isSubmitter = (node) => {
    if (!(node instanceof HTMLElement)) return false;
    if (node.matches('button:not([type]), button[type="submit"], input[type="submit"], input[type="image"]')) return true;
    return false;
  };

  const findSubmitter = (target) => {
    if (!(target instanceof Element)) return null;
    const candidate = target.closest('button, input[type="submit"], input[type="image"]');
    return isSubmitter(candidate) ? candidate : null;
  };

  const shouldIntercept = (form, submitter) => {
    if (!(form instanceof HTMLFormElement)) return '';
    if (submitter?.closest?.('[data-alert-dialog="none"]')) return '';
    const action = actionFromForm(form, submitter);
    // Sales already has a required checkbox and a final review step in a native
    // modal. A second body-level alert would be inert behind that top-layer dialog.
    if (action === 'refund' && submitter?.matches('[data-partial-refund]') && form.closest('dialog.sale-refund-dialog') && form.elements.refund_confirmed?.checked) return '';
    if (['cancel', 'refund'].includes(action)
      && form.matches('.sale-refund-form')
      && form.closest('dialog.sale-refund-dialog')
      && form.querySelector('.sale-refund-step--confirm:not([hidden])')
      && form.elements.namedItem(`${action}_confirmed`)?.checked) return '';
    return action;
  };

  // Removing a word from a field such as Materials asks in our popup first.
  // A token the artist agreed to remove is clicked again, and passes.
  const approvedTokens = new WeakSet();
  document.addEventListener('click', (event) => {
    if (!studioPage) return;
    const token = event.target.closest?.('[data-token-remove]');
    if (token && approvedTokens.has(token)) {
      approvedTokens.delete(token);
    } else if (token) {
      event.preventDefault(); event.stopImmediatePropagation();
      const name = token.firstChild?.textContent?.trim() || words.thisItem;
      ask({
        title: fill(words.removeTokenTitle, { name }),
        lines: [fill(words.removeTokenLine, { name })],
        action: words.removeTokenAction,
      }).then((yes) => {
        if (!yes || !token.isConnected) return;
        approvedTokens.add(token);
        token.click();
      });
      return;
    }
    const submitter = findSubmitter(event.target);
    if (!submitter || submitter.disabled) return;
    const form = submitter.form;
    if (!form || approvedForms.has(form)) return;
    const action = shouldIntercept(form, submitter);
    if (!action) return;
    if (!form.reportValidity()) return;

    event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation();
    open(form, submitter, action);
  }, true);

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!studioPage || !(form instanceof HTMLFormElement)) return;
    if (approvedForms.has(form)) {
      approvedForms.delete(form);
      return;
    }
    const submitter = event.submitter || null;
    const action = shouldIntercept(form, submitter);
    if (!action) return;

    event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation();
    open(form, submitter, action);
  }, true);

  layer.addEventListener('click', (event) => {
    if (event.target.closest('[data-alert-cancel]')) close();
  });

  recordSaleButton.addEventListener('click', () => {
    if (!pending?.form || recordSaleButton.hidden) return;
    const input = document.createElement('input');
    input.type = 'hidden'; input.name = 'record_sale_now'; input.value = '1';
    pending.form.appendChild(input);
    actionButton.click();
  });

  actionButton.addEventListener('click', () => {
    const current = pending;
    if (current?.answer) {
      const typed = current.input ? (hasField ? fieldInput.value : null) : true;
      pending = null;
      resetButtons();
      layer.hidden = true;
      document.body.classList.remove('museum-alert-open');
      lastFocused = null;
      current.answer(typed);
      return;
    }
    if (!current?.form) return;
    if (!confirmation.hidden && !confirmationInput.checked) return;

    const form = current.form;
    const submitter = current.submitter;
    if (current.confirmationField) {
      const input = document.createElement('input');
      input.type = 'hidden'; input.name = current.confirmationField; input.value = '1';
      form.appendChild(input);
    }
    const inlineSubmit = form.getAttribute('onsubmit');
    const nativeConfirmFallback = inlineSubmit && /\bconfirm\s*\(/i.test(inlineSubmit) ? inlineSubmit : null;
    if (nativeConfirmFallback) form.removeAttribute('onsubmit');

    approvedForms.add(form);
    layer.hidden = true;
    document.body.classList.remove('museum-alert-open');
    pending = null;
    document.body.appendChild(layer);

    try {
      if (typeof form.requestSubmit === 'function') {
        if (submitter && submitter.form === form && !submitter.disabled) form.requestSubmit(submitter);
        else form.requestSubmit();
      } else {
        form.submit();
      }
    } finally {
      approvedForms.delete(form);
      if (nativeConfirmFallback) {
        window.setTimeout(() => {
          if (document.contains(form)) form.setAttribute('onsubmit', nativeConfirmFallback);
        }, 0);
      }
    }
  });

  document.addEventListener('keydown', (event) => {
    if (layer.hidden) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      return;
    }
    if (event.key !== 'Tab') return;

    const focusable = [confirmation.hidden ? null : confirmationInput, !hasField || field.hidden ? null : fieldInput, cancelButton, actionButton.hidden ? null : actionButton, recordSaleButton.hidden ? null : recordSaleButton].filter((button) => button && !button.disabled);
    const currentIndex = focusable.indexOf(document.activeElement);
    let nextIndex = currentIndex;
    if (event.shiftKey) nextIndex = currentIndex <= 0 ? focusable.length - 1 : currentIndex - 1;
    else nextIndex = currentIndex < 0 || currentIndex === focusable.length - 1 ? 0 : currentIndex + 1;
    event.preventDefault();
    focusable[nextIndex]?.focus();
  }, true);
  confirmationInput.addEventListener('change', () => { actionButton.disabled = !confirmationInput.checked; });
  // Return in the text box answers like the main button.
  if (hasField) fieldInput.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    if (actionButton.hidden) cancelButton.click();
    else actionButton.click();
  });
})();
