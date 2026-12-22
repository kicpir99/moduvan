(function () {
  const cfg = window.moduvanGa4Config || { ga4Id: '' };
  const COOKIE_NAME = 'mv_consent';
  window.dataLayer = window.dataLayer || [];

  function readConsent() {
    const match = document.cookie.match(/(?:^|;\s*)mv_consent=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : null;
  }

  function writeConsent(val) {
    const maxAge = 60 * 60 * 24 * 180;
    document.cookie = `${COOKIE_NAME}=${encodeURIComponent(val)}; Path=/; Max-Age=${maxAge}; SameSite=Lax`;
  }

  let gaLoaded = false;
  function loadGaIfConsented() {
    if (gaLoaded || readConsent() !== 'analytics' || !cfg.ga4Id) {
      return;
    }
    gaLoaded = true;
    window.gtag = function () {
      window.dataLayer.push(arguments);
    };
    window.gtag('js', new Date());
    window.gtag('config', cfg.ga4Id, { anonymize_ip: true });

    const s = document.createElement('script');
    s.async = true;
    s.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(cfg.ga4Id)}`;
    document.head.appendChild(s);
  }

  window.moduvanTrack = function (eventName, params) {
    if (!eventName) {
      return;
    }
    const consent = readConsent();
    window.dataLayer.push({
      event: eventName,
      consent_mode: consent || 'unset',
      ...(params || {}),
    });
    if (consent === 'analytics' && typeof window.gtag === 'function') {
      window.gtag('event', eventName, params || {});
    }
  };

  document.addEventListener('DOMContentLoaded', () => {
    const banner = document.querySelector('[data-mv-cookie-banner]');
    if (!banner) {
      return;
    }

    if (!readConsent()) {
      banner.hidden = false;
    } else {
      loadGaIfConsented();
    }

    const acceptBtn = banner.querySelector('[data-mv-consent-accept]');
    const rejectBtn = banner.querySelector('[data-mv-consent-reject]');

    if (acceptBtn) {
      acceptBtn.addEventListener('click', () => {
        writeConsent('analytics');
        banner.hidden = true;
        loadGaIfConsented();
        window.moduvanTrack('consent_updated', { analytics: true });
      });
    }

    if (rejectBtn) {
      rejectBtn.addEventListener('click', () => {
        writeConsent('necessary');
        banner.hidden = true;
      });
    }

    document.querySelectorAll('[data-mv-open-consent]').forEach((btn) => {
      btn.addEventListener('click', () => {
        banner.hidden = false;
      });
    });
  });
})();
