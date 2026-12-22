<?php
/**
 * Fleet pricing tiers, strict integer quantity parsing, and vehicle class helpers for ModuVan B2B quotes.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\B2B;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure domain calculations for B2B fleet estimates and vehicle classes.
 */
final class B2B_Pricing {

	/**
	 * Parse fleet size strictly as a whole integer in [1, 100]; rejects decimals (e.g. 3.9 / 3,9).
	 */
	public static function parse_fleet_size( mixed $raw ): ?int {
		if ( is_int( $raw ) ) {
			return ( $raw >= 1 && $raw <= 100 ) ? $raw : null;
		}
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$trimmed = trim( $raw );
		if ( '' === $trimmed || 1 !== preg_match( '/^\d+$/', $trimmed ) ) {
			return null;
		}
		$val = (int) $trimmed;
		return ( $val >= 1 && $val <= 100 ) ? $val : null;
	}

	/**
	 * Calculate fleet gross/net estimate and tier discount from a 1-unit gross price.
	 *
	 * @return array{
	 *   fleet_size: int,
	 *   discount_pct: int,
	 *   tier_label: string,
	 *   individual_quote: bool,
	 *   has_price: bool,
	 *   unit_gross: int,
	 *   catalog_total_gross: int,
	 *   discount_amount_gross: int,
	 *   estimated_total_gross: int|null,
	 *   estimated_total_net: int|null
	 * }
	 */
	public static function calculate_fleet_estimate( int $unit_gross_pln, int $fleet_size ): array {
		$count = max( 1, min( 100, $fleet_size ) );

		if ( $count >= 10 ) {
			return [
				'fleet_size'            => $count,
				'discount_pct'          => 0,
				'tier_label'            => 'Wycena indywidualna (10+ szt.)',
				'individual_quote'      => true,
				'has_price'             => $unit_gross_pln > 0,
				'unit_gross'            => max( 0, $unit_gross_pln ),
				'catalog_total_gross'   => $unit_gross_pln > 0 ? $unit_gross_pln * $count : 0,
				'discount_amount_gross' => 0,
				'estimated_total_gross' => null,
				'estimated_total_net'   => null,
			];
		}

		if ( $count >= 5 ) {
			$discount_pct = 8;
			$tier_label   = 'Rabat flotowy 8% (5–9 szt.)';
		} elseif ( $count >= 3 ) {
			$discount_pct = 5;
			$tier_label   = 'Rabat flotowy 5% (3–4 szt.)';
		} else {
			$discount_pct = 0;
			$tier_label   = 'Cena katalogowa (1–2 szt.)';
		}

		if ( $unit_gross_pln <= 0 ) {
			return [
				'fleet_size'            => $count,
				'discount_pct'          => $discount_pct,
				'tier_label'            => $tier_label,
				'individual_quote'      => false,
				'has_price'             => false,
				'unit_gross'            => 0,
				'catalog_total_gross'   => 0,
				'discount_amount_gross' => 0,
				'estimated_total_gross' => 0,
				'estimated_total_net'   => 0,
			];
		}

		$catalog_total   = $unit_gross_pln * $count;
		$estimated_gross = (int) round( $catalog_total * ( 100 - $discount_pct ) / 100 );
		$discount_amount = $catalog_total - $estimated_gross;
		$estimated_net   = (int) round( $estimated_gross / 1.23 );

		return [
			'fleet_size'            => $count,
			'discount_pct'          => $discount_pct,
			'tier_label'            => $tier_label,
			'individual_quote'      => false,
			'has_price'             => true,
			'unit_gross'            => $unit_gross_pln,
			'catalog_total_gross'   => $catalog_total,
			'discount_amount_gross' => $discount_amount,
			'estimated_total_gross' => $estimated_gross,
			'estimated_total_net'   => $estimated_net,
		];
	}

	/**
	 * Allowed vehicle class choices when entering /wycena-b2b/ without a 3D configurator link.
	 *
	 * @return array<string, string>
	 */
	public static function allowed_fleet_classes(): array {
		return [
			'L1'    => 'Furgony L1 (np. Transporter, Trafic, Transit Custom)',
			'L2H2'  => 'Furgony L2H2 (np. Ducato, Boxer, Sprinter)',
			'L3H2'  => 'Furgony L3/L4 — zabudowa indywidualna',
			'mixed' => 'Flota mieszana (kilka modeli / rozmiarów)',
		];
	}

	/**
	 * Sanitize incoming fleet class key against allowlist.
	 */
	public static function sanitize_fleet_class( string $raw ): string {
		$trimmed = trim( $raw );
		$allowed = self::allowed_fleet_classes();
		return array_key_exists( $trimmed, $allowed ) ? $trimmed : '';
	}
}
