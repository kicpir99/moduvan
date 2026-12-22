<?php
/**
 * Order-received (thankyou) UX polish and automatic Stripe/BLIK PaymentIntent reconciliation.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Shop;

use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settles asynchronous Stripe/BLIK intents on thankyou return, adds short polling fallback,
 * context cards, voucher box, and clean footer actions on /zamowienie/order-received/.
 */
final class Order_Received_Ux {

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_action( 'woocommerce_before_thankyou', [ $this, 'reconcile_on_thankyou' ], 1 );
		add_filter( 'woocommerce_thankyou_order_received_text', [ $this, 'filter_order_received_text' ], 10, 2 );
		add_action( 'woocommerce_thankyou', [ $this, 'render_order_context_cards' ], 5 );
		add_action( 'woocommerce_thankyou', [ $this, 'render_order_footer_actions' ], 25 );
		add_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'filter_pending_blik_actions' ], 20, 2 );
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/order-status',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_order_status_poll' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Determine whether an order is currently awaiting an asynchronous Stripe/BLIK confirmation.
	 */
	public static function is_awaiting_async_stripe( WC_Order $order ): bool {
		if ( ! $order->has_status( 'pending' ) ) {
			return false;
		}
		$method = (string) $order->get_payment_method();
		if ( ! str_starts_with( $method, 'stripe' ) ) {
			return false;
		}
		$intent_id = (string) $order->get_meta( '_stripe_intent_id', true );
		return str_starts_with( $intent_id, 'pi_' );
	}

	/**
	 * Decide whether client-side polling should reload the thankyou page for this status.
	 */
	public static function should_reload_for_status( string $status, bool $is_paid ): bool {
		return $is_paid || in_array( $status, [ 'processing', 'completed', 'failed', 'cancelled' ], true );
	}

	/**
	 * Verify bearer-style order key using constant-time comparison.
	 */
	public static function verify_order_key( string $expected_key, string $provided_key ): bool {
		if ( '' === $expected_key || '' === $provided_key ) {
			return false;
		}
		return hash_equals( $expected_key, $provided_key );
	}

	/**
	 * Verify that a Stripe PaymentIntent matches the order amount, currency, and metadata order_id.
	 *
	 * @return array{ok:bool, reason:string}
	 */
	public static function validate_intent_match(
		int $pi_amount,
		string $pi_currency,
		?int $pi_order_id,
		float $order_total,
		string $order_currency,
		int $order_id
	): array {
		$norm_pi_cur    = strtolower( trim( $pi_currency ) );
		$norm_order_cur = strtolower( trim( $order_currency ) );

		if ( '' === $norm_pi_cur || '' === $norm_order_cur || $norm_pi_cur !== $norm_order_cur ) {
			return [
				'ok'     => false,
				'reason' => sprintf( 'Niezgodna waluta (Stripe: %s, zamówienie: %s).', $pi_currency, $order_currency ),
			];
		}

		$expected_minor = (int) round( $order_total * 100 );
		if ( $pi_amount <= 0 || $pi_amount !== $expected_minor ) {
			return [
				'ok'     => false,
				'reason' => sprintf( 'Niezgodna kwota w jednostkach bazowych (Stripe: %d, zamówienie: %d).', $pi_amount, $expected_minor ),
			];
		}

		if ( null !== $pi_order_id && $pi_order_id > 0 && $pi_order_id !== $order_id ) {
			return [
				'ok'     => false,
				'reason' => sprintf( 'Niezgodny identyfikator zamówienia w metadanych Stripe (Stripe: %d, zamówienie: %d).', $pi_order_id, $order_id ),
			];
		}

		return [
			'ok'     => true,
			'reason' => '',
		];
	}

	/**
	 * Query Stripe API for a pending order's PaymentIntent and settle it immediately if finalized.
	 *
	 * @return array{settled:bool, stripe_status:string, order_status:string, paid:bool}
	 */
	public function reconcile_stripe_order( WC_Order $order ): array {
		$current_status = (string) $order->get_status();
		$is_paid        = (bool) $order->is_paid();

		if ( ! self::is_awaiting_async_stripe( $order ) ) {
			return [
				'settled'       => false,
				'stripe_status' => '',
				'order_status'  => $current_status,
				'paid'          => $is_paid,
			];
		}

		$intent_id = (string) $order->get_meta( '_stripe_intent_id', true );
		$pi        = $this->fetch_stripe_intent( $intent_id );
		if ( null === $pi || empty( $pi->status ) ) {
			return [
				'settled'       => false,
				'stripe_status' => 'unknown',
				'order_status'  => $current_status,
				'paid'          => $is_paid,
			];
		}

		$stripe_status = (string) $pi->status;
		if ( 'succeeded' === $stripe_status ) {
			$pi_amount   = ( isset( $pi->amount_received ) && (int) $pi->amount_received > 0 )
				? (int) $pi->amount_received
				: (int) ( $pi->amount ?? 0 );
			$pi_currency = (string) ( $pi->currency ?? '' );
			$pi_order_id = ( isset( $pi->metadata->order_id ) && is_numeric( $pi->metadata->order_id ) )
				? (int) $pi->metadata->order_id
				: null;

			$match = self::validate_intent_match(
				$pi_amount,
				$pi_currency,
				$pi_order_id,
				(float) $order->get_total(),
				(string) $order->get_currency(),
				(int) $order->get_id()
			);

			if ( ! $match['ok'] ) {
				$order->add_order_note(
					sprintf( 'Ostrzeżenie: odrzucono automatyczne rozliczenie %s — %s', $intent_id, $match['reason'] )
				);
				return [
					'settled'       => false,
					'stripe_status' => 'mismatch',
					'order_status'  => $current_status,
					'paid'          => false,
				];
			}

			$charge_id = ( isset( $pi->latest_charge ) && is_string( $pi->latest_charge ) && '' !== $pi->latest_charge )
				? $pi->latest_charge
				: $intent_id;

			$order->payment_complete( $charge_id );
			$order->add_order_note(
				sprintf( 'Automatyczna weryfikacja Stripe potwierdziła płatność (%s).', $intent_id )
			);

			$reloaded = function_exists( 'wc_get_order' ) ? wc_get_order( $order->get_id() ) : null;
			$status   = $reloaded instanceof WC_Order ? (string) $reloaded->get_status() : 'processing';
			$paid     = $reloaded instanceof WC_Order ? (bool) $reloaded->is_paid() : true;

			return [
				'settled'       => true,
				'stripe_status' => 'succeeded',
				'order_status'  => $status,
				'paid'          => $paid,
			];
		}

		$is_expired_blik = ( 'requires_payment_method' === $stripe_status )
			&& empty( $pi->last_payment_error )
			&& isset( $pi->created )
			&& ( time() - (int) $pi->created ) > 70;

		if ( 'canceled' === $stripe_status || ( 'requires_payment_method' === $stripe_status && ! empty( $pi->last_payment_error ) ) || $is_expired_blik ) {
			$reason = '';
			if ( isset( $pi->last_payment_error->message ) && is_string( $pi->last_payment_error->message ) ) {
				$reason = sanitize_text_field( $pi->last_payment_error->message );
			}
			if ( $is_expired_blik ) {
				$note = sprintf( 'Płatność BLIK wygasła przed potwierdzeniem (%s).', $intent_id );
			} elseif ( '' !== $reason ) {
				$note = sprintf( 'Płatność Stripe nie powiodła się (%s): %s', $intent_id, $reason );
			} else {
				$note = sprintf( 'Płatność Stripe została przerwana lub wygasła (%s).', $intent_id );
			}

			$order->update_status( 'failed', $note );

			return [
				'settled'       => true,
				'stripe_status' => $is_expired_blik ? 'expired' : $stripe_status,
				'order_status'  => 'failed',
				'paid'          => false,
			];
		}

		return [
			'settled'       => false,
			'stripe_status' => $stripe_status,
			'order_status'  => $current_status,
			'paid'          => $is_paid,
		];
	}

	/**
	 * Run immediate Stripe reconciliation before thankyou.php renders the banner and table.
	 */
	public function reconcile_on_thankyou( int $order_id ): void {
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$result = $this->reconcile_stripe_order( $order );
		if ( ! empty( $result['settled'] ) && function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $order_id );
		}
	}

	/**
	 * REST endpoint polled briefly by the order-received page for async BLIK/Stripe payments.
	 */
	public function handle_order_status_poll( WP_REST_Request $request ): WP_REST_Response {
		$order_id  = (int) $request->get_param( 'order_id' );
		$order_key = sanitize_text_field( (string) ( $request->get_param( 'order_key' ) ?? '' ) );

		if ( $order_id <= 0 || '' === $order_key || ! function_exists( 'wc_get_order' ) ) {
			return new WP_REST_Response(
				[ 'code' => 'invalid_request', 'message' => 'Brak wymaganych parametrów.' ],
				400,
				[ 'Cache-Control' => 'no-store' ]
			);
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! self::verify_order_key( (string) $order->get_order_key(), $order_key ) ) {
			return new WP_REST_Response(
				[ 'code' => 'forbidden', 'message' => 'Nieprawidłowy klucz zamówienia.' ],
				403,
				[ 'Cache-Control' => 'no-store' ]
			);
		}

		$reconcile     = $this->reconcile_stripe_order( $order );
		$fresh_order   = wc_get_order( $order_id );
		$status        = $fresh_order instanceof WC_Order ? (string) $fresh_order->get_status() : (string) $reconcile['order_status'];
		$is_paid       = $fresh_order instanceof WC_Order ? (bool) $fresh_order->is_paid() : (bool) $reconcile['paid'];
		$should_reload = self::should_reload_for_status( $status, $is_paid );

		return new WP_REST_Response(
			[
				'order_id'      => $order_id,
				'status'        => $status,
				'paid'          => $is_paid,
				'stripe_status' => (string) $reconcile['stripe_status'],
				'should_reload' => $should_reload,
			],
			200,
			[ 'Cache-Control' => 'no-store' ]
		);
	}

	/**
	 * Customize thankyou banner copy based on payment method and real settlement status.
	 *
	 * @param WC_Order|false|null $order Order object.
	 */
	public function filter_order_received_text( string $text, $order ): string {
		if ( ! $order instanceof WC_Order ) {
			return $text;
		}
		if ( function_exists( 'wc_get_order' ) ) {
			$fresh = wc_get_order( $order->get_id() );
			if ( $fresh instanceof WC_Order ) {
				$order = $fresh;
			}
		}

		if ( self::is_awaiting_async_stripe( $order ) ) {
			return 'Oczekujemy na potwierdzenie płatności BLIK w aplikacji bankowej (do 60 s).';
		}

		$method = (string) $order->get_payment_method();
		if ( $order->has_status( 'on-hold' ) && 'bacs' === $method ) {
			return 'Dziękujemy. Otrzymaliśmy Twoje zamówienie — oczekujemy na zaksięgowanie przelewu.';
		}
		if ( $order->is_paid() || ( $order->has_status( [ 'processing', 'completed' ] ) && str_starts_with( $method, 'stripe' ) ) ) {
			return 'Dziękujemy. Zamówienie zostało przyjęte i opłacone.';
		}
		if ( 'cod' === $method ) {
			return 'Dziękujemy. Zamówienie zostało przyjęte do realizacji z płatnością przy odbiorze.';
		}

		return $text;
	}

	/**
	 * Hide Pay/Cancel buttons during the initial automatic BLIK polling window to prevent double entry.
	 *
	 * @param array<string, array<string, string>> $actions Order action buttons.
	 * @return array<string, array<string, string>>
	 */
	public function filter_pending_blik_actions( array $actions, WC_Order $order ): array {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return $actions;
		}
		if ( self::is_awaiting_async_stripe( $order ) ) {
			unset( $actions['pay'], $actions['cancel'] );
		}

		return $actions;
	}

	/**
	 * Render contextual cards below the order overview: BLIK poller, voucher box, or next-step guidance.
	 */
	public function render_order_context_cards( int $order_id ): void {
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( self::is_awaiting_async_stripe( $order ) ) {
			?>
			<div
				class="mv-order-pending-poll"
				role="status"
				aria-live="polite"
				data-mv-order-poll
				data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"
				data-order-key="<?php echo esc_attr( (string) $order->get_order_key() ); ?>"
			>
				<div class="mv-order-pending-poll__head">
					<span class="mv-order-pending-poll__spinner" aria-hidden="true"></span>
					<strong data-mv-order-poll-title>Oczekujemy na potwierdzenie BLIK w aplikacji bankowej (do 60 s)…</strong>
				</div>
				<p data-mv-order-poll-msg>Nie wpisuj kodu ponownie ani nie zamykaj strony — sprawdzamy status płatności automatycznie. Przycisk ponownej płatności pojawi się wyłącznie, jeśli płatność zostanie odrzucona, anulowana lub wygaśnie.</p>
				<div class="mv-order-pending-poll__actions">
					<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-order-poll-btn>Sprawdź status teraz</button>
				</div>
			</div>
			<?php
			return;
		}

		$is_settled = $order->is_paid() || $order->has_status( [ 'processing', 'completed' ] );

		if ( $is_settled ) {
			$voucher_codes = trim( (string) $order->get_meta( '_moduvan_voucher_codes', true ) );
			if ( '' !== $voucher_codes ) {
				$workshops_url = home_url( '/warsztaty/#mv-workshop-form' );
				?>
				<div class="mv-order-voucher-box">
					<span class="mv-order-voucher-box__eyebrow">Voucher gotowy do użycia</span>
					<p class="mv-order-voucher-box__code mv-mono"><?php echo esc_html( $voucher_codes ); ?></p>
					<p class="mv-order-voucher-box__copy">Ten kod został też wysłany na Twój adres e-mail. Wpisz go w formularzu zapisu na wybraną edycję warsztatów (pokrywa 1 miejsce).</p>
					<a class="mv-btn mv-btn--primary mv-btn--sm" href="<?php echo esc_url( $workshops_url ); ?>">Zrealizuj voucher na stronie Warsztaty &rarr;</a>
				</div>
				<?php
			}
		}

		if ( $order->has_status( 'failed' ) || $order->has_status( 'cancelled' ) ) {
			return;
		}

		$method           = (string) $order->get_payment_method();
		$number           = (string) $order->get_order_number();
		$is_local_pickup  = false;
		$has_shipping     = false;
		foreach ( $order->get_shipping_methods() as $shipping_item ) {
			$has_shipping = true;
			if ( method_exists( $shipping_item, 'get_method_id' ) && 'local_pickup' === $shipping_item->get_method_id() ) {
				$is_local_pickup = true;
				break;
			}
		}
		?>
		<div class="mv-order-next-box">
			<h2>Co dzieje się dalej?</h2>
			<?php if ( 'bacs' === $method && $order->has_status( 'on-hold' ) ) : ?>
				<p>Aby przyspieszyć realizację, opłać przelew tradycyjny podając w tytule: <strong class="mv-mono">Zamówienie #<?php echo esc_html( $number ); ?></strong>. Szczegóły rachunku wysłaliśmy w potwierdzeniu e-mail.</p>
			<?php elseif ( 'cod' === $method ) : ?>
				<?php if ( $has_shipping && ! $is_local_pickup ) : ?>
					<p>Powiadomimy Cię e-mailowo o nadaniu przesyłki. Płatność nastąpi przy odbiorze paczki lub palety od kuriera.</p>
				<?php else : ?>
					<p>Powiadomimy Cię e-mailowo, gdy zamówienie będzie gotowe. Rozliczenie kartą lub gotówką nastąpi przy odbiorze w pracowni ModuVan: <strong>ul. Przykładowa 12, 30-001 Kraków</strong>.</p>
				<?php endif; ?>
			<?php else : ?>
				<p>Płatność została potwierdzona, a pełne podsumowanie zamówienia wysłaliśmy na podany adres e-mail. Nasza pracownia przystępuje do kompletowania pozycji.</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render bottom action bar on thankyou page (print receipt, back to shop, configurator).
	 */
	public function render_order_footer_actions( int $order_id ): void {
		if ( $order_id <= 0 ) {
			return;
		}
		$shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/sklep/' );
		$conf_url = home_url( '/konfigurator/' );
		?>
		<div class="mv-order-footer-actions">
			<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-print-order>Drukuj potwierdzenie</button>
			<a class="mv-btn mv-btn--primary mv-btn--sm" href="<?php echo esc_url( $shop_url ); ?>">Wróć do sklepu</a>
			<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $conf_url ); ?>">Otwórz konfigurator 3D</a>
		</div>
		<?php
	}

	/**
	 * Fetch PaymentIntent via official WooCommerce Stripe Gateway API client.
	 *
	 * @return object|null
	 */
	private function fetch_stripe_intent( string $intent_id ): ?object {
		if ( ! class_exists( '\WC_Stripe_API' ) ) {
			return null;
		}

		try {
			$response = \WC_Stripe_API::request( [], 'payment_intents/' . rawurlencode( $intent_id ), 'GET' );
			if ( is_wp_error( $response ) || ! is_object( $response ) ) {
				return null;
			}
			if ( isset( $response->error ) ) {
				return null;
			}
			return $response;
		} catch ( \Throwable ) {
			return null;
		}
	}
}
