(() => {
  // Follow the version the page asked for, rather than a string typed here.
  // A hardcoded value meant app-core.js and mobile.css stayed cached in every
  // browser after a deploy, so new behaviour shipped and nobody ever received
  // it. Falls back to the build time only if the parameter is missing.
  const ownSrc = (document.currentScript && document.currentScript.src)
    || (Array.from(document.getElementsByTagName('script'))
        .map((tag) => tag.src)
        .filter((src) => src && src.indexOf('assets/app.js') !== -1)[0])
    || '';
  const version = (ownSrc.split('v=')[1] || '').split('&')[0] || String(Date.now());
  // The studio lives at /studio/ while its files stay in /assets/ beside the website,
  // so the other files are loaded from wherever this file itself came from.
  const assetBase = ownSrc.indexOf('assets/app.js') !== -1 ? ownSrc.slice(0, ownSrc.indexOf('assets/app.js')) : '';

  // Keep the centered CMS shell in exactly the same horizontal position when
  // moving between a short page (such as the Lookbooks index) and a taller
  // detail page that needs a vertical scrollbar. Without a reserved gutter,
  // the viewport width changes by a few pixels and the whole shell appears to
  // jump. Chrome supports scrollbar-gutter directly.
  document.documentElement.style.scrollbarGutter = 'stable';

  const mobileCss = document.createElement('link');
  mobileCss.rel = 'stylesheet';
  mobileCss.href = `${assetBase}assets/mobile.css?v=${version}`;
  document.head.appendChild(mobileCss);

  // Search/top-bar rules deliberately load after the phone layer because the
  // global shell owns the final top-bar geometry on every authenticated page.
  const searchCss = document.createElement('link');
  searchCss.rel = 'stylesheet';
  searchCss.href = `${assetBase}assets/search.css?v=${version}`;
  document.head.appendChild(searchCss);

  // Live acceptance corrections from the approved top-bar and page-heading
  // reviews. This final layer keeps the global chrome and authenticated page
  // hierarchy consistent even while older module-specific rules still exist.
  const topbarAcceptance = document.createElement('style');
  topbarAcceptance.textContent = `
    .app-page .global-search-button{
      color:#1a1a19;
      background:#fff;
      border:1px solid var(--search-burgundy);
    }
    .app-page .global-search-button:hover{
      color:#1a1a19;
      background:#fff;
      border-color:var(--search-burgundy);
    }
    .app-page .workspace-main.dash-page>.dash-head .dash-add{display:none!important}
    .app-page .global-search-esc{display:none!important}
    .app-page .dash-attention-head{background:#dddddd}
    .app-page .dash-attention-item:hover{background:#dddddd}
    .app-page .dash-recent{grid-template-columns:repeat(4,minmax(0,1fr))}
    .app-page .dash-recent>a{min-width:0}
    .app-page .workspace-main>.page-heading h1,
    .app-page .workspace-main>.dash-head h1,
    .app-page .workspace-main>.intake-heading h1,
    .app-page .workspace-main>.record-heading h1,
    .app-page .workspace-main>.lb-header h1{
      font-size:42px;
      line-height:1.08;
      letter-spacing:-.04em;
    }
    .app-page .workspace-main.sales-page>.sales-heading h1{
      display:block;
    }
    .app-page .workspace-main.sales-page>.sales-heading>.button{
      flex:none;
      white-space:nowrap;
    }
    @media(min-width:761px){
      .app-page .workspace-main.sales-page .sale-card-body{
        grid-template-columns:56px minmax(0,1fr) 200px 120px;
      }
    }
    .app-page .workspace-main>.page-heading .works-action,
    .app-page .workspace-main .works-tools .works-action{
      width:178px;
      min-width:178px;
      height:44px;
      min-height:44px;
      padding:0 18px;
      justify-content:center;
      white-space:nowrap;
    }
    .app-page .workspace-main .works-tools>label{margin-bottom:0}
    .app-page .workspace-main .works-order-action{
      display:flex;
      align-items:center;
      align-self:flex-end;
      gap:9px;
    }
    .app-page .workspace-main .works-order-action .helpmark-pop{
      left:auto;
      right:-8px;
    }
    .app-page .dash-page>.dash-head h1::before,
    .app-page .people-page>.people-head h1::before,
    .app-page .quotes-page>.people-head h1::before,
    .app-page .sales-page>.sales-heading h1::before,
    .app-page .paid-page>.paid-head h1::before,
    .app-page .acct-page>.dash-head h1::before,
    .app-page .lb-page:not(.lb-edit)>.dash-head h1::before,
    .app-page .gal-page>.gal-bar .gal-bar-title::before{
      display:block;
      margin:0 0 10px;
      color:#8b857c;
      font-size:10px;
      font-weight:650;
      line-height:1.2;
      letter-spacing:.20em;
      text-transform:uppercase;
    }
    .app-page .dash-page>.dash-head h1::before{content:'TODAY IN YOUR STUDIO'}
    .app-page .people-page>.people-head h1::before{content:'YOUR CONTACTS'}
    .app-page .quotes-page>.people-head h1::before{content:'PRIVATE OFFERS'}
    .app-page .sales-page>.sales-heading h1::before{content:'SALES & ORDERS'}
    .app-page .paid-page>.paid-head h1::before{content:'PAYMENTS'}
    .app-page .acct-page>.dash-head h1::before{content:'YOUR STUDIO'}
    .app-page .lb-page:not(.lb-edit)>.dash-head h1::before{content:'PRIVATE PRESENTATIONS'}
    .app-page .gal-page>.gal-bar .gal-bar-title::before{content:'YOUR PUBLIC GALLERY'}
    @media(max-width:720px){
      .app-page .workspace-main>.page-heading h1,
      .app-page .workspace-main>.dash-head h1,
      .app-page .workspace-main>.intake-heading h1,
      .app-page .workspace-main>.record-heading h1,
      .app-page .workspace-main>.lb-header h1{font-size:36px}
      .app-page .workspace-main>.page-heading .works-action,
      .app-page .workspace-main .works-tools .works-action{width:100%;min-width:0}
      .app-page .workspace-main .works-order-action{width:100%}
      .app-page .workspace-main .works-order-action .works-action{flex:1}
    }
  `;
  document.head.appendChild(topbarAcceptance);

  // Match the Help Guide autocomplete pattern: a quiet
  // white list drops directly under the search field and offers six likely
  // query completions. Choosing one never opens a record. It only commits that
  // text as the search query so the full grouped modal can present the variety
  // of records the user may actually want to pursue.
  const searchSuggestStyles = document.createElement('style');
  searchSuggestStyles.textContent = `
    .global-search-dialog{position:relative}
    .global-search-suggestions{
      position:absolute;
      z-index:80;
      top:70px;
      left:22px;
      right:22px;
      max-height:360px;
      overflow:auto;
      padding:6px;
      background:#fff;
      border:1px solid #e2ded8;
      border-radius:14px;
      box-shadow:0 18px 44px rgba(26,26,25,.14);
    }
    .global-search-suggestions[hidden]{display:none!important}
    .global-search-suggestion{
      display:grid;
      grid-template-columns:minmax(0,1fr) auto;
      align-items:center;
      gap:18px;
      width:100%;
      min-height:48px;
      padding:10px 12px;
      color:#1a1a19;
      background:transparent;
      border:0;
      border-radius:9px;
      font:inherit;
      text-align:left;
      cursor:pointer;
    }
    .global-search-suggestion:hover,.global-search-suggestion.is-active{background:#1a1a19;color:#fff}
    .global-search-suggestion:hover .global-search-suggestion-meta,.global-search-suggestion.is-active .global-search-suggestion-meta{color:rgba(255,255,255,.72)}
    .global-search-suggestion-title{min-width:0;overflow:hidden;font-size:13px;line-height:1.35;font-weight:650;text-overflow:ellipsis;white-space:nowrap}
    .global-search-suggestion-meta{color:#8b857c;font-size:9px;font-weight:760;letter-spacing:.08em;text-transform:uppercase;white-space:nowrap}
    @media(max-width:720px){
      .global-search-suggestions{top:64px;left:12px;right:12px;max-height:46dvh}
      .global-search-suggestion{grid-template-columns:1fr}
      .global-search-suggestion-meta{display:none}
    }
  `;
  document.head.appendChild(searchSuggestStyles);

  // The tab bar was implemented at the same time as this layout pass. Keep the
  // phone boundary consistent with the existing 720px sidebar breakpoint and
  // leave one clean gap between the sticky Add action and the fixed tab bar.
  const finalPhoneAlignment = document.createElement('style');
  finalPhoneAlignment.textContent = `
    @media(max-width:720px){
      body.app-page{padding-bottom:0}
      .app-page .form-actions{bottom:calc(84px + env(safe-area-inset-bottom))}
    }
    @media(min-width:721px) and (max-width:760px){
      .mobile-tabbar{display:none!important}
      .workspace-main{padding-bottom:80px}
      .workspace-main--record{padding-bottom:0}
    }
  `;
  document.head.appendChild(finalPhoneAlignment);

  if (document.body.classList.contains('app-page')) {
    // Your works has two peer actions. Give them identical geometry and keep
    // the Add action concise so it never becomes the tall orange block seen in
    // live review. Save website order sits level with the search field, and its
    // help mark explains that it is only needed after the artist reorders work.
    const worksPrimaryAction = document.querySelector('.workspace-main > .page-heading .button--primary[href*="artwork-new"]');
    const worksOrderAction = document.querySelector('[data-works-order-form] .works-tools > button[type="submit"]');
    if (worksPrimaryAction && worksOrderAction) {
      worksPrimaryAction.textContent = '+ Add artwork';
      worksPrimaryAction.classList.add('works-action');
      worksOrderAction.classList.add('works-action');

      if (!worksOrderAction.closest('.works-order-action')) {
        const actionGroup = document.createElement('div');
        actionGroup.className = 'works-order-action';
        const help = document.createElement('span');
        help.className = 'helpmark works-order-help';
        help.innerHTML = '<button type="button" class="helpmark-q" tabindex="-1" aria-label="Why save the website order?">?</button><span class="helpmark-pop" role="tooltip">Click this after you drag works into a new order. It saves the new order for your website.</span>';
        worksOrderAction.before(actionGroup);
        actionGroup.append(worksOrderAction, help);
      }
    }

    // Add Artwork is its own navigation destination. The server currently
    // renders it with Your works active, so correct the live shell and remove
    // the redundant breadcrumb-like Back to artworks link on this page only.
    const addArtworkHeading = Array.from(document.querySelectorAll('.intake-heading'))
      .find((heading) => heading.querySelector('h1')?.textContent.trim() === 'Add an artwork');
    if (addArtworkHeading) {
      addArtworkHeading.querySelector('.back-link')?.remove();
      const primaryNavItems = Array.from(document.querySelectorAll('.primary-nav .nav-item'));
      primaryNavItems.forEach((item) => item.classList.remove('is-active'));
      const addWorkNav = primaryNavItems.find((item) => item.textContent.trim() === 'Add a work');
      if (addWorkNav) addWorkNav.classList.add('is-active');
    }

    // The Sales header action is a shortcut, not an explanatory sentence. Keep
    // it concise and on one line; the form below still explains that it is for
    // sales made outside the website.
    const salesHeaderAction = document.querySelector('.workspace-main.sales-page > .sales-heading > .button');
    if (salesHeaderAction) salesHeaderAction.textContent = 'Record an in-person sale';

    const primaryImage = document.querySelector('input[name="primary_image"][data-image-input]');
    if (primaryImage) primaryImage.setAttribute('capture', 'environment');

    const phone = window.matchMedia('(max-width: 720px)');
    const tuneAddActions = () => {
      const form = document.querySelector('[data-artwork-form]');
      if (!form) return;
      const save = form.querySelector('button[name="completion_mode"][value="manual"]');
      const ai = Array.from(form.querySelectorAll('button')).find((button) => button.disabled && button.textContent.trim() === 'Finish with AI');
      if (!save || !ai) return;
      if (phone.matches) {
        if (!save.dataset.desktopText) save.dataset.desktopText = save.textContent.trim();
        save.textContent = 'Save draft';
        save.classList.remove('button--secondary');
        save.classList.add('button--primary');
        ai.classList.remove('button--primary');
        ai.classList.add('button--secondary');
      } else if (save.dataset.desktopText) {
        save.textContent = save.dataset.desktopText;
        save.classList.remove('button--primary');
        save.classList.add('button--secondary');
        ai.classList.remove('button--secondary');
        ai.classList.add('button--primary');
      }
    };
    tuneAddActions();
    if (phone.addEventListener) phone.addEventListener('change', tuneAddActions);
  }

  const installSearchAutosuggest = () => {
    const dialog = document.querySelector('.global-search-dialog');
    const input = document.querySelector('#global-search-input');
    const results = document.querySelector('.global-search-results');
    if (!dialog || !input || !results || dialog.querySelector('[data-global-search-suggestions]')) return;

    const box = document.createElement('div');
    box.className = 'global-search-suggestions';
    box.dataset.globalSearchSuggestions = '';
    box.id = 'global-search-suggestions';
    box.setAttribute('role', 'listbox');
    box.hidden = true;
    dialog.appendChild(box);

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', box.id);
    input.setAttribute('aria-expanded', 'false');

    const typeLabels = {
      work: 'Work',
      person: 'Person',
      sale: 'Sale',
      document: 'Document',
      lookbook: 'Lookbook',
      'private-price': 'Private price',
    };

    let options = [];
    let activeIndex = -1;
    let committedQuery = '';

    // The list opens under the result tabs, as wide as the search field, so
    // the tabs always stay visible (2026-09-25).
    const placeSuggestions = () => {
      const frame = dialog.getBoundingClientRect();
      const field = input.getBoundingClientRect();
      const tabs = dialog.querySelector('.global-search-scopes');
      const under = tabs && tabs.offsetHeight ? tabs.getBoundingClientRect().bottom : field.bottom;
      box.style.top = `${Math.round(under - frame.top + 6)}px`;
      box.style.left = `${Math.round(field.left - frame.left)}px`;
      box.style.right = 'auto';
      box.style.width = `${Math.round(field.width)}px`;
    };

    const closeSuggestions = () => {
      box.hidden = true;
      box.replaceChildren();
      options = [];
      activeIndex = -1;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    };

    const applySuggestion = (option) => {
      const nextQuery = String(option?.dataset?.suggestQuery || '').trim();
      if (!nextQuery) return;

      // Autosuggest is a query-completion control, not navigation. Commit the
      // proposed string into the field and let search.js run the normal full
      // Universal Search. The user chooses a destination only from those full
      // modal results.
      committedQuery = nextQuery.toLowerCase();
      input.value = nextQuery;
      closeSuggestions();
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.focus();
    };

    const activate = (next) => {
      if (!options.length) return;
      activeIndex = (next + options.length) % options.length;
      options.forEach((option, index) => {
        const active = index === activeIndex;
        option.classList.toggle('is-active', active);
        option.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      input.setAttribute('aria-activedescendant', options[activeIndex].id);
      options[activeIndex].scrollIntoView({ block: 'nearest' });
    };

    const rebuild = () => {
      const query = input.value.trim();
      if (query.length < 2) {
        committedQuery = '';
        closeSuggestions();
        return;
      }

      // Once a suggestion has been chosen, keep the dropdown out of the way
      // while the same query's complete grouped results render underneath it.
      if (committedQuery && query.toLowerCase() === committedQuery) {
        closeSuggestions();
        return;
      }

      const normalizedQuery = query.toLowerCase().replace(/\s+/g, ' ');
      const seen = new Set();
      const source = Array.from(results.querySelectorAll('a[data-search-result]'))
        .filter((link) => {
          const title = link.querySelector('.global-search-result-copy>strong')?.textContent?.trim()
            || link.textContent.trim();
          const key = title.toLowerCase().replace(/\s+/g, ' ');
          // Suggestions are genuine completions of what the user typed. A work
          // may match "acrylic" because that word exists in its medium, but its
          // unrelated title must not be offered as an autocomplete phrase.
          if (!key || !key.includes(normalizedQuery) || seen.has(key)) return false;
          seen.add(key);
          return true;
        })
        .slice(0, 6);

      box.replaceChildren();
      options = [];
      activeIndex = -1;

      source.forEach((sourceLink, index) => {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = 'global-search-suggestion';
        option.id = `global-search-suggestion-${index + 1}`;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');

        const title = document.createElement('span');
        title.className = 'global-search-suggestion-title';
        title.textContent = sourceLink.querySelector('.global-search-result-copy>strong')?.textContent?.trim()
          || sourceLink.textContent.trim();
        option.dataset.suggestQuery = title.textContent;

        const prefix = String(sourceLink.dataset.resultId || '').split(':')[0];
        const meta = document.createElement('span');
        meta.className = 'global-search-suggestion-meta';
        meta.textContent = typeLabels[prefix] || 'Result';

        option.append(title, meta);
        option.addEventListener('click', () => applySuggestion(option));
        box.appendChild(option);
        options.push(option);
      });

      box.hidden = options.length === 0;
      input.setAttribute('aria-expanded', options.length ? 'true' : 'false');
      if (!box.hidden) placeSuggestions();
    };

    const observer = new MutationObserver(rebuild);
    observer.observe(results, { childList: true, subtree: true });

    input.addEventListener('input', () => {
      const query = input.value.trim().toLowerCase();
      if (query !== committedQuery) committedQuery = '';
      closeSuggestions();
    });
    input.addEventListener('focus', rebuild);
    input.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowDown' && options.length) {
        event.preventDefault();
        event.stopPropagation();
        activate(activeIndex + 1);
      } else if (event.key === 'ArrowUp' && options.length) {
        event.preventDefault();
        event.stopPropagation();
        activate(activeIndex - 1);
      } else if (event.key === 'Enter' && activeIndex >= 0 && options[activeIndex]) {
        event.preventDefault();
        event.stopPropagation();
        applySuggestion(options[activeIndex]);
      } else if (event.key === 'Enter') {
        // Enter without choosing a completion is always a normal free-text
        // search. Hide autosuggest and deliberately allow the event to bubble
        // to search.js, which runs the full grouped Universal Search.
        closeSuggestions();
      } else if (event.key === 'Escape' && !box.hidden) {
        event.preventDefault();
        event.stopPropagation();
        closeSuggestions();
      }
    });

    document.addEventListener('pointerdown', (event) => {
      if (event.target !== input && !box.contains(event.target)) closeSuggestions();
    });
  };

  const core = document.createElement('script');
  core.src = `${assetBase}assets/app-core.js?v=${version}`;
  core.async = false;
  document.body.appendChild(core);

  const search = document.createElement('script');
  search.src = `${assetBase}assets/search.js?v=${version}`;
  search.async = false;
  search.addEventListener('load', installSearchAutosuggest);
  document.body.appendChild(search);
})();

// Checkout step: the State list belongs to United States addresses only.
document.querySelectorAll('[data-checkout-step]').forEach((form) => {
  const country = form.querySelector('[data-checkout-country]');
  const stateLabel = form.querySelector('[data-checkout-state]');
  if (!country || !stateLabel) return;
  const state = stateLabel.querySelector('select');
  const sync = () => {
    const us = country.value === 'US';
    stateLabel.hidden = !us;
    if (state) { state.required = us; if (!us) state.value = ''; }
  };
  country.addEventListener('change', sync);
  sync();
});

// Checkout step, the shipping price list (issue #686): the delivery country picks the
// area and its lines. An Ask me area says so; the button then leads to the
// inquiry form for this work instead of payment (the server decides the same).
document.querySelectorAll('[data-checkout-shipping]').forEach((box) => {
  const form = document.querySelector('[data-checkout-step]');
  const country = form && form.querySelector('[data-checkout-country]');
  const submit = form && form.querySelector('button[type="submit"]');
  const areas = [...box.querySelectorAll('[data-checkout-ship-area]')];
  if (!country || !areas.length) return;
  const sync = () => {
    const match = areas.find((area) => (area.dataset.checkoutShipCountries || '').split(' ').includes(country.value))
      || areas.find((area) => area.dataset.checkoutShipArea === 'world');
    areas.forEach((area) => { area.hidden = area !== match; });
    const ask = !!(match && match.hasAttribute('data-checkout-ship-ask'));
    if (submit && submit.dataset.checkoutAskLabel) submit.textContent = ask ? submit.dataset.checkoutAskLabel : submit.dataset.checkoutPayLabel;
  };
  country.addEventListener('change', sync);
  sync();
});

// Checkout step, a studio abroad (issue #676): its price includes its tax. The
// delivery country shows whether it stays in or comes off; the words are on the page.
document.querySelectorAll('[data-checkout-tax]').forEach((box) => {
  const country = document.querySelector('[data-checkout-step] [data-checkout-country]');
  const inside = box.querySelector('[data-checkout-tax-inside]');
  const outside = box.querySelector('[data-checkout-tax-outside]');
  if (!country || !inside || !outside) return;
  const area = (box.dataset.checkoutTaxArea || '').split(' ');
  const sync = () => {
    const home = area.includes(country.value);
    inside.hidden = !home;
    outside.hidden = home;
  };
  country.addEventListener('change', sync);
  sync();
});
