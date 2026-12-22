<?php
/**
 * WooCommerce cart, pricing enforcement, and order line-item metadata integration.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Configurator;

use RuntimeException;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connects server-validated configurations to WooCommerce cart and orders.
 */
final class WooCommerce_Integration {

	public const CONFIG_PRODUCT_SKU = 'MV-CONFIG-SET';

	private Configurator_Engine $engine;

	private bool $allow_internal_config_add = false;

	public function __construct( ?Configurator_Engine $engine = null ) {
		$this->engine = $engine ?? new Configurator_Engine();
	}

	public function register(): void {
		add_action( 'woocommerce_before_calculate_totals', [ $this, 'recalculate_cart_prices' ], 20 );
		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'validate_direct_add_to_cart' ], 10, 3 );
		add_filter( 'woocommerce_get_item_data', [ $this, 'display_cart_item_data' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'save_order_line_item_meta' ], 10, 4 );
	}

	/**
	 * Ensure WooCommerce cart and session are initialized (needed in REST API context).
	 */
	public function ensure_cart_loaded(): void {
		if ( ! function_exists( 'WC' ) ) {
			throw new RuntimeException( 'WooCommerce nie jest aktywny.' );
		}

		if ( ! did_action( 'woocommerce_load_cart_from_session' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}

		if ( null === WC()->session && class_exists( 'WC_Session_Handler' ) ) {
			WC()->initialize_session();
		}

		if ( null === WC()->cart ) {
			WC()->initialize_cart();
		}

		// Hydrate existing cookie-backed cart items BEFORE REST mutations, otherwise
		// later calculate_totals() -> get_cart_from_session() overwrites newly added items.
		if ( WC()->cart && ! did_action( 'woocommerce_load_cart_from_session' ) ) {
			WC()->cart->get_cart();
		}
	}

	/**
	 * Add an already-evaluated configuration to the WooCommerce cart (or replace an edited item) and persist session.
	 *
	 * @param array<string, mixed> $evaluation            Result from Configurator_Engine::evaluate().
	 * @param string               $replace_cart_item_key Existing cart item key to replace when editing from /koszyk/.
	 * @return array<string, mixed>
	 */
	public function add_validated_configuration_to_cart( array $evaluation, string $replace_cart_item_key = '' ): array {
		if ( empty( $evaluation['valid'] ) || empty( $evaluation['canonical'] ) ) {
			throw new RuntimeException( 'Nie można dodać niepoprawnej konfiguracji do koszyka.' );
		}

		$this->ensure_cart_loaded();

		$product_id = function_exists( 'wc_get_product_id_by_sku' )
			? (int) wc_get_product_id_by_sku( self::CONFIG_PRODUCT_SKU )
			: 0;

		if ( $product_id <= 0 ) {
			throw new RuntimeException( 'Produkt bazowy konfiguratora (MV-CONFIG-SET) nie istnieje.' );
		}

		if ( WC()->session && method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
			WC()->session->set_customer_session_cookie( true );
		}

		$replace_key   = trim( $replace_cart_item_key );
		$cart_contents = WC()->cart->get_cart();
		$existing_item = ( '' !== $replace_key && isset( $cart_contents[ $replace_key ] ) && is_array( $cart_contents[ $replace_key ] ) )
			? $cart_contents[ $replace_key ]
			: null;
		$can_replace   = is_array( $existing_item )
			&& (int) ( $existing_item['product_id'] ?? 0 ) === $product_id
			&& isset( $existing_item['moduvan_config'] );

		$replaced      = false;
		$target_qty    = 1;
		$cart_item_key = '';

		if ( $can_replace ) {
			$target_qty = max( 1, (int) ( $existing_item['quantity'] ?? 1 ) );
			if ( (string) ( $existing_item['moduvan_config_hash'] ?? '' ) === (string) $evaluation['config_hash'] ) {
				WC()->cart->cart_contents[ $replace_key ]['moduvan_config']   = $evaluation['canonical'];
				WC()->cart->cart_contents[ $replace_key ]['moduvan_snapshot'] = $evaluation['snapshot'];
				$cart_item_key                                                = $replace_key;
				$replaced                                                     = true;
			}
		}

		if ( '' === $cart_item_key ) {
			$cart_item_data = [
				'moduvan_config'      => $evaluation['canonical'],
				'moduvan_config_hash' => $evaluation['config_hash'],
				'moduvan_snapshot'    => $evaluation['snapshot'],
			];

			$this->allow_internal_config_add = true;
			try {
				$added_key = WC()->cart->add_to_cart( $product_id, $target_qty, 0, [], $cart_item_data );
			} finally {
				$this->allow_internal_config_add = false;
			}
			if ( ! $added_key ) {
				throw new RuntimeException( 'Nie udało się dodać konfiguracji do koszyka WooCommerce.' );
			}

			$cart_item_key = (string) $added_key;
			if ( $can_replace && $cart_item_key !== $replace_key ) {
				WC()->cart->remove_cart_item( $replace_key );
				$replaced = true;
			}
		}

		WC()->cart->calculate_totals();
		WC()->cart->set_session();

		if ( WC()->session && method_exists( WC()->session, 'save_data' ) ) {
			WC()->session->save_data();
		}

		return [
			'cart_item_key' => $cart_item_key,
			'cart_count'    => (int) WC()->cart->get_cart_contents_count(),
			'replaced'      => $replaced,
		];
	}

	/**
	 * Recompute item price from server catalog on every cart/checkout calculation.
	 */
	public function recalculate_cart_prices( WC_Cart $cart ): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( ! isset( $cart_item['moduvan_config'] ) || ! is_array( $cart_item['moduvan_config'] ) ) {
				continue;
			}

			$evaluation = $this->engine->evaluate( $cart_item['moduvan_config'] );
			if ( empty( $evaluation['valid'] ) ) {
				$cart->remove_cart_item( $cart_item_key );
				continue;
			}

			if ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) && method_exists( $cart_item['data'], 'set_price' ) ) {
				$cart_item['data']->set_price( (float) $evaluation['total_price'] );
			}
		}
	}

	/**
	 * Block direct form submissions that attempt to inject client-side prices.
	 */
	public function validate_direct_add_to_cart( bool $passed, int $product_id, int $quantity ): bool {
		if ( ! $passed ) {
			return false;
		}

		$forbidden = array_merge(
			Configurator_Engine::FORBIDDEN_PRICE_KEYS,
			[ 'moduvan_price', 'moduvan_total', 'moduvan_custom_price' ]
		);

		foreach ( $forbidden as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_REQUEST[ $key ] ) ) {
				wc_add_notice( 'Cena zestawu jest wyliczana wyłącznie po stronie serwera.', 'error' );
				return false;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['moduvan_config'] ) && is_array( $_REQUEST['moduvan_config'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$evaluation = $this->engine->evaluate( wp_unslash( $_REQUEST['moduvan_config'] ) );
			if ( empty( $evaluation['valid'] ) ) {
				wc_add_notice( (string) $evaluation['message'], 'error' );
				return false;
			}
			return true;
		}

		if ( ! $this->allow_internal_config_add && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$config_product_id = (int) wc_get_product_id_by_sku( self::CONFIG_PRODUCT_SKU );
			if ( $config_product_id > 0 && $product_id === $config_product_id ) {
				wc_add_notice( 'Zestaw zabudowy wymaga doboru modułów i wykończenia w Konfiguratorze 3D.', 'error' );
				return false;
			}
		}

		return true;
	}

	/**
	 * Render selected configuration parameters in cart and checkout summary.
	 *
	 * @param array<int, array<string, string>> $item_data Existing display rows.
	 * @param array<string, mixed>              $cart_item Cart item array.
	 * @return array<int, array<string, string>>
	 */
	public function display_cart_item_data( array $item_data, array $cart_item ): array {
		if ( ! isset( $cart_item['moduvan_config'] ) || ! is_array( $cart_item['moduvan_config'] ) ) {
			return $item_data;
		}

		$snapshot = $cart_item['moduvan_snapshot'] ?? null;
		if ( ! is_array( $snapshot ) ) {
			$eval     = $this->engine->evaluate( $cart_item['moduvan_config'] );
			$snapshot = $eval['snapshot'] ?? null;
		}

		if ( ! is_array( $snapshot ) ) {
			return $item_data;
		}

		$item_data[] = [
			'key'   => 'Rozmiar vana',
			'value' => (string) ( $snapshot['van_label'] ?? '' ),
		];
		$item_data[] = [
			'key'   => 'Moduły',
			'value' => implode( ', ', (array) ( $snapshot['module_labels'] ?? [] ) ),
		];
		$item_data[] = [
			'key'   => 'Wykończenie',
			'value' => (string) ( $snapshot['finish_label'] ?? '' ),
		];
		if ( ! empty( $snapshot['addon_labels'] ) && is_array( $snapshot['addon_labels'] ) ) {
			$item_data[] = [
				'key'   => 'Dodatki i instalacje',
				'value' => implode( ', ', $snapshot['addon_labels'] ),
			];
		}
		$item_data[] = [
			'key'   => 'Masa zabudowy',
			'value' => (string) ( $snapshot['total_weight_kg'] ?? 0 ) . ' kg',
		];

		return $item_data;
	}

	/**
	 * Persist human-readable metadata and immutable purchase-time snapshot on order items.
	 *
	 * @param WC_Order_Item_Product $item          Order line item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array<string, mixed>  $values        Cart item data.
	 * @param WC_Order              $order         Order instance.
	 */
	public function save_order_line_item_meta(
		WC_Order_Item_Product $item,
		string $cart_item_key,
		array $values,
		WC_Order $order
	): void {
		if ( ! isset( $values['moduvan_config'] ) || ! is_array( $values['moduvan_config'] ) ) {
			return;
		}

		$evaluation = $this->engine->evaluate( $values['moduvan_config'] );
		$snapshot   = ! empty( $evaluation['valid'] ) && is_array( $evaluation['snapshot'] ?? null )
			? $evaluation['snapshot']
			: ( is_array( $values['moduvan_snapshot'] ?? null ) ? $values['moduvan_snapshot'] : null );

		if ( ! is_array( $snapshot ) ) {
			return;
		}

		$formatted_price = number_format( (float) $snapshot['total_price'], 2, ',', ' ' ) . ' zł';

		$item->add_meta_data( 'Rozmiar vana', (string) $snapshot['van_label'], true );
		$item->add_meta_data( 'Moduły', implode( ', ', (array) $snapshot['module_labels'] ), true );
		$item->add_meta_data( 'Wykończenie', (string) $snapshot['finish_label'], true );
		if ( ! empty( $snapshot['addon_labels'] ) && is_array( $snapshot['addon_labels'] ) ) {
			$item->add_meta_data( 'Dodatki i instalacje', implode( ', ', $snapshot['addon_labels'] ), true );
		}
		$item->add_meta_data( 'Masa zabudowy', (string) $snapshot['total_weight_kg'] . ' kg', true );
		$item->add_meta_data( 'Cena z konfiguratora', $formatted_price, true );

		$immutable_snapshot                 = $snapshot;
		$immutable_snapshot['purchased_at'] = gmdate( 'c' );
		$item->add_meta_data(
			'_moduvan_config_snapshot',
			(string) wp_json_encode( $immutable_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			true
		);
	}
}
