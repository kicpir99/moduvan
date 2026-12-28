<?php
/**
 * ModuVan Child Theme functions and definitions.
 *
 * @package moduvan-child
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'after_setup_theme', function (): void {
	add_theme_support( 'woocommerce' );
	add_theme_support( 'wc-product-gallery-zoom' );
	add_theme_support( 'wc-product-gallery-lightbox' );
	add_theme_support( 'wc-product-gallery-slider' );
} );

add_action( 'wp_enqueue_scripts', function (): void {
	wp_enqueue_style(
		'moduvan-google-fonts',
		'https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500;12..96,600;12..96,700&family=JetBrains+Mono:wght@400;500;600&family=Source+Sans+3:wght@400;500;600;700&display=swap',
		[],
		null
	);

	$style_path = get_stylesheet_directory() . '/style.css';
	$version    = file_exists( $style_path ) ? (string) filemtime( $style_path ) : '0.3.0';

	wp_enqueue_style(
		'moduvan-child-style',
		get_stylesheet_uri(),
		[ 'kadence-global', 'moduvan-google-fonts' ],
		$version
	);
}, 20 );

add_filter( 'wp_resource_hints', function ( array $urls, string $relation_type ): array {
	if ( 'preconnect' === $relation_type ) {
		$urls[] = 'https://fonts.googleapis.com';
		$urls[] = [
			'href'        => 'https://fonts.gstatic.com',
			'crossorigin' => 'anonymous',
		];
	}
	return $urls;
}, 10, 2 );

/**
 * Render custom compact SVG architectural mark for ModuVan.
 */
function moduvan_brand_svg( bool $on_dark = true ): string {
	$frame_color  = $on_dark ? '#F2EFE9' : '#141917';
	$plywood      = '#D6B98C';
	$copper       = $on_dark ? '#E99559' : '#A64A20';

	return '<svg class="mv-brand__mark" width="28" height="28" viewBox="0 0 28 28" fill="none" aria-hidden="true">'
		. '<rect x="2.5" y="4.5" width="23" height="19" rx="3" stroke="' . esc_attr( $frame_color ) . '" stroke-width="1.75"/>'
		. '<path d="M2.5 16.5H16.5V23.5" stroke="' . esc_attr( $plywood ) . '" stroke-width="1.75" stroke-linecap="round"/>'
		. '<path d="M16.5 11H25.5" stroke="' . esc_attr( $frame_color ) . '" stroke-width="1.75" stroke-linecap="round"/>'
		. '<circle cx="8" cy="11" r="1.75" fill="' . esc_attr( $copper ) . '"/>'
		. '</svg>';
}

/**
 * Replace Kadence plain text branding with compact SVG logo + wordmark.
 */
function moduvan_render_site_branding(): void {
	?>
	<div class="site-branding branding-layout-standard">
		<a class="brand mv-brand" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home" aria-label="ModuVan - strona główna">
			<?php echo moduvan_brand_svg( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<span class="mv-brand__wordmark">Modu<span class="mv-brand__wordmark-accent">Van</span></span>
		</a>
	</div>
	<?php
}

/**
 * Render cart count badge markup for WooCommerce fragments and menu item.
 */
function moduvan_cart_count_badge_html(): string {
	$count = 0;
	if ( function_exists( 'WC' ) && WC()->cart ) {
		$count = (int) WC()->cart->get_cart_contents_count();
	}

	return '<span class="mv-cart-count' . ( $count > 0 ? ' has-items' : '' ) . '" data-mv-cart-count>' . esc_html( (string) $count ) . '</span>';
}

/**
 * Check if a menu item points to the WooCommerce cart.
 */
function moduvan_is_cart_menu_item( WP_Post $item ): bool {
	if ( 'Koszyk' === trim( (string) $item->title ) ) {
		return true;
	}

	if ( function_exists( 'wc_get_page_id' ) ) {
		$cart_id = (int) wc_get_page_id( 'cart' );
		if ( $cart_id > 0 && (int) $item->object_id === $cart_id ) {
			return true;
		}
	}

	return false;
}

add_filter( 'nav_menu_link_attributes', function ( array $atts, WP_Post $item, stdClass $args ): array {
	if ( moduvan_is_cart_menu_item( $item ) ) {
		$existing     = isset( $atts['class'] ) ? (string) $atts['class'] . ' ' : '';
		$atts['class'] = trim( $existing . 'mv-nav-cart-link' );
	}
	return $atts;
}, 10, 3 );

add_filter( 'nav_menu_item_title', function ( string $title, WP_Post $item, stdClass $args, int $depth ): string {
	if ( 0 !== $depth || ! moduvan_is_cart_menu_item( $item ) ) {
		return $title;
	}

	$cart_svg = '<svg class="mv-nav-cart-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2.5 3.5h3l2.2 11.2a1.5 1.5 0 0 0 1.5 1.2h9.4a1.5 1.5 0 0 0 1.4-1.1L22 7.5H6.2"/></svg>';

	return $cart_svg . '<span class="mv-nav-cart-label">' . esc_html( $title ) . '</span>' . moduvan_cart_count_badge_html();
}, 10, 4 );

add_filter( 'woocommerce_add_to_cart_fragments', function ( array $fragments ): array {
	$fragments['span.mv-cart-count'] = moduvan_cart_count_badge_html();
	return $fragments;
} );

/**
 * Render compact cart shortcut icon with live counter next to the mobile hamburger toggle.
 */
function moduvan_render_mobile_header_cart(): void {
	if ( ! function_exists( 'wc_get_cart_url' ) ) {
		return;
	}

	$cart_url = wc_get_cart_url();
	?>
	<a class="mv-mobile-header-cart" href="<?php echo esc_url( $cart_url ); ?>" aria-label="Przejdź do koszyka">
		<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
			<circle cx="9" cy="20" r="1.5"/>
			<circle cx="18" cy="20" r="1.5"/>
			<path d="M2.5 3.5h3l2.2 11.2a1.5 1.5 0 0 0 1.5 1.2h9.4a1.5 1.5 0 0 0 1.4-1.1L22 7.5H6.2"/>
		</svg>
		<?php echo moduvan_cart_count_badge_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</a>
	<?php
}

add_action( 'init', function (): void {
	if ( has_action( 'kadence_site_branding', 'Kadence\site_branding' ) ) {
		remove_action( 'kadence_site_branding', 'Kadence\site_branding' );
	}
	add_action( 'kadence_site_branding', 'moduvan_render_site_branding', 10 );
	remove_action( 'kadence_mobile_site_branding', 'Kadence\mobile_site_branding' );
	add_action( 'kadence_mobile_site_branding', 'moduvan_render_site_branding', 10 );
	add_action( 'kadence_navigation_popup_toggle', 'moduvan_render_mobile_header_cart', 5 );

	if ( has_action( 'kadence_footer', 'Kadence\footer_markup' ) ) {
		remove_action( 'kadence_footer', 'Kadence\footer_markup' );
	}
	add_action( 'kadence_footer', 'moduvan_render_footer', 10 );
}, 20 );

/**
 * Suppress Kadence duplicate page title on custom ModuVan app pages.
 */
function moduvan_is_app_page(): bool {
	return is_front_page() || is_singular( 'realizacja' ) || is_page( [ 'konfigurator', 'warsztaty', 'rezerwacja', 'realizacje', 'wycena-b2b', 'kontakt' ] );
}

add_action( 'wp', function (): void {
	if ( moduvan_is_app_page() ) {
		remove_action( 'kadence_entry_header', 'Kadence\kadence_entry_header', 10 );
		remove_action( 'kadence_hero_header', 'Kadence\hero_title', 10 );
	}
}, 20 );

add_filter( 'body_class', function ( array $classes ): array {
	if ( moduvan_is_app_page() ) {
		$classes[] = 'mv-app-page';
	}
	if ( is_front_page() || is_singular( 'realizacja' ) || is_page( [ 'warsztaty', 'rezerwacja', 'realizacje', 'wycena-b2b', 'kontakt' ] ) ) {
		$classes[] = 'mv-has-hero';
	}
	if ( function_exists( 'is_woocommerce' ) && ( is_woocommerce() || is_cart() || is_checkout() ) ) {
		$classes[] = 'mv-shop-page';
	}
	return $classes;
} );

/**
 * Render clean 3-column ModuVan footer without default Kadence theme credits.
 */
function moduvan_render_footer(): void {
	?>
	<footer id="colophon" class="site-footer mv-footer" role="contentinfo">
		<div class="mv-footer__inner">
			<div class="mv-footer__col">
				<a class="mv-brand mv-brand--footer" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home">
					<?php echo moduvan_brand_svg( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span class="mv-brand__wordmark">Modu<span class="mv-brand__wordmark-accent">Van</span></span>
				</a>
				<p class="mv-footer__desc">Modułowe zabudowy kamperów ze sklejki brzozowej CNC i laminatu HPL. Projektowane w Polsce pod popularne furgony L1 i L2.</p>
			</div>

			<div class="mv-footer__col">
				<h2 class="mv-footer__heading">Moduły i oferta</h2>
				<ul class="mv-footer__links">
					<li><a href="<?php echo esc_url( home_url( '/konfigurator/' ) ); ?>">Konfigurator 3D</a></li>
					<li><a href="<?php echo esc_url( home_url( '/sklep/' ) ); ?>">Sklep z modułami</a></li>
					<li><a href="<?php echo esc_url( home_url( '/warsztaty/' ) ); ?>">Warsztaty budowy kampera</a></li>
					<li><a href="<?php echo esc_url( home_url( '/rezerwacja/' ) ); ?>">Rezerwacja pomiaru vana</a></li>
					<li><a href="<?php echo esc_url( home_url( '/realizacje/' ) ); ?>">Realizacje i mapa</a></li>
					<li><a href="<?php echo esc_url( home_url( '/wycena-b2b/' ) ); ?>">Wycena B2B i floty</a></li>
				</ul>
			</div>

			<div class="mv-footer__col">
				<h2 class="mv-footer__heading">Pracownia i kontakt</h2>
				<p class="mv-footer__meta">ul. Przykładowa 12, 30-001 Kraków<br>Pon.–Pt. 8:00–16:00</p>
				<p class="mv-footer__meta">
					<a href="<?php echo esc_url( home_url( '/kontakt/' ) ); ?>">Formularz kontaktowy</a><br>
					<span>kontakt@moduvan.example</span>
				</p>
				<button type="button" class="mv-footer__consent-btn" data-mv-open-consent>Ustawienia cookies</button>
			</div>
		</div>
		<div class="mv-footer__bottom">
			<span>&copy; <?php echo esc_html( gmdate( 'Y' ) ); ?> ModuVan — Pracownia modułowych zabudów kamperów.</span>
			<span><a href="<?php echo esc_url( home_url( '/polityka-prywatnosci/' ) ); ?>">Polityka prywatności</a></span>
		</div>
	</footer>
	<?php
}

/**
 * Check whether the site is running in public demonstration mode.
 */
function moduvan_is_demo_mode(): bool {
	if ( defined( 'MODUVAN_DEMO_MODE' ) && MODUVAN_DEMO_MODE ) {
		return true;
	}

	return getenv( 'MODUVAN_DEMO_MODE' ) === '1';
}

add_action( 'wp_body_open', function (): void {
	if ( ! moduvan_is_demo_mode() ) {
		return;
	}
	?>
	<div class="moduvan-demo-banner" role="region" aria-label="Informacja o trybie demonstracyjnym">
		<div class="moduvan-demo-banner__inner">
			<span class="moduvan-demo-banner__badge">Demo</span>
			<span>Projekt pokazowy — sklep demonstracyjny (płatności testowe Stripe, brak realnej wysyłki)</span>
		</div>
	</div>
	<?php
}, 5 );
