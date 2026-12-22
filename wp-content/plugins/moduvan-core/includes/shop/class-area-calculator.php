<?php
/**
 * Square-meter (m2) to full-pack calculator and WooCommerce product integration.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Shop;

use WC_Order;
use WC_Order_Item_Product;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calculates required whole packs from requested surface area in m2.
 */
final class Area_Calculator {

	public const META_PACK_AREA_M2 = '_moduvan_pack_area_m2';

	public function register(): void {
		add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'render_product_calculator' ] );
		add_filter( 'woocommerce_add_to_cart_quantity', [ $this, 'enforce_pack_quantity_on_add' ], 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'validate_requested_area' ], 10, 3 );
		add_filter( 'woocommerce_add_cart_item_data', [ $this, 'attach_area_cart_item_data' ], 10, 3 );
		add_filter( 'woocommerce_update_cart_validation', [ $this, 'validate_cart_area_update' ], 10, 4 );
		add_action( 'woocommerce_after_cart_item_quantity_update', [ $this, 'sync_area_meta_on_quantity_update' ], 10, 4 );
		add_filter( 'woocommerce_update_cart_action_cart_updated', [ $this, 'sync_area_meta_on_cart_update' ], 20 );
		add_filter( 'woocommerce_cart_item_quantity', [ $this, 'append_cart_area_editor' ], 15, 3 );
		add_filter( 'woocommerce_get_item_data', [ $this, 'display_area_cart_item_data' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'save_area_order_item_meta' ], 10, 4 );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
	}

	/**
	 * Pure calculation of full packs required to cover a requested area in m2.
	 *
	 * @return array<string, mixed>
	 */
	public static function calculate_packs( float $area_m2, float $pack_area_m2, float $pack_price = 0.0, ?int $max_packs = null ): array {
		if ( ! is_finite( $area_m2 ) || $area_m2 <= 0.0 ) {
			return [
				'valid'   => false,
				'code'    => 'invalid_area',
				'message' => 'Podaj dodatnią powierzchnię w m².',
			];
		}

		if ( ! is_finite( $pack_area_m2 ) || $pack_area_m2 <= 0.0 ) {
			return [
				'valid'   => false,
				'code'    => 'invalid_pack_area',
				'message' => 'Nieprawidłowa wydajność paczki.',
			];
		}

		// Subtract 1e-9 to avoid floating-point overshoot on exact multiples (e.g. 5.0 / 2.5).
		$raw_ratio = ( $area_m2 / $pack_area_m2 ) - 1e-9;
		$packs     = max( 1, (int) ceil( $raw_ratio ) );

		if ( null !== $max_packs && $max_packs >= 0 && $packs > $max_packs ) {
			$max_m2 = round( $max_packs * $pack_area_m2, 1 );
			return [
				'valid'        => false,
				'code'         => 'exceeds_stock',
				'max_packs'    => $max_packs,
				'max_m2'       => $max_m2,
				'needed_packs' => $packs,
				'message'      => sprintf(
					'Dostępny zapas to %d paczek (maks. %s m²). Zachowano poprzednią ilość.',
					$max_packs,
					number_format( $max_m2, 1, ',', ' ' )
				),
			];
		}

		$covered_m2  = round( $packs * $pack_area_m2, 2 );
		$surplus_m2  = round( max( 0.0, $covered_m2 - $area_m2 ), 2 );
		$total_price = round( $packs * max( 0.0, $pack_price ), 2 );

		return [
			'valid'        => true,
			'requested_m2' => round( $area_m2, 2 ),
			'pack_area_m2' => round( $pack_area_m2, 2 ),
			'packs'        => $packs,
			'covered_m2'   => $covered_m2,
			'surplus_m2'   => $surplus_m2,
			'pack_price'   => round( $pack_price, 2 ),
			'total_price'  => $total_price,
		];
	}

	private function get_max_packs_for_product( $product ): ?int {
		if ( ! is_object( $product ) || ! method_exists( $product, 'managing_stock' ) || ! method_exists( $product, 'backorders_allowed' ) || ! method_exists( $product, 'get_stock_quantity' ) ) {
			return null;
		}
		if ( ! $product->managing_stock() || $product->backorders_allowed() ) {
			return null;
		}
		return max( 0, (int) $product->get_stock_quantity() );
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/shop/calculate-packs',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_calculate_packs_rest' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_calculate_packs_rest( WP_REST_Request $request ): WP_REST_Response {
		$params     = $request->get_json_params();
		$params     = is_array( $params ) && [] !== $params ? $params : $request->get_params();
		$area_m2    = isset( $params['area_m2'] ) ? (float) $params['area_m2'] : 0.0;
		$product_id = isset( $params['product_id'] ) ? (int) $params['product_id'] : 0;

		if ( $product_id <= 0 && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$product_id = (int) wc_get_product_id_by_sku( 'MV-INSUL-MAT' );
		}

		$pack_area_m2 = 2.5;
		$pack_price   = 195.0;
		$max_packs    = null;
		if ( $product_id > 0 && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$meta_area = (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true );
				if ( $meta_area > 0 ) {
					$pack_area_m2 = $meta_area;
				}
				$pack_price = (float) $product->get_price();
				$max_packs  = $this->get_max_packs_for_product( $product );
			}
		}

		$result = self::calculate_packs( $area_m2, $pack_area_m2, $pack_price, $max_packs );
		return new WP_REST_Response( $result, $result['valid'] ? 200 : 422 );
	}

	public function render_product_calculator(): void {
		global $product;
		if ( ! $product || ! is_object( $product ) ) {
			return;
		}

		$pack_area = (float) get_post_meta( $product->get_id(), self::META_PACK_AREA_M2, true );
		if ( $pack_area <= 0 ) {
			return;
		}

		$pack_price = (float) $product->get_price();
		$pack_label = number_format( $pack_area, 1, ',', ' ' );
		$price_fmt  = number_format( $pack_price, 2, ',', ' ' );
		$max_packs  = $this->get_max_packs_for_product( $product );
		$max_m2     = null !== $max_packs ? round( $max_packs * $pack_area, 1 ) : 200.0;
		?>
		<div class="mv-area-calc" data-mv-area-calc data-pack-area="<?php echo esc_attr( (string) $pack_area ); ?>" data-pack-price="<?php echo esc_attr( (string) $pack_price ); ?>"<?php echo null !== $max_packs ? ' data-max-packs="' . esc_attr( (string) $max_packs ) . '"' : ''; ?>>
			<div class="mv-area-calc__title">Kalkulator powierzchni &middot; <?php echo esc_html( $price_fmt ); ?> zł za paczkę <?php echo esc_html( $pack_label ); ?> m²</div>
			<div class="mv-area-calc__row">
				<label for="mv_requested_m2">Powierzchnia do wyklejenia (m²<?php echo null !== $max_packs ? ', maks. ' . esc_html( number_format( $max_m2, 1, ',', ' ' ) ) . ' m²' : ''; ?>)</label>
				<input id="mv_requested_m2" name="moduvan_requested_m2" type="number" step="0.1" min="0.1" max="<?php echo esc_attr( (string) $max_m2 ); ?>" value="<?php echo esc_attr( (string) $pack_area ); ?>" data-mv-area-input>
			</div>
			<div class="mv-area-presets" aria-label="Typowe metraże furgonów">
				<span class="mv-area-presets__label">Szybki wybór:</span>
				<button type="button" class="mv-area-preset" data-mv-area-preset="9">Van L1 (~9 m²)</button>
				<button type="button" class="mv-area-preset" data-mv-area-preset="12">Van L2 (~12 m²)</button>
			</div>
			<div class="mv-area-calc__result" data-mv-area-result>
				Potrzebna liczba paczek: <strong>1</strong> (pokrywa <?php echo esc_html( $pack_label ); ?> m², cena <?php echo esc_html( $price_fmt ); ?> zł)
			</div>
		</div>
		<?php
	}

	public function enforce_pack_quantity_on_add( int $quantity, int $product_id ): int {
		$pack_area = (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $pack_area <= 0 || ! isset( $_POST['moduvan_requested_m2'] ) || '' === $_POST['moduvan_requested_m2'] ) {
			return $quantity;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$area = (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['moduvan_requested_m2'] ) ) );
		$calc = self::calculate_packs( $area, $pack_area );
		if ( ! empty( $calc['valid'] ) ) {
			return (int) $calc['packs'];
		}

		return $quantity;
	}

	public function validate_requested_area( bool $passed, int $product_id, int $quantity ): bool {
		if ( ! $passed ) {
			return false;
		}

		$pack_area = (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true );
		if ( $pack_area <= 0 ) {
			return true;
		}

		$product   = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$max_packs = $this->get_max_packs_for_product( $product );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['moduvan_requested_m2'] ) || '' === $_POST['moduvan_requested_m2'] ) {
			if ( null !== $max_packs && $quantity > $max_packs ) {
				$max_m2 = number_format( round( $max_packs * $pack_area, 1 ), 1, ',', ' ' );
				wc_add_notice( sprintf( 'Dostępny zapas to %d paczek (maks. %s m²).', $max_packs, $max_m2 ), 'error' );
				return false;
			}
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$area = (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['moduvan_requested_m2'] ) ) );
		$calc = self::calculate_packs( $area, $pack_area, 0.0, $max_packs );
		if ( empty( $calc['valid'] ) ) {
			wc_add_notice( (string) $calc['message'], 'error' );
			return false;
		}

		return true;
	}

	/**
	 * Block invalid or out-of-stock area/pack updates BEFORE WooCommerce mutates cart quantity.
	 *
	 * @param array<string, mixed> $values Cart item data.
	 */
	public function validate_cart_area_update( bool $passed, string $cart_item_key, array $values, int $quantity ): bool {
		if ( ! $passed ) {
			return false;
		}

		$product_id = (int) ( $values['product_id'] ?? 0 );
		$pack_area  = $product_id > 0 ? (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true ) : 0.0;
		if ( $pack_area <= 0.0 ) {
			return true;
		}

		$product   = isset( $values['data'] ) && is_object( $values['data'] ) ? $values['data'] : ( function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null );
		$max_packs = $this->get_max_packs_for_product( $product );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['cart'][ $cart_item_key ]['moduvan_requested_m2'] ) && '' !== $_POST['cart'][ $cart_item_key ]['moduvan_requested_m2'] ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$area = (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['cart'][ $cart_item_key ]['moduvan_requested_m2'] ) ) );
			$calc = self::calculate_packs( $area, $pack_area, 0.0, $max_packs );
			if ( empty( $calc['valid'] ) ) {
				if ( function_exists( 'wc_add_notice' ) && ( ! function_exists( 'wc_has_notice' ) || ! wc_has_notice( (string) $calc['message'], 'error' ) ) ) {
					wc_add_notice( (string) $calc['message'], 'error' );
				}
				return false;
			}
		}

		if ( null !== $max_packs && $quantity > $max_packs ) {
			$max_m2 = number_format( round( $max_packs * $pack_area, 1 ), 1, ',', ' ' );
			$msg    = sprintf( 'Dostępny zapas to %d paczek (maks. %s m²). Zachowano poprzednią ilość.', $max_packs, $max_m2 );
			if ( function_exists( 'wc_add_notice' ) && ( ! function_exists( 'wc_has_notice' ) || ! wc_has_notice( $msg, 'error' ) ) ) {
				wc_add_notice( $msg, 'error' );
			}
			return false;
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $cart_item_data Cart item data.
	 * @return array<string, mixed>
	 */
	public function attach_area_cart_item_data( array $cart_item_data, int $product_id, int $variation_id ): array {
		$pack_area = (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $pack_area <= 0 || ! isset( $_POST['moduvan_requested_m2'] ) || '' === $_POST['moduvan_requested_m2'] ) {
			return $cart_item_data;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$area = (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['moduvan_requested_m2'] ) ) );
		$calc = self::calculate_packs( $area, $pack_area );
		if ( ! empty( $calc['valid'] ) ) {
			$cart_item_data['moduvan_area_calc'] = $calc;
		}

		return $cart_item_data;
	}

	/**
	 * Keep cart item area metadata synchronized when customer changes pack quantity in /koszyk/.
	 *
	 * @param mixed $cart WC_Cart instance.
	 */
	public function sync_area_meta_on_quantity_update( string $cart_item_key, int $quantity, int $old_quantity, $cart ): void {
		if ( ! is_object( $cart ) || ! isset( $cart->cart_contents[ $cart_item_key ] ) ) {
			return;
		}

		$item       = $cart->cart_contents[ $cart_item_key ];
		$product_id = (int) ( $item['product_id'] ?? 0 );
		$pack_area  = $product_id > 0 ? (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true ) : 0.0;
		if ( $pack_area <= 0.0 ) {
			return;
		}

		$packs   = max( 1, $quantity );
		$covered = round( $packs * $pack_area, 2 );
		$prev    = is_array( $item['moduvan_area_calc'] ?? null ) ? $item['moduvan_area_calc'] : [];

		$requested = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['cart'][ $cart_item_key ]['moduvan_requested_m2'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$posted_area = (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['cart'][ $cart_item_key ]['moduvan_requested_m2'] ) ) );
			$posted_calc = self::calculate_packs( $posted_area, $pack_area );
			if ( ! empty( $posted_calc['valid'] ) && (int) $posted_calc['packs'] === $packs ) {
				$requested = (float) $posted_calc['requested_m2'];
			}
		}

		if ( null === $requested ) {
			$requested = ( isset( $prev['packs'] ) && (int) $prev['packs'] === $packs && isset( $prev['requested_m2'] ) )
				? round( (float) $prev['requested_m2'], 2 )
				: $covered;
		}

		$cart->cart_contents[ $cart_item_key ]['moduvan_area_calc'] = [
			'valid'        => true,
			'requested_m2' => $requested,
			'pack_area_m2' => round( $pack_area, 2 ),
			'packs'        => $packs,
			'covered_m2'   => $covered,
			'surplus_m2'   => round( max( 0.0, $covered - $requested ), 2 ),
		];
	}

	/**
	 * Persist edited m2 values on /koszyk/ submit even when the rounded pack count does not change.
	 */
	public function sync_area_meta_on_cart_update( bool $cart_updated ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! function_exists( 'WC' ) || ! WC()->cart || empty( $_POST['cart'] ) || ! is_array( $_POST['cart'] ) ) {
			return $cart_updated;
		}

		$cart = WC()->cart;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( wp_unslash( $_POST['cart'] ) as $raw_key => $values ) {
			if ( ! is_array( $values ) || ! isset( $values['moduvan_requested_m2'] ) ) {
				continue;
			}
			$cart_item_key = sanitize_text_field( (string) $raw_key );
			if ( ! isset( $cart->cart_contents[ $cart_item_key ] ) ) {
				continue;
			}

			$item       = $cart->cart_contents[ $cart_item_key ];
			$product_id = (int) ( $item['product_id'] ?? 0 );
			$pack_area  = $product_id > 0 ? (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true ) : 0.0;
			if ( $pack_area <= 0.0 ) {
				continue;
			}

			$product   = isset( $item['data'] ) && is_object( $item['data'] ) ? $item['data'] : ( function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null );
			$max_packs = $this->get_max_packs_for_product( $product );

			$area = (float) str_replace( ',', '.', sanitize_text_field( (string) $values['moduvan_requested_m2'] ) );
			$calc = self::calculate_packs( $area, $pack_area, 0.0, $max_packs );
			if ( empty( $calc['valid'] ) ) {
				if ( function_exists( 'wc_add_notice' ) && ( ! function_exists( 'wc_has_notice' ) || ! wc_has_notice( (string) $calc['message'], 'error' ) ) ) {
					wc_add_notice( (string) $calc['message'], 'error' );
				}
				continue;
			}

			$target_packs = (int) $calc['packs'];
			$current_qty  = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			if ( $current_qty !== $target_packs ) {
				$cart->set_quantity( $cart_item_key, $target_packs, false );
			}

			$cart->cart_contents[ $cart_item_key ]['moduvan_area_calc'] = $calc;
			$cart_updated                                               = true;
		}

		return $cart_updated;
	}

	/**
	 * Render an inline m2 -> packs helper inside /koszyk/ for area-calculated items.
	 *
	 * @param array<string, mixed> $cart_item Cart item array.
	 */
	public function append_cart_area_editor( string $product_quantity, string $cart_item_key, array $cart_item ): string {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return $product_quantity;
		}

		$product_id = (int) ( $cart_item['product_id'] ?? 0 );
		$pack_area  = $product_id > 0 ? (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true ) : 0.0;
		if ( $pack_area <= 0.0 ) {
			return $product_quantity;
		}

		$product     = isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ? $cart_item['data'] : ( function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null );
		$max_packs   = $this->get_max_packs_for_product( $product );
		$max_m2      = null !== $max_packs ? round( $max_packs * $pack_area, 1 ) : 200.0;
		$actual_qty  = max( 1, (int) ( $cart_item['quantity'] ?? 1 ) );
		$actual_cov  = round( $actual_qty * $pack_area, 2 );
		$calc        = is_array( $cart_item['moduvan_area_calc'] ?? null ) ? $cart_item['moduvan_area_calc'] : [];
		$input_m2    = ( isset( $calc['packs'] ) && (int) $calc['packs'] === $actual_qty && isset( $calc['requested_m2'] ) )
			? (float) $calc['requested_m2']
			: $actual_cov;
		$covered_fmt = number_format( $actual_cov, 1, ',', ' ' );
		$limit_note  = null !== $max_packs ? ' · maks. ' . number_format( $max_m2, 1, ',', ' ' ) . ' m²' : '';

		$editor = sprintf(
			'<div class="mv-cart-area-editor">'
			. '<label class="mv-cart-area-editor__label">Metraż (m²): '
			. '<input type="number" name="cart[%s][moduvan_requested_m2]" class="mv-cart-area-editor__input" step="0.1" min="0.1" max="%s" value="%s" data-mv-cart-area-input data-pack-area="%s"%s>'
			. '</label>'
			. '<span class="mv-cart-area-editor__hint" data-mv-cart-area-hint>= %s m² (%d szt.)%s</span>'
			. '</div>',
			esc_attr( $cart_item_key ),
			esc_attr( (string) $max_m2 ),
			esc_attr( (string) $input_m2 ),
			esc_attr( (string) $pack_area ),
			null !== $max_packs ? ' data-max-packs="' . esc_attr( (string) $max_packs ) . '"' : '',
			esc_html( $covered_fmt ),
			$actual_qty,
			esc_html( $limit_note )
		);

		return $product_quantity . $editor;
	}

	/**
	 * @param array<int, array<string, string>> $item_data Display rows.
	 * @param array<string, mixed>              $cart_item Cart item.
	 * @return array<int, array<string, string>>
	 */
	public function display_area_cart_item_data( array $item_data, array $cart_item ): array {
		$product_id = (int) ( $cart_item['product_id'] ?? 0 );
		$pack_area  = $product_id > 0 ? (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true ) : 0.0;
		$has_calc   = ! empty( $cart_item['moduvan_area_calc'] ) && is_array( $cart_item['moduvan_area_calc'] );

		if ( $pack_area <= 0.0 && ! $has_calc ) {
			return $item_data;
		}

		$calc = $has_calc ? $cart_item['moduvan_area_calc'] : [];
		if ( $pack_area <= 0.0 && isset( $calc['pack_area_m2'] ) ) {
			$pack_area = (float) $calc['pack_area_m2'];
		}

		$actual_packs   = max( 1, (int) ( $cart_item['quantity'] ?? $calc['packs'] ?? 1 ) );
		$actual_covered = round( $actual_packs * max( 0.1, $pack_area ), 2 );

		if (
			isset( $calc['packs'], $calc['requested_m2'] )
			&& (int) $calc['packs'] === $actual_packs
			&& abs( (float) $calc['requested_m2'] - $actual_covered ) > 0.05
		) {
			$requested   = number_format( (float) $calc['requested_m2'], 1, ',', ' ' );
			$item_data[] = [
				'key'   => 'Powierzchnia do izolacji',
				'value' => "{$requested} m²",
			];
		}

		$covered     = number_format( $actual_covered, 1, ',', ' ' );
		$item_data[] = [
			'key'   => 'Pokrycie w paczkach',
			'value' => "{$covered} m² ({$actual_packs} szt.)",
		];

		return $item_data;
	}

	public function save_area_order_item_meta(
		WC_Order_Item_Product $item,
		string $cart_item_key,
		array $values,
		WC_Order $order
	): void {
		$product_id = (int) ( $values['product_id'] ?? 0 );
		$pack_area  = $product_id > 0 ? (float) get_post_meta( $product_id, self::META_PACK_AREA_M2, true ) : 0.0;
		$has_calc   = ! empty( $values['moduvan_area_calc'] ) && is_array( $values['moduvan_area_calc'] );
		if ( $pack_area <= 0.0 && ! $has_calc ) {
			return;
		}

		$calc = $has_calc ? $values['moduvan_area_calc'] : [];
		if ( $pack_area <= 0.0 && isset( $calc['pack_area_m2'] ) ) {
			$pack_area = (float) $calc['pack_area_m2'];
		}

		$actual_packs   = max( 1, (int) ( $item->get_quantity() ?: ( $values['quantity'] ?? 1 ) ) );
		$actual_covered = round( $actual_packs * max( 0.1, $pack_area ), 2 );

		if (
			isset( $calc['packs'], $calc['requested_m2'] )
			&& (int) $calc['packs'] === $actual_packs
			&& abs( (float) $calc['requested_m2'] - $actual_covered ) > 0.05
		) {
			$requested = number_format( (float) $calc['requested_m2'], 1, ',', ' ' );
			$item->add_meta_data( 'Powierzchnia do izolacji', "{$requested} m²", true );
		}

		$covered = number_format( $actual_covered, 1, ',', ' ' );
		$item->add_meta_data( 'Pokrycie w paczkach', "{$covered} m² ({$actual_packs} szt.)", true );
	}
}
