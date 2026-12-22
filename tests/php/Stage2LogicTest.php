<?php
/**
 * Unit tests for Stage 2 domain classes: Area_Calculator, Nip_Validator, Omnibus_Price, Quote_Pdf.
 */

declare(strict_types=1);

use ModuVanCore\B2B\B2B_Pricing;
use ModuVanCore\B2B\Nip_Validator;
use ModuVanCore\Configurator\Catalog;
use ModuVanCore\Configurator\Configurator_Engine;
use ModuVanCore\Pdf\Quote_Pdf;
use ModuVanCore\Shop\Area_Calculator;
use ModuVanCore\Shop\Omnibus_Price;

function test_area_calculator_exact_and_ceiling_packs(): void {
	mv_assert_true( class_exists( Area_Calculator::class ), 'Area_Calculator class must exist' );

	$r1 = Area_Calculator::calculate_packs( 2.5, 2.5, 195.0 );
	mv_assert_true( $r1['valid'], '2.5 / 2.5 valid' );
	mv_assert_same( 1, $r1['packs'], 'Exact 1 pack' );
	mv_assert_same( 2.5, $r1['covered_m2'], 'Covered 2.5 m2' );
	mv_assert_same( 0.0, $r1['surplus_m2'], 'Zero surplus' );
	mv_assert_same( 195.0, $r1['total_price'], 'Price 195' );

	$r2 = Area_Calculator::calculate_packs( 5.0, 2.5, 195.0 );
	mv_assert_true( $r2['valid'], '5.0 / 2.5 valid' );
	mv_assert_same( 2, $r2['packs'], 'Exact 2 packs (no float rounding bug)' );
	mv_assert_same( 5.0, $r2['covered_m2'], 'Covered 5.0 m2' );

	$r3 = Area_Calculator::calculate_packs( 6.2, 2.5, 195.0 );
	mv_assert_true( $r3['valid'], '6.2 / 2.5 valid' );
	mv_assert_same( 3, $r3['packs'], 'Ceil to 3 packs' );
	mv_assert_same( 7.5, $r3['covered_m2'], 'Covered 7.5 m2' );
	mv_assert_same( 1.3, $r3['surplus_m2'], 'Surplus 1.3 m2' );
	mv_assert_same( 585.0, $r3['total_price'], 'Total price 3 * 195 = 585' );

	$r4 = Area_Calculator::calculate_packs( 0.0, 2.5, 195.0 );
	mv_assert_false( $r4['valid'], 'Zero area rejected' );

	$r5 = Area_Calculator::calculate_packs( -1.5, 2.5, 195.0 );
	mv_assert_false( $r5['valid'], 'Negative area rejected' );

	$r6 = Area_Calculator::calculate_packs( 101.0, 2.5, 195.0, 40 );
	mv_assert_false( $r6['valid'], 'Area exceeding 40-pack stock rejected' );
	mv_assert_same( 'exceeds_stock', $r6['code'], 'Exceeds stock error code' );
	mv_assert_same( 40, $r6['max_packs'], 'Max packs reported' );
	mv_assert_same( 100.0, $r6['max_m2'], 'Max m2 reported as 100.0' );

	$r7 = Area_Calculator::calculate_packs( 100.0, 2.5, 195.0, 40 );
	mv_assert_true( $r7['valid'], 'Exact 40-pack boundary passes' );
	mv_assert_same( 40, $r7['packs'], 'Exact 40 packs' );
}

function test_nip_validator_checksum_and_normalization(): void {
	mv_assert_true( class_exists( Nip_Validator::class ), 'Nip_Validator class must exist' );

	$ok1 = Nip_Validator::normalize_and_validate( '5261040828' );
	mv_assert_true( $ok1['valid'], '5261040828 is valid NIP' );
	mv_assert_same( '5261040828', $ok1['normalized'], 'Normalized NIP 1' );

	$ok2 = Nip_Validator::normalize_and_validate( 'PL 525-234-40-78' );
	mv_assert_true( $ok2['valid'], 'PL 525-234-40-78 is valid NIP' );
	mv_assert_same( '5252344078', $ok2['normalized'], 'Normalized NIP 2' );

	$bad_checksum = Nip_Validator::normalize_and_validate( '5261040829' );
	mv_assert_false( $bad_checksum['valid'], 'Invalid checksum rejected' );

	$short = Nip_Validator::normalize_and_validate( '12345' );
	mv_assert_false( $short['valid'], 'Short NIP rejected' );

	$zeros = Nip_Validator::normalize_and_validate( '0000000000' );
	mv_assert_false( $zeros['valid'], 'All-zeros NIP rejected' );
}

function test_omnibus_lowest_30_day_price(): void {
	mv_assert_true( class_exists( Omnibus_Price::class ), 'Omnibus_Price class must exist' );

	$now     = 1765300000;
	$day     = 86400;
	$history = [
		[ 'price' => 990.0, 'ts' => $now - 45 * $day ], // older than 30 days -> ignored
		[ 'price' => 1390.0, 'ts' => $now - 20 * $day ],
		[ 'price' => 1290.0, 'ts' => $now - 10 * $day ],
		[ 'price' => 1350.0, 'ts' => $now - 2 * $day ],
	];

	$lowest = Omnibus_Price::get_lowest_30_day_price( $history, $now );
	mv_assert_same( 1290.0, $lowest, 'Lowest price within last 30 days' );

	$sale_started = $now - $day;
	$with_sale    = array_merge(
		$history,
		[
			[ 'price' => 1090.0, 'ts' => $sale_started ],
			[ 'price' => 1090.0, 'ts' => $now ],
		]
	);
	$lowest_prior = Omnibus_Price::get_lowest_30_day_price( $with_sale, $sale_started, $sale_started );
	mv_assert_same( 1290.0, $lowest_prior, 'Active sale price at/after discount start must be excluded from prior 30-day lowest price' );
}

function test_quote_pdf_generates_valid_pdf_binary(): void {
	mv_assert_true( class_exists( Quote_Pdf::class ), 'Quote_Pdf class must exist' );

	$engine     = new Configurator_Engine( new Catalog() );
	$evaluation = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
		]
	);

	$pdf = Quote_Pdf::render( $evaluation );
	mv_assert_true( strlen( $pdf ) > 1000, 'PDF byte size > 1000' );
	mv_assert_true( str_starts_with( $pdf, '%PDF-1.4' ), 'PDF starts with %PDF-1.4' );
	mv_assert_contains( 'xref', $pdf, 'PDF contains xref table' );
	mv_assert_contains( '%%EOF', $pdf, 'PDF ends with %%EOF' );
}

function test_stage2_space_metrics_and_collision_breakdown(): void {
	$engine = new Configurator_Engine( new Catalog() );

	$valid = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
		]
	);

	mv_assert_true( $valid['valid'], 'Valid L1 set passes' );
	mv_assert_true( isset( $valid['space_metrics'] ), 'Valid evaluation includes space_metrics' );
	mv_assert_same( 4.08, $valid['space_metrics']['floor_area_m2'], 'L1 floor area m2' );
	mv_assert_same( 2.33, $valid['space_metrics']['occupied_area_m2'], 'L1 default occupied area m2' );
	mv_assert_same( 1.75, $valid['space_metrics']['free_area_m2'], 'L1 default free area m2' );
	mv_assert_same( 57, $valid['space_metrics']['occupied_pct'], 'L1 default occupied pct' );
	mv_assert_same( 200, $valid['space_metrics']['aisle_width_mm'], 'L1 aisle width mm' );

	$collision = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_transverse', 'kitchen_full' ],
			'finish'   => 'hpl_graphite',
		]
	);

	mv_assert_false( $collision['valid'], 'Collision L1 fails validation' );
	mv_assert_same( 422, $collision['http_status'], 'Collision returns 422' );
	mv_assert_same( null, $collision['total_price'], 'Collision keeps total_price null' );
	mv_assert_same( [], $collision['breakdown'], 'Collision keeps breakdown empty' );
	mv_assert_true( isset( $collision['space_metrics'] ), 'Collision includes space_metrics' );
	mv_assert_true( $collision['space_metrics']['occupied_pct'] > 0, 'Collision occupied_pct > 0' );
	mv_assert_same( 129, $collision['estimated_weight_kg'], 'Collision exposes estimated weight kg' );
	mv_assert_same( 4, count( $collision['selected_breakdown'] ), 'Collision exposes dimmed selected_breakdown' );
}

function test_stage2_addons_pricing_weight_and_validation(): void {
	$engine = new Configurator_Engine( new Catalog() );

	$with_addons = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
			'addons'   => [ 'heater_2kw', 'upper_cabinet_left', 'power_pack_12v' ],
		]
	);

	mv_assert_true( $with_addons['valid'], 'L1 with all 3 addons should be valid' );
	// Base 9800 + upper_cabinet_left 1450 + power_pack_12v 3200 + heater_2kw 2600 = 17050 PLN.
	mv_assert_same( 17050, $with_addons['total_price'], 'Addons sum into total_price' );
	// Base 118 + 14 + 18 + 9 = 159 kg.
	mv_assert_same( 159, $with_addons['total_weight_kg'], 'Addons sum into total_weight_kg' );
	// Canonical ordering follows catalog order regardless of input array order.
	mv_assert_same(
		[ 'upper_cabinet_left', 'power_pack_12v', 'heater_2kw' ],
		$with_addons['canonical']['addons'],
		'Canonical addon ordering'
	);
	mv_assert_same( 3, count( $with_addons['snapshot']['addon_labels'] ), 'Snapshot includes 3 addon labels' );

	$invalid_addon = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal' ],
			'finish'   => 'birch_plywood',
			'addons'   => [ 'solar_900w' ],
		]
	);
	mv_assert_false( $invalid_addon['valid'], 'Unknown addon rejected' );
	mv_assert_same( 422, $invalid_addon['http_status'], 'Unknown addon returns 422' );
	mv_assert_same( 'invalid_addon', $invalid_addon['code'], 'Error code invalid_addon' );

	$dup_addon = $engine->evaluate(
		[
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal' ],
			'finish'   => 'birch_plywood',
			'addons'   => [ 'heater_2kw', 'heater_2kw' ],
		]
	);
	mv_assert_false( $dup_addon['valid'], 'Duplicate addon rejected' );
	mv_assert_same( 'duplicate_addon', $dup_addon['code'], 'Error code duplicate_addon' );
}

function test_b2b_fleet_pricing_tiers(): void {
	mv_assert_true( class_exists( B2B_Pricing::class ), 'B2B_Pricing class must exist' );

	// Strict integer fleet parsing rejects decimals like 3.9 / 3,9.
	mv_assert_same( 3, B2B_Pricing::parse_fleet_size( 3 ), 'Int 3 accepted' );
	mv_assert_same( 5, B2B_Pricing::parse_fleet_size( ' 5 ' ), 'Numeric string 5 accepted' );
	mv_assert_same( null, B2B_Pricing::parse_fleet_size( '3.9' ), 'Decimal 3.9 rejected' );
	mv_assert_same( null, B2B_Pricing::parse_fleet_size( '3,9' ), 'Comma decimal 3,9 rejected' );
	mv_assert_same( null, B2B_Pricing::parse_fleet_size( '0' ), 'Zero rejected' );
	mv_assert_same( null, B2B_Pricing::parse_fleet_size( '101' ), 'Over 100 rejected' );
	mv_assert_same( null, B2B_Pricing::parse_fleet_size( 'abc' ), 'Text rejected' );

	// Tier 1-2: 0% discount.
	$t2 = B2B_Pricing::calculate_fleet_estimate( 10000, 2 );
	mv_assert_true( $t2['has_price'], 'Has price for positive unit gross' );
	mv_assert_same( 0, $t2['discount_pct'], '2 units -> 0% discount' );
	mv_assert_same( 20000, $t2['estimated_total_gross'], '2 * 10000 = 20000' );
	mv_assert_same( 0, $t2['discount_amount_gross'], '2 units savings = 0' );
	mv_assert_false( $t2['individual_quote'], '2 units not individual quote' );

	// Tier 3-4: 5% discount.
	$t3 = B2B_Pricing::calculate_fleet_estimate( 10000, 3 );
	mv_assert_same( 5, $t3['discount_pct'], '3 units -> 5% discount' );
	mv_assert_same( 28500, $t3['estimated_total_gross'], '3 * 10000 * 0.95 = 28500' );
	mv_assert_same( 1500, $t3['discount_amount_gross'], '3 units savings = 1500' );
	mv_assert_same( (int) round( 28500 / 1.23 ), $t3['estimated_total_net'], '3 units VAT 23% net estimate' );

	// Tier 5-9: 8% discount.
	$t5 = B2B_Pricing::calculate_fleet_estimate( 10000, 5 );
	mv_assert_same( 8, $t5['discount_pct'], '5 units -> 8% discount' );
	mv_assert_same( 46000, $t5['estimated_total_gross'], '5 * 10000 * 0.92 = 46000' );
	mv_assert_same( 4000, $t5['discount_amount_gross'], '5 units savings = 4000' );
	mv_assert_false( $t5['individual_quote'], '5 units not individual quote' );

	// Tier 10+: individual quote -> Do uzgodnienia (null estimated totals, catalog ref retained).
	$t10 = B2B_Pricing::calculate_fleet_estimate( 10000, 10 );
	mv_assert_same( 0, $t10['discount_pct'], '10 units sets 0 fixed discount pct' );
	mv_assert_true( $t10['individual_quote'], '10 units sets individual_quote' );
	mv_assert_same( null, $t10['estimated_total_gross'], '10 units gross is null (Do uzgodnienia)' );
	mv_assert_same( null, $t10['estimated_total_net'], '10 units net is null (Do uzgodnienia)' );
	mv_assert_same( 100000, $t10['catalog_total_gross'], '10 units keeps catalog reference total' );

	// Zero unit price (no 3D prefill).
	$no_price = B2B_Pricing::calculate_fleet_estimate( 0, 5 );
	mv_assert_false( $no_price['has_price'], 'Zero unit price -> has_price=false' );
	mv_assert_same( 8, $no_price['discount_pct'], 'Still qualifies for 8% tier' );
	mv_assert_same( 0, $no_price['estimated_total_gross'], 'Zero totals when no price' );

	// Vehicle class allowlist.
	mv_assert_same( 'L2H2', B2B_Pricing::sanitize_fleet_class( 'L2H2' ), 'L2H2 class allowed' );
	mv_assert_same( 'mixed', B2B_Pricing::sanitize_fleet_class( 'mixed' ), 'mixed class allowed' );
	mv_assert_same( '', B2B_Pricing::sanitize_fleet_class( 'invalid_class' ), 'Unknown class rejected' );
}

function test_order_received_ux_helpers(): void {
	mv_assert_true( class_exists( \ModuVanCore\Shop\Order_Received_Ux::class ), 'Order_Received_Ux class must exist' );
	mv_assert_true( \ModuVanCore\Shop\Order_Received_Ux::verify_order_key( 'wc_order_abc123', 'wc_order_abc123' ), 'Matching order key accepted' );
	mv_assert_false( \ModuVanCore\Shop\Order_Received_Ux::verify_order_key( 'wc_order_abc123', 'wc_order_wrong' ), 'Mismatched order key rejected' );
	mv_assert_false( \ModuVanCore\Shop\Order_Received_Ux::verify_order_key( '', '' ), 'Empty order keys rejected' );
	mv_assert_false( \ModuVanCore\Shop\Order_Received_Ux::should_reload_for_status( 'pending', false ), 'Pending unpaid should keep polling' );
	mv_assert_true( \ModuVanCore\Shop\Order_Received_Ux::should_reload_for_status( 'processing', true ), 'Processing paid should reload' );
	mv_assert_true( \ModuVanCore\Shop\Order_Received_Ux::should_reload_for_status( 'failed', false ), 'Failed should reload' );
	mv_assert_true( \ModuVanCore\Shop\Order_Received_Ux::should_reload_for_status( 'pending', true ), 'Marked paid should reload' );

	// Intent validation against order amount, currency, and metadata.order_id.
	$ok_match = \ModuVanCore\Shop\Order_Received_Ux::validate_intent_match( 10000, 'pln', 155, 100.00, 'PLN', 155 );
	mv_assert_true( $ok_match['ok'], 'Matching amount, currency, and order_id accepted' );

	$ok_no_meta = \ModuVanCore\Shop\Order_Received_Ux::validate_intent_match( 69000, 'PLN', null, 690.00, 'PLN', 200 );
	mv_assert_true( $ok_no_meta['ok'], 'Matching amount and currency with absent metadata.order_id accepted' );

	$bad_amt = \ModuVanCore\Shop\Order_Received_Ux::validate_intent_match( 10000, 'pln', 155, 690.00, 'PLN', 155 );
	mv_assert_false( $bad_amt['ok'], 'Mismatched amount rejected' );

	$bad_cur = \ModuVanCore\Shop\Order_Received_Ux::validate_intent_match( 10000, 'eur', 155, 100.00, 'PLN', 155 );
	mv_assert_false( $bad_cur['ok'], 'Mismatched currency rejected' );

	$bad_oid = \ModuVanCore\Shop\Order_Received_Ux::validate_intent_match( 10000, 'pln', 999, 100.00, 'PLN', 155 );
	mv_assert_false( $bad_oid['ok'], 'Mismatched metadata.order_id rejected' );
}
