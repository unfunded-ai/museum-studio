(() => {
  const root = document.querySelector('.workspace-main.dash-page');
  if (!root || root.classList.contains('studio-home-enhanced')) return;
  root.classList.add('studio-home-enhanced');

  const cardByTitle = (title) => Array.from(root.querySelectorAll('.dash-card')).find((card) => {
    const heading = card.querySelector('.dash-card-title');
    return heading && heading.textContent.trim().startsWith(title);
  }) || null;

  const svgIcon = (name) => {
    const paths = {
      cube: '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.7 7.5 4.2 7.5-4.2M12 12v9"/>',
      trend: '<path d="M4 16 9 11l4 4 7-9"/><path d="M15 6h5v5"/>',
      receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Z"/><path d="M9 8h6M9 12h6"/>',
      // A banknote, not a dollar sign: the studio may sell in any currency.
      money: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 10v4M18 10v4"/>',
    };
    return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths[name] || paths.cube}</svg>`;
  };

  const decorateKpis = () => {
    const icons = ['cube', 'trend', 'receipt', 'money'];
    root.querySelectorAll('.dash-kpi').forEach((card, index) => {
      if (card.querySelector('.dash-kpi-icon')) return;
      const mark = document.createElement('span');
      mark.className = 'dash-kpi-icon';
      mark.innerHTML = svgIcon(icons[index] || 'cube');
      card.prepend(mark);
    });
  };

  const attention = root.querySelector('.dash-attention');
  const kpis = root.querySelector('.dash-kpis');
  const keepCard = root.querySelector('.dash-keep');
  const oldValueCard = cardByTitle('Value of what you have for sale');
  const statusCard = cardByTitle('Where your work stands');
  const priceCard = cardByTitle('How your prices are spread');
  const activityCard = cardByTitle('What happened lately');
  const suggestionCard = cardByTitle('Good things to do next');
  const recentCard = cardByTitle('Newest in the studio');

  decorateKpis();

  if (attention) {
    const eyebrow = attention.querySelector('.dash-attention-head .eyebrow');
    const title = attention.querySelector('.dash-attention-head h2');
    if (eyebrow) eyebrow.remove();
    if (title) title.textContent = 'Needs a little attention';
  }

  if (activityCard) {
    activityCard.classList.add('studio-home-activity');
    const title = activityCard.querySelector('.dash-card-title');
    if (title) {
      title.textContent = 'Recent activity';
      if (!title.closest('.dash-card-head')) {
        const head = document.createElement('div');
        head.className = 'dash-card-head';
        title.before(head);
        head.appendChild(title);
      }
    }
  }

  if (keepCard) keepCard.remove();
  if (oldValueCard) oldValueCard.remove();

  const upper = document.createElement('div');
  upper.className = 'studio-home-upper';
  if (attention) upper.appendChild(attention);
  if (activityCard) upper.appendChild(activityCard);
  if (!attention) upper.classList.add('is-no-attention');
  if (kpis && upper.children.length) kpis.after(upper);

  const salesCard = document.createElement('section');
  salesCard.className = 'dash-card studio-sales-card';
  salesCard.setAttribute('aria-labelledby', 'studio-sales-title');
  salesCard.innerHTML = `
    <div class="studio-sales-head">
      <div class="studio-sales-heading">
        <div class="dash-card-title" id="studio-sales-title">Your sales this year</div>
        <div class="dash-card-sub">Money from completed artwork sales, month by month.</div>
        <div class="studio-sales-legend" aria-label="Chart series">
          <span class="is-painting"><i></i>Paintings</span>
          <span class="is-sculpture"><i></i>Sculptures</span>
          <span class="is-other" hidden><i></i>Other work</span>
        </div>
      </div>
      <div class="studio-sales-controls">
        <div class="studio-sales-toggle" role="group" aria-label="Sales chart measure">
          <button type="button" data-sales-mode="value" aria-pressed="true">Sales value</button>
          <button type="button" data-sales-mode="count" aria-pressed="false">Works sold</button>
        </div>
        <select class="studio-sales-year" data-sales-year aria-label="Sales year"></select>
      </div>
    </div>
    <div class="studio-sales-chart" data-sales-chart>
      <div class="studio-sales-tooltip" data-sales-tooltip hidden></div>
    </div>
    <div class="studio-sales-foot" data-sales-foot>Sales recorded in your studio. Shipping and tax are not counted as artwork sales.</div>
  `;

  if (upper.parentNode) upper.after(salesCard);
  else if (kpis) kpis.after(salesCard);

  const moneyCard = document.createElement('section');
  moneyCard.className = 'dash-card studio-money-card';
  moneyCard.innerHTML = `
    <div class="dash-card-title">Money overview</div>
    <div class="dash-card-sub" data-money-year-label>For the selected year.</div>
    <div class="studio-money-grid">
      <div class="studio-money-stat"><span>Artwork sales</span><strong data-money-sales>Loading…</strong><small data-money-sales-note>Recorded as paid</small></div>
      <div class="studio-money-stat"><span>Awaiting payment</span><strong data-money-pending>Loading…</strong><small>Open unpaid sales</small></div>
      <div class="studio-money-stat"><span>Payment fees</span><strong data-money-fees>Loading…</strong><small>Recorded provider fees</small></div>
      <div class="studio-money-stat"><span>After fees and refunds</span><strong data-money-net>Loading…</strong><small>Artwork sales less fees and refunds</small></div>
    </div>
    <a class="studio-money-link" href="./?page=sales">View sales &amp; payments ›</a>
  `;

  const lower = document.createElement('div');
  lower.className = 'studio-home-three';
  if (statusCard) lower.appendChild(statusCard);
  if (priceCard) lower.appendChild(priceCard);
  lower.appendChild(moneyCard);
  salesCard.after(lower);

  const bottom = document.createElement('div');
  bottom.className = 'studio-home-bottom';
  if (suggestionCard) bottom.appendChild(suggestionCard);
  if (recentCard) bottom.appendChild(recentCard);
  if (bottom.children.length) lower.after(bottom);

  Array.from(root.querySelectorAll(':scope > .dash-row')).forEach((row) => {
    if (!row.querySelector('.dash-card')) row.remove();
  });

  const chartHost = salesCard.querySelector('[data-sales-chart]');
  const tooltip = salesCard.querySelector('[data-sales-tooltip]');
  const yearSelect = salesCard.querySelector('[data-sales-year]');
  const modeButtons = Array.from(salesCard.querySelectorAll('[data-sales-mode]'));
  const foot = salesCard.querySelector('[data-sales-foot]');
  const otherLegend = salesCard.querySelector('.studio-sales-legend .is-other');
  let dashboardData = null;
  let mode = 'value';

  const money = {
    year: moneyCard.querySelector('[data-money-year-label]'),
    sales: moneyCard.querySelector('[data-money-sales]'),
    pending: moneyCard.querySelector('[data-money-pending]'),
    fees: moneyCard.querySelector('[data-money-fees]'),
    net: moneyCard.querySelector('[data-money-net]'),
    salesNote: moneyCard.querySelector('[data-money-sales-note]'),
  };

  // Amounts are written like everywhere else in Studio: $4,500 or DKK 4.500, in
  // the number style chosen under Settings, Selling (4,500.00, 4.500,00 or 4 500,00).
  const formatMoney = (minor, currency) => {
    const code = currency || 'USD';
    const plain = ((Number(minor) || 0) / 100).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    const swap = { '4.500,00': { ',': '.', '.': ',' }, '4 500,00': { ',': ' ', '.': ',' } }[dashboardData?.number_style];
    const styled = swap ? plain.replace(/[,.]/g, (mark) => swap[mark]) : plain;
    return (code === 'USD' ? '$' : `${code} `) + styled;
  };

  // Chart labels: the same short amount as Statistics (studio_chart_money in
  // studio_formats.php): $7.7k, kr 7,7k. The server sends the short symbol.
  const compactMoney = (minor, currency) => {
    const value = (Number(minor) || 0) / 100;
    const symbol = dashboardData?.chart_symbol || (currency && currency !== 'USD' ? currency : '$');
    const prefix = /\p{L}$/u.test(symbol) ? `${symbol} ` : symbol;
    const abs = Math.abs(value);
    const number = abs >= 1000000 ? `${(value / 1000000).toFixed(abs >= 10000000 ? 0 : 1)}m`
      : abs >= 1000 ? `${(value / 1000).toFixed(abs >= 10000 ? 0 : 1)}k`
      : String(Math.round(value));
    const short = number.replace(/\.0(?=[km]$)/, '');
    const decimalComma = ['4.500,00', '4 500,00'].includes(dashboardData?.number_style);
    return prefix + (decimalComma ? short.replace('.', ',') : short);
  };

  const niceMax = (raw) => {
    const value = Math.max(1, Number(raw) || 0);
    const exponent = Math.floor(Math.log10(value));
    const fraction = value / (10 ** exponent);
    const niceFraction = fraction <= 1 ? 1 : fraction <= 2 ? 2 : fraction <= 5 ? 5 : 10;
    return niceFraction * (10 ** exponent);
  };

  const smoothPath = (points) => {
    if (!points.length) return '';
    if (points.length === 1) return `M${points[0][0]},${points[0][1]}`;
    let path = `M${points[0][0]},${points[0][1]}`;
    for (let index = 1; index < points.length; index += 1) {
      const previous = points[index - 1];
      const current = points[index];
      const midpoint = (previous[0] + current[0]) / 2;
      path += ` C${midpoint},${previous[1]} ${midpoint},${current[1]} ${current[0]},${current[1]}`;
    }
    return path;
  };

  const svgNode = (name, attributes = {}) => {
    const node = document.createElementNS('http://www.w3.org/2000/svg', name);
    Object.entries(attributes).forEach(([key, value]) => node.setAttribute(key, String(value)));
    return node;
  };

  const renderMoney = () => {
    if (!dashboardData || !dashboardData.money) return;
    const values = dashboardData.money;
    money.year.textContent = `For ${dashboardData.year}.`;
    money.sales.textContent = formatMoney(values.artwork_sales_minor, dashboardData.currency);
    money.pending.textContent = formatMoney(values.pending_minor, dashboardData.currency);
    money.fees.textContent = formatMoney(values.fees_minor, dashboardData.currency);
    money.net.textContent = formatMoney(values.after_fees_minor, dashboardData.currency);
    money.salesNote.textContent = `${Number(values.paid_sales) || 0} paid sale${Number(values.paid_sales) === 1 ? '' : 's'}`;
  };

  const renderChart = () => {
    if (!dashboardData || !chartHost) return;
    chartHost.querySelector('svg')?.remove();
    chartHost.querySelector('.studio-sales-empty')?.remove();
    tooltip.hidden = true;

    const months = Array.isArray(dashboardData.months) ? dashboardData.months : [];
    if (!months.length) return;

    const key = mode === 'count' ? 'count' : 'value_minor';
    const hasOther = months.some((month) => Number(month.other?.[key] || 0) > 0);
    if (otherLegend) otherLegend.hidden = !hasOther;

    const series = [
      { id: 'painting', label: 'Paintings', className: 'painting' },
      { id: 'sculpture', label: 'Sculptures', className: 'sculpture' },
    ];
    if (hasOther) series.push({ id: 'other', label: 'Other work', className: 'other' });

    // On a phone, draw at the real width so the chart keeps its height and its
    // amounts stay readable, instead of shrinking a 920-wide drawing to a strip.
    const hostWidth = Math.round(chartHost.clientWidth || 920);
    const narrow = hostWidth < 640;
    const W = Math.max(280, Math.min(920, hostWidth));
    const H = narrow ? 230 : 270;
    const margin = { top: 18, right: narrow ? 12 : 18, bottom: 36, left: 58 };
    const plotW = W - margin.left - margin.right;
    const plotH = H - margin.top - margin.bottom;
    const step = plotW / Math.max(1, months.length - 1);
    const maximumRaw = Math.max(0, ...series.flatMap((item) => months.map((month) => Number(month[item.id]?.[key] || 0))));
    const yMax = niceMax(maximumRaw || (mode === 'count' ? 5 : 100000));
    const x = (index) => margin.left + (index * step);
    const y = (value) => margin.top + plotH - ((Number(value) || 0) / yMax * plotH);

    const svg = svgNode('svg', {
      viewBox: `0 0 ${W} ${H}`,
      role: 'img',
      'aria-label': `${dashboardData.year} artwork sales by month, paintings and sculptures`,
      preserveAspectRatio: 'xMidYMid meet',
    });

    for (let tick = 0; tick <= 4; tick += 1) {
      const value = (yMax / 4) * tick;
      const yy = y(value);
      svg.appendChild(svgNode('line', { x1: margin.left, y1: yy, x2: W - margin.right, y2: yy, class: 'studio-sales-grid' }));
      const label = svgNode('text', { x: margin.left - 10, y: yy + 3.5, 'text-anchor': 'end', class: 'studio-sales-axis' });
      label.textContent = mode === 'count' ? String(Math.round(value)) : compactMoney(value, dashboardData.currency);
      svg.appendChild(label);
    }

    months.forEach((month, index) => {
      // Too little room for every month name on a phone: name every other month.
      if (step < 26 && index % 2 === 1) return;
      const label = svgNode('text', { x: x(index), y: H - 11, 'text-anchor': 'middle', class: 'studio-sales-axis' });
      label.textContent = month.label || String(index + 1);
      svg.appendChild(label);
    });

    const plotted = {};
    series.forEach((item) => {
      const points = months.map((month, index) => [x(index), y(month[item.id]?.[key] || 0)]);
      plotted[item.id] = points;
      const line = smoothPath(points);
      const area = `${line} L${points[points.length - 1][0]},${margin.top + plotH} L${points[0][0]},${margin.top + plotH} Z`;
      svg.appendChild(svgNode('path', { d: area, class: `studio-sales-area-${item.className}` }));
      svg.appendChild(svgNode('path', { d: line, class: `studio-sales-line-${item.className}` }));
      points.forEach(([cx, cy]) => {
        const point = svgNode('circle', {
          cx, cy, r: 3.1,
          class: 'studio-sales-point',
          fill: item.id === 'painting' ? '#667762' : item.id === 'sculpture' ? '#b0400d' : '#8a7966',
        });
        svg.appendChild(point);
      });
    });

    const hoverGroup = svgNode('g', { 'aria-hidden': 'true' });
    svg.appendChild(hoverGroup);

    const showHover = (index) => {
      hoverGroup.replaceChildren();
      const month = months[index];
      const xx = x(index);
      hoverGroup.appendChild(svgNode('line', { x1: xx, y1: margin.top, x2: xx, y2: margin.top + plotH, class: 'studio-sales-guide' }));
      series.forEach((item) => {
        const [, cy] = plotted[item.id][index];
        hoverGroup.appendChild(svgNode('circle', {
          cx: xx, cy, r: 5,
          fill: '#fff',
          stroke: item.id === 'painting' ? '#667762' : item.id === 'sculpture' ? '#b0400d' : '#8a7966',
          'stroke-width': 2,
        }));
      });

      const rows = series.map((item) => {
        const value = Number(month[item.id]?.[key] || 0);
        const display = mode === 'count' ? `${value} work${value === 1 ? '' : 's'}` : formatMoney(value, dashboardData.currency);
        return `<div class="studio-sales-tip-row is-${item.className}"><i></i><span>${item.label}</span><b>${display}</b></div>`;
      }).join('');
      const total = series.reduce((sum, item) => sum + Number(month[item.id]?.[key] || 0), 0);
      const totalDisplay = mode === 'count' ? `${total} work${total === 1 ? '' : 's'}` : formatMoney(total, dashboardData.currency);
      tooltip.innerHTML = `<strong>${month.label} ${dashboardData.year}</strong>${rows}<div class="studio-sales-tip-total"><span>Total</span><span>${totalDisplay}</span></div>`;
      tooltip.hidden = false;

      requestAnimationFrame(() => {
        const hostWidth = chartHost.clientWidth;
        const tipWidth = tooltip.offsetWidth || 190;
        const pointerX = (xx / W) * hostWidth;
        const left = Math.max(4, Math.min(hostWidth - tipWidth - 4, pointerX - tipWidth / 2));
        tooltip.style.left = `${left}px`;
      });
    };

    const hit = svgNode('rect', {
      x: margin.left,
      y: margin.top,
      width: plotW,
      height: plotH,
      fill: 'transparent',
      tabindex: '0',
      'aria-label': 'Move across the chart to inspect a month',
    });
    hit.style.pointerEvents = 'all';
    hit.addEventListener('pointermove', (event) => {
      const bounds = svg.getBoundingClientRect();
      const px = ((event.clientX - bounds.left) / bounds.width) * W;
      const index = Math.max(0, Math.min(months.length - 1, Math.round((px - margin.left) / step)));
      showHover(index);
    });
    hit.addEventListener('pointerleave', () => {
      hoverGroup.replaceChildren();
      tooltip.hidden = true;
    });
    hit.addEventListener('focus', () => showHover(new Date().getMonth() < months.length ? new Date().getMonth() : months.length - 1));
    hit.addEventListener('blur', () => {
      hoverGroup.replaceChildren();
      tooltip.hidden = true;
    });
    svg.appendChild(hit);
    chartHost.prepend(svg);

    if (maximumRaw === 0) {
      const empty = document.createElement('div');
      empty.className = 'studio-sales-empty';
      empty.textContent = `No recorded artwork sales in ${dashboardData.year} yet.`;
      chartHost.appendChild(empty);
    }
  };

  // Turning a phone or resizing the window redraws the chart at its new width.
  let drawnWidth = chartHost ? chartHost.clientWidth : 0;
  let resizeTimer = 0;
  window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => {
      if (!chartHost || chartHost.clientWidth === drawnWidth) return;
      drawnWidth = chartHost.clientWidth;
      renderChart();
    }, 150);
  });

  const fillYears = (years, selected) => {
    if (!yearSelect) return;
    const values = Array.isArray(years) && years.length ? years : [selected];
    yearSelect.replaceChildren();
    values.forEach((year) => {
      const option = document.createElement('option');
      option.value = String(year);
      option.textContent = String(year);
      option.selected = Number(year) === Number(selected);
      yearSelect.appendChild(option);
    });
  };

  const loadDashboard = async (year = '') => {
    if (foot) foot.textContent = 'Reading your recorded sales…';
    moneyCard.setAttribute('aria-busy','true');
    for (const key of ['sales','pending','fees','net']) money[key].textContent = 'Loading…';
    try {
      const query = year ? `?year=${encodeURIComponent(year)}` : '';
      const response = await fetch(`studio-dashboard-data.php${query}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      if (!response.ok) throw new Error(`Dashboard data returned ${response.status}`);
      const data = await response.json();
      if (!data || data.error) throw new Error(data?.message || 'Dashboard data unavailable');
      dashboardData = data;
      fillYears(data.years, data.year);
      renderMoney();
      renderChart();
      if (foot) foot.textContent = 'Sales recorded in your studio. Shipping and tax are not counted as artwork sales.';
    } catch (error) {
      console.error('Studio dashboard:', error);
      for (const key of ['sales','pending','fees','net']) money[key].textContent = 'Unavailable';
      if (foot) foot.textContent = 'The sales chart could not be read just now. Nothing in your studio was changed.';
      const empty = document.createElement('div');
      empty.className = 'studio-sales-empty';
      empty.textContent = 'Sales figures are temporarily unavailable.';
      chartHost.querySelector('svg')?.remove();
      chartHost.querySelector('.studio-sales-empty')?.remove();
      chartHost.appendChild(empty);
    } finally {
      moneyCard.setAttribute('aria-busy','false');
    }
  };

  modeButtons.forEach((button) => {
    button.addEventListener('click', () => {
      mode = button.dataset.salesMode === 'count' ? 'count' : 'value';
      modeButtons.forEach((candidate) => candidate.setAttribute('aria-pressed', candidate === button ? 'true' : 'false'));
      renderChart();
    });
  });

  yearSelect?.addEventListener('change', () => loadDashboard(yearSelect.value));
  loadDashboard();
})();
