<?php
/**
 * Plugin Name:       ModuVan Core
 * Plugin URI:        https://moduvan.local
 * Description:       Rdzeń funkcjonalny ModuVan: konfigurator 3D, wyceny, rezerwacje, realizacje z mapą i integracje demo.
 * Version:           0.3.0
 * Requires at least: 6.5
 * Requires PHP:      8.3
 * Author:            Kacper Łamasz
 * Text Domain:       moduvan-core
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MODUVAN_CORE_VERSION', '0.3.0' );
define( 'MODUVAN_CORE_PATH', plugin_dir_path( __FILE__ ) );
define( 'MODUVAN_CORE_URL', plugin_dir_url( __FILE__ ) );

require_once MODUVAN_CORE_PATH . 'includes/class-mailpit-smtp.php';
require_once MODUVAN_CORE_PATH . 'includes/class-demo-guards.php';
require_once MODUVAN_CORE_PATH . 'includes/class-health-endpoint.php';
require_once MODUVAN_CORE_PATH . 'includes/pdf/class-quote-pdf.php';
require_once MODUVAN_CORE_PATH . 'includes/configurator/class-catalog.php';
require_once MODUVAN_CORE_PATH . 'includes/configurator/class-configurator-engine.php';
require_once MODUVAN_CORE_PATH . 'includes/configurator/class-woocommerce-integration.php';
require_once MODUVAN_CORE_PATH . 'includes/configurator/class-rest-controller.php';
require_once MODUVAN_CORE_PATH . 'includes/configurator/class-shortcode.php';
require_once MODUVAN_CORE_PATH . 'includes/shop/class-area-calculator.php';
require_once MODUVAN_CORE_PATH . 'includes/shop/class-omnibus-price.php';
require_once MODUVAN_CORE_PATH . 'includes/shop/class-mixed-cart-shipping.php';
require_once MODUVAN_CORE_PATH . 'includes/shop/class-shop-ux.php';
require_once MODUVAN_CORE_PATH . 'includes/shop/class-cart-ux.php';
require_once MODUVAN_CORE_PATH . 'includes/shop/class-order-received-ux.php';
require_once MODUVAN_CORE_PATH . 'includes/integrations/class-brevo-newsletter.php';
require_once MODUVAN_CORE_PATH . 'includes/integrations/class-order-webhook.php';
require_once MODUVAN_CORE_PATH . 'includes/b2b/class-nip-validator.php';
require_once MODUVAN_CORE_PATH . 'includes/b2b/class-b2b-checkout.php';
require_once MODUVAN_CORE_PATH . 'includes/b2b/class-b2b-pricing.php';
require_once MODUVAN_CORE_PATH . 'includes/b2b/class-b2b-quote-form.php';
require_once MODUVAN_CORE_PATH . 'includes/payments/class-stripe-sandbox-bridge.php';
require_once MODUVAN_CORE_PATH . 'includes/bookings/class-booking-rules.php';
require_once MODUVAN_CORE_PATH . 'includes/bookings/class-bookings-manager.php';
require_once MODUVAN_CORE_PATH . 'includes/projects/class-project-rules.php';
require_once MODUVAN_CORE_PATH . 'includes/projects/class-realizacja-cpt.php';
require_once MODUVAN_CORE_PATH . 'includes/seo/class-schema-markup.php';
require_once MODUVAN_CORE_PATH . 'includes/seo/class-consent-and-ga4.php';
require_once MODUVAN_CORE_PATH . 'includes/frontend/class-home-shortcode.php';
require_once MODUVAN_CORE_PATH . 'includes/frontend/class-contact-rules.php';
require_once MODUVAN_CORE_PATH . 'includes/frontend/class-contact-shortcode.php';
require_once MODUVAN_CORE_PATH . 'includes/class-plugin.php';

add_action( 'plugins_loaded', static function (): void {
	\ModuVanCore\Plugin::instance()->init();
} );
