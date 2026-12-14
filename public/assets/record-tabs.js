(() => {
  const groups = [
    ['.record-tabs', 'Artwork sections'],
    ['.lb-tabs', 'Lookbook sections'],
    ['.people-tabs', 'People sections'],
    ['.sup-tabs', 'Support sections'],
    ['.drawer-tabs', 'Settings sections'],
    ['.settings-tabs', 'Settings sections'],
  ];

  const decorateTabs = (list) => {
    const fallback = groups.find(([selector]) => list.matches(selector))?.[1] || 'Sections';
    list.setAttribute('role', 'tablist');
    if (!list.getAttribute('aria-label')) list.setAttribute('aria-label', fallback);

    const tabs = Array.from(list.querySelectorAll('a'));
    tabs.forEach((tab) => {
      const active = tab.classList.contains('is-active');
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-selected', active ? 'true' : 'false');
      if (active) tab.setAttribute('aria-current', 'page');
      else tab.removeAttribute('aria-current');
    });

    const active = tabs.find((tab) => tab.classList.contains('is-active'));
    if (active && typeof active.scrollIntoView === 'function') {
      requestAnimationFrame(() => {
        const listRect = list.getBoundingClientRect();
        const tabRect = active.getBoundingClientRect();
        if (tabRect.left < listRect.left || tabRect.right > listRect.right) {
          active.scrollIntoView({ block: 'nearest', inline: 'center' });
        }
      });
    }
  };

  groups.forEach(([selector]) => {
    document.querySelectorAll(selector).forEach(decorateTabs);
  });

  // On a phone a tab row stays one row. When it cannot, it becomes an even
  // grid (two by two, never three plus one). Desktop is left alone.
  const phone = window.matchMedia('(max-width: 560px)');
  const tidyRow = (list) => {
    list.classList.remove('is-grid');
    list.style.removeProperty('--tab-cols');
    if (!phone.matches) return;
    const tabs = Array.from(list.children).filter((tab) => tab.matches('a'));
    if (tabs.length < 2) return;
    const top = tabs[0].offsetTop;
    if (!tabs.some((tab) => tab.offsetTop !== top) && list.scrollWidth <= list.clientWidth + 1) return;
    const style = getComputedStyle(list);
    const inner = list.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
    const gap = parseFloat(style.columnGap) || 0;
    const widest = Math.max(...tabs.map((tab) => tab.getBoundingClientRect().width));
    const most = Math.max(1, Math.floor((inner + gap) / (widest + gap)));
    let cols = most;
    for (let n = most; n >= 2; n -= 1) {
      if (tabs.length % n === 0) { cols = n; break; }
    }
    list.style.setProperty('--tab-cols', String(cols));
    list.classList.add('is-grid');
  };
  const tidyAll = () => groups.forEach(([selector]) => document.querySelectorAll(selector).forEach(tidyRow));
  let tidyFrame = 0;
  const tidySoon = () => { cancelAnimationFrame(tidyFrame); tidyFrame = requestAnimationFrame(tidyAll); };
  tidyAll();
  document.fonts?.ready?.then(tidySoon);
  window.addEventListener('resize', tidySoon);

  const artworkTabs = document.querySelector('.record-tabs');
  const content = document.querySelector('.record-tab-content');
  if (!artworkTabs || !content || !artworkTabs.closest('.record-body')) return;

  // Visible words for the question asked before unsaved writing is thrown away.
  // Our own popup, never the browser's (owner, 24 October 2026).
  const words = {
    discardTitle: 'Discard the changes you have not saved on this tab?',
    discardLines: ['What you typed here since the last save will be lost.'],
    discardAction: 'Discard changes',
    keepEditing: 'Keep editing',
    keptTitle: 'You have unsaved changes from earlier.',
    keptLines: ['They were kept on this computer when the page closed. Restore them to keep working, or discard them.'],
    keptRestore: 'Restore them',
    keptDiscard: 'Discard',
  };

  const focusRequestedField = () => {
    const plain = location.hash.length > 1 && !location.hash.startsWith('#record-field-') ? document.getElementById(location.hash.slice(1)) : null;
    if (plain) { plain.scrollIntoView({block: 'start'}); return; }
    const key = location.hash.replace('#record-field-', '');
    if (!location.hash.startsWith('#record-field-')) return;
    const field = content.querySelector(`[name="${CSS.escape(key)}"], [name="${CSS.escape(key)}[]"]`);
    const visible = field?.type === 'hidden' ? field.closest('[data-token-field]')?.querySelector('[data-token-input]') : field;
    visible?.scrollIntoView({block: 'center'}); visible?.focus({preventScroll: true});
  };
  requestAnimationFrame(focusRequestedField);
  const cache = new Map();
  let request = null;
  let dirty = false;
  let dirtyForm = null;

  // Unsaved typing on the open tab is kept on this computer until it is saved
  // or discarded, so closing the browser tab never loses it silently. There is
  // no "Leave site?" box any more (owner, 24 October 2026: no browser pop-ups).
  // Kept per studio, signed-in person, artwork and tab, for at most a week.
  // Only the Facts, Words and Selling & shipping forms are kept, and only the
  // fields that differ from what was saved. Never kept: the History tab's
  // private notes, the note to yourself, Price (prices, where the work is,
  // availability), the AI writing forms, and any buyer, collector or other
  // personal field. app-core.js removes week-old copies on every page and all
  // of them on Sign out and on the sign-in page.
  const keepDays = 7;
  const keptSections = ['facts', 'words', 'selling'];
  const privateField = /note|warning|where_|price|cost|availability|buyer|collector|contact|customer|client|owner|person|people|recipient|email|phone|address|private/i;
  const keepScope = (document.querySelector('.record-editor')?.dataset.keepScope || '').replace(/[^0-9-]/g, '');
  const originals = new WeakMap();
  let keepTimer = 0;
  const keepKey = () => {
    const here = new URL(window.location.href);
    const tab = tabKeyFromUrl(here.href);
    if (!/^[1-9][0-9]*-[1-9][0-9]*$/.test(keepScope) || !keptSections.includes(tab)) return '';
    return ['studio-unsent', keepScope, 'artwork', here.searchParams.get('id') || 'new', tab].join('|');
  };
  const sectionOf = (form) => form?.querySelector('input[name="record_section"]')?.value || '';
  const keptForm = (form) => !!form && keptSections.includes(sectionOf(form)) && !form.matches('[data-artwork-ai-form]');
  const checkable = (field) => field.type === 'checkbox' || field.type === 'radio';
  const keptFields = (form) => Array.from(form.elements).filter((field) => field.name && !field.disabled && !privateField.test(field.name)
    && (field.matches('textarea, select, input[type="hidden"][data-token-value]')
      || (field.matches('input') && !['hidden', 'file', 'password', 'submit', 'button', 'image', 'reset', 'email', 'tel'].includes(field.type))));
  const valueOf = (field) => (checkable(field) ? field.checked : field.value);
  const remember = (form) => { if (keptForm(form)) keptFields(form).forEach((field) => { if (!originals.has(field)) originals.set(field, valueOf(field)); }); };
  // The nth field with this name in the form, so radios and repeated names stay apart.
  const fieldAt = (form, name, n) => keptFields(form).filter((field) => field.name === name)[n] || null;
  const tabForms = () => Array.from(content.querySelectorAll('.record-tab-form'));
  const forget = (key = keepKey()) => {
    window.clearTimeout(keepTimer);
    if (!key) return;
    try { window.localStorage.removeItem(key); } catch (_) { /* storage switched off */ }
  };
  const keepNow = () => {
    window.clearTimeout(keepTimer);
    const key = keepKey();
    if (!key || !dirty || !keptForm(dirtyForm) || !dirtyForm.isConnected || document.documentElement.dataset.studioSigningOut) return;
    const seen = {};
    const changes = [];
    keptFields(dirtyForm).forEach((field) => {
      const n = seen[field.name] = (seen[field.name] ?? -1) + 1;
      if (!originals.has(field) || valueOf(field) === originals.get(field)) return;
      changes.push({ name: field.name, n, was: originals.get(field), value: valueOf(field) });
    });
    if (!changes.length) { forget(key); return; }
    try {
      window.localStorage.setItem(key, JSON.stringify({ at: Date.now(), section: sectionOf(dirtyForm), changes }));
    } catch (_) { /* storage full or switched off: nothing more to do */ }
  };
  const keepSoon = () => {
    window.clearTimeout(keepTimer);
    keepTimer = window.setTimeout(keepNow, 400);
  };
  const keepUnsentWork = () => keepNow();
  window.addEventListener('beforeunload', keepUnsentWork);
  window.addEventListener('pagehide', keepUnsentWork);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') keepNow(); });

  // A field of words such as Materials: put the kept words back as its small buttons.
  const restoreTokens = (hidden, value) => {
    const box = hidden.closest('[data-token-field]');
    const input = box?.querySelector('[data-token-input]');
    if (!box || !input) { hidden.value = value; return; }
    box.querySelectorAll('[data-token-remove]').forEach((button) => button.remove());
    hidden.value = '';
    String(value).split(',').map((word) => word.trim()).filter(Boolean).forEach((word) => {
      input.value = word;
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    });
    input.value = '';
    hidden.value = value;
  };

  // Typing kept from earlier, on this artwork and tab: offered back in Studio's own popup.
  // Only fields still showing the value they had when the typing was kept are
  // restored, so an old copy never overwrites something saved since.
  const offerKept = async () => {
    const key = keepKey();
    if (!key) return;
    let kept = null;
    try { kept = JSON.parse(window.localStorage.getItem(key) || 'null'); } catch (_) { return; }
    const form = tabForms().find((candidate) => keptForm(candidate) && sectionOf(candidate) === kept?.section);
    const usable = () => (form && Array.isArray(kept?.changes) ? kept.changes.map((change) => ({ change, field: fieldAt(form, change.name, change.n) }))
      .filter(({ change, field }) => field && valueOf(field) === change.was && valueOf(field) !== change.value) : []);
    if (!kept || Date.now() - Number(kept.at || 0) > keepDays * 864e5 || !usable().length) {
      forget(key);
      return;
    }
    if (typeof window.museumConfirm !== 'function') return;
    const restore = await window.museumConfirm({ title: words.keptTitle, lines: words.keptLines, action: words.keptRestore, cancel: words.keptDiscard });
    if (keepKey() !== key || !form.isConnected) return;
    if (!restore) { forget(key); return; }
    usable().forEach(({ change, field }) => {
      if (field.matches('[data-token-value]')) restoreTokens(field, change.value);
      else if (checkable(field)) field.checked = !!change.value;
      else field.value = String(change.value ?? '');
      field.dispatchEvent(new Event(checkable(field) || field.matches('select') ? 'change' : 'input', { bubbles: true }));
    });
    dirty = true;
    dirtyForm = form;
    keepSoon();
  };
  const offerKeptWhenReady = () => {
    // Studio's popup script may load after this one; it is there once the page is ready.
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => window.setTimeout(offerKept, 0), { once: true });
    else window.setTimeout(offerKept, 0);
  };

  const wireDirtyState = (root) => {
    root.querySelectorAll('.record-tab-form').forEach((form) => {
      if (form.dataset.studioDirtyWired) return;
      form.dataset.studioDirtyWired = '1';
      remember(form);
      const mark = (event) => {
        if (event.target?.matches?.('input[type="file"]')) return;
        dirty = true;
        dirtyForm = form;
        keepSoon();
      };
      form.addEventListener('input', mark);
      form.addEventListener('change', mark);
      // Removing a word from a field like Materials changes only a hidden value.
      form.addEventListener('click', (event) => { if (event.target.closest?.('[data-token-remove]')) window.setTimeout(() => mark(event), 0); });
      form.addEventListener('submit', () => { dirty = false; forget(); });
    });
  };

  // The artist chose to lose the unsaved changes: forget the kept copy too.
  const discarded = () => {
    dirty = false;
    forget();
  };

  // Asks in Studio's own popup. Resolves true when the artist agrees to lose the unsaved changes.
  const mayDiscard = async () => {
    if (!dirty) return true;
    if (typeof window.museumConfirm !== 'function') return false;
    return window.museumConfirm({ title: words.discardTitle, lines: words.discardLines, action: words.discardAction, cancel: words.keepEditing });
  };

  const tabKeyFromUrl = (value) => {
    try {
      return new URL(value, window.location.href).searchParams.get('tab') || 'facts';
    } catch (_) {
      return 'facts';
    }
  };

  const syncActiveTab = (url) => {
    const wanted = tabKeyFromUrl(url);
    // A step pointing at the tab already open says Show me and only scrolls there.
    document.querySelectorAll('a[data-record-step-link][data-step-tab]').forEach((link) => {
      link.textContent = link.dataset.stepTab === wanted ? link.dataset.hereLabel : link.dataset.otherLabel;
    });
    artworkTabs.querySelectorAll('a').forEach((tab) => {
      const active = tabKeyFromUrl(tab.href) === wanted;
      tab.classList.toggle('is-active', active);
      tab.setAttribute('aria-selected', active ? 'true' : 'false');
      if (active) tab.setAttribute('aria-current', 'page');
      else tab.removeAttribute('aria-current');
    });

    // The publish/visibility controls live outside the changing panel. Keep
    // their return target in step with the tab the artist is actually viewing.
    document.querySelectorAll('.record-editor input[name="return_tab"]').forEach((input) => {
      if (!input.closest('.record-tab-content')) input.value = wanted;
    });
  };

  const wireDynamicContent = (root) => {
    // Token-entry fields used by record sections loaded after the first page.
    root.querySelectorAll('[data-token-field]').forEach((field) => {
      if (field.dataset.studioTabWired) return;
      field.dataset.studioTabWired = '1';
      const list = field.querySelector('.record-token-list');
      const hidden = field.querySelector('[data-token-value]');
      const input = field.querySelector('[data-token-input]');
      if (!list || !hidden || !input) return;
      const tokens = () => Array.from(list.querySelectorAll('[data-token-remove]'))
        .map((button) => button.firstChild?.textContent?.trim() || '').filter(Boolean);
      const sync = () => { hidden.value = tokens().join(', '); };
      list.querySelectorAll('[data-token-remove]').forEach((button) => {
        button.addEventListener('click', () => { button.remove(); sync(); });
      });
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
        button.addEventListener('click', () => { button.remove(); sync(); });
        list.append(button);
        input.value = '';
        sync();
      });
    });

    root.querySelectorAll('[data-counted-field]').forEach((field) => {
      if (field.dataset.studioTabCountWired) return;
      field.dataset.studioTabCountWired = '1';
      const count = root.querySelector(`[data-character-count="${field.name}"]`)
        || document.querySelector(`[data-character-count="${field.name}"]`);
      if (!count) return;
      const update = () => { count.textContent = String(field.value.length); };
      field.addEventListener('input', update);
      update();
    });

    // Image upload validation and auto-submit. This mirrors the existing
    // Studio behaviour because app-core.js only wires nodes present at first load.
    root.querySelectorAll('[data-record-images-form]').forEach((form) => {
      if (form.dataset.studioTabImageWired) return;
      form.dataset.studioTabImageWired = '1';
      const inputs = Array.from(form.querySelectorAll('[data-image-input]'));
      const imageError = form.querySelector('[data-image-error]');
      const maxBytes = 10 * 1024 * 1024;
      const totalMaxBytes = 28 * 1024 * 1024;
      const allowed = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];
      const filesFor = (input) => Array.from(input.files || []);
      const validate = () => {
        const files = inputs.flatMap(filesFor);
        let message = '';
        if (files.length > 6) message = 'Choose no more than 6 images in total.';
        if (!message && files.reduce((sum, file) => sum + file.size, 0) > totalMaxBytes) message = 'The selected images must total 28 MB or less.';
        const oversized = files.find((file) => file.size > maxBytes);
        if (!message && oversized) message = `${oversized.name} is larger than 10 MB.`;
        const unsupported = files.find((file) => !allowed.includes((file.name.split('.').pop() || '').toLowerCase()));
        if (!message && unsupported) message = `${unsupported.name} is not a supported image file.`;
        if (imageError) imageError.textContent = message;
        return message === '';
      };
      inputs.forEach((input) => {
        const zone = input.closest('.record-image-drop');
        const chosen = zone?.querySelector('[data-image-chosen]');
        input.addEventListener('change', () => {
          const files = filesFor(input);
          if (chosen) chosen.textContent = files.length === 1 ? files[0].name : (files.length ? `${files.length} images selected` : '');
          if (!validate() || !files.length) return;
          form.requestSubmit ? form.requestSubmit() : form.submit();
        });
        if (!zone) return;
        const stop = (event) => { event.preventDefault(); event.stopPropagation(); };
        ['dragenter', 'dragover'].forEach((name) => zone.addEventListener(name, (event) => { stop(event); zone.classList.add('is-dropping'); }));
        ['dragleave', 'dragend'].forEach((name) => zone.addEventListener(name, (event) => { stop(event); zone.classList.remove('is-dropping'); }));
        zone.addEventListener('drop', (event) => {
          stop(event);
          zone.classList.remove('is-dropping');
          const files = Array.from(event.dataTransfer?.files || []);
          if (!files.length || input.disabled) return;
          const carrier = new DataTransfer();
          files.forEach((file) => carrier.items.add(file));
          input.files = carrier.files;
          input.dispatchEvent(new Event('change', { bubbles: true }));
        });
      });
      form.addEventListener('submit', (event) => {
        if (!validate()) event.preventDefault();
      });
    });

    // Reorder image cards without requiring a second page load.
    root.querySelectorAll('[data-image-sort]').forEach((container) => {
      if (container.dataset.studioTabSortWired) return;
      container.dataset.studioTabSortWired = '1';
      let dragged = null;
      let saveTimer = null;
      const refresh = () => {
        Array.from(container.querySelectorAll('[data-image-card]')).forEach((card, index) => {
          const badge = card.querySelector('[data-image-position]');
          if (badge) badge.textContent = index === 0 ? 'Front image' : `Image ${index + 1}`;
          card.classList.toggle('is-front', index === 0);
        });
        const railForm = document.querySelector('[data-rail-form]');
        const railValue = railForm?.querySelector('[data-rail-value]');
        const order = Array.from(container.querySelectorAll('input[name="image_order[]"]')).map((input) => input.value).join(',');
        if (railForm && railValue && order && railValue.value !== order) {
          railValue.value = order;
          window.clearTimeout(saveTimer);
          saveTimer = window.setTimeout(() => {
            dirty = false;
            railForm.requestSubmit ? railForm.requestSubmit() : railForm.submit();
          }, 450);
        }
      };
      container.querySelectorAll('[data-image-card]').forEach((card) => {
        card.setAttribute('draggable', 'true');
        card.tabIndex = 0;
        card.setAttribute('aria-grabbed', 'false');
        let grabbed = false;
        card.addEventListener('dragstart', (event) => {
          dragged = card;
          card.classList.add('is-dragging');
          if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', '');
          }
        });
        card.addEventListener('dragend', () => { card.classList.remove('is-dragging'); dragged = null; dirty = true; refresh(); });
        card.addEventListener('dragover', (event) => {
          event.preventDefault();
          if (!dragged || dragged === card) return;
          const box = card.getBoundingClientRect();
          const before = event.clientY < box.top + box.height / 2;
          container.insertBefore(dragged, before ? card : card.nextSibling);
        });
        card.addEventListener('drop', (event) => { event.preventDefault(); dirty = true; refresh(); });
        card.addEventListener('keydown', (event) => {
          if (event.key === ' ' || event.key === 'Enter') {
            event.preventDefault();
            grabbed = !grabbed;
            card.setAttribute('aria-grabbed', grabbed ? 'true' : 'false');
            card.classList.toggle('is-keyboard-grabbed', grabbed);
            if (!grabbed) dirty = true;
            return;
          }
          if (event.key === 'Escape' && grabbed) {
            event.preventDefault();
            grabbed = false;
            card.setAttribute('aria-grabbed', 'false');
            card.classList.remove('is-keyboard-grabbed');
            return;
          }
          const back = event.key === 'ArrowUp' || event.key === 'ArrowLeft';
          const forward = event.key === 'ArrowDown' || event.key === 'ArrowRight';
          if (!grabbed || (!back && !forward)) return;
          event.preventDefault();
          const sibling = back ? card.previousElementSibling : card.nextElementSibling;
          if (!sibling?.matches('[data-image-card]')) return;
          if (back) container.insertBefore(card, sibling);
          else container.insertBefore(sibling, card);
          dirty = true;
          refresh();
          card.focus({ preventScroll: true });
        });
      });
      refresh();
    });
  };

  const renderMarkup = (markup, url, push) => {
    const parsed = new DOMParser().parseFromString(markup, 'text/html');
    const next = parsed.querySelector('.record-tab-content');
    if (!next) throw new Error('Artwork tab content was not found.');
    content.innerHTML = next.innerHTML;
    dirty = false;
    wireDynamicContent(content);
    wireDirtyState(content);
    syncActiveTab(url.href);
    content.removeAttribute('aria-busy');
    if (push) history.pushState({ studioArtworkTab: true }, '', url.href);
    shownUrl = window.location.href;
    offerKeptWhenReady();
    if (url.hash) requestAnimationFrame(focusRequestedField);
    document.dispatchEvent(new CustomEvent('studio:record-tab-loaded', { detail: { url: url.href, tab: tabKeyFromUrl(url.href) } }));
  };

  const loadTab = async (href, push = true) => {
    const url = new URL(href, window.location.href);
    if (url.origin !== window.location.origin) {
      location.href = url.href;
      return;
    }

    const current = new URL(window.location.href);
    if (url.pathname !== current.pathname || url.searchParams.get('page') !== current.searchParams.get('page') || url.searchParams.get('id') !== current.searchParams.get('id')) {
      location.href = url.href;
      return;
    }

    const key = url.href;
    content.setAttribute('aria-busy', 'true');
    if (cache.has(key)) {
      try {
        renderMarkup(cache.get(key), url, push);
      } catch (_) {
        location.href = url.href;
      }
      return;
    }

    if (request) request.abort();
    request = new AbortController();
    try {
      const response = await fetch(url.href, {
        credentials: 'same-origin',
        headers: { 'X-Studio-Partial': 'record-tab' },
        signal: request.signal,
      });
      if (!response.ok) throw new Error(`Tab request failed: ${response.status}`);
      const markup = await response.text();
      cache.set(key, markup);
      renderMarkup(markup, url, push);
    } catch (error) {
      if (error?.name === 'AbortError') return;
      location.href = url.href;
    } finally {
      request = null;
      content.removeAttribute('aria-busy');
    }
  };

  let shownUrl = window.location.href;

  // Every move between tabs of this artwork stays in the page, so the browser
  // never asks "Leave site?". Unsaved changes are asked about in our own popup.
  const go = async (href) => {
    const target = new URL(href, window.location.href);
    // A step on the tab already open only scrolls to its place; nothing is lost.
    if (target.hash && tabKeyFromUrl(target.href) === tabKeyFromUrl(window.location.href) && target.searchParams.get('id') === new URL(window.location.href).searchParams.get('id')) {
      history.replaceState(history.state, '', target.href);
      shownUrl = window.location.href;
      focusRequestedField();
      return;
    }
    if (!(await mayDiscard())) return;
    discarded();
    loadTab(target.href, true);
  };

  artworkTabs.addEventListener('click', (event) => {
    const tab = event.target.closest('a');
    if (!tab || !artworkTabs.contains(tab)) return;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (tab.classList.contains('is-active') && !dirty) return;
    go(tab.href);
  });

  // The steps in the "To publish this work" box open their tab in the page too.
  document.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[data-record-step-link]');
    if (!link) return;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    go(link.href);
  });

  // Any other Studio link (the sidebar, All works) while writing is unsaved:
  // ask in our popup first, then go without the browser's own warning.
  document.addEventListener('click', async (event) => {
    if (!dirty || event.defaultPrevented) return;
    const link = event.target.closest?.('a[href]');
    if (!link || link.target === '_blank' || link.hasAttribute('download') || link.closest('.record-tabs')) return;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const target = new URL(link.href, window.location.href);
    if (target.origin !== window.location.origin || (target.pathname === window.location.pathname && target.search === window.location.search && target.hash)) return;
    event.preventDefault();
    if (!(await mayDiscard())) return;
    discarded();
    window.location.href = target.href;
  });

  window.addEventListener('popstate', async () => {
    const wanted = window.location.href;
    if (dirty) {
      history.pushState({ studioArtworkTab: true }, '', shownUrl);
      if (!(await mayDiscard())) return;
      discarded();
      loadTab(wanted, true);
      return;
    }
    loadTab(wanted, false);
  });

  // Publish saves first. Unsaved writing on the open tab is sent with the
  // publish request, so clicking Publish never throws the artist's text away.
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const section = form.querySelector('input[name="record_section"]');
    if (!section || section.value !== 'publish' || !form.querySelector('.record-publish:not(.is-secondary)')) return;
    if (!dirty || !dirtyForm || !dirtyForm.isConnected) return;
    event.preventDefault();
    let flag = dirtyForm.querySelector('input[name="then_publish"]');
    if (!flag) {
      flag = document.createElement('input');
      flag.type = 'hidden';
      flag.name = 'then_publish';
      dirtyForm.appendChild(flag);
    }
    flag.value = '1';
    dirty = false;
    if (typeof dirtyForm.requestSubmit === 'function') dirtyForm.requestSubmit();
    else dirtyForm.submit();
  }, true);

  // The empty front image and the + under it open the photo picker directly.
  // Choosing photos uploads them at once, so the artist never has to find the Images tab.
  document.addEventListener('change', (event) => {
    const input = event.target;
    if (!input?.matches?.('[data-quick-image-input]') || !input.files?.length) return;
    const trigger = document.querySelector('.record-hero--empty strong');
    if (trigger) trigger.textContent = 'Uploading…';
    input.form.submit();
  });
  document.addEventListener('keydown', (event) => {
    const trigger = event.target?.closest?.('[data-quick-image-trigger]');
    if (!trigger || (event.key !== 'Enter' && event.key !== ' ')) return;
    event.preventDefault();
    document.getElementById('record-quick-image')?.click();
  });

  // Discarding the AI draft is a real form, sent after our own popup. Sending it
  // must not also trip the browser's leaving warning.
  document.addEventListener('submit', (event) => {
    if (!event.defaultPrevented && event.target?.matches?.('.artwork-ai-discard')) discarded();
  });

  wireDirtyState(content);
  offerKeptWhenReady();
  content.addEventListener('dragend', (event) => {
    if (event.target?.closest?.('[data-image-card]')) dirty = true;
  });
  content.addEventListener('keydown', (event) => {
    const card = event.target?.closest?.('[data-image-card]');
    if (!card) return;
    if ((card.getAttribute('aria-grabbed') === 'true' && event.key.startsWith('Arrow'))
      || ((event.metaKey || event.ctrlKey || event.altKey) && event.key.startsWith('Arrow'))) dirty = true;
  });
})();
