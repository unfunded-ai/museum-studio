(() => {
  // Pure ordering logic is also exercised by the Node regression test.
  const planOrder = (ids, selectedIds, place, anchorId = null) => {
    const selected = new Set(selectedIds);
    if (!selected.size || selected.size !== selectedIds.length || new Set(ids).size !== ids.length || selectedIds.some(id => !ids.includes(id))) {
      throw new Error('Choose one or more works from this catalogue.');
    }
    const moved = ids.filter(id => selected.has(id));
    const remaining = ids.filter(id => !selected.has(id));
    if (!remaining.length) throw new Error('Select fewer works. Moving the whole catalogue would leave its order unchanged.');
    let index;
    if (place === 'first') index = 0;
    else if (place === 'last') index = remaining.length;
    else if (place === 'before' || place === 'after') {
      index = remaining.indexOf(anchorId);
      if (index < 0) throw new Error('Choose a different work to place them beside.');
      if (place === 'after') index++;
    } else throw new Error('Choose where the works should go.');
    remaining.splice(index, 0, ...moved);
    return remaining;
  };
  if (typeof module !== 'undefined' && module.exports) module.exports = { planOrder };
  if (typeof document === 'undefined') return;

  // Visible words for the question before an unsaved order is left behind.
  const words = {
    leaveTitle: 'Leave without saving the new order?',
    leaveLines: ['The works go back to the order you saved last.'],
    leaveAction: 'Leave without saving',
    keepArranging: 'Keep arranging',
    keptTitle: 'You have an unsaved order from earlier.',
    keptLines: ['It was kept on this computer when the page closed. Restore it to keep arranging, or discard it.'],
    keptRestore: 'Restore it',
    keptDiscard: 'Discard',
  };

  document.querySelectorAll('[data-works-order-form]').forEach(form => {
    const arrange = form.querySelector('[data-catalogue-arrange]');
    const container = form.querySelector('[data-works-sort]');
    const value = form.querySelector('[data-works-order-value]');
    if (!arrange || !container || !value) return;
    const rows = () => Array.from(container.querySelectorAll('[data-work-row]'));
    form.querySelector('[data-works-newest]')?.addEventListener('click', () => {
      const sorted=rows().sort((a,b)=>b.dataset.workCreated.localeCompare(a.dataset.workCreated)||Number(b.dataset.workId)-Number(a.dataset.workId));
      const parent=sorted[0]?.parentElement;
      sorted.forEach(row=>parent.appendChild(row));
      render();
    });
    const original = rows();
    const originalIds = original.map(row => row.dataset.workId).join(',');
    const byId = new Map(original.map(row => [row.dataset.workId, row]));
    const mainSave = form.querySelector('.works-tools button[type="submit"]');
    const mainSearch = form.querySelector('[data-works-search]');
    const count = arrange.querySelector('[data-order-selection]');
    const names = arrange.querySelector('[data-order-selected-names]');
    const clear = arrange.querySelector('[data-order-clear]');
    const destination = arrange.querySelector('[data-order-destination]');
    const place = arrange.querySelector('[data-order-place]');
    const picker = arrange.querySelector('[data-order-anchor-picker]');
    const search = arrange.querySelector('[data-order-anchor-search]');
    const results = arrange.querySelector('[data-order-anchor-results]');
    const hint = arrange.querySelector('[data-order-anchor-hint]');
    const review = arrange.querySelector('[data-order-review]');
    const save = arrange.querySelector('[data-order-save]');
    const chosen = row => row.querySelector('[data-order-select]').checked;
    const title = row => row.querySelector('.artwork-name a').textContent.trim();
    let anchorId = null;
    let planned = null;

    original.forEach(row => {
      const name = row.querySelector('.artwork-name');
      const link = name.querySelector('a');
      const line = document.createElement('div');
      line.className = 'catalogue-work-title';
      const label = document.createElement('label');
      label.className = 'catalogue-order-select people-check';
      const input = document.createElement('input');
      input.type = 'checkbox'; input.dataset.orderSelect = '';
      input.setAttribute('aria-label', 'Select ' + title(row));
      label.append(input); name.insertBefore(line, link); line.append(label, link);
      input.addEventListener('change', render);
      input.addEventListener('keydown', event => {
        event.stopPropagation();
        // Keep checkbox selection distinct from the row's grab/move shortcut.
        if ((event.key === ' ' || event.code === 'Space' || event.key === 'Enter') && !(event.altKey || event.ctrlKey || event.metaKey)) {
          event.preventDefault();
          if (!event.repeat) input.click();
        }
      });
      link.addEventListener('keydown', event => event.stopPropagation());
    });

    function renderAnchors(selection) {
      results.replaceChildren();
      const query = search.value.trim().toLowerCase();
      if (!query) {
        hint.textContent = 'Type a title or reference. The works you selected to move are not listed here.';
        return;
      }
      const matches = rows().filter(row => !selection.includes(row) && (row.dataset.workSearch || '').includes(query));
      hint.textContent = matches.length ? (matches.length > 6 ? 'Showing the first 6 matches. Add more of the title to narrow the list.' : 'Choose the work you want to place them beside.') : 'No matching works. Try another title or reference.';
      matches.slice(0, 6).forEach(row => {
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'catalogue-anchor-choice';
        button.setAttribute('aria-pressed', String(anchorId === row.dataset.workId));
        const thumbnail = row.querySelector('.artwork-thumb').cloneNode(true);
        thumbnail.className = 'catalogue-anchor-thumb'; thumbnail.setAttribute('aria-hidden', 'true');
        const copy = document.createElement('span');
        const heading = document.createElement('strong'); heading.textContent = title(row);
        const reference = document.createElement('small'); reference.textContent = row.querySelector('.artwork-name > small')?.textContent || '';
        copy.append(heading, reference); button.append(thumbnail, copy);
        button.addEventListener('click', () => {
          anchorId = row.dataset.workId; render();
          (save.disabled ? review : save).focus();
        });
        results.append(button);
      });
    }

    function render() {
      const all = rows(), selection = all.filter(chosen);
      const outsideSearch = selection.filter(row => row.classList.contains('is-filtered')).length;
      const amount = selection.length;
      all.forEach(row => row.classList.toggle('is-order-selected', chosen(row)));
      count.textContent = amount ? amount + (amount === 1 ? ' work selected' : ' works selected') : 'No works selected yet.';
      clear.hidden = !amount;
      names.hidden = !amount;
      names.textContent = selection.slice(0, 2).map(row => '“' + title(row) + '”').join(', ') + (amount > 2 ? ' and ' + (amount - 2) + ' more.' : '.') + (outsideSearch ? ' ' + outsideSearch + ' selected ' + (outsideSearch === 1 ? 'work is' : 'works are') + ' outside this search.' : '');
      destination.hidden = !amount;
      const entireCatalogue = amount > 0 && amount === all.length;
      place.disabled = entireCatalogue;
      picker.hidden = entireCatalogue || !['before', 'after'].includes(place.value);
      if (anchorId && selection.includes(byId.get(anchorId))) anchorId = null;
      planned = null;
      if (amount) {
        try { planned = planOrder(all.map(row => row.dataset.workId), selection.map(row => row.dataset.workId), place.value, anchorId); }
        catch (_) { /* The guided selection is not complete yet. */ }
      }
      if (!picker.hidden) renderAnchors(selection);
      const subject = amount === 1 ? '“' + title(selection[0]) + '”' : amount + ' works';
      if (entireCatalogue) review.textContent = 'Select fewer works. Moving the whole catalog would leave its order unchanged.';
      else if (!place.value) review.textContent = 'Choose where you want the selected works to appear.';
      else if (!planned) review.textContent = 'Find and choose the work you want to place them beside.';
      else if (planned.join(',') === originalIds) review.textContent = 'These works are already in that place in your saved order.';
      else review.textContent = subject + ' will appear ' + (place.value === 'first' ? 'at the beginning.' : place.value === 'last' ? 'at the end.' : place.value + ' “' + title(byId.get(anchorId)) + '”.');
      save.disabled = !planned || planned.join(',') === originalIds;
      value.value = all.map(row => row.dataset.workId).join(',');
      form.dataset.orderChanged = String(value.value !== originalIds);
      updateMainSave();
      keepSoon();
    }

    function updateMainSave() {
      if (!mainSave) return;
      const hidden = arrange.open || form.dataset.orderChanged !== 'true';
      // app.js can wrap this button after our initial render. Keep the button
      // and any later wrapper in sync, so a manual move can reveal Save again.
      mainSave.hidden = hidden;
      const action = mainSave.closest('.works-order-action');
      if (action) action.hidden = hidden;
    }

    function toggle() {
      form.classList.toggle('is-arranging', arrange.open);
      updateMainSave();
      original.forEach(row => row.draggable = !arrange.open);
      if (!arrange.open) {
        original.forEach(row => row.querySelector('[data-order-select]').checked = false);
        anchorId = null; place.value = ''; search.value = ''; render();
      }
    }
    arrange.addEventListener('toggle', toggle);
    clear.addEventListener('click', () => {
      original.forEach(row => row.querySelector('[data-order-select]').checked = false);
      anchorId = null; place.value = ''; render(); arrange.querySelector('summary').focus();
    });
    place.addEventListener('change', render);
    search.addEventListener('input', () => { anchorId = null; render(); });
    search.addEventListener('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });
    mainSearch?.addEventListener('input', () => queueMicrotask(render));
    // Enter in a search field must never act as an implicit Save.
    mainSearch?.addEventListener('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });
    arrange.querySelector('[data-order-cancel]').addEventListener('click', () => {
      original.forEach(row => row.querySelector('[data-order-select]').checked = false);
      anchorId = null; place.value = ''; search.value = ''; arrange.open = false;
      render(); toggle(); arrange.querySelector('summary').focus();
    });
    container.addEventListener('dragstart', event => {
      if (arrange.open) { event.preventDefault(); event.stopImmediatePropagation(); }
    }, true);
    container.addEventListener('keydown', event => {
      if (arrange.open && event.target.matches('[data-work-row]')) {
        if (event.key === ' ' || event.key === 'Enter') { event.preventDefault(); event.target.querySelector('[data-order-select]').click(); }
        event.stopImmediatePropagation();
      }
    }, true);
    container.addEventListener('dragend', render);
    container.addEventListener('keydown', () => queueMicrotask(render));
    form.addEventListener('submit', event => {
      render();
      if (arrange.open) {
        if (!planned || save.disabled) { event.preventDefault(); review.focus(); return; }
        value.value = planned.join(',');
      }
      form.dataset.orderSubmitting = 'true';
      forget();
    });
    // An unsaved new order and a Studio link: ask in Studio's own popup, never
    // the browser's "Leave site?" box (owner, 24 October 2026).
    document.addEventListener('click', async event => {
      if (form.dataset.orderChanged !== 'true' || form.dataset.orderSubmitting || event.defaultPrevented) return;
      const link = event.target.closest?.('a[href]');
      if (!link || link.target === '_blank' || link.hasAttribute('download') || typeof window.museumConfirm !== 'function') return;
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      const target = new URL(link.href, window.location.href);
      if (target.origin !== window.location.origin || (target.pathname === window.location.pathname && target.search === window.location.search && target.hash)) return;
      event.preventDefault();
      if (!(await window.museumConfirm({ title: words.leaveTitle, lines: words.leaveLines, action: words.leaveAction, cancel: words.keepArranging }))) return;
      form.dataset.orderSubmitting = 'true';
      forget();
      window.location.href = target.href;
    });

    // Closing the tab never loses an unsaved order silently: it is kept on this
    // computer per studio and signed-in person, for at most a week, and offered
    // back in Studio's own popup. Saving or leaving on purpose forgets it.
    const scope = (arrange.dataset.keepScope || '').replace(/[^0-9-]/g, '');
    const keepKey = /^[1-9][0-9]*-[1-9][0-9]*$/.test(scope) ? 'studio-unsent|' + scope + '|works-order' : '';
    let keepTimer = 0;
    let keptAnswered = !keepKey;
    function forget() {
      window.clearTimeout(keepTimer);
      if (!keepKey) return;
      try { window.localStorage.removeItem(keepKey); } catch (_) { /* storage switched off */ }
    }
    function keepNow() {
      window.clearTimeout(keepTimer);
      if (!keepKey || !keptAnswered || form.dataset.orderSubmitting || document.documentElement.dataset.studioSigningOut) return;
      if (form.dataset.orderChanged !== 'true') { forget(); return; }
      try { window.localStorage.setItem(keepKey, JSON.stringify({ at: Date.now(), saved: originalIds, order: value.value })); } catch (_) { /* storage full or off */ }
    }
    function keepSoon() {
      window.clearTimeout(keepTimer);
      keepTimer = window.setTimeout(keepNow, 400);
    }
    window.addEventListener('pagehide', keepNow);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') keepNow(); });
    const offerKept = async () => {
      let kept = null;
      try { kept = JSON.parse(window.localStorage.getItem(keepKey) || 'null'); } catch (_) { keptAnswered = true; return; }
      const ids = String(kept?.order || '').split(',');
      const sameWorks = ids.length === original.length && ids.every(id => byId.has(id)) && new Set(ids).size === ids.length;
      // Only when the saved order is still the one it was made from.
      if (!kept || Date.now() - Number(kept.at || 0) > 7 * 864e5 || kept.saved !== originalIds || !sameWorks || kept.order === originalIds) { forget(); keptAnswered = true; return; }
      if (typeof window.museumConfirm !== 'function') return;
      const restore = await window.museumConfirm({ title: words.keptTitle, lines: words.keptLines, action: words.keptRestore, cancel: words.keptDiscard });
      keptAnswered = true;
      if (!restore) { forget(); return; }
      const parent = byId.get(ids[0]).parentElement;
      ids.forEach(id => parent.appendChild(byId.get(id)));
      render();
    };
    if (keepKey) {
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => window.setTimeout(offerKept, 0), { once: true });
      else window.setTimeout(offerKept, 0);
    }
    render(); toggle();
  });
})();
