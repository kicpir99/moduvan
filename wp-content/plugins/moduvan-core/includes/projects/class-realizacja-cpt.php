<?php
/**
 * CPT "realizacja" with ACF Free field group, Gutenberg gallery support, and Leaflet REST feed.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Projects;

use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers CPT realizacja, ACF Free fields, /realizacje/ Leaflet map, and single metadata strip.
 */
final class Realizacja_Cpt {

	public const CPT_SLUG = 'realizacja';

	private bool $rendering_single = false;

	public function register(): void {
		add_action( 'init', [ $this, 'register_post_type' ] );
		add_action( 'acf/init', [ $this, 'register_acf_fields' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_filter( 'the_content', [ $this, 'prepend_single_specs' ], 15 );
		add_shortcode( 'moduvan_realizacje_map', [ $this, 'render_map_shortcode' ] );
	}

	public function register_post_type(): void {
		register_post_type(
			self::CPT_SLUG,
			[
				'labels'       => [
					'name'          => 'Realizacje',
					'singular_name' => 'Realizacja',
					'add_new_item'  => 'Dodaj realizację',
					'edit_item'     => 'Edytuj realizację',
				],
				'public'       => true,
				'show_in_rest' => true,
				'has_archive'  => false,
				'rewrite'      => [ 'slug' => 'realizacja' ],
				'supports'     => [ 'title', 'editor', 'thumbnail', 'excerpt', 'custom-fields' ],
				'menu_icon'    => 'dashicons-location-alt',
			]
		);
	}

	public function register_acf_fields(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		acf_add_local_field_group(
			[
				'key'      => 'group_moduvan_realizacja_specs',
				'title'    => 'Parametry realizacji ModuVan',
				'fields'   => [
					[
						'key'      => 'field_mv_miasto',
						'label'    => 'Miasto',
						'name'     => 'miasto',
						'type'     => 'text',
						'required' => 1,
					],
					[
						'key'      => 'field_mv_model_vana',
						'label'    => 'Model vana',
						'name'     => 'model_vana',
						'type'     => 'text',
						'required' => 1,
					],
					[
						'key'        => 'field_mv_rozmiar_vana',
						'label'      => 'Rozmiar zabudowy',
						'name'       => 'rozmiar_vana',
						'type'       => 'select',
						'choices'    => [
							'L1'   => 'L1 (krótki, ok. 2,4 m)',
							'L2H2' => 'L2H2 (średni wysoki, ok. 3,1 m)',
							'L3H2' => 'L3H2 (długi / indywidualny)',
							'inny' => 'Inny rozmiar',
						],
						'allow_null' => 1,
						'required'   => 0,
					],
					[
						'key'        => 'field_mv_wykonczenie',
						'label'      => 'Wykończenie mebli',
						'name'       => 'wykonczenie',
						'type'       => 'select',
						'choices'    => [
							'birch_plywood' => 'Sklejka brzozowa naturalna',
							'hpl_graphite'  => 'Laminat HPL antracyt / grafit',
						],
						'allow_null' => 1,
						'required'   => 0,
					],
					[
						'key'      => 'field_mv_powierzchnia_m2',
						'label'    => 'Powierzchnia zabudowy (m²)',
						'name'     => 'powierzchnia_m2',
						'type'     => 'number',
						'step'     => '0.1',
						'required' => 1,
					],
					[
						'key'      => 'field_mv_czas_montazu',
						'label'    => 'Czas montażu',
						'name'     => 'czas_montazu',
						'type'     => 'text',
						'required' => 1,
					],
					[
						'key'          => 'field_mv_gps_lat',
						'label'        => 'Szerokość GPS (lat)',
						'name'         => 'gps_lat',
						'type'         => 'number',
						'step'         => '0.0001',
						'required'     => 0,
						'instructions' => 'Opcjonalne — lokalizacja poglądowa miasta na mapie.',
					],
					[
						'key'          => 'field_mv_gps_lng',
						'label'        => 'Długość GPS (lng)',
						'name'         => 'gps_lng',
						'type'         => 'number',
						'step'         => '0.0001',
						'required'     => 0,
						'instructions' => 'Opcjonalne — lokalizacja poglądowa miasta na mapie.',
					],
				],
				'location' => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => self::CPT_SLUG,
						],
					],
				],
			]
		);
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/realizacje',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_list_realizacje' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_list_realizacje( WP_REST_Request $request ): WP_REST_Response {
		$city_norm  = Project_Rules::normalize_search_text( (string) ( $request->get_param( 'miasto' ) ?? '' ) );
		$model_norm = Project_Rules::normalize_search_text( (string) ( $request->get_param( 'model' ) ?? '' ) );
		$size_norm  = Project_Rules::normalize_search_text( (string) ( $request->get_param( 'rozmiar' ) ?? '' ) );

		$items    = self::get_all_projects();
		$filtered = array_values(
			array_filter(
				$items,
				static function ( array $item ) use ( $city_norm, $model_norm, $size_norm ): bool {
					if ( '' !== $city_norm && Project_Rules::normalize_search_text( (string) $item['miasto'] ) !== $city_norm ) {
						return false;
					}
					if ( '' !== $size_norm && Project_Rules::normalize_search_text( (string) $item['rozmiar'] ) !== $size_norm ) {
						return false;
					}
					if ( '' !== $model_norm ) {
						$haystack = Project_Rules::normalize_search_text(
							$item['model_vana'] . ' ' . $item['title'] . ' ' . $item['miasto'] . ' ' . $item['rozmiar'] . ' ' . $item['excerpt']
						);
						if ( ! str_contains( $haystack, $model_norm ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);

		return new WP_REST_Response(
			[
				'count' => count( $filtered ),
				'items' => $filtered,
			],
			200,
			[ 'Cache-Control' => 'no-store' ]
		);
	}

	/**
	 * Fetch all published realizacja entries with ACF Free metadata (no static caching).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_all_projects(): array {
		$posts = get_posts(
			[
				'post_type'      => self::CPT_SLUG,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
			]
		);

		$items = [];
		foreach ( $posts as $post ) {
			$miasto        = (string) self::read_field( $post->ID, 'miasto' );
			$model         = (string) self::read_field( $post->ID, 'model_vana' );
			$explicit_size = (string) self::read_field( $post->ID, 'rozmiar_vana' );
			$wykonczenie   = (string) self::read_field( $post->ID, 'wykonczenie' );
			$powierzchnia  = (float) self::read_field( $post->ID, 'powierzchnia_m2' );
			$czas          = (string) self::read_field( $post->ID, 'czas_montazu' );
			$coords        = Project_Rules::parse_coordinates(
				self::read_field( $post->ID, 'gps_lat' ),
				self::read_field( $post->ID, 'gps_lng' )
			);
			$thumb_url     = get_the_post_thumbnail_url( $post->ID, 'large' ) ?: '';
			$rozmiar       = Project_Rules::resolve_van_size( $explicit_size, $model );

			$items[] = [
				'id'              => $post->ID,
				'slug'            => $post->post_name,
				'title'           => $post->post_title,
				'excerpt'         => Project_Rules::build_safe_excerpt( (string) $post->post_excerpt, (string) $post->post_content, 22 ),
				'permalink'       => get_permalink( $post->ID ),
				'thumbnail'       => $thumb_url,
				'miasto'          => $miasto,
				'model_vana'      => $model,
				'rozmiar'         => $rozmiar,
				'wykonczenie'     => $wykonczenie,
				'powierzchnia_m2' => $powierzchnia,
				'czas_montazu'    => $czas,
				'has_coordinates' => null !== $coords,
				'gps_lat'         => $coords ? $coords['lat'] : null,
				'gps_lng'         => $coords ? $coords['lng'] : null,
			];
		}

		return $items;
	}

	public function prepend_single_specs( string $content ): string {
		if ( $this->rendering_single || ! is_singular( self::CPT_SLUG ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$this->rendering_single = true;

		try {
			$post_id      = (int) get_the_ID();
			$post         = get_post( $post_id );
			$title        = (string) get_the_title( $post_id );
			$excerpt      = Project_Rules::build_safe_excerpt(
				(string) ( $post instanceof \WP_Post ? $post->post_excerpt : '' ),
				(string) ( $post instanceof \WP_Post ? $post->post_content : '' ),
				28
			);
			$miasto       = (string) self::read_field( $post_id, 'miasto' );
			$model        = (string) self::read_field( $post_id, 'model_vana' );
			$explicit     = (string) self::read_field( $post_id, 'rozmiar_vana' );
			$rozmiar      = Project_Rules::resolve_van_size( $explicit, $model );
			$wykonczenie  = (string) self::read_field( $post_id, 'wykonczenie' );
			$powierzchnia = (float) self::read_field( $post_id, 'powierzchnia_m2' );
			$czas         = (string) self::read_field( $post_id, 'czas_montazu' );
			$preset_meta  = get_post_meta( $post_id, '_mv_configurator_preset', true );
			$preset       = is_array( $preset_meta ) ? $preset_meta : [];
			$conf_cta     = Project_Rules::build_configurator_cta( home_url( '/konfigurator/' ), $rozmiar, $wykonczenie, $preset );
			$hero_img     = get_the_post_thumbnail_url( $post_id, 'full' ) ?: '';
			$area_label   = $powierzchnia > 0.0 ? number_format( $powierzchnia, 1, ',', ' ' ) . ' m²' : '—';
			$hero_kicker  = '' !== $rozmiar ? 'Realizacja poglądowa · ' . $rozmiar : 'Realizacja poglądowa ModuVan';
			$safe_body    = self::ensure_gallery_image_alts( $content, $title );

			ob_start();
			?>
			<section class="mv-hero-band mv-hero-band--compact mv-project-single-hero" aria-labelledby="mv-project-single-title">
				<div class="mv-hero-split<?php echo '' === $hero_img ? ' mv-hero-split--single' : ''; ?>">
					<div class="mv-hero-split__copy">
						<a class="mv-project-back mv-project-back--dark" href="<?php echo esc_url( home_url( '/realizacje/' ) ); ?>">&larr; Wszystkie realizacje</a>
						<p class="mv-hero-split__spec mv-mono"><?php echo esc_html( $hero_kicker ); ?></p>
						<h1 id="mv-project-single-title" class="mv-hero-split__title"><?php echo esc_html( $title ); ?></h1>
						<?php if ( '' !== $excerpt ) : ?>
							<p class="mv-hero-split__lead"><?php echo esc_html( $excerpt ); ?></p>
						<?php endif; ?>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--copper-dark" href="<?php echo esc_url( $conf_cta['url'] ); ?>"><?php echo esc_html( $conf_cta['label'] ); ?> &rarr;</a>
							<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( home_url( '/rezerwacja/' ) ); ?>">Umów pomiar auta</a>
						</div>
					</div>
					<?php if ( '' !== $hero_img ) : ?>
						<div class="mv-hero-split__media">
							<img src="<?php echo esc_url( $hero_img ); ?>" alt="<?php echo esc_attr( $title ); ?>" width="1280" height="720" fetchpriority="high">
						</div>
					<?php endif; ?>
				</div>
			</section>

			<div class="mv-project-single-wrap">
				<div class="mv-project-specs">
					<div><span>Miasto</span><strong><?php echo esc_html( '' !== $miasto ? $miasto : '—' ); ?></strong></div>
					<div><span>Model vana</span><strong><?php echo esc_html( '' !== $model ? $model : '—' ); ?></strong></div>
					<div><span>Powierzchnia</span><strong class="mv-tabular"><?php echo esc_html( $area_label ); ?></strong></div>
					<div><span>Czas montażu</span><strong><?php echo esc_html( '' !== $czas ? $czas : '—' ); ?></strong></div>
				</div>

				<div class="mv-project-single-body">
					<?php echo $safe_body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>

				<?php
				$used_skus  = get_post_meta( $post_id, '_mv_related_product_skus', true );
				$used_skus  = is_array( $used_skus ) ? $used_skus : [];
				$used_cards = [];
				if ( [] !== $used_skus && function_exists( 'wc_get_product_id_by_sku' ) && function_exists( 'wc_get_product' ) ) {
					foreach ( $used_skus as $u_sku ) {
						$u_pid = (int) wc_get_product_id_by_sku( (string) $u_sku );
						if ( $u_pid <= 0 || 'publish' !== get_post_status( $u_pid ) ) {
							continue;
						}
						$u_prod = wc_get_product( $u_pid );
						if ( $u_prod instanceof \WC_Product ) {
							$used_cards[] = $u_prod;
						}
					}
				}
				if ( [] !== $used_cards ) :
					?>
					<section class="mv-project-used-products" aria-labelledby="mv-project-used-heading">
						<div class="mv-section-head">
							<p class="mv-section-kicker mv-mono">Komponenty ModuVan</p>
							<h2 id="mv-project-used-heading">Wykorzystane produkty z naszego sklepu</h2>
						</div>
						<div class="mv-used-products-grid">
							<?php foreach ( $used_cards as $u_prod ) : ?>
								<?php
								$u_img = get_the_post_thumbnail_url( $u_prod->get_id(), 'medium_large' ) ?: '';
								$u_url = get_permalink( $u_prod->get_id() );
								?>
								<article class="mv-used-product-card">
									<?php if ( '' !== $u_img ) : ?>
										<a class="mv-used-product-card__media" href="<?php echo esc_url( $u_url ); ?>">
											<img src="<?php echo esc_url( $u_img ); ?>" alt="<?php echo esc_attr( $u_prod->get_name() ); ?>" loading="lazy">
										</a>
									<?php endif; ?>
									<div class="mv-used-product-card__body">
										<h3><a href="<?php echo esc_url( $u_url ); ?>"><?php echo esc_html( $u_prod->get_name() ); ?></a></h3>
										<p class="mv-used-product-card__price mv-mono"><?php echo wp_kses_post( $u_prod->get_price_html() ); ?></p>
										<a class="mv-used-product-card__link" href="<?php echo esc_url( $u_url ); ?>">Zobacz w sklepie &rarr;</a>
									</div>
								</article>
							<?php endforeach; ?>
						</div>
					</section>
				<?php endif; ?>

				<div class="mv-project-single-cta">
					<div class="mv-project-single-cta__copy">
						<p class="mv-section-kicker mv-mono">Następny krok</p>
						<h3>Chcesz podobny układ w swoim vanie?</h3>
						<p>Sprawdź wymiary swojego auta w konfiguratorze 3D albo umów bezpłatny pomiar laserowy w naszej pracowni w Krakowie.</p>
					</div>
					<div class="mv-project-single-cta__actions">
						<a class="mv-btn mv-btn--primary" href="<?php echo esc_url( $conf_cta['url'] ); ?>"><?php echo esc_html( $conf_cta['label'] ); ?> &rarr;</a>
						<a class="mv-btn mv-btn--secondary" href="<?php echo esc_url( home_url( '/rezerwacja/' ) ); ?>">Umów bezpłatny pomiar auta</a>
					</div>
				</div>

				<?php
				$more_items = array_slice(
					array_values(
						array_filter(
							self::get_all_projects(),
							static fn( array $it ): bool => (int) ( $it['id'] ?? 0 ) !== $post_id
						)
					),
					0,
					3
				);
				if ( [] !== $more_items ) :
					?>
					<section class="mv-project-more" aria-labelledby="mv-project-more-heading">
						<div class="mv-section-head">
							<p class="mv-section-kicker mv-mono">Katalog realizacji</p>
							<h2 id="mv-project-more-heading">Zobacz też inne realizacje</h2>
						</div>
						<div class="mv-project-grid">
							<?php foreach ( $more_items as $m_item ) : ?>
								<article class="mv-project-card" data-project-id="<?php echo esc_attr( (string) $m_item['id'] ); ?>">
									<?php if ( '' !== $m_item['thumbnail'] ) : ?>
										<a class="mv-project-card__media" href="<?php echo esc_url( $m_item['permalink'] ); ?>">
											<img class="mv-project-card__img" src="<?php echo esc_url( $m_item['thumbnail'] ); ?>" alt="<?php echo esc_attr( $m_item['title'] ); ?>" loading="lazy">
											<?php if ( '' !== $m_item['rozmiar'] ) : ?>
												<span class="mv-project-card__badge mv-mono"><?php echo esc_html( $m_item['rozmiar'] ); ?></span>
											<?php endif; ?>
										</a>
									<?php endif; ?>
									<div class="mv-project-card__body">
										<h3><a href="<?php echo esc_url( $m_item['permalink'] ); ?>"><?php echo esc_html( $m_item['title'] ); ?></a></h3>
										<p class="mv-project-card__meta">
											<?php if ( '' !== $m_item['miasto'] ) : ?>
												<span><?php echo esc_html( $m_item['miasto'] ); ?></span>
											<?php endif; ?>
											<?php if ( '' !== $m_item['model_vana'] ) : ?>
												<span><?php echo esc_html( $m_item['model_vana'] ); ?></span>
											<?php endif; ?>
											<?php if ( (float) $m_item['powierzchnia_m2'] > 0.0 ) : ?>
												<span class="mv-tabular"><?php echo esc_html( number_format( (float) $m_item['powierzchnia_m2'], 1, ',', ' ' ) ); ?> m²</span>
											<?php endif; ?>
											<?php if ( '' !== $m_item['czas_montazu'] ) : ?>
												<span><?php echo esc_html( $m_item['czas_montazu'] ); ?></span>
											<?php endif; ?>
										</p>
										<?php if ( '' !== $m_item['excerpt'] ) : ?>
											<p class="mv-project-card__excerpt"><?php echo esc_html( $m_item['excerpt'] ); ?></p>
										<?php endif; ?>
										<div class="mv-project-card__actions">
											<a class="mv-btn mv-btn--primary mv-btn--sm" href="<?php echo esc_url( $m_item['permalink'] ); ?>">Zobacz realizację</a>
										</div>
									</div>
								</article>
							<?php endforeach; ?>
						</div>
					</section>
				<?php endif; ?>
			</div>
			<?php
			return (string) ob_get_clean();
		} finally {
			$this->rendering_single = false;
		}
	}

	public function render_map_shortcode(): string {
		$items       = self::get_all_projects();
		$total_count = count( $items );
		$cities      = array_values( array_unique( array_filter( array_column( $items, 'miasto' ) ) ) );
		sort( $cities, SORT_LOCALE_STRING );
		$conf_url = home_url( '/konfigurator/' );

		ob_start();
		?>
		<div class="mv-realizacje-page">
			<section class="mv-hero-band mv-hero-band--compact mv-realizacje-hero" aria-labelledby="mv-real-hero-title">
				<div class="mv-hero-split mv-realizacje-hero__inner">
					<div class="mv-hero-split__copy">
						<p class="mv-hero-split__spec mv-mono">Polska · Realizacje poglądowe · Montaż 2–3 dni</p>
						<h1 id="mv-real-hero-title" class="mv-hero-split__title">Realizacje zabudów ModuVan</h1>
						<p class="mv-hero-split__lead">
							Przykładowe zabudowy modułowe wykonane w pracowni w Krakowie ze sklejki brzozowej CNC i laminatu HPL. Filtruj według miasta, klasy vana lub modelu i sprawdź szczegóły każdego układu.
						</p>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--copper-dark" href="#katalog-realizacji">Przeglądaj realizacje</a>
							<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( $conf_url ); ?>">Zaprojektuj własny zestaw 3D</a>
						</div>
					</div>
					<div class="mv-realizacje-stats" aria-label="Podsumowanie katalogu realizacji">
						<div class="mv-realizacje-stat">
							<strong class="mv-mono"><?php echo esc_html( (string) $total_count ); ?></strong>
							<span><?php echo esc_html( Project_Rules::pluralize_realizacje( $total_count ) ); ?></span>
						</div>
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">L1 / L2H2</strong>
							<span>układy wzdłużne i poprzeczne</span>
						</div>
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">2–3 dni</strong>
							<span>czas montażu na kotwach M8</span>
						</div>
					</div>
				</div>
			</section>

			<section id="katalog-realizacji" class="mv-realizacje-wrap" data-mv-realizacje-root>
				<div class="mv-map-filters-wrap" data-mv-map-filters>
					<div class="mv-map-toolbar">
						<div class="mv-filter-pills" role="group" aria-label="Filtruj według rozmiaru vana">
							<button type="button" class="mv-filter-pill is-active" data-mv-filter-size="" aria-pressed="true">Wszystkie</button>
							<button type="button" class="mv-filter-pill" data-mv-filter-size="L1" aria-pressed="false">Vany L1</button>
							<button type="button" class="mv-filter-pill" data-mv-filter-size="L2H2" aria-pressed="false">Vany L2H2</button>
						</div>
						<div class="mv-map-toolbar__meta">
							<span class="mv-filter-count mv-mono" data-mv-results-count><?php echo esc_html( sprintf( '%d z %d realizacji', $total_count, $total_count ) ); ?></span>
							<button type="button" class="mv-filter-reset" data-mv-filter-reset hidden>Wyczyść filtry</button>
							<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm mv-mobile-map-toggle" data-mv-toggle-map aria-expanded="false" aria-controls="mv-leaflet-panel">Pokaż na mapie</button>
						</div>
					</div>

					<div class="mv-map-filters">
						<div class="mv-field">
							<label for="mv_filter_city">Filtruj według miasta</label>
							<select id="mv_filter_city" data-mv-filter-city>
								<option value="">Wszystkie miasta</option>
								<?php foreach ( $cities as $city ) : ?>
									<option value="<?php echo esc_attr( $city ); ?>"><?php echo esc_html( $city ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="mv-field">
							<label for="mv_filter_model">Szukaj modelu vana, miasta lub wykończenia</label>
							<input id="mv_filter_model" type="text" placeholder="np. Ducato, Gdansk, HPL" data-mv-filter-model>
						</div>
					</div>
				</div>

				<div class="mv-alert mv-alert--error mv-map-error" data-mv-map-error role="alert" hidden>
					<span data-mv-map-error-text></span>
					<button type="button" class="mv-slot-note__retry" data-mv-map-retry>Spróbuj ponownie</button>
				</div>

				<div id="mv-leaflet-panel" class="mv-map-panel" data-mv-map-panel>
					<div class="mv-leaflet-box" data-mv-leaflet-map aria-label="Interaktywna mapa realizacji ModuVan"></div>
					<p class="mv-map-caption">Pinezki wskazują przybliżoną lokalizację miasta realizacji (lokalizacja poglądowa).</p>
				</div>

				<div class="mv-empty-state" data-mv-empty-state hidden>
					<p>Brak realizacji pasujących do wybranych kryteriów.</p>
					<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-empty-reset>Pokaż wszystkie realizacje</button>
				</div>

				<div class="mv-project-grid" data-mv-project-list>
					<?php foreach ( $items as $item ) : ?>
						<article class="mv-project-card" data-project-id="<?php echo esc_attr( (string) $item['id'] ); ?>">
							<?php if ( '' !== $item['thumbnail'] ) : ?>
								<a class="mv-project-card__media" href="<?php echo esc_url( $item['permalink'] ); ?>">
									<img class="mv-project-card__img" src="<?php echo esc_url( $item['thumbnail'] ); ?>" alt="<?php echo esc_attr( $item['title'] ); ?>" loading="lazy">
									<?php if ( '' !== $item['rozmiar'] ) : ?>
										<span class="mv-project-card__badge mv-mono"><?php echo esc_html( $item['rozmiar'] ); ?></span>
									<?php endif; ?>
								</a>
							<?php endif; ?>
							<div class="mv-project-card__body">
								<h3><a href="<?php echo esc_url( $item['permalink'] ); ?>"><?php echo esc_html( $item['title'] ); ?></a></h3>
								<p class="mv-project-card__meta">
									<?php if ( '' !== $item['miasto'] ) : ?>
										<span><?php echo esc_html( $item['miasto'] ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== $item['model_vana'] ) : ?>
										<span><?php echo esc_html( $item['model_vana'] ); ?></span>
									<?php endif; ?>
									<?php if ( (float) $item['powierzchnia_m2'] > 0.0 ) : ?>
										<span class="mv-tabular"><?php echo esc_html( number_format( (float) $item['powierzchnia_m2'], 1, ',', ' ' ) ); ?> m²</span>
									<?php endif; ?>
									<?php if ( '' !== $item['czas_montazu'] ) : ?>
										<span><?php echo esc_html( $item['czas_montazu'] ); ?></span>
									<?php endif; ?>
								</p>
								<?php if ( '' !== $item['excerpt'] ) : ?>
									<p class="mv-project-card__excerpt"><?php echo esc_html( $item['excerpt'] ); ?></p>
								<?php endif; ?>
								<div class="mv-project-card__actions">
									<a class="mv-btn mv-btn--primary mv-btn--sm" href="<?php echo esc_url( $item['permalink'] ); ?>">Zobacz realizację</a>
									<?php if ( ! empty( $item['has_coordinates'] ) ) : ?>
										<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-focus-pin="<?php echo esc_attr( (string) $item['id'] ); ?>">Na mapie</button>
									<?php endif; ?>
								</div>
							</div>
						</article>
					<?php endforeach; ?>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function ensure_gallery_image_alts( string $content, string $fallback_alt ): string {
		$updated = preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( array $match ) use ( $fallback_alt ): string {
				$tag = $match[0];
				if ( 1 === preg_match( '/\balt\s*=\s*"([^"]*)"/i', $tag, $alt_match ) ) {
					if ( '' !== trim( $alt_match[1] ) ) {
						return $tag;
					}
					$resolved = self::resolve_attachment_alt( $tag, $fallback_alt );
					return (string) preg_replace( '/\balt\s*=\s*"[^"]*"/i', 'alt="' . esc_attr( $resolved ) . '"', $tag, 1 );
				}
				if ( 1 === preg_match( "/\balt\s*=\s*'([^']*)'/i", $tag, $alt_match_sq ) ) {
					if ( '' !== trim( $alt_match_sq[1] ) ) {
						return $tag;
					}
					$resolved = self::resolve_attachment_alt( $tag, $fallback_alt );
					return (string) preg_replace( "/\balt\s*=\s*'[^']*'/i", 'alt="' . esc_attr( $resolved ) . '"', $tag, 1 );
				}
				$resolved = self::resolve_attachment_alt( $tag, $fallback_alt );
				return (string) preg_replace( '/<img\b/i', '<img alt="' . esc_attr( $resolved ) . '"', $tag, 1 );
			},
			$content
		);

		return is_string( $updated ) ? $updated : $content;
	}

	private static function resolve_attachment_alt( string $img_tag, string $fallback_alt ): string {
		if ( 1 === preg_match( '/\bwp-image-(\d+)\b/', $img_tag, $id_match ) ) {
			$att_id  = (int) $id_match[1];
			$att_alt = trim( (string) get_post_meta( $att_id, '_wp_attachment_image_alt', true ) );
			if ( '' !== $att_alt ) {
				return $att_alt;
			}
			$att_title = trim( (string) get_the_title( $att_id ) );
			if ( '' !== $att_title ) {
				return $att_title;
			}
		}

		return $fallback_alt;
	}

	private static function read_field( int $post_id, string $field_name ): mixed {
		if ( function_exists( 'get_field' ) ) {
			$val = get_field( $field_name, $post_id );
			if ( null !== $val && '' !== $val && false !== $val ) {
				return $val;
			}
		}

		return get_post_meta( $post_id, $field_name, true );
	}
}
