<?php
/**
 * Outbound signed order webhook dispatcher.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Integrations;

use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logs signed order webhook payloads on orders and dispatches POST when configured.
 */
final class Order_Webhook {

	public function register(): void {
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'dispatch_order_webhook' ], 20, 3 );
	}

	/**
	 * @param int                  $order_id    Order ID.
	 * @param array<string, mixed> $posted_data Checkout data.
	 * @param WC_Order             $order       Order object.
	 */
	public function dispatch_order_webhook( int $order_id, array $posted_data, WC_Order $order ): void {
		if ( '' !== (string) $order->get_meta( '_moduvan_webhook_log', true ) ) {
			return;
		}

		$items = [];
		foreach ( $order->get_items() as $item ) {
			$items[] = [
				'name'     => $item->get_name(),
				'quantity' => $item->get_quantity(),
				'total'    => (float) $item->get_total(),
			];
		}

		$payload = [
			'event'       => 'order.created',
			'order_id'    => $order->get_id(),
			'status'      => $order->get_status(),
			'total'       => (float) $order->get_total(),
			'currency'    => $order->get_currency(),
			'billing_nip' => (string) $order->get_meta( '_billing_nip', true ),
			'items'       => $items,
			'created_at'  => gmdate( 'c' ),
		];

		$json_body = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$secret    = (string) ( getenv( 'MODUVAN_STRIPE_LOCAL_WEBHOOK_SECRET' ) ?: wp_salt( 'auth' ) );
		$signature = hash_hmac( 'sha256', $json_body, $secret );

		$target_url = trim( (string) ( getenv( 'MODUVAN_ORDER_WEBHOOK_URL' ) ?: '' ) );
		$delivery   = [
			'dispatched' => false,
			'target'     => '' === $target_url ? 'local_audit_only' : $target_url,
			'signature'  => $signature,
			'payload'    => $payload,
		];

		if ( '' !== $target_url ) {
			$res = wp_remote_post(
				$target_url,
				[
					'timeout' => 3,
					'headers' => [
						'Content-Type'          => 'application/json',
						'X-ModuVan-Signature'   => $signature,
					],
					'body'    => $json_body,
				]
			);
			$delivery['dispatched']  = ! is_wp_error( $res );
			$delivery['status_code'] = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		}

		$order->update_meta_data(
			'_moduvan_webhook_log',
			(string) wp_json_encode( $delivery, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
		);
		$order->save();
	}
}
