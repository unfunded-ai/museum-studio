(() => {
  const app = document.querySelector('[data-wall-view]');
  if (!app) return;

  // Visible words for the question before a work leaves the wall.
  // Asked in Studio's own popup, never the browser's (owner, 24 October 2026).
  const words = {
    removeTitle: 'Remove this work from the wall?',
    removeLine: 'You are about to remove "{title}" from this wall view. The artwork is kept and you can add it again.',
    removeAction: 'Remove from wall',
    thisArtwork: 'this artwork',
  };

  const stage = app.querySelector('[data-wall-stage]');
  const room = app.querySelector('[data-wall-room]');
  const placementLayer = app.querySelector('[data-wall-placements]');
  const calibrationSvg = app.querySelector('[data-wall-calibration]');
  const line = calibrationSvg.querySelector('line');
  const startMarker = calibrationSvg.querySelector('[data-point="start"]');
  const endMarker = calibrationSvg.querySelector('[data-point="end"]');
  const measurementInput = app.querySelector('[data-wall-measurement]');
  const unitInput = app.querySelector('[data-wall-unit]');
  const instruction = app.querySelector('[data-wall-instruction]');
  const saveForm = app.querySelector('[data-wall-save]');
  const artworks = JSON.parse(app.dataset.artworks || '[]');
  const artworkMap = new Map(artworks.map((artwork) => [Number(artwork.id), artwork]));
  let calibration = JSON.parse(app.dataset.calibration || 'null');
  let placements = JSON.parse(app.dataset.placements || '[]');
  if (!Array.isArray(placements)) placements = [];
  placements = placements.filter((placement) => artworkMap.has(Number(placement.artwork_id))).slice(0, 4);
  let pendingPoint = calibration && calibration.start && calibration.end ? 'complete' : 'start';

  const normalizedPointer = (event) => {
    const rect = stage.getBoundingClientRect();
    return {
      x: Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width)),
      y: Math.max(0, Math.min(1, (event.clientY - rect.top) / rect.height)),
    };
  };

  const conversion = (from, to) => {
    if (from === to) return 1;
    return from === 'in' && to === 'cm' ? 2.54 : 1 / 2.54;
  };

  const scalePixelsPerUnit = () => {
    if (!calibration || !calibration.start || !calibration.end) return 0;
    const measurement = Number(measurementInput.value);
    if (!(measurement > 0)) return 0;
    const rect = stage.getBoundingClientRect();
    const dx = (calibration.end.x - calibration.start.x) * rect.width;
    const dy = (calibration.end.y - calibration.start.y) * rect.height;
    return Math.hypot(dx, dy) / measurement;
  };

  const renderCalibration = () => {
    const rect = stage.getBoundingClientRect();
    calibrationSvg.setAttribute('viewBox', `0 0 ${rect.width} ${rect.height}`);
    if (!calibration || !calibration.start) {
      line.style.display = startMarker.style.display = endMarker.style.display = 'none';
      instruction.textContent = 'Click the first end of a distance you know.';
      return;
    }
    const start = { x: calibration.start.x * rect.width, y: calibration.start.y * rect.height };
    startMarker.style.display = '';
    startMarker.setAttribute('cx', start.x);
    startMarker.setAttribute('cy', start.y);
    startMarker.setAttribute('r', 6);
    if (!calibration.end) {
      line.style.display = endMarker.style.display = 'none';
      instruction.textContent = 'Now click the other end of that same distance.';
      return;
    }
    const end = { x: calibration.end.x * rect.width, y: calibration.end.y * rect.height };
    line.style.display = endMarker.style.display = '';
    line.setAttribute('x1', start.x); line.setAttribute('y1', start.y);
    line.setAttribute('x2', end.x); line.setAttribute('y2', end.y);
    endMarker.setAttribute('cx', end.x); endMarker.setAttribute('cy', end.y); endMarker.setAttribute('r', 6);
    instruction.textContent = scalePixelsPerUnit() > 0
      ? 'Scale set. Drag the artwork to position it.'
      : 'Enter the real distance between the two points.';
  };

  const syncToggleButtons = () => {
    const selected = new Set(placements.map((placement) => Number(placement.artwork_id)));
    app.querySelectorAll('[data-wall-toggle]').forEach((button) => {
      const active = selected.has(Number(button.dataset.wallToggle));
      button.classList.toggle('is-active', active);
      button.querySelector('[data-toggle-label]').textContent = active ? 'Remove' : 'Add';
      button.setAttribute('aria-pressed', String(active));
    });
  };

  const renderPlacements = () => {
    const pixelsPerUnit = scalePixelsPerUnit();
    const rect = stage.getBoundingClientRect();
    placementLayer.innerHTML = '';
    placements.forEach((placement) => {
      const artwork = artworkMap.get(Number(placement.artwork_id));
      if (!artwork) return;
      const unitScale = conversion(String(artwork.dimension_unit), unitInput.value);
      const width = Number(artwork.width) * unitScale * pixelsPerUnit;
      const height = Number(artwork.height) * unitScale * pixelsPerUnit;
      const element = document.createElement('button');
      element.type = 'button';
      element.className = 'wall-view-artwork';
      element.dataset.artworkId = artwork.id;
      element.setAttribute('aria-label', `Move ${artwork.title}`);
      element.style.width = `${Math.max(1, width)}px`;
      element.style.height = `${Math.max(1, height)}px`;
      element.style.left = `${placement.x * rect.width}px`;
      element.style.top = `${placement.y * rect.height}px`;
      element.style.visibility = pixelsPerUnit > 0 ? 'visible' : 'hidden';
      const image = document.createElement('img');
      image.src = artwork.primary_image;
      image.alt = artwork.title;
      image.draggable = false;
      element.append(image);
      placementLayer.append(element);

      element.addEventListener('pointerdown', (event) => {
        event.preventDefault();
        element.setPointerCapture(event.pointerId);
        const origin = { x: event.clientX, y: event.clientY, left: placement.x, top: placement.y };
        const move = (moveEvent) => {
          const widthFraction = element.offsetWidth / rect.width;
          const heightFraction = element.offsetHeight / rect.height;
          placement.x = Math.max(0, Math.min(1 - widthFraction, origin.left + (moveEvent.clientX - origin.x) / rect.width));
          placement.y = Math.max(0, Math.min(1 - heightFraction, origin.top + (moveEvent.clientY - origin.y) / rect.height));
          element.style.left = `${placement.x * rect.width}px`;
          element.style.top = `${placement.y * rect.height}px`;
        };
        const stop = () => {
          element.removeEventListener('pointermove', move);
          element.removeEventListener('pointerup', stop);
          element.removeEventListener('pointercancel', stop);
        };
        element.addEventListener('pointermove', move);
        element.addEventListener('pointerup', stop);
        element.addEventListener('pointercancel', stop);
      });
    });
    syncToggleButtons();
  };

  const render = () => { renderCalibration(); renderPlacements(); };

  stage.addEventListener('click', (event) => {
    if (event.target.closest('.wall-view-artwork') || pendingPoint === 'complete') return;
    const point = normalizedPointer(event);
    if (pendingPoint === 'start') {
      calibration = { start: point };
      pendingPoint = 'end';
    } else {
      calibration.end = point;
      pendingPoint = 'complete';
    }
    render();
  });

  app.querySelector('[data-wall-reset]').addEventListener('click', () => {
    calibration = null;
    pendingPoint = 'start';
    render();
  });

  app.querySelectorAll('[data-wall-toggle]').forEach((button) => {
    button.addEventListener('click', async () => {
      const artworkId = Number(button.dataset.wallToggle);
      let index = placements.findIndex((placement) => Number(placement.artwork_id) === artworkId);
      if (index >= 0) {
        // Without Studio's popup nothing is asked and nothing is removed.
        if (typeof window.museumConfirm !== 'function') return;
        const title = artworkMap.get(artworkId)?.title || words.thisArtwork;
        const yes = await window.museumConfirm({ title: words.removeTitle, lines: [words.removeLine.replace('{title}', title)], action: words.removeAction });
        if (!yes) return;
        index = placements.findIndex((placement) => Number(placement.artwork_id) === artworkId);
        if (index < 0) return;
        placements.splice(index, 1);
      }
      else if (placements.length < 4) placements.push({ artwork_id: artworkId, x: 0.38 + placements.length * 0.03, y: 0.3 + placements.length * 0.03 });
      else instruction.textContent = 'Remove one work before adding another. Four is the maximum.';
      renderPlacements();
    });
  });

  measurementInput.addEventListener('input', render);
  unitInput.addEventListener('change', render);
  saveForm.addEventListener('submit', (event) => {
    if (!calibration || !calibration.start || !calibration.end || !(Number(measurementInput.value) > 0) || placements.length === 0) {
      event.preventDefault();
      instruction.textContent = 'Set the scale and place at least one artwork before saving.';
      instruction.scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    saveForm.querySelector('[data-save-measurement]').value = measurementInput.value;
    saveForm.querySelector('[data-save-unit]').value = unitInput.value;
    saveForm.querySelector('[data-save-calibration]').value = JSON.stringify(calibration);
    saveForm.querySelector('[data-save-placements]').value = JSON.stringify(placements);
  });

  const ensurePrimaryPlacement = () => {
    if (placements.length === 0) placements.push({ artwork_id: Number(app.dataset.primaryArtwork), x: 0.4, y: 0.3 });
  };
  room.addEventListener('load', () => { ensurePrimaryPlacement(); render(); });
  if (room.complete) { ensurePrimaryPlacement(); render(); }
  new ResizeObserver(render).observe(stage);
})();
