<?php
/**
 * REST API endpoints for the Stage 2 3D configurator and guest PDF quote.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Configurator;

use ModuVanCore\Pdf\Quote_Pdf;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers /wp-json/moduvan/v1/configurator/* routes.
 */
final class Rest_Controller {

	private Catalog $catalog;

	private Configurator_Engine $engine;

	private WooCommerce_Integration $woo;

	public function __construct(
		?Catalog $catalog = null,
		?Configurator_Engine $engine = null,
		?WooCommerce_Integration $woo = null
	) {
		$this->catalog = $catalog ?? new Catalog();
		$this->engine  = $engine ?? new Configurator_Engine( $this->catalog );
		$this->woo     = $woo ?? new WooCommerce_Integration( $this->engine );
	}

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'rest_pre_serve_request', [ $this, 'serve_binary_pdf' ], 10, 4 );
	}

	public function register_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/configurator/catalog',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_catalog' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/configurator/validate',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_validate' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/configurator/add-to-cart',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_add_to_cart' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/configurator/quote-pdf',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_quote_pdf' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_catalog(): WP_REST_Response {
		$catalog            = $this->catalog->get_catalog();
		$initial_evaluation = $this->engine->evaluate( $catalog['defaults'] );

		return new WP_REST_Response(
			[
				'catalog'            => $catalog,
				'initial_evaluation' => $initial_evaluation,
			],
			200
		);
	}

	public function handle_validate( WP_REST_Request $request ): WP_REST_Response {
		$payload    = $this->extract_payload( $request );
		$evaluation = $this->engine->evaluate( $payload );

		return new WP_REST_Response( $evaluation, (int) $evaluation['http_status'] );
	}

	public function handle_add_to_cart( WP_REST_Request $request ): WP_REST_Response {
		$payload     = $this->extract_payload( $request );
		$replace_key = sanitize_text_field( (string) ( $payload['replace_cart_item_key'] ?? '' ) );
		unset( $payload['replace_cart_item_key'] );
		$evaluation = $this->engine->evaluate( $payload );

		if ( empty( $evaluation['valid'] ) ) {
			return new WP_REST_Response( $evaluation, (int) $evaluation['http_status'] );
		}

		try {
			$cart_result = $this->woo->add_validated_configuration_to_cart( $evaluation, $replace_key );
		} catch ( Throwable $e ) {
			return new WP_REST_Response(
				[
					'added'   => false,
					'code'    => 'cart_error',
					'message' => $e->getMessage(),
				],
				500
			);
		}

		$cart_url     = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/koszyk/' );
		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/zamowienie/' );

		return new WP_REST_Response(
			[
				'added'         => true,
				'replaced'      => ! empty( $cart_result['replaced'] ),
				'cart_item_key' => $cart_result['cart_item_key'],
				'cart_count'    => $cart_result['cart_count'],
				'total_price'   => $evaluation['total_price'],
				'cart_url'      => $cart_url,
				'checkout_url'  => $checkout_url,
				'configuration' => $evaluation,
			],
			200
		);
	}

	public function handle_quote_pdf( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_params();
		if ( ! is_array( $params ) ) {
			$params = [];
		}

		// Preserve any client-supplied price keys so engine rejects tampering with HTTP 400.
		$payload = $params;
		if ( isset( $params['modules'] ) && is_string( $params['modules'] ) ) {
			$raw_list           = array_filter( array_map( 'trim', explode( ',', $params['modules'] ) ), static fn( string $v ): bool => '' !== $v );
			$payload['modules'] = array_values( $raw_list );
		}
		if ( isset( $params['addons'] ) && is_string( $params['addons'] ) ) {
			$raw_addons        = array_filter( array_map( 'trim', explode( ',', $params['addons'] ) ), static fn( string $v ): bool => '' !== $v );
			$payload['addons'] = array_values( $raw_addons );
		} elseif ( ! isset( $params['addons'] ) ) {
			$payload['addons'] = [];
		}

		$evaluation = $this->engine->evaluate( $payload );
		if ( empty( $evaluation['valid'] ) ) {
			return new WP_REST_Response( $evaluation, (int) $evaluation['http_status'] );
		}

		$pdf        = Quote_Pdf::render( $evaluation );
		$van_slug   = strtolower( (string) $evaluation['canonical']['van_size'] );
		$short_hash = substr( (string) $evaluation['config_hash'], 0, 8 );
		$filename   = sprintf( 'wycena-moduvan-%s-%s.pdf', $van_slug, $short_hash );

		return new WP_REST_Response(
			$pdf,
			200,
			[
				'Content-Type'        => 'application/pdf',
				'Content-Disposition' => 'attachment; filename="' . $filename . '"',
				'Cache-Control'       => 'no-store',
			]
		);
	}

	/**
	 * Output raw binary PDF instead of JSON-encoding it inside WP REST Server.
	 *
	 * @param bool             $served  Whether request was already served.
	 * @param WP_REST_Response $result  Response object.
	 */
	public function serve_binary_pdf( bool $served, $result, $request, $server ): bool {
		if ( $served || ! $result instanceof WP_REST_Response ) {
			return $served;
		}

		$headers      = $result->get_headers();
		$content_type = (string) ( $headers['Content-Type'] ?? '' );
		if ( 'application/pdf' !== $content_type ) {
			return $served;
		}

		echo (string) $result->get_data();
		return true;
	}

	/**
	 * Safely decode JSON body or fallback to request params.
	 *
	 * @return array<string, mixed>
	 */
	private function extract_payload( WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		if ( is_array( $json ) && [] !== $json ) {
			return $json;
		}

		$params = $request->get_params();
		return is_array( $params ) ? $params : [];
	}
}
