<?php
/**
 * Main plugin bootstrap.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore;

use ModuVanCore\B2B\B2B_Checkout;
use ModuVanCore\B2B\B2B_Quote_Form;
use ModuVanCore\Bookings\Bookings_Manager;
use ModuVanCore\Configurator\Catalog;
use ModuVanCore\Configurator\Configurator_Engine;
use ModuVanCore\Configurator\Rest_Controller;
use ModuVanCore\Configurator\Shortcode;
use ModuVanCore\Configurator\WooCommerce_Integration;
use ModuVanCore\Frontend\Contact_Shortcode;
use ModuVanCore\Frontend\Home_Shortcode;
use ModuVanCore\Integrations\Brevo_Newsletter;
use ModuVanCore\Integrations\Order_Webhook;
use ModuVanCore\Payments\Stripe_Sandbox_Bridge;
use ModuVanCore\Projects\Realizacja_Cpt;
use ModuVanCore\Seo\Consent_And_Ga4;
use ModuVanCore\Seo\Schema_Markup;
use ModuVanCore\Shop\Area_Calculator;
use ModuVanCore\Shop\Cart_Ux;
use ModuVanCore\Shop\Mixed_Cart_Shipping;
use ModuVanCore\Shop\Omnibus_Price;
use ModuVanCore\Shop\Order_Received_Ux;
use ModuVanCore\Shop\Shop_Ux;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates ModuVan Core modules.
 */
final class Plugin {

	private static ?self $instance = null;

	private bool $initialized = false;

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register all plugin components and assets.
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		( new Mailpit_Smtp() )->register();
		( new Demo_Guards() )->register();
		( new Health_Endpoint() )->register();

		$catalog = new Catalog();
		$engine  = new Configurator_Engine( $catalog );
		$woo     = new WooCommerce_Integration( $engine );

		$woo->register();
		( new Rest_Controller( $catalog, $engine, $woo ) )->register();
		( new Shortcode( $catalog, $engine ) )->register();

		( new Area_Calculator() )->register();
		( new Omnibus_Price() )->register();
		( new Mixed_Cart_Shipping() )->register();
		( new Shop_Ux() )->register();
		( new Cart_Ux() )->register();
		( new Order_Received_Ux() )->register();

		( new B2B_Checkout() )->register();
		( new B2B_Quote_Form( $catalog, $engine, new Brevo_Newsletter() ) )->register();
		( new Order_Webhook() )->register();
		( new Stripe_Sandbox_Bridge() )->register();

		( new Bookings_Manager() )->register();
		( new Realizacja_Cpt() )->register();
		( new Schema_Markup() )->register();
		( new Consent_And_Ga4() )->register();
		( new Home_Shortcode() )->register();
		( new Contact_Shortcode() )->register();

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	public function enqueue_assets(): void {
		global $post;
		$content = is_object( $post ) && isset( $post->post_content ) ? (string) $post->post_content : '';

		$css_file = MODUVAN_CORE_PATH . 'assets/css/moduvan-core.css';
		$css_ver  = file_exists( $css_file ) ? (string) filemtime( $css_file ) : MODUVAN_CORE_VERSION;
		wp_enqueue_style( 'moduvan-core', MODUVAN_CORE_URL . 'assets/css/moduvan-core.css', [], $css_ver );

		$rest_root = esc_url_raw( rest_url( 'moduvan/v1' ) );

		$shop_js = MODUVAN_CORE_PATH . 'assets/js/shop-enhancements.js';
		if ( file_exists( $shop_js ) ) {
			wp_enqueue_script( 'moduvan-shop-enhancements', MODUVAN_CORE_URL . 'assets/js/shop-enhancements.js', [], (string) filemtime( $shop_js ), true );
			wp_add_inline_script(
				'moduvan-shop-enhancements',
				'window.moduvanShopConfig = ' . wp_json_encode( [ 'restRoot' => $rest_root ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ';',
				'before'
			);
		}

		$consent_js = MODUVAN_CORE_PATH . 'assets/js/consent-ga4.js';
		if ( file_exists( $consent_js ) ) {
			wp_enqueue_script( 'moduvan-consent-ga4', MODUVAN_CORE_URL . 'assets/js/consent-ga4.js', [], (string) filemtime( $consent_js ), true );
			wp_add_inline_script(
				'moduvan-consent-ga4',
				'window.moduvanGa4Config = ' . wp_json_encode(
					[
						'ga4Id' => trim( (string) ( getenv( 'MODUVAN_GA4_ID' ) ?: '' ) ),
					],
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				) . ';',
				'before'
			);
		}

		$motion_js = MODUVAN_CORE_PATH . 'assets/js/ui-motion.js';
		if ( file_exists( $motion_js ) ) {
			wp_enqueue_script( 'moduvan-ui-motion', MODUVAN_CORE_URL . 'assets/js/ui-motion.js', [], (string) filemtime( $motion_js ), true );
			wp_add_inline_script(
				'moduvan-ui-motion',
				'window.moduvanMotionConfig = ' . wp_json_encode( [ 'restRoot' => $rest_root ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ';',
				'before'
			);
		}

		if ( has_shortcode( $content, 'moduvan_measurement_booking' ) || has_shortcode( $content, 'moduvan_workshops' ) ) {
			$bookings_js = MODUVAN_CORE_PATH . 'assets/js/bookings.js';
			if ( file_exists( $bookings_js ) ) {
				wp_enqueue_script( 'moduvan-bookings', MODUVAN_CORE_URL . 'assets/js/bookings.js', [], (string) filemtime( $bookings_js ), true );
				wp_add_inline_script(
					'moduvan-bookings',
					'window.moduvanBookingsConfig = ' . wp_json_encode(
						[
							'restRoot'      => $rest_root,
							'numberFlowUrl' => MODUVAN_CORE_URL . 'assets/vendor/number-flow.module.js',
						],
						JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
					) . ';',
					'before'
				);
			}
		}

		if ( has_shortcode( $content, 'moduvan_realizacje_map' ) ) {
			$leaflet_css = MODUVAN_CORE_PATH . 'assets/vendor/leaflet/leaflet.css';
			$leaflet_js  = MODUVAN_CORE_PATH . 'assets/vendor/leaflet/leaflet.js';
			$map_js      = MODUVAN_CORE_PATH . 'assets/js/realizacje-map.js';

			if ( file_exists( $leaflet_css ) && file_exists( $leaflet_js ) ) {
				wp_enqueue_style( 'moduvan-leaflet', MODUVAN_CORE_URL . 'assets/vendor/leaflet/leaflet.css', [], '1.9.4' );
				wp_enqueue_script( 'moduvan-leaflet', MODUVAN_CORE_URL . 'assets/vendor/leaflet/leaflet.js', [], '1.9.4', true );
			}
			if ( file_exists( $map_js ) ) {
				wp_enqueue_script( 'moduvan-realizacje-map', MODUVAN_CORE_URL . 'assets/js/realizacje-map.js', [ 'moduvan-leaflet' ], (string) filemtime( $map_js ), true );
				wp_add_inline_script(
					'moduvan-realizacje-map',
					'window.moduvanMapConfig = ' . wp_json_encode( [ 'restRoot' => $rest_root ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ';',
					'before'
				);
			}
		}
	}
}
