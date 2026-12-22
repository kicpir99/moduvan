(function () {
  const config = window.moduvanShopConfig || { restRoot: '/wp-json/moduvan/v1' };

  function initAreaCalculators() {
    document.querySelectorAll('[data-mv-area-calc]').forEach((box) => {
      const input = box.querySelector('[data-mv-area-input]');
      const resultEl = box.querySelector('[data-mv-area-result]');
      const packArea = parseFloat(box.dataset.packArea || '2.5');
      const packPrice = parseFloat(box.dataset.packPrice || '0');
      const form = box.closest('form.cart');
      const qtyInput = form ? form.querySelector('input.qty') : null;

      if (!input || !resultEl || !(packArea > 0)) {
        return;
      }

      const update = () => {
        const raw = parseFloat(String(input.value || '').replace(',', '.'));
        if (!Number.isFinite(raw) || raw <= 0) {
          resultEl.textContent = 'Podaj dodatnią powierzchnię w m².';
          resultEl.classList.remove('is-error');
          return;
        }
        const packs = Math.max(1, Math.ceil((raw / packArea) - 1e-9));
        const maxPacksAttr = box.dataset.maxPacks ? parseInt(box.dataset.maxPacks, 10) : null;
        if (Number.isFinite(maxPacksAttr) && maxPacksAttr >= 0 && packs > maxPacksAttr) {
          const maxM2 = (maxPacksAttr * packArea).toFixed(1).replace('.', ',');
          resultEl.textContent = `Dostępny zapas to ${maxPacksAttr} paczek (maks. ${maxM2} m²).`;
          resultEl.classList.add('is-error');
          return;
        }
        resultEl.classList.remove('is-error');

        const covered = (packs * packArea).toFixed(1).replace('.', ',');
        const total = new Intl.NumberFormat('pl-PL', {
          minimumFractionDigits: 2,
          maximumFractionDigits: 2,
        }).format(packs * packPrice);

        if (qtyInput) {
          qtyInput.value = String(packs);
          qtyInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        resultEl.innerHTML = `Potrzebna liczba paczek: <strong>${packs}</strong> (pokrywa ${covered} m², cena ${total} zł)`;
      };

      const presetButtons = Array.from(box.querySelectorAll('[data-mv-area-preset]'));
      presetButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
          const val = btn.dataset.mvAreaPreset || '';
          if (!val) {
            return;
          }
          input.value = val;
          presetButtons.forEach((other) => other.classList.toggle('is-active', other === btn));
          update();
        });
      });

      input.addEventListener('input', () => {
        presetButtons.forEach((btn) => btn.classList.toggle('is-active', btn.dataset.mvAreaPreset === String(input.value).trim()));
        update();
      });
      update();
    });
  }

  function initCartAreaEditors() {
    document.addEventListener('input', (e) => {
      const areaInput = e.target.closest('[data-mv-cart-area-input]');
      if (!areaInput) {
        return;
      }

      const packArea = parseFloat(areaInput.dataset.packArea || '2.5');
      if (!(packArea > 0)) {
        return;
      }

      const row = areaInput.closest('tr') || areaInput.closest('.cart_item');
      const qtyInput = row ? row.querySelector('input.qty') : null;
      const hintEl = row ? row.querySelector('[data-mv-cart-area-hint]') : null;
      const raw = parseFloat(String(areaInput.value || '').replace(',', '.'));
      if (!Number.isFinite(raw) || raw <= 0) {
        areaInput.dataset.mvAreaOverStock = '1';
        if (hintEl) {
          hintEl.textContent = 'Podaj dodatni metraż';
          hintEl.classList.add('is-error');
        }
        return;
      }

      const packs = Math.max(1, Math.ceil((raw / packArea) - 1e-9));
      const dataMax = areaInput.dataset.maxPacks ? parseInt(areaInput.dataset.maxPacks, 10) : NaN;
      const qtyMax = qtyInput && qtyInput.getAttribute('max') ? parseInt(qtyInput.getAttribute('max'), 10) : NaN;
      const maxPacks = Number.isFinite(dataMax) ? dataMax : (Number.isFinite(qtyMax) ? qtyMax : null);

      if (maxPacks !== null && maxPacks >= 0 && packs > maxPacks) {
        const maxM2 = (maxPacks * packArea).toFixed(1).replace('.', ',');
        areaInput.dataset.mvAreaOverStock = '1';
        if (hintEl) {
          hintEl.textContent = `Maks. zapas: ${maxPacks} szt. (${maxM2} m²) — zachowano poprzednią ilość`;
          hintEl.classList.add('is-error');
        }
        return;
      }

      areaInput.dataset.mvAreaOverStock = '';
      if (hintEl) {
        hintEl.classList.remove('is-error');
      }

      const covered = (packs * packArea).toFixed(1).replace('.', ',');
      if (qtyInput && String(qtyInput.value) !== String(packs)) {
        qtyInput.value = String(packs);
        qtyInput.dispatchEvent(new Event('change', { bubbles: true }));
      }
      const cartForm = areaInput.closest('form.woocommerce-cart-form');
      const updateBtn = cartForm ? cartForm.querySelector('[name="update_cart"]') : null;
      if (updateBtn) {
        updateBtn.disabled = false;
        updateBtn.removeAttribute('aria-disabled');
      }
      if (hintEl) {
        const maxNote = maxPacks !== null ? ` · maks. ${(maxPacks * packArea).toFixed(1).replace('.', ',')} m²` : '';
        hintEl.textContent = `= ${covered} m² (${packs} szt.)${maxNote}`;
      }
    });

    document.addEventListener('change', (e) => {
      const qtyInput = e.target.closest('input.qty');
      if (!qtyInput) {
        return;
      }

      const row = qtyInput.closest('tr') || qtyInput.closest('.cart_item');
      const areaInput = row ? row.querySelector('[data-mv-cart-area-input]') : null;
      const hintEl = row ? row.querySelector('[data-mv-cart-area-hint]') : null;
      if (!areaInput) {
        return;
      }

      const packArea = parseFloat(areaInput.dataset.packArea || '2.5');
      const packs = Math.max(1, parseInt(String(qtyInput.value || '1'), 10) || 1);
      const coveredVal = Math.round(packs * packArea * 100) / 100;
      const coveredStr = coveredVal.toFixed(1).replace('.', ',');

      const curArea = parseFloat(String(areaInput.value || '').replace(',', '.'));
      const curPacks = Number.isFinite(curArea) && curArea > 0 ? Math.max(1, Math.ceil((curArea / packArea) - 1e-9)) : 0;
      if (curPacks !== packs) {
        areaInput.value = String(coveredVal);
      }
      areaInput.dataset.mvAreaOverStock = '';
      if (hintEl) {
        hintEl.classList.remove('is-error');
        const dataMax = areaInput.dataset.maxPacks ? parseInt(areaInput.dataset.maxPacks, 10) : NaN;
        const maxNote = Number.isFinite(dataMax) ? ` · maks. ${(dataMax * packArea).toFixed(1).replace('.', ',')} m²` : '';
        hintEl.textContent = `= ${coveredStr} m² (${packs} szt.)${maxNote}`;
      }
    });
  }

  function initNipLookups() {
    document.addEventListener('click', async (e) => {
      const btn = e.target.closest('[data-mv-nip-lookup]');
      if (!btn) {
        return;
      }

      const widget = btn.closest('[data-mv-nip-widget]') || document;
      const prefix = widget.dataset ? (widget.dataset.targetPrefix || 'billing_') : 'billing_';
      const nipInput = document.getElementById(`${prefix}nip`) || widget.querySelector('input[name="nip"]');
      const statusEl = widget.querySelector('[data-mv-nip-status]');

      if (!nipInput) {
        return;
      }

      const nipValue = String(nipInput.value || '').trim();
      if (!nipValue) {
        if (statusEl) {
          statusEl.textContent = 'Wpisz numer NIP przed pobraniem danych.';
          statusEl.className = 'mv-nip-status is-error';
        }
        return;
      }

      btn.disabled = true;
      btn.classList.add('is-loading');
      if (statusEl) {
        statusEl.textContent = 'Sprawdzanie numeru NIP...';
        statusEl.className = 'mv-nip-status';
      }

      try {
        const resp = await fetch(`${config.restRoot}/b2b/nip?nip=${encodeURIComponent(nipValue)}`);
        const data = await resp.json();

        if (!resp.ok || !data.valid_checksum) {
          if (statusEl) {
            statusEl.textContent = data.message || 'Nieprawidłowy numer NIP.';
            statusEl.className = 'mv-nip-status is-error';
          }
          return;
        }

        nipInput.value = data.nip || nipValue;
        if (data.found) {
          fillField(`${prefix}company`, data.name);
          if (prefix === 'b2b_') {
            fillField('b2b_address_1', data.address_raw);
          } else {
            fillField(`${prefix}address_1`, data.street || data.address_raw);
            fillField(`${prefix}postcode`, data.postcode);
            fillField(`${prefix}city`, data.city);
          }
          if (statusEl) {
            statusEl.textContent = `Pobrano dane firmy (źródło: ${data.source}, ${data.status_vat || 'podmiot aktywny'}).`;
            statusEl.className = 'mv-nip-status is-ok';
          }
        } else if (statusEl) {
          statusEl.textContent = data.message || 'Suma kontrolna NIP poprawna.';
          statusEl.className = 'mv-nip-status';
        }
      } catch (_err) {
        if (statusEl) {
          statusEl.textContent = 'Błąd połączenia z usługą sprawdzania NIP.';
          statusEl.className = 'mv-nip-status is-error';
        }
      } finally {
        btn.disabled = false;
        btn.classList.remove('is-loading');
      }
    });
  }

  function fillField(id, value) {
    if (!value) {
      return;
    }
    const el = document.getElementById(id);
    if (el) {
      el.value = value;
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function initB2BForms() {
    const formatPln = (amount) =>
      `${new Intl.NumberFormat('pl-PL', { maximumFractionDigits: 0 }).format(Math.round(amount))} zł`;

    function parseStrictFleetSize(raw) {
      const str = String(raw || '').trim();
      if (!/^\d+$/.test(str)) {
        return null;
      }
      const val = parseInt(str, 10);
      return val >= 1 && val <= 100 ? val : null;
    }

    function computeFleetEstimate(unitPrice, rawCount) {
      const parsed = parseStrictFleetSize(rawCount);
      const count = parsed !== null ? parsed : Math.max(1, Math.min(100, parseInt(String(rawCount || '1'), 10) || 1));
      if (count >= 10) {
        return {
          count,
          discountPct: 0,
          tierLabel: 'Wycena indywidualna (10+ szt.)',
          individualQuote: true,
          catalogTotal: unitPrice * count,
          savings: 0,
          estimatedGross: null,
          estimatedNet: null,
        };
      }
      let discountPct = 0;
      let tierLabel = 'Cena katalogowa (1–2 szt.)';
      if (count >= 5) {
        discountPct = 8;
        tierLabel = 'Rabat flotowy 8% (5–9 szt.)';
      } else if (count >= 3) {
        discountPct = 5;
        tierLabel = 'Rabat flotowy 5% (3–4 szt.)';
      }
      const catalogTotal = unitPrice * count;
      const estimatedGross = Math.round((catalogTotal * (100 - discountPct)) / 100);
      const savings = catalogTotal - estimatedGross;
      const estimatedNet = Math.round(estimatedGross / 1.23);
      return { count, discountPct, tierLabel, individualQuote: false, catalogTotal, savings, estimatedGross, estimatedNet };
    }

    document.querySelectorAll('[data-mv-b2b-form]').forEach((form) => {
      const section = form.closest('[data-mv-b2b-section]') || document;
      const uploadRow = form.querySelector('[data-mv-upload-row]');
      const fileInput = form.querySelector('input[name="blueprint_file"]');
      const errorBox = form.querySelector('[data-mv-b2b-error]');
      const successBox = form.querySelector('[data-mv-b2b-success]');
      const submitBtn = form.querySelector('[data-mv-b2b-submit]');
      const nipStatusEl = form.querySelector('[data-mv-nip-status]');
      const fleetInput = form.querySelector('[data-mv-fleet-size]');
      const fleetClassSelect = form.querySelector('[data-mv-fleet-class]');
      const unitPrice = Math.max(0, parseInt(form.dataset.unitPrice || '0', 10) || 0);
      const attachedVan = (form.querySelector('input[name="van_size"]') || {}).value || '';
      const attachedMods = ((form.querySelector('input[name="modules"]') || {}).value || '').split(',').filter(Boolean);

      const countEl = section.querySelector('[data-mv-fleet-count]');
      const tierEl = section.querySelector('[data-mv-fleet-tier]');
      const savingsEl = section.querySelector('[data-mv-fleet-savings]');
      const grossEl = section.querySelector('[data-mv-fleet-gross]');
      const netEl = section.querySelector('[data-mv-fleet-net]');
      const catalogRowEl = section.querySelector('[data-mv-fleet-catalog-row]');
      const catalogValEl = section.querySelector('[data-mv-fleet-catalog]');
      const mobileCountEl = form.querySelector('[data-mv-mobile-fleet-count]');
      const mobileLayoutEl = form.querySelector('[data-mv-mobile-fleet-layout]');
      const mobilePriceEl = form.querySelector('[data-mv-mobile-fleet-price]');

      function clearFieldErrors() {
        form.querySelectorAll('[data-mv-field-error]').forEach((el) => {
          el.textContent = '';
          el.hidden = true;
          const wrap = el.closest('.mv-field');
          if (wrap) {
            wrap.classList.remove('has-error');
          }
        });
      }

      function applyFieldErrors(fieldErrors) {
        if (!fieldErrors || typeof fieldErrors !== 'object') {
          return;
        }
        Object.entries(fieldErrors).forEach(([field, msg]) => {
          const errEl = form.querySelector(`[data-mv-field-error="${field}"]`);
          if (errEl) {
            errEl.textContent = String(msg || '');
            errEl.hidden = !msg;
            const wrap = errEl.closest('.mv-field');
            if (wrap) {
              wrap.classList.toggle('has-error', Boolean(msg));
            }
          }
        });
      }

      function syncChoiceUi() {
        const checkedRadio = form.querySelector('input[name="blueprint_mode"]:checked');
        const mode = checkedRadio ? checkedRadio.value : 'demo';
        form.querySelectorAll('input[name="blueprint_mode"]').forEach((r) => {
          const label = r.closest('.mv-choice');
          if (label) {
            label.classList.toggle('is-selected', r.checked);
          }
        });
        if (uploadRow) {
          uploadRow.hidden = mode !== 'upload';
        }
      }

      function updateFleetEstimate() {
        const est = computeFleetEstimate(unitPrice, fleetInput ? fleetInput.value : 1);
        if (countEl) {
          countEl.textContent = `${est.count} szt.`;
        }
        if (tierEl) {
          tierEl.textContent = est.tierLabel;
        }
        if (unitPrice > 0) {
          if (savingsEl) {
            savingsEl.textContent = est.individualQuote
              ? 'Indywidualny'
              : est.savings > 0
                ? `−${formatPln(est.savings)}`
                : '0 zł';
          }
          if (grossEl) {
            grossEl.textContent = est.individualQuote ? 'Do uzgodnienia' : formatPln(est.estimatedGross);
          }
          if (netEl) {
            netEl.textContent = est.individualQuote ? 'Do uzgodnienia' : formatPln(est.estimatedNet);
          }
          if (catalogRowEl && catalogValEl) {
            catalogRowEl.hidden = !est.individualQuote;
            catalogValEl.textContent = `${formatPln(est.catalogTotal)} brutto`;
          }
        }
        if (mobileCountEl) {
          mobileCountEl.textContent = `${est.count} szt.`;
        }
        if (mobileLayoutEl) {
          mobileLayoutEl.textContent = unitPrice > 0 && attachedVan
            ? `${attachedVan} · ${attachedMods.length} mod.`
            : `Klasa ${(fleetClassSelect && fleetClassSelect.value) || 'L1'}`;
        }
        if (mobilePriceEl) {
          mobilePriceEl.textContent = est.individualQuote
            ? 'Do uzgodnienia'
            : unitPrice > 0
              ? `${formatPln(est.estimatedGross)} brutto`
              : est.tierLabel;
        }
      }

      if (fleetInput) {
        fleetInput.addEventListener('input', updateFleetEstimate);
        fleetInput.addEventListener('change', updateFleetEstimate);
      }
      if (fleetClassSelect) {
        fleetClassSelect.addEventListener('change', updateFleetEstimate);
      }

      form.addEventListener('change', (e) => {
        if (e.target && e.target.name === 'blueprint_mode') {
          syncChoiceUi();
        }
      });

      syncChoiceUi();
      updateFleetEstimate();

      function showAlert(box, message) {
        if (!box) {
          return;
        }
        box.hidden = false;
        box.textContent = message;
        if (typeof box.scrollIntoView === 'function') {
          box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        if (typeof box.focus === 'function') {
          box.focus({ preventScroll: true });
        }
      }

      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        clearFieldErrors();
        if (errorBox) {
          errorBox.hidden = true;
          errorBox.textContent = '';
        }
        if (successBox) {
          successBox.hidden = true;
          successBox.textContent = '';
        }

        const localErrors = {};
        const parsedFleet = parseStrictFleetSize(fleetInput ? fleetInput.value : '');
        if (parsedFleet === null) {
          localErrors.fleet_size = 'Podaj całkowitą liczbę pojazdów od 1 do 100.';
        }

        const checkedMode = form.querySelector('input[name="blueprint_mode"]:checked');
        if (checkedMode && checkedMode.value === 'upload') {
          const pickedFile = fileInput && fileInput.files ? fileInput.files[0] : null;
          if (!pickedFile) {
            localErrors.blueprint_file = 'Dodaj plik PDF, PNG lub JPG (maks. 2 MB) albo wybierz opcję bez wgrywania pliku.';
          } else if (pickedFile.size > 2097152) {
            localErrors.blueprint_file = 'Maksymalny rozmiar pliku rzutu to 2 MB.';
          }
        }

        if (Object.keys(localErrors).length > 0) {
          applyFieldErrors(localErrors);
          showAlert(errorBox, Object.values(localErrors)[0]);
          return;
        }

        if (submitBtn) {
          submitBtn.disabled = true;
          submitBtn.classList.add('is-loading');
        }

        try {
          const formData = new FormData(form);
          const resp = await fetch(`${config.restRoot}/b2b/quote`, {
            method: 'POST',
            body: formData,
          });
          const data = await resp.json();

          if (!resp.ok || !data.submitted) {
            if (data && data.field_errors) {
              applyFieldErrors(data.field_errors);
            }
            showAlert(errorBox, data.message || 'Nie udało się zapisać zapytania B2B.');
            return;
          }

          showAlert(successBox, data.message || 'Zapytanie B2B zostało zapisane.');
          form.reset();
          syncChoiceUi();
          if (nipStatusEl) {
            nipStatusEl.textContent = '';
            nipStatusEl.className = 'mv-nip-status';
          }
          updateFleetEstimate();
        } catch (_err) {
          showAlert(errorBox, 'Błąd połączenia podczas wysyłania formularza B2B.');
        } finally {
          if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.classList.remove('is-loading');
          }
        }
      });
    });
  }

  function initShopCategoryPjax() {
    if (!document.querySelector('.mv-shop-bar') || !document.querySelector('main#main')) {
      return;
    }

    const pageCache = new Map();
    let activeController = null;
    const reducedMotion =
      typeof window.matchMedia === 'function' &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (window.history && window.history.replaceState) {
      window.history.replaceState({ mvShopUrl: window.location.href }, '', window.location.href);
    }

    function parseAndSwap(html, targetUrl, pushHistory) {
      const parsed = new DOMParser().parseFromString(html, 'text/html');
      const nextMain = parsed.querySelector('main#main');
      const curMain = document.querySelector('main#main');
      if (!nextMain || !curMain) {
        window.location.href = targetUrl;
        return;
      }

      if (parsed.title) {
        document.title = parsed.title;
      }

      const curHeroTitle = document.querySelector('.product-archive-title');
      const nextHeroTitle = parsed.querySelector('.product-archive-title');
      if (curHeroTitle && nextHeroTitle) {
        curHeroTitle.innerHTML = nextHeroTitle.innerHTML;
      }

      curMain.innerHTML = nextMain.innerHTML;
      curMain.classList.remove('is-mv-loading');
      curMain.removeAttribute('aria-busy');

      const grid = curMain.querySelector('ul.products');
      if (grid && !reducedMotion) {
        grid.classList.remove('is-mv-swapped');
        void grid.offsetWidth;
        grid.classList.add('is-mv-swapped');
      }

      if (pushHistory && window.history && window.history.pushState) {
        window.history.pushState({ mvShopUrl: targetUrl }, '', targetUrl);
      }
    }

    async function loadShopUrl(targetUrl, pushHistory = true) {
      const curMain = document.querySelector('main#main');
      if (!curMain) {
        window.location.href = targetUrl;
        return;
      }

      if (pageCache.has(targetUrl)) {
        parseAndSwap(pageCache.get(targetUrl), targetUrl, pushHistory);
        return;
      }

      if (activeController) {
        activeController.abort();
      }
      activeController = typeof AbortController === 'function' ? new AbortController() : null;

      curMain.classList.add('is-mv-loading');
      curMain.setAttribute('aria-busy', 'true');

      try {
        const resp = await fetch(targetUrl, {
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          signal: activeController ? activeController.signal : undefined,
        });
        if (!resp.ok) {
          throw new Error(`HTTP ${resp.status}`);
        }
        const html = await resp.text();
        pageCache.set(targetUrl, html);
        parseAndSwap(html, targetUrl, pushHistory);
      } catch (err) {
        if (err && err.name === 'AbortError') {
          return;
        }
        curMain.classList.remove('is-mv-loading');
        curMain.removeAttribute('aria-busy');
        window.location.href = targetUrl;
      }
    }

    document.addEventListener('click', (e) => {
      const link = e.target instanceof Element ? e.target.closest('.mv-shop-cat-pill') : null;
      if (!link) {
        return;
      }
      if (
        e.defaultPrevented ||
        e.button !== 0 ||
        e.metaKey ||
        e.ctrlKey ||
        e.shiftKey ||
        e.altKey
      ) {
        return;
      }

      let dest;
      try {
        dest = new URL(link.href, window.location.href);
      } catch (_err) {
        return;
      }
      if (dest.origin !== window.location.origin) {
        return;
      }

      e.preventDefault();
      if (dest.href === window.location.href) {
        return;
      }
      loadShopUrl(dest.href, true);
    });

    document.addEventListener(
      'change',
      (e) => {
        const select = e.target instanceof Element ? e.target.closest('form.woocommerce-ordering select.orderby') : null;
        if (!select || !document.querySelector('.mv-shop-bar')) {
          return;
        }
        const form = select.closest('form');
        if (!form) {
          return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();

        const dest = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        const fd = new FormData(form);
        dest.search = '';
        fd.forEach((val, key) => {
          dest.searchParams.append(key, String(val));
        });
        loadShopUrl(dest.href, true);
      },
      true
    );

    window.addEventListener('popstate', (e) => {
      if (!document.querySelector('.mv-shop-bar')) {
        return;
      }
      const url = (e.state && e.state.mvShopUrl) || window.location.href;
      loadShopUrl(url, false);
    });
  }

  function initCartEnhancements() {
    let isRecalculating = false;
    let safetyUnlockTimer = null;
    let updateTimer = null;

    const ensureLiveStatusEl = () => {
      const totals = document.querySelector('.woocommerce-cart .cart_totals');
      if (!totals) {
        return null;
      }
      let statusEl = totals.querySelector('.mv-cart-live-status');
      if (!statusEl) {
        statusEl = document.createElement('div');
        statusEl.className = 'mv-cart-live-status';
        statusEl.setAttribute('role', 'status');
        statusEl.setAttribute('aria-live', 'polite');
        statusEl.setAttribute('aria-atomic', 'true');
        const proceed = totals.querySelector('.wc-proceed-to-checkout');
        if (proceed) {
          totals.insertBefore(statusEl, proceed);
        } else {
          totals.appendChild(statusEl);
        }
      }
      return statusEl;
    };

    const setRecalculating = (active, doneMessage = '') => {
      isRecalculating = Boolean(active);
      if (safetyUnlockTimer) {
        clearTimeout(safetyUnlockTimer);
        safetyUnlockTimer = null;
      }

      const totals = document.querySelector('.woocommerce-cart .cart_totals');
      const statusEl = ensureLiveStatusEl();
      const checkoutBtns = document.querySelectorAll('.woocommerce-cart .checkout-button');

      if (totals) {
        totals.classList.toggle('is-recalculating', isRecalculating);
      }
      checkoutBtns.forEach((btn) => {
        btn.classList.toggle('is-disabled', isRecalculating);
        if (isRecalculating) {
          btn.setAttribute('aria-disabled', 'true');
        } else {
          btn.removeAttribute('aria-disabled');
        }
      });

      if (statusEl) {
        if (isRecalculating) {
          statusEl.textContent = 'Przeliczamy koszyk…';
          statusEl.classList.add('is-visible', 'is-busy');
          safetyUnlockTimer = setTimeout(() => {
            setRecalculating(false);
          }, 6000);
        } else if (doneMessage) {
          statusEl.textContent = doneMessage;
          statusEl.classList.add('is-visible');
          statusEl.classList.remove('is-busy');
        } else {
          statusEl.textContent = '';
          statusEl.classList.remove('is-visible', 'is-busy');
        }
      }
    };

    const enhanceVariationDetails = () => {
      document.querySelectorAll('.woocommerce-cart-form dl.variation').forEach((dl) => {
        if (dl.dataset.mvVarReady === '1') {
          return;
        }
        dl.dataset.mvVarReady = '1';

        const dts = Array.from(dl.querySelectorAll(':scope > dt'));
        if (dts.length <= 2) {
          return;
        }

        let extraCount = 0;
        dts.forEach((dt) => {
          const label = (dt.textContent || '').trim().toLowerCase();
          const keepOnMobile = label.startsWith('rozmiar vana') || label.startsWith('wykończenie');
          if (!keepOnMobile) {
            dt.classList.add('mv-var-extra');
            const dd = dt.nextElementSibling;
            if (dd && dd.tagName === 'DD') {
              dd.classList.add('mv-var-extra');
            }
            extraCount += 1;
          }
        });

        if (extraCount === 0) {
          return;
        }

        dl.classList.add('is-mobile-compact');
        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'mv-var-toggle';
        toggleBtn.setAttribute('aria-expanded', 'false');
        toggleBtn.textContent = 'Szczegóły zabudowy';
        dl.insertAdjacentElement('afterend', toggleBtn);

        toggleBtn.addEventListener('click', () => {
          const isCompact = dl.classList.toggle('is-mobile-compact');
          const expanded = !isCompact;
          toggleBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          toggleBtn.textContent = expanded ? 'Ukryj szczegóły' : 'Szczegóły zabudowy';
        });
      });
    };

    const enhanceCouponToggle = () => {
      document.querySelectorAll('.woocommerce-cart-form td.actions .coupon').forEach((couponBox) => {
        if (couponBox.dataset.mvCouponReady === '1') {
          return;
        }
        couponBox.dataset.mvCouponReady = '1';

        const actionsCell = couponBox.parentElement;
        if (!actionsCell) {
          return;
        }

        const couponInput = couponBox.querySelector('#coupon_code, input[name="coupon_code"]');
        const hasCouponValue = Boolean(couponInput && String(couponInput.value || '').trim() !== '');
        const hasActiveDiscount = Boolean(document.querySelector('.cart_totals .cart-discount'));
        const hasCouponNotice = Boolean(document.querySelector('.woocommerce-error'));
        const startExpanded = hasCouponValue || hasActiveDiscount || hasCouponNotice;

        if (!startExpanded) {
          couponBox.classList.add('is-collapsed');
        }

        let toggleBtn = actionsCell.querySelector('.mv-coupon-toggle');
        if (!toggleBtn) {
          toggleBtn = document.createElement('button');
          toggleBtn.type = 'button';
          toggleBtn.className = 'mv-coupon-toggle';
          toggleBtn.innerHTML =
            '<span>Masz kod rabatowy?</span>' +
            '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
          actionsCell.insertBefore(toggleBtn, couponBox);

          toggleBtn.addEventListener('click', () => {
            const willExpand = couponBox.classList.contains('is-collapsed');
            couponBox.classList.toggle('is-collapsed', !willExpand);
            toggleBtn.setAttribute('aria-expanded', willExpand ? 'true' : 'false');
            toggleBtn.classList.toggle('is-open', willExpand);
            if (willExpand && couponInput && typeof couponInput.focus === 'function') {
              couponInput.focus();
            }
          });
        }

        toggleBtn.setAttribute('aria-expanded', startExpanded ? 'true' : 'false');
        toggleBtn.classList.toggle('is-open', startExpanded);
      });
    };

    enhanceCouponToggle();
    enhanceVariationDetails();
    ensureLiveStatusEl();

    const scheduleCartUpdate = (form) => {
      if (!form || form.classList.contains('processing')) {
        return;
      }
      const updateBtn = form.querySelector('button[name="update_cart"], input[name="update_cart"]');
      if (!updateBtn) {
        return;
      }
      updateBtn.disabled = false;
      updateBtn.removeAttribute('aria-disabled');
      setRecalculating(true);

      if (updateTimer) {
        clearTimeout(updateTimer);
      }
      updateTimer = setTimeout(() => {
        if (!document.body.contains(updateBtn) || form.classList.contains('processing')) {
          return;
        }
        updateBtn.disabled = false;
        setRecalculating(true);
        updateBtn.click();
      }, 650);
    };

    document.addEventListener('click', (e) => {
      const target = e.target;
      if (!(target instanceof Element)) {
        return;
      }
      const checkoutBtn = target.closest('.woocommerce-cart .checkout-button');
      if (checkoutBtn && (isRecalculating || checkoutBtn.getAttribute('aria-disabled') === 'true')) {
        e.preventDefault();
        return;
      }
      if (target.closest('.woocommerce-cart-form button[name="update_cart"], .woocommerce-cart-form input[name="update_cart"], .woocommerce-cart-form button[name="apply_coupon"]')) {
        setRecalculating(true);
      }
    });

    document.addEventListener('input', (e) => {
      const target = e.target;
      if (!(target instanceof Element)) {
        return;
      }
      const form = target.closest('form.woocommerce-cart-form');
      if (!form) {
        return;
      }
      if (target.matches('input.qty')) {
        const val = parseFloat(String(target.value || '').replace(',', '.'));
        const maxQty = target.getAttribute('max') ? parseFloat(target.getAttribute('max')) : NaN;
        if (!Number.isFinite(val) || val < 1 || (Number.isFinite(maxQty) && val > maxQty)) {
          return;
        }
        scheduleCartUpdate(form);
      } else if (target.matches('[data-mv-cart-area-input]')) {
        const areaVal = parseFloat(String(target.value || '').replace(',', '.'));
        if (!Number.isFinite(areaVal) || areaVal <= 0 || target.dataset.mvAreaOverStock === '1') {
          return;
        }
        scheduleCartUpdate(form);
      }
    });

    document.addEventListener('change', (e) => {
      const target = e.target;
      if (!(target instanceof Element)) {
        return;
      }
      if (target.matches('.woocommerce-cart input.shipping_method')) {
        setRecalculating(true);
        return;
      }
      const form = target.closest('form.woocommerce-cart-form');
      if (!form) {
        return;
      }
      if (target.matches('input.qty')) {
        const val = parseFloat(String(target.value || '').replace(',', '.'));
        const maxQty = target.getAttribute('max') ? parseFloat(target.getAttribute('max')) : NaN;
        if (!Number.isFinite(val) || val < 0 || (Number.isFinite(maxQty) && val > maxQty)) {
          return;
        }
        scheduleCartUpdate(form);
      } else if (target.matches('[data-mv-cart-area-input]')) {
        const areaVal = parseFloat(String(target.value || '').replace(',', '.'));
        if (!Number.isFinite(areaVal) || areaVal <= 0 || target.dataset.mvAreaOverStock === '1') {
          return;
        }
        scheduleCartUpdate(form);
      }
    });

    if (window.jQuery) {
      window.jQuery(document.body).on('updated_wc_div updated_cart_totals wc_cart_emptied', () => {
        enhanceCouponToggle();
        enhanceVariationDetails();
        const totalEl = document.querySelector('.woocommerce-cart .cart_totals .order-total .woocommerce-Price-amount');
        const totalText = totalEl ? (totalEl.textContent || '').replace(/\s+/g, ' ').trim() : '';
        const errNotice = document.querySelector('.woocommerce-error');
        if (errNotice) {
          setRecalculating(false);
        } else if (totalText) {
          setRecalculating(false, `Zaktualizowano koszyk. Łącznie: ${totalText}.`);
        } else {
          setRecalculating(false);
        }
      });
    }
  }

  function initOrderReceivedHelpers() {
    document.querySelectorAll('[data-mv-print-order]').forEach((btn) => {
      btn.addEventListener('click', () => {
        window.print();
      });
    });

    const pollBox = document.querySelector('[data-mv-order-poll]');
    if (!pollBox) {
      return;
    }

    const orderId = pollBox.dataset.orderId || '';
    const orderKey = pollBox.dataset.orderKey || '';
    const titleEl = pollBox.querySelector('[data-mv-order-poll-title]');
    const msgEl = pollBox.querySelector('[data-mv-order-poll-msg]');
    const checkBtn = pollBox.querySelector('[data-mv-order-poll-btn]');
    const restRoot = (window.moduvanShopConfig && window.moduvanShopConfig.restRoot) || '/wp-json/moduvan/v1';

    if (!orderId || !orderKey) {
      return;
    }

    // Match Stripe BLIK's 60-second authorization window before pausing automatic checks.
    const maxAttempts = 20;
    let attempts = 0;
    let inFlight = false;
    let timer = null;

    const showTimeoutState = () => {
      pollBox.classList.add('is-timed-out');
      if (titleEl) {
        titleEl.textContent = 'Oczekujemy na ostateczne potwierdzenie z banku';
      }
      if (msgEl) {
        msgEl.textContent = 'Autoryzacja BLIK może potrwać chwilę dłużej. Nie wpisuj kodu ponownie — kliknij „Sprawdź status teraz”. Jeśli płatność zostanie odrzucona lub wygaśnie, strona pokaże możliwość ponowienia.';
      }
    };

    const checkOnce = async (manual = false) => {
      if (inFlight) {
        return;
      }
      inFlight = true;
      if (checkBtn) {
        checkBtn.disabled = true;
      }
      try {
        const url = `${restRoot}/order-status?order_id=${encodeURIComponent(orderId)}&order_key=${encodeURIComponent(orderKey)}`;
        const resp = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
        if (resp.ok) {
          const data = await resp.json();
          if (data && data.should_reload) {
            if (timer) {
              clearTimeout(timer);
            }
            window.location.reload();
            return;
          }
        }
      } catch (_err) {
        // Ignore transient network errors and let user retry.
      } finally {
        inFlight = false;
        if (checkBtn) {
          checkBtn.disabled = false;
        }
      }

      if (!manual && attempts < maxAttempts) {
        attempts += 1;
        timer = setTimeout(() => {
          checkOnce(false);
        }, 3000);
      } else {
        showTimeoutState();
      }
    };

    if (checkBtn) {
      checkBtn.addEventListener('click', () => {
        checkOnce(true);
      });
    }

    attempts = 1;
    timer = setTimeout(() => {
      checkOnce(false);
    }, 2500);
  }

  function initCheckoutMobileRecap() {
    const syncRecap = () => {
      const box = document.querySelector('[data-mv-checkout-recap]');
      if (!box) {
        return;
      }
      const methodEl = box.querySelector('[data-mv-recap-method]');
      const totalEl = box.querySelector('[data-mv-recap-total]');
      if (methodEl) {
        const checked = document.querySelector('#payment input[name="payment_method"]:checked');
        const label = checked ? document.querySelector(`#payment label[for="${checked.id}"]`) : null;
        const text = label ? (label.textContent || '').replace(/\s+/g, ' ').trim() : '—';
        methodEl.textContent = text || '—';
      }
      if (totalEl) {
        const priceEl = document.querySelector('.woocommerce-checkout-review-order-table .order-total .woocommerce-Price-amount');
        if (priceEl) {
          totalEl.textContent = (priceEl.textContent || '').replace(/\s+/g, ' ').trim();
        }
      }
    };

    syncRecap();
    document.addEventListener('change', (e) => {
      const target = e.target;
      if (target instanceof Element && target.matches('#payment input[name="payment_method"]')) {
        syncRecap();
      }
    });
    if (window.jQuery) {
      window.jQuery(document.body).on('updated_checkout payment_method_selected', syncRecap);
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    initAreaCalculators();
    initCartAreaEditors();
    initCartEnhancements();
    initOrderReceivedHelpers();
    initCheckoutMobileRecap();
    initNipLookups();
    initB2BForms();
    initShopCategoryPjax();
  });
})();
