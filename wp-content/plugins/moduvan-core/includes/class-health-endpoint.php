<?php
/**
 * REST API health endpoint for smoke checks.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore;

use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes GET /wp-json/moduvan/v1/health.
 */
final class Health_Endpoint {

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/health',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_health' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_health(): WP_REST_Response {
		global $wp_version;

		$theme              = wp_get_theme();
		$woocommerce_active = class_exists( 'WooCommerce' );

		return new WP_REST_Response(
			[
				'status'                 => 'ok',
				'plugin_version'         => MODUVAN_CORE_VERSION,
				'wp_version'             => $wp_version,
				'php_version'            => PHP_VERSION,
				'theme'                  => $theme->get_stylesheet(),
				'woocommerce_active'     => $woocommerce_active,
				'demo_mode'              => $this->is_demo_mode(),
				'classic_checkout_ready' => $this->is_classic_checkout_ready( $woocommerce_active ),
				'configurator_stage'     => 3,
				'acf_active'             => function_exists( 'acf_add_local_field_group' ),
			],
			200
		);
	}

	private function is_demo_mode(): bool {
		if ( defined( 'MODUVAN_DEMO_MODE' ) && MODUVAN_DEMO_MODE ) {
			return true;
		}

		return getenv( 'MODUVAN_DEMO_MODE' ) === '1';
	}

	private function is_classic_checkout_ready( bool $woocommerce_active ): bool {
		if ( ! $woocommerce_active || ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}

		$checkout_page_id = wc_get_page_id( 'checkout' );
		if ( $checkout_page_id <= 0 ) {
			return false;
		}

		$content = (string) get_post_field( 'post_content', $checkout_page_id );

		return str_contains( $content, '[woocommerce_checkout]' )
			&& ! str_contains( $content, 'wp:woocommerce/checkout' );
	}
}
