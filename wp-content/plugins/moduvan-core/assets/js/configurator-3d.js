import * as THREE from '../vendor/three.module.js';

const finishTextureCache = new Map();
let numberFlowReadyPromise = null;

function ensureNumberFlow() {
  if (typeof window === 'undefined' || typeof customElements === 'undefined') {
    return null;
  }
  if (!numberFlowReadyPromise) {
    numberFlowReadyPromise = import('../vendor/number-flow.module.js')
      .then(() => customElements.whenDefined('number-flow'))
      .catch(() => null);
  }
  return numberFlowReadyPromise;
}

function prefersReducedMotion() {
  return (
    typeof window !== 'undefined' &&
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches
  );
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
  el.transformTiming = { duration: 420, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' };
  el.spinTiming = { duration: 480, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' };
  el.opacityTiming = { duration: 260, easing: 'ease-out' };

  if (typeof el.update === 'function') {
    el._mvHydrated = true;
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

export function readBootstrap() {
  if (typeof window !== 'undefined' && window.moduvanConfiguratorBootstrap) {
    return window.moduvanConfiguratorBootstrap;
  }
  if (typeof document !== 'undefined') {
    const jsonEl = document.getElementById('mv-configurator-data');
    if (jsonEl && jsonEl.textContent) {
      try {
        return JSON.parse(jsonEl.textContent);
      } catch (_err) {
        return null;
      }
    }
  }
  return null;
}

function computeLocalSpaceMetrics(canonicalModules, modulesCatalog, van) {
  const vanW = Number(van.width_mm || 0);
  const vanL = Number(van.length_mm || 0);
  const bayMm2 = vanW * vanL;
  const floorM2 = Math.round((bayMm2 / 1000000) * 100) / 100;

  const rects = canonicalModules
    .map((modId) => {
      const aabb = modulesCatalog[modId] && modulesCatalog[modId].aabb_by_van && modulesCatalog[modId].aabb_by_van[van.id];
      if (!aabb) {
        return null;
      }
      return {
        x0: Number(aabb.x[0]),
        x1: Number(aabb.x[1]),
        z0: Number(aabb.z[0]),
        z1: Number(aabb.z[1]),
      };
    })
    .filter(Boolean);

  const rectArea = (r) => Math.max(0, r.x1 - r.x0) * Math.max(0, r.z1 - r.z0);
  const intersect2 = (a, b) => ({
    x0: Math.max(a.x0, b.x0),
    x1: Math.min(a.x1, b.x1),
    z0: Math.max(a.z0, b.z0),
    z1: Math.min(a.z1, b.z1),
  });

  let unionMm2 = 0;
  for (let i = 0; i < rects.length; i++) {
    unionMm2 += rectArea(rects[i]);
  }
  for (let i = 0; i < rects.length; i++) {
    for (let j = i + 1; j < rects.length; j++) {
      unionMm2 -= rectArea(intersect2(rects[i], rects[j]));
    }
  }
  for (let i = 0; i < rects.length; i++) {
    for (let j = i + 1; j < rects.length; j++) {
      for (let k = j + 1; k < rects.length; k++) {
        unionMm2 += rectArea(intersect2(intersect2(rects[i], rects[j]), rects[k]));
      }
    }
  }

  unionMm2 = Math.max(0, Math.min(bayMm2, unionMm2));
  const occupiedM2 = Math.round((unionMm2 / 1000000) * 100) / 100;
  const freeM2 = Math.round(Math.max(0, floorM2 - occupiedM2) * 100) / 100;
  const occupiedPct = floorM2 > 0 ? Math.round((occupiedM2 / floorM2) * 100) : 0;

  let aisleMm = vanW;
  const partialRects = rects.filter((r) => (r.x1 - r.x0) < Math.round(vanW * 0.85));
  for (let i = 0; i < partialRects.length; i++) {
    const r = partialRects[i];
    const singleGap = Math.max(r.x0, vanW - r.x1);
    aisleMm = Math.min(aisleMm, singleGap);

    for (let j = i + 1; j < partialRects.length; j++) {
      const o = partialRects[j];
      if (Math.min(r.z1, o.z1) > Math.max(r.z0, o.z0)) {
        const gap = Math.max(0, Math.max(r.x0, o.x0) - Math.min(r.x1, o.x1));
        aisleMm = Math.min(aisleMm, gap);
      }
    }
  }

  return {
    floor_area_m2: floorM2,
    occupied_area_m2: occupiedM2,
    free_area_m2: freeM2,
    occupied_pct: occupiedPct,
    aisle_width_mm: aisleMm,
  };
}

function buildLocalBreakdownAndTotals(van, canonicalModules, modulesCatalog, finish, canonicalAddons, addonsCatalog) {
  let totalPrice = Number(van.base_price || 0);
  let totalWeightKg = Number(van.base_weight_kg || 0);

  const breakdown = [
    {
      key: 'base',
      label: van.base_label || `Baza ${van.id}`,
      price: Number(van.base_price || 0),
      weight_kg: Number(van.base_weight_kg || 0),
    },
  ];

  canonicalModules.forEach((modId) => {
    const mod = modulesCatalog[modId];
    totalPrice += Number(mod.price || 0);
    totalWeightKg += Number(mod.weight_kg || 0);
    breakdown.push({
      key: modId,
      label: mod.label,
      price: Number(mod.price || 0),
      weight_kg: Number(mod.weight_kg || 0),
    });
  });

  totalPrice += Number(finish.price || 0);
  breakdown.push({
    key: finish.id,
    label: `Wykończenie: ${finish.label}`,
    price: Number(finish.price || 0),
    weight_kg: 0,
  });

  canonicalAddons.forEach((addonId) => {
    const addon = addonsCatalog[addonId];
    totalPrice += Number(addon.price || 0);
    totalWeightKg += Number(addon.weight_kg || 0);
    breakdown.push({
      key: addonId,
      label: `Dodatek: ${addon.label}`,
      price: Number(addon.price || 0),
      weight_kg: Number(addon.weight_kg || 0),
    });
  });

  return { total_price: totalPrice, total_weight_kg: totalWeightKg, breakdown };
}

export function evaluateSelectionLocally(catalog, selection) {
  const vanSizes = (catalog && catalog.van_sizes) || {};
  const modulesCatalog = (catalog && catalog.modules) || {};
  const finishesCatalog = (catalog && catalog.finishes) || {};
  const addonsCatalog = (catalog && catalog.addons) || {};

  const vanSize = selection && selection.van_size;
  if (!vanSize || !vanSizes[vanSize]) {
    return {
      valid: false,
      code: 'invalid_van_size',
      message: 'Wybrany rozmiar vana jest niedostępny. Dostępne rozmiary to L1 oraz L2.',
      collisions: [],
      total_price: null,
      total_weight_kg: null,
      breakdown: [],
    };
  }
  const van = vanSizes[vanSize];

  const finishId = selection && selection.finish;
  if (!finishId || !finishesCatalog[finishId]) {
    return {
      valid: false,
      code: 'invalid_finish',
      message: 'Wybrane wykończenie jest niedostępne.',
      collisions: [],
      total_price: null,
      total_weight_kg: null,
      breakdown: [],
    };
  }
  const finish = finishesCatalog[finishId];

  const rawModules = (selection && Array.isArray(selection.modules)) ? selection.modules : [];
  if (rawModules.length === 0) {
    return {
      valid: false,
      code: 'no_modules_selected',
      message: 'Wybierz co najmniej jeden moduł zabudowy, aby wyliczyć zestaw.',
      collisions: [],
      space_metrics: computeLocalSpaceMetrics([], modulesCatalog, van),
      total_price: null,
      total_weight_kg: null,
      breakdown: [],
    };
  }

  const seenModules = new Set();
  const seenGroups = new Set();
  for (const modId of rawModules) {
    if (typeof modId !== 'string' || !modulesCatalog[modId]) {
      return {
        valid: false,
        code: 'invalid_module',
        message: 'Wybrano nieznany lub niedostępny moduł zabudowy.',
        collisions: [],
        total_price: null,
        total_weight_kg: null,
        breakdown: [],
      };
    }
    if (seenModules.has(modId)) {
      return {
        valid: false,
        code: 'duplicate_module_group',
        message: 'Ten sam moduł został wskazany wielokrotnie.',
        collisions: [],
        total_price: null,
        total_weight_kg: null,
        breakdown: [],
      };
    }
    const group = modulesCatalog[modId].group;
    if (seenGroups.has(group)) {
      return {
        valid: false,
        code: 'duplicate_module_group',
        message: 'W jednej grupie można wybrać tylko jeden wariant modułu.',
        collisions: [],
        total_price: null,
        total_weight_kg: null,
        breakdown: [],
      };
    }
    seenModules.add(modId);
    seenGroups.add(group);
  }

  const canonicalModules = Object.keys(modulesCatalog).filter((id) => seenModules.has(id));
  for (const modId of canonicalModules) {
    const aabb = modulesCatalog[modId].aabb_by_van && modulesCatalog[modId].aabb_by_van[vanSize];
    if (
      !aabb ||
      aabb.x[0] < 0 || aabb.x[1] > van.width_mm ||
      aabb.y[0] < 0 || aabb.y[1] > van.height_mm ||
      aabb.z[0] < 0 || aabb.z[1] > van.length_mm
    ) {
      return {
        valid: false,
        code: 'out_of_bounds',
        message: `Moduł "${modulesCatalog[modId].label}" nie mieści się w przestrzeni ładunkowej ${van.label}.`,
        collisions: [],
        total_price: null,
        total_weight_kg: null,
        breakdown: [],
      };
    }
  }

  const rawAddons = (selection && Array.isArray(selection.addons)) ? selection.addons : [];
  const seenAddons = new Set();
  for (const addonId of rawAddons) {
    if (typeof addonId === 'string' && addonsCatalog[addonId]) {
      seenAddons.add(addonId);
    }
  }
  const canonicalAddons = Object.keys(addonsCatalog).filter((id) => seenAddons.has(id));

  const spaceMetrics = computeLocalSpaceMetrics(canonicalModules, modulesCatalog, van);
  const calc = buildLocalBreakdownAndTotals(van, canonicalModules, modulesCatalog, finish, canonicalAddons, addonsCatalog);

  const collisions = [];
  for (let i = 0; i < canonicalModules.length; i++) {
    for (let j = i + 1; j < canonicalModules.length; j++) {
      const idA = canonicalModules[i];
      const idB = canonicalModules[j];
      const boxA = modulesCatalog[idA].aabb_by_van[vanSize];
      const boxB = modulesCatalog[idB].aabb_by_van[vanSize];

      const overlapX = Math.min(boxA.x[1], boxB.x[1]) - Math.max(boxA.x[0], boxB.x[0]);
      const overlapY = Math.min(boxA.y[1], boxB.y[1]) - Math.max(boxA.y[0], boxB.y[0]);
      const overlapZ = Math.min(boxA.z[1], boxB.z[1]) - Math.max(boxA.z[0], boxB.z[0]);

      if (overlapX > 0 && overlapY > 0 && overlapZ > 0) {
        collisions.push({
          module_a: idA,
          module_b: idB,
          module_a_label: modulesCatalog[idA].label,
          module_b_label: modulesCatalog[idB].label,
          overlap_x_mm: overlapX,
          overlap_y_mm: overlapY,
          overlap_z_mm: overlapZ,
          overlap_aabb: {
            x: [Math.max(boxA.x[0], boxB.x[0]), Math.min(boxA.x[1], boxB.x[1])],
            y: [Math.max(boxA.y[0], boxB.y[0]), Math.min(boxA.y[1], boxB.y[1])],
            z: [Math.max(boxA.z[0], boxB.z[0]), Math.min(boxA.z[1], boxB.z[1])],
          },
        });
      }
    }
  }

  if (collisions.length > 0) {
    const first = collisions[0];
    return {
      valid: false,
      code: 'module_collision',
      message: `Kolizja zabudowy w wanie ${vanSize}: moduły "${first.module_a_label}" i "${first.module_b_label}" zachodzą na siebie na długości o ${first.overlap_z_mm} mm. Wybierz krótszy wariant modułu lub przełącz van na rozmiar L2.`,
      collisions,
      space_metrics: spaceMetrics,
      total_price: null,
      total_weight_kg: null,
      breakdown: [],
      estimated_weight_kg: calc.total_weight_kg,
      selected_breakdown: calc.breakdown,
      canonical: {
        van_size: vanSize,
        modules: canonicalModules,
        finish: finishId,
        addons: canonicalAddons,
      },
    };
  }

  return {
    valid: true,
    code: 'ok',
    message: 'Konfiguracja poprawna.',
    collisions: [],
    space_metrics: spaceMetrics,
    total_price: calc.total_price,
    total_weight_kg: calc.total_weight_kg,
    currency: catalog.currency || 'PLN',
    breakdown: calc.breakdown,
    canonical: {
      van_size: vanSize,
      modules: canonicalModules,
      finish: finishId,
      addons: canonicalAddons,
    },
  };
}

function evaluationsMatch(localEval, serverEval) {
  if (!localEval || !serverEval) {
    return false;
  }
  if (Boolean(localEval.valid) !== Boolean(serverEval.valid)) {
    return false;
  }
  if (localEval.code !== serverEval.code) {
    return false;
  }
  if ((localEval.total_price ?? null) !== (serverEval.total_price ?? null)) {
    return false;
  }
  if ((localEval.total_weight_kg ?? null) !== (serverEval.total_weight_kg ?? null)) {
    return false;
  }
  if ((localEval.estimated_weight_kg ?? null) !== (serverEval.estimated_weight_kg ?? null)) {
    return false;
  }
  const localCols = Array.isArray(localEval.collisions) ? localEval.collisions.length : 0;
  const serverCols = Array.isArray(serverEval.collisions) ? serverEval.collisions.length : 0;
  if (localCols !== serverCols) {
    return false;
  }
  const localRows = Array.isArray(localEval.breakdown) ? localEval.breakdown.length : 0;
  const serverRows = Array.isArray(serverEval.breakdown) ? serverEval.breakdown.length : 0;
  if (localRows !== serverRows) {
    return false;
  }
  if (serverEval.space_metrics && localEval.space_metrics) {
    if (localEval.space_metrics.occupied_pct !== serverEval.space_metrics.occupied_pct) {
      return false;
    }
  }
  return true;
}

export function parseSelectionFromQuery(search, catalog) {
  if (!search || !catalog || !catalog.van_sizes || !catalog.modules || !catalog.finishes) {
    return null;
  }

  const params = new URLSearchParams(String(search));
  const hasAny = ['van_size', 'modules', 'finish', 'addons'].some((key) => params.has(key));
  if (!hasAny) {
    return null;
  }

  const defaults = catalog.defaults || {};
  const defaultVan = defaults.van_size && catalog.van_sizes[defaults.van_size] ? defaults.van_size : 'L1';
  const defaultFinish = defaults.finish && catalog.finishes[defaults.finish] ? defaults.finish : 'birch_plywood';

  const rawVan = params.get('van_size');
  const vanSize = rawVan && catalog.van_sizes[rawVan] ? rawVan : defaultVan;

  const rawFinish = params.get('finish');
  const finish = rawFinish && catalog.finishes[rawFinish] ? rawFinish : defaultFinish;

  let modules = Array.isArray(defaults.modules) ? [...defaults.modules] : [];
  if (params.has('modules')) {
    const rawMods = String(params.get('modules') || '')
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean);
    const seenGroups = new Set();
    const seenMods = new Set();
    modules = [];
    rawMods.forEach((modId) => {
      const mod = catalog.modules[modId];
      if (!mod || seenMods.has(modId) || seenGroups.has(mod.group)) {
        return;
      }
      seenMods.add(modId);
      seenGroups.add(mod.group);
      modules.push(modId);
    });
  }

  const addonsCatalog = catalog.addons || {};
  let addons = [];
  if (params.has('addons')) {
    const seenAddons = new Set();
    String(params.get('addons') || '')
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean)
      .forEach((addonId) => {
        if (addonsCatalog[addonId] && !seenAddons.has(addonId)) {
          seenAddons.add(addonId);
          addons.push(addonId);
        }
      });
  }

  return {
    van_size: vanSize,
    modules,
    finish,
    addons,
  };
}

export function initConfigurator(container, data) {
  ensureNumberFlow();

  const { catalog, initialEvaluation, restBase, pdfBaseUrl, b2bUrl } = data;
  const form = container.querySelector('[data-mv-form]');
  const canvas = container.querySelector('[data-mv-canvas]');
  const plan2dEl = container.querySelector('[data-mv-plan2d]');
  const plan2dControlsEl = container.querySelector('[data-mv-plan2d-controls]');
  const plan2dZoomInBtn = container.querySelector('[data-mv-plan2d-zoom-in]');
  const plan2dZoomOutBtn = container.querySelector('[data-mv-plan2d-zoom-out]');
  const plan2dZoomLabelEl = container.querySelector('[data-mv-plan2d-zoom-label]');
  const stage3dControlsEl = container.querySelector('[data-mv-3d-controls]');
  const zoom3dInBtn = container.querySelector('[data-mv-3d-zoom-in]');
  const zoom3dOutBtn = container.querySelector('[data-mv-3d-zoom-out]');
  const toggleOrbitBtn = container.querySelector('[data-mv-toggle-orbit]');
  const stageHintEl = container.querySelector('[data-mv-stage-hint]');
  const bayLabelEl = container.querySelector('[data-mv-bay-label]');
  const bayDimsEl = container.querySelector('[data-mv-bay-dims]');
  const nfBayLEl = container.querySelector('[data-mv-nf="bay-l"]');
  const nfBayWEl = container.querySelector('[data-mv-nf="bay-w"]');
  const nfBayHEl = container.querySelector('[data-mv-nf="bay-h"]');
  const nfSpaceM2El = container.querySelector('[data-mv-nf="space-m2"]');
  const nfSpacePctEl = container.querySelector('[data-mv-nf="space-pct"]');
  const nfWeightEl = container.querySelector('[data-mv-nf="weight"]');
  const weightPrefixEl = container.querySelector('[data-mv-weight-prefix]');
  const weightEl = container.querySelector('[data-mv-weight]');
  const spaceEl = container.querySelector('[data-mv-space]');
  const fitStatusEl = container.querySelector('[data-mv-fit-status]');
  const alertWrapEl = container.querySelector('[data-mv-alert-wrap]');
  const alertEl = container.querySelector('[data-mv-alert]');
  const alertTextEl = container.querySelector('[data-mv-alert-text]');
  const fixL2Btn = container.querySelector('[data-mv-fix-l2]');
  const breakdownEl = container.querySelector('[data-mv-breakdown]');
  const totalEl = container.querySelector('[data-mv-total]');
  const totalWrapEl = container.querySelector('[data-mv-total-wrap]');
  const totalBlockedEl = container.querySelector('[data-mv-total-blocked]');
  const nfTotalEl = container.querySelector('[data-mv-nf="total"]');
  const dockTotalWrapEl = container.querySelector('[data-mv-dock-total-wrap]');
  const dockBlockedEl = container.querySelector('[data-mv-dock-blocked]');
  const nfDockTotalEl = container.querySelector('[data-mv-nf="dock-total"]');
  const dockAddBtn = container.querySelector('[data-mv-dock-add]');
  const scrollSummaryBtn = container.querySelector('[data-mv-scroll-summary]');
  const mobileTotalWrapEl = container.querySelector('[data-mv-mobile-total-wrap]');
  const mobileBlockedEl = container.querySelector('[data-mv-mobile-blocked]');
  const nfMobileTotalEl = container.querySelector('[data-mv-nf="mobile-total"]');
  const mobileAddBtn = container.querySelector('[data-mv-mobile-add]');
  const mobileInspectBtn = container.querySelector('[data-mv-mobile-inspect]');
  const addBtn = container.querySelector('[data-mv-add-to-cart]');
  const addButtons = [addBtn, dockAddBtn, mobileAddBtn].filter(Boolean);
  const copyLinkBtn = container.querySelector('[data-mv-copy-link]');
  const copyLinkLabelEl = container.querySelector('[data-mv-copy-link-label]');
  const pdfLink = container.querySelector('[data-mv-pdf-link]');
  const b2bLink = container.querySelector('[data-mv-b2b-link]');
  const b2bCustomLink = container.querySelector('[data-mv-b2b-custom-link]');
  const successWrapEl = container.querySelector('[data-mv-success-wrap]');
  const successEl = container.querySelector('[data-mv-success]');
  const successTextEl = container.querySelector('[data-mv-success-text]');
  const viewButtons = Array.from(container.querySelectorAll('[data-mv-view]'));
  const resetBtn = container.querySelector('[data-mv-reset-view]');

  let currentEvaluation = initialEvaluation;
  let currentMode = 'iso';
  let requestSeq = 0;
  let verifyTimer = null;
  let activeVerifyController = null;
  let isSubmittingCart = false;
  let hasRenderedEval = false;
  let editCartItemKey = typeof window !== 'undefined'
    ? (new URLSearchParams(window.location.search).get('edit_cart_item') || '').trim()
    : '';

  function syncEditModeButtonLabels() {
    if (!editCartItemKey) {
      return;
    }
    if (addBtn) {
      const labelSpan = addBtn.querySelector('span');
      if (labelSpan) {
        labelSpan.textContent = 'Zapisz zmiany w koszyku';
      }
    }
    if (dockAddBtn) {
      dockAddBtn.textContent = 'Zapisz w koszyku';
    }
    if (mobileAddBtn) {
      mobileAddBtn.textContent = 'Zapisz w koszyku';
    }
  }

  const plan2dController = createPlan2DController(plan2dEl, plan2dZoomLabelEl);

  const sceneController = createSceneController(canvas, catalog, () => {
    setViewMode('plan2d');
  });

  function readSelection() {
    const vanInput = form.querySelector('input[name="mv_van_size"]:checked');
    const bedInput = form.querySelector('input[name="mv_group_bed"]:checked');
    const kitchenInput = form.querySelector('input[name="mv_group_kitchen"]:checked');
    const worktopInput = form.querySelector('input[name="mv_group_worktop"]:checked');
    const finishInput = form.querySelector('input[name="mv_finish"]:checked');

    const modules = [];
    if (bedInput && bedInput.value) {
      modules.push(bedInput.value);
    }
    if (kitchenInput && kitchenInput.value) {
      modules.push(kitchenInput.value);
    }
    if (worktopInput && worktopInput.value) {
      modules.push(worktopInput.value);
    }

    const addons = Array.from(form.querySelectorAll('input[name="mv_addons[]"]:checked'))
      .map((input) => input.value)
      .filter(Boolean);

    return {
      van_size: vanInput ? vanInput.value : 'L1',
      modules,
      finish: finishInput ? finishInput.value : 'birch_plywood',
      addons,
    };
  }

  function syncSelectedStyles() {
    const inputs = form.querySelectorAll('input[type="radio"], input[type="checkbox"]');
    inputs.forEach((input) => {
      const label = input.closest('.mv-choice');
      if (label) {
        label.classList.toggle('is-selected', input.checked);
      }
    });
  }

  function formatPln(amount) {
    if (typeof amount !== 'number' || Number.isNaN(amount)) {
      return '—';
    }
    return new Intl.NumberFormat('pl-PL', {
      maximumFractionDigits: 0,
    }).format(amount) + ' zł';
  }

  function formatM2(val) {
    if (typeof val !== 'number' || Number.isNaN(val)) {
      return '—';
    }
    return val.toFixed(2).replace('.', ',');
  }

  function syncUrlWithSelection(selection) {
    if (typeof window === 'undefined' || !window.history || typeof window.history.replaceState !== 'function') {
      return;
    }
    const params = new URLSearchParams({
      van_size: selection.van_size,
      modules: (selection.modules || []).join(','),
      finish: selection.finish,
    });
    if (selection.addons && selection.addons.length > 0) {
      params.set('addons', selection.addons.join(','));
    }
    if (editCartItemKey) {
      params.set('edit_cart_item', editCartItemKey);
    }
    const nextUrl = `${window.location.pathname}?${params.toString()}${window.location.hash || ''}`;
    window.history.replaceState(null, '', nextUrl);
  }

  function applySelectionToForm(selection) {
    if (!selection) {
      return;
    }
    const vanRadio = form.querySelector(`input[name="mv_van_size"][value="${selection.van_size}"]`);
    if (vanRadio) {
      vanRadio.checked = true;
    }
    const finishRadio = form.querySelector(`input[name="mv_finish"][value="${selection.finish}"]`);
    if (finishRadio) {
      finishRadio.checked = true;
    }

    const selectedModByGroup = {};
    (selection.modules || []).forEach((modId) => {
      const mod = catalog.modules[modId];
      if (mod && mod.group) {
        selectedModByGroup[mod.group] = modId;
      }
    });

    ['bed', 'kitchen', 'worktop'].forEach((group) => {
      const targetVal = selectedModByGroup[group] || '';
      const groupRadio = form.querySelector(`input[name="mv_group_${group}"][value="${targetVal}"]`);
      if (groupRadio) {
        groupRadio.checked = true;
      }
    });

    const addonSet = new Set(selection.addons || []);
    form.querySelectorAll('input[name="mv_addons[]"]').forEach((checkbox) => {
      checkbox.checked = addonSet.has(checkbox.value);
    });
  }

  function setCollapsible(wrapEl, open) {
    if (!wrapEl) {
      return;
    }
    wrapEl.classList.toggle('is-open', open);
    wrapEl.setAttribute('aria-hidden', open ? 'false' : 'true');
    if ('inert' in wrapEl) {
      wrapEl.inert = !open;
    }
    if (open) {
      wrapEl.removeAttribute('inert');
    } else {
      wrapEl.setAttribute('inert', '');
    }
    wrapEl.querySelectorAll('a[href], button').forEach((focusable) => {
      if (open) {
        focusable.removeAttribute('tabindex');
      } else {
        focusable.setAttribute('tabindex', '-1');
      }
    });
  }

  function swapText(el, nextText, animate) {
    if (!el || el.textContent === nextText) {
      return;
    }
    if (!animate || prefersReducedMotion()) {
      el.textContent = nextText;
      return;
    }
    if (el._mvSwapTimer) {
      clearTimeout(el._mvSwapTimer);
    }
    el.classList.add('is-swapping');
    el._mvSwapTimer = setTimeout(() => {
      el.textContent = nextText;
      el.classList.remove('is-swapping');
    }, 110);
  }

  function setAlert(message, showFixL2) {
    if (!alertEl) {
      return;
    }
    if (!message) {
      if (alertWrapEl) {
        setCollapsible(alertWrapEl, false);
      } else {
        alertEl.hidden = true;
      }
      if (fixL2Btn) {
        fixL2Btn.hidden = true;
      }
      return;
    }

    if (alertTextEl) {
      alertTextEl.textContent = message;
    } else {
      alertEl.textContent = message;
    }
    if (fixL2Btn) {
      fixL2Btn.hidden = !showFixL2;
    }
    if (alertWrapEl) {
      setCollapsible(alertWrapEl, true);
    } else {
      alertEl.hidden = false;
    }
  }

  function setSuccessVisible(visible, text) {
    if (text && successTextEl) {
      successTextEl.textContent = text;
    }
    if (successWrapEl) {
      setCollapsible(successWrapEl, visible);
    } else if (successEl) {
      successEl.hidden = !visible;
    }
  }

  function setViewMode(mode, immediate = false) {
    currentMode = mode;
    viewButtons.forEach((btn) => {
      const isMatch = btn.dataset.mvView === mode;
      btn.classList.toggle('is-active', isMatch);
      btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
    });

    const show2d = mode === 'plan2d' || !sceneController.hasWebGL;
    if (canvas) {
      canvas.hidden = show2d;
    }
    if (plan2dEl) {
      plan2dEl.hidden = !show2d;
    }
    if (plan2dControlsEl) {
      plan2dControlsEl.hidden = !show2d;
    }
    if (stage3dControlsEl) {
      stage3dControlsEl.hidden = show2d;
    }
    if (toggleOrbitBtn) {
      toggleOrbitBtn.hidden = show2d;
    }
    if (stageHintEl) {
      stageHintEl.hidden = false;
      stageHintEl.textContent = show2d
        ? 'Scroll lub +/−: przybliż · Przeciągnij: przesuń'
        : 'Przeciągnij: obróć · Kliknij model lub +/−: przybliż';
    }

    if (show2d) {
      plan2dController.applyTransform();
    } else if (sceneController.hasWebGL) {
      sceneController.resize();
      sceneController.setPreset(mode, immediate);
    }
  }

  function updateSecondaryLinks(selection, isValid) {
    const params = new URLSearchParams({
      van_size: selection.van_size,
      modules: (selection.modules || []).join(','),
      finish: selection.finish,
    });
    if (selection.addons && selection.addons.length > 0) {
      params.set('addons', selection.addons.join(','));
    }

    if (pdfLink && pdfBaseUrl) {
      pdfLink.href = isValid ? `${pdfBaseUrl}?${params.toString()}` : '#';
      pdfLink.classList.toggle('is-disabled', !isValid);
      pdfLink.setAttribute('aria-disabled', isValid ? 'false' : 'true');
    }

    if (b2bLink && b2bUrl) {
      b2bLink.href = isValid ? `${b2bUrl}?${params.toString()}` : b2bUrl;
      b2bLink.classList.toggle('is-disabled', !isValid);
      b2bLink.setAttribute('aria-disabled', isValid ? 'false' : 'true');
    }

    if (b2bCustomLink && b2bUrl) {
      b2bCustomLink.href = isValid ? `${b2bUrl}?${params.toString()}` : b2bUrl;
    }
  }

  function createBreakdownRowElement(row, dimmed, entering) {
    const li = document.createElement('li');
    li.className = 'mv-breakdown__row' + (dimmed ? ' is-dimmed' : '') + (entering ? ' is-entering' : '');
    li.setAttribute('data-mv-row-key', row.key);

    const inner = document.createElement('div');
    inner.className = 'mv-breakdown__row-inner';

    const nameSpan = document.createElement('span');
    nameSpan.className = 'mv-breakdown__label';
    nameSpan.textContent = row.label;

    const priceSpan = document.createElement('span');
    priceSpan.className = 'mv-breakdown__price';

    const nf = document.createElement('number-flow');
    nf.setAttribute('data-mv-row-price', '');
    priceSpan.appendChild(nf);
    priceSpan.appendChild(document.createTextNode(' zł'));

    inner.appendChild(nameSpan);
    inner.appendChild(priceSpan);
    li.appendChild(inner);

    applyNumberFlowValue(nf, Number(row.price || 0), { format: { maximumFractionDigits: 0 } });
    return li;
  }

  function renderBreakdownRows(rows, dimmed) {
    if (!breakdownEl) {
      return;
    }

    const incoming = rows || [];
    const incomingKeys = new Set(incoming.map((r) => r.key));
    const existingByKey = new Map();

    Array.from(breakdownEl.children).forEach((li) => {
      const key = li.getAttribute('data-mv-row-key');
      if (key) {
        existingByKey.set(key, li);
      } else {
        li.remove();
      }
    });

    // Collapse & remove rows no longer in selection.
    existingByKey.forEach((li, key) => {
      if (!incomingKeys.has(key) && !li.classList.contains('is-leaving')) {
        li.classList.add('is-leaving');
        if (li._mvLeaveTimer) {
          clearTimeout(li._mvLeaveTimer);
        }
        li._mvLeaveTimer = setTimeout(() => {
          li.remove();
        }, prefersReducedMotion() ? 0 : 290);
      }
    });

    // Update or smoothly enter rows in exact canonical order.
    let anchor = null;
    incoming.forEach((row) => {
      let li = existingByKey.get(row.key);
      if (li) {
        if (li._mvLeaveTimer) {
          clearTimeout(li._mvLeaveTimer);
          li._mvLeaveTimer = null;
        }
        li.classList.remove('is-leaving', 'is-entering');
        li.classList.toggle('is-dimmed', Boolean(dimmed));

        const labelEl = li.querySelector('.mv-breakdown__label');
        if (labelEl && labelEl.textContent !== row.label) {
          labelEl.textContent = row.label;
        }
        const nf = li.querySelector('[data-mv-row-price]');
        if (nf) {
          applyNumberFlowValue(nf, Number(row.price || 0), { format: { maximumFractionDigits: 0 } });
        }
      } else {
        const shouldAnimateEnter = hasRenderedEval && !prefersReducedMotion();
        li = createBreakdownRowElement(row, Boolean(dimmed), shouldAnimateEnter);
        const refNode = anchor ? anchor.nextElementSibling : breakdownEl.firstElementChild;
        breakdownEl.insertBefore(li, refNode || null);
        if (shouldAnimateEnter) {
          void li.offsetHeight;
          requestAnimationFrame(() => {
            li.classList.remove('is-entering');
          });
        }
      }
      anchor = li;
    });
  }

  function renderEvaluation(selection, evaluation) {
    currentEvaluation = evaluation;
    const van = catalog.van_sizes[selection.van_size] || catalog.van_sizes.L1;
    const animateChanges = hasRenderedEval;

    if (bayLabelEl) {
      swapText(bayLabelEl, `Przestrzeń ${van.id}`, animateChanges);
    }
    if (nfBayLEl && nfBayWEl && nfBayHEl) {
      const dimFmt = { useGrouping: false, maximumFractionDigits: 0 };
      applyNumberFlowValue(nfBayLEl, Number(van.length_mm), { format: dimFmt });
      applyNumberFlowValue(nfBayWEl, Number(van.width_mm), { format: dimFmt });
      applyNumberFlowValue(nfBayHEl, Number(van.height_mm), { format: dimFmt });
    } else if (bayDimsEl) {
      bayDimsEl.textContent = `${van.length_mm} × ${van.width_mm} × ${van.height_mm} mm`;
    }

    const sm = evaluation && evaluation.space_metrics;
    if (nfSpaceM2El && nfSpacePctEl) {
      if (sm && typeof sm.occupied_area_m2 === 'number') {
        applyNumberFlowValue(nfSpaceM2El, Number(sm.occupied_area_m2), {
          format: { minimumFractionDigits: 2, maximumFractionDigits: 2 },
        });
        applyNumberFlowValue(nfSpacePctEl, Number(sm.occupied_pct), {
          format: { useGrouping: false, maximumFractionDigits: 0 },
        });
      }
    } else if (spaceEl) {
      spaceEl.textContent = sm && typeof sm.occupied_area_m2 === 'number'
        ? `${formatM2(sm.occupied_area_m2)} m² (${sm.occupied_pct}%)`
        : '—';
    }

    const collisions = (evaluation && evaluation.collisions) || [];
    const collidingIds = new Set();
    collisions.forEach((col) => {
      if (col.module_a) {
        collidingIds.add(col.module_a);
      }
      if (col.module_b) {
        collidingIds.add(col.module_b);
      }
    });

    form.querySelectorAll('.mv-choice').forEach((choiceEl) => {
      const input = choiceEl.querySelector('input');
      const isCollidingChoice = Boolean(input && input.value && collidingIds.has(input.value));
      choiceEl.classList.toggle('is-colliding', isCollidingChoice);
      const badge = choiceEl.querySelector('[data-mv-conflict-badge]');
      if (badge) {
        badge.hidden = !isCollidingChoice;
      }
    });

    const isValid = Boolean(evaluation && evaluation.valid);
    if (scrollSummaryBtn) {
      scrollSummaryBtn.textContent = isValid ? 'Szczegóły' : 'Zobacz kolizję';
    }
    if (mobileAddBtn) {
      mobileAddBtn.hidden = !isValid;
    }
    if (mobileInspectBtn) {
      mobileInspectBtn.hidden = isValid;
    }

    if (isValid) {
      setAlert('', false);
      if (weightPrefixEl) {
        weightPrefixEl.hidden = true;
      }
      if (nfWeightEl) {
        applyNumberFlowValue(nfWeightEl, Number(evaluation.total_weight_kg || 0), {
          format: { useGrouping: false, maximumFractionDigits: 0 },
        });
      } else if (weightEl) {
        weightEl.textContent = `${evaluation.total_weight_kg} kg`;
      }
      if (fitStatusEl) {
        fitStatusEl.className = 'mv-spec-strip__value mv-status-badge is-ok';
        swapText(fitStatusEl, 'Brak kolizji', animateChanges);
      }

      renderBreakdownRows(evaluation.breakdown || [], false);

      if (totalWrapEl && totalBlockedEl) {
        totalWrapEl.hidden = false;
        totalBlockedEl.hidden = true;
      }
      if (dockTotalWrapEl && dockBlockedEl) {
        dockTotalWrapEl.hidden = false;
        dockBlockedEl.hidden = true;
      }
      if (mobileTotalWrapEl && mobileBlockedEl) {
        mobileTotalWrapEl.hidden = false;
        mobileBlockedEl.hidden = true;
      }
      if (nfTotalEl) {
        applyNumberFlowValue(nfTotalEl, Number(evaluation.total_price || 0), {
          format: { maximumFractionDigits: 0 },
        });
      } else if (totalEl) {
        totalEl.textContent = formatPln(evaluation.total_price);
      }
      if (nfDockTotalEl) {
        applyNumberFlowValue(nfDockTotalEl, Number(evaluation.total_price || 0), {
          format: { maximumFractionDigits: 0 },
        });
      }
      if (nfMobileTotalEl) {
        applyNumberFlowValue(nfMobileTotalEl, Number(evaluation.total_price || 0), {
          format: { maximumFractionDigits: 0 },
        });
      }
      addButtons.forEach((btn) => {
        btn.disabled = isSubmittingCart;
      });
    } else {
      const message = evaluation && evaluation.message
        ? evaluation.message
        : 'Wybrany układ wymaga korekty.';
      const isCollision = evaluation && evaluation.code === 'module_collision';
      setAlert(message, Boolean(isCollision && selection.van_size === 'L1'));

      const estWeight = evaluation && typeof evaluation.estimated_weight_kg === 'number'
        ? evaluation.estimated_weight_kg
        : null;
      if (weightPrefixEl) {
        weightPrefixEl.hidden = estWeight === null;
      }
      if (nfWeightEl && estWeight !== null) {
        applyNumberFlowValue(nfWeightEl, Number(estWeight), {
          format: { useGrouping: false, maximumFractionDigits: 0 },
        });
      } else if (weightEl && !nfWeightEl) {
        weightEl.textContent = estWeight !== null ? `~${estWeight} kg` : '—';
      }
      if (fitStatusEl) {
        fitStatusEl.className = 'mv-spec-strip__value mv-status-badge is-error';
        swapText(fitStatusEl, isCollision ? 'Kolizja modułów' : 'Układ niekompletny', animateChanges);
      }

      const fallbackRows = (evaluation && Array.isArray(evaluation.selected_breakdown))
        ? evaluation.selected_breakdown
        : [];
      renderBreakdownRows(fallbackRows, true);

      if (totalWrapEl && totalBlockedEl) {
        totalWrapEl.hidden = true;
        totalBlockedEl.hidden = false;
      } else if (totalEl) {
        totalEl.textContent = 'Wymaga korekty';
      }
      if (dockTotalWrapEl && dockBlockedEl) {
        dockTotalWrapEl.hidden = true;
        dockBlockedEl.hidden = false;
        dockBlockedEl.textContent = isCollision ? 'Kolizja modułów' : 'Wymaga korekty';
      }
      if (mobileTotalWrapEl && mobileBlockedEl) {
        mobileTotalWrapEl.hidden = true;
        mobileBlockedEl.hidden = false;
        mobileBlockedEl.textContent = isCollision ? 'Kolizja' : 'Brak';
      }
      addButtons.forEach((btn) => {
        btn.disabled = true;
      });
    }

    hasRenderedEval = true;
    updateSecondaryLinks(selection, isValid);
    sceneController.updateModules(selection, evaluation);
    renderPlan2D(plan2dEl, catalog, selection, evaluation);
    plan2dController.applyTransform();
  }

  function trackConfiguratorEvent(eventName, payload) {
    if (typeof window.moduvanTrack === 'function') {
      window.moduvanTrack(eventName, payload);
    }
  }

  function handleSelectionChange() {
    const selection = readSelection();
    syncSelectedStyles();
    setSuccessVisible(false);
    syncUrlWithSelection(selection);

    // 0 ms optimistic local preview matching server rules.
    const localEval = evaluateSelectionLocally(catalog, selection);
    renderEvaluation(selection, localEval);
    triggerServerValidation(selection, localEval);
  }

  function triggerServerValidation(selection, localEval) {
    const seq = ++requestSeq;
    if (verifyTimer) {
      clearTimeout(verifyTimer);
    }
    if (activeVerifyController) {
      activeVerifyController.abort();
      activeVerifyController = null;
    }

    verifyTimer = setTimeout(async () => {
      verifyTimer = null;
      const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
      activeVerifyController = controller;

      try {
        const response = await fetch(`${restBase}/validate`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          signal: controller ? controller.signal : undefined,
          body: JSON.stringify(selection),
        });

        const payload = await response.json();
        if (seq !== requestSeq) {
          return;
        }
        currentEvaluation = payload;

        if (!evaluationsMatch(localEval, payload)) {
          renderEvaluation(selection, payload);
        }

        trackConfiguratorEvent('moduvan_configurator_change', {
          van_size: selection.van_size,
          finish: selection.finish,
          module_count: (selection.modules || []).length,
          total_price: payload && payload.valid ? payload.total_price : 0,
          valid: Boolean(payload && payload.valid),
        });
      } catch (err) {
        if ((err && err.name === 'AbortError') || seq !== requestSeq) {
          return;
        }
        setAlert('Nie udało się połączyć z serwerem wyceny. Spróbuj ponownie.', false);
        addButtons.forEach((btn) => {
          btn.disabled = true;
        });
      } finally {
        if (activeVerifyController === controller) {
          activeVerifyController = null;
        }
      }
    }, 120);
  }

  async function handleAddToCart() {
    if (isSubmittingCart || !currentEvaluation || !currentEvaluation.valid) {
      return;
    }

    const selection = readSelection();
    isSubmittingCart = true;
    addButtons.forEach((btn) => {
      btn.disabled = true;
      btn.classList.add('is-loading');
    });
    setSuccessVisible(false);

    try {
      const requestBody = editCartItemKey
        ? { ...selection, replace_cart_item_key: editCartItemKey }
        : selection;
      const response = await fetch(`${restBase}/add-to-cart`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(requestBody),
      });

      const payload = await response.json();
      if (!response.ok || !payload.added) {
        setAlert((payload && payload.message) || 'Nie udało się dodać konfiguracji do koszyka.', false);
        return;
      }

      if (payload.replaced && payload.cart_item_key) {
        editCartItemKey = String(payload.cart_item_key);
        syncUrlWithSelection(selection);
      }

      setAlert('', false);
      setSuccessVisible(
        true,
        payload.replaced
          ? `Zaktualizowano zestaw w koszyku (${formatPln(payload.total_price)}).`
          : `Dodano zestaw do koszyka (${formatPln(payload.total_price)}).`
      );
      if (successWrapEl && typeof successWrapEl.scrollIntoView === 'function') {
        successWrapEl.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'nearest' });
      }

      if (typeof payload.cart_count === 'number') {
        document.querySelectorAll('[data-mv-cart-count]').forEach((el) => {
          el.textContent = String(payload.cart_count);
          el.classList.toggle('has-items', payload.cart_count > 0);
        });
      }

      trackConfiguratorEvent('add_to_cart', {
        currency: 'PLN',
        value: payload.total_price || 0,
        item_name: `Zabudowa ModuVan ${selection.van_size}`,
      });
    } catch (_err) {
      setAlert('Błąd połączenia podczas dodawania zestawu do koszyka.', false);
    } finally {
      isSubmittingCart = false;
      const canAdd = Boolean(currentEvaluation && currentEvaluation.valid);
      addButtons.forEach((btn) => {
        btn.classList.remove('is-loading');
        btn.disabled = !canAdd;
      });
    }
  }

  if (pdfLink) {
    pdfLink.addEventListener('click', (e) => {
      if (pdfLink.getAttribute('aria-disabled') === 'true') {
        e.preventDefault();
      }
    });
  }

  if (fixL2Btn) {
    fixL2Btn.addEventListener('click', () => {
      const l2Radio = form.querySelector('input[name="mv_van_size"][value="L2"]');
      if (l2Radio) {
        l2Radio.checked = true;
        handleSelectionChange();
      }
    });
  }

  function focusAlertPanel() {
    const behavior = prefersReducedMotion() ? 'auto' : 'smooth';
    if (alertWrapEl && typeof alertWrapEl.scrollIntoView === 'function') {
      alertWrapEl.scrollIntoView({ behavior, block: 'center' });
    }
    if (alertEl && typeof alertEl.focus === 'function') {
      alertEl.focus({ preventScroll: true });
    }
  }

  if (scrollSummaryBtn) {
    scrollSummaryBtn.addEventListener('click', (e) => {
      e.preventDefault();
      if (currentEvaluation && !currentEvaluation.valid && alertWrapEl) {
        focusAlertPanel();
        return;
      }
      const targetEl = container.querySelector('#mv-summary-box');
      if (targetEl && typeof targetEl.scrollIntoView === 'function') {
        targetEl.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'start' });
      }
    });
  }

  if (mobileInspectBtn) {
    mobileInspectBtn.addEventListener('click', () => {
      focusAlertPanel();
    });
  }

  if (copyLinkBtn) {
    let copyTimer = null;
    copyLinkBtn.addEventListener('click', async () => {
      syncUrlWithSelection(readSelection());
      const shareUrl = typeof window !== 'undefined' ? window.location.href : '';
      if (!shareUrl) {
        return;
      }
      try {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
          await navigator.clipboard.writeText(shareUrl);
        } else {
          const tempInput = document.createElement('input');
          tempInput.value = shareUrl;
          document.body.appendChild(tempInput);
          tempInput.select();
          document.execCommand('copy');
          tempInput.remove();
        }
        if (copyLinkLabelEl) {
          copyLinkLabelEl.textContent = 'Skopiowano link ✓';
          if (copyTimer) {
            clearTimeout(copyTimer);
          }
          copyTimer = setTimeout(() => {
            copyLinkLabelEl.textContent = 'Kopiuj link do tej konfiguracji';
          }, 2200);
        }
      } catch (_err) {
        if (copyLinkLabelEl) {
          copyLinkLabelEl.textContent = 'Skopiuj adres z paska przeglądarki';
        }
      }
    });
  }

  if (toggleOrbitBtn) {
    toggleOrbitBtn.addEventListener('click', () => {
      const nextActive = toggleOrbitBtn.getAttribute('aria-pressed') !== 'true';
      toggleOrbitBtn.setAttribute('aria-pressed', nextActive ? 'true' : 'false');
      toggleOrbitBtn.classList.toggle('is-active', nextActive);
      toggleOrbitBtn.textContent = nextActive ? 'Zakończ obracanie' : 'Obróć model';
      if (canvas) {
        canvas.classList.toggle('is-interact-active', nextActive);
      }
      if (typeof sceneController.setTouchInteractEnabled === 'function') {
        sceneController.setTouchInteractEnabled(nextActive);
      }
    });
  }

  if (zoom3dInBtn && typeof sceneController.zoomBy === 'function') {
    zoom3dInBtn.addEventListener('click', () => {
      sceneController.zoomBy(-0.55);
    });
  }

  if (zoom3dOutBtn && typeof sceneController.zoomBy === 'function') {
    zoom3dOutBtn.addEventListener('click', () => {
      sceneController.zoomBy(0.55);
    });
  }

  viewButtons.forEach((btn) => {
    btn.addEventListener('click', () => {
      setViewMode(btn.dataset.mvView || 'iso');
    });
  });

  if (plan2dZoomInBtn) {
    plan2dZoomInBtn.addEventListener('click', () => {
      plan2dController.zoomBy(1.28);
    });
  }

  if (plan2dZoomOutBtn) {
    plan2dZoomOutBtn.addEventListener('click', () => {
      plan2dController.zoomBy(1 / 1.28);
    });
  }

  if (resetBtn) {
    resetBtn.addEventListener('click', () => {
      if (currentMode === 'plan2d' || !sceneController.hasWebGL) {
        plan2dController.reset();
        return;
      }
      setViewMode('iso');
    });
  }

  form.addEventListener('change', () => {
    handleSelectionChange();
  });

  addButtons.forEach((btn) => {
    btn.addEventListener('click', handleAddToCart);
  });

  const querySelection = typeof window !== 'undefined'
    ? parseSelectionFromQuery(window.location.search, catalog)
    : null;
  if (querySelection) {
    applySelectionToForm(querySelection);
    const activeSelection = readSelection();
    const localQueryEval = evaluateSelectionLocally(catalog, activeSelection);
    syncSelectedStyles();
    renderEvaluation(activeSelection, localQueryEval);
    triggerServerValidation(activeSelection, localQueryEval);
  } else {
    const initialSelection = readSelection();
    syncSelectedStyles();
    renderEvaluation(initialSelection, initialEvaluation);
  }
  syncEditModeButtonLabels();
  setViewMode(sceneController.hasWebGL ? 'iso' : 'plan2d', true);
}

function createSceneController(canvas, catalog, onWebGLUnavailable) {
  if (!canvas) {
    return {
      hasWebGL: false,
      setPreset() {},
      updateModules() {},
      resize() {},
    };
  }

  let renderer;
  try {
    renderer = new THREE.WebGLRenderer({ canvas, antialias: true, powerPreference: 'high-performance' });
  } catch (_err) {
    onWebGLUnavailable();
    return {
      hasWebGL: false,
      setPreset() {},
      updateModules() {},
      resize() {},
    };
  }

  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = THREE.PCFSoftShadowMap;

  const scene = new THREE.Scene();
  scene.background = new THREE.Color('#222926');

  const camera = new THREE.PerspectiveCamera(40, 4 / 3, 0.1, 30);
  const target = new THREE.Vector3(0, 0.62, 0);

  const sphericalCurrent = { radius: 4.85, theta: 0.66, phi: 0.98 };
  const sphericalTarget = { radius: 4.85, theta: 0.66, phi: 0.98 };
  let activePreset = 'iso';

  scene.add(new THREE.AmbientLight('#F4F2EC', 0.8));

  const keyLight = new THREE.DirectionalLight('#FFFBF2', 1.25);
  keyLight.position.set(2.8, 4.4, 3.2);
  keyLight.castShadow = true;
  keyLight.shadow.mapSize.set(1024, 1024);
  scene.add(keyLight);

  const fillLight = new THREE.DirectionalLight('#CFE0D8', 0.55);
  fillLight.position.set(-2.5, 2.2, 2.0);
  scene.add(fillLight);

  const rimLight = new THREE.DirectionalLight('#F5E2C8', 0.95);
  rimLight.position.set(-2.0, 3.4, -3.5);
  scene.add(rimLight);

  let renderedVanId = 'L1';
  const vanGroup = new THREE.Group();
  vanGroup.add(buildVanShell(catalog.van_sizes.L1));
  scene.add(vanGroup);

  const modulesGroup = new THREE.Group();
  scene.add(modulesGroup);

  const collisionGroup = new THREE.Group();
  scene.add(collisionGroup);

  let isDragging = false;
  let lastPointer = { x: 0, y: 0 };
  let touchInteractEnabled = false;
  let wheelArmed = false;

  canvas.addEventListener('pointerdown', (e) => {
    if (e.pointerType === 'touch' && !touchInteractEnabled) {
      return;
    }
    if (e.pointerType === 'mouse' || touchInteractEnabled) {
      wheelArmed = true;
    }
    isDragging = true;
    lastPointer = { x: e.clientX, y: e.clientY };
    if (canvas.setPointerCapture) {
      canvas.setPointerCapture(e.pointerId);
    }
  });

  if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', (e) => {
      if (e.target !== canvas && !canvas.contains(e.target)) {
        wheelArmed = false;
      }
    });
  }

  canvas.addEventListener('pointermove', (e) => {
    if (!isDragging) {
      return;
    }
    const dx = e.clientX - lastPointer.x;
    const dy = e.clientY - lastPointer.y;
    lastPointer = { x: e.clientX, y: e.clientY };

    sphericalTarget.theta -= dx * 0.0085;
    sphericalTarget.phi = clamp(sphericalTarget.phi - dy * 0.0085, 0.14, 1.46);
  });

  const endDrag = (e) => {
    isDragging = false;
    if (canvas.hasPointerCapture && canvas.hasPointerCapture(e.pointerId)) {
      canvas.releasePointerCapture(e.pointerId);
    }
  };
  canvas.addEventListener('pointerup', endDrag);
  canvas.addEventListener('pointercancel', endDrag);

  canvas.addEventListener(
    'wheel',
    (e) => {
      if (!wheelArmed && !e.ctrlKey) {
        return;
      }
      e.preventDefault();
      sphericalTarget.radius = clamp(sphericalTarget.radius + e.deltaY * 0.002, 1.75, 8.5);
    },
    { passive: false }
  );

  function zoomBy(delta) {
    wheelArmed = true;
    sphericalTarget.radius = clamp(sphericalTarget.radius + delta, 1.75, 8.5);
  }

  function setTouchInteractEnabled(enabled) {
    touchInteractEnabled = Boolean(enabled);
    if (!touchInteractEnabled) {
      isDragging = false;
    }
  }

  function resize() {
    const parent = canvas.parentElement;
    if (!parent) {
      return;
    }
    const width = Math.max(parent.clientWidth, 280);
    const height = Math.max(parent.clientHeight, 260);
    renderer.setSize(width, height, false);
    camera.aspect = width / height;
    camera.updateProjectionMatrix();
  }

  window.addEventListener('resize', resize);
  resize();

  let hasInitializedModules = false;
  let prevItemSignatures = new Map();
  const enteringMeshes = [];

  function animate() {
    requestAnimationFrame(animate);

    sphericalCurrent.radius += (sphericalTarget.radius - sphericalCurrent.radius) * 0.14;
    sphericalCurrent.theta += (sphericalTarget.theta - sphericalCurrent.theta) * 0.14;
    sphericalCurrent.phi += (sphericalTarget.phi - sphericalCurrent.phi) * 0.14;

    for (let i = enteringMeshes.length - 1; i >= 0; i -= 1) {
      const mesh = enteringMeshes[i];
      mesh.scale.y += (1 - mesh.scale.y) * 0.22;
      if (mesh.scale.y > 0.996) {
        mesh.scale.y = 1;
        enteringMeshes.splice(i, 1);
      }
    }

    const sinPhi = Math.sin(sphericalCurrent.phi);
    camera.position.set(
      target.x + sphericalCurrent.radius * sinPhi * Math.sin(sphericalCurrent.theta),
      target.y + sphericalCurrent.radius * Math.cos(sphericalCurrent.phi),
      target.z + sphericalCurrent.radius * sinPhi * Math.cos(sphericalCurrent.theta)
    );
    camera.lookAt(target);

    renderer.render(scene, camera);
  }
  animate();

  function setPreset(mode, immediate = false) {
    activePreset = mode || 'iso';
    const radiusBoost = renderedVanId === 'L2' ? 0.85 : 0;
    const aspect = camera.aspect || (4 / 3);
    const aspectBoost = aspect < 1.25 ? Math.min(1.45, 1.25 / Math.max(aspect, 0.72)) : 1;
    target.y = renderedVanId === 'L2' ? 0.72 : 0.62;

    if (activePreset === 'top') {
      sphericalTarget.theta = 0;
      sphericalTarget.phi = 0.14;
      sphericalTarget.radius = (4.65 + radiusBoost * 1.15) * aspectBoost;
    } else if (activePreset === 'rear') {
      sphericalTarget.theta = 0;
      sphericalTarget.phi = 1.24;
      sphericalTarget.radius = (4.35 + radiusBoost) * aspectBoost;
    } else if (activePreset === 'cabin') {
      sphericalTarget.theta = 0.08;
      sphericalTarget.phi = 1.32;
      sphericalTarget.radius = 2.35 + radiusBoost * 0.5;
    } else {
      sphericalTarget.theta = 0.66;
      sphericalTarget.phi = 0.98;
      sphericalTarget.radius = (4.85 + radiusBoost) * aspectBoost;
    }

    if (immediate) {
      sphericalCurrent.radius = sphericalTarget.radius;
      sphericalCurrent.theta = sphericalTarget.theta;
      sphericalCurrent.phi = sphericalTarget.phi;
    }
  }

  function updateModules(selection, evaluation) {
    const van = catalog.van_sizes[selection.van_size] || catalog.van_sizes.L1;
    if (van.id !== renderedVanId) {
      renderedVanId = van.id;
      clearGroup(vanGroup);
      vanGroup.add(buildVanShell(van));
      setPreset(activePreset);
    }

    clearGroup(modulesGroup);
    clearGroup(collisionGroup);
    enteringMeshes.length = 0;

    const finishSpec = catalog.finishes[selection.finish] || catalog.finishes.birch_plywood;
    const finishId = finishSpec ? finishSpec.id : 'birch_plywood';
    const finishHex = finishSpec ? finishSpec.color_hex : '#D8BE96';

    const collidingIds = new Set();
    const collisions = (evaluation && evaluation.collisions) || [];

    collisions.forEach((col) => {
      collidingIds.add(col.module_a);
      collidingIds.add(col.module_b);
      if (col.overlap_aabb) {
        collisionGroup.add(buildCollisionOverlay(col.overlap_aabb, van));
      }
    });

    const animateLanding = hasInitializedModules && !prefersReducedMotion();
    const nextItemSignatures = new Map();

    (selection.modules || []).forEach((modId) => {
      const mod = catalog.modules[modId];
      if (!mod || !mod.aabb_by_van || !mod.aabb_by_van[van.id]) {
        return;
      }
      const isColliding = collidingIds.has(modId);
      const itemKey = `mod:${modId}`;
      const sig = `${van.id}:${finishId}:${isColliding ? '1' : '0'}`;
      nextItemSignatures.set(itemKey, sig);

      const meshGroup = buildModuleMesh(mod, mod.aabb_by_van[van.id], van, isColliding, finishHex, finishId);
      if (animateLanding && prevItemSignatures.get(itemKey) !== sig) {
        meshGroup.scale.set(1, 0.92, 1);
        enteringMeshes.push(meshGroup);
      }
      modulesGroup.add(meshGroup);
    });

    const addonsCatalog = catalog.addons || {};
    (selection.addons || []).forEach((addonId) => {
      const addon = addonsCatalog[addonId];
      if (!addon || !addon.aabb_by_van || !addon.aabb_by_van[van.id]) {
        return;
      }
      const itemKey = `addon:${addonId}`;
      const sig = `${van.id}:${addonId === 'upper_cabinet_left' ? finishId : 'fixed'}`;
      nextItemSignatures.set(itemKey, sig);

      const addonGroup = buildAddonMesh(addon, addon.aabb_by_van[van.id], van, finishHex, finishId);
      if (animateLanding && prevItemSignatures.get(itemKey) !== sig) {
        addonGroup.scale.set(1, 0.92, 1);
        enteringMeshes.push(addonGroup);
      }
      modulesGroup.add(addonGroup);
    });

    prevItemSignatures = nextItemSignatures;
    hasInitializedModules = true;
  }

  return {
    hasWebGL: true,
    setPreset,
    updateModules,
    resize,
    zoomBy,
    setTouchInteractEnabled,
  };
}

export function buildVanShell(van) {
  const group = new THREE.Group();
  const W = van.width_mm / 1000;
  const L = van.length_mm / 1000;
  const H = van.height_mm / 1000;

  // Birch floor deck + perimeter trim
  const floorGeo = new THREE.BoxGeometry(W, 0.04, L);
  const floorMat = new THREE.MeshStandardMaterial({ color: '#B7A282', roughness: 0.84, metalness: 0.04 });
  const floor = new THREE.Mesh(floorGeo, floorMat);
  floor.position.set(0, -0.02, 0);
  floor.receiveShadow = true;
  group.add(floor);

  const shadowMat = new THREE.ShadowMaterial({ opacity: 0.32 });
  const shadowPlane = new THREE.Mesh(new THREE.PlaneGeometry(W + 1.8, L + 1.8), shadowMat);
  shadowPlane.rotation.x = -Math.PI / 2;
  shadowPlane.position.set(0, -0.041, 0);
  shadowPlane.receiveShadow = true;
  group.add(shadowPlane);

  const gridSize = Math.ceil(Math.max(L, W) * 1.45 * 2) / 2;
  const studioGrid = new THREE.GridHelper(gridSize, 18, '#434E49', '#303935');
  studioGrid.position.set(0, -0.043, 0);
  group.add(studioGrid);

  // Rear threshold marker strip (copper accent so rear door orientation is immediate)
  const sillGeo = new THREE.BoxGeometry(W, 0.014, 0.036);
  const sillMat = new THREE.MeshStandardMaterial({ color: '#E99559', roughness: 0.45, metalness: 0.3 });
  const rearSill = new THREE.Mesh(sillGeo, sillMat);
  rearSill.position.set(0, 0.005, L / 2 - 0.018);
  group.add(rearSill);

  // Brushed aluminum L-track mounting rails + anchor bolt notches
  const railGeo = new THREE.BoxGeometry(0.038, 0.008, L - 0.16);
  const railMat = new THREE.MeshStandardMaterial({ color: '#8F9894', roughness: 0.35, metalness: 0.65 });
  const boltGeo = new THREE.BoxGeometry(0.016, 0.01, 0.024);
  const boltMat = new THREE.MeshStandardMaterial({ color: '#1B211E', roughness: 0.5 });

  [-0.42, 0.42].forEach((rx) => {
    const rail = new THREE.Mesh(railGeo, railMat);
    rail.position.set(rx, 0.004, 0);
    group.add(rail);

    const railHalf = (L - 0.24) / 2;
    for (let bz = -railHalf; bz <= railHalf; bz += 0.28) {
      const bolt = new THREE.Mesh(boltGeo, boltMat);
      bolt.position.set(rx, 0.006, bz);
      group.add(bolt);
    }
  });

  // Structural cargo bay ribs, roof bows, and tapered upper roof cant rails
  const ribMat = new THREE.MeshStandardMaterial({ color: '#39433F', roughness: 0.65, metalness: 0.25 });
  const ribOffsets = [-0.42, -0.14, 0.14, 0.42].map((f) => f * L);
  ribOffsets.forEach((rz) => {
    const postLeft = new THREE.Mesh(new THREE.BoxGeometry(0.028, H - 0.14, 0.042), ribMat);
    postLeft.position.set(-W / 2 - 0.006, (H - 0.14) / 2, rz);
    group.add(postLeft);

    const postRight = new THREE.Mesh(new THREE.BoxGeometry(0.028, H - 0.14, 0.042), ribMat);
    postRight.position.set(W / 2 + 0.006, (H - 0.14) / 2, rz);
    group.add(postRight);

    const cantLeft = new THREE.Mesh(new THREE.BoxGeometry(0.028, 0.19, 0.04), ribMat);
    cantLeft.position.set(-W / 2 + 0.045, H - 0.08, rz);
    cantLeft.rotation.z = -0.58;
    group.add(cantLeft);

    const cantRight = new THREE.Mesh(new THREE.BoxGeometry(0.028, 0.19, 0.04), ribMat);
    cantRight.position.set(W / 2 - 0.045, H - 0.08, rz);
    cantRight.rotation.z = 0.58;
    group.add(cantRight);

    const roofBow = new THREE.Mesh(new THREE.BoxGeometry(W - 0.16, 0.026, 0.042), ribMat);
    roofBow.position.set(0, H + 0.006, rz);
    group.add(roofBow);
  });

  // Longitudinal upper cant rails + ghosted rear bumper step for clear van profile
  [-1, 1].forEach((side) => {
    const cantRail = new THREE.Mesh(new THREE.BoxGeometry(0.03, 0.03, L), ribMat);
    cantRail.position.set(side * (W / 2 - 0.09), H - 0.004, 0);
    group.add(cantRail);
  });

  const stepOutline = new THREE.LineSegments(
    new THREE.EdgesGeometry(new THREE.BoxGeometry(W + 0.02, 0.06, 0.15)),
    new THREE.LineBasicMaterial({ color: '#69746F' })
  );
  stepOutline.position.set(0, -0.022, L / 2 + 0.085);
  group.add(stepOutline);

  // Translucent cargo walls + bulkhead
  const wallMat = new THREE.MeshStandardMaterial({
    color: '#46504B',
    roughness: 0.9,
    metalness: 0.05,
    transparent: true,
    opacity: 0.28,
    side: THREE.DoubleSide,
  });

  const leftWall = new THREE.Mesh(new THREE.BoxGeometry(0.022, H, L), wallMat);
  leftWall.position.set(-W / 2 - 0.018, H / 2, 0);
  group.add(leftWall);

  const rightWall = new THREE.Mesh(new THREE.BoxGeometry(0.022, H, L), wallMat);
  rightWall.position.set(W / 2 + 0.018, H / 2, 0);
  group.add(rightWall);

  const bulkhead = new THREE.Mesh(new THREE.BoxGeometry(W + 0.05, H, 0.024), wallMat);
  bulkhead.position.set(0, H / 2, -L / 2 - 0.012);
  group.add(bulkhead);

  // Subtle side & cab window outlines for architectural van clarity
  const winLineMat = new THREE.LineBasicMaterial({ color: '#9BA8A2' });
  const sideWinGeo = new THREE.EdgesGeometry(new THREE.BoxGeometry(0.01, 0.42, 0.96));
  const leftWin = new THREE.LineSegments(sideWinGeo, winLineMat);
  leftWin.position.set(-W / 2 - 0.01, Math.min(H - 0.26, 1.12), -0.15);
  group.add(leftWin);

  const rightWin = new THREE.LineSegments(sideWinGeo, winLineMat);
  rightWin.position.set(W / 2 + 0.01, Math.min(H - 0.26, 1.12), -0.15);
  group.add(rightWin);

  const cabWin = new THREE.LineSegments(
    new THREE.EdgesGeometry(new THREE.BoxGeometry(0.86, 0.44, 0.01)),
    winLineMat
  );
  cabWin.position.set(0, Math.min(H - 0.28, 1.16), -L / 2 - 0.005);
  group.add(cabWin);

  const frameGeo = new THREE.EdgesGeometry(new THREE.BoxGeometry(W, H, L));
  const frameMat = new THREE.LineBasicMaterial({ color: '#7E8A84' });
  const frameLines = new THREE.LineSegments(frameGeo, frameMat);
  frameLines.position.set(0, H / 2, 0);
  group.add(frameLines);

  // Wheel arches (chamfered-rounded automotive housing inset cleanly from outer walls to prevent Z-fighting)
  const arch = van.wheel_arches;
  if (arch) {
    const aw = arch.width_mm / 1000;
    const ah = arch.height_mm / 1000;
    const al = arch.length_mm / 1000;
    const az = (arch.z_start_mm + arch.length_mm / 2 - van.length_mm / 2) / 1000;
    const extrudeW = Math.max(0.08, aw - 0.016);

    const archShape = new THREE.Shape();
    archShape.moveTo(-al / 2, 0);
    archShape.lineTo(-al / 2, ah * 0.36);
    archShape.quadraticCurveTo(-al * 0.42, ah, -al * 0.18, ah);
    archShape.lineTo(al * 0.18, ah);
    archShape.quadraticCurveTo(al * 0.42, ah, al / 2, ah * 0.36);
    archShape.lineTo(al / 2, 0);
    archShape.closePath();

    const archGeo = new THREE.ExtrudeGeometry(archShape, {
      depth: extrudeW,
      bevelEnabled: false,
      curveSegments: 10,
    });
    archGeo.rotateY(Math.PI / 2);
    archGeo.translate(-extrudeW / 2, 0, 0);

    const archMat = new THREE.MeshStandardMaterial({
      color: '#28302C',
      roughness: 0.72,
      metalness: 0.15,
    });
    const archEdgeMat = new THREE.LineBasicMaterial({ color: '#65726C' });

    [-1, 1].forEach((side) => {
      const ax = side * (W / 2 - 0.01 - extrudeW / 2);
      const archMesh = new THREE.Mesh(archGeo, archMat);
      archMesh.position.set(ax, 0, az);
      archMesh.castShadow = true;
      archMesh.receiveShadow = true;
      group.add(archMesh);

      const archEdges = new THREE.LineSegments(
        new THREE.EdgesGeometry(archGeo, 28),
        archEdgeMat
      );
      archEdges.position.copy(archMesh.position);
      group.add(archEdges);
    });
  }

  return group;
}

export function getFinishTexture(finishId, baseHex) {
  const key = `${finishId}:${baseHex}`;
  if (finishTextureCache.has(key)) {
    return finishTextureCache.get(key);
  }
  if (typeof document === 'undefined') {
    return null;
  }

  try {
    const size = 256;
    const texCanvas = document.createElement('canvas');
    texCanvas.width = size;
    texCanvas.height = size;
    const ctx = texCanvas.getContext('2d');
    if (!ctx) {
      return null;
    }

    ctx.fillStyle = baseHex;
    ctx.fillRect(0, 0, size, size);

    if (finishId === 'hpl_graphite') {
      ctx.fillStyle = 'rgba(255, 255, 255, 0.045)';
      for (let i = 0; i < 420; i += 1) {
        const x = (i * 53) % size;
        const y = (i * 97) % size;
        ctx.fillRect(x, y, 2, 2);
      }
      ctx.strokeStyle = 'rgba(255, 255, 255, 0.08)';
      ctx.lineWidth = 1;
      for (let y = 24; y < size; y += 48) {
        ctx.beginPath();
        ctx.moveTo(0, y);
        ctx.lineTo(size, y);
        ctx.stroke();
      }
    } else {
      ctx.strokeStyle = 'rgba(145, 108, 62, 0.24)';
      ctx.lineWidth = 1.4;
      for (let row = 8; row < size; row += 14) {
        ctx.beginPath();
        ctx.moveTo(0, row);
        ctx.bezierCurveTo(size * 0.33, row + 4, size * 0.66, row - 4, size, row);
        ctx.stroke();
      }
      ctx.strokeStyle = 'rgba(255, 248, 232, 0.3)';
      ctx.lineWidth = 1;
      for (let row = 14; row < size; row += 28) {
        ctx.beginPath();
        ctx.moveTo(0, row);
        ctx.lineTo(size, row);
        ctx.stroke();
      }
    }

    const texture = new THREE.CanvasTexture(texCanvas);
    if ('SRGBColorSpace' in THREE) {
      texture.colorSpace = THREE.SRGBColorSpace;
    }
    texture.wrapS = THREE.RepeatWrapping;
    texture.wrapT = THREE.RepeatWrapping;
    texture.repeat.set(1.5, 1.5);
    texture.needsUpdate = true;
    finishTextureCache.set(key, texture);
    return texture;
  } catch (_err) {
    return null;
  }
}

export function buildModuleMesh(mod, aabb, van, isColliding, finishHex, finishId) {
  const group = new THREE.Group();
  const box = aabbToSceneBox(aabb, van);

  const isGraphite = finishId === 'hpl_graphite';
  const panelColor = isColliding ? '#D9534F' : '#FFFFFF';
  const edgeColor = isColliding ? '#FF7B7B' : (isGraphite ? '#A8B3AD' : '#5E5140');
  const map = isColliding ? null : getFinishTexture(finishId || 'birch_plywood', finishHex);

  const bodyMat = new THREE.MeshStandardMaterial({
    color: map ? panelColor : (isColliding ? '#D9534F' : finishHex),
    map,
    roughness: isGraphite ? 0.48 : 0.72,
    metalness: isGraphite ? 0.14 : 0.03,
  });

  const darkTrimMat = new THREE.MeshStandardMaterial({
    color: isColliding ? '#8D2321' : '#191E1C',
    roughness: 0.65,
    metalness: 0.2,
  });

  const frontTrimMat = new THREE.MeshStandardMaterial({
    color: isColliding ? '#C95A56' : (isGraphite ? '#3C4340' : '#CCA97A'),
    roughness: 0.6,
  });

  if (mod.group === 'bed') {
    const plinthH = 0.055;
    const baseHeight = box.sy * 0.76 - plinthH;
    const mattressHeight = box.sy * 0.24;

    // Recessed toe-kick plinth
    const plinth = new THREE.Mesh(
      new THREE.BoxGeometry(box.sx - 0.04, plinthH, box.sz - 0.04),
      darkTrimMat
    );
    plinth.position.set(box.cx, plinthH / 2, box.cz);
    group.add(plinth);

    // Main storage base
    const baseMesh = new THREE.Mesh(new THREE.BoxGeometry(box.sx, baseHeight, box.sz), bodyMat);
    baseMesh.position.set(box.cx, plinthH + baseHeight / 2, box.cz);
    baseMesh.castShadow = true;
    baseMesh.receiveShadow = true;
    group.add(baseMesh);

    // Drawer / hatch fronts + recessed matte-black pull handles
    if (mod.id === 'bed_transverse') {
      const bayW = (box.sx - 0.08) / 3;
      const frontZ = box.cz - box.sz / 2 - 0.005;
      for (let i = 0; i < 3; i += 1) {
        const fx = box.cx - box.sx / 2 + 0.04 + bayW * (i + 0.5);
        const panel = new THREE.Mesh(
          new THREE.BoxGeometry(bayW - 0.025, baseHeight - 0.05, 0.01),
          frontTrimMat
        );
        panel.position.set(fx, plinthH + baseHeight / 2, frontZ);
        group.add(panel);

        const handle = new THREE.Mesh(new THREE.BoxGeometry(0.11, 0.014, 0.012), darkTrimMat);
        handle.position.set(fx, plinthH + baseHeight - 0.055, frontZ - 0.004);
        group.add(handle);
      }
    } else {
      const bayL = (box.sz - 0.08) / 3;
      const frontX = box.cx + box.sx / 2 + 0.005;
      for (let i = 0; i < 3; i += 1) {
        const fz = box.cz - box.sz / 2 + 0.04 + bayL * (i + 0.5);
        const panel = new THREE.Mesh(
          new THREE.BoxGeometry(0.01, baseHeight - 0.05, bayL - 0.025),
          frontTrimMat
        );
        panel.position.set(frontX, plinthH + baseHeight / 2, fz);
        group.add(panel);

        const handle = new THREE.Mesh(new THREE.BoxGeometry(0.012, 0.014, 0.11), darkTrimMat);
        handle.position.set(frontX + 0.004, plinthH + baseHeight - 0.055, fz);
        group.add(handle);
      }
    }

    // 3-section segmented camper mattress
    const mattressMat = new THREE.MeshStandardMaterial({
      color: isColliding ? '#B8322A' : '#2E3D36',
      roughness: 0.88,
    });
    const mattressY = plinthH + baseHeight + mattressHeight / 2;

    if (mod.id === 'bed_transverse') {
      const segW = (box.sx - 0.04) / 3;
      for (let i = 0; i < 3; i += 1) {
        const sxPos = box.cx - box.sx / 2 + 0.02 + segW * (i + 0.5);
        const seg = new THREE.Mesh(
          new THREE.BoxGeometry(segW - 0.012, mattressHeight, box.sz - 0.02),
          mattressMat
        );
        seg.position.set(sxPos, mattressY, box.cz);
        seg.castShadow = true;
        group.add(seg);
      }
    } else {
      const segL = (box.sz - 0.04) / 3;
      for (let i = 0; i < 3; i += 1) {
        const szPos = box.cz - box.sz / 2 + 0.02 + segL * (i + 0.5);
        const seg = new THREE.Mesh(
          new THREE.BoxGeometry(box.sx - 0.02, mattressHeight, segL - 0.012),
          mattressMat
        );
        seg.position.set(box.cx, mattressY, szPos);
        seg.castShadow = true;
        group.add(seg);
      }
    }

    // Contrasting pillows
    const pillowMat = new THREE.MeshStandardMaterial({
      color: isColliding ? '#F1A6A2' : '#D8D0C2',
      roughness: 0.9,
    });
    const pillowY = plinthH + baseHeight + mattressHeight + 0.024;
    if (mod.id === 'bed_transverse') {
      [-0.24, 0.24].forEach((oz) => {
        const pillow = new THREE.Mesh(new THREE.BoxGeometry(0.32, 0.048, 0.44), pillowMat);
        pillow.position.set(box.cx - box.sx / 2 + 0.22, pillowY, box.cz + oz);
        pillow.castShadow = true;
        group.add(pillow);
      });
    } else {
      [-0.22, 0.22].forEach((ox) => {
        const pillow = new THREE.Mesh(new THREE.BoxGeometry(0.38, 0.048, 0.28), pillowMat);
        pillow.position.set(box.cx + ox, pillowY, box.cz + box.sz / 2 - 0.2);
        pillow.castShadow = true;
        group.add(pillow);
      });
    }

    const edges = new THREE.LineSegments(
      new THREE.EdgesGeometry(new THREE.BoxGeometry(box.sx, baseHeight, box.sz)),
      new THREE.LineBasicMaterial({ color: edgeColor })
    );
    edges.position.copy(baseMesh.position);
    group.add(edges);
  } else if (mod.group === 'worktop') {
    const topThickness = 0.036;
    const topMesh = new THREE.Mesh(new THREE.BoxGeometry(box.sx, topThickness, box.sz), bodyMat);
    topMesh.position.set(box.cx, box.sy - topThickness / 2, box.cz);
    topMesh.castShadow = true;
    topMesh.receiveShadow = true;
    group.add(topMesh);

    const frameMat = new THREE.MeshStandardMaterial({
      color: isColliding ? '#B8322A' : '#2B322F',
      roughness: 0.42,
      metalness: 0.55,
    });
    const wallRail = new THREE.Mesh(new THREE.BoxGeometry(0.032, 0.065, box.sz), frameMat);
    wallRail.position.set(box.cx - box.sx / 2 + 0.016, box.sy - 0.06, box.cz);
    group.add(wallRail);

    [-box.sz * 0.4, box.sz * 0.4].forEach((offsetZ) => {
      const leg = new THREE.Mesh(new THREE.BoxGeometry(0.034, box.sy - topThickness, 0.034), frameMat);
      leg.position.set(box.cx + box.sx / 2 - 0.03, (box.sy - topThickness) / 2, box.cz + offsetZ);
      leg.castShadow = true;
      group.add(leg);

      // Rubber floor foot
      const foot = new THREE.Mesh(new THREE.BoxGeometry(0.048, 0.018, 0.048), darkTrimMat);
      foot.position.set(box.cx + box.sx / 2 - 0.03, 0.009, box.cz + offsetZ);
      group.add(foot);

      // Diagonal folding wall brace
      const brace = new THREE.Mesh(new THREE.BoxGeometry(0.24, 0.022, 0.024), frameMat);
      brace.position.set(box.cx - 0.05, box.sy - 0.14, box.cz + offsetZ);
      brace.rotation.z = 0.72;
      group.add(brace);
    });

    const edges = new THREE.LineSegments(
      new THREE.EdgesGeometry(new THREE.BoxGeometry(box.sx, topThickness, box.sz)),
      new THREE.LineBasicMaterial({ color: edgeColor })
    );
    edges.position.copy(topMesh.position);
    group.add(edges);
  } else {
    const plinthH = 0.06;
    const topThickness = 0.034;
    const cabinetHeight = box.sy - topThickness - plinthH;

    // Recessed toe-kick plinth
    const plinth = new THREE.Mesh(
      new THREE.BoxGeometry(box.sx - 0.04, plinthH, box.sz - 0.04),
      darkTrimMat
    );
    plinth.position.set(box.cx, plinthH / 2, box.cz);
    group.add(plinth);

    const cabinet = new THREE.Mesh(new THREE.BoxGeometry(box.sx, cabinetHeight, box.sz), bodyMat);
    cabinet.position.set(box.cx, plinthH + cabinetHeight / 2, box.cz);
    cabinet.castShadow = true;
    cabinet.receiveShadow = true;
    group.add(cabinet);

    // Contrasting countertop (oak wood on HPL Graphite, dark slate on Birch)
    const counterHex = isColliding ? '#B8322A' : (isGraphite ? '#C4A478' : '#252B28');
    const worktopMat = new THREE.MeshStandardMaterial({
      color: counterHex,
      roughness: isGraphite ? 0.6 : 0.52,
    });
    const worktop = new THREE.Mesh(
      new THREE.BoxGeometry(box.sx + 0.012, topThickness, box.sz + 0.012),
      worktopMat
    );
    worktop.position.set(box.cx, plinthH + cabinetHeight + topThickness / 2, box.cz);
    worktop.castShadow = true;
    group.add(worktop);

    // Aisle-facing cabinet doors, drawers, and fridge latch (left side -X)
    const frontX = box.cx - box.sx / 2 - 0.005;
    if (mod.id === 'kitchen_full') {
      const drawerZ = box.cz - box.sz * 0.25;
      const drawerW = box.sz * 0.44;
      [0.62, 0.36].forEach((ratioY) => {
        const dFront = new THREE.Mesh(
          new THREE.BoxGeometry(0.01, cabinetHeight * 0.22, drawerW),
          frontTrimMat
        );
        dFront.position.set(frontX, plinthH + cabinetHeight * ratioY, drawerZ);
        group.add(dFront);

        const dHandle = new THREE.Mesh(new THREE.BoxGeometry(0.014, 0.014, 0.11), darkTrimMat);
        dHandle.position.set(frontX - 0.004, plinthH + cabinetHeight * ratioY + 0.03, drawerZ);
        group.add(dHandle);
      });

      // Lower 12V compressor fridge front
      const fridgeMat = new THREE.MeshStandardMaterial({
        color: isColliding ? '#A32B27' : '#2C3330',
        roughness: 0.4,
        metalness: 0.35,
      });
      const fridgeFront = new THREE.Mesh(
        new THREE.BoxGeometry(0.012, cabinetHeight * 0.84, box.sz * 0.44),
        fridgeMat
      );
      fridgeFront.position.set(frontX, plinthH + cabinetHeight * 0.48, box.cz + box.sz * 0.24);
      group.add(fridgeFront);

      const fridgeLatch = new THREE.Mesh(
        new THREE.BoxGeometry(0.016, 0.16, 0.018),
        new THREE.MeshStandardMaterial({ color: '#AEB5B2', roughness: 0.3, metalness: 0.65 })
      );
      fridgeLatch.position.set(frontX - 0.005, plinthH + cabinetHeight * 0.65, box.cz + box.sz * 0.08);
      group.add(fridgeLatch);
    } else {
      const bayL = (box.sz - 0.06) / 2;
      [box.cz - bayL / 2 - 0.01, box.cz + bayL / 2 + 0.01].forEach((fz) => {
        const door = new THREE.Mesh(
          new THREE.BoxGeometry(0.01, cabinetHeight - 0.06, bayL - 0.02),
          frontTrimMat
        );
        door.position.set(frontX, plinthH + cabinetHeight / 2, fz);
        group.add(door);

        const handle = new THREE.Mesh(new THREE.BoxGeometry(0.014, 0.08, 0.014), darkTrimMat);
        handle.position.set(frontX - 0.004, plinthH + cabinetHeight * 0.68, fz);
        group.add(handle);
      });
    }

    // Stainless sink basin + interior bowl + curved gooseneck faucet
    const topY = plinthH + cabinetHeight + topThickness;
    const sinkZ = box.cz - box.sz * 0.22;
    const sinkMat = new THREE.MeshStandardMaterial({ color: '#AEB5B2', roughness: 0.35, metalness: 0.6 });
    const sink = new THREE.Mesh(new THREE.BoxGeometry(box.sx * 0.62, 0.014, Math.min(0.34, box.sz * 0.35)), sinkMat);
    sink.position.set(box.cx, topY + 0.004, sinkZ);
    group.add(sink);

    const bowl = new THREE.Mesh(
      new THREE.BoxGeometry(box.sx * 0.5, 0.016, Math.min(0.26, box.sz * 0.27)),
      new THREE.MeshStandardMaterial({ color: '#39403D', roughness: 0.45, metalness: 0.45 })
    );
    bowl.position.set(box.cx, topY + 0.006, sinkZ);
    group.add(bowl);

    // Gooseneck faucet on wall side of sink
    const chromeMat = new THREE.MeshStandardMaterial({ color: '#C7CECB', roughness: 0.22, metalness: 0.85 });
    const faucetStem = new THREE.Mesh(new THREE.CylinderGeometry(0.011, 0.014, 0.14, 12), chromeMat);
    faucetStem.position.set(box.cx + box.sx * 0.32, topY + 0.07, sinkZ);
    group.add(faucetStem);

    const faucetSpout = new THREE.Mesh(new THREE.CylinderGeometry(0.008, 0.009, 0.11, 10), chromeMat);
    faucetSpout.rotation.z = Math.PI / 2.35;
    faucetSpout.position.set(box.cx + box.sx * 0.23, topY + 0.135, sinkZ);
    group.add(faucetSpout);

    // 2-burner hob on full kitchen
    if (mod.id === 'kitchen_full') {
      const hobZ = box.cz + box.sz * 0.22;
      const hobMat = new THREE.MeshStandardMaterial({ color: '#151817', roughness: 0.28 });
      const hob = new THREE.Mesh(new THREE.BoxGeometry(box.sx * 0.6, 0.012, 0.32), hobMat);
      hob.position.set(box.cx, topY + 0.005, hobZ);
      group.add(hob);

      const ringMat = new THREE.MeshStandardMaterial({ color: '#6E7572', roughness: 0.4, metalness: 0.6 });
      [-0.08, 0.08].forEach((rz) => {
        const burner = new THREE.Mesh(new THREE.CylinderGeometry(0.058, 0.062, 0.008, 16), ringMat);
        burner.position.set(box.cx, topY + 0.013, hobZ + rz);
        group.add(burner);
      });
    }

    const edges = new THREE.LineSegments(
      new THREE.EdgesGeometry(new THREE.BoxGeometry(box.sx, cabinetHeight, box.sz)),
      new THREE.LineBasicMaterial({ color: edgeColor })
    );
    edges.position.copy(cabinet.position);
    group.add(edges);
  }

  return group;
}

function buildCollisionOverlay(overlapAabb, van) {
  const box = aabbToSceneBox(overlapAabb, van);
  const geo = new THREE.BoxGeometry(box.sx + 0.012, box.sy + 0.012, box.sz + 0.012);
  const mat = new THREE.MeshBasicMaterial({
    color: '#FF5A52',
    transparent: true,
    opacity: 0.45,
    depthWrite: false,
  });
  const mesh = new THREE.Mesh(geo, mat);
  mesh.position.set(box.cx, box.cy, box.cz);
  return mesh;
}

export function buildAddonMesh(addon, aabb, van, finishHex, finishId) {
  const group = new THREE.Group();
  const box = aabbToSceneBox(aabb, van);
  const isGraphite = finishId === 'hpl_graphite';

  if (addon.id === 'upper_cabinet_left') {
    const map = getFinishTexture(finishId || 'birch_plywood', finishHex);
    const bodyMat = new THREE.MeshStandardMaterial({
      color: map ? '#FFFFFF' : finishHex,
      map,
      roughness: isGraphite ? 0.48 : 0.72,
      metalness: isGraphite ? 0.12 : 0.03,
    });
    const doorMat = new THREE.MeshStandardMaterial({
      color: isGraphite ? '#3C4340' : '#CCA97A',
      roughness: 0.6,
    });
    const darkMat = new THREE.MeshStandardMaterial({ color: '#191E1C', roughness: 0.6 });

    const body = new THREE.Mesh(new THREE.BoxGeometry(box.sx, box.sy, box.sz), bodyMat);
    body.position.set(box.cx, box.cy, box.cz);
    body.castShadow = true;
    group.add(body);

    // 3 hinged locker doors facing aisle (+X) with push-button latches
    const doorLen = (box.sz - 0.06) / 3;
    const frontX = box.cx + box.sx / 2 + 0.005;
    for (let i = 0; i < 3; i += 1) {
      const dz = box.cz - box.sz / 2 + 0.03 + doorLen * (i + 0.5);
      const door = new THREE.Mesh(new THREE.BoxGeometry(0.01, box.sy - 0.04, doorLen - 0.016), doorMat);
      door.position.set(frontX, box.cy, dz);
      group.add(door);

      const latch = new THREE.Mesh(new THREE.BoxGeometry(0.014, 0.022, 0.022), darkMat);
      latch.position.set(frontX + 0.004, box.cy - box.sy * 0.25, dz);
      group.add(latch);
    }

    // Subtle warm under-cabinet LED strip
    const led = new THREE.Mesh(
      new THREE.BoxGeometry(0.018, 0.008, box.sz - 0.08),
      new THREE.MeshBasicMaterial({ color: '#F6D49B' })
    );
    led.position.set(box.cx + 0.03, box.cy - box.sy / 2 - 0.004, box.cz);
    group.add(led);

    const edges = new THREE.LineSegments(
      new THREE.EdgesGeometry(new THREE.BoxGeometry(box.sx, box.sy, box.sz)),
      new THREE.LineBasicMaterial({ color: isGraphite ? '#A8B3AD' : '#5E5140' })
    );
    edges.position.copy(body.position);
    group.add(edges);
  } else if (addon.id === 'power_pack_12v') {
    const casingMat = new THREE.MeshStandardMaterial({ color: '#1C221F', roughness: 0.55, metalness: 0.28 });
    const copperPlateMat = new THREE.MeshStandardMaterial({ color: '#E99559', roughness: 0.4, metalness: 0.35 });
    const finsMat = new THREE.MeshStandardMaterial({ color: '#9BA5A0', roughness: 0.35, metalness: 0.68 });

    const body = new THREE.Mesh(new THREE.BoxGeometry(box.sx, box.sy, box.sz), casingMat);
    body.position.set(box.cx, box.cy, box.cz);
    body.castShadow = true;
    group.add(body);

    const facePlate = new THREE.Mesh(new THREE.BoxGeometry(0.01, box.sy * 0.65, box.sz * 0.72), copperPlateMat);
    facePlate.position.set(box.cx + box.sx / 2 + 0.004, box.cy, box.cz);
    group.add(facePlate);

    // Top inverter heatsink fins
    for (let i = -2; i <= 2; i += 1) {
      const fin = new THREE.Mesh(new THREE.BoxGeometry(box.sx * 0.55, 0.018, 0.014), finsMat);
      fin.position.set(box.cx, box.cy + box.sy / 2 + 0.009, box.cz + i * 0.036);
      group.add(fin);
    }

    const statusLed = new THREE.Mesh(
      new THREE.BoxGeometry(0.012, 0.018, 0.018),
      new THREE.MeshBasicMaterial({ color: '#5CE092' })
    );
    statusLed.position.set(box.cx + box.sx / 2 + 0.009, box.cy + box.sy * 0.22, box.cz - box.sz * 0.2);
    group.add(statusLed);

    const edges = new THREE.LineSegments(
      new THREE.EdgesGeometry(new THREE.BoxGeometry(box.sx, box.sy, box.sz)),
      new THREE.LineBasicMaterial({ color: '#7E8A84' })
    );
    edges.position.copy(body.position);
    group.add(edges);
  } else {
    // Compact diesel heater 2 kW
    const heaterMat = new THREE.MeshStandardMaterial({ color: '#2F3633', roughness: 0.48, metalness: 0.4 });
    const copperCollarMat = new THREE.MeshStandardMaterial({ color: '#E99559', roughness: 0.42, metalness: 0.3 });

    const body = new THREE.Mesh(new THREE.BoxGeometry(box.sx, box.sy, box.sz), heaterMat);
    body.position.set(box.cx, box.cy, box.cz);
    body.castShadow = true;
    group.add(body);

    const outlet = new THREE.Mesh(new THREE.CylinderGeometry(0.038, 0.038, 0.025, 16), copperCollarMat);
    outlet.rotation.x = Math.PI / 2;
    outlet.position.set(box.cx, box.cy, box.cz + box.sz / 2 + 0.012);
    group.add(outlet);

    const vent = new THREE.Mesh(
      new THREE.BoxGeometry(box.sx * 0.58, box.sy * 0.42, 0.01),
      new THREE.MeshStandardMaterial({ color: '#141917', roughness: 0.7 })
    );
    vent.position.set(box.cx, box.cy + box.sy * 0.1, box.cz + box.sz / 2 + 0.004);
    group.add(vent);

    const edges = new THREE.LineSegments(
      new THREE.EdgesGeometry(new THREE.BoxGeometry(box.sx, box.sy, box.sz)),
      new THREE.LineBasicMaterial({ color: '#9BA8A2' })
    );
    edges.position.copy(body.position);
    group.add(edges);
  }

  return group;
}

export function aabbToSceneBox(aabb, van) {
  const sx = (aabb.x[1] - aabb.x[0]) / 1000;
  const sy = (aabb.y[1] - aabb.y[0]) / 1000;
  const sz = (aabb.z[1] - aabb.z[0]) / 1000;

  return {
    sx,
    sy,
    sz,
    cx: ((aabb.x[0] + aabb.x[1]) / 2 - van.width_mm / 2) / 1000,
    cy: ((aabb.y[0] + aabb.y[1]) / 2) / 1000,
    cz: ((aabb.z[0] + aabb.z[1]) / 2 - van.length_mm / 2) / 1000,
  };
}

function clearGroup(group) {
  while (group.children.length > 0) {
    const child = group.children[0];
    group.remove(child);
    if (child.traverse) {
      child.traverse((obj) => {
        if (obj.geometry) {
          obj.geometry.dispose();
        }
        if (obj.material) {
          if (Array.isArray(obj.material)) {
            obj.material.forEach((m) => m.dispose());
          } else {
            obj.material.dispose();
          }
        }
      });
    }
  }
}

const PLAN2D_COMPACT_LABELS = {
  bed_longitudinal: ['Łóżko', 'wzdłużne'],
  bed_transverse: ['Łóżko poprzeczne'],
  kitchen_compact: ['Kuchnia', 'kompakt'],
  kitchen_full: ['Kuchnia', 'pełna'],
  worktop_fold: ['Blat', 'składany'],
};

function resolvePlan2DTitleLines(modId, mod, tightWorktopBand) {
  if (tightWorktopBand && modId === 'worktop_fold') {
    return ['Blat skład.'];
  }
  if (PLAN2D_COMPACT_LABELS[modId]) {
    return PLAN2D_COMPACT_LABELS[modId];
  }
  const fallback = String((mod && (mod.short_label || mod.label)) || modId);
  const words = fallback.trim().split(/\s+/);
  if (words.length <= 1) {
    return [fallback];
  }
  const mid = Math.ceil(words.length / 2);
  return [words.slice(0, mid).join(' '), words.slice(mid).join(' ')];
}

export function renderPlan2D(container, catalog, selection, evaluation) {
  if (!container) {
    return;
  }

  const van = catalog.van_sizes[selection.van_size] || catalog.van_sizes.L1;
  const scale = van.id === 'L2' ? 0.13 : 0.155;
  const padX = 72;
  const padY = 52;
  const bayW = van.width_mm * scale;
  const bayL = van.length_mm * scale;

  const selectedAddons = selection.addons || [];
  const hasOverhead = selectedAddons.includes('upper_cabinet_left');
  const hasPowerPack = selectedAddons.includes('power_pack_12v');
  const addonsCatalog = catalog.addons || {};
  const activeAddonLabels = selectedAddons
    .map((id) => addonsCatalog[id] && (addonsCatalog[id].short_label || addonsCatalog[id].label))
    .filter(Boolean);
  const legendH = activeAddonLabels.length > 0 ? 34 : 0;

  const svgW = bayW + padX * 2;
  const svgH = bayL + padY * 2 + legendH;

  const isGraphite = selection.finish === 'hpl_graphite';
  const collisions = (evaluation && evaluation.collisions) || [];
  const collidingIds = new Set();
  collisions.forEach((c) => {
    collidingIds.add(c.module_a);
    collidingIds.add(c.module_b);
  });

  const arch = van.wheel_arches;
  let archSvg = '';
  if (arch) {
    const leftArchCx = padX + (arch.width_mm * scale) / 2;
    const rightArchCx = padX + (van.width_mm - arch.width_mm / 2) * scale;
    const archCy = padY + (arch.z_start_mm + arch.length_mm / 2) * scale;
    archSvg = `
      <rect x="${padX}" y="${padY + arch.z_start_mm * scale}" width="${arch.width_mm * scale}" height="${arch.length_mm * scale}" fill="#2F3633" opacity="0.2" stroke="#2F3633" stroke-width="1"/>
      <text x="${leftArchCx}" y="${archCy + 2.5}" text-anchor="middle" font-size="7.5" font-weight="600" fill="#46504B" transform="rotate(-90 ${leftArchCx} ${archCy})">Nadkole</text>
      <rect x="${padX + (van.width_mm - arch.width_mm) * scale}" y="${padY + arch.z_start_mm * scale}" width="${arch.width_mm * scale}" height="${arch.length_mm * scale}" fill="#2F3633" opacity="0.2" stroke="#2F3633" stroke-width="1"/>
      <text x="${rightArchCx}" y="${archCy + 2.5}" text-anchor="middle" font-size="7.5" font-weight="600" fill="#46504B" transform="rotate(-90 ${rightArchCx} ${archCy})">Nadkole</text>
    `;
  }

  const modulesSvg = (selection.modules || [])
    .map((modId) => {
      const mod = catalog.modules[modId];
      if (!mod || !mod.aabb_by_van || !mod.aabb_by_van[van.id]) {
        return '';
      }
      const box = mod.aabb_by_van[van.id];
      const rx = padX + box.x[0] * scale;
      const ry = padY + box.z[0] * scale;
      const rw = (box.x[1] - box.x[0]) * scale;
      const rh = (box.z[1] - box.z[0]) * scale;
      const bad = collidingIds.has(modId);

      let fill = isGraphite ? '#4A524E' : (mod.group === 'bed' ? '#DEC398' : '#EADAC0');
      if (bad) {
        fill = '#FADCD9';
      }
      const stroke = bad ? '#B8322A' : '#A64A20';
      const textFill = isGraphite && !bad ? '#FAF8F4' : '#141917';
      const subFill = isGraphite && !bad ? '#D7E0DC' : '#46504B';

      let labelX = rx + rw / 2;
      let labelY = ry + rh / 2;
      let tightWorktopBand = false;

      if (modId === 'bed_longitudinal' && hasOverhead) {
        labelX = padX + ((280 + box.x[1]) / 2) * scale;
      }

      if (modId === 'worktop_fold' && hasPowerPack) {
        const colZs = collisions
          .filter((c) => (c.module_a === 'worktop_fold' || c.module_b === 'worktop_fold') && c.overlap_aabb)
          .map((c) => c.overlap_aabb.z[0])
          .filter((z) => z > 410);
        const minColZ = colZs.length > 0 ? Math.min(box.z[1], ...colZs) : box.z[1];
        labelY = padY + ((410 + minColZ) / 2) * scale;
        if (minColZ - 410 < 200) {
          tightWorktopBand = true;
        }
      }

      if (modId === 'kitchen_full' && bad) {
        const colZs = collisions
          .filter((c) => (c.module_a === 'kitchen_full' || c.module_b === 'kitchen_full') && c.overlap_aabb)
          .map((c) => c.overlap_aabb.z[0])
          .filter((z) => z > box.z[0]);
        if (colZs.length > 0) {
          const minColZ = Math.min(...colZs);
          labelY = padY + ((box.z[0] + minColZ) / 2) * scale;
        }
      }

      const isNarrow = rw < 76;
      const titleSize = isNarrow ? (rw < 64 ? 8.2 : 9) : 10;
      const dimSize = isNarrow ? (rw < 64 ? 7.2 : 8) : 8.5;
      const titleLines = resolvePlan2DTitleLines(modId, mod, tightWorktopBand);
      const dimLabel = isNarrow
        ? `${box.z[1] - box.z[0]}×${box.x[1] - box.x[0]}`
        : `${box.z[1] - box.z[0]} × ${box.x[1] - box.x[0]} mm`;

      const lineHeight = titleSize + 2;
      const totalTextLines = tightWorktopBand ? titleLines.length : titleLines.length + 1;
      const blockHeight = (totalTextLines - 1) * lineHeight;
      const startY = labelY - blockHeight / 2 + titleSize * 0.35;

      const titleSvg = titleLines
        .map(
          (line, idx) =>
            `<text x="${labelX}" y="${startY + idx * lineHeight}" text-anchor="middle" font-size="${titleSize}" font-weight="600" fill="${textFill}">${escapeSvg(line)}</text>`
        )
        .join('');
      const dimSvg = tightWorktopBand
        ? ''
        : `<text x="${labelX}" y="${startY + titleLines.length * lineHeight}" text-anchor="middle" font-size="${dimSize}" fill="${subFill}">${escapeSvg(dimLabel)}</text>`;

      return `
        <g>
          <rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="${fill}" stroke="${stroke}" stroke-width="1.6" rx="3"/>
          <g data-mv-plan-label="${escapeSvg(modId)}" data-label-x="${labelX.toFixed(1)}" data-label-y="${labelY.toFixed(1)}">
            ${titleSvg}
            ${dimSvg}
          </g>
        </g>
      `;
    })
    .join('');

  const addonsSvg = selectedAddons
    .map((addonId) => {
      const addon = addonsCatalog[addonId];
      if (!addon || !addon.aabb_by_van || !addon.aabb_by_van[van.id]) {
        return '';
      }
      const box = addon.aabb_by_van[van.id];
      const rx = padX + box.x[0] * scale;
      const ry = padY + box.z[0] * scale;
      const rw = (box.x[1] - box.x[0]) * scale;
      const rh = (box.z[1] - box.z[0]) * scale;
      const cx = rx + rw / 2;
      const cy = ry + rh / 2;

      if (addonId === 'upper_cabinet_left') {
        const strokeColor = isGraphite ? '#E99559' : '#A64A20';
        return `
          <g>
            <rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="#E99559" fill-opacity="0.20" stroke="${strokeColor}" stroke-width="1.4" stroke-dasharray="4 3" rx="2"/>
            <g data-mv-plan-label="upper_cabinet_left" data-label-x="${cx.toFixed(1)}" data-label-y="${cy.toFixed(1)}" transform="rotate(-90 ${cx} ${cy})">
              <rect x="${cx - 44}" y="${cy - 8}" width="88" height="16" rx="3" fill="#FAF8F4" fill-opacity="0.94" stroke="#A64A20" stroke-width="0.9"/>
              <text x="${cx}" y="${cy + 3}" text-anchor="middle" font-size="8.2" font-weight="700" fill="#8C3D19">Szafka górna</text>
            </g>
          </g>
        `;
      }

      if (addonId === 'power_pack_12v') {
        return `
          <g>
            <rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="#1D3B2E" fill-opacity="0.95" stroke="#E99559" stroke-width="1.4" rx="2"/>
            <g data-mv-plan-label="power_pack_12v" data-label-x="${cx.toFixed(1)}" data-label-y="${cy.toFixed(1)}">
              <text x="${cx}" y="${cy - 2.5}" text-anchor="middle" font-size="7.2" font-weight="700" fill="#FAF8F4">Pakiet 12V</text>
              <text x="${cx}" y="${cy + 7.5}" text-anchor="middle" font-size="6.8" font-weight="600" fill="#D7E0DC">LiFePO4</text>
            </g>
          </g>
        `;
      }

      if (addonId === 'heater_2kw') {
        return `
          <g>
            <rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="#1D3B2E" fill-opacity="0.95" stroke="#E99559" stroke-width="1.4" rx="2"/>
            <g data-mv-plan-label="heater_2kw" data-label-x="${cx.toFixed(1)}" data-label-y="${cy.toFixed(1)}">
              <text x="${cx}" y="${cy - 2}" text-anchor="middle" font-size="7.2" font-weight="700" fill="#FAF8F4">Ogrzew.</text>
              <text x="${cx}" y="${cy + 7.5}" text-anchor="middle" font-size="7.2" font-weight="600" fill="#D7E0DC">2 kW</text>
            </g>
          </g>
        `;
      }

      return `
        <g>
          <rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="#1D3B2E" fill-opacity="0.95" stroke="#E99559" stroke-width="1.4" rx="2"/>
          <g data-mv-plan-label="${escapeSvg(addonId)}" data-label-x="${cx.toFixed(1)}" data-label-y="${cy.toFixed(1)}">
            <text x="${cx}" y="${cy + 3}" text-anchor="middle" font-size="7.5" font-weight="600" fill="#FAF8F4">${escapeSvg(addon.short_label || addon.label)}</text>
          </g>
        </g>
      `;
    })
    .join('');

  const collisionSvg = collisions
    .map((col) => {
      if (!col.overlap_aabb) {
        return '';
      }
      const b = col.overlap_aabb;
      const rx = padX + b.x[0] * scale;
      const ry = padY + b.z[0] * scale;
      const rw = (b.x[1] - b.x[0]) * scale;
      const rh = (b.z[1] - b.z[0]) * scale;
      const badgeX = clamp(rx + rw / 2, padX + 46, padX + bayW - 46);
      const badgeY = ry + rh / 2;
      return `
        <g>
          <rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="url(#mv-hatch)" stroke="#B8322A" stroke-width="2" stroke-dasharray="4 3"/>
          <rect x="${badgeX - 44}" y="${badgeY - 9}" width="88" height="18" rx="4" fill="#FAF8F4" stroke="#B8322A" stroke-width="1.2"/>
          <text x="${badgeX}" y="${badgeY + 3.5}" text-anchor="middle" font-size="8.8" font-weight="700" fill="#8C1D18">Kolizja ${col.overlap_z_mm} mm</text>
        </g>
      `;
    })
    .join('');

  const legendSvg = activeAddonLabels.length > 0
    ? `<text x="${svgW / 2}" y="${padY + bayL + 48}" text-anchor="middle" font-size="8.5" fill="#46504B">Dodatki: ${escapeSvg(activeAddonLabels.join(' · '))}</text>`
    : '';

  const sm = evaluation && evaluation.space_metrics;
  const aisleNote = sm && typeof sm.aisle_width_mm === 'number'
    ? `Przejście min. ${sm.aisle_width_mm} mm · Zajęte ${sm.occupied_pct}%`
    : '';

  container.innerHTML = `
    <svg class="mv-plan2d__svg" viewBox="0 0 ${svgW} ${svgH}" role="img" aria-label="Rzut 2D zabudowy przestrzeni ładunkowej ${escapeSvg(van.id)}">
      <defs>
        <pattern id="mv-hatch" width="8" height="8" patternTransform="rotate(45 0 0)" patternUnits="userSpaceOnUse">
          <rect width="8" height="8" fill="#B8322A" fill-opacity="0.18"/>
          <line x1="0" y1="0" x2="0" y2="8" stroke="#B8322A" stroke-width="2" stroke-opacity="0.55"/>
        </pattern>
      </defs>
      <text x="${svgW / 2}" y="22" text-anchor="middle" font-size="11" font-weight="700" fill="#141917">PRZÓD · PRZEGRODA KABINY (0 mm)</text>
      <text x="${svgW / 2}" y="37" text-anchor="middle" font-size="9.5" fill="#46504B">${escapeSvg(aisleNote)}</text>
      <rect x="${padX}" y="${padY}" width="${bayW}" height="${bayL}" fill="#EFECE4" stroke="#141917" stroke-width="2" rx="2"/>
      ${archSvg}
      ${modulesSvg}
      ${addonsSvg}
      ${collisionSvg}
      <line x1="${padX - 18}" y1="${padY}" x2="${padX - 18}" y2="${padY + bayL}" stroke="#8C8578" stroke-width="1"/>
      <text x="${padX - 24}" y="${padY + bayL / 2}" text-anchor="middle" font-size="9.5" fill="#46504B" transform="rotate(-90 ${padX - 24} ${padY + bayL / 2})">${van.length_mm} mm</text>
      <line x1="${padX}" y1="${padY + bayL + 14}" x2="${padX + bayW}" y2="${padY + bayL + 14}" stroke="#8C8578" stroke-width="1"/>
      <text x="${svgW / 2}" y="${padY + bayL + 30}" text-anchor="middle" font-size="11" font-weight="700" fill="#141917">TYŁ · DRZWI (szer. ${van.width_mm} mm)</text>
      ${legendSvg}
    </svg>
  `;
}

function escapeSvg(text) {
  return String(text)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');
}

function clamp(val, min, max) {
  return Math.max(min, Math.min(max, val));
}

function createPlan2DController(container, zoomLabelEl) {
  let zoom = 1;
  let panX = 0;
  let panY = 0;

  if (!container) {
    return {
      zoomBy() {},
      reset() {},
      applyTransform() {},
    };
  }

  function clampPan(nextZoom, nextX, nextY) {
    if (nextZoom <= 1.01) {
      return { x: 0, y: 0 };
    }
    const rect = container.getBoundingClientRect();
    const maxX = Math.max(40, (rect.width * (nextZoom - 1)) / 2 + 80);
    const maxY = Math.max(40, (rect.height * (nextZoom - 1)) / 2 + 80);
    return {
      x: clamp(nextX, -maxX, maxX),
      y: clamp(nextY, -maxY, maxY),
    };
  }

  function applyTransform() {
    const svg = container.querySelector('.mv-plan2d__svg');
    if (svg) {
      svg.style.transform = `translate3d(${panX.toFixed(1)}px, ${panY.toFixed(1)}px, 0) scale(${zoom.toFixed(3)})`;
    }
    container.classList.toggle('is-zoomed', zoom > 1.01);
    if (zoomLabelEl) {
      zoomLabelEl.textContent = `${Math.round(zoom * 100)}%`;
    }
  }

  function zoomTo(targetZoom, clientX, clientY) {
    const prevZoom = zoom;
    const nextZoom = clamp(targetZoom, 1, 3.5);
    const snappedZoom = nextZoom <= 1.03 ? 1 : nextZoom;

    if (snappedZoom === 1) {
      zoom = 1;
      panX = 0;
      panY = 0;
      applyTransform();
      return;
    }

    let nextX = panX;
    let nextY = panY;
    if (typeof clientX === 'number' && typeof clientY === 'number') {
      const rect = container.getBoundingClientRect();
      const cx = clientX - rect.left - rect.width / 2;
      const cy = clientY - rect.top - rect.height / 2;
      const ratio = snappedZoom / prevZoom;
      nextX = cx - ratio * (cx - panX);
      nextY = cy - ratio * (cy - panY);
    } else {
      const ratio = snappedZoom / prevZoom;
      nextX = panX * ratio;
      nextY = panY * ratio;
    }

    const clamped = clampPan(snappedZoom, nextX, nextY);
    zoom = snappedZoom;
    panX = clamped.x;
    panY = clamped.y;
    applyTransform();
  }

  function zoomBy(factor) {
    zoomTo(zoom * factor);
  }

  function reset() {
    zoom = 1;
    panX = 0;
    panY = 0;
    applyTransform();
  }

  let wheelArmed = false;

  if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', (e) => {
      if (e.target !== container && !container.contains(e.target)) {
        wheelArmed = false;
      }
    });
  }

  container.addEventListener(
    'wheel',
    (e) => {
      if (!wheelArmed && !e.ctrlKey && zoom <= 1.01) {
        return;
      }
      e.preventDefault();
      const factor = Math.exp(-e.deltaY * 0.0018);
      zoomTo(zoom * factor, e.clientX, e.clientY);
    },
    { passive: false }
  );

  container.addEventListener('dblclick', (e) => {
    e.preventDefault();
    wheelArmed = true;
    if (zoom > 1.15) {
      reset();
    } else {
      zoomTo(2.1, e.clientX, e.clientY);
    }
  });

  let isPanning = false;
  let lastPtr = { x: 0, y: 0 };

  container.addEventListener('pointerdown', (e) => {
    if (e.pointerType === 'mouse') {
      wheelArmed = true;
    }
    if (e.button !== 0 && e.pointerType === 'mouse') {
      return;
    }
    if (zoom <= 1.01) {
      return;
    }
    isPanning = true;
    lastPtr = { x: e.clientX, y: e.clientY };
    container.classList.add('is-panning');
    if (container.setPointerCapture) {
      container.setPointerCapture(e.pointerId);
    }
  });

  container.addEventListener('pointermove', (e) => {
    if (!isPanning) {
      return;
    }
    const dx = e.clientX - lastPtr.x;
    const dy = e.clientY - lastPtr.y;
    lastPtr = { x: e.clientX, y: e.clientY };
    const clamped = clampPan(zoom, panX + dx, panY + dy);
    panX = clamped.x;
    panY = clamped.y;
    applyTransform();
  });

  const endPan = (e) => {
    if (!isPanning) {
      return;
    }
    isPanning = false;
    container.classList.remove('is-panning');
    if (container.hasPointerCapture && container.hasPointerCapture(e.pointerId)) {
      container.releasePointerCapture(e.pointerId);
    }
  };
  container.addEventListener('pointerup', endPan);
  container.addEventListener('pointercancel', endPan);

  return {
    zoomBy,
    reset,
    applyTransform,
  };
}

if (typeof document !== 'undefined') {
  const bootstrapData = readBootstrap();
  const rootEl = document.querySelector('[data-mv-configurator]');
  if (bootstrapData && rootEl) {
    initConfigurator(rootEl, bootstrapData);
  }
}
