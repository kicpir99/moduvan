<?php
/**
 * Shortcode and Operate UI markup for [moduvan_configurator] (Stage 2).
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Configurator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Stage 2 3D configurator and enqueues its ES module bundle.
 */
final class Shortcode {

	private Catalog $catalog;

	private Configurator_Engine $engine;

	public function __construct( ?Catalog $catalog = null, ?Configurator_Engine $engine = null ) {
		$this->catalog = $catalog ?? new Catalog();
		$this->engine  = $engine ?? new Configurator_Engine( $this->catalog );
	}

	public function register(): void {
		add_shortcode( 'moduvan_configurator', [ $this, 'render_shortcode' ] );
		add_filter( 'script_loader_tag', [ $this, 'add_module_attribute' ], 10, 3 );
	}

	public function add_module_attribute( string $tag, string $handle, string $src ): string {
		if ( 'moduvan-configurator-3d' !== $handle ) {
			return $tag;
		}

		if ( str_contains( $tag, 'type="module"' ) || str_contains( $tag, "type='module'" ) ) {
			return $tag;
		}

		$updated = preg_replace(
			'/(<script\b)([^>]*\bsrc=)/i',
			'$1 type="module"$2',
			$tag,
			1
		);

		return is_string( $updated ) && '' !== $updated ? $updated : $tag;
	}

	public function render_shortcode(): string {
		$catalog            = $this->catalog->get_catalog();
		$initial_evaluation = $this->engine->evaluate( $catalog['defaults'] );

		$this->enqueue_scripts( $catalog, $initial_evaluation );

		$defaults      = $catalog['defaults'];
		$default_van   = $catalog['van_sizes'][ $defaults['van_size'] ];
		$space_metrics = $initial_evaluation['space_metrics'] ?? [
			'floor_area_m2'    => 4.08,
			'occupied_area_m2' => 2.33,
			'free_area_m2'     => 1.75,
			'occupied_pct'     => 57,
			'aisle_width_mm'   => 200,
		];
		$cart_url      = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/koszyk/' );
		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/zamowienie/' );
		$b2b_base_url = home_url( '/wycena-b2b/' );
		$pdf_base_url = rest_url( 'moduvan/v1/configurator/quote-pdf' );

		$initial_query = http_build_query(
			[
				'van_size' => $defaults['van_size'],
				'modules'  => implode( ',', $defaults['modules'] ),
				'finish'   => $defaults['finish'],
			]
		);

		$bed_options     = array_filter( $catalog['modules'], static fn( array $mod ): bool => 'bed' === $mod['group'] );
		$kitchen_options = array_filter( $catalog['modules'], static fn( array $mod ): bool => 'kitchen' === $mod['group'] );
		$worktop_options = array_filter( $catalog['modules'], static fn( array $mod ): bool => 'worktop' === $mod['group'] );
		$addon_options   = $catalog['addons'] ?? [];
		$default_addons  = $defaults['addons'] ?? [];
		$booking_url     = home_url( '/rezerwacja/' );

		ob_start();
		?>
		<section class="mv-configurator" data-mv-configurator="stage2" aria-label="Konfigurator zabudowy vana ModuVan">
			<header class="mv-configurator__intro">
				<h1 class="mv-configurator__title">Konfigurator zabudowy 3D (L1 / L2H2)</h1>
				<p class="mv-configurator__lead">
					Dobierz moduły zabudowy do wyizolowanej paki furgonu L1 lub L2H2. Układ na bieżąco sprawdza wymiary, przejście i masę zestawu.
				</p>
			</header>

			<div class="mv-configurator__grid">
				<div class="mv-stage-col">
					<div class="mv-stage">
						<div class="mv-stage__toolbar" role="toolbar" aria-label="Widoki przestrzeni ładunkowej">
							<button type="button" class="mv-view-btn is-active" data-mv-view="iso" aria-pressed="true">Izometria</button>
							<button type="button" class="mv-view-btn" data-mv-view="top" aria-pressed="false">Rzut z góry</button>
							<button type="button" class="mv-view-btn" data-mv-view="rear" aria-pressed="false">Od tyłu</button>
							<button type="button" class="mv-view-btn" data-mv-view="cabin" aria-pressed="false">Wnętrze</button>
							<button type="button" class="mv-view-btn" data-mv-view="plan2d" aria-pressed="false">Plan 2D</button>
							<button type="button" class="mv-view-btn mv-view-btn--reset" data-mv-reset-view title="Resetuj kamerę 3D">Reset</button>
						</div>

						<div class="mv-stage__viewport" data-mv-stage>
							<canvas class="mv-stage__canvas" data-mv-canvas aria-label="Interaktywny podgląd 3D zabudowy vana"></canvas>
							<div class="mv-stage__plan2d" data-mv-plan2d hidden></div>
							<button type="button" class="mv-stage__interact-btn" data-mv-toggle-orbit aria-pressed="false">Obróć model</button>
							<div class="mv-stage-3d-controls" data-mv-3d-controls>
								<button type="button" class="mv-plan2d-controls__btn" data-mv-3d-zoom-out aria-label="Oddal podgląd 3D">&minus;</button>
								<button type="button" class="mv-plan2d-controls__btn" data-mv-3d-zoom-in aria-label="Przybliż podgląd 3D">+</button>
							</div>
							<div class="mv-plan2d-controls" data-mv-plan2d-controls hidden>
								<button type="button" class="mv-plan2d-controls__btn" data-mv-plan2d-zoom-out aria-label="Oddal plan 2D">&minus;</button>
								<span class="mv-plan2d-controls__label mv-mono" data-mv-plan2d-zoom-label>100%</span>
								<button type="button" class="mv-plan2d-controls__btn" data-mv-plan2d-zoom-in aria-label="Przybliż plan 2D">+</button>
							</div>
							<div class="mv-stage__hint" data-mv-stage-hint>Przeciągnij: obróć · Kliknij model lub +/−: przybliż</div>
						</div>

						<div class="mv-spec-strip">
							<div class="mv-spec-strip__item">
								<span class="mv-spec-strip__label" data-mv-bay-label>Przestrzeń <?php echo esc_html( $default_van['id'] ); ?></span>
								<span class="mv-spec-strip__value" data-mv-bay-dims><number-flow data-mv-nf="bay-l"><?php echo esc_html( (string) $default_van['length_mm'] ); ?></number-flow> × <number-flow data-mv-nf="bay-w"><?php echo esc_html( (string) $default_van['width_mm'] ); ?></number-flow> × <number-flow data-mv-nf="bay-h"><?php echo esc_html( (string) $default_van['height_mm'] ); ?></number-flow> mm</span>
							</div>
							<div class="mv-spec-strip__item">
								<span class="mv-spec-strip__label">Zajęta podłoga</span>
								<span class="mv-spec-strip__value" data-mv-space><number-flow data-mv-nf="space-m2"><?php echo esc_html( number_format( (float) $space_metrics['occupied_area_m2'], 2, ',', '' ) ); ?></number-flow> m² (<number-flow data-mv-nf="space-pct"><?php echo esc_html( (string) (int) $space_metrics['occupied_pct'] ); ?></number-flow>%)</span>
							</div>
							<div class="mv-spec-strip__item">
								<span class="mv-spec-strip__label">Masa zabudowy</span>
								<span class="mv-spec-strip__value" data-mv-weight><span data-mv-weight-prefix hidden>~</span><number-flow data-mv-nf="weight"><?php echo esc_html( (string) $initial_evaluation['total_weight_kg'] ); ?></number-flow> kg</span>
							</div>
							<div class="mv-spec-strip__item">
								<span class="mv-spec-strip__label">Dopasowanie</span>
								<span class="mv-spec-strip__value mv-status-badge is-ok" data-mv-fit-status>Brak kolizji</span>
							</div>
						</div>

						<div class="mv-stage-dock" data-mv-stage-dock>
							<div class="mv-stage-dock__price">
								<span class="mv-stage-dock__label">Wycena zestawu (brutto)</span>
								<strong class="mv-stage-dock__value">
									<span data-mv-dock-total-wrap><number-flow data-mv-nf="dock-total"><?php echo esc_html( $this->format_pln( (int) $initial_evaluation['total_price'] ) ); ?></number-flow> zł</span>
									<span class="mv-stage-dock__blocked" data-mv-dock-blocked hidden>Wymaga korekty</span>
								</strong>
							</div>
							<div class="mv-stage-dock__actions">
								<a href="#mv-summary-box" class="mv-btn mv-btn--ghost-dark mv-btn--sm" data-mv-scroll-summary>Szczegóły</a>
								<button type="button" class="mv-btn mv-btn--copper-dark mv-btn--sm" data-mv-dock-add>Dodaj do koszyka</button>
							</div>
						</div>
					</div>
				</div>

				<div class="mv-panel-col">
					<form class="mv-panel" data-mv-form novalidate>
						<fieldset class="mv-fieldgroup">
							<legend class="mv-fieldgroup__legend"><span class="mv-step-num">01</span>Rozmiar vana</legend>
							<div class="mv-choices mv-choices--grid2">
								<?php foreach ( $catalog['van_sizes'] as $van ) : ?>
									<?php $van_checked = $van['id'] === $defaults['van_size']; ?>
									<label class="mv-choice <?php echo $van_checked ? 'is-selected' : ''; ?>">
										<input type="radio" name="mv_van_size" value="<?php echo esc_attr( $van['id'] ); ?>" <?php checked( $van_checked ); ?>>
										<span class="mv-choice__body">
											<span class="mv-choice__title"><?php echo esc_html( $van['label'] ); ?></span>
											<span class="mv-choice__meta"><?php echo esc_html( sprintf( '%d × %d × %d mm · baza %s zł', $van['length_mm'], $van['width_mm'], $van['height_mm'], $this->format_pln( (int) $van['base_price'] ) ) ); ?></span>
										</span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>

						<fieldset class="mv-fieldgroup">
							<legend class="mv-fieldgroup__legend"><span class="mv-step-num">02</span>Łóżko</legend>
							<div class="mv-choices">
								<?php foreach ( $bed_options as $mod ) : ?>
									<?php $checked = in_array( $mod['id'], $defaults['modules'], true ); ?>
									<label class="mv-choice <?php echo $checked ? 'is-selected' : ''; ?>">
										<input type="radio" name="mv_group_bed" value="<?php echo esc_attr( $mod['id'] ); ?>" <?php checked( $checked ); ?>>
										<span class="mv-choice__body">
											<span class="mv-choice__title"><?php echo esc_html( $mod['label'] ); ?></span>
											<span class="mv-choice__meta"><?php echo esc_html( $this->format_module_meta( $mod ) ); ?></span>
											<span class="mv-choice__conflict" data-mv-conflict-badge hidden>Kolizja wymiarów</span>
										</span>
									</label>
								<?php endforeach; ?>
								<label class="mv-choice">
									<input type="radio" name="mv_group_bed" value="">
									<span class="mv-choice__body">
										<span class="mv-choice__title">Brak modułu łóżka</span>
										<span class="mv-choice__meta">Pozostawia wolną strefę ładunkową</span>
									</span>
								</label>
							</div>
						</fieldset>

						<fieldset class="mv-fieldgroup">
							<legend class="mv-fieldgroup__legend"><span class="mv-step-num">03</span>Szafka kuchenna</legend>
							<div class="mv-choices">
								<?php foreach ( $kitchen_options as $mod ) : ?>
									<?php $checked = in_array( $mod['id'], $defaults['modules'], true ); ?>
									<label class="mv-choice <?php echo $checked ? 'is-selected' : ''; ?>">
										<input type="radio" name="mv_group_kitchen" value="<?php echo esc_attr( $mod['id'] ); ?>" <?php checked( $checked ); ?>>
										<span class="mv-choice__body">
											<span class="mv-choice__title"><?php echo esc_html( $mod['label'] ); ?></span>
											<span class="mv-choice__meta"><?php echo esc_html( $this->format_module_meta( $mod ) ); ?></span>
											<span class="mv-choice__conflict" data-mv-conflict-badge hidden>Kolizja wymiarów</span>
										</span>
									</label>
								<?php endforeach; ?>
								<label class="mv-choice">
									<input type="radio" name="mv_group_kitchen" value="">
									<span class="mv-choice__body">
										<span class="mv-choice__title">Brak szafki kuchennej</span>
										<span class="mv-choice__meta">Zabudowa bez modułu kuchennego</span>
									</span>
								</label>
							</div>
						</fieldset>

						<fieldset class="mv-fieldgroup">
							<legend class="mv-fieldgroup__legend"><span class="mv-step-num">04</span>Blat roboczy</legend>
							<div class="mv-choices mv-choices--grid2">
								<?php foreach ( $worktop_options as $mod ) : ?>
									<?php $checked = in_array( $mod['id'], $defaults['modules'], true ); ?>
									<label class="mv-choice <?php echo $checked ? 'is-selected' : ''; ?>">
										<input type="radio" name="mv_group_worktop" value="<?php echo esc_attr( $mod['id'] ); ?>" <?php checked( $checked ); ?>>
										<span class="mv-choice__body">
											<span class="mv-choice__title"><?php echo esc_html( $mod['label'] ); ?></span>
											<span class="mv-choice__meta"><?php echo esc_html( $this->format_module_meta( $mod ) ); ?></span>
											<span class="mv-choice__conflict" data-mv-conflict-badge hidden>Kolizja wymiarów</span>
										</span>
									</label>
								<?php endforeach; ?>
								<label class="mv-choice is-selected">
									<input type="radio" name="mv_group_worktop" value="" checked>
									<span class="mv-choice__body">
										<span class="mv-choice__title">Brak dodatkowego blatu</span>
										<span class="mv-choice__meta">Oszczędza miejsce z przodu po lewej stronie</span>
									</span>
								</label>
							</div>
						</fieldset>

						<fieldset class="mv-fieldgroup">
							<legend class="mv-fieldgroup__legend"><span class="mv-step-num">05</span>Wykończenie</legend>
							<div class="mv-choices mv-choices--grid2">
								<?php foreach ( $catalog['finishes'] as $finish ) : ?>
									<?php $fin_checked = $finish['id'] === $defaults['finish']; ?>
									<label class="mv-choice <?php echo $fin_checked ? 'is-selected' : ''; ?>">
										<input type="radio" name="mv_finish" value="<?php echo esc_attr( $finish['id'] ); ?>" <?php checked( $fin_checked ); ?>>
										<span class="mv-swatch" style="background-color: <?php echo esc_attr( $finish['color_hex'] ); ?>;" aria-hidden="true"></span>
										<span class="mv-choice__body">
											<span class="mv-choice__title"><?php echo esc_html( $finish['label'] ); ?></span>
											<span class="mv-choice__meta">
												<?php
												echo (int) $finish['price'] > 0
													? esc_html( sprintf( '+%s zł', $this->format_pln( (int) $finish['price'] ) ) )
													: 'W cenie zestawu (0 zł)';
												?>
											</span>
										</span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>

						<?php if ( [] !== $addon_options ) : ?>
							<fieldset class="mv-fieldgroup">
								<legend class="mv-fieldgroup__legend"><span class="mv-step-num">06</span>Dodatki i instalacje (opcjonalnie)</legend>
								<div class="mv-choices">
									<?php foreach ( $addon_options as $addon ) : ?>
										<?php $addon_checked = in_array( $addon['id'], $default_addons, true ); ?>
										<label class="mv-choice <?php echo $addon_checked ? 'is-selected' : ''; ?>">
											<input type="checkbox" name="mv_addons[]" value="<?php echo esc_attr( $addon['id'] ); ?>" <?php checked( $addon_checked ); ?>>
											<span class="mv-choice__body">
												<span class="mv-choice__title"><?php echo esc_html( $addon['label'] ); ?></span>
												<span class="mv-choice__meta"><?php echo esc_html( sprintf( '%s · %d kg · +%s zł', $addon['meta'], $addon['weight_kg'], $this->format_pln( (int) $addon['price'] ) ) ); ?></span>
											</span>
										</label>
									<?php endforeach; ?>
								</div>
							</fieldset>
						<?php endif; ?>

						<div class="mv-collapsible" id="mv-configurator-alert" data-mv-alert-wrap aria-hidden="true" inert>
							<div class="mv-collapsible__inner">
								<div class="mv-alert mv-alert--error" data-mv-alert role="alert" aria-live="polite" tabindex="-1">
									<span class="mv-alert__text" data-mv-alert-text></span>
									<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm mv-alert__fix" data-mv-fix-l2 hidden tabindex="-1">Przełącz na L2H2</button>
								</div>
							</div>
						</div>

						<div class="mv-summary" id="mv-summary-box">
							<div class="mv-summary__heading">Wycena zestawu (brutto)</div>
							<ul class="mv-breakdown" data-mv-breakdown>
								<?php foreach ( $initial_evaluation['breakdown'] as $row ) : ?>
									<li class="mv-breakdown__row" data-mv-row-key="<?php echo esc_attr( (string) $row['key'] ); ?>">
										<div class="mv-breakdown__row-inner">
											<span class="mv-breakdown__label"><?php echo esc_html( (string) $row['label'] ); ?></span>
											<span class="mv-breakdown__price"><number-flow data-mv-row-price><?php echo esc_html( $this->format_pln( (int) $row['price'] ) ); ?></number-flow> zł</span>
										</div>
									</li>
								<?php endforeach; ?>
							</ul>

							<div class="mv-summary__total">
								<span>Razem</span>
								<strong class="mv-summary__total-value" data-mv-total>
									<span data-mv-total-wrap><number-flow data-mv-nf="total"><?php echo esc_html( $this->format_pln( (int) $initial_evaluation['total_price'] ) ); ?></number-flow> zł</span>
									<span class="mv-total-blocked" data-mv-total-blocked hidden>Wymaga korekty</span>
								</strong>
							</div>
						</div>

						<div class="mv-actions">
							<button type="button" class="mv-btn mv-btn--primary" data-mv-add-to-cart>
								<svg class="mv-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
									<circle cx="9" cy="20" r="1.5"></circle>
									<circle cx="17" cy="20" r="1.5"></circle>
									<path d="M3 4h2l2.4 11.2a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 8H7"></path>
								</svg>
								<span>Dodaj konfigurację do koszyka</span>
							</button>

							<div class="mv-actions__secondary">
								<a class="mv-btn mv-btn--secondary" href="<?php echo esc_url( $pdf_base_url . '?' . $initial_query ); ?>" data-mv-pdf-link>
									<svg class="mv-icon" viewBox="0 0 24 24" width="17" height="17" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
										<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
										<polyline points="14 2 14 8 20 8"></polyline>
										<line x1="12" y1="18" x2="12" y2="12"></line>
										<polyline points="9 15 12 18 15 15"></polyline>
									</svg>
									<span>Pobierz wycenę PDF</span>
								</a>
								<a class="mv-btn mv-btn--secondary" href="<?php echo esc_url( $b2b_base_url . '?' . $initial_query ); ?>" data-mv-b2b-link>
									<svg class="mv-icon" viewBox="0 0 24 24" width="17" height="17" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
										<path d="M3 21h18"></path>
										<path d="M5 21V7l8-4v18"></path>
										<path d="M19 21V11l-6-4"></path>
									</svg>
									<span>Wyślij do wyceny B2B</span>
								</a>
							</div>

							<button type="button" class="mv-btn mv-btn--ghost-light mv-btn--sm" data-mv-copy-link>
								<svg class="mv-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
									<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path>
									<path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
								</svg>
								<span data-mv-copy-link-label>Kopiuj link do tej konfiguracji</span>
							</button>
						</div>

						<div class="mv-collapsible" id="mv-configurator-success" data-mv-success-wrap aria-hidden="true" inert>
							<div class="mv-collapsible__inner">
								<div class="mv-alert mv-alert--success" data-mv-success role="status" aria-live="polite" tabindex="-1">
									<p class="mv-success__text" data-mv-success-text>Konfiguracja została dodana do koszyka.</p>
									<div class="mv-success__links">
										<a class="mv-btn mv-btn--secondary" href="<?php echo esc_url( $cart_url ); ?>" tabindex="-1">Przejdź do koszyka</a>
										<a class="mv-btn mv-btn--primary" href="<?php echo esc_url( $checkout_url ); ?>" tabindex="-1">Przejdź do zamówienia</a>
									</div>
								</div>
							</div>
						</div>
					</form>
				</div>
			</div>

			<aside class="mv-custom-build-cta" aria-labelledby="mv-custom-build-title">
				<div class="mv-custom-build-cta__copy">
					<h3 id="mv-custom-build-title">Potrzebujesz bardziej złożonej zabudowy na wymiar?</h3>
					<p>Konfigurator 3D obejmuje bazowy zestaw modułów dla busów L1 i L2H2. Realizujemy także zabudowy indywidualne dla furgonów L3/L4, układy z wydzieloną łazienką i prysznicem, rozbudowane instalacje solarne 230V oraz konwersje flotowe.</p>
				</div>
				<div class="mv-custom-build-cta__actions">
					<a class="mv-btn mv-btn--copper-dark" href="<?php echo esc_url( $b2b_base_url . '?' . $initial_query ); ?>" data-mv-b2b-custom-link>Wyślij indywidualną wycenę</a>
					<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( $booking_url ); ?>">Umów pomiar w pracowni</a>
				</div>
			</aside>

			<div class="mv-mobile-bar" data-mv-mobile-bar>
				<div class="mv-mobile-bar__price">
					<span class="mv-mobile-bar__label">Zestaw brutto</span>
					<strong class="mv-mobile-bar__value">
						<span data-mv-mobile-total-wrap><number-flow data-mv-nf="mobile-total"><?php echo esc_html( $this->format_pln( (int) $initial_evaluation['total_price'] ) ); ?></number-flow> zł</span>
						<span class="mv-stage-dock__blocked" data-mv-mobile-blocked hidden>Kolizja</span>
					</strong>
				</div>
				<button type="button" class="mv-btn mv-btn--copper-dark mv-btn--sm" data-mv-mobile-add>Dodaj do koszyka</button>
				<button type="button" class="mv-btn mv-btn--danger-bar mv-btn--sm" data-mv-mobile-inspect hidden>Zobacz, co zmienić</button>
			</div>

			<script type="application/json" id="mv-configurator-data"><?php echo wp_json_encode( $this->build_bootstrap_payload( $catalog, $initial_evaluation ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Enqueue the ES module script and bootstrap catalog data.
	 *
	 * @param array<string, mixed> $catalog            Stage 2 catalog.
	 * @param array<string, mixed> $initial_evaluation Initial evaluation.
	 */
	private function enqueue_scripts( array $catalog, array $initial_evaluation ): void {
		$js_file = MODUVAN_CORE_PATH . 'assets/js/configurator-3d.js';
		$version = file_exists( $js_file ) ? (string) filemtime( $js_file ) : MODUVAN_CORE_VERSION;

		wp_enqueue_script(
			'moduvan-configurator-3d',
			MODUVAN_CORE_URL . 'assets/js/configurator-3d.js',
			[],
			$version,
			true
		);

		$bootstrap = $this->build_bootstrap_payload( $catalog, $initial_evaluation );

		wp_add_inline_script(
			'moduvan-configurator-3d',
			'window.moduvanConfiguratorBootstrap = ' . wp_json_encode( $bootstrap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);
	}

	/**
	 * Assemble configurator bootstrap configuration payload.
	 *
	 * @param array<string, mixed> $catalog            Stage 2 catalog.
	 * @param array<string, mixed> $initial_evaluation Initial evaluation.
	 * @return array<string, mixed>
	 */
	private function build_bootstrap_payload( array $catalog, array $initial_evaluation ): array {
		return [
			'restBase'          => esc_url_raw( rest_url( 'moduvan/v1/configurator' ) ),
			'pdfBaseUrl'        => esc_url_raw( rest_url( 'moduvan/v1/configurator/quote-pdf' ) ),
			'b2bUrl'            => esc_url_raw( home_url( '/wycena-b2b/' ) ),
			'cartUrl'           => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/koszyk/' ),
			'checkoutUrl'       => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/zamowienie/' ),
			'catalog'           => $catalog,
			'initialEvaluation' => $initial_evaluation,
		];
	}

	/**
	 * @param array<string, mixed> $mod Module definition.
	 */
	private function format_module_meta( array $mod ): string {
		return sprintf(
			'%d × %d × %d mm · %d kg · +%s zł',
			$mod['dimensions_mm']['length'],
			$mod['dimensions_mm']['width'],
			$mod['dimensions_mm']['height'],
			$mod['weight_kg'],
			$this->format_pln( (int) $mod['price'] )
		);
	}

	private function format_pln( int $amount ): string {
		return number_format( $amount, 0, ',', ' ' );
	}
}
