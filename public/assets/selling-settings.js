// Settings, Selling: when the artist picks another country, the form follows it
// before saving. The main currency, the number style, the date style and the paper move to
// that country's usual choice, the address shows State and ZIP code only for the United States,
// and the tax card uses the country's own word for the tax and names who pays without it
// (the EU, or the artist's own country outside it).
(() => {
  'use strict';
  const root = document.querySelector('[data-selling-settings]');
  const data = document.querySelector('script[data-selling-defaults]');
  if (!root || !data) return;
  let defaults = {};
  try { defaults = JSON.parse(data.textContent || '{}'); } catch { return; }
  const country = root.querySelector('[data-selling-country]');
  const currency = root.querySelector('[data-selling-currency]');
  const numbers = root.querySelector('[data-selling-numbers]');
  const dates = root.querySelector('[data-selling-dates]');
  const paper = root.querySelector('[data-selling-paper]');
  if (!country) return;
  const show = (selector, on) => root.querySelectorAll(selector).forEach((block) => {
    block.hidden = !on;
    const fields = block.matches('fieldset') ? [block] : block.querySelectorAll('input,select');
    fields.forEach((field) => { field.disabled = !on; });
  });
  country.addEventListener('change', () => {
    const code = country.value;
    const name = country.options[country.selectedIndex]?.textContent || code;
    const pick = defaults[code] || {};
    const us = code === 'US';
    if (currency && pick.currency && [...currency.options].some((o) => o.value === pick.currency)) currency.value = pick.currency;
    if (numbers && pick.numbers) numbers.value = pick.numbers;
    if (dates && pick.dates) dates.value = pick.dates;
    if (paper && pick.paper) paper.value = pick.paper;
    show('[data-selling-us]', us);
    show('[data-selling-intl]', !us);
    root.querySelectorAll('[data-selling-word]').forEach((node) => { node.textContent = pick.word || 'VAT or sales tax'; });
    root.querySelectorAll('[data-selling-country-name]').forEach((node) => { node.value = name; });
    root.querySelectorAll('[data-selling-country-name-text]').forEach((node) => { node.textContent = name; });
    root.querySelectorAll('[data-selling-area]').forEach((node) => { node.textContent = pick.area || name; });
    root.querySelectorAll('[data-selling-country-cell]').forEach((node) => node.classList.toggle('set-span2', !us));
    const registered = root.querySelector('[data-selling-registered]');
    if (registered) registered.placeholder = 'For example, ' + (us ? 'California' : name);
  });
})();
