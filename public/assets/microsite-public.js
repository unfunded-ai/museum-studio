/* One mobile disclosure for every public artist page and private preview. */
(() => {
  'use strict';
  const header = document.querySelector('.artist-site-header');
  const toggle = header?.querySelector('.artist-menu-toggle');
  const nav = header?.querySelector('#artist-site-menu');
  if (!header || !toggle || !nav || !nav.children.length) return;

  // Phones always open the menu from a button. When the artist turns on "Hamburger menu on computers too", every screen does, and the
  // menu opens the same way everywhere: a centered, softly blurred layer. Any design can have it; Spatial Restraint (artist-style-rowan)
  // simply starts with the switch on.
  const query = window.matchMedia('(max-width: 760px)');
  const everywhere = document.body.classList.contains('artist-menu-hamburger');
  const mobile = { get matches() { return everywhere || query.matches; }, addEventListener: (type, fn) => query.addEventListener(type, fn) };
  const setOpen = (open, returnFocus = false) => {
    header.classList.toggle('is-menu-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    if (returnFocus) toggle.focus();
  };
  // The menu is a button only where the button is used: on phones, and on every screen when the hamburger switch is on.
  // Moving into that state never animates. If a slow connection let the page show its links before this script arrived,
  // the menu layer would otherwise be seen fading away for a third of a second. Only opening and closing animate.
  const applyMenuMode = () => {
    nav.style.transition = 'none';
    header.classList.toggle('has-mobile-menu', mobile.matches);
    void nav.offsetWidth;
    nav.style.transition = '';
  };
  applyMenuMode();
  toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
  nav.addEventListener('click', event => {
    if (mobile.matches && (event.target.closest('a') || (everywhere && event.target === nav))) setOpen(false);
  });
  document.addEventListener('keydown', event => {
    if (mobile.matches && event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
      event.preventDefault();
      event.stopPropagation();
      setOpen(false, true);
    }
  });
  document.addEventListener('click', event => {
    if (mobile.matches && !header.contains(event.target)) setOpen(false);
  });
  header.addEventListener('focusout', event => {
    if (mobile.matches && event.relatedTarget && !header.contains(event.relatedTarget)) setOpen(false);
  });
  mobile.addEventListener('change', () => {
    applyMenuMode();
    const active = document.activeElement;
    const focusHiddenLink = mobile.matches && nav.contains(active);
    setOpen(false, focusHiddenLink);
    if (!mobile.matches && active === toggle) nav.querySelector('a')?.focus();
  });
})();

/* A pinned header says when the page has scrolled, so a design may slim it down. Nothing is named here for any one design:
   a design that does not style .is-scrolled looks exactly as before. */
(() => {
  'use strict';
  if (!document.body.classList.contains('artist-header-sticky')) return;
  const header = document.querySelector('.artist-site-header');
  if (!header) return;
  const update = () => {
    const y = window.scrollY || document.documentElement.scrollTop || 0;
    // a little room between the two states, so the header never flickers at the edge
    header.classList.toggle('is-scrolled', header.classList.contains('is-scrolled') ? y > 8 : y > 48);
  };
  window.addEventListener('scroll', update, { passive: true });
  update();
})();

/* Back to top, for every design that turns it on. The link floats at the right of the screen once a visitor is about two screens
   down a page, fades away again near the top, and settles above the footer at the end of the page. A short page never shows it,
   and a visitor without scripts sees nothing extra. */
(() => {
  'use strict';
  const back = document.querySelector('.artist-back-to-top');
  const link = back?.querySelector('a');
  if (!back || !link) return;
  link.addEventListener('click', event => {
    event.preventDefault();
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.scrollTo({ top: 0, behavior: calm ? 'auto' : 'smooth' });
    // keyboard visitors land back on the name at the top
    document.querySelector('.artist-site-header .artist-name')?.focus({ preventScroll: true });
  });
  // The link appears two screens down. It leaves again a little sooner than it arrives, so it never flickers at the edge.
  const SHOW_AT = 2;
  const HIDE_AT = 1.6;
  const update = () => {
    const screens = (window.scrollY || document.documentElement.scrollTop || 0) / (window.innerHeight || 1);
    back.classList.toggle('is-shown', back.classList.contains('is-shown') ? screens > HIDE_AT : screens > SHOW_AT);
  };
  back.hidden = false;
  update();
  window.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', update);
})();
