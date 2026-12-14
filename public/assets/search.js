(() => {
  const greeting = document.querySelector('[data-local-greeting]');
  if (greeting) {
    const hour = Number(new Intl.DateTimeFormat('en-US', {hour: 'numeric', hourCycle: 'h23', timeZone: greeting.dataset.timeZone || 'UTC'}).format(new Date()));
    greeting.textContent = `${hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'}, ${greeting.dataset.displayName}`;
  }

  const workspace = document.querySelector('.app-page .workspace');
  if (!workspace) return;

  let topbar = workspace.querySelector(':scope > .topbar');
  let topbarInstalled = false;

  const searchButton = document.createElement('button');
  searchButton.type = 'button';
  searchButton.className = 'global-search-button';
  searchButton.setAttribute('aria-haspopup', 'dialog');
  searchButton.setAttribute('aria-controls', 'studio-universal-search');
  searchButton.setAttribute('aria-expanded', 'false');
  searchButton.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-4-4"></path></svg><span>Search</span>';

  const installTopbar = () => {
    if (topbarInstalled) return true;

    if (!topbar) return false;

    let actions = topbar.querySelector('.global-topbar-actions');
    if (!actions) return false;
    const divider = actions.querySelector('.global-header-divider');
    actions.insertBefore(searchButton, divider);
    topbarInstalled = true;
    document.dispatchEvent(new Event('studio:topbar-ready'));
    return true;
  };

  installTopbar();

  const backdrop = document.createElement('div');
  backdrop.className = 'global-search-backdrop';
  backdrop.hidden = true;
  backdrop.innerHTML = `
    <section class="global-search-dialog" id="studio-universal-search" role="dialog" aria-modal="true" aria-labelledby="global-search-title">
      <div class="global-search-querybar">
        <svg class="global-search-query-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-4-4"></path></svg>
        <label class="sr-only" for="global-search-input" id="global-search-title">Search Museum.Studio</label>
        <input id="global-search-input" class="global-search-input" type="search" autocomplete="off" spellcheck="false" placeholder="Search Museum.Studio..." aria-describedby="global-search-status">
        <button type="button" class="global-search-clear" hidden>Clear</button>
        <span class="global-search-esc" aria-hidden="true">Esc</span>
        <button type="button" class="global-search-close" aria-label="Close search"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"></path></svg></button>
      </div>
      <nav class="global-search-scopes" aria-label="Search areas"></nav>
      <div class="global-search-status sr-only" id="global-search-status" aria-live="polite"></div>
      <div class="global-search-results" tabindex="-1">
        <div class="global-search-start">
          <strong>Find anything in your studio.</strong>
          <p>Works, people, sales, paperwork, every part of Museum.Studio and the Help guides. Try a title, a name, or a word such as “commission”.</p>
        </div>
      </div>
      <footer class="global-search-footer">
        <span>Search tips</span>
        <span>Use normal language. Exact titles, names and reference numbers are favored.</span>
      </footer>
    </section>`;
  document.body.append(backdrop);

  const dialog = backdrop.querySelector('.global-search-dialog');
  const input = backdrop.querySelector('.global-search-input');
  const closeButton = backdrop.querySelector('.global-search-close');
  const scopes = backdrop.querySelector('.global-search-scopes');
  const results = backdrop.querySelector('.global-search-results');
  const status = backdrop.querySelector('.global-search-status');

  let scope = 'everything';
  let debounceTimer = 0;
  let controller = null;
  let lastData = null;
  let shellLoaded = false;
  let selectedIndex = -1;
  let opener = null;

  const route = new URLSearchParams(window.location.search);
  const context = route.get('page') === 'artwork' && Number(route.get('id')) > 0
    ? { type: 'artwork', id: Number(route.get('id')) }
    : null;

  const focusable = () => Array.from(dialog.querySelectorAll('button:not([disabled]), input:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'))
    .filter((node) => !node.hidden && node.getClientRects().length > 0);

  const announce = (message) => { status.textContent = message; };

  const open = () => {
    if (!backdrop.hidden) return;
    opener = document.activeElement instanceof HTMLElement ? document.activeElement : searchButton;
    backdrop.hidden = false;
    document.body.classList.add('global-search-open');
    searchButton.setAttribute('aria-expanded', 'true');
    window.setTimeout(() => input.focus(), 0);
    if (!shellLoaded) loadSearchShell();
  };

  const close = () => {
    if (backdrop.hidden) return;
    backdrop.hidden = true;
    document.body.classList.remove('global-search-open');
    searchButton.setAttribute('aria-expanded', 'false');
    controller?.abort();
    if (opener && typeof opener.focus === 'function') opener.focus();
  };

  const escapeText = (value) => String(value ?? '');

  const resultLink = (item, best = false) => {
    const link = document.createElement('a');
    link.className = 'global-search-result' + (best ? ' is-best' : '');
    link.href = item.url;
    if (item.external) {
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
    }
    link.dataset.searchResult = '';
    link.dataset.resultId = item.id;
    if (item.action === 'sign-out') {
      // Signing out is a form post. Use the page's own Sign out form.
      link.addEventListener('click', (event) => {
        const form = document.querySelector('form[action*="page=logout"]');
        if (!form) return;
        event.preventDefault();
        form.submit();
      });
    }

    if (item.image) {
      const image = document.createElement('img');
      image.className = 'global-search-thumb';
      image.src = item.image;
      image.alt = '';
      image.loading = 'lazy';
      link.append(image);
    } else {
      const mark = document.createElement('span');
      mark.className = 'global-search-result-mark';
      mark.setAttribute('aria-hidden', 'true');
      mark.textContent = item.type ? item.type.slice(0, 1).toUpperCase() : '#';
      link.append(mark);
    }

    const copy = document.createElement('span');
    copy.className = 'global-search-result-copy';
    const title = document.createElement('strong');
    title.textContent = escapeText(item.title);
    const subtitle = document.createElement('span');
    subtitle.className = 'global-search-result-subtitle';
    subtitle.textContent = escapeText(item.subtitle || item.type || '');
    copy.append(title, subtitle);

    if (Array.isArray(item.meta) && item.meta.length) {
      const meta = document.createElement('span');
      meta.className = 'global-search-result-meta';
      meta.textContent = item.meta.filter(Boolean).join(', ');
      copy.append(meta);
    }

    const arrow = document.createElement('span');
    arrow.className = 'global-search-result-arrow';
    arrow.setAttribute('aria-hidden', 'true');
    arrow.textContent = '›';
    link.append(copy, arrow);
    return link;
  };

  const groupBlock = (key, label, items, bestId) => {
    const group = document.createElement('section');
    group.className = 'global-search-group';
    group.dataset.searchGroup = key;
    const heading = document.createElement('div');
    heading.className = 'global-search-group-heading';
    const title = document.createElement('strong');
    title.textContent = label.toUpperCase();
    const count = document.createElement('span');
    count.textContent = String(items.length);
    heading.append(title, count);
    group.append(heading);
    items.filter((item) => item.id !== bestId).forEach((item) => group.append(resultLink(item)));
    return group;
  };

  const interpretation = (data) => {
    const entries = Object.entries(data.interpretation || {});
    if (!entries.length) return null;
    const box = document.createElement('aside');
    box.className = 'global-search-interpretation';
    const label = document.createElement('strong');
    label.textContent = 'I understood';
    const line = document.createElement('p');
    line.textContent = entries.map(([key, value]) => `${key.replaceAll('_', ' ')} = ${value}`).join(', ');
    box.append(label, line);
    return box;
  };

  const updateSelection = (next) => {
    const links = Array.from(results.querySelectorAll('[data-search-result]'));
    links.forEach((link) => link.classList.remove('is-selected'));
    if (!links.length) {
      selectedIndex = -1;
      return;
    }
    selectedIndex = Math.max(0, Math.min(next, links.length - 1));
    const link = links[selectedIndex];
    link.classList.add('is-selected');
    link.scrollIntoView({ block: 'nearest' });
  };

  const renderScopes = (data) => {
    scopes.replaceChildren();
    const domains = Array.isArray(data.domains) ? data.domains : [];
    const total = Object.values(data.counts || {}).reduce((sum, value) => sum + (parseInt(String(value), 10) || 0), 0);
    // Go to and Help come straight after Everything, so they are never the
    // last tab on a second row (2026-09-25).
    const tabOrder = ['places', 'help'];
    const ordered = [...domains].sort((a, b) => {
      const ai = tabOrder.indexOf(a.key); const bi = tabOrder.indexOf(b.key);
      return (ai < 0 ? 99 : ai) - (bi < 0 ? 99 : bi);
    });
    const choices = [{ key: 'everything', label: 'Everything', count: total }, ...ordered.map((domain) => ({
      ...domain,
      count: data.counts?.[domain.key] ?? '0',
    }))];
    const hasQuery = String(data.query || '').trim() !== '';
    // Before anything is typed there is nothing to filter, so no tab row.
    dialog.classList.toggle('has-query', hasQuery);
    choices.filter((choice) => !hasQuery || choice.key === 'everything' || choice.key === scope || (parseInt(String(choice.count), 10) || 0) > 0).forEach((choice) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'global-search-scope' + (scope === choice.key ? ' is-active' : '');
      button.dataset.scope = choice.key;
      button.setAttribute('aria-pressed', scope === choice.key ? 'true' : 'false');
      const text = document.createElement('span');
      text.textContent = choice.label;
      const count = document.createElement('small');
      count.textContent = String(choice.count);
      button.append(text, count);
      button.addEventListener('click', () => {
        scope = choice.key;
        runSearch(input.value.trim(), true);
      });
      scopes.append(button);
    });
  };

  const render = (data) => {
    lastData = data;
    selectedIndex = -1;
    renderScopes(data);
    results.replaceChildren();

    const query = (data.query || '').trim();
    if (!query) {
      const start = document.createElement('div');
      start.className = 'global-search-start';
      start.innerHTML = '<strong>Find anything in your studio.</strong><p>Works, people, sales, paperwork, every part of Museum.Studio and the Help guides. Try a title, a name, or a word such as “commission”.</p>';
      results.append(start);
      announce('Search is ready.');
      return;
    }

    const groupEntries = Object.entries(data.groups || {}).filter(([, items]) => Array.isArray(items) && items.length);
    if (!groupEntries.length) {
      const empty = document.createElement('div');
      empty.className = 'global-search-empty';
      empty.innerHTML = '<strong>No strong match found.</strong><p>Try fewer words, remove a filter, or choose a search area above.</p>';
      results.append(empty);
      const understood = interpretation(data);
      if (understood) results.append(understood);
      announce('No results found.');
      return;
    }

    if (!data.strong_match) {
      const weak = document.createElement('div');
      weak.className = 'global-search-weak';
      weak.innerHTML = '<strong>No strong match found.</strong><span>These real records matched part of your search.</span>';
      results.append(weak);
    } else if (data.ambiguous) {
      const ambiguous = document.createElement('div');
      ambiguous.className = 'global-search-weak';
      ambiguous.innerHTML = '<strong>More than one result fits.</strong><span>Choose the record you meant.</span>';
      results.append(ambiguous);
    }

    const best = data.best_match || null;
    if (best) {
      const bestSection = document.createElement('section');
      bestSection.className = 'global-search-best';
      const label = document.createElement('strong');
      label.className = 'global-search-section-label';
      label.textContent = 'BEST MATCH';
      bestSection.append(label, resultLink(best, true));
      results.append(bestSection);
    }

    const columns = document.createElement('div');
    columns.className = 'global-search-columns';
    const primary = document.createElement('div');
    primary.className = 'global-search-primary-groups';
    const secondary = document.createElement('div');
    secondary.className = 'global-search-secondary-groups';
    columns.append(primary, secondary);

    const labels = Object.fromEntries((data.domains || []).map((domain) => [domain.key, domain.label]));
    const bestId = best?.id || '';
    // One calm column: Go to first, then Help, then the studio's own records.
    const groupOrder = ['places', 'help'];
    groupEntries.sort(([a], [b]) => {
      const ai = groupOrder.indexOf(a); const bi = groupOrder.indexOf(b);
      return (ai < 0 ? 99 : ai) - (bi < 0 ? 99 : bi);
    });
    groupEntries.forEach(([key, items]) => {
      const remaining = items.filter((item) => item.id !== bestId);
      if (!remaining.length) return;
      primary.append(groupBlock(key, labels[key] || key, items, bestId));
    });
    if (primary.childElementCount || secondary.childElementCount) results.append(columns);

    const understood = interpretation(data);
    if (understood) results.append(understood);
    const count = Array.from(results.querySelectorAll('[data-search-result]')).length;
    announce(`${count} search result${count === 1 ? '' : 's'} shown.`);
  };

  const loadSearchShell = async () => {
    try {
      const response = await fetch('search.php?q=&scope=everything', {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Search could not start.');
      shellLoaded = true;
      lastData = data;
      installTopbar();
      if (input.value.trim() === '') render(data);
    } catch (error) {
      announce(error.message || 'Search could not start.');
    }
  };

  const setBusy = (busy) => {
    dialog.classList.toggle('is-loading', busy);
    input.setAttribute('aria-busy', busy ? 'true' : 'false');
  };

  const runSearch = async (query, immediate = false) => {
    window.clearTimeout(debounceTimer);
    if (!immediate) {
      debounceTimer = window.setTimeout(() => runSearch(query, true), 180);
      return;
    }

    const clean = query.trim();
    if (!clean) {
      controller?.abort();
      render({ query: '', scope, domains: lastData?.domains || [], counts: {}, groups: {}, interpretation: {}, strong_match: false });
      return;
    }

    controller?.abort();
    controller = new AbortController();
    const params = new URLSearchParams({ q: clean, scope });
    if (context) {
      params.set('context_type', context.type);
      params.set('context_id', String(context.id));
    }
    setBusy(true);
    try {
      const response = await fetch(`search.php?${params.toString()}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        signal: controller.signal,
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Search could not finish.');
      render(data);
    } catch (error) {
      if (error.name === 'AbortError') return;
      results.replaceChildren();
      const failure = document.createElement('div');
      failure.className = 'global-search-empty';
      const heading = document.createElement('strong');
      heading.textContent = 'Search could not finish.';
      const message = document.createElement('p');
      message.textContent = error.message || 'Try again.';
      failure.append(heading, message);
      results.append(failure);
      announce('Search could not finish.');
    } finally {
      setBusy(false);
    }
  };

  searchButton.addEventListener('click', open);

  if (!topbarInstalled) loadSearchShell();
  closeButton.addEventListener('click', close);
  backdrop.addEventListener('mousedown', (event) => {
    if (event.target === backdrop) close();
  });
  const clearButton = backdrop.querySelector('.global-search-clear');
  const syncClear = () => { clearButton.hidden = input.value === ''; };
  clearButton.addEventListener('click', () => {
    input.value = '';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.focus();
  });
  input.addEventListener('input', () => { syncClear(); runSearch(input.value); });

  dialog.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      close();
      return;
    }
    if (event.key === 'ArrowDown') {
      event.preventDefault();
      updateSelection(selectedIndex + 1);
      return;
    }
    if (event.key === 'ArrowUp') {
      event.preventDefault();
      updateSelection(selectedIndex <= 0 ? 0 : selectedIndex - 1);
      return;
    }
    if (event.key === 'Enter' && document.activeElement === input) {
      const links = Array.from(results.querySelectorAll('[data-search-result]'));
      if (selectedIndex >= 0 && links[selectedIndex]) {
        event.preventDefault();
        links[selectedIndex].click();
      } else {
        event.preventDefault();
        runSearch(input.value.trim(), true);
      }
      return;
    }
    if (event.key === 'Tab') {
      const nodes = focusable();
      if (!nodes.length) return;
      const first = nodes[0];
      const last = nodes[nodes.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
  });

  window.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      open();
    }
  });
})();
