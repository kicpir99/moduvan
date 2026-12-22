<?php
/**
 * Mixed-cart shipping class enforcement and virtual workshop voucher generation.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Shop;

use WC_Order;
use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters shipping rates by cart shipping classes (paleta vs paczka) and issues voucher codes.
 */
final class Mixed_Cart_Shipping {

	public const CLASS_PALLET   = 'paleta';
	public const CLASS_PARCEL   = 'paczka';
	public const VOUCHER_SKU    = 'MV-VOUCHER-WORKSHOP';
	public const OPT_PARCEL_ID  = 'moduvan_shipping_parcel_instance_id';
	public const OPT_PALLET_ID  = 'moduvan_shipping_pallet_instance_id';

	public function register(): void {
		add_filter( 'woocommerce_package_rates', [ $this, 'filter_package_rates' ], 20, 2 );
		add_action( 'woocommerce_before_cart', [ $this, 'render_mixed_cart_notice' ], 5 );
		add_action( 'woocommerce_before_checkout_form', [ $this, 'render_mixed_cart_notice' ], 5 );
		add_action( 'woocommerce_payment_complete', [ $this, 'issue_voucher_codes' ], 5 );
		add_action( 'woocommerce_order_status_processing', [ $this, 'issue_voucher_codes' ], 5, 2 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'issue_voucher_codes' ], 5, 2 );
		add_action( 'woocommerce_email_order_meta', [ $this, 'render_voucher_email_box' ], 15, 4 );
	}

	/**
	 * Enforce pallet shipping when any pallet item is present; parcel shipping otherwise.
	 *
	 * @param array<string, \WC_Shipping_Rate> $rates   Available package rates.
	 * @param array<string, mixed>             $package Shipping package.
	 * @return array<string, \WC_Shipping_Rate>
	 */
	public function filter_package_rates( array $rates, array $package ): array {
		$contents = $package['contents'] ?? [];
		if ( ! is_array( $contents ) || [] === $contents ) {
			return $rates;
		}

		$has_pallet = false;
		$has_parcel = false;

		foreach ( $contents as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof WC_Product || ! $product->needs_shipping() ) {
				continue;
			}
			$class_slug = $product->get_shipping_class();
			if ( self::CLASS_PALLET === $class_slug ) {
				$has_pallet = true;
			} else {
				$has_parcel = true;
			}
		}

		$parcel_instance_id = (int) get_option( self::OPT_PARCEL_ID, 0 );
		$pallet_instance_id = (int) get_option( self::OPT_PALLET_ID, 0 );

		foreach ( $rates as $rate_id => $rate ) {
			if ( 'local_pickup' === $rate->get_method_id() ) {
				continue;
			}

			$instance_id = (int) $rate->get_instance_id();
			$is_parcel   = ( $parcel_instance_id > 0 && $instance_id === $parcel_instance_id )
				|| str_contains( strtolower( $rate->get_label() ), 'kurier' );
			$is_pallet   = ( $pallet_instance_id > 0 && $instance_id === $pallet_instance_id )
				|| str_contains( strtolower( $rate->get_label() ), 'palet' );

			if ( $has_pallet && $is_parcel ) {
				unset( $rates[ $rate_id ] );
			} elseif ( ! $has_pallet && $has_parcel && $is_pallet ) {
				unset( $rates[ $rate_id ] );
			}
		}

		// Keep delivery rates (flat_rate) ahead of local_pickup so delivery is the default choice.
		$delivery = [];
		$pickup   = [];
		foreach ( $rates as $rate_id => $rate ) {
			if ( 'local_pickup' === $rate->get_method_id() ) {
				$pickup[ $rate_id ] = $rate;
			} else {
				$delivery[ $rate_id ] = $rate;
			}
		}

		return $delivery + $pickup;
	}

	public function render_mixed_cart_notice(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$has_pallet = false;
		$has_parcel = false;

		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof WC_Product || ! $product->needs_shipping() ) {
				continue;
			}
			if ( self::CLASS_PALLET === $product->get_shipping_class() ) {
				$has_pallet = true;
			} else {
				$has_parcel = true;
			}
		}

		if ( $has_pallet && $has_parcel ) {
			echo '<div class="mv-mixed-cart-note" role="status">'
				. 'Koszyk mieszany: akcesoria wysyłamy razem na jednej palecie z zabudową, dlatego dostępna jest dostawa paletowa lub odbiór osobisty w pracowni.'
				. '</div>';
		}
	}

	public function issue_voucher_codes( int $order_id, $passed_order = null ): void {
		$order = $passed_order instanceof WC_Order ? $passed_order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( ! $order->is_paid() && ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
			return;
		}

		$issued = [];
		foreach ( $order->get_items() as $item ) {
			$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			if ( ! $product instanceof WC_Product || self::VOUCHER_SKU !== $product->get_sku() ) {
				continue;
			}

			$existing = (string) $item->get_meta( 'Kod vouchera', true );
			if ( '' !== $existing ) {
				$issued[] = $existing;
				continue;
			}

			$qty   = max( 1, (int) $item->get_quantity() );
			$codes = [];
			for ( $i = 0; $i < $qty; ++$i ) {
				$codes[] = 'MV-VCH-' . strtoupper( substr( wp_generate_password( 12, false, false ), 0, 8 ) );
			}
			$joined = implode( ', ', $codes );
			$item->add_meta_data( 'Kod vouchera', $joined, true );
			$item->save();
			$issued[] = $joined;
		}

		if ( [] !== $issued ) {
			$order->update_meta_data( '_moduvan_voucher_codes', implode( ', ', $issued ) );
			$order->save();
		}
	}

	/**
	 * Output voucher redemption instructions and generated codes inside WooCommerce emails.
	 */
	public function render_voucher_email_box( WC_Order $order, bool $sent_to_admin, bool $plain_text, $email ): void {
		if ( ! $order->is_paid() && ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
			return;
		}
		$codes = (string) $order->get_meta( '_moduvan_voucher_codes', true );
		if ( '' === $codes ) {
			return;
		}

		$workshops_url = home_url( '/warsztaty/' );
		if ( $plain_text ) {
			echo "\n" . 'Twój kod vouchera na warsztaty ModuVan: ' . $codes . "\n";
			echo 'Zrealizuj voucher przy zapisie na: ' . $workshops_url . "\n\n";
			return;
		}

		echo '<div style="margin:18px 0;padding:14px 16px;border:1px solid #A64A20;border-radius:6px;background:#FAF8F4;color:#141917;">';
		echo '<strong style="display:block;margin-bottom:6px;font-size:15px;">Twój kod vouchera na warsztaty ModuVan</strong>';
		echo '<p style="margin:0 0 8px;font-family:monospace;font-size:16px;font-weight:700;color:#A64A20;">' . esc_html( $codes ) . '</p>';
		echo '<p style="margin:0;font-size:13px;">Wpisz kod podczas zapisu na wybraną edycję na stronie <a href="' . esc_url( $workshops_url ) . '">' . esc_html( $workshops_url ) . '</a>.</p>';
		echo '</div>';
	}
}
