(function () {
  const cfg = window.moduvanMapConfig || { restRoot: '/wp-json/moduvan/v1' };

  document.addEventListener('DOMContentLoaded', async () => {
    const root = document.querySelector('[data-mv-realizacje-root]');
    if (!root) {
      return;
    }

    const mapPanelEl = root.querySelector('[data-mv-map-panel]');
    const mapEl = root.querySelector('[data-mv-leaflet-map]');
    const toggleMapBtn = root.querySelector('[data-mv-toggle-map]');
    const citySelect = root.querySelector('[data-mv-filter-city]');
    const modelInput = root.querySelector('[data-mv-filter-model]');
    const sizeButtons = Array.from(root.querySelectorAll('[data-mv-filter-size]'));
    const countEl = root.querySelector('[data-mv-results-count]');
    const resetBtn = root.querySelector('[data-mv-filter-reset]');
    const emptyStateEl = root.querySelector('[data-mv-empty-state]');
    const emptyResetBtn = root.querySelector('[data-mv-empty-reset]');
    const errorEl = root.querySelector('[data-mv-map-error]');
    const errorTextEl = root.querySelector('[data-mv-map-error-text]');
    const retryBtn = root.querySelector('[data-mv-map-retry]');
    const listEl = root.querySelector('[data-mv-project-list]');

    const totalInitial = listEl ? listEl.querySelectorAll('.mv-project-card').length : 0;
    let activeSize = '';
    let activeReqId = 0;
    let activeController = null;
    let searchTimer = null;
    let map = null;
    let markersLayer = null;
    let lastBounds = [];
    const markersById = new Map();

    if (mapEl && typeof window.L !== 'undefined') {
      map = window.L.map(mapEl).setView([51.9194, 19.1451], 6);
      window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap contributors',
        maxZoom: 18,
      }).addTo(map);
      markersLayer = window.L.layerGroup().addTo(map);
    }

    function createPinIcon(isActive) {
      if (typeof window.L === 'undefined') {
        return undefined;
      }
      return window.L.divIcon({
        className: `mv-map-pin-wrap${isActive ? ' is-active' : ''}`,
        html: '<span class="mv-map-pin"><span class="mv-map-pin__dot"></span></span>',
        iconSize: [28, 36],
        iconAnchor: [14, 34],
        popupAnchor: [0, -32],
      });
    }

    function setMobileMapOpen(open) {
      if (mapPanelEl) {
        mapPanelEl.classList.toggle('is-mobile-open', Boolean(open));
      }
      if (toggleMapBtn) {
        toggleMapBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggleMapBtn.textContent = open ? 'Ukryj mapę' : 'Pokaż na mapie';
      }
      if (open && map) {
        window.setTimeout(() => {
          map.invalidateSize();
          if (lastBounds.length > 0) {
            map.fitBounds(lastBounds, { padding: [36, 36], maxZoom: 11 });
          }
        }, 60);
      }
    }

    function setErrorState(message) {
      if (!errorEl) {
        return;
      }
      if (!message) {
        errorEl.hidden = true;
        if (errorTextEl) {
          errorTextEl.textContent = '';
        }
        return;
      }
      if (errorTextEl) {
        errorTextEl.textContent = message;
      }
      errorEl.hidden = false;
    }

    function updateFilterUi(shownCount) {
      const hasFilters = Boolean(activeSize || (citySelect && citySelect.value) || (modelInput && modelInput.value.trim()));
      if (countEl) {
        const denom = Math.max(totalInitial, shownCount);
        countEl.textContent = `${shownCount} z ${denom} realizacji`;
      }
      if (resetBtn) {
        resetBtn.hidden = !hasFilters;
      }
      if (emptyStateEl) {
        emptyStateEl.hidden = shownCount > 0;
      }
      if (listEl) {
        listEl.hidden = shownCount === 0;
      }
    }

    function syncSizePills() {
      sizeButtons.forEach((btn) => {
        const isActive = (btn.dataset.mvFilterSize || '') === activeSize;
        btn.classList.toggle('is-active', isActive);
        btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });
    }

    function highlightMarker(activeId) {
      markersById.forEach((marker, id) => {
        if (typeof marker.setIcon === 'function') {
          marker.setIcon(createPinIcon(String(id) === String(activeId)));
        }
      });
    }

    async function loadAndRender() {
      const city = citySelect ? citySelect.value : '';
      const model = modelInput ? modelInput.value.trim() : '';
      const qs = new URLSearchParams();
      if (city) {
        qs.set('miasto', city);
      }
      if (activeSize) {
        qs.set('rozmiar', activeSize);
      }
      if (model) {
        qs.set('model', model);
      }

      if (activeController) {
        activeController.abort();
      }
      const reqId = ++activeReqId;
      activeController = typeof AbortController !== 'undefined' ? new AbortController() : null;

      setErrorState('');
      if (listEl) {
        listEl.setAttribute('aria-busy', 'true');
      }

      try {
        const fetchOpts = activeController ? { signal: activeController.signal } : {};
        const resp = await fetch(`${cfg.restRoot}/realizacje?${qs.toString()}`, fetchOpts);
        if (!resp.ok) {
          throw new Error(`HTTP ${resp.status}`);
        }
        const data = await resp.json();
        if (reqId !== activeReqId) {
          return;
        }
        const items = data.items || [];

        updateFilterUi(items.length);

        if (markersLayer && map) {
          markersLayer.clearLayers();
          markersById.clear();
          const bounds = [];
          items.forEach((item) => {
            if (
              !item.has_coordinates ||
              typeof item.gps_lat !== 'number' ||
              typeof item.gps_lng !== 'number' ||
              !Number.isFinite(item.gps_lat) ||
              !Number.isFinite(item.gps_lng)
            ) {
              return;
            }
            const areaText = Number(item.powierzchnia_m2) > 0
              ? ` &middot; ${Number(item.powierzchnia_m2).toFixed(1).replace('.', ',')} m²`
              : '';
            const marker = window.L.marker([item.gps_lat, item.gps_lng], {
              icon: createPinIcon(false),
            });
            marker.bindPopup(
              `<div class="mv-map-popup">` +
                `<strong>${escapeHtml(item.title)}</strong>` +
                `<p>${escapeHtml(item.miasto)} &middot; ${escapeHtml(item.model_vana)}${areaText}</p>` +
                `<p class="mv-map-popup__note">Lokalizacja poglądowa</p>` +
                `<div class="mv-map-popup__links">` +
                  `<a href="${escapeHtml(item.permalink)}">Zobacz realizację &rarr;</a>` +
                `</div>` +
              `</div>`
            );
            marker.on('click', () => highlightMarker(item.id));
            marker.addTo(markersLayer);
            markersById.set(String(item.id), marker);
            bounds.push([item.gps_lat, item.gps_lng]);
          });
          lastBounds = bounds;
          if (bounds.length > 0) {
            map.fitBounds(bounds, { padding: [36, 36], maxZoom: 11 });
          } else {
            map.setView([51.9194, 19.1451], 6);
          }
        }

        if (listEl) {
          listEl.innerHTML = items
            .map((item) => {
              const badgeHtml = item.rozmiar
                ? `<span class="mv-project-card__badge mv-mono">${escapeHtml(item.rozmiar)}</span>`
                : '';
              const imgHtml = item.thumbnail
                ? `<a class="mv-project-card__media" href="${escapeHtml(item.permalink)}">` +
                    `<img class="mv-project-card__img" src="${escapeHtml(item.thumbnail)}" alt="${escapeHtml(item.title)}" loading="lazy">` +
                    badgeHtml +
                  `</a>`
                : '';
              const metaParts = [];
              if (item.miasto) {
                metaParts.push(`<span>${escapeHtml(item.miasto)}</span>`);
              }
              if (item.model_vana) {
                metaParts.push(`<span>${escapeHtml(item.model_vana)}</span>`);
              }
              if (Number(item.powierzchnia_m2) > 0) {
                metaParts.push(`<span class="mv-tabular">${Number(item.powierzchnia_m2).toFixed(1).replace('.', ',')} m²</span>`);
              }
              if (item.czas_montazu) {
                metaParts.push(`<span>${escapeHtml(item.czas_montazu)}</span>`);
              }
              const excerptHtml = item.excerpt
                ? `<p class="mv-project-card__excerpt">${escapeHtml(item.excerpt)}</p>`
                : '';
              const pinBtnHtml = item.has_coordinates
                ? `<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-focus-pin="${escapeHtml(String(item.id))}">Na mapie</button>`
                : '';
              return `
                <article class="mv-project-card" data-project-id="${escapeHtml(String(item.id))}">
                  ${imgHtml}
                  <div class="mv-project-card__body">
                    <h3><a href="${escapeHtml(item.permalink)}">${escapeHtml(item.title)}</a></h3>
                    <p class="mv-project-card__meta">${metaParts.join('')}</p>
                    ${excerptHtml}
                    <div class="mv-project-card__actions">
                      <a class="mv-btn mv-btn--primary mv-btn--sm" href="${escapeHtml(item.permalink)}">Zobacz realizację</a>
                      ${pinBtnHtml}
                    </div>
                  </div>
                </article>
              `;
            })
            .join('');
        }
      } catch (err) {
        if (err && err.name === 'AbortError') {
          return;
        }
        setErrorState('Nie udało się pobrać listy realizacji. Spróbuj ponownie.');
      } finally {
        if (listEl && reqId === activeReqId) {
          listEl.removeAttribute('aria-busy');
        }
      }
    }

    function resetFilters() {
      activeSize = '';
      syncSizePills();
      if (citySelect) {
        citySelect.value = '';
      }
      if (modelInput) {
        modelInput.value = '';
      }
      loadAndRender();
    }

    if (toggleMapBtn) {
      toggleMapBtn.addEventListener('click', () => {
        const isOpen = mapPanelEl && mapPanelEl.classList.contains('is-mobile-open');
        setMobileMapOpen(!isOpen);
      });
    }

    if (retryBtn) {
      retryBtn.addEventListener('click', () => {
        loadAndRender();
      });
    }

    sizeButtons.forEach((btn) => {
      btn.addEventListener('click', () => {
        activeSize = btn.dataset.mvFilterSize || '';
        syncSizePills();
        loadAndRender();
      });
    });

    if (citySelect) {
      citySelect.addEventListener('change', () => {
        loadAndRender();
        if (typeof window.moduvanTrack === 'function') {
          window.moduvanTrack('realizacje_map_filtered', { miasto: citySelect.value });
        }
      });
    }

    if (modelInput) {
      modelInput.addEventListener('input', () => {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(loadAndRender, 220);
      });
    }

    if (resetBtn) {
      resetBtn.addEventListener('click', resetFilters);
    }
    if (emptyResetBtn) {
      emptyResetBtn.addEventListener('click', resetFilters);
    }

    if (listEl) {
      listEl.addEventListener('click', (e) => {
        const focusBtn = e.target.closest('[data-mv-focus-pin]');
        if (!focusBtn) {
          return;
        }
        const id = focusBtn.dataset.mvFocusPin;
        const marker = markersById.get(String(id));
        if (!marker || !map) {
          return;
        }

        const isHiddenOnMobile = mapPanelEl && window.getComputedStyle(mapPanelEl).display === 'none';
        if (isHiddenOnMobile) {
          setMobileMapOpen(true);
        }

        window.setTimeout(() => {
          map.invalidateSize();
          if (mapPanelEl) {
            mapPanelEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
          } else if (mapEl) {
            mapEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          highlightMarker(id);
          map.setView(marker.getLatLng(), 10, { animate: true });
          window.setTimeout(() => marker.openPopup(), 260);
        }, isHiddenOnMobile ? 80 : 0);
      });
    }

    syncSizePills();
    loadAndRender();
  });

  function escapeHtml(text) {
    return String(text || '')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;');
  }
})();
