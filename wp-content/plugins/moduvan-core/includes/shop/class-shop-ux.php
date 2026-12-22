<?php
/**
 * Shop archive navigation, logistics badges, configurator redirect CTA, and product meta strip.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Shop;

use ModuVanCore\Configurator\WooCommerce_Integration;
use WC_Product;
use WP_Term;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enhances WooCommerce shop archive and single product UX for ModuVan.
 */
final class Shop_Ux {

	public function register(): void {
		add_filter( 'loop_shop_columns', [ $this, 'filter_shop_columns' ] );
		add_filter( 'loop_shop_per_page', [ $this, 'filter_shop_per_page' ] );
		add_filter( 'single_product_archive_thumbnail_size', [ $this, 'filter_archive_thumbnail_size' ] );
		add_filter( 'woocommerce_gallery_thumbnail_size', [ $this, 'filter_gallery_thumbnail_size' ] );
		add_action( 'woocommerce_before_shop_loop', [ $this, 'render_shop_category_bar' ], 12 );
		add_action( 'woocommerce_shop_loop_item_title', [ $this, 'render_loop_product_badge' ], 8 );
		add_filter( 'woocommerce_get_price_html', [ $this, 'prefix_configurator_price' ], 15, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', [ $this, 'filter_loop_add_to_cart_text' ], 15, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_link', [ $this, 'replace_configurator_loop_cta' ], 15, 2 );
		add_filter( 'woocommerce_post_class', [ $this, 'add_configurator_product_class' ], 15, 2 );
		add_action( 'woocommerce_before_single_product_summary', [ $this, 'open_product_hero_grid' ], 1 );
		add_action( 'woocommerce_before_single_product_summary', [ $this, 'open_product_media_col' ], 5 );
		add_action( 'woocommerce_before_single_product_summary', [ $this, 'render_single_product_meta_strip' ], 25 );
		add_action( 'woocommerce_before_single_product_summary', [ $this, 'close_product_media_col' ], 30 );
		add_action( 'woocommerce_after_single_product_summary', [ $this, 'close_product_hero_grid' ], 1 );
		add_action( 'woocommerce_single_product_summary', [ $this, 'prepare_single_configurator_summary' ], 25 );
		add_action( 'woocommerce_single_product_summary', [ $this, 'render_configurator_redirect_box' ], 29 );
		add_action( 'woocommerce_after_add_to_cart_form', [ $this, 'render_voucher_workshops_cta' ], 12 );
		add_filter( 'woocommerce_output_related_products_args', [ $this, 'filter_related_products_args' ], 30 );
		add_filter( 'woocommerce_related_products', [ $this, 'ensure_three_related_products' ], 20, 3 );
	}

	public function filter_shop_columns(): int {
		return 3;
	}

	public function filter_shop_per_page(): int {
		return 12;
	}

	/**
	 * Use uncropped medium_large WebP thumbnails for crisp 4:3 shop archive cards.
	 */
	public function filter_archive_thumbnail_size(): string {
		return 'medium_large';
	}

	/**
	 * Use uncropped proportional thumbnails in single-product gallery so photos are never clipped to 100x100 squares.
	 */
	public function filter_gallery_thumbnail_size(): string {
		return 'medium_large';
	}

	public function render_shop_category_bar(): void {
		if ( ! function_exists( 'is_shop' ) || ( ! is_shop() && ! is_product_category() && ! is_product_tag() ) ) {
			return;
		}

		$shop_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/sklep/' );
		$counts   = wp_count_posts( 'product' );
		$total    = isset( $counts->publish ) ? (int) $counts->publish : 0;

		$ordered_slugs = [ 'zabudowy-modulowe', 'akcesoria', 'warsztaty' ];
		$terms         = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
			]
		);

		$by_slug = [];
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( $term instanceof WP_Term && 'uncategorized' !== $term->slug ) {
					$by_slug[ $term->slug ] = $term;
				}
			}
		}

		$current_cat_id = is_product_category() ? (int) get_queried_object_id() : 0;
		$is_all_active  = is_shop() && 0 === $current_cat_id;
		?>
		<div class="mv-shop-bar" role="navigation" aria-label="Kategorie produktów ModuVan">
			<div class="mv-shop-cats">
				<a class="mv-shop-cat-pill <?php echo $is_all_active ? 'is-active' : ''; ?>" href="<?php echo esc_url( $shop_url ); ?>"<?php echo $is_all_active ? ' aria-current="page"' : ''; ?>>
					Wszystkie <span class="mv-shop-cat-pill__count mv-mono"><?php echo esc_html( (string) $total ); ?></span>
				</a>
				<?php foreach ( $ordered_slugs as $slug ) : ?>
					<?php
					if ( ! isset( $by_slug[ $slug ] ) ) {
						continue;
					}
					$term      = $by_slug[ $slug ];
					$term_link = get_term_link( $term );
					if ( is_wp_error( $term_link ) ) {
						continue;
					}
					$active = ( (int) $term->term_id === $current_cat_id );
					?>
					<a class="mv-shop-cat-pill <?php echo $active ? 'is-active' : ''; ?>" href="<?php echo esc_url( $term_link ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
						<?php echo esc_html( $term->name ); ?>
						<span class="mv-shop-cat-pill__count mv-mono"><?php echo esc_html( (string) $term->count ); ?></span>
					</a>
				<?php endforeach; ?>
			</div>
			<div class="mv-shop-bar__cta">
				<a class="mv-shop-bar__config-link" href="<?php echo esc_url( home_url( '/konfigurator/' ) ); ?>">
					<span>Zaprojektuj zestaw w Konfiguratorze 3D</span>
					<span aria-hidden="true">&rarr;</span>
				</a>
			</div>
		</div>
		<?php
	}

	public function render_loop_product_badge(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$label = $this->resolve_product_badge_label( $product );
		if ( '' === $label ) {
			return;
		}

		echo '<span class="mv-prod-badge">' . esc_html( $label ) . '</span>';
	}

	public function prefix_configurator_price( string $price_html, $product ): string {
		if ( ! $product instanceof WC_Product || WooCommerce_Integration::CONFIG_PRODUCT_SKU !== $product->get_sku() ) {
			return $price_html;
		}

		if ( '' === trim( $price_html ) || str_contains( $price_html, 'mv-price-from' ) ) {
			return $price_html;
		}

		return '<span class="mv-price-from">Od </span>' . $price_html;
	}

	public function filter_loop_add_to_cart_text( string $text, $product ): string {
		if ( ! $product instanceof WC_Product ) {
			return $text;
		}

		if ( $product->is_type( 'variable' ) ) {
			return 'Wybierz wariant';
		}

		$pack_area = (float) get_post_meta( $product->get_id(), Area_Calculator::META_PACK_AREA_M2, true );
		if ( $pack_area > 0 ) {
			return 'Oblicz liczbę paczek';
		}

		if ( WooCommerce_Integration::CONFIG_PRODUCT_SKU === $product->get_sku() ) {
			return 'Skonfiguruj zestaw';
		}

		return $text;
	}

	public function replace_configurator_loop_cta( string $html, $product ): string {
		if ( ! $product instanceof WC_Product ) {
			return $html;
		}

		if ( WooCommerce_Integration::CONFIG_PRODUCT_SKU === $product->get_sku() ) {
			return sprintf(
				'<a href="%s" class="button mv-btn-config-link">Skonfiguruj zestaw &rarr;</a>',
				esc_url( home_url( '/konfigurator/' ) )
			);
		}

		$pack_area = (float) get_post_meta( $product->get_id(), Area_Calculator::META_PACK_AREA_M2, true );
		if ( $pack_area > 0 ) {
			return sprintf(
				'<a href="%s" class="button mv-btn-config-link">Oblicz liczbę paczek</a>',
				esc_url( $product->get_permalink() )
			);
		}

		return $html;
	}

	/**
	 * @param array<int, string> $classes Post classes.
	 * @return array<int, string>
	 */
	public function add_configurator_product_class( array $classes, $product ): array {
		if ( $product instanceof WC_Product && WooCommerce_Integration::CONFIG_PRODUCT_SKU === $product->get_sku() ) {
			$classes[] = 'mv-is-config-product';
		}

		return $classes;
	}

	public function open_product_hero_grid(): void {
		echo '<div class="mv-product-hero-grid">';
	}

	public function open_product_media_col(): void {
		echo '<div class="mv-product-media-col">';
	}

	public function close_product_media_col(): void {
		echo '</div>';
	}

	public function close_product_hero_grid(): void {
		echo '</div>';
	}

	/**
	 * Lock related products grid to 3 columns / 3 items to match our 3-column shop grid.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public function filter_related_products_args( array $args ): array {
		$args['posts_per_page'] = 3;
		$args['columns']        = 3;
		return $args;
	}

	/**
	 * Ensure every single product page displays 3 curated complementary products (no 0/2/4-card gaps).
	 *
	 * @param array<int, int>      $related_posts
	 * @param int                  $product_id
	 * @param array<string, mixed> $args
	 * @return array<int, int>
	 */
	public function ensure_three_related_products( array $related_posts, int $product_id, array $args ): array {
		$current_product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$current_sku     = $current_product instanceof WC_Product ? (string) $current_product->get_sku() : '';

		$curated_map = [
			'MV-CONFIG-SET'       => [ 'MV-MATTRESS-VAR', 'MV-INSUL-MAT', 'MV-POWER-12V' ],
			'MV-MOD-KITCHEN-COMP' => [ 'MV-SYNC-WATER-03', 'MV-SYNC-LED-04', 'MV-POWER-12V' ],
			'MV-SYNC-TABLE-01'    => [ 'MV-SYNC-RAIL-02', 'MV-ACC-HOOKS', 'MV-MOD-KITCHEN-COMP' ],
			'MV-MATTRESS-VAR'     => [ 'MV-CONFIG-SET', 'MV-THERMAL-SHADES', 'MV-INSUL-MAT' ],
			'MV-THERMAL-SHADES'   => [ 'MV-INSUL-MAT', 'MV-MATTRESS-VAR', 'MV-SYNC-LED-04' ],
			'MV-POWER-12V'        => [ 'MV-SYNC-LED-04', 'MV-MOD-KITCHEN-COMP', 'MV-CONFIG-SET' ],
			'MV-INSUL-MAT'        => [ 'MV-THERMAL-SHADES', 'MV-SYNC-RAIL-02', 'MV-ACC-HOOKS' ],
			'MV-ACC-HOOKS'        => [ 'MV-SYNC-RAIL-02', 'MV-SYNC-TABLE-01', 'MV-MOD-KITCHEN-COMP' ],
			'MV-SYNC-RAIL-02'     => [ 'MV-ACC-HOOKS', 'MV-SYNC-TABLE-01', 'MV-CONFIG-SET' ],
			'MV-SYNC-WATER-03'    => [ 'MV-MOD-KITCHEN-COMP', 'MV-POWER-12V', 'MV-ACC-HOOKS' ],
			'MV-SYNC-LED-04'      => [ 'MV-POWER-12V', 'MV-MOD-KITCHEN-COMP', 'MV-CONFIG-SET' ],
			'MV-VOUCHER-WORKSHOP' => [ 'MV-INSUL-MAT', 'MV-ACC-HOOKS', 'MV-MOD-KITCHEN-COMP' ],
		];

		$picked = [];
		if ( '' !== $current_sku && isset( $curated_map[ $current_sku ] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
			foreach ( $curated_map[ $current_sku ] as $target_sku ) {
				$cid = (int) wc_get_product_id_by_sku( $target_sku );
				if ( $cid > 0 && $cid !== $product_id && 'publish' === get_post_status( $cid ) ) {
					$picked[] = $cid;
				}
			}
		}

		foreach ( $related_posts as $rid ) {
			$rid = (int) $rid;
			if ( $rid > 0 && $rid !== $product_id && ! in_array( $rid, $picked, true ) ) {
				$picked[] = $rid;
			}
		}

		$picked = array_values( array_unique( $picked ) );
		if ( count( $picked ) >= 3 ) {
			return array_slice( $picked, 0, 3 );
		}

		$exclude  = array_merge( [ $product_id ], $picked );
		$backfill = get_posts(
			[
				'post_type'           => 'product',
				'post_status'         => 'publish',
				'posts_per_page'      => 3 - count( $picked ),
				'post__not_in'        => $exclude,
				'orderby'             => 'menu_order',
				'order'               => 'ASC',
				'fields'              => 'ids',
				'ignore_sticky_posts' => true,
			]
		);

		return array_slice( array_merge( $picked, array_map( 'intval', $backfill ) ), 0, 3 );
	}

	public function prepare_single_configurator_summary(): void {
		global $product;
		if ( $product instanceof WC_Product && WooCommerce_Integration::CONFIG_PRODUCT_SKU === $product->get_sku() ) {
			remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );
		}
	}

	public function render_configurator_redirect_box(): void {
		global $product;
		if ( ! $product instanceof WC_Product || WooCommerce_Integration::CONFIG_PRODUCT_SKU !== $product->get_sku() ) {
			return;
		}
		?>
		<div class="mv-config-redirect-box">
			<p class="mv-config-redirect-box__text">
				Cena bazowa 4 200 zł dotyczy podstawowego zestawu L1 (stelaż łóżka ze sklejki). W konfiguratorze 3D dobierzesz rozmiar vana, moduły, wykończenie i instalacje — serwer wyliczy końcową cenę i masę.
			</p>
			<a class="mv-btn mv-btn--primary" href="<?php echo esc_url( home_url( '/konfigurator/' ) ); ?>">
				Skonfiguruj zestaw w 3D &rarr;
			</a>
		</div>
		<?php
	}

	public function render_voucher_workshops_cta(): void {
		global $product;
		if ( ! $product instanceof WC_Product || Mixed_Cart_Shipping::VOUCHER_SKU !== $product->get_sku() ) {
			return;
		}
		?>
		<div class="mv-voucher-workshops-cta">
			<p class="mv-voucher-workshops-cta__text">
				Voucher pokrywa jedno miejsce na dowolnej sobotniej edycji w pracowni w Krakowie.
			</p>
			<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( home_url( '/warsztaty/#terminy-warsztatow' ) ); ?>">
				Zobacz terminy warsztatów &rarr;
			</a>
		</div>
		<?php
	}

	public function render_single_product_meta_strip(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$rows = $this->resolve_product_specs_rows( $product );
		if ( [] === $rows ) {
			return;
		}
		?>
		<ul class="mv-product-meta-strip">
			<?php foreach ( $rows as $row ) : ?>
				<li><strong><?php echo esc_html( $row['label'] ); ?>:</strong> <?php echo esc_html( $row['value'] ); ?></li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	private function get_shipping_cost_label( string $option_key, float $fallback ): string {
		$instance_id = (int) get_option( $option_key, 0 );
		$cost        = $fallback;
		if ( $instance_id > 0 ) {
			$settings = get_option( 'woocommerce_flat_rate_' . $instance_id . '_settings', [] );
			if ( is_array( $settings ) && isset( $settings['cost'] ) && '' !== (string) $settings['cost'] ) {
				$cost = (float) str_replace( ',', '.', (string) $settings['cost'] );
			}
		}
		$has_decimals = abs( $cost - round( $cost ) ) > 0.001;
		return number_format( $cost, $has_decimals ? 2 : 0, ',', ' ' ) . ' zł';
	}

	/**
	 * Return accurate, product-specific metadata rows instead of repeating one generic block everywhere.
	 *
	 * @return array<int, array{label:string, value:string}>
	 */
	private function resolve_product_specs_rows( WC_Product $product ): array {
		$sku         = (string) $product->get_sku();
		$pack_area   = (float) get_post_meta( $product->get_id(), Area_Calculator::META_PACK_AREA_M2, true );
		$parcel_cost = $this->get_shipping_cost_label( Mixed_Cart_Shipping::OPT_PARCEL_ID, 25.0 );
		$pallet_cost = $this->get_shipping_cost_label( Mixed_Cart_Shipping::OPT_PALLET_ID, 290.0 );

		if ( $pack_area > 0 ) {
			$price_fmt = number_format( (float) $product->get_price(), 2, ',', ' ' );
			$area_fmt  = number_format( $pack_area, 1, ',', ' ' );
			return [
				[
					'label' => 'Opakowanie',
					'value' => sprintf( '%s zł za paczkę %s m² · kauczuk zamkniętokomórkowy 19 mm (samoprzylepny).', $price_fmt, $area_fmt ),
				],
				[
					'label' => 'Dostawa',
					'value' => sprintf( 'Kurier (%s) lub bezpłatny odbiór osobisty w pracowni w Krakowie.', $parcel_cost ),
				],
			];
		}

		if ( WooCommerce_Integration::CONFIG_PRODUCT_SKU === $sku ) {
			return [
				[
					'label' => 'Warianty bazowe',
					'value' => 'L1 (Trafic / Transporter) oraz L2H2 (Ducato / Boxer / Sprinter) · cena bazowa obejmuje stelaż łóżka L1 ze sklejki.',
				],
				[
					'label' => 'Logistyka',
					'value' => sprintf( 'Wysyłka na europalecie (%s) lub bezpłatny odbiór osobisty w pracowni w Krakowie (montaż w pracowni wyceniany osobno).', $pallet_cost ),
				],
			];
		}

		if ( 'MV-MATTRESS-VAR' === $sku ) {
			return [
				[
					'label' => 'Wymiary wariantów',
					'value' => 'L1: 185 × 105 cm · L2: 195 × 120 cm · pianka HR35 (10 cm), zdejmowany pokrowiec.',
				],
				[
					'label' => 'Dostawa',
					'value' => sprintf( 'Kurier (%s) lub bezpłatny odbiór osobisty w pracowni w Krakowie.', $parcel_cost ),
				],
			];
		}

		if ( 'MV-THERMAL-SHADES' === $sku ) {
			return [
				[
					'label' => 'Dopasowanie kabiny',
					'value' => 'L1: VW Transporter T5/T6/T6.1 (2003–2024), Renault Trafic III / Vivaro B (od 2014) · L2H2: Ducato X250/X290, Boxer II, Jumper II (od 2006), Sprinter W906/W907 (od 2006).',
				],
				[
					'label' => 'Dostawa',
					'value' => sprintf( 'Kurier (%s) lub bezpłatny odbiór osobisty w pracowni w Krakowie.', $parcel_cost ),
				],
			];
		}

		if ( $product->is_virtual() || 'MV-VOUCHER-WORKSHOP' === $sku ) {
			return [
				[
					'label' => 'Forma realizacji',
					'value' => 'Produkt wirtualny — po potwierdzeniu płatności system generuje unikalny kod vouchera (MV-VCH-...) i wysyła go e-mailem.',
				],
				[
					'label' => 'Wykorzystanie',
					'value' => 'Kod pokrywa 1 miejsce (690 zł) przy zapisie na wybraną edycję na podstronie Warsztaty i montaż.',
				],
			];
		}

		if ( 'MV-POWER-12V' === $sku ) {
			return [
				[
					'label' => 'Specyfikacja 12V',
					'value' => 'Ogniwo LiFePO4 100Ah, gniazda 12V, 2× USB-C PD 65W, złącze Anderson 50A · obudowa alu + sklejka brzozowa.',
				],
				[
					'label' => 'Dostawa',
					'value' => sprintf( 'Kurier (%s) lub bezpłatny odbiór osobisty w pracowni w Krakowie.', $parcel_cost ),
				],
			];
		}

		$is_pallet = Mixed_Cart_Shipping::CLASS_PALLET === $product->get_shipping_class();
		$craft_row = [
			'label' => 'Wykonanie',
			'value' => match ( $sku ) {
				'MV-MOD-KITCHEN-COMP' => 'Sklejka brzozowa 15 mm CNC · wpuszczany zlew nierdzewny + bateria · wymiary 850 × 450 × 820 mm.',
				'MV-SYNC-TABLE-01'    => 'Olejowoskowana sklejka brzozowa 15 mm + czarna szyna wypinana i składana noga (720 × 460 mm).',
				'MV-ACC-HOOKS'        => '4× kątownik stalowy malowany proszkowo + 4× śruba nierdzewna M8 + podkładki do szyn podłogowych.',
				'MV-SYNC-RAIL-02'     => 'Profil aluminiowy anodowany L-track o długości 2000 mm + dwie szybkozłączki z uchem (bez wkrętów montażowych).',
				'MV-SYNC-WATER-03'    => 'Zbiornik HDPE 20 l (380 × 200 × 340 mm) bezpieczny dla wody pitnej, z kranikiem i pasem mocującym.',
				'MV-SYNC-LED-04'      => 'Anodowany profil alu 600 mm, barwa ciepła 3000K, 7W / 12V, przewód zasilający 1,5 m (wtyk 12V) i włącznik.',
				default               => 'Stolarka CNC ze sklejki brzozowej lub HPL · 24 miesiące rękojmi pracowni.',
			},
		];

		$shipping_row = [
			'label' => 'Logistyka',
			'value' => $is_pallet
				? sprintf( 'Dostawa paletowa (%s) lub bezpłatny odbiór osobisty w pracowni w Krakowie.', $pallet_cost )
				: sprintf( 'Wysyłka kurierska (%s) — w koszyku z zabudową łączona na jednej palecie bez dopłaty za paczkę.', $parcel_cost ),
		];

		return [ $craft_row, $shipping_row ];
	}

	private function resolve_product_badge_label( WC_Product $product ): string {
		$sku = $product->get_sku();
		if ( WooCommerce_Integration::CONFIG_PRODUCT_SKU === $sku ) {
			return 'Konfigurator 3D · Paleta';
		}

		$pack_area = (float) get_post_meta( $product->get_id(), Area_Calculator::META_PACK_AREA_M2, true );
		if ( $pack_area > 0 ) {
			return 'Kalkulator m² · Kurier';
		}

		if ( $product->is_virtual() ) {
			return 'E-voucher · Kod e-mail';
		}

		if ( Mixed_Cart_Shipping::CLASS_PALLET === $product->get_shipping_class() ) {
			return 'Dostawa paletowa / Odbiór';
		}

		return 'Kurier 24h';
	}
}
