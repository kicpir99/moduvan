<?php
/**
 * B2B NIP checkout field, server checksum validation, and MF VAT Whitelist REST endpoint.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\B2B;

use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds NIP validation and MF VAT Whitelist lookup to classic WooCommerce checkout.
 */
final class B2B_Checkout {

	public function register(): void {
		add_filter( 'woocommerce_checkout_fields', [ $this, 'add_nip_checkout_field' ] );
		add_action( 'woocommerce_after_checkout_billing_form', [ $this, 'render_nip_lookup_controls' ] );
		add_action( 'woocommerce_checkout_process', [ $this, 'validate_checkout_nip' ] );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'save_checkout_nip_meta' ], 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', [ $this, 'render_admin_order_nip' ] );
		add_action( 'woocommerce_order_details_after_customer_address', [ $this, 'render_order_received_nip' ], 10, 2 );
		add_action( 'woocommerce_email_order_meta', [ $this, 'render_email_order_nip' ], 10, 3 );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
	}

	/**
	 * @param array<string, array<string, mixed>> $fields Checkout fields.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_nip_checkout_field( array $fields ): array {
		$fields['billing']['billing_nip'] = [
			'type'        => 'text',
			'label'       => 'NIP (opcjonalnie, dla firm)',
			'placeholder' => 'np. 5261040828',
			'required'    => false,
			'class'       => [ 'form-row-wide' ],
			'priority'    => 35,
			'clear'       => true,
		];

		return $fields;
	}

	public function render_nip_lookup_controls(): void {
		?>
		<div class="mv-checkout-nip-tools" data-mv-nip-widget data-target-prefix="billing_">
			<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-nip-lookup aria-label="Pobierz dane firmy z Białej Listy VAT MF">
				Pobierz dane firmy
			</button>
			<span class="mv-nip-status" data-mv-nip-status aria-live="polite"></span>
		</div>
		<?php
	}

	public function validate_checkout_nip(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_nip = isset( $_POST['billing_nip'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_nip'] ) ) : '';
		if ( '' === trim( $raw_nip ) ) {
			return;
		}

		$check = Nip_Validator::normalize_and_validate( $raw_nip );
		if ( ! $check['valid'] ) {
			wc_add_notice( 'Pole NIP: ' . $check['message'], 'error' );
		}
	}

	/**
	 * @param WC_Order             $order Order object.
	 * @param array<string, mixed> $data  Posted checkout data.
	 */
	public function save_checkout_nip_meta( WC_Order $order, array $data ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_nip = (string) ( $data['billing_nip'] ?? ( $_POST['billing_nip'] ?? '' ) );
		if ( '' === trim( $raw_nip ) ) {
			return;
		}

		$check = Nip_Validator::normalize_and_validate( sanitize_text_field( $raw_nip ) );
		if ( $check['valid'] ) {
			$order->update_meta_data( '_billing_nip', $check['normalized'] );
		}
	}

	public function render_admin_order_nip( WC_Order $order ): void {
		$nip = (string) $order->get_meta( '_billing_nip', true );
		if ( '' !== $nip ) {
			echo '<p><strong>NIP (B2B):</strong> ' . esc_html( $nip ) . '</p>';
		}
	}

	public function render_order_received_nip( string $address_type, WC_Order $order ): void {
		if ( 'billing' !== $address_type ) {
			return;
		}
		$nip = (string) $order->get_meta( '_billing_nip', true );
		if ( '' !== $nip ) {
			echo '<p class="woocommerce-customer-details--nip"><strong>NIP:</strong> <span class="mv-mono">' . esc_html( $nip ) . '</span></p>';
		}
	}

	public function render_email_order_nip( WC_Order $order, bool $sent_to_admin, bool $plain_text ): void {
		$nip = (string) $order->get_meta( '_billing_nip', true );
		if ( '' === $nip ) {
			return;
		}

		if ( $plain_text ) {
			echo "\nNIP (B2B): {$nip}\n";
		} else {
			echo '<p><strong>NIP (B2B):</strong> ' . esc_html( $nip ) . '</p>';
		}
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/b2b/nip',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_nip_lookup' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_nip_lookup( WP_REST_Request $request ): WP_REST_Response {
		$nip    = (string) ( $request->get_param( 'nip' ) ?? '' );
		$result = Nip_Validator::lookup_mf_whitelist( $nip );
		$status = ! empty( $result['valid_checksum'] ) ? 200 : 422;

		return new WP_REST_Response( $result, $status );
	}
}
