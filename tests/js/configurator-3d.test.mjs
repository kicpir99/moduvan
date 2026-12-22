import assert from 'node:assert/strict';

// Minimal DOM stub for canvas texture generation and 2D plan rendering in Node.
const fakeCtx = {
  fillStyle: '#000',
  strokeStyle: '#000',
  lineWidth: 1,
  fillRect() {},
  beginPath() {},
  moveTo() {},
  lineTo() {},
  bezierCurveTo() {},
  stroke() {},
};

globalThis.document = {
  createElement(tag) {
    if (tag === 'canvas') {
      return {
        width: 256,
        height: 256,
        getContext() {
          return fakeCtx;
        },
      };
    }
    return {};
  },
  querySelector() {
    return null;
  },
  getElementById() {
    return null;
  },
};

const {
  buildVanShell,
  buildModuleMesh,
  buildAddonMesh,
  getFinishTexture,
  renderPlan2D,
  aabbToSceneBox,
  evaluateSelectionLocally,
  parseSelectionFromQuery,
} = await import('../../wp-content/plugins/moduvan-core/assets/js/configurator-3d.js');

const catalog = {
  currency: 'PLN',
  van_sizes: {
    L1: {
      id: 'L1',
      label: 'Van L1',
      base_label: 'Podłoga i szyny montażowe L1',
      length_mm: 2400,
      width_mm: 1700,
      height_mm: 1550,
      base_price: 4200,
      base_weight_kg: 48,
      wheel_arches: { length_mm: 780, width_mm: 220, height_mm: 310, z_start_mm: 1090 },
    },
    L2: {
      id: 'L2',
      label: 'Van L2H2',
      base_label: 'Podłoga i szyny montażowe L2',
      length_mm: 3100,
      width_mm: 1750,
      height_mm: 1750,
      base_price: 5400,
      base_weight_kg: 62,
      wheel_arches: { length_mm: 820, width_mm: 230, height_mm: 320, z_start_mm: 1580 },
    },
  },
  modules: {
    bed_longitudinal: {
      id: 'bed_longitudinal',
      group: 'bed',
      label: 'Łóżko wzdłużne',
      short_label: 'Łóżko wzdłużne',
      price: 3400,
      weight_kg: 42,
      aabb_by_van: {
        L1: { x: [0, 1050], y: [0, 440], z: [550, 2400] },
        L2: { x: [0, 1050], y: [0, 440], z: [1250, 3100] },
      },
    },
    bed_transverse: {
      id: 'bed_transverse',
      group: 'bed',
      label: 'Łóżko poprzeczne',
      short_label: 'Łóżko poprzeczne',
      price: 3600,
      weight_kg: 45,
      aabb_by_van: {
        L1: { x: [0, 1700], y: [0, 440], z: [1050, 2400] },
        L2: { x: [0, 1750], y: [0, 440], z: [1750, 3100] },
      },
    },
    kitchen_compact: {
      id: 'kitchen_compact',
      group: 'kitchen',
      label: 'Szafka kompaktowa',
      short_label: 'Szafka kompaktowa',
      price: 2200,
      weight_kg: 28,
      aabb_by_van: {
        L1: { x: [1250, 1700], y: [0, 820], z: [80, 930] },
        L2: { x: [1300, 1750], y: [0, 820], z: [80, 930] },
      },
    },
    kitchen_full: {
      id: 'kitchen_full',
      group: 'kitchen',
      label: 'Szafka pełna',
      short_label: 'Szafka pełna',
      price: 2900,
      weight_kg: 36,
      aabb_by_van: {
        L1: { x: [1220, 1700], y: [0, 820], z: [80, 1280] },
        L2: { x: [1270, 1750], y: [0, 820], z: [80, 1280] },
      },
    },
    worktop_fold: {
      id: 'worktop_fold',
      group: 'worktop',
      label: 'Blat składany',
      short_label: 'Blat składany',
      price: 1150,
      weight_kg: 14,
      aabb_by_van: {
        L1: { x: [0, 460], y: [0, 760], z: [80, 800] },
        L2: { x: [0, 460], y: [0, 760], z: [80, 800] },
      },
    },
  },
  finishes: {
    birch_plywood: { id: 'birch_plywood', label: 'Sklejka brzozowa', price: 0, color_hex: '#D8BE96' },
    hpl_graphite: { id: 'hpl_graphite', label: 'Laminat HPL grafitowy', price: 1400, color_hex: '#4A524E' },
  },
  addons: {
    upper_cabinet_left: {
      id: 'upper_cabinet_left',
      label: 'Szafka górna podsufitowa',
      short_label: 'Szafka górna',
      price: 1450,
      weight_kg: 14,
      aabb_by_van: {
        L1: { x: [0, 280], y: [1190, 1470], z: [680, 2080] },
        L2: { x: [0, 280], y: [1390, 1670], z: [1100, 2700] },
      },
    },
    power_pack_12v: {
      id: 'power_pack_12v',
      label: 'Pakiet elektryczny 12V + LiFePO4 100Ah',
      short_label: 'Pakiet 12V LiFePO4',
      price: 3200,
      weight_kg: 18,
      aabb_by_van: {
        L1: { x: [40, 380], y: [0, 250], z: [110, 410] },
        L2: { x: [40, 380], y: [0, 250], z: [110, 410] },
      },
    },
    heater_2kw: {
      id: 'heater_2kw',
      label: 'Ogrzewanie postojowe 2 kW',
      short_label: 'Ogrzewanie 2 kW',
      price: 2600,
      weight_kg: 9,
      aabb_by_van: {
        L1: { x: [620, 940], y: [0, 190], z: [40, 250] },
        L2: { x: [650, 970], y: [0, 190], z: [40, 250] },
      },
    },
  },
};

// 1. Textures must initialize without TDZ errors and return cached instances.
const texBirch1 = getFinishTexture('birch_plywood', '#D8BE96');
const texBirch2 = getFinishTexture('birch_plywood', '#D8BE96');
const texHpl = getFinishTexture('hpl_graphite', '#4A524E');
assert.ok(texBirch1, 'Birch texture created');
assert.equal(texBirch1, texBirch2, 'Texture cache reuses identical finish texture');
assert.ok(texHpl, 'HPL graphite texture created');

// 2. Both L1 and L2 van shells build rich structural groups.
for (const vanId of ['L1', 'L2']) {
  const shell = buildVanShell(catalog.van_sizes[vanId]);
  assert.ok(shell.children.length >= 18, `Van shell ${vanId} has ribs, rails, sill, arches`);
}

// 3. Every module x finish x collision state builds detailed procedural sub-meshes without crashing.
for (const mod of Object.values(catalog.modules)) {
  for (const finishId of ['birch_plywood', 'hpl_graphite']) {
    const finishHex = catalog.finishes[finishId].color_hex;
    for (const isColliding of [false, true]) {
      const group = buildModuleMesh(mod, mod.aabb_by_van.L1, catalog.van_sizes.L1, isColliding, finishHex, finishId);
      assert.ok(
        group.children.length >= 4,
        `${mod.id} (${finishId}, colliding=${isColliding}) has procedural sub-meshes (got ${group.children.length})`
      );
    }
  }
}

// 4. Addon 3D meshes render cleanly for all 3 addons x both finishes.
for (const addon of Object.values(catalog.addons)) {
  for (const finishId of ['birch_plywood', 'hpl_graphite']) {
    const group = buildAddonMesh(
      addon,
      addon.aabb_by_van.L1,
      catalog.van_sizes.L1,
      catalog.finishes[finishId].color_hex,
      finishId
    );
    assert.ok(group.children.length >= 4, `Addon ${addon.id} (${finishId}) builds >= 4 sub-meshes`);
  }
}

// 5. Scene box coordinate mapping sanity check.
const box = aabbToSceneBox(catalog.modules.bed_longitudinal.aabb_by_van.L1, catalog.van_sizes.L1);
assert.ok(Math.abs(box.sx - 1.05) < 1e-6);
assert.ok(Math.abs(box.sz - 1.85) < 1e-6);

// 6. 2D SVG plan renders valid (with addons) and colliding states.
const fakePlanContainer = { innerHTML: '' };
renderPlan2D(
  fakePlanContainer,
  catalog,
  {
    van_size: 'L1',
    modules: ['bed_longitudinal', 'kitchen_compact'],
    finish: 'birch_plywood',
    addons: ['upper_cabinet_left', 'power_pack_12v', 'heater_2kw'],
  },
  { valid: true, collisions: [], space_metrics: { aisle_width_mm: 200, occupied_pct: 57 } }
);
assert.match(fakePlanContainer.innerHTML, /PRZÓD/);
assert.match(fakePlanContainer.innerHTML, /Przejście min\. 200 mm/);
assert.match(fakePlanContainer.innerHTML, /Szafka górna/);
assert.match(fakePlanContainer.innerHTML, /Pakiet 12V LiFePO4/);
assert.match(fakePlanContainer.innerHTML, /Ogrzewanie 2 kW/);

renderPlan2D(
  fakePlanContainer,
  catalog,
  { van_size: 'L1', modules: ['bed_transverse', 'kitchen_full'], finish: 'hpl_graphite' },
  {
    valid: false,
    collisions: [
      {
        module_a: 'bed_transverse',
        module_b: 'kitchen_full',
        overlap_z_mm: 230,
        overlap_aabb: { x: [1220, 1700], y: [0, 440], z: [1050, 1280] },
      },
    ],
    space_metrics: { aisle_width_mm: 1220, occupied_pct: 68 },
  }
);
assert.match(fakePlanContainer.innerHTML, /Kolizja 230 mm/);

// 7. Plan 2D compact labels, contrast, and non-overlapping label anchor shifts (L2 + hpl_graphite + all addons).
const graphiteNoOverhead = { innerHTML: '' };
renderPlan2D(
  graphiteNoOverhead,
  catalog,
  {
    van_size: 'L2',
    modules: ['bed_longitudinal', 'kitchen_compact', 'worktop_fold'],
    finish: 'hpl_graphite',
    addons: [],
  },
  { valid: true, collisions: [], space_metrics: { aisle_width_mm: 250, occupied_pct: 48 } }
);
const bedXWithoutMatch = graphiteNoOverhead.innerHTML.match(/data-mv-plan-label="bed_longitudinal"[^>]*data-label-x="([0-9.]+)"/);
assert.ok(bedXWithoutMatch, 'bed_longitudinal label exposes data-label-x');
const bedXWithoutOverhead = parseFloat(bedXWithoutMatch[1]);

const graphiteAllAddons = { innerHTML: '' };
renderPlan2D(
  graphiteAllAddons,
  catalog,
  {
    van_size: 'L2',
    modules: ['bed_longitudinal', 'kitchen_compact', 'worktop_fold'],
    finish: 'hpl_graphite',
    addons: ['upper_cabinet_left', 'power_pack_12v', 'heater_2kw'],
  },
  { valid: true, collisions: [], space_metrics: { aisle_width_mm: 250, occupied_pct: 52 } }
);
const html2D = graphiteAllAddons.innerHTML;
assert.match(html2D, />Kuchnia<\/text>/);
assert.match(html2D, />kompakt<\/text>/);
assert.match(html2D, />Blat<\/text>/);
assert.match(html2D, />składany<\/text>/);
assert.match(html2D, />Pakiet 12V<\/text>/);
assert.match(html2D, />LiFePO4<\/text>/);
assert.match(html2D, />Ogrzew\.<\/text>/);
assert.match(html2D, />2 kW<\/text>/);
assert.match(html2D, />Szafka górna<\/text>/);
assert.match(html2D, /Dodatki: Szafka górna · Pakiet 12V LiFePO4 · Ogrzewanie 2 kW/);
assert.match(html2D, /transform="rotate\(-90 [^"]+\)">Nadkole<\/text>/);
assert.match(html2D, /data-mv-plan-label="upper_cabinet_left"[^>]*transform="rotate\(-90 /);

const worktopYMatch = html2D.match(/data-mv-plan-label="worktop_fold"[^>]*data-label-y="([0-9.]+)"/);
const powerYMatch = html2D.match(/data-mv-plan-label="power_pack_12v"[^>]*data-label-y="([0-9.]+)"/);
assert.ok(worktopYMatch && powerYMatch, 'worktop_fold and power_pack_12v expose data-label-y');
assert.ok(
  Math.abs(parseFloat(worktopYMatch[1]) - parseFloat(powerYMatch[1])) >= 35,
  'worktop_fold label shifts below power_pack_12v without overlap'
);

const bedXWithMatch = html2D.match(/data-mv-plan-label="bed_longitudinal"[^>]*data-label-x="([0-9.]+)"/);
assert.ok(bedXWithMatch, 'bed_longitudinal exposes shifted data-label-x with upper_cabinet_left');
assert.ok(
  parseFloat(bedXWithMatch[1]) > bedXWithoutOverhead + 10,
  'bed_longitudinal label shifts right away from upper_cabinet_left'
);

// 8. Instant 0 ms local optimistic evaluation mirrors server Configurator_Engine exactly.
const evalL1Default = evaluateSelectionLocally(catalog, {
  van_size: 'L1',
  modules: ['bed_longitudinal', 'kitchen_compact'],
  finish: 'birch_plywood',
  addons: [],
});
assert.equal(evalL1Default.valid, true);
assert.equal(evalL1Default.total_price, 9800);
assert.equal(evalL1Default.total_weight_kg, 118);
assert.equal(evalL1Default.space_metrics.occupied_area_m2, 2.33);
assert.equal(evalL1Default.space_metrics.occupied_pct, 57);
assert.equal(evalL1Default.space_metrics.aisle_width_mm, 200);
assert.equal(evalL1Default.breakdown.length, 4);

const evalL1Collision = evaluateSelectionLocally(catalog, {
  van_size: 'L1',
  modules: ['bed_transverse', 'kitchen_full'],
  finish: 'birch_plywood',
  addons: [],
});
assert.equal(evalL1Collision.valid, false);
assert.equal(evalL1Collision.code, 'module_collision');
assert.equal(evalL1Collision.collisions[0].overlap_z_mm, 230);
assert.equal(evalL1Collision.estimated_weight_kg, 129);
assert.equal(evalL1Collision.selected_breakdown.length, 4);

const evalL2All = evaluateSelectionLocally(catalog, {
  van_size: 'L2',
  modules: ['worktop_fold', 'kitchen_compact', 'bed_longitudinal'],
  finish: 'hpl_graphite',
  addons: ['heater_2kw', 'upper_cabinet_left', 'power_pack_12v'],
});
assert.equal(evalL2All.valid, true);
assert.equal(evalL2All.total_price, 20800);
assert.equal(evalL2All.total_weight_kg, 187);
assert.deepEqual(evalL2All.canonical.modules, ['bed_longitudinal', 'kitchen_compact', 'worktop_fold']);
assert.deepEqual(evalL2All.canonical.addons, ['upper_cabinet_left', 'power_pack_12v', 'heater_2kw']);

const evalEmpty = evaluateSelectionLocally(catalog, {
  van_size: 'L1',
  modules: [],
  finish: 'birch_plywood',
  addons: [],
});
assert.equal(evalEmpty.valid, false);
assert.equal(evalEmpty.code, 'no_modules_selected');
assert.equal(evalEmpty.space_metrics.occupied_pct, 0);

// 9. URL query parsing & sanitization for shareable configurator links.
assert.equal(parseSelectionFromQuery('', catalog), null);

const parsedValid = parseSelectionFromQuery(
  '?van_size=L2&modules=bed_longitudinal,kitchen_compact,worktop_fold&finish=hpl_graphite&addons=power_pack_12v,heater_2kw',
  catalog
);
assert.deepEqual(parsedValid, {
  van_size: 'L2',
  modules: ['bed_longitudinal', 'kitchen_compact', 'worktop_fold'],
  finish: 'hpl_graphite',
  addons: ['power_pack_12v', 'heater_2kw'],
});

const parsedSanitized = parseSelectionFromQuery(
  '?van_size=FAKE&modules=bed_longitudinal,bed_transverse,unknown&finish=nope&addons=fake,heater_2kw',
  catalog
);
assert.deepEqual(parsedSanitized, {
  van_size: 'L1',
  modules: ['bed_longitudinal'],
  finish: 'birch_plywood',
  addons: ['heater_2kw'],
});

console.log('ALL_3D_RUNTIME_TESTS_PASSED');
