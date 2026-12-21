(() => {
  // Words for copying a link without the browser's own pop-up (owner, 24 October 2026).
  const copyWords = {
    title: 'Copy this link',
    line: 'Select the link and copy it.',
    label: 'Link',
    done: 'Done',
    failed: 'Could not copy the link.',
  };

  // Copies the words. Tries the clipboard first, then the older copy command
  // that still works where the clipboard is blocked. True when it was copied.
  const copyWithoutPopup = async (text) => {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch (_) { /* try the older way below */ }
    try {
      const area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.style.position = 'fixed';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      const copied = document.execCommand('copy');
      area.remove();
      return copied;
    } catch (_) {
      return false;
    }
  };

  // When nothing could copy: Studio's own popup shows the link, selected.
  const showLinkToCopy = (text) => {
    if (typeof window.museumInput !== 'function') return false;
    window.museumInput({ title: copyWords.title, lines: [copyWords.line], label: copyWords.label, value: text, readonly: true, cancel: copyWords.done });
    return true;
  };

  // Unsent typing kept in this browser (record-tabs.js, catalogue-order.js and
  // the Website editor keep it as "studio-unsent|..."): copies older than a
  // week are removed on every page, and all of it is removed when Sign out is
  // used and when the sign-in page opens.
  const unsentKeys = () => {
    const keys = [];
    try {
      for (let i = 0; i < window.localStorage.length; i += 1) keys.push(window.localStorage.key(i));
    } catch (_) { return []; }
    return keys.filter((key) => key && key.startsWith('studio-unsent|'));
  };
  const forgetUnsentWork = (olderThan = 0) => {
    unsentKeys().forEach((key) => {
      try {
        if (olderThan) {
          let at = 0;
          try { at = Number(JSON.parse(window.localStorage.getItem(key) || '{}').at || 0); } catch (_) { at = 0; }
          if (Date.now() - at <= olderThan) return;
        }
        window.localStorage.removeItem(key);
      } catch (_) { /* storage switched off */ }
    });
  };
  forgetUnsentWork(7 * 864e5);
  if (document.body?.classList.contains('auth-page') && document.querySelector('.login-form-wrap')) forgetUnsentWork();
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    let action = null;
    try { action = new URL(form.getAttribute('action') || '', window.location.href); } catch (_) { return; }
    if (action.searchParams.get('page') !== 'logout') return;
    // Tell the pages that keep typing not to keep it again while the page closes.
    document.documentElement.dataset.studioSigningOut = 'true';
    forgetUnsentWork();
  }, true);

  const toggle = document.querySelector('[data-menu-toggle]');
  const sidebar = document.getElementById('sidebar');
  const veil = document.querySelector('[data-menu-veil]');

  if (toggle && sidebar && veil) {
    const close = () => {
      sidebar.classList.remove('is-open');
      veil.classList.remove('is-open');
      document.body.classList.remove('menu-open');
    };

    toggle.addEventListener('click', () => {
      const open = sidebar.classList.toggle('is-open');
      veil.classList.toggle('is-open', open);
      document.body.classList.toggle('menu-open', open);
    });
    veil.addEventListener('click', close);
    window.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') close();
    });
  }

  document.querySelectorAll('.category-card input').forEach((input) => {
    input.addEventListener('change', () => {
      document.querySelectorAll('.category-card').forEach((card) => card.classList.remove('is-selected'));
      input.closest('.category-card')?.classList.add('is-selected');
    });
  });

  const maxBytes = 10 * 1024 * 1024;
  const totalMaxBytes = 28 * 1024 * 1024;
  const allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];
  // Room for the typed words and form wrapping sent with the pictures.
  const uploadOverheadBytes = 256 * 1024;

  const wireImageValidation = (form) => {
    const inputs = Array.from(form.querySelectorAll('[data-image-input]'));
    const imageError = form.querySelector('[data-image-error]');
    if (inputs.length === 0) return;
    const filesFor = (input) => Array.from(input.files || []);
    const validateImages = () => {
      const files = inputs.flatMap(filesFor);
      let message = '';
      if (files.length > 6) message = 'Choose no more than 6 images in total.';
      if (!message && files.reduce((total, file) => total + file.size, 0) > totalMaxBytes) message = 'The selected images must total 28 MB or less.';
      const oversized = files.find((file) => file.size > maxBytes);
      if (!message && oversized) message = `${oversized.name} is larger than 10 MB.`;
      const unsupported = files.find((file) => !allowedExtensions.includes((file.name.split('.').pop() || '').toLowerCase()));
      if (!message && unsupported) message = `${unsupported.name} is not a supported image file.`;
      // The server's own limit for one whole upload (Add an artwork). Above it
      // the server receives an empty form, so say it here before sending.
      const fileBytes = Number(form.dataset.fileBytes || 0);
      const overServerFile = fileBytes > 0 && fileBytes < maxBytes ? files.find((file) => file.size > fileBytes) : null;
      if (!message && overServerFile) message = `${overServerFile.name} is larger than ${Math.floor(fileBytes / 1048576 * 10) / 10} MB.`;
      const postBytes = Number(form.dataset.postBytes || 0);
      if (!message && postBytes > 0 && files.reduce((total, file) => total + file.size, 0) + uploadOverheadBytes > postBytes) message = form.dataset.tooLargeTogether || '';
      if (imageError) imageError.textContent = message;
      return message === '';
    };

    const describe = (files) => files.length === 0
      ? ''
      : files.length === 1 ? files[0].name : `${files.length} images selected`;

    inputs.forEach((input) => {
      const zone = input.closest('.record-image-drop') || input.closest('.upload-box');
      const chosen = zone?.querySelector('[data-image-chosen]') || input.closest('.upload-box')?.querySelector('[data-preview]');

      input.addEventListener('change', () => {
        const files = filesFor(input);
        if (chosen) chosen.textContent = describe(files);
        if (!validateImages() || files.length === 0) return;
        // On a new work, choosing the picture only attaches it; the artist saves when ready.
        if (!form.matches('[data-record-images-form]')) return;
        // On an existing work, choosing images should add them. Waiting for a
        // separate save made it look as though nothing had happened at all.
        if (chosen) chosen.textContent = `Adding ${describe(files)}`;
        form.requestSubmit ? form.requestSubmit() : form.submit();
      });

      if (!zone) return;
      const stop = (event) => { event.preventDefault(); event.stopPropagation(); };
      ['dragenter', 'dragover'].forEach((name) => zone.addEventListener(name, (event) => {
        stop(event);
        zone.classList.add('is-dropping');
      }));
      ['dragleave', 'dragend'].forEach((name) => zone.addEventListener(name, (event) => {
        stop(event);
        zone.classList.remove('is-dropping');
      }));
      zone.addEventListener('drop', (event) => {
        stop(event);
        zone.classList.remove('is-dropping');
        const dropped = Array.from(event.dataTransfer?.files || []);
        if (dropped.length === 0 || input.disabled) return;
        const carrier = new DataTransfer();
        dropped.forEach((file) => carrier.items.add(file));
        input.files = carrier.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
      });
    });
    form.addEventListener('submit', (event) => {
      if (!validateImages()) { event.preventDefault(); imageError?.scrollIntoView({ block: 'center', behavior: 'smooth' }); return; }
      keepTypedWords(form);
      // The file input is visually hidden behind the styled drop zone, so the
      // browser's own "Please select a file" bubble has nothing visible to point
      // at and the user sees no reason for the refusal. Say it in the page.
      const required = inputs.find((input) => input.required && filesFor(input).length === 0);
      if (required) {
        event.preventDefault();
        if (imageError) imageError.textContent = 'Add a main image before saving. It is the one thing every record needs.';
        (required.closest('.upload-box') || required.closest('.record-image-drop') || required).scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
    });
  };

  /* Add an artwork: if the server still refuses the pictures as too large, it
     receives nothing at all. Keep the typed words in this browser tab while the
     form is sent and put them back when the form returns with that message.
     Pictures cannot be put back by a page, so the artist chooses them again. */
  // One key per studio, so words typed in one studio never appear in another.
  const typedWordsPrefix = 'studio.addArtworkTypedWords';
  const typedWordsKey = (form) => `${typedWordsPrefix}.${form.dataset.studio || 'none'}`;
  // Kept words are for one trip only: every page except the returned Add an
  // artwork form clears them, so a successful save (which lands on another
  // page) or leaving the form never leaves them behind.
  const clearTypedWords = () => {
    try {
      for (let i = sessionStorage.length - 1; i >= 0; i -= 1) {
        const key = sessionStorage.key(i);
        if (key && key.startsWith(typedWordsPrefix)) sessionStorage.removeItem(key);
      }
    } catch (_) {}
  };
  const notKept = ['csrf_token', 'intake_key', 'MAX_FILE_SIZE', 'artwork_version', 'completion_mode', 'ai_consent'];
  const keepTypedWords = (form) => {
    if (!form.matches('[data-artwork-form]')) return;
    const words = {};
    Array.from(form.elements).forEach((field) => {
      if (!field.name || notKept.includes(field.name) || field.type === 'file' || field.type === 'hidden') return;
      if ((field.type === 'radio' || field.type === 'checkbox') && !field.checked) return;
      words[field.name] = field.value;
    });
    try { sessionStorage.setItem(typedWordsKey(form), JSON.stringify(words)); } catch (_) {}
  };
  const restoreTypedWords = (form) => {
    let words = null;
    try { words = JSON.parse(sessionStorage.getItem(typedWordsKey(form)) || 'null'); } catch (_) {}
    clearTypedWords();
    if (!form.hasAttribute('data-upload-too-large') || !words || typeof words !== 'object') return;
    Array.from(form.elements).forEach((field) => {
      if (!field.name || !(field.name in words) || field.type === 'file' || field.type === 'hidden') return;
      if (field.type === 'radio' || field.type === 'checkbox') {
        field.checked = field.value === words[field.name];
        if (field.checked) field.dispatchEvent(new Event('change', { bubbles: true }));
      } else {
        field.value = String(words[field.name]);
      }
    });
    const imageError = form.querySelector('[data-image-error]');
    if (imageError && form.dataset.tooLargeTogether) imageError.textContent = form.dataset.tooLargeTogether;
  };

  document.querySelectorAll('[data-artwork-form], [data-record-images-form]').forEach(wireImageValidation);
  const addArtworkForms = document.querySelectorAll('[data-artwork-form]');
  if (addArtworkForms.length === 0) clearTypedWords();
  addArtworkForms.forEach(restoreTypedWords);

  /* Category-specific fields carry data-category-extra listing the categories
     they belong to. The markup was there but nothing ever acted on it, so a
     painting was asked for its base diameter. */
  const wireCategoryExtras = () => {
    const extras = Array.from(document.querySelectorAll('[data-category-extra]'));
    if (extras.length === 0) return;
    const inputs = Array.from(document.querySelectorAll('[name="category"]'));
    if (inputs.length === 0) return;
    const currentCategory = () => {
      const radio = inputs.find((input) => input.type === 'radio' && input.checked);
      if (radio) return radio.value;
      const select = inputs.find((input) => input.tagName === 'SELECT');
      return select ? select.value : '';
    };
    const apply = () => {
      const category = currentCategory();
      extras.forEach((field) => {
        const allowed = (field.getAttribute('data-category-extra') || '').split(',').map((s) => s.trim());
        field.hidden = !allowed.includes(category);
      });
    };
    inputs.forEach((input) => input.addEventListener('change', apply));
    apply();
  };
  wireCategoryExtras();

  // Add a work: Enter in a plain material field starts the next material instead of saving the work.
  document.querySelectorAll('input[name="medium_materials"]:not([type="hidden"]),input[name="support_materials"]:not([type="hidden"])').forEach((input) => {
    if (input.closest('[data-token-field]')) return;
    input.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || event.isComposing) return;
      event.preventDefault();
      const value = input.value.replace(/[\s,]+$/, '');
      if (value) input.value = `${value}, `;
    });
  });

  document.querySelectorAll('[data-token-field]').forEach((field) => {
    const list = field.querySelector('.record-token-list');
    const hidden = field.querySelector('[data-token-value]');
    const input = field.querySelector('[data-token-input]');
    if (!list || !hidden || !input) return;
    if (field.dataset.studioTabWired) return;
    field.dataset.studioTabWired = '1';

    const tokens = () => Array.from(list.querySelectorAll('[data-token-remove]')).map((button) => button.firstChild?.textContent?.trim() || '').filter(Boolean);
    const sync = () => { hidden.value = tokens().join(', '); };
    const remove = (button) => { button.remove(); sync(); };
    list.querySelectorAll('[data-token-remove]').forEach((button) => button.addEventListener('click', () => remove(button)));

    input.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' && event.key !== ',') return;
      const value = input.value.trim().replace(/,$/, '');
      event.preventDefault();
      if (!value) return;
      if (tokens().some((token) => token.toLowerCase() === value.toLowerCase())) {
        input.value = '';
        return;
      }
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.tokenRemove = '';
      button.append(document.createTextNode(value));
      const close = document.createElement('span');
      close.setAttribute('aria-hidden', 'true');
      close.textContent = '×';
      button.append(close);
      button.addEventListener('click', () => remove(button));
      list.append(button);
      input.value = '';
      sync();
    });
  });

document.querySelectorAll('[data-counted-field]').forEach((field) => {
    const count = document.querySelector(`[data-character-count="${field.name}"]`);
    if (!count) return;
    const update = () => { count.textContent = String(field.value.length); };
    field.addEventListener('input', update);
    update();
});

document.querySelectorAll('[data-copy-text]').forEach((button) => {
  button.addEventListener('click', async () => {
    const text = button.dataset.copyText || '';
    if (await copyWithoutPopup(text)) {
      const original = button.textContent;
      button.textContent = 'Copied';
      setTimeout(() => { button.textContent = original; }, 1500);
    } else if (!showLinkToCopy(text)) {
      // No Studio popup on this page: say so on the button, never silently.
      const original = button.textContent;
      button.textContent = copyWords.failed;
      setTimeout(() => { button.textContent = original; }, 2500);
    }
  });
});

document.querySelectorAll('[data-copy-input]').forEach((button) => {
  button.addEventListener('click', () => {
    const input = button.closest('form')?.querySelector('.snippet-label input');
    if (!input) return;
    input.select();
    navigator.clipboard?.writeText(input.value);
    button.textContent = 'Copied';
  });
});

/* Share. One behaviour everywhere: copy the address and say so. No operating
   system sheet, which on desktop is a heavy dialog for what is really just
   "give me the link". The label lives in its own span so swapping the word does
   not wipe the icon. */
/* Artwork thumbnails. They looked clickable and had a current state, but no
   handler existed, so clicking one did nothing at all. */
const storeMain = document.querySelector('[data-store-main]');
const storeMainPerspective = document.querySelector('[data-store-main-label]');
const alignStoreMainPerspective = () => {
  if (!storeMain || !storeMainPerspective) return;
  const imageBox = storeMain.getBoundingClientRect();
  const frameBox = storeMainPerspective.parentElement.getBoundingClientRect();
  const aspect = storeMain.naturalWidth > 0 && storeMain.naturalHeight > 0
    ? storeMain.naturalWidth / storeMain.naturalHeight
    : imageBox.width / imageBox.height;
  const visibleWidth = Math.min(imageBox.width, imageBox.height * aspect);
  const visibleHeight = Math.min(imageBox.height, imageBox.width / aspect);
  storeMainPerspective.style.left = `${imageBox.left - frameBox.left}px`;
  storeMainPerspective.style.top = `${imageBox.top - frameBox.top + visibleHeight * 0.8}px`;
  storeMainPerspective.style.bottom = 'auto';
  storeMainPerspective.style.width = `${visibleWidth}px`;
  storeMainPerspective.style.height = `${visibleHeight * 0.2}px`;
};
if (storeMain && storeMainPerspective) {
  storeMain.addEventListener('load', alignStoreMainPerspective);
  window.addEventListener('resize', alignStoreMainPerspective);
  if ('ResizeObserver' in window) new ResizeObserver(alignStoreMainPerspective).observe(storeMain);
}

document.querySelectorAll('[data-store-thumb]').forEach((thumb, _index, all) => {
  thumb.addEventListener('click', () => {
    if (!storeMain) return;
    storeMain.src = thumb.dataset.storeThumb;
    if (storeMainPerspective) {
      const line = storeMainPerspective.querySelector('[data-store-main-perspective-line]');
      const perspectiveLine = thumb.dataset.storePerspectiveLine || '';
      if (line) line.textContent = perspectiveLine;
      storeMainPerspective.hidden = perspectiveLine === '';
      if (perspectiveLine !== '') alignStoreMainPerspective();
    }
    all.forEach((other) => {
      const on = other === thumb;
      other.classList.toggle('is-current', on);
      if (on) other.setAttribute('aria-current', 'true');
      else other.removeAttribute('aria-current');
    });
  });
});

/* On an artist website, the artwork facts define the desktop hero's vertical
   boundary. Keep every selected image inside that boundary while preserving
   its full proportions and anchoring its visible pixels to the top left. */
const artworkHeroGrid = document.querySelector('.artist .store-grid');
const artworkHeroCopy = artworkHeroGrid?.querySelector('.store-copy');
const artworkHeroBoundary = artworkHeroCopy?.querySelector('.store-assurances') || artworkHeroCopy;

if (artworkHeroGrid && artworkHeroBoundary) {
  const syncArtworkHeroBoundary = () => {
    if (window.matchMedia('(max-width: 900px)').matches) {
      artworkHeroGrid.style.removeProperty('--artwork-hero-max-height');
      return;
    }
    const gridTop = artworkHeroGrid.getBoundingClientRect().top;
    const boundaryBottom = artworkHeroBoundary.getBoundingClientRect().bottom;
    const maxHeight = Math.floor(boundaryBottom - gridTop);
    if (maxHeight > 0) artworkHeroGrid.style.setProperty('--artwork-hero-max-height', `${maxHeight}px`);
  };

  syncArtworkHeroBoundary();
  window.addEventListener('resize', syncArtworkHeroBoundary);
  window.addEventListener('load', syncArtworkHeroBoundary, { once: true });
  document.fonts?.ready.then(syncArtworkHeroBoundary);
  if ('ResizeObserver' in window) new ResizeObserver(syncArtworkHeroBoundary).observe(artworkHeroCopy);
}

/* The artwork hero is the same shared renderer for hosted sites and previews,
   so one accessible viewer keeps every existing and new site in sync. It copies the currently selected thumbnail image at open time. */
const artworkLightbox = document.querySelector('[data-artwork-lightbox]');
const artworkLightboxOpener = document.querySelector('[data-artwork-lightbox-open]');
const artworkLightboxImage = artworkLightbox?.querySelector('[data-artwork-lightbox-image]');
const artworkLightboxClose = artworkLightbox?.querySelector('[data-artwork-lightbox-close]');
let artworkLightboxReturnFocus = null;

if (artworkLightbox && artworkLightboxOpener && artworkLightboxImage) {
  const finishArtworkLightboxClose = () => {
    document.body.classList.remove('has-artwork-lightbox');
    const returnFocus = artworkLightboxReturnFocus;
    artworkLightboxReturnFocus = null;
    returnFocus?.focus({ preventScroll: true });
  };
  const closeArtworkLightbox = () => {
    if (!artworkLightbox.hasAttribute('open')) return;
    if (typeof artworkLightbox.close === 'function') artworkLightbox.close();
    else {
      artworkLightbox.removeAttribute('open');
      finishArtworkLightboxClose();
    }
  };

  artworkLightboxOpener.addEventListener('click', () => {
    if (artworkLightbox.hasAttribute('open')) return;
    const currentImage = document.querySelector('[data-store-main]');
    if (!currentImage) return;
    artworkLightboxImage.src = currentImage.getAttribute('src') || currentImage.currentSrc;
    artworkLightboxImage.alt = currentImage.alt;
    artworkLightboxReturnFocus = artworkLightboxOpener;
    document.body.classList.add('has-artwork-lightbox');
    if (typeof artworkLightbox.showModal === 'function') artworkLightbox.showModal();
    else artworkLightbox.setAttribute('open', '');
    artworkLightboxClose?.focus({ preventScroll: true });
  });
  artworkLightboxClose?.addEventListener('click', closeArtworkLightbox);
  artworkLightbox.addEventListener('click', (event) => {
    if (event.target === artworkLightbox) closeArtworkLightbox();
  });
  artworkLightbox.addEventListener('close', finishArtworkLightboxClose);
}

document.querySelectorAll('[data-share]').forEach((link) => {
  link.addEventListener('click', async (event) => {
    event.preventDefault();
    const url = link.href || window.location.href;
    const label = link.querySelector('[data-share-label]');
    const said = (word) => {
      if (!label) return;
      if (!link.dataset.shareWord) link.dataset.shareWord = label.textContent;
      label.textContent = word;
      window.clearTimeout(link.dataset.shareTimer);
      link.dataset.shareTimer = window.setTimeout(() => {
        label.textContent = link.dataset.shareWord;
      }, 2200);
    };
    if (await copyWithoutPopup(url)) said('Link copied!');
    else if (!showLinkToCopy(url)) said(copyWords.failed);
  });
});

const inquiryForm = document.querySelector('[data-inquiry-form]');
const inquiryMessage = inquiryForm?.querySelector('textarea[name="message"]');
const inquiryDrafts = {};
if (inquiryForm && inquiryMessage) inquiryDrafts[inquiryForm.dataset.inquiryMode || 'inquiry'] = inquiryMessage.value;
const syncInquiryControls = () => {
  document.querySelectorAll('[data-inquiry-toggle]').forEach((control) => {
    const mode = control.dataset.inquiryToggle === 'visit' ? 'visit' : 'inquiry';
    control.setAttribute('aria-controls', 'artwork-inquiry');
    control.setAttribute('aria-expanded', String(!!inquiryForm?.classList.contains('is-open') && mode === (inquiryForm.dataset.inquiryMode || 'inquiry')));
  });
};
syncInquiryControls();
document.querySelectorAll('[data-inquiry-toggle]').forEach((button) => {
  button.addEventListener('click', (event) => {
    const form = document.querySelector('[data-inquiry-form]');
    if (!form) return;
    // The link carries an href so it still works without JS. With JS the form
    // should just open, not reload the whole page underneath the reader.
    event.preventDefault();
    const mode = button.dataset.inquiryToggle === 'visit' ? 'visit' : 'inquiry';
    const previous = form.dataset.inquiryMode || 'inquiry';
    const message = form.querySelector('textarea[name="message"]');
    if (message) {
      inquiryDrafts[previous] = message.value;
      message.value = inquiryDrafts[mode] ?? (mode === 'visit' ? message.dataset.visitDefault : message.dataset.inquiryDefault) ?? message.value;
    }
    form.classList.toggle('is-open', mode !== previous || !form.classList.contains('is-open'));
    form.dataset.inquiryMode = mode;
    const type = form.querySelector('[name="inquiry_type"]');
    if (type) type.value = mode;
    const notice = form.querySelector('[data-visit-notice]');
    if (notice) notice.hidden = mode !== 'visit';
    const submit = form.querySelector('[data-inquiry-submit]');
    if (submit) submit.textContent = mode === 'visit' ? 'Send visit request' : 'Send inquiry';
    syncInquiryControls();
    if (form.classList.contains('is-open')) {
      const first = form.querySelector('input:not([type="hidden"]), textarea');
      // A keyboard press arrives as a click with detail 0. There is no phone
      // keyboard to push the page, so keyboard users go straight to the first field.
      if (event.detail !== 0 && window.matchMedia('(max-width: 700px)').matches) {
        // On a phone, bring the whole form into the middle of the screen. Focusing
        // the first field here let the keyboard push the page somewhere else.
        const tall = form.getBoundingClientRect().height > window.innerHeight * 0.85;
        const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        form.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: tall ? 'start' : 'center' });
      } else if (first) {
        first.focus();
      }
    }
  });
});

/* Reordering, for both the works table and the artwork images.
   Drag needs dataTransfer set and a drop handler or the browser never starts
   the drag. Move controls are provided as well, so this works by keyboard and
   on a trackpad where dragging is awkward. */
function studioReorder(container, itemSelector, onChange) {
  let dragged = null;
  let grabbed = null;

  const items = () => Array.from(container.querySelectorAll(itemSelector));

  // Items are not always direct children of the container they are found in,
  // so insert into the item's own parent or the browser refuses the move.
  const listOf = (item) => item.parentElement;

  const place = (target, event, horizontal) => {
    if (!dragged || dragged === target) return;
    if (listOf(dragged) !== listOf(target)) return;
    const box = target.getBoundingClientRect();
    const before = horizontal
      ? event.clientX < box.left + box.width / 2
      : event.clientY < box.top + box.height / 2;
    listOf(target).insertBefore(dragged, before ? target : target.nextSibling);
  };

  const horizontal = container.hasAttribute('data-reorder-horizontal');

  items().forEach((item) => {
    item.setAttribute('draggable', 'true');
    item.setAttribute('aria-grabbed', 'false');
    item.addEventListener('dragstart', (event) => {
      dragged = item;
      item.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        // Required, or Chrome and Firefox refuse to begin the drag.
        event.dataTransfer.setData('text/plain', '');
      }
    });
    item.addEventListener('dragend', () => {
      item.classList.remove('is-dragging');
      dragged = null;
      onChange();
    });
    item.addEventListener('dragover', (event) => {
      event.preventDefault();
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
      place(item, event, horizontal);
    });
    item.addEventListener('drop', (event) => {
      event.preventDefault();
      onChange();
    });
  });

  container.addEventListener('dragover', (event) => event.preventDefault());
  container.addEventListener('drop', (event) => { event.preventDefault(); onChange(); });

  // Keyboard reordering follows the familiar accessible grab pattern: focus a
  // card, press Space to pick it up, move it with an arrow, and Space to drop.
  // Modifier + Arrow remains available for people already using that shortcut.
  items().forEach((item) => {
    item.tabIndex = 0;
    item.addEventListener('keydown', (event) => {
      if ((event.key === ' ' || event.key === 'Enter') && !(event.metaKey || event.ctrlKey || event.altKey)) {
        event.preventDefault();
        if (grabbed === item) {
          grabbed = null;
          item.setAttribute('aria-grabbed', 'false');
          item.classList.remove('is-keyboard-grabbed');
          onChange();
        } else {
          if (grabbed) {
            grabbed.setAttribute('aria-grabbed', 'false');
            grabbed.classList.remove('is-keyboard-grabbed');
          }
          grabbed = item;
          item.setAttribute('aria-grabbed', 'true');
          item.classList.add('is-keyboard-grabbed');
        }
        return;
      }
      if (event.key === 'Escape' && grabbed === item) {
        event.preventDefault();
        grabbed = null;
        item.setAttribute('aria-grabbed', 'false');
        item.classList.remove('is-keyboard-grabbed');
        return;
      }
      const back = event.key === 'ArrowUp' || event.key === 'ArrowLeft';
      const forward = event.key === 'ArrowDown' || event.key === 'ArrowRight';
      const shortcut = event.metaKey || event.ctrlKey || event.altKey;
      if ((!back && !forward) || (grabbed !== item && !shortcut)) return;
      event.preventDefault();
      const list = listOf(item);
      const sibling = back ? item.previousElementSibling : item.nextElementSibling;
      if (!sibling || !sibling.matches(itemSelector)) return;
      if (back) list.insertBefore(item, sibling);
      else list.insertBefore(sibling, item);
      onChange();
      item.focus({ preventScroll: true });
    });
  });

  onChange();
}

document.querySelectorAll('[data-image-sort]').forEach((container) => {
  let saveTimer = null;
  studioReorder(container, '[data-image-card]', () => {
    container.querySelectorAll('[data-image-card]').forEach((card, index) => {
      const badge = card.querySelector('[data-image-position]');
      if (badge) badge.textContent = index === 0 ? 'Front image' : 'Image ' + (index + 1);
      card.classList.toggle('is-front', index === 0);
    });
    const railForm = document.querySelector('[data-rail-form]');
    const railValue = railForm?.querySelector('[data-rail-value]');
    const order = Array.from(container.querySelectorAll('input[name="image_order[]"]')).map((input) => input.value).join(',');
    if (railForm && railValue && order && railValue.value !== order) {
      railValue.value = order;
      window.clearTimeout(saveTimer);
      saveTimer = window.setTimeout(() => {
        railForm.requestSubmit ? railForm.requestSubmit() : railForm.submit();
      }, 450);
    }
  });
});

document.querySelectorAll('[data-rail-sort]').forEach((container) => {
  const form = container.closest('[data-rail-form]');
  const value = form?.querySelector('[data-rail-value]');
  let initial = value ? value.value : '';
  studioReorder(container, '[data-rail-item]', () => {
    if (!value) return;
    value.value = Array.from(container.querySelectorAll('[data-rail-item]'))
      .map((item) => item.dataset.imageId).join(',');
    if (value.value !== initial) {
      initial = value.value;
      form.requestSubmit ? form.requestSubmit() : form.submit();
    }
  });
});

document.querySelectorAll('[data-lb-sort]').forEach((container) => {
  const value = document.querySelector('[data-lb-order-value]');
  const bar = document.querySelector('[data-lb-order-form]');
  let initial = value ? value.value : '';
  let saveTimer = null;
  studioReorder(container, '[data-lb-item]', () => {
    const cards = Array.from(container.querySelectorAll('[data-lb-item]'));
    const order = cards.map((card) => card.dataset.artworkId).join(',');
    if (value) value.value = order;
    if (bar) bar.classList.toggle('is-changed', order !== initial);
    cards.forEach((card, index) => {
      const badge = card.querySelector('[data-lb-pos]');
      if (badge) badge.textContent = index + 1;
    });
    if (bar && order && order !== initial) {
      initial = order;
      const note = bar.querySelector('span');
      if (note) note.textContent = 'Saving the new order…';
      window.clearTimeout(saveTimer);
      saveTimer = window.setTimeout(() => {
        bar.requestSubmit ? bar.requestSubmit() : bar.submit();
      }, 450);
    }
  });
  container.setAttribute('aria-label', 'Lookbook works. Press Space on a work, use an arrow key to move it, then press Space again.');
});

document.querySelectorAll('[data-works-sort]').forEach((container) => {
  const sync = () => {
    const value = document.querySelector('[data-works-order-value]');
    if (value) {
      value.value = Array.from(container.querySelectorAll('[data-work-row]'))
        .map((row) => row.dataset.workId).join(',');
    }
  };
  studioReorder(container, '[data-work-row]', sync);

  document.querySelector('[data-works-search]')?.addEventListener('input', (event) => {
    const query = event.target.value.trim().toLowerCase();
    // Studio catalogue: commas mean alternatives, not one literal phrase.
    const queries = (document.body.classList.contains('studio-purpose-enabled') ? query.split(',') : [query])
      .map((term) => term.trim()).filter(Boolean);
    container.querySelectorAll('[data-work-row]').forEach((row) => {
      row.classList.toggle('is-filtered', queries.length > 0 && !queries.some((term) => (row.dataset.workSearch || '').includes(term)));
    });
  });
});

})();

/* Approved overlay drawers: Escape closes, focus is trapped and restored, the
   page behind stays put. Closing plays the opening animation in reverse and
   then follows the drawer's own close link, so the browser Back button and
   history behave the same way with or without JavaScript. */
(function () {
  const panel = document.querySelector('[data-drawer]');
  if (!panel) return;

  const veil = document.querySelector('.drawer-veil, .stats-veil');
  const closer = panel.querySelector('[data-drawer-close]');
  const root = document.documentElement;
  const previousOverflow = root.style.overflow;
  const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  root.style.overflow = 'hidden';

  let leaving = false;

  const release = () => { root.style.overflow = previousOverflow; };

  const close = (href) => {
    const target = href || (closer && closer.getAttribute('href'));
    if (!target) return;
    if (leaving) return;
    leaving = true;
    if (reduced) { release(); window.location.href = target; return; }

    let done = false;
    const go = () => { if (done) return; done = true; release(); window.location.href = target; };
    panel.addEventListener('animationend', go, { once: true });
    setTimeout(go, 900);
    panel.classList.add('is-closing');
    if (veil) veil.classList.add('is-closing');
  };

  document.querySelectorAll('[data-drawer-close]').forEach((el) => {
    el.addEventListener('click', (event) => {
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.button) return;
      event.preventDefault();
      close(el.getAttribute('href'));
    });
  });

  const focusable = () => Array.from(panel.querySelectorAll(
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
  )).filter((el) => el.offsetParent !== null);

  const first = focusable()[0];
  if (first) first.focus({ preventScroll: true });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      return;
    }
    if (event.key !== 'Tab') return;
    const items = focusable();
    if (!items.length) return;
    const edgeStart = items[0];
    const edgeEnd = items[items.length - 1];
    if (event.shiftKey && document.activeElement === edgeStart) {
      event.preventDefault();
      edgeEnd.focus();
    } else if (!event.shiftKey && document.activeElement === edgeEnd) {
      event.preventDefault();
      edgeStart.focus();
    }
  });

  window.addEventListener('pagehide', release);
})();

/* People list search. */
(function () {
  const box = document.querySelector('[data-people-search]');
  if (!box) return;
  box.addEventListener('input', () => {
    const q = box.value.trim().toLowerCase();
    document.querySelectorAll('[data-person]').forEach((row) => {
      row.classList.toggle('is-filtered', q !== '' && !(row.dataset.personSearch || '').includes(q));
    });
  });
})();

/* Copy the lookbook share link. */
(function () {
  document.querySelectorAll('[data-copy-link]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const el = document.getElementById('lb-link');
      if (btn.disabled || !el || !navigator.clipboard) return;
      navigator.clipboard.writeText(el.textContent.trim()).then(() => {
        const was = btn.textContent;
        btn.textContent = 'Copied';
        setTimeout(() => { btn.textContent = was; }, 1600);
      }).catch(() => {});
    });
  });
})();

/* The lookbook email on Send it (issue #710). Choosing someone from People
   fills the address. Send goes once: Studio sends it from the studio and keeps
   it in that person's conversation in Messages. The words come from the page. */
(function () {
  const form = document.querySelector('form[data-lb-send]');
  if (!form) return;
  const live = form.dataset.live === '1';
  const to = document.getElementById('lb-to');
  const person = document.getElementById('lb-person');
  const message = document.getElementById('lb-message');
  const send = document.getElementById('lb-send');
  person?.addEventListener('change', () => {
    if (to) to.value = person.value;
  });
  to?.addEventListener('input', () => {
    if (person && person.value !== to.value.trim()) person.value = '';
  });
  form.addEventListener('submit', (event) => {
    // A second press while the first is on its way sends nothing.
    if (!live || form.dataset.sending === '1') { event.preventDefault(); return; }
    form.dataset.sending = '1';
    if (send) {
      send.disabled = true;
      if (send.dataset.sending) send.textContent = send.dataset.sending;
    }
  });

  document.querySelectorAll('[data-copy-message]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (btn.disabled || !live || !message || !navigator.clipboard) return;
      navigator.clipboard.writeText(message.value).then(() => {
        const was = btn.textContent;
        btn.textContent = 'Copied';
        setTimeout(() => { btn.textContent = was; }, 1600);
      }).catch(() => {});
    });
  });
})();

/* The manual sale form opens in a window from the Sales header button, or on
   arrival from an artwork or accepted offer (#record-a-sale, see csp-actions.js).
   Choosing a work with an accepted offer fills in the agreed terms. */
(function () {
  const form = document.querySelector('form[data-sale-offers]');
  if (!form) return;
  const offers = JSON.parse(form.dataset.saleOffers);
  form.elements.namedItem('artwork_id').addEventListener('change', (event) => {
    const offer = offers[event.target.value];
    ['private_price_id', 'contact_id', 'artwork_amount', 'shipping_amount'].forEach((name) => {
      form.elements.namedItem(name).value = offer?.[name] || '';
    });
    form.elements.namedItem('status').value = offer ? 'unpaid' : 'paid';
    const note = form.closest('dialog, details')?.querySelector('[data-sale-offer-note]');
    if (note) note.hidden = !offer;
  });
})();

/* Show and hide a password field. */
(function () {
  document.querySelectorAll('[data-password-toggle]').forEach((btn) => {
    const field = document.getElementById(btn.dataset.passwordToggle);
    if (!field) return;
    btn.addEventListener('click', () => {
      const hidden = field.type === 'password';
      field.type = hidden ? 'text' : 'password';
      btn.textContent = hidden ? 'Hide' : 'Show';
      btn.setAttribute('aria-pressed', String(hidden));
      field.focus({ preventScroll: true });
    });
  });
})();

/* Keep the browser from filling saved sign-in details into boxes that are
   only for typing something new. The box stays read-only until the person
   clicks or tabs into it, and browsers do not autofill a read-only box. */
(function () {
  document.querySelectorAll('[data-no-autofill]').forEach((field) => {
    field.readOnly = true;
    const open = () => { field.readOnly = false; };
    field.addEventListener('focus', open, { once: true });
    field.addEventListener('pointerdown', open, { once: true });
  });
})();

/* Format a United States phone number as it is typed. */
(function () {
  document.querySelectorAll('[data-phone]').forEach((input) => {
    const country = input.closest('label')?.querySelector('[name="phone_country"]');
    const format = () => {
      if (country && country.value !== '+1') return;
      // (20 Dec) A US number never starts with 1, so a typed or pasted country code (+1 415 ...) is dropped, not kept as the area code.
      const digits = input.value.replace(/\D/g, '').replace(/^1/, '').slice(0, 10);
      if (digits.length <= 3) { input.value = digits; return; }
      if (digits.length <= 6) { input.value = digits.slice(0, 3) + '-' + digits.slice(3); return; }
      input.value = digits.slice(0, 3) + '-' + digits.slice(3, 6) + '-' + digits.slice(6);
    };
    input.addEventListener('input', format);
    input.addEventListener('blur', format);
    country?.addEventListener('change', format);
  });
})();

/* Lookbook artwork picker: search and a running count of what is selected. */
(function () {
  const search = document.querySelector('[data-picker-search]');
  const picks = Array.from(document.querySelectorAll('[data-pick]'));
  const selected = document.querySelector('[data-picker-selected]');
  if (picks.length === 0) return;

  const count = () => {
    if (!selected) return;
    const n = picks.filter((p) => {
      const box = p.querySelector('input');
      return box && box.checked && !box.disabled;
    }).length;
    selected.textContent = n === 0 ? 'Nothing selected' : n === 1 ? '1 work selected' : n + ' works selected';
  };

  picks.forEach((pick) => pick.querySelector('input')?.addEventListener('change', count));
  count();

  search?.addEventListener('input', () => {
    const q = search.value.trim().toLowerCase();
    picks.forEach((pick) => {
      pick.classList.toggle('is-filtered', q !== '' && !(pick.dataset.pickSearch || '').includes(q));
    });
  });
})();

/* Chip and segment controls: reflect the choice as soon as it is clicked,
   instead of only after saving. */
(function () {
  const paint = (group, selector, activeClass) => {
    group.forEach((el) => {
      const box = el.querySelector('input');
      if (!box) return;
      el.classList.toggle(activeClass, box.checked);
    });
  };

  const chips = Array.from(document.querySelectorAll('.lb-chip'));
  if (chips.length) {
    const sync = () => paint(chips, '.lb-chip', 'is-on');
    chips.forEach((chip) => chip.querySelector('input')?.addEventListener('change', sync));
    sync();
  }

  document.querySelectorAll('.set-segment').forEach((segment) => {
    const options = Array.from(segment.querySelectorAll('label'));
    const sync = () => paint(options, 'label', 'is-on');
    options.forEach((option) => option.querySelector('input')?.addEventListener('change', () => {
      // Radios in the same group live in one segment, so repaint them all.
      options.forEach((other) => other.classList.remove('is-on'));
      sync();
    }));
    sync();
  });

  const syncPaymentProvider = (owner, checked) => {
    if (!owner.classList.contains('paid-provider')) return;
    owner.classList.toggle('is-inactive', !checked);
    const badge = owner.querySelector('.paid-badge');
    if (!badge) return;
    badge.textContent = checked ? 'Selected' : 'Choose';
    badge.classList.toggle('is-on', checked);
  };

  document.querySelectorAll('.paid-provider, .set-swatch, .set-ai-option').forEach((card) => {
    const box = card.querySelector('input');
    if (!box) return;
    syncPaymentProvider(card, box.checked);
    box.addEventListener('change', () => {
      const name = box.getAttribute('name');
      if (name) {
        document.querySelectorAll('[name="' + name + '"]').forEach((sibling) => {
          const owner = sibling.closest('.paid-provider, .set-swatch, .set-ai-option');
          if (owner) owner.classList.toggle('is-on', sibling.checked);
          if (owner) syncPaymentProvider(owner, sibling.checked);
          if (owner && owner.classList.contains('set-swatch')) owner.classList.toggle('is-picked', sibling.checked);
        });
      }
    });
  });
})();

/* Field help follows the approved help-mark behavior used elsewhere in the app:
   the mark stays beside its label and the light explanation opens
   on hover. The bubble is mounted at document level and positioned against the
   viewport, so a drawer, card or screen edge can never crop it. Keyboard focus
   exposes the same explanation without turning the mark into a click-toggle
   control. */
(() => {
  // Tab navigation and drawers insert help after the initial page load.
  // Keep one controller, unique IDs, and only live trigger/bubble pairs.
  const pairs = new Map();
  const bound = new WeakSet();
  let nextId = 0;
  const bubbleId = () => {
    let id;
    do { id = 'help-bubble-' + nextId++; } while (document.getElementById(id));
    return id;
  };

  const viewportGap = 12;
  const bubbleGap = 10;
  let activeDot = null;
  let activeBubble = null;

  const hide = (dot) => {
    if (dot && activeDot !== dot) return;
    activeBubble?.classList.remove('is-visible');
    activeDot = null;
    activeBubble = null;
  };

  const place = () => {
    if (!activeDot || !activeBubble) return;
    if (!activeDot.isConnected) { hide(); return; }
    const dotBox = activeDot.getBoundingClientRect();
    const bubbleBox = activeBubble.getBoundingClientRect();
    const maxLeft = Math.max(viewportGap, window.innerWidth - viewportGap - bubbleBox.width);
    const maxTop = Math.max(viewportGap, window.innerHeight - viewportGap - bubbleBox.height);

    let left = dotBox.left + (dotBox.width - bubbleBox.width) / 2;
    left = Math.max(viewportGap, Math.min(left, maxLeft));

    let top = dotBox.top - bubbleBox.height - bubbleGap;
    if (top < viewportGap) top = dotBox.bottom + bubbleGap;
    top = Math.max(viewportGap, Math.min(top, maxTop));

    activeBubble.style.left = Math.round(left) + 'px';
    activeBubble.style.top = Math.round(top) + 'px';
  };

  const show = (dot, bubble) => {
    if (activeDot && activeDot !== dot) hide();
    // A form window (an open <dialog>) sits above the whole page, so a card
    // left on the page would open hidden behind it. Keep the card with the
    // window it belongs to.
    const home = dot.closest('dialog[open]') || document.body;
    if (bubble.parentNode !== home) home.appendChild(bubble);
    activeDot = dot;
    activeBubble = bubble;
    bubble.classList.add('is-visible');
    place();
  };

  const enhanceDot = (dot) => {
    if (pairs.has(dot)) return;
    const text = dot.getAttribute('title') || dot.dataset.help || '';
    if (!text) return;

    const previous = dot.previousSibling;
    if (!dot.closest('.field-help-anchor') && previous && previous.nodeType === Node.TEXT_NODE && previous.textContent.trim() !== '') {
      const labelText = previous.textContent.trimEnd();
      const wordMatch = labelText.match(/^(.*?)(\S+)$/s);
      const labelLine = document.createElement('span');
      labelLine.className = 'field-help-label';
      dot.parentNode.insertBefore(labelLine, previous);
      if (wordMatch && wordMatch[1]) labelLine.append(document.createTextNode(wordMatch[1]));
      const anchor = document.createElement('span');
      anchor.className = 'field-help-anchor';
      anchor.append(document.createTextNode(wordMatch ? wordMatch[2] : labelText), dot);
      labelLine.append(anchor);
      previous.remove();
    }

    // Held on the element so the browser stops showing its own tooltip on top.
    dot.removeAttribute('title');
    dot.dataset.help = text;

    const bubble = document.createElement('span');
    bubble.className = 'help-bubble';
    bubble.id = bubbleId();
    bubble.setAttribute('role', 'tooltip');
    bubble.textContent = text;
    document.body.appendChild(bubble);

    // Tab moves from field to field: the mark is never a stop (owner, 24 Oct 2026).
    // Hover and click still open the card.
    dot.setAttribute('tabindex', '-1');
    dot.setAttribute('aria-describedby', bubble.id);
    dot.setAttribute('aria-label', dot.dataset.helpLabel || 'What this means');
    bind(dot, bubble);
  };

  const enhanceMark = (mark) => {
    const trigger = mark.querySelector('.helpmark-q');
    const bubble = mark.querySelector('.helpmark-pop');
    if (!trigger || !bubble || pairs.has(trigger)) return;
    bubble.classList.add('help-bubble');
    if (!bubble.id || document.getElementById(bubble.id) !== bubble) bubble.id = bubbleId();
    bubble.setAttribute('role', 'tooltip');
    document.body.appendChild(bubble);
    trigger.setAttribute('aria-describedby', bubble.id);
    trigger.setAttribute('tabindex', '-1');
    bind(trigger, bubble);
  };

  const bind = (trigger, bubble) => {
    pairs.set(trigger, bubble);
    if (bound.has(trigger)) return;
    bound.add(trigger);
    trigger.addEventListener('mouseenter', () => show(trigger, pairs.get(trigger)));
    trigger.addEventListener('mouseleave', () => hide(trigger));
    trigger.addEventListener('focus', () => show(trigger, pairs.get(trigger)));
    trigger.addEventListener('blur', () => hide(trigger));
    trigger.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') { hide(trigger); trigger.blur(); }
    });
  };

  const enhance = (root) => {
    if (root.nodeType !== Node.ELEMENT_NODE && root !== document) return;
    const dots = '.help-dot[title], .help-dot[data-help]';
    if (root.matches?.(dots)) enhanceDot(root);
    root.querySelectorAll(dots).forEach(enhanceDot);
    if (root.matches?.('.helpmark')) enhanceMark(root);
    root.querySelectorAll('.helpmark').forEach(enhanceMark);
  };
  enhance(document);
  new MutationObserver((changes) => {
    for (const [trigger, bubble] of pairs) {
      if (!trigger.isConnected) {
        hide(trigger);
        bubble.remove();
        pairs.delete(trigger);
      }
    }
    changes.forEach(change => change.addedNodes.forEach(node => {
      if (node.isConnected) enhance(node);
    }));
  }).observe(document.body, { childList: true, subtree: true });

  window.addEventListener('resize', place, { passive: true });
  window.addEventListener('scroll', place, { capture: true, passive: true });
})();

/* A changed card is an unsaved choice. Never operate on the old account. */
(() => {
  document.querySelectorAll('.paid-form[data-saved-provider]').forEach((form) => {
    const controls = form.querySelector('[data-connection-controls]');
    const notice = form.querySelector('[data-provider-change]');
    const update = () => {
      const selected = form.querySelector('input[name="provider"]:checked');
      const dirty = (selected?.value ?? '') !== form.dataset.savedProvider;
      if (controls) controls.disabled = dirty || controls.dataset.connectionUnavailable === 'true';
      if (notice) notice.hidden = !dirty;
      const saveChoice = form.querySelector('[data-save-provider]');
      if(saveChoice){saveChoice.disabled=!dirty;saveChoice.textContent=dirty?'Save and continue':(selected?'Choice saved':'Choose a company above');}
    };
    form.addEventListener('change', update);
    form.querySelectorAll('input[name="provider"]').forEach(input=>input.addEventListener('change',update));
    update();
  });
})();

/* Replies: a small writing toolbar, bold, italic, lists and links (issue #668).
   Words come from the page. The server keeps only these formats. */
(() => {
  const exec = (command, value) => document.execCommand(command, false, value);
  const commands = { bold: 'bold', italic: 'italic', bullets: 'insertUnorderedList', numbers: 'insertOrderedList' };

  document.querySelectorAll('[data-reply-format]').forEach((editor) => {
    const form = editor.closest('form');
    const plain = form?.querySelector('textarea[name="message"]');
    const box = editor.querySelector('.reply-format-box');
    const html = editor.querySelector('input[name="message_html"]');
    if (!form || !plain || !box || !html) return;
    const words = editor.dataset;
    const named = plain.closest('label') || (plain.id ? form.querySelector(`label[for="${plain.id}"]`) : null);
    box.setAttribute('aria-label', named?.textContent?.trim() || plain.placeholder);
    box.dataset.placeholder = plain.placeholder || '';
    if (plain.value.trim() !== '') box.innerText = plain.value;
    plain.hidden = true;
    plain.setAttribute('data-reply-format-plain', '');
    plain.required = false;
    editor.hidden = false;
    const label = plain.closest('label');
    if (label) label.addEventListener('click', (event) => { if (event.target === label) box.focus(); });

    // The row of buttons stays closed until "Aa" beside Send opens it, like Apple Mail.
    // The keyboard shortcuts work whether it is open or closed.
    const bar = editor.querySelector('.reply-format-bar');
    const toggle = form.querySelector('[data-reply-format-toggle]');
    if (bar && toggle) {
      toggle.hidden = false;
      toggle.addEventListener('mousedown', (event) => event.preventDefault());
      toggle.addEventListener('click', () => {
        const open = bar.hidden;
        bar.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        editor.classList.toggle('is-formatting', open);
      });
    } else if (bar) {
      bar.hidden = false;
    }

    let saved = null;
    const remember = () => {
      const selection = window.getSelection();
      if (selection && selection.rangeCount && box.contains(selection.anchorNode)) saved = selection.getRangeAt(0).cloneRange();
    };
    const restore = () => {
      box.focus();
      if (!saved) return;
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(saved);
    };
    const isEmpty = () => box.innerText.replace(/ /g, ' ').trim() === '';
    const sync = () => {
      box.classList.toggle('is-empty', isEmpty());
      editor.querySelectorAll('[data-format]').forEach((button) => {
        const command = commands[button.dataset.format];
        let on = false;
        try { on = !!command && document.queryCommandState(command); } catch (error) { on = false; }
        button.setAttribute('aria-pressed', on && box.contains(window.getSelection()?.anchorNode) ? 'true' : 'false');
      });
    };

    // A message in Studio's own popup. On a page without it, a visible line
    // under the box instead, never silence and never the browser's box.
    const say = (text) => {
      if (!text) return;
      if (typeof window.museumNotice === 'function') { window.museumNotice(text, []); return; }
      let note = editor.querySelector('[data-reply-format-note]');
      if (!note) {
        note = document.createElement('p');
        note.className = 'field-note';
        note.setAttribute('role', 'status');
        note.dataset.replyFormatNote = '';
        editor.appendChild(note);
      }
      note.textContent = text;
    };

    // The link address is asked in Studio's own popup, never the browser's prompt box.
    const addLink = async () => {
      restore();
      if (typeof window.museumInput !== 'function') { say(words.linkUnavailable); return; }
      const typed = await window.museumInput({
        title: words.linkTitle || '',
        lines: [words.linkPrompt || ''],
        label: words.linkLabel || '',
        value: 'https://',
        action: words.linkAction || '',
      });
      if (typed === null) { restore(); return; }
      let address = typed.trim();
      if (address === '' || address === 'https://') { restore(); return; }
      if (/^[^\s@/:]+@[^\s@/]+\.[^\s@/]+$/.test(address)) address = `mailto:${address}`;
      else if (!/^[a-z][a-z0-9+.-]*:/i.test(address)) address = `https://${address}`;
      if (!/^https:\/\/[^\s/]+\.[^\s]+$/i.test(address) && !/^mailto:[^\s@]+@[^\s@]+$/i.test(address)) {
        say(words.linkInvalid);
        return;
      }
      restore();
      const selection = window.getSelection();
      if (selection && selection.rangeCount && !selection.isCollapsed) {
        exec('createLink', address);
      } else if (selection && selection.rangeCount) {
        const range = selection.getRangeAt(0);
        const link = document.createElement('a');
        link.href = address;
        link.textContent = address.replace(/^mailto:/i, '');
        range.insertNode(link);
        range.setStartAfter(link);
        range.collapse(true);
        selection.removeAllRanges();
        selection.addRange(range);
      }
      remember();
      sync();
    };
    const apply = (format) => {
      if (format === 'link') { addLink(); return; }
      restore(); exec(commands[format]);
      remember();
      sync();
    };

    editor.querySelectorAll('[data-format]').forEach((button) => {
      // Keep the writer's selection when a button is pressed.
      button.addEventListener('mousedown', (event) => event.preventDefault());
      button.addEventListener('click', () => apply(button.dataset.format));
    });
    box.addEventListener('focus', () => { try { exec('defaultParagraphSeparator', 'div'); } catch (error) { /* older browsers */ } });
    box.addEventListener('keydown', (event) => {
      if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
      const key = event.key.toLowerCase();
      const format = key === 'b' ? 'bold' : key === 'i' ? 'italic' : key === 'k' ? 'link' : '';
      if (!format) return;
      event.preventDefault();
      remember();
      apply(format);
    });
    // Pasted text arrives as plain words, never as someone else's page code.
    box.addEventListener('paste', (event) => {
      const text = event.clipboardData?.getData('text/plain');
      if (typeof text !== 'string') return;
      event.preventDefault();
      exec('insertText', text);
    });
    box.addEventListener('drop', (event) => event.preventDefault());
    ['keyup', 'mouseup', 'input', 'focus'].forEach((name) => box.addEventListener(name, () => { remember(); sync(); }));
    document.addEventListener('selectionchange', () => { if (document.activeElement === box) { remember(); sync(); } });

    form.addEventListener('submit', (event) => {
      if (isEmpty()) {
        event.preventDefault();
        box.focus();
        say(words.empty);
        return;
      }
      html.value = box.innerHTML;
      plain.value = box.innerText;
    });
    sync();
  });
})();

/* Replies: photos, up to 4 (owner decision, 16 October 2026). The photo button
   beside Aa opens two choices: this work's photos, one tap each, and a file
   picker (on a phone the camera can be used). Chosen photos show as thumbnails
   above Send, each with a quiet ×. Big photos are made smaller here first so the
   upload stays quick; the server resizes every photo again. Words come from the page. */
(() => {
  const SHRINK_LONG_SIDE = 2400;
  const SHRINK_ABOVE_BYTES = 1024 * 1024;

  // A big phone photo, upright, as a JPG no larger than 2400 px. The original when the browser cannot read it.
  const shrink = async (file) => {
    if (typeof createImageBitmap !== 'function') return file;
    try {
      const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
      const long = Math.max(bitmap.width, bitmap.height);
      if (long <= SHRINK_LONG_SIDE && file.size <= SHRINK_ABOVE_BYTES) { bitmap.close?.(); return file; }
      const scale = Math.min(1, SHRINK_LONG_SIDE / long);
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(bitmap.width * scale));
      canvas.height = Math.max(1, Math.round(bitmap.height * scale));
      const context = canvas.getContext('2d');
      context.fillStyle = '#fff';
      context.fillRect(0, 0, canvas.width, canvas.height);
      context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      bitmap.close?.();
      const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));
      if (!blob) return file;
      return new File([blob], `${(file.name || 'photo').replace(/\.[^.]+$/, '')}.jpg`, { type: 'image/jpeg' });
    } catch (error) {
      return file;
    }
  };

  document.querySelectorAll('[data-reply-photos]').forEach((picker) => {
    const form = picker.closest('form');
    const toggle = form?.querySelector('[data-reply-photos-toggle]');
    const menu = picker.querySelector('[data-reply-photos-menu]');
    const input = picker.querySelector('[data-reply-photos-input]');
    const files = picker.querySelector('[data-reply-photos-files]');
    const list = picker.querySelector('[data-reply-photos-chosen]');
    const error = picker.querySelector('[data-reply-photos-error]');
    if (!form || !toggle || !menu || !input || !files || !list || !error || typeof DataTransfer === 'undefined') return;
    const words = picker.dataset;
    const max = Number(words.max) || 4;
    const maxBytes = Number(words.maxBytes) || 25 * 1024 * 1024;
    // What this server accepts: one photo, and the whole reply together.
    const uploadBytes = Number(words.uploadBytes) || maxBytes;
    const postBytes = Number(words.postBytes) || 0;
    picker.hidden = false;
    toggle.hidden = false;

    let chosen = []; // { work: id, src } or { file, src }
    const say = (text) => { error.textContent = text || ''; error.hidden = !text; };
    const setOpen = (open) => {
      menu.hidden = !open;
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    const render = () => {
      list.replaceChildren(...chosen.map((photo, index) => {
        const item = document.createElement('li');
        const image = document.createElement('img');
        image.src = photo.src;
        image.alt = '';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'reply-photos-remove';
        remove.setAttribute('aria-label', words.remove || '');
        remove.textContent = '×';
        remove.addEventListener('click', () => {
          const [gone] = chosen.splice(index, 1);
          if (gone?.file) URL.revokeObjectURL(gone.src);
          say('');
          render();
        });
        item.append(image, remove);
        return item;
      }));
      picker.querySelectorAll('input[name="reply_work_photos[]"]').forEach((old) => old.remove());
      chosen.filter((photo) => photo.work).forEach((photo) => {
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'reply_work_photos[]';
        hidden.value = photo.work;
        picker.append(hidden);
      });
      const transfer = new DataTransfer();
      chosen.filter((photo) => photo.file).forEach((photo) => transfer.items.add(photo.file));
      files.files = transfer.files;
      picker.querySelectorAll('[data-work-photo]').forEach((button) => {
        button.setAttribute('aria-pressed', chosen.some((photo) => photo.work === button.dataset.workPhoto) ? 'true' : 'false');
      });
    };

    toggle.addEventListener('mousedown', (event) => event.preventDefault());
    toggle.addEventListener('click', () => setOpen(menu.hidden));
    document.addEventListener('click', (event) => {
      if (!menu.hidden && !menu.contains(event.target) && !toggle.contains(event.target)) setOpen(false);
    });
    menu.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') { setOpen(false); toggle.focus(); }
    });

    picker.querySelectorAll('[data-work-photo]').forEach((button) => {
      button.addEventListener('click', () => {
        const id = button.dataset.workPhoto;
        const at = chosen.findIndex((photo) => photo.work === id);
        if (at >= 0) chosen.splice(at, 1);
        else if (chosen.length >= max) { say(words.tooMany); return; }
        else chosen.push({ work: id, src: button.querySelector('img')?.src || '' });
        say('');
        render();
      });
    });

    input.addEventListener('change', async () => {
      const picked = Array.from(input.files || []);
      input.value = '';
      say('');
      for (const file of picked) {
        if (chosen.length >= max) { say(words.tooMany); break; }
        if (file.size > maxBytes) { say(words.tooLarge); continue; }
        if (!/^image\//.test(file.type) && !/\.(heic|heif)$/i.test(file.name || '')) { say(words.unsupported); continue; }
        const ready = await shrink(file);
        if (ready.size > uploadBytes) { say(words.tooLargeUpload); continue; }
        chosen.push({ file: ready, src: URL.createObjectURL(ready) });
      }
      render();
      setOpen(false);
    });

    // The choices close when the reply is sent. Photos too large together stop it with one plain line.
    form.addEventListener('submit', (event) => {
      setOpen(false);
      const total = chosen.reduce((sum, photo) => sum + (photo.file ? photo.file.size : 0), 0);
      if (postBytes > 0 && total > postBytes * 0.9) { event.preventDefault(); say(words.tooLargeTogether); }
    });
  });
})();

/* The commission journal (issue #693): a quiet counter near the 1,000-character
   limit, and Publish pressed once. The server keeps one update per form either
   way; this only stops a second press from waiting on the first. Words come from the page. */
(() => {
  document.querySelectorAll('[data-journal-form]').forEach((form) => {
    const box = form.querySelector('[data-journal-words]');
    const count = form.querySelector('[data-journal-count]');
    const publish = form.querySelector('[data-journal-publish]');
    if (box && count) {
      const max = Number(count.dataset.max) || 1000;
      const near = Number(count.dataset.near) || max - 200;
      const show = () => {
        const used = box.value.replace(/\r\n/g, '\n').length;
        const left = Math.max(0, max - used);
        count.hidden = used < near;
        count.textContent = left === 1 ? (count.dataset.leftOne || '') : (count.dataset.left || '').replace('{count}', left.toLocaleString());
        count.classList.toggle('is-at-limit', left === 0);
      };
      box.addEventListener('input', show);
      show();
    }
    form.addEventListener('submit', (event) => {
      if (event.defaultPrevented || !publish) return;
      if (publish.dataset.sent) { event.preventDefault(); return; }
      publish.dataset.sent = '1';
      publish.setAttribute('aria-disabled', 'true');
    });
  });
})();
