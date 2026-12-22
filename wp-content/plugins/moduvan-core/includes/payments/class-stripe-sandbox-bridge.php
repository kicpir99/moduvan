<?php
/**
 * Local Stripe Sandbox webhook bridge with HMAC signature verification and idempotency.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Payments;

use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Simulates signed Stripe webhook events in local development without bypassing WooCommerce order state.
 */
final class Stripe_Sandbox_Bridge {

	public const META_PROCESSED_EVENTS = '_moduvan_processed_stripe_events';

	public function register(): void {
		if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		}
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/stripe-sandbox/webhook',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_webhook' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$secret = trim( (string) ( getenv( 'MODUVAN_STRIPE_LOCAL_WEBHOOK_SECRET' ) ?: '' ) );
		if ( '' === $secret ) {
			return new WP_REST_Response(
				[
					'received' => false,
					'code'     => 'webhook_secret_missing',
				],
				500
			);
		}

		$raw_body  = $request->get_body();
		$sig_hdr   = (string) $request->get_header( 'stripe-signature' );
		if ( ! $this->verify_signature( $raw_body, $sig_hdr, $secret ) ) {
			return new WP_REST_Response(
				[
					'received' => false,
					'code'     => 'invalid_signature',
					'message'  => 'Nieprawidłowy podpis Stripe-Signature.',
				],
				400
			);
		}

		$event = json_decode( $raw_body, true );
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['type'] ) ) {
			return new WP_REST_Response(
				[
					'received' => false,
					'code'     => 'invalid_payload',
				],
				400
			);
		}

		$event_id   = (string) $event['id'];
		$event_type = (string) $event['type'];
		$object     = is_array( $event['data']['object'] ?? null ) ? $event['data']['object'] : [];
		$order_id   = (int) ( $object['metadata']['order_id'] ?? 0 );

		$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order ) {
			return new WP_REST_Response(
				[
					'received' => false,
					'code'     => 'order_not_found',
				],
				404
			);
		}

		$processed = $order->get_meta( self::META_PROCESSED_EVENTS, true );
		$processed = is_array( $processed ) ? $processed : [];

		if ( in_array( $event_id, $processed, true ) ) {
			return new WP_REST_Response(
				[
					'received'     => true,
					'deduplicated' => true,
					'event_id'     => $event_id,
					'order_id'     => $order->get_id(),
					'order_status' => $order->get_status(),
				],
				200
			);
		}

		if ( 'payment_intent.succeeded' === $event_type ) {
			$pi_id = sanitize_text_field( (string) ( $object['id'] ?? ( 'pi_test_' . $order->get_id() ) ) );
			$order->set_payment_method( 'stripe' );
			$order->set_payment_method_title( 'Karta płatnicza / BLIK (Stripe Sandbox)' );
			$order->payment_complete( $pi_id );
			$order->add_order_note( sprintf( 'Stripe Sandbox: płatność zakończona (%s, event %s).', $pi_id, $event_id ) );
			$reloaded_paid = wc_get_order( $order->get_id() );
			if ( $reloaded_paid instanceof WC_Order ) {
				$order = $reloaded_paid;
			}
		} elseif ( 'payment_intent.payment_failed' === $event_type ) {
			if ( ! $order->is_paid() ) {
				$reason = sanitize_text_field( (string) ( $object['last_payment_error']['message'] ?? 'Płatność przerwana lub odrzucona w trybie testowym Stripe.' ) );
				$order->update_status( 'failed', sprintf( 'Stripe Sandbox: %s (event %s).', $reason, $event_id ) );
			}
		} elseif ( 'charge.refunded' === $event_type ) {
			$remaining = (float) $order->get_remaining_refund_amount();
			if ( $remaining > 0.0 && function_exists( 'wc_create_refund' ) ) {
				$refund = wc_create_refund(
					[
						'amount'         => $remaining,
						'reason'         => sprintf( 'Zwrot Stripe Sandbox (event %s)', $event_id ),
						'order_id'       => $order->get_id(),
						'refund_payment' => false,
					]
				);
				if ( is_wp_error( $refund ) ) {
					return new WP_REST_Response(
						[
							'received' => false,
							'code'     => 'refund_failed',
							'message'  => $refund->get_error_message(),
						],
						500
					);
				}
				$reloaded = wc_get_order( $order->get_id() );
				if ( $reloaded instanceof WC_Order ) {
					$order = $reloaded;
				}
			}
			if ( 'refunded' !== $order->get_status() ) {
				$order->update_status( 'refunded', sprintf( 'Stripe Sandbox: zwrot zaksięgowany (event %s).', $event_id ) );
			}
		} else {
			return new WP_REST_Response(
				[
					'received' => true,
					'ignored'  => true,
					'type'     => $event_type,
				],
				200
			);
		}

		$processed[] = $event_id;
		$order->update_meta_data( self::META_PROCESSED_EVENTS, $processed );
		$order->save();

		return new WP_REST_Response(
			[
				'received'     => true,
				'deduplicated' => false,
				'event_id'     => $event_id,
				'order_id'     => $order->get_id(),
				'order_status' => $order->get_status(),
			],
			200
		);
	}

	private function verify_signature( string $payload, string $header, string $secret ): bool {
		if ( '' === $header ) {
			return false;
		}

		$parts     = explode( ',', $header );
		$timestamp = null;
		$v1_sigs   = [];

		foreach ( $parts as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$timestamp = $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v1_sigs[] = $kv[1];
			}
		}

		if ( null === $timestamp || [] === $v1_sigs ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		foreach ( $v1_sigs as $candidate ) {
			if ( hash_equals( $expected, $candidate ) ) {
				return true;
			}
		}

		return false;
	}
}
