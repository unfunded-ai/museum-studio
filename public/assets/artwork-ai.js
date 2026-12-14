(() => {
  if (window.museumArtworkAiBound) return;
  window.museumArtworkAiBound = true;
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const ai = form.matches('[data-artwork-ai-form]') ||
      (form.matches('[data-artwork-form]') && event.submitter?.value === 'ai');
    if (!ai || event.defaultPrevented) return;
    const note = form.querySelector('[name="concept_note"]');
    const noteWordCount = note?.value.match(/[\p{L}\p{N}]+/gu)?.length || 0;
    const message = 'Write at least 10 words about the work so Museum.Studio can finish your entry.';
    const error = form.querySelector('[data-artwork-note-error]');
    if (noteWordCount < 10) {
      event.preventDefault();
      if (error) error.textContent = message;
      note?.focus();
      note?.setCustomValidity(message);
      note?.reportValidity();
      note?.setCustomValidity('');
      return;
    }
    if (error) error.textContent = '';
    if (form.dataset.aiSending === '1') { event.preventDefault(); return; }
    form.dataset.aiSending = '1';
    form.setAttribute('aria-busy', 'true');
    const status = form.querySelector('[data-artwork-ai-progress]');
    if (status) status.hidden = false;
    // Keep the successful submit button in native form data (completion_mode=ai).
    // Repeated clicks are blocked without disabling it before serialization.
    form.querySelectorAll('button[type="submit"]').forEach((button) => {
      button.setAttribute('aria-disabled', 'true');
    });
  });
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('[data-ai-sending]').forEach((form) => {
      delete form.dataset.aiSending;
      form.removeAttribute('aria-busy');
      form.querySelectorAll('[aria-disabled="true"]').forEach((button) => button.removeAttribute('aria-disabled'));
      const status = form.querySelector('[data-artwork-ai-progress]');
      if (status) status.hidden = true;
    });
  });
})();

(() => {
  let dialog, frame, opener;
  const close = () => dialog?.close();
  const create = () => {
    dialog = document.createElement('dialog');
    dialog.className = 'artwork-gallery-preview-dialog';
    dialog.setAttribute('aria-labelledby', 'artwork-gallery-preview-title');
    dialog.innerHTML = '<div class="artwork-gallery-preview-bar"><div><strong id="artwork-gallery-preview-title">Your gallery preview</strong><small>This private preview does not publish the artwork.</small></div><div class="artwork-gallery-preview-devices"><button type="button" class="set-btn" data-artwork-preview-device="desktop" aria-pressed="true">Desktop</button><button type="button" class="set-btn" data-artwork-preview-device="phone" aria-pressed="false">Phone</button></div><button type="button" class="set-btn" data-artwork-preview-close>Back to artwork</button></div><div class="artwork-gallery-preview-stage"><iframe title="Your gallery preview" sandbox="allow-same-origin allow-scripts allow-popups"></iframe></div>';
    document.body.append(dialog);
    frame = dialog.querySelector('iframe');
    dialog.querySelector('[data-artwork-preview-close]').addEventListener('click', close);
    dialog.addEventListener('close', () => {
      frame.removeAttribute('src');
      opener?.focus({ preventScroll: true });
    });
    dialog.querySelectorAll('[data-artwork-preview-device]').forEach((button) => button.addEventListener('click', () => {
      dialog.querySelector('.artwork-gallery-preview-stage').classList.toggle('is-phone', button.dataset.artworkPreviewDevice === 'phone');
      dialog.querySelectorAll('[data-artwork-preview-device]').forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
    }));
  };
  document.addEventListener('click', (event) => {
    const link = event.target.closest('[data-artwork-gallery-preview]');
    if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const previewUrl = new URL(link.href, location.href);
    if (previewUrl.origin !== location.origin || previewUrl.searchParams.get('page') !== 'public-artwork' || previewUrl.searchParams.get('preview') !== '1') return;
    event.preventDefault();
    if (!dialog) create();
    opener = link;
    frame.src = previewUrl.href;
    dialog.showModal();
  });

  document.addEventListener('input', event => {
    const note = event.target;
    if (!(note instanceof HTMLTextAreaElement) || note.name !== 'concept_note') return;
    const error = note.closest('form')?.querySelector('[data-artwork-note-error]');
    if (!error?.textContent) return;
    const noteWordCount = note.value.match(/[\p{L}\p{N}]+/gu)?.length || 0;
    if (noteWordCount >= 10) error.textContent = '';
  });
})();
