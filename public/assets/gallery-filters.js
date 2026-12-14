(() => {
  'use strict';
  const filters = document.querySelector('[data-gallery-filters]');
  const grid = document.getElementById('gallery-artworks');
  if (!filters || !grid) return;
  // Hosted Work pages paginate on the server so filters remain complete,
  // crawlable and stable across browser back/forward navigation.
  if (filters.hasAttribute('data-gallery-server-pages')) return;
  const chips = [...filters.querySelectorAll('[data-gallery-filter]')];
  const works = [...grid.querySelectorAll('[data-gallery-category]')];
  const status = document.querySelector('[data-gallery-filter-status]');
  filters.addEventListener('click', event => {
    const chip = event.target.closest('[data-gallery-filter]');
    if (!chip || !filters.contains(chip) || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    const selected = chip.dataset.galleryFilter;
    let count = 0;
    works.forEach(work => {
      work.hidden = selected !== 'all' && work.dataset.galleryCategory !== selected;
      if (!work.hidden) count++;
    });
    chips.forEach(item => {
      if (item === chip) item.setAttribute('aria-current', 'true');
      else item.removeAttribute('aria-current');
    });
    if (status) status.textContent = `${chip.textContent.trim()}: ${count} ${count === 1 ? 'work' : 'works'} shown.`;
    // Retain the choice on reload/back from an artwork without adding history entries.
    try { history.replaceState(history.state, '', chip.href); } catch (_) { /* Filtering also works where the address bar cannot change. */ }
  });
})();
