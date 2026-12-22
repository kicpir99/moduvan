(function () {
  const cfg = window.moduvanBookingsConfig || { restRoot: '/wp-json/moduvan/v1' };
  let numberFlowReadyPromise = null;

  function prefersReducedMotion() {
    return (
      typeof window !== 'undefined' &&
      typeof window.matchMedia === 'function' &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
  }

  function ensureNumberFlow() {
    if (typeof window === 'undefined' || typeof customElements === 'undefined' || !cfg.numberFlowUrl) {
      return null;
    }
    if (!numberFlowReadyPromise) {
      numberFlowReadyPromise = import(cfg.numberFlowUrl)
        .then(() => customElements.whenDefined('number-flow'))
        .catch(() => null);
    }
    return numberFlowReadyPromise;
  }

  function applyNumberFlowValue(el, value, opts) {
    if (!el || typeof value !== 'number' || Number.isNaN(value)) {
      return;
    }
    const format = (opts && opts.format) || { maximumFractionDigits: 0 };
    el._mvValue = value;
    el._mvOpts = opts || {};

    el.locales = 'pl-PL';
    el.format = format;
    if (prefersReducedMotion()) {
      el.transformTiming = { duration: 0, easing: 'linear' };
      el.spinTiming = { duration: 0, easing: 'linear' };
      el.opacityTiming = { duration: 0, easing: 'linear' };
    } else {
      el.transformTiming = { duration: 420, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' };
      el.spinTiming = { duration: 480, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' };
      el.opacityTiming = { duration: 260, easing: 'ease-out' };
    }

    if (typeof el.update === 'function') {
      el.update(value);
      return;
    }

    try {
      el.textContent = new Intl.NumberFormat('pl-PL', format).format(value);
    } catch (_err) {
      el.textContent = String(value);
    }

    const ready = ensureNumberFlow();
    if (ready && !el._mvWaitingUpgrade) {
      el._mvWaitingUpgrade = true;
      ready.then(() => {
        el._mvWaitingUpgrade = false;
        if (typeof el.update === 'function' && typeof el._mvValue === 'number') {
          applyNumberFlowValue(el, el._mvValue, el._mvOpts);
        }
      });
    }
  }

  function formatPln(value) {
    const rounded = Math.round(Number(value) || 0);
    return `${rounded.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ')} zł`;
  }

  function initMeasurementBooking(form) {
    const dateInput = form.querySelector('[data-mv-slot-date]');
    const slotList = form.querySelector('[data-mv-slot-list]');
    const slotNote = form.querySelector('[data-mv-slot-note]');
    const hiddenTime = form.querySelector('[data-mv-slot-input]');
    const summaryEl = form.querySelector('[data-mv-meas-summary]');
    const quickButtons = Array.from(form.querySelectorAll('[data-mv-quick-date]'));
    const errBox = form.querySelector('[data-mv-msg-error]');
    const okBox = form.querySelector('[data-mv-msg-success]');
    const submitBtn = form.querySelector('[data-mv-meas-submit]');

    let activeReqId = 0;
    let activeController = null;

    function formatPolishDate(iso) {
      if (!iso) {
        return '';
      }
      const parts = String(iso).split('-').map(Number);
      if (parts.length !== 3 || parts.some((n) => Number.isNaN(n))) {
        return iso;
      }
      try {
        const dt = new Date(parts[0], parts[1] - 1, parts[2]);
        const formatted = new Intl.DateTimeFormat('pl-PL', {
          weekday: 'long',
          day: 'numeric',
          month: 'long',
          year: 'numeric',
        }).format(dt);
        return formatted.charAt(0).toUpperCase() + formatted.slice(1);
      } catch (_err) {
        return iso;
      }
    }

    function updateSelectedSummary() {
      if (!summaryEl) {
        return;
      }
      const dateStr = dateInput ? dateInput.value : '';
      const timeStr = hiddenTime ? hiddenTime.value : '';
      const strong = summaryEl.querySelector('strong') || summaryEl;
      const dateLabel = formatPolishDate(dateStr);

      if (timeStr && dateLabel) {
        strong.textContent = `${dateLabel} · ${timeStr}`;
        summaryEl.classList.remove('is-empty');
      } else if (dateLabel) {
        strong.textContent = `${dateLabel} · wybierz godzinę powyżej`;
        summaryEl.classList.add('is-empty');
      } else {
        strong.textContent = 'wybierz datę i godzinę powyżej';
        summaryEl.classList.add('is-empty');
      }
    }

    function syncQuickDays(dateStr) {
      quickButtons.forEach((btn) => {
        const active = btn.dataset.mvQuickDate === dateStr;
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
    }

    function bindSlotButtons() {
      slotList.querySelectorAll('[data-mv-slot-time]').forEach((btn) => {
        btn.addEventListener('click', () => {
          if (btn.disabled) {
            return;
          }
          slotList.querySelectorAll('[data-mv-slot-time]').forEach((b) => {
            b.classList.remove('is-selected');
            b.setAttribute('aria-pressed', 'false');
          });
          btn.classList.add('is-selected');
          btn.setAttribute('aria-pressed', 'true');
          hiddenTime.value = btn.dataset.mvSlotTime || '';
          updateSelectedSummary();
          if (errBox) {
            errBox.hidden = true;
          }
        });
      });
    }

    function showSlotFetchError(dateStr) {
      slotList.innerHTML = '';
      if (!slotNote) {
        return;
      }
      slotNote.innerHTML = '';
      slotNote.appendChild(document.createTextNode('Nie udało się pobrać dostępnych godzin dla wybranego dnia. '));
      const retryBtn = document.createElement('button');
      retryBtn.type = 'button';
      retryBtn.className = 'mv-slot-note__retry';
      retryBtn.textContent = 'Spróbuj ponownie';
      retryBtn.addEventListener('click', () => refreshSlots(dateStr));
      slotNote.appendChild(retryBtn);
      slotNote.hidden = false;
    }

    async function refreshSlots(dateStr) {
      if (!dateStr) {
        return;
      }
      if (activeController) {
        activeController.abort();
      }
      const reqId = ++activeReqId;
      activeController = typeof AbortController !== 'undefined' ? new AbortController() : null;

      hiddenTime.value = '';
      syncQuickDays(dateStr);
      updateSelectedSummary();

      slotList.querySelectorAll('[data-mv-slot-time]').forEach((btn) => {
        btn.disabled = true;
        btn.classList.remove('is-selected');
        btn.setAttribute('aria-pressed', 'false');
      });
      slotList.setAttribute('aria-busy', 'true');
      if (slotNote) {
        slotNote.textContent = 'Sprawdzanie dostępnych godzin…';
        slotNote.hidden = false;
      }

      try {
        const fetchOpts = activeController ? { signal: activeController.signal } : {};
        const resp = await fetch(`${cfg.restRoot}/bookings/slots?date=${encodeURIComponent(dateStr)}`, fetchOpts);
        if (!resp.ok) {
          throw new Error(`HTTP ${resp.status}`);
        }
        const data = await resp.json();
        if (reqId !== activeReqId) {
          return;
        }

        slotList.innerHTML = '';
        if (slotNote) {
          if (data.reason) {
            slotNote.textContent = String(data.reason);
            slotNote.hidden = false;
          } else {
            slotNote.textContent = '';
            slotNote.hidden = true;
          }
        }
        (data.slots || []).forEach((s) => {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = `mv-slot-btn${s.booked ? ' is-booked' : ''}`;
          btn.dataset.mvSlotTime = s.time;
          btn.setAttribute('aria-pressed', 'false');
          btn.disabled = !s.available;
          const statusText = s.booked ? 'Zajęty' : (s.past ? 'Minął' : (s.available ? 'Wolny' : 'Niedostępny'));
          btn.innerHTML = `<span>${s.time}</span><small>${statusText}</small>`;
          slotList.appendChild(btn);
        });
        bindSlotButtons();
      } catch (err) {
        if (err && err.name === 'AbortError') {
          return;
        }
        if (reqId !== activeReqId) {
          return;
        }
        showSlotFetchError(dateStr);
      } finally {
        if (reqId === activeReqId) {
          slotList.removeAttribute('aria-busy');
        }
      }
    }

    quickButtons.forEach((btn) => {
      btn.addEventListener('click', () => {
        const targetDate = btn.dataset.mvQuickDate || '';
        if (dateInput && targetDate) {
          dateInput.value = targetDate;
          refreshSlots(targetDate);
        }
      });
    });

    if (dateInput) {
      dateInput.addEventListener('change', () => refreshSlots(dateInput.value));
    }
    bindSlotButtons();
    updateSelectedSummary();

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      errBox.hidden = true;
      okBox.hidden = true;

      const fd = new FormData(form);
      const payload = {
        date: fd.get('date'),
        time: fd.get('time'),
        visit_scope: fd.get('visit_scope') || 'configurator_set',
        van_size: fd.get('van_size') || '',
        van_model: fd.get('van_model'),
        name: fd.get('name'),
        email: fd.get('email'),
        phone: fd.get('phone'),
        notes: fd.get('notes') || '',
        rodo_consent: form.querySelector('input[name="rodo_consent"]')?.checked || false,
      };

      if (!String(payload.time || '').trim()) {
        errBox.hidden = false;
        errBox.textContent = 'Wybierz dostępną godzinę pomiaru z listy powyżej.';
        return;
      }

      const defaultLabel = submitBtn ? submitBtn.textContent : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Rezerwowanie…';
      }

      try {
        const resp = await fetch(`${cfg.restRoot}/bookings/measurement`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload),
        });
        const data = await resp.json();
        if (!resp.ok || !data.booked) {
          errBox.hidden = false;
          errBox.textContent = data.message || 'Nie udało się zarezerwować terminu.';
          await refreshSlots(String(payload.date || ''));
          return;
        }
        okBox.hidden = false;
        okBox.textContent = data.message;
        ['van_model', 'name', 'email', 'phone', 'notes'].forEach((fieldName) => {
          const el = form.querySelector(`[name="${fieldName}"]`);
          if (el) {
            el.value = '';
          }
        });
        const consent = form.querySelector('input[name="rodo_consent"]');
        if (consent) {
          consent.checked = false;
        }
        if (typeof window.moduvanTrack === 'function') {
          window.moduvanTrack('measurement_booked', { date: data.date, time: data.time });
        }
        await refreshSlots(String(payload.date || ''));
      } catch (_err) {
        errBox.hidden = false;
        errBox.textContent = 'Błąd połączenia podczas wysyłania rezerwacji.';
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = defaultLabel;
        }
      }
    });
  }

  function initWorkshopsBooking(form) {
    const wrap = form.closest('[data-mv-workshops]') || document;
    const cards = Array.from(wrap.querySelectorAll('[data-workshop-id]'));
    const selectEl = form.querySelector('select[name="workshop_id"]');
    const seatsInput = form.querySelector('input[name="seats"]');
    const voucherInput = form.querySelector('input[name="voucher_code"]');
    const checkVoucherBtn = form.querySelector('[data-mv-check-voucher]');
    const voucherStatusEl = form.querySelector('[data-mv-voucher-status]');
    const errBox = form.querySelector('[data-mv-msg-error]');
    const okBox = form.querySelector('[data-mv-msg-success]');
    const submitBtn = form.querySelector('[data-mv-ws-submit]');

    const sumTitleEl = wrap.querySelector('[data-mv-sum-title]');
    const sumDateEl = wrap.querySelector('[data-mv-sum-date]');
    const sumSeatsEl = wrap.querySelector('[data-mv-sum-seats]');
    const sumUnitEl = wrap.querySelector('[data-mv-sum-unit]');
    const sumSubtotalEl = wrap.querySelector('[data-mv-sum-subtotal]');
    const sumVoucherRow = wrap.querySelector('[data-mv-sum-voucher-row]');
    const sumVoucherCodeEl = wrap.querySelector('[data-mv-sum-voucher-code]');
    const sumDiscountEl = wrap.querySelector('[data-mv-sum-discount]');
    const sumTotalEl = wrap.querySelector('[data-mv-sum-total]');
    const sumTotalWrap = wrap.querySelector('[data-mv-sum-total-wrap]');

    let verifiedVoucher = null;
    let lastRenderedTotal = null;

    function getActiveCard() {
      const id = selectEl ? String(selectEl.value) : '';
      return cards.find((c) => c.dataset.workshopId === id) || cards[0] || null;
    }

    function syncSelectionUI() {
      const activeCard = getActiveCard();
      const activeId = activeCard ? String(activeCard.dataset.workshopId) : '';
      const seatsLeft = activeCard ? Number(activeCard.dataset.seatsLeft || 0) : 0;
      const unitPrice = activeCard ? Number(activeCard.dataset.price || 690) : 690;

      if (seatsInput) {
        const maxAllowed = Math.max(1, Math.min(4, seatsLeft > 0 ? seatsLeft : 1));
        seatsInput.max = String(maxAllowed);
        let currentSeats = Number(seatsInput.value || 1);
        if (!Number.isFinite(currentSeats) || currentSeats < 1) {
          currentSeats = 1;
        }
        if (currentSeats > maxAllowed) {
          currentSeats = maxAllowed;
        }
        seatsInput.value = String(Math.floor(currentSeats));
      }

      cards.forEach((card) => {
        const cardSeatsLeft = Number(card.dataset.seatsLeft || 0);
        const isSoldOut = cardSeatsLeft <= 0;
        const isSelected = !isSoldOut && card.dataset.workshopId === activeId;
        card.classList.toggle('is-selected', isSelected);
        card.classList.toggle('is-soldout', isSoldOut);

        const btn = card.querySelector('[data-mv-select-workshop]');
        if (btn) {
          btn.disabled = isSoldOut;
          btn.classList.toggle('mv-btn--primary', isSelected);
          btn.classList.toggle('mv-btn--secondary', !isSelected);
          btn.textContent = isSoldOut ? 'Brak miejsc' : (isSelected ? 'Wybrany termin ✓' : 'Wybierz ten termin');
        }
      });

      const seats = seatsInput ? Math.max(1, Number(seatsInput.value || 1)) : 1;
      const subtotal = seats * unitPrice;
      const voucherValid = Boolean(verifiedVoucher && verifiedVoucher.valid);
      const discount = voucherValid ? unitPrice : 0;
      const total = Math.max(0, subtotal - discount);

      if (activeCard) {
        if (sumTitleEl) {
          sumTitleEl.textContent = activeCard.dataset.title || '';
        }
        if (sumDateEl) {
          const dateLabel = activeCard.dataset.dateLabel || '';
          const hours = activeCard.dataset.hours || '';
          const city = activeCard.dataset.city || '';
          const parts = [];
          if (dateLabel) {
            parts.push(dateLabel);
          }
          if (hours && !dateLabel.includes(hours)) {
            parts.push(hours);
          }
          if (city) {
            parts.push(city);
          }
          sumDateEl.textContent = parts.join(' · ');
        }
      }
      if (sumSeatsEl) {
        applyNumberFlowValue(sumSeatsEl, seats);
      }
      if (sumUnitEl) {
        sumUnitEl.textContent = formatPln(unitPrice);
      }
      if (sumSubtotalEl) {
        applyNumberFlowValue(sumSubtotalEl, subtotal);
      }
      if (sumVoucherRow) {
        sumVoucherRow.hidden = !voucherValid;
      }
      if (voucherValid && sumVoucherCodeEl) {
        sumVoucherCodeEl.textContent = verifiedVoucher.code;
      }
      if (sumDiscountEl && voucherValid) {
        applyNumberFlowValue(sumDiscountEl, discount);
      }
      if (sumTotalEl) {
        const changed = lastRenderedTotal !== null && lastRenderedTotal !== total;
        lastRenderedTotal = total;
        applyNumberFlowValue(sumTotalEl, total);
        if (changed && sumTotalWrap && !prefersReducedMotion()) {
          sumTotalWrap.classList.remove('is-price-flash');
          void sumTotalWrap.offsetWidth;
          sumTotalWrap.classList.add('is-price-flash');
        }
      }
    }

    async function checkVoucherCode(rawCode) {
      const code = String(rawCode || '').trim().toUpperCase();
      if (!code) {
        verifiedVoucher = null;
        if (voucherStatusEl) {
          voucherStatusEl.hidden = true;
          voucherStatusEl.textContent = '';
          voucherStatusEl.classList.remove('is-ok', 'is-error');
        }
        syncSelectionUI();
        return;
      }

      if (checkVoucherBtn) {
        checkVoucherBtn.disabled = true;
      }
      try {
        const resp = await fetch(`${cfg.restRoot}/bookings/voucher-check?code=${encodeURIComponent(code)}`);
        const data = await resp.json();
        verifiedVoucher = data.valid ? { code: data.code || code, valid: true } : null;
        if (voucherStatusEl) {
          voucherStatusEl.textContent = data.message || '';
          voucherStatusEl.hidden = !data.message;
          voucherStatusEl.classList.toggle('is-ok', Boolean(data.valid));
          voucherStatusEl.classList.toggle('is-error', !data.valid);
        }
      } catch (_err) {
        verifiedVoucher = null;
      } finally {
        if (checkVoucherBtn) {
          checkVoucherBtn.disabled = false;
        }
        syncSelectionUI();
      }
    }

    cards.forEach((card) => {
      card.addEventListener('click', (ev) => {
        const seatsLeft = Number(card.dataset.seatsLeft || 0);
        if (seatsLeft <= 0 || !selectEl) {
          return;
        }
        selectEl.value = card.dataset.workshopId || '';
        syncSelectionUI();
        if (ev.target instanceof Element && ev.target.closest('[data-mv-select-workshop]')) {
          form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
      });
    });

    if (selectEl) {
      selectEl.addEventListener('change', syncSelectionUI);
    }
    if (seatsInput) {
      seatsInput.addEventListener('input', syncSelectionUI);
      seatsInput.addEventListener('change', syncSelectionUI);
    }
    if (checkVoucherBtn && voucherInput) {
      checkVoucherBtn.addEventListener('click', () => checkVoucherCode(voucherInput.value));
    }
    if (voucherInput) {
      voucherInput.addEventListener('input', () => {
        if (!voucherInput.value.trim()) {
          checkVoucherCode('');
        } else if (verifiedVoucher && verifiedVoucher.code !== voucherInput.value.trim().toUpperCase()) {
          verifiedVoucher = null;
          if (voucherStatusEl) {
            voucherStatusEl.hidden = true;
          }
          syncSelectionUI();
        }
      });
      voucherInput.addEventListener('blur', () => {
        if (voucherInput.value.trim()) {
          checkVoucherCode(voucherInput.value);
        }
      });
    }

    syncSelectionUI();

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      errBox.hidden = true;
      okBox.hidden = true;

      const fd = new FormData(form);
      const payload = {
        workshop_id: Number(fd.get('workshop_id') || 0),
        seats: Number(fd.get('seats') || 1),
        name: fd.get('name'),
        email: fd.get('email'),
        voucher_code: fd.get('voucher_code') || '',
        rodo_consent: form.querySelector('input[name="rodo_consent"]')?.checked || false,
      };

      const defaultLabel = submitBtn ? submitBtn.textContent : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Wysyłanie zgłoszenia…';
      }

      try {
        const resp = await fetch(`${cfg.restRoot}/bookings/workshop`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload),
        });
        const data = await resp.json();
        if (!resp.ok || !data.registered) {
          errBox.hidden = false;
          errBox.textContent = data.message || 'Nie udało się zapisać na warsztaty.';
          return;
        }

        okBox.hidden = false;
        okBox.textContent = data.message;

        const targetCard = wrap.querySelector(`[data-workshop-id="${data.workshop_id}"]`);
        if (targetCard) {
          const left = Math.max(0, Number(data.seats_left_after || 0));
          const cap = Math.max(1, Number(targetCard.dataset.capacity || 1));
          targetCard.dataset.seatsLeft = String(left);

          const seatsLeftEl = targetCard.querySelector('[data-mv-seats-left]');
          if (seatsLeftEl) {
            seatsLeftEl.textContent = String(left);
          }

          const fillEl = targetCard.querySelector('[data-mv-capacity-fill]');
          if (fillEl) {
            const pct = Math.min(100, Math.max(0, Math.round((left / cap) * 100)));
            fillEl.style.width = `${pct}%`;
          }

          const pillEl = targetCard.querySelector('[data-mv-status-pill]');
          if (pillEl) {
            pillEl.classList.remove('mv-status-pill--open', 'mv-status-pill--low', 'mv-status-pill--soldout');
            if (left <= 0) {
              pillEl.classList.add('mv-status-pill--soldout');
              pillEl.textContent = 'Wyprzedane';
            } else if (left <= 2) {
              pillEl.classList.add('mv-status-pill--low');
              pillEl.textContent = left === 1 ? 'Ostatnie miejsce' : 'Ostatnie miejsca';
            } else {
              pillEl.classList.add('mv-status-pill--open');
              pillEl.textContent = 'Dostępne';
            }
          }

          if (selectEl) {
            const opt = selectEl.querySelector(`option[value="${data.workshop_id}"]`);
            if (opt) {
              const title = targetCard.dataset.title || '';
              const datePart = String(targetCard.dataset.dateLabel || '').split('·')[0].trim();
              opt.textContent = `${title} (${datePart} · wolnych: ${left})`;
              opt.disabled = left <= 0;
            }
            if (left <= 0) {
              const nextAvailable = Array.from(selectEl.options).find((o) => !o.disabled);
              if (nextAvailable) {
                selectEl.value = nextAvailable.value;
              }
            }
          }
        }

        ['name', 'email', 'voucher_code'].forEach((fieldName) => {
          const el = form.querySelector(`[name="${fieldName}"]`);
          if (el) {
            el.value = '';
          }
        });
        if (seatsInput) {
          seatsInput.value = '1';
        }
        const consent = form.querySelector('input[name="rodo_consent"]');
        if (consent) {
          consent.checked = false;
        }
        verifiedVoucher = null;
        if (voucherStatusEl) {
          voucherStatusEl.hidden = true;
          voucherStatusEl.textContent = '';
          voucherStatusEl.classList.remove('is-ok', 'is-error');
        }
        syncSelectionUI();

        if (typeof window.moduvanTrack === 'function') {
          window.moduvanTrack('workshop_registered', {
            workshop_id: data.workshop_id,
            voucher_applied: Boolean(data.voucher_applied),
          });
        }
      } catch (_err) {
        errBox.hidden = false;
        errBox.textContent = 'Błąd połączenia podczas zapisu na warsztaty.';
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = defaultLabel;
        }
      }
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-mv-measurement-form]').forEach((form) => initMeasurementBooking(form));
    document.querySelectorAll('[data-mv-workshop-form]').forEach((form) => initWorkshopsBooking(form));
  });
})();
