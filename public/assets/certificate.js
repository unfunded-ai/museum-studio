(() => {
  'use strict';
  // Certificate of Authenticity: portrait or landscape, the place and date the artist
  // types, screen fit, and a safety shrink for unusually long facts. Visible words are
  // read from the page (data attributes), never written here.
  const page = document.querySelector('[data-coa-page]');
  const content = document.querySelector('[data-coa-content]');
  const stage = document.querySelector('[data-coa-stage]');
  if (!page || !content || !stage) return;
  const sizeStyle = document.querySelector('style[data-coa-page-size]');
  const paper = document.body.dataset.paper === 'A4' ? 'A4' : 'Letter';
  const cityInput = document.querySelector('[data-coa-city]');
  const dateInput = document.querySelector('[data-coa-date]');
  const placeLine = document.querySelector('[data-coa-place]');
  const placeLabel = document.querySelector('[data-coa-place-label]');
  const message = document.querySelector('[data-coa-msg]');
  const printButton = document.querySelector('[data-coa-print]');

  const remember = (key, value) => { try { localStorage.setItem(key, value); } catch (e) { /* private window */ } };
  const recall = (key) => { try { return localStorage.getItem(key); } catch (e) { return null; } };

  // Keep everything on one sheet: the photograph shrinks first (CSS); if very long facts
  // still overflow, scale the content down a little rather than cut it off.
  const shrinkToSheet = () => {
    content.style.zoom = '';
    for (let i = 0; i < 5; i++) {
      if (content.scrollHeight <= content.clientHeight + 1) break;
      content.style.zoom = String((parseFloat(content.style.zoom) || 1) * (content.clientHeight - 2) / content.scrollHeight);
    }
  };

  // On screens narrower than the sheet, show the whole sheet scaled down. Print is never scaled.
  const fitScreen = () => {
    page.style.transform = '';
    stage.removeAttribute('style');
    const width = page.offsetWidth;
    const height = page.offsetHeight;
    const room = document.documentElement.clientWidth - 32;
    const scale = Math.min(1, room / width);
    if (scale < 1) {
      page.style.transform = 'scale(' + scale.toFixed(4) + ')';
      stage.style.display = 'block';
      stage.style.overflow = 'hidden';
      stage.style.padding = '0';
      stage.style.width = Math.floor(width * scale) + 'px';
      stage.style.height = Math.floor(height * scale) + 'px';
      stage.style.margin = '0 auto 40px';
    }
  };

  const layout = () => { shrinkToSheet(); fitScreen(); };

  const setOrientation = (value) => {
    const landscape = value === 'landscape';
    page.classList.toggle('coa-land', landscape);
    if (sizeStyle) sizeStyle.textContent = landscape ? '@page{size:' + paper + ' landscape;margin:0}' : '';
    document.querySelectorAll('[data-coa-orient]').forEach((input) => { input.checked = input.value === (landscape ? 'landscape' : 'portrait'); });
    remember('coa-orient', landscape ? 'landscape' : 'portrait');
    layout();
  };

  const updatePlace = () => {
    const city = cityInput ? cityInput.value.trim() : '';
    const date = dateInput ? dateInput.value.trim() : '';
    placeLine.textContent = [city, date].filter(Boolean).join(', ');
    if (placeLabel) placeLabel.textContent = (!date || city) ? placeLabel.dataset.placeDate : placeLabel.dataset.dateOnly;
    if (date && message) { message.textContent = ''; dateInput.removeAttribute('aria-invalid'); }
    shrinkToSheet();
  };

  document.querySelectorAll('[data-coa-orient]').forEach((input) => {
    input.addEventListener('change', () => { if (input.checked) setOrientation(input.value); });
  });
  if (cityInput) cityInput.addEventListener('input', updatePlace);
  if (dateInput) dateInput.addEventListener('input', updatePlace);

  // The date prints on the line beside the signature, so it is typed before printing.
  if (printButton && dateInput) {
    printButton.addEventListener('click', (event) => {
      if (dateInput.value.trim() !== '') return;
      event.preventDefault();
      event.stopImmediatePropagation();
      event.stopPropagation();
      dateInput.setAttribute('aria-invalid', 'true');
      if (message) message.textContent = message.dataset.needDate || '';
      dateInput.focus();
    });
  }

  addEventListener('load', layout);
  addEventListener('resize', fitScreen);
  addEventListener('beforeprint', () => { page.style.transform = ''; shrinkToSheet(); });
  addEventListener('afterprint', fitScreen);

  setOrientation(recall('coa-orient') === 'landscape' ? 'landscape' : 'portrait');
  updatePlace();
})();
