<?php
/**
 * WooCommerce cart UX refinements, checkout steps, empty state, and voucher guidance.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Shop;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enhances WooCommerce /koszyk/ layout, navigation, configurator re-editing, and coupon feedback.
 */
final class Cart_Ux {

	public function register(): void {
		add_action( 'woocommerce_before_cart', [ $this, 'render_checkout_steps' ], 3 );
		add_action( 'woocommerce_before_checkout_form', [ $this, 'render_checkout_steps' ], 3 );
		add_action( 'woocommerce_before_thankyou', [ $this, 'render_checkout_steps' ], 3 );
		add_action( 'woocommerce_before_cart_table', [ $this, 'render_mobile_jump_bar' ], 5 );
		add_action( 'woocommerce_before_cart_totals', [ $this, 'render_cart_totals_anchor' ], 1 );
		add_action( 'template_redirect', [ $this, 'replace_default_empty_cart_message' ] );
		add_action( 'woocommerce_cart_is_empty', [ $this, 'render_empty_cart_state' ], 10 );
		add_action( 'woocommerce_after_cart_table', [ $this, 'render_continue_shopping_link' ], 10 );
		add_filter( 'woocommerce_cart_item_permalink', [ $this, 'filter_configurator_item_permalink' ], 15, 3 );
		add_action( 'woocommerce_after_cart_item_name', [ $this, 'render_configurator_edit_link' ], 12, 2 );
		add_filter( 'woocommerce_coupon_error', [ $this, 'enhance_voucher_coupon_error' ], 10, 3 );
		add_filter( 'woocommerce_cart_shipping_method_full_label', [ $this, 'append_free_pickup_label' ], 10, 2 );
		add_filter( 'woocommerce_get_privacy_policy_text', [ $this, 'filter_checkout_privacy_policy_text' ], 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'filter_cod_for_shipping_and_virtual' ], 25 );
		add_filter( 'woocommerce_checkout_fields', [ $this, 'simplify_virtual_only_checkout_fields' ], 20 );
		add_action( 'woocommerce_review_order_before_submit', [ $this, 'render_mobile_checkout_recap' ], 15 );
		add_filter( 'gettext', [ $this, 'translate_stripe_blik_strings' ], 20, 3 );
		add_filter( 'gettext', [ $this, 'refine_cart_headings' ], 20, 3 );
	}

	/**
	 * Remove default bare empty-cart notice so the custom empty card renders cleanly.
	 */
	public function replace_default_empty_cart_message(): void {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			remove_action( 'woocommerce_cart_is_empty', 'wc_empty_cart_message', 10 );
		}
	}

	/**
	 * Check whether a code matches the workshop voucher prefix (e.g. MV-VCH-...).
	 */
	public static function is_workshop_voucher_code( string $code ): bool {
		return str_starts_with( strtoupper( trim( $code ) ), 'MV-VCH-' );
	}

	/**
	 * Build prefilled 3D configurator edit URL from saved canonical cart configuration.
	 *
	 * @param array<string, mixed> $config        Canonical configurator parameters.
	 * @param string               $cart_item_key Optional cart item key to replace when saving edits.
	 */
	public static function build_configurator_edit_url( string $base_url, array $config, string $cart_item_key = '' ): string {
		$clean_str = static function ( mixed $value ): string {
			$raw = (string) $value;
			return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $raw ) : trim( strip_tags( $raw ) );
		};

		$query_params = [];

		$van_size = $clean_str( $config['van_size'] ?? '' );
		if ( '' !== $van_size ) {
			$query_params['van_size'] = $van_size;
		}

		$modules = array_values(
			array_filter(
				array_map(
					$clean_str,
					is_array( $config['modules'] ?? null ) ? $config['modules'] : []
				),
				static fn( string $v ): bool => '' !== $v
			)
		);
		if ( [] !== $modules ) {
			$query_params['modules'] = implode( ',', $modules );
		}

		$finish = $clean_str( $config['finish'] ?? '' );
		if ( '' !== $finish ) {
			$query_params['finish'] = $finish;
		}

		$addons = array_values(
			array_filter(
				array_map(
					$clean_str,
					is_array( $config['addons'] ?? null ) ? $config['addons'] : []
				),
				static fn( string $v ): bool => '' !== $v
			)
		);
		if ( [] !== $addons ) {
			$query_params['addons'] = implode( ',', $addons );
		}

		$clean_key = $clean_str( $cart_item_key );
		if ( '' !== $clean_key ) {
			$query_params['edit_cart_item'] = $clean_key;
		}

		if ( [] === $query_params ) {
			return $base_url;
		}

		$sep = str_contains( $base_url, '?' ) ? '&' : '?';
		return $base_url . $sep . http_build_query( $query_params, '', '&', PHP_QUERY_RFC3986 );
	}

	public function render_checkout_steps(): void {
		$is_cart_page     = function_exists( 'is_cart' ) && is_cart();
		$is_received_page = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' );
		$is_checkout_page = function_exists( 'is_checkout' ) && is_checkout() && ! $is_received_page;

		if ( $is_cart_page && function_exists( 'WC' ) && WC()->cart && WC()->cart->is_empty() ) {
			return;
		}
		if ( ! $is_cart_page && ! $is_checkout_page && ! $is_received_page ) {
			return;
		}

		$cart_url   = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/koszyk/' );
		$step1_cls  = $is_cart_page ? 'is-active' : 'is-done';
		$step2_cls  = $is_checkout_page ? 'is-active' : ( $is_received_page ? 'is-done' : '' );
		$step3_cls  = $is_received_page ? 'is-active' : '';
		?>
		<nav class="mv-checkout-steps" aria-label="Etapy zamówienia">
			<ol class="mv-checkout-steps__list">
				<li class="mv-checkout-step <?php echo esc_attr( $step1_cls ); ?>">
					<?php if ( $is_checkout_page ) : ?>
						<a href="<?php echo esc_url( $cart_url ); ?>">
							<span class="mv-checkout-step__num mv-mono">1</span>
							<span>Koszyk</span>
						</a>
					<?php else : ?>
						<span class="mv-checkout-step__num mv-mono">1</span>
						<span>Koszyk</span>
					<?php endif; ?>
				</li>
				<li class="mv-checkout-step__sep" aria-hidden="true"></li>
				<li class="mv-checkout-step <?php echo esc_attr( $step2_cls ); ?>">
					<span class="mv-checkout-step__num mv-mono">2</span>
					<span>Dane i płatność</span>
				</li>
				<li class="mv-checkout-step__sep" aria-hidden="true"></li>
				<li class="mv-checkout-step <?php echo esc_attr( $step3_cls ); ?>">
					<span class="mv-checkout-step__num mv-mono">3</span>
					<span>Potwierdzenie</span>
				</li>
			</ol>
		</nav>
		<?php
	}

	public function render_empty_cart_state(): void {
		$configurator_url = home_url( '/konfigurator/' );
		$shop_url         = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/sklep/' );
		?>
		<div class="mv-empty-cart" role="status">
			<div class="mv-empty-cart__icon" aria-hidden="true">
				<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.2 11.2a1.5 1.5 0 0 0 1.5 1.2h9.8a1.5 1.5 0 0 0 1.4-1.1L21.5 7H6"/></svg>
			</div>
			<h2>Twój koszyk jest pusty</h2>
			<p>Dodaj moduły lub akcesoria ze sklepu albo zaprojektuj zabudowę dopasowaną do wymiarów swojego busa w konfiguratorze 3D.</p>
			<div class="mv-empty-cart__actions">
				<a class="mv-btn mv-btn--primary" href="<?php echo esc_url( $configurator_url ); ?>">Otwórz konfigurator 3D</a>
				<a class="mv-btn mv-btn--secondary" href="<?php echo esc_url( $shop_url ); ?>">Przejdź do sklepu</a>
			</div>
		</div>
		<?php
	}

	public function render_continue_shopping_link(): void {
		$shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/sklep/' );
		?>
		<div class="mv-cart-back">
			<a href="<?php echo esc_url( $shop_url ); ?>">&larr; Kontynuuj zakupy w sklepie</a>
		</div>
		<?php
	}

	public function render_mobile_jump_bar(): void {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$count = (int) WC()->cart->get_cart_contents_count();
		?>
		<div class="mv-cart-mobile-jump">
			<span class="mv-mono"><?php echo esc_html( (string) $count ); ?> szt. w koszyku</span>
			<a href="#mv-cart-totals">Przejdź do podsumowania &darr;</a>
		</div>
		<?php
	}

	public function render_cart_totals_anchor(): void {
		echo '<div id="mv-cart-totals" class="mv-cart-totals-anchor"></div>';
	}

	/**
	 * Link configurator cart item title directly to prefilled 3D configurator instead of generic product page.
	 *
	 * @param array<string, mixed> $cart_item Cart item data.
	 */
	public function filter_configurator_item_permalink( string $permalink, array $cart_item, string $cart_item_key ): string {
		if ( ! isset( $cart_item['moduvan_config'] ) || ! is_array( $cart_item['moduvan_config'] ) ) {
			return $permalink;
		}
		return self::build_configurator_edit_url( home_url( '/konfigurator/' ), $cart_item['moduvan_config'], $cart_item_key );
	}

	/**
	 * Display explicit "Edit layout in 3D configurator" action under configured set item in /koszyk/.
	 *
	 * @param array<string, mixed> $cart_item Cart item data.
	 */
	public function render_configurator_edit_link( array $cart_item, string $cart_item_key ): void {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}
		if ( ! isset( $cart_item['moduvan_config'] ) || ! is_array( $cart_item['moduvan_config'] ) ) {
			return;
		}
		$edit_url = self::build_configurator_edit_url( home_url( '/konfigurator/' ), $cart_item['moduvan_config'], $cart_item_key );
		echo '<div class="mv-cart-item-actions"><a class="mv-cart-edit-3d" href="' . esc_url( $edit_url ) . '">Edytuj układ w konfiguratorze 3D &rarr;</a></div>';
	}

	/**
	 * Help customers who enter a workshop voucher code (MV-VCH-...) in the cart/checkout coupon field.
	 *
	 * @param mixed $coupon WC_Coupon instance or null.
	 */
	public function enhance_voucher_coupon_error( string $err, int $err_code, $coupon ): string {
		if ( ! class_exists( '\WC_Coupon' ) || \WC_Coupon::E_WC_COUPON_NOT_EXIST !== $err_code ) {
			return $err;
		}
		if ( ! is_object( $coupon ) || ! method_exists( $coupon, 'get_code' ) ) {
			return $err;
		}

		$code = strtoupper( trim( (string) $coupon->get_code() ) );
		if ( ! self::is_workshop_voucher_code( $code ) ) {
			return $err;
		}

		$workshops_url = home_url( '/warsztaty/#mv-workshop-form' );
		return sprintf(
			'Kod <strong>%s</strong> to voucher na warsztaty budowy kampera — zrealizujesz go przy zapisie na stronie <a href="%s">Warsztaty i montaż</a> (pokrywa 1 miejsce za 690 zł).',
			esc_html( $code ),
			esc_url( $workshops_url )
		);
	}

	/**
	 * Make free local pickup explicitly clear alongside priced delivery options.
	 *
	 * @param mixed $method WC_Shipping_Rate instance.
	 */
	public function append_free_pickup_label( string $label, $method ): string {
		if ( ! is_object( $method ) || ! method_exists( $method, 'get_method_id' ) || ! method_exists( $method, 'get_cost' ) ) {
			return $label;
		}
		if ( 'local_pickup' !== $method->get_method_id() || (float) $method->get_cost() > 0.0 ) {
			return $label;
		}
		if ( str_contains( mb_strtolower( $label ), 'bezpłatn' ) || str_contains( $label, '0,00' ) ) {
			return $label;
		}

		return $label . ' <span class="mv-shipping-free">Bezpłatnie</span>';
	}

	/**
	 * Ensure checkout privacy policy notice renders cleanly in Polish.
	 */
	public function filter_checkout_privacy_policy_text( string $text, string $type ): string {
		if ( 'checkout' !== $type ) {
			return $text;
		}
		if ( '' === trim( $text ) || str_contains( $text, 'Your personal data will be used' ) ) {
			return 'Twoje dane osobowe zostaną wykorzystane do realizacji zamówienia oraz innych celów opisanych w naszej [privacy_policy].';
		}
		return $text;
	}

	/**
	 * Distinguish Kadence's left table heading from WooCommerce's right totals box heading on /koszyk/.
	 */
	public function refine_cart_headings( string $translated, string $original, string $domain ): string {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return $translated;
		}
		if ( 'Cart Summary' === $original && 'kadence' === $domain ) {
			return 'Zawartość koszyka';
		}
		if ( 'Cart totals' === $original && 'woocommerce' === $domain ) {
			return 'Podsumowanie zamówienia';
		}
		return $translated;
	}

	/**
	 * Keep cash/card-at-pickup (COD) strictly for local_pickup and never for virtual-only orders.
	 *
	 * @param array<string, mixed> $gateways Available gateways.
	 * @return array<string, mixed>
	 */
	public function filter_cod_for_shipping_and_virtual( array $gateways ): array {
		if ( is_admin() && ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) ) {
			return $gateways;
		}
		if ( ! isset( $gateways['cod'] ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $gateways;
		}

		if ( ! WC()->cart->needs_shipping() ) {
			unset( $gateways['cod'] );
			return $gateways;
		}

		$chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', [] ) : [];
		if ( [] !== $chosen ) {
			$has_pickup = false;
			foreach ( $chosen as $method_id ) {
				if ( str_starts_with( (string) $method_id, 'local_pickup' ) ) {
					$has_pickup = true;
					break;
				}
			}
			if ( ! $has_pickup ) {
				unset( $gateways['cod'] );
			}
		}

		return $gateways;
	}

	/**
	 * Streamline checkout billing fields when the cart contains only virtual products (e.g. voucher).
	 *
	 * @param array<string, array<string, mixed>> $fields Checkout fields.
	 * @return array<string, array<string, mixed>>
	 */
	public function simplify_virtual_only_checkout_fields( array $fields ): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->needs_shipping() ) {
			return $fields;
		}

		foreach ( [ 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_postcode', 'billing_state' ] as $remove_key ) {
			unset( $fields['billing'][ $remove_key ] );
		}

		return $fields;
	}

	/**
	 * Localize Stripe BLIK instructions shown directly beside the 6-digit code input.
	 */
	public function translate_stripe_blik_strings( string $translated, string $original, string $domain ): string {
		if ( 'woocommerce-gateway-stripe' !== $domain ) {
			return $translated;
		}

		$map = [
			'BLIK Code' => 'Kod BLIK (6 cyfr)',
			'BLIK enables customers in Poland to pay directly via online payouts from their bank account.' => 'Szybka płatność 6-cyfrowym kodem BLIK z aplikacji bankowej.',
			'%1$sTest mode:%2$s use any 6-digit number.' => '%1$sTryb testowy:%2$s wpisz dowolny 6-cyfrowy kod (np. 123456).',
			'After submitting your order, please authorize the payment in your mobile banking application.' => 'Po kliknięciu „Kupuję i płacę” potwierdź transakcję w aplikacji banku (masz na to 60 sekund).',
		];

		return $map[ $original ] ?? $translated;
	}

	/**
	 * Compact summary strip shown above the Place Order button on mobile viewports.
	 */
	public function render_mobile_checkout_recap(): void {
		$total_html = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_total() : '';
		?>
		<div class="mv-checkout-mobile-recap" data-mv-checkout-recap aria-live="polite">
			<div class="mv-checkout-mobile-recap__row">
				<span>Wybrana płatność</span>
				<strong data-mv-recap-method>—</strong>
			</div>
			<div class="mv-checkout-mobile-recap__row">
				<span>Do zapłaty</span>
				<strong class="mv-mono" data-mv-recap-total><?php echo wp_kses_post( $total_html ); ?></strong>
			</div>
		</div>
		<?php
	}
}
