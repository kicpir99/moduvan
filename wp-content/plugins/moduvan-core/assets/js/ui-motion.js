(function () {
  const prefersReducedMotion =
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  if (!prefersReducedMotion) {
    document.documentElement.classList.add('mv-js-motion');
  }

  function initFaqAccordions() {
    const items = document.querySelectorAll('details[data-mv-faq-details]');
    items.forEach((details) => {
      details.addEventListener('toggle', () => {
        const summary = details.querySelector('summary');
        if (typeof window.moduvanTrack === 'function') {
          window.moduvanTrack('moduvan_faq_toggle', {
            question: ((summary && summary.textContent) || '').trim().slice(0, 60),
            open: Boolean(details.open),
          });
        }
      });
    });
  }

  function initScrollReveal() {
    const elements = Array.from(document.querySelectorAll('[data-mv-reveal]'));
    if (elements.length === 0) {
      return;
    }

    if (prefersReducedMotion || typeof IntersectionObserver !== 'function') {
      elements.forEach((el) => el.classList.add('is-visible'));
      return;
    }

    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) {
            entry.target.classList.add('is-visible');
            observer.unobserve(entry.target);
          }
        });
      },
      { threshold: 0.1, rootMargin: '0px 0px -24px 0px' }
    );

    elements.forEach((el) => observer.observe(el));
  }

  function initContactForm() {
    const form = document.querySelector('[data-mv-contact-form]');
    if (!form) {
      return;
    }

    const feedbackEl = form.querySelector('[data-mv-contact-feedback]');
    const submitBtn = form.querySelector('[data-mv-contact-submit]');
    const cfg = window.moduvanMotionConfig || {};
    const restRoot = cfg.restRoot || '/wp-json/moduvan/v1';

    function clearFieldErrors() {
      form.querySelectorAll('[data-mv-field-error]').forEach((el) => {
        el.textContent = '';
        el.hidden = true;
        const wrap = el.closest('.mv-field');
        if (wrap) {
          wrap.classList.remove('has-error');
          const control = wrap.querySelector('input, textarea, select');
          if (control) {
            control.setAttribute('aria-invalid', 'false');
            control.removeAttribute('aria-describedby');
          }
        }
      });
    }

    function applyFieldErrors(fieldErrors) {
      if (!fieldErrors || typeof fieldErrors !== 'object') {
        return null;
      }
      let firstInvalidControl = null;
      Object.entries(fieldErrors).forEach(([field, msg]) => {
        const errEl = form.querySelector(`[data-mv-field-error="${field}"]`);
        if (errEl) {
          errEl.textContent = String(msg || '');
          errEl.hidden = !msg;
          const wrap = errEl.closest('.mv-field');
          if (wrap) {
            const hasErr = Boolean(msg);
            wrap.classList.toggle('has-error', hasErr);
            const control = wrap.querySelector('input, textarea, select');
            if (control) {
              control.setAttribute('aria-invalid', hasErr ? 'true' : 'false');
              if (hasErr && errEl.id) {
                control.setAttribute('aria-describedby', errEl.id);
              } else {
                control.removeAttribute('aria-describedby');
              }
              if (hasErr && !firstInvalidControl) {
                firstInvalidControl = control;
              }
            }
          }
        }
      });
      return firstInvalidControl;
    }

    function showFeedback(type, message, focusFeedback = true) {
      feedbackEl.className = `mv-alert mv-alert--${type}`;
      feedbackEl.textContent = message;
      feedbackEl.hidden = false;
      if (focusFeedback) {
        if (typeof feedbackEl.scrollIntoView === 'function') {
          feedbackEl.scrollIntoView({ behavior: prefersReducedMotion ? 'auto' : 'smooth', block: 'nearest' });
        }
        if (typeof feedbackEl.focus === 'function') {
          feedbackEl.focus({ preventScroll: true });
        }
      }
    }

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!feedbackEl || !submitBtn) {
        return;
      }

      clearFieldErrors();
      const formData = new FormData(form);
      const payload = {
        name: String(formData.get('contact_name') || formData.get('name') || '').trim(),
        email: String(formData.get('email') || '').trim(),
        phone: String(formData.get('phone') || '').trim(),
        topic: String(formData.get('topic') || 'konsultacja'),
        message: String(formData.get('message') || '').trim(),
        rodo: formData.get('rodo') === '1',
        website: String(formData.get('website') || '').trim(),
      };

      submitBtn.disabled = true;
      submitBtn.classList.add('is-loading');
      feedbackEl.hidden = true;
      feedbackEl.className = 'mv-alert';

      try {
        const response = await fetch(`${restRoot}/contact`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify(payload),
        });
        const data = await response.json();

        if (!response.ok || !data.sent) {
          const firstInvalid = data && data.field_errors ? applyFieldErrors(data.field_errors) : null;
          showFeedback('error', (data && data.message) || 'Sprawdź poprawność pól formularza.', !firstInvalid);
          if (firstInvalid) {
            if (typeof firstInvalid.scrollIntoView === 'function') {
              firstInvalid.scrollIntoView({ behavior: prefersReducedMotion ? 'auto' : 'smooth', block: 'center' });
            }
            if (typeof firstInvalid.focus === 'function') {
              firstInvalid.focus({ preventScroll: true });
            }
          }
          return;
        }

        showFeedback('success', data.message);
        form.reset();
        clearFieldErrors();

        if (typeof window.moduvanTrack === 'function') {
          window.moduvanTrack('generate_lead', {
            lead_source: 'contact_form',
            topic: payload.topic,
          });
        }
      } catch (_err) {
        showFeedback('error', 'Błąd połączenia podczas wysyłki wiadomości.');
      } finally {
        submitBtn.disabled = false;
        submitBtn.classList.remove('is-loading');
      }
    });
  }

  function initProjectGalleryLightbox() {
    const heroMedia = document.querySelector('.single-realizacja .mv-project-single-hero .mv-hero-split__media');
    const galleryFigures = Array.from(document.querySelectorAll('.single-realizacja .wp-block-gallery figure.wp-block-image'));
    const containers = [];
    if (heroMedia) {
      containers.push(heroMedia);
    }
    galleryFigures.forEach((fig) => containers.push(fig));

    if (containers.length === 0) {
      return;
    }

    const items = [];
    const triggerIndexMap = new Map();

    containers.forEach((container) => {
      const img = container.querySelector('img');
      if (!img) {
        return;
      }
      const figcaption = container.querySelector('figcaption');
      const caption = figcaption ? figcaption.textContent.trim() : (img.alt || '').trim();
      const src = img.currentSrc || img.getAttribute('src') || '';
      if (!src) {
        return;
      }
      const idx = items.length;
      items.push({
        src,
        alt: img.alt || caption || 'Zdjęcie realizacji ModuVan',
        caption,
        trigger: container,
      });
      triggerIndexMap.set(container, idx);

      container.classList.add('mv-gallery-zoomable');
      container.setAttribute('tabindex', '0');
      container.setAttribute('role', 'button');
      container.setAttribute('aria-label', `Powiększ zdjęcie: ${caption || img.alt || idx + 1}`);
    });

    if (items.length === 0) {
      return;
    }

    let dialogEl = null;
    let imgEl = null;
    let captionEl = null;
    let counterEl = null;
    let prevBtn = null;
    let nextBtn = null;
    let currentIndex = 0;
    let lastTriggerEl = null;

    function buildDialog() {
      if (dialogEl) {
        return;
      }
      dialogEl = document.createElement('dialog');
      dialogEl.className = 'mv-lightbox';
      dialogEl.setAttribute('aria-label', 'Powiększenie zdjęcia realizacji');
      dialogEl.innerHTML =
        '<div class="mv-lightbox__frame">' +
          '<div class="mv-lightbox__top">' +
            '<span class="mv-lightbox__counter mv-mono" data-mv-lb-counter></span>' +
            '<button type="button" class="mv-lightbox__close" data-mv-lb-close aria-label="Zamknij powiększenie">Zamknij &times;</button>' +
          '</div>' +
          '<div class="mv-lightbox__stage">' +
            '<button type="button" class="mv-lightbox__nav mv-lightbox__nav--prev" data-mv-lb-prev aria-label="Poprzednie zdjęcie">&larr;</button>' +
            '<img class="mv-lightbox__img" data-mv-lb-img alt="">' +
            '<button type="button" class="mv-lightbox__nav mv-lightbox__nav--next" data-mv-lb-next aria-label="Następne zdjęcie">&rarr;</button>' +
          '</div>' +
          '<p class="mv-lightbox__caption" data-mv-lb-caption></p>' +
        '</div>';

      document.body.appendChild(dialogEl);
      imgEl = dialogEl.querySelector('[data-mv-lb-img]');
      captionEl = dialogEl.querySelector('[data-mv-lb-caption]');
      counterEl = dialogEl.querySelector('[data-mv-lb-counter]');
      prevBtn = dialogEl.querySelector('[data-mv-lb-prev]');
      nextBtn = dialogEl.querySelector('[data-mv-lb-next]');
      const closeBtn = dialogEl.querySelector('[data-mv-lb-close]');

      if (items.length <= 1) {
        if (prevBtn) prevBtn.hidden = true;
        if (nextBtn) nextBtn.hidden = true;
      }

      if (closeBtn) {
        closeBtn.addEventListener('click', closeLightbox);
      }
      if (prevBtn) {
        prevBtn.addEventListener('click', () => showSlide(currentIndex - 1));
      }
      if (nextBtn) {
        nextBtn.addEventListener('click', () => showSlide(currentIndex + 1));
      }
      dialogEl.addEventListener('click', (e) => {
        if (e.target === dialogEl) {
          closeLightbox();
        }
      });
      dialogEl.addEventListener('close', () => {
        if (lastTriggerEl && typeof lastTriggerEl.focus === 'function') {
          lastTriggerEl.focus();
        }
        lastTriggerEl = null;
      });
      dialogEl.addEventListener('keydown', (e) => {
        if (items.length <= 1) {
          return;
        }
        if (e.key === 'ArrowLeft') {
          e.preventDefault();
          showSlide(currentIndex - 1);
        } else if (e.key === 'ArrowRight') {
          e.preventDefault();
          showSlide(currentIndex + 1);
        }
      });
    }

    function showSlide(nextIdx) {
      currentIndex = (nextIdx + items.length) % items.length;
      const entry = items[currentIndex];
      if (imgEl) {
        imgEl.src = entry.src;
        imgEl.alt = entry.alt;
      }
      if (captionEl) {
        captionEl.textContent = entry.caption || entry.alt;
      }
      if (counterEl) {
        counterEl.textContent = `${currentIndex + 1} / ${items.length}`;
      }
    }

    function openLightbox(idx, triggerEl) {
      buildDialog();
      lastTriggerEl = triggerEl || null;
      showSlide(idx);
      if (typeof dialogEl.showModal === 'function') {
        dialogEl.showModal();
      } else {
        dialogEl.setAttribute('open', '');
      }
    }

    function closeLightbox() {
      if (!dialogEl) {
        return;
      }
      if (typeof dialogEl.close === 'function') {
        dialogEl.close();
      } else {
        dialogEl.removeAttribute('open');
      }
    }

    triggerIndexMap.forEach((idx, trigger) => {
      trigger.addEventListener('click', () => openLightbox(idx, trigger));
      trigger.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          openLightbox(idx, trigger);
        }
      });
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    initFaqAccordions();
    initScrollReveal();
    initContactForm();
    initProjectGalleryLightbox();
  });
})();
