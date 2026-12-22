<?php
/**
 * Cookie/RODO consent banner and consent-gated GA4 event bridge.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the RODO/cookie preference banner and exposes GA4 config to frontend JS.
 */
final class Consent_And_Ga4 {

	public function register(): void {
		add_action( 'wp_footer', [ $this, 'render_cookie_banner' ] );
	}

	public function render_cookie_banner(): void {
		?>
		<aside class="mv-cookie-banner" data-mv-cookie-banner role="region" aria-label="Zgody cookies i prywatność" hidden>
			<div class="mv-cookie-banner__inner">
				<div class="mv-cookie-banner__text">
					<strong>Ustawienia prywatności (RODO)</strong>
					<p>Używamy niezbędnych ciasteczek sesji koszyka WooCommerce. Opcjonalne zdarzenia analityczne GA4 uruchamiamy wyłącznie po Twojej zgodzie.</p>
				</div>
				<div class="mv-cookie-banner__actions">
					<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-consent-reject>Tylko niezbędne</button>
					<button type="button" class="mv-btn mv-btn--primary mv-btn--sm" data-mv-consent-accept>Akceptuję analitykę (GA4)</button>
				</div>
			</div>
		</aside>
		<?php
	}
}
