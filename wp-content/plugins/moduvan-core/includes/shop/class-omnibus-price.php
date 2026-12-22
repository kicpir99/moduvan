<?php
/**
 * EU Omnibus 30-day lowest prior price tracker and display helper.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Shop;

use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracks 30-day lowest price before discount and renders Omnibus disclosure.
 */
final class Omnibus_Price {

	public const META_HISTORY         = '_moduvan_price_history';
	public const META_SALE_STARTED_AT = '_moduvan_sale_started_at';

	public function register(): void {
		add_action( 'woocommerce_update_product', [ $this, 'on_product_save' ] );
		add_action( 'woocommerce_save_product_variation', [ $this, 'on_product_save' ] );
		add_filter( 'woocommerce_get_price_html', [ $this, 'append_omnibus_notice' ], 20, 2 );
		add_filter( 'woocommerce_available_variation', [ $this, 'enrich_variation_omnibus' ], 20, 3 );
	}

	/**
	 * Compute lowest recorded price within the trailing 30-day window.
	 * When $before_ts is supplied, only records strictly BEFORE the discount start are considered.
	 *
	 * @param array<int, array{price:float|int|string, ts:int}> $history Price entries.
	 */
	public static function get_lowest_30_day_price( array $history, ?int $now_ts = null, ?int $before_ts = null ): ?float {
		$anchor = $before_ts ?? ( $now_ts ?? time() );
		$cutoff = $anchor - ( 30 * 86400 );
		$lowest = null;

		foreach ( $history as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['price'], $entry['ts'] ) ) {
				continue;
			}
			$ts    = (int) $entry['ts'];
			$price = (float) $entry['price'];
			if ( $ts < $cutoff || $price <= 0.0 ) {
				continue;
			}
			if ( null !== $before_ts && $ts >= $before_ts ) {
				continue;
			}
			if ( null === $before_ts && $ts > $anchor ) {
				continue;
			}
			if ( null === $lowest || $price < $lowest ) {
				$lowest = $price;
			}
		}

		return null === $lowest ? null : round( $lowest, 2 );
	}

	/**
	 * Append a historical price point and prune records older than 90 days.
	 */
	public static function record_price_entry( int $product_id, float $price, ?int $ts = null ): void {
		if ( $product_id <= 0 || $price <= 0.0 ) {
			return;
		}

		$now     = $ts ?? time();
		$history = get_post_meta( $product_id, self::META_HISTORY, true );
		$history = is_array( $history ) ? $history : [];

		$cutoff_prune = $now - ( 90 * 86400 );
		$filtered     = [];
		foreach ( $history as $entry ) {
			if ( is_array( $entry ) && isset( $entry['ts'], $entry['price'] ) && (int) $entry['ts'] >= $cutoff_prune ) {
				$filtered[] = [
					'price' => (float) $entry['price'],
					'ts'    => (int) $entry['ts'],
				];
			}
		}

		$filtered[] = [
			'price' => round( $price, 2 ),
			'ts'    => $now,
		];

		update_post_meta( $product_id, self::META_HISTORY, $filtered );
	}

	public function on_product_save( int $product_id ): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		if ( $product->is_on_sale() ) {
			$sale_started = (int) get_post_meta( $product_id, self::META_SALE_STARTED_AT, true );
			if ( $sale_started <= 0 ) {
				$sale_started = time();
				update_post_meta( $product_id, self::META_SALE_STARTED_AT, $sale_started );
			}

			$history   = get_post_meta( $product_id, self::META_HISTORY, true );
			$history   = is_array( $history ) ? $history : [];
			$has_prior = null !== self::get_lowest_30_day_price( $history, $sale_started, $sale_started );
			$regular   = (float) $product->get_regular_price();
			if ( ! $has_prior && $regular > 0.0 ) {
				self::record_price_entry( $product_id, $regular, $sale_started - 1 );
			}
			return;
		}

		delete_post_meta( $product_id, self::META_SALE_STARTED_AT );
		$active_price = (float) $product->get_price();
		if ( $active_price > 0.0 ) {
			self::record_price_entry( $product_id, $active_price );
		}
	}

	public function append_omnibus_notice( string $price_html, $product ): string {
		if ( ! $product instanceof WC_Product || ! $product->is_on_sale() ) {
			return $price_html;
		}

		if ( str_contains( $price_html, 'mv-omnibus-notice' ) ) {
			return $price_html;
		}

		$lowest = $this->resolve_display_lowest_price( $product );
		if ( null === $lowest ) {
			return $price_html;
		}

		$formatted = function_exists( 'wc_price' )
			? wc_price( $lowest )
			: number_format( $lowest, 2, ',', ' ' ) . ' zł';

		return $price_html . '<span class="mv-omnibus-notice">Najniższa cena z 30 dni przed obniżką: ' . $formatted . '</span>';
	}

	/**
	 * @param array<string, mixed> $variation_data Variation JSON payload.
	 * @return array<string, mixed>
	 */
	public function enrich_variation_omnibus( array $variation_data, $product, $variation ): array {
		if ( ! $variation instanceof WC_Product || ! $variation->is_on_sale() ) {
			return $variation_data;
		}

		$lowest = $this->resolve_display_lowest_price( $variation );
		if ( null === $lowest ) {
			return $variation_data;
		}

		$variation_data['omnibus_lowest_30'] = $lowest;

		$existing_html = (string) ( $variation_data['price_html'] ?? '' );
		if ( str_contains( $existing_html, 'mv-omnibus-notice' ) ) {
			return $variation_data;
		}

		$formatted = function_exists( 'wc_price' )
			? wc_price( $lowest )
			: number_format( $lowest, 2, ',', ' ' ) . ' zł';

		$notice                       = '<span class="mv-omnibus-notice">Najniższa cena z 30 dni przed obniżką: ' . $formatted . '</span>';
		$variation_data['price_html'] = $existing_html . $notice;

		return $variation_data;
	}

	private function resolve_display_lowest_price( WC_Product $product ): ?float {
		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
			$candidates = [];
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child instanceof WC_Product && $child->is_on_sale() ) {
					$val = $this->lowest_for_single_id( $child );
					if ( null !== $val ) {
						$candidates[] = $val;
					}
				}
			}
			return [] !== $candidates ? min( $candidates ) : null;
		}

		return $this->lowest_for_single_id( $product );
	}

	private function lowest_for_single_id( WC_Product $product ): ?float {
		$history      = get_post_meta( $product->get_id(), self::META_HISTORY, true );
		$sale_started = (int) get_post_meta( $product->get_id(), self::META_SALE_STARTED_AT, true );

		$lowest = is_array( $history )
			? ( $sale_started > 0
				? self::get_lowest_30_day_price( $history, $sale_started, $sale_started )
				: self::get_lowest_30_day_price( $history ) )
			: null;

		$regular = (float) $product->get_regular_price();
		$sale    = (float) $product->get_sale_price();

		if ( null !== $lowest ) {
			if ( ! $product->is_on_sale() || $sale_started > 0 || $lowest > $sale ) {
				return $lowest;
			}
		}

		return $regular > 0.0 ? $regular : null;
	}
}
