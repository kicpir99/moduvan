<?php
/**
 * Unit tests for ModuVan Stage 1 Configurator Catalog and Engine.
 */

declare(strict_types=1);

use ModuVanCore\Configurator\Catalog;
use ModuVanCore\Configurator\Configurator_Engine;

function mv_make_engine(): Configurator_Engine {
	mv_assert_true( class_exists( Catalog::class ), 'Catalog class must exist' );
	mv_assert_true( class_exists( Configurator_Engine::class ), 'Configurator_Engine class must exist' );

	return new Configurator_Engine( new Catalog() );
}

function test_valid_default_l1_longitudinal_and_compact(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( $res['valid'], 'Default L1 configuration should be valid' );
	mv_assert_same( 200, $res['http_status'], 'HTTP status' );
	mv_assert_same( 9800, $res['total_price'], 'Total price PLN' );
	mv_assert_same( 118, $res['total_weight_kg'], 'Total weight kg' );

	$keys = array_column( $res['breakdown'], 'key' );
	mv_assert_same( [ 'base', 'bed_longitudinal', 'kitchen_compact', 'birch_plywood' ], $keys, 'Breakdown keys' );
}

function test_valid_l1_transverse_bed_and_compact_kitchen(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_transverse', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( $res['valid'], 'Transverse + compact should be valid' );
	mv_assert_same( 10000, $res['total_price'], 'Total price PLN' );
	mv_assert_same( 121, $res['total_weight_kg'], 'Total weight kg' );
}

function test_valid_l1_longitudinal_bed_and_full_kitchen(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_full' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( $res['valid'], 'Longitudinal + full kitchen should be valid' );
	mv_assert_same( 10500, $res['total_price'], 'Total price PLN' );
	mv_assert_same( 126, $res['total_weight_kg'], 'Total weight kg' );
}

function test_valid_single_module_l1(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( $res['valid'], 'Single module L1 should be valid' );
	mv_assert_same( 7600, $res['total_price'], 'Total price PLN' );
	mv_assert_same( 90, $res['total_weight_kg'], 'Total weight kg' );
}

function test_collision_transverse_bed_and_full_kitchen_in_l1(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_transverse', 'kitchen_full' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_false( $res['valid'], 'Transverse + full kitchen must collide in L1' );
	mv_assert_same( 422, $res['http_status'], 'Collision HTTP status' );
	mv_assert_same( 'module_collision', $res['code'], 'Collision error code' );
	mv_assert_true( ! empty( $res['collisions'] ), 'Collisions list non-empty' );
	mv_assert_same( 230, $res['collisions'][0]['overlap_z_mm'], 'Overlap Z mm (1050..1280)' );
	mv_assert_contains( '230', $res['message'], 'Message states overlap mm' );
}

function test_empty_modules_rejected(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_false( $res['valid'], 'Empty modules must fail' );
	mv_assert_same( 422, $res['http_status'], 'HTTP status' );
	mv_assert_same( 'no_modules_selected', $res['code'], 'Error code' );
}

function test_duplicate_module_group_rejected(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'bed_transverse' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_false( $res['valid'], 'Two beds must fail' );
	mv_assert_same( 422, $res['http_status'], 'HTTP status' );
	mv_assert_same( 'duplicate_module_group', $res['code'], 'Error code' );
}

function test_unknown_or_inactive_variants_rejected(): void {
	$engine = mv_make_engine();

	$res_van = $engine->evaluate(
		[
			'van_size' => 'L3',
			'modules'  => [ 'bed_longitudinal' ],
			'finish'   => 'birch_plywood',
		]
	);
	mv_assert_false( $res_van['valid'], 'L3 must fail as unsupported van size' );
	mv_assert_same( 'invalid_van_size', $res_van['code'], 'Invalid van size code' );

	$res_mod = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'fake_module' ],
			'finish'   => 'birch_plywood',
		]
	);
	mv_assert_false( $res_mod['valid'], 'Fake module must fail' );
	mv_assert_same( 'invalid_module', $res_mod['code'], 'Invalid module code' );

	$res_fin = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal' ],
			'finish'   => 'oak',
		]
	);
	mv_assert_false( $res_fin['valid'], 'Oak finish must fail' );
	mv_assert_same( 'invalid_finish', $res_fin['code'], 'Invalid finish code' );
}

function test_client_price_tampering_rejected(): void {
	$engine        = mv_make_engine();
	$forbiddenKeys = [ 'price', 'total', 'total_price', 'unit_price', 'custom_price', 'amount', 'subtotal', 'line_total' ];

	foreach ( $forbiddenKeys as $key ) {
		$res = $engine->evaluate(
			[
				'van_size' => 'L1',
				'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
				'finish'   => 'birch_plywood',
				$key       => 1,
			]
		);
		mv_assert_false( $res['valid'], "Forbidden key {$key} must be rejected" );
		mv_assert_same( 400, $res['http_status'], "HTTP 400 for {$key}" );
		mv_assert_same( 'client_price_forbidden', $res['code'], "Code for {$key}" );
	}

	// Also reject nested price key 1 level deep.
	$nested = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal' ],
			'finish'   => 'birch_plywood',
			'meta'     => [ 'custom_price' => 99 ],
		]
	);
	mv_assert_false( $nested['valid'], 'Nested custom_price must be rejected' );
	mv_assert_same( 400, $nested['http_status'], 'HTTP 400 for nested price' );
	mv_assert_same( 'client_price_forbidden', $nested['code'], 'Code for nested price' );
}

function test_deterministic_config_hash(): void {
	$engine = mv_make_engine();
	$res_a  = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
		]
	);
	$res_b  = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'kitchen_compact', 'bed_longitudinal' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( ! empty( $res_a['config_hash'] ), 'Hash non-empty' );
	mv_assert_same( $res_a['config_hash'], $res_b['config_hash'], 'Module order does not change config_hash' );
}

function test_stage2_l2_full_set_with_worktop_and_hpl(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L2',
			'modules'  => [ 'bed_transverse', 'kitchen_full', 'worktop_fold' ],
			'finish'   => 'hpl_graphite',
		]
	);

	mv_assert_true( $res['valid'], 'L2 full set with worktop and HPL should be valid' );
	mv_assert_same( 200, $res['http_status'], 'HTTP status' );
	mv_assert_same( 14450, $res['total_price'], 'L2 full set total price (5400+3600+2900+1150+1400)' );
	mv_assert_same( 157, $res['total_weight_kg'], 'L2 full set total weight (62+45+36+14)' );
}

function test_stage2_l1_collision_bed_longitudinal_and_worktop(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'worktop_fold' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_false( $res['valid'], 'Longitudinal bed and front worktop must collide in L1' );
	mv_assert_same( 422, $res['http_status'], 'HTTP status' );
	mv_assert_same( 'module_collision', $res['code'], 'Error code' );
	mv_assert_same( 250, $res['collisions'][0]['overlap_z_mm'], 'Overlap Z mm (550..800)' );
}

function test_stage2_l1_transverse_bed_kitchen_compact_and_worktop(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_transverse', 'kitchen_compact', 'worktop_fold' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( $res['valid'], 'L1 transverse + compact + worktop should fit without collision' );
	mv_assert_same( 11150, $res['total_price'], 'Total price 4200+3600+2200+1150' );
}

function test_stage2_l1_hpl_graphite_surcharge(): void {
	$engine = mv_make_engine();
	$res    = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'hpl_graphite',
		]
	);

	mv_assert_true( $res['valid'], 'L1 with HPL graphite should be valid' );
	mv_assert_same( 11200, $res['total_price'], 'Total price 9800+1400' );
}

function test_minimum_valid_price_matches_cheapest_valid_configuration(): void {
	$engine = mv_make_engine();
	mv_assert_same( 5350, $engine->get_minimum_valid_price(), 'Minimum valid configuration price (L1 + worktop_fold + birch_plywood)' );
}
