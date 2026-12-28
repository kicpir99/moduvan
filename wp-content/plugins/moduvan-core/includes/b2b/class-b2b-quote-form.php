<?php
/**
 * B2B fleet quote shortcode, private CPT, controlled blueprint upload, fleet estimator, POST fallback, and REST handler.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\B2B;

use ModuVanCore\Configurator\Catalog;
use ModuVanCore\Configurator\Configurator_Engine;
use ModuVanCore\Integrations\Brevo_Newsletter;
use ModuVanCore\Pdf\Quote_Pdf;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages /wycena-b2b/ form, private moduvan_b2b_quote CPT, admin columns, sample blueprint PDF, and hourly upload cleanup.
 */
final class B2B_Quote_Form {

	public const CPT_SLUG        = 'moduvan_b2b_quote';
	public const CLEANUP_HOOK    = 'moduvan_cleanup_b2b_uploads';
	public const MAX_UPLOAD_SIZE = 2097152; // 2 MB.

	private Catalog $catalog;

	private Configurator_Engine $engine;

	private Brevo_Newsletter $brevo;

	public function __construct(
		?Catalog $catalog = null,
		?Configurator_Engine $engine = null,
		?Brevo_Newsletter $brevo = null
	) {
		$this->catalog = $catalog ?? new Catalog();
		$this->engine  = $engine ?? new Configurator_Engine( $this->catalog );
		$this->brevo   = $brevo ?? new Brevo_Newsletter();
	}

	public function register(): void {
		add_action( 'init', [ $this, 'register_cpt_and_cleanup' ] );
		add_action( self::CLEANUP_HOOK, [ $this, 'cleanup_expired_uploads' ] );
		add_shortcode( 'moduvan_b2b_quote', [ $this, 'render_shortcode' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_filter( 'manage_' . self::CPT_SLUG . '_posts_columns', [ $this, 'filter_admin_columns' ] );
		add_action( 'manage_' . self::CPT_SLUG . '_posts_custom_column', [ $this, 'render_admin_column' ], 10, 2 );
	}

	public function register_cpt_and_cleanup(): void {
		register_post_type(
			self::CPT_SLUG,
			[
				'labels'       => [
					'name'          => 'Wyceny B2B',
					'singular_name' => 'Wycena B2B',
				],
				'public'       => false,
				'show_ui'      => true,
				'supports'     => [ 'title', 'editor', 'custom-fields' ],
				'menu_icon'    => 'dashicons-building',
			]
		);

		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_get_schedule' ) ) {
			$current_schedule = wp_get_schedule( self::CLEANUP_HOOK );
			if ( false !== $current_schedule && 'hourly' !== $current_schedule ) {
				wp_clear_scheduled_hook( self::CLEANUP_HOOK );
			}
			if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
			}
		}
	}

	/**
	 * Define readable WP-Admin list table columns for B2B fleet quotes.
	 *
	 * @param array<string, string> $columns Default columns.
	 * @return array<string, string>
	 */
	public function filter_admin_columns( array $columns ): array {
		$date_col = $columns['date'] ?? 'Data';
		unset( $columns['date'] );

		$columns['mv_b2b_company'] = 'Firma / NIP';
		$columns['mv_b2b_fleet']   = 'Flota';
		$columns['mv_b2b_config']  = 'Konfiguracja / Szacunek';
		$columns['mv_b2b_file']    = 'Rzut';
		$columns['date']           = $date_col;

		return $columns;
	}

	public function render_admin_column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'mv_b2b_company':
				$company = (string) get_post_meta( $post_id, '_b2b_company', true );
				$nip     = (string) get_post_meta( $post_id, '_b2b_nip', true );
				$email   = (string) get_post_meta( $post_id, '_b2b_email', true );
				echo '<strong>' . esc_html( $company ?: '—' ) . '</strong>';
				if ( '' !== $nip ) {
					echo '<br><small>NIP: ' . esc_html( $nip ) . '</small>';
				}
				if ( '' !== $email ) {
					echo '<br><small>' . esc_html( $email ) . '</small>';
				}
				break;

			case 'mv_b2b_fleet':
				$fleet_size  = (int) get_post_meta( $post_id, '_b2b_fleet_size', true );
				$fleet_class = (string) get_post_meta( $post_id, '_b2b_fleet_class', true );
				$classes     = B2B_Pricing::allowed_fleet_classes();
				echo '<strong>' . esc_html( sprintf( '%d szt.', max( 1, $fleet_size ) ) ) . '</strong>';
				if ( '' !== $fleet_class ) {
					$label = $classes[ $fleet_class ] ?? $fleet_class;
					echo '<br><small>' . esc_html( $label ) . '</small>';
				}
				break;

			case 'mv_b2b_config':
				$snap_json = (string) get_post_meta( $post_id, '_b2b_config_snapshot', true );
				$est_json  = (string) get_post_meta( $post_id, '_b2b_fleet_estimate', true );
				$snap      = '' !== $snap_json ? json_decode( $snap_json, true ) : null;
				$est       = '' !== $est_json ? json_decode( $est_json, true ) : null;
				if ( is_array( $snap ) && ! empty( $snap['van_label'] ) ) {
					echo '<span>' . esc_html( (string) $snap['van_label'] ) . '</span><br>';
					if ( ! empty( $snap['module_labels'] ) && is_array( $snap['module_labels'] ) ) {
						echo '<small>' . esc_html( implode( ', ', $snap['module_labels'] ) ) . '</small><br>';
					}
				} else {
					echo '<span>Konfiguracja indywidualna / wg rzutu</span><br>';
				}
				if ( is_array( $est ) ) {
					if ( ! empty( $est['individual_quote'] ) ) {
						echo '<strong>Do uzgodnienia</strong>';
					} elseif ( ! empty( $est['has_price'] ) && isset( $est['estimated_total_gross'] ) ) {
						echo '<strong>' . esc_html( number_format( (int) $est['estimated_total_gross'], 0, ',', ' ' ) . ' zł brutto' ) . '</strong>';
					}
					if ( ! empty( $est['tier_label'] ) ) {
						echo ' <small>(' . esc_html( (string) $est['tier_label'] ) . ')</small>';
					}
				}
				break;

			case 'mv_b2b_file':
				$mode = (string) get_post_meta( $post_id, '_b2b_blueprint_mode', true );
				$ref  = (string) get_post_meta( $post_id, '_b2b_blueprint_ref', true );
				echo esc_html( 'upload' === $mode ? 'Własny: ' . $ref : 'Demo: ' . $ref );
				break;
		}
	}

	public function cleanup_expired_uploads(): void {
		$dir = $this->get_private_upload_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$cutoff = time() - DAY_IN_SECONDS;
		$files  = glob( $dir . '/*' );
		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			$base = basename( $file );
			if ( in_array( $base, [ '.htaccess', 'index.php' ], true ) || ! is_file( $file ) ) {
				continue;
			}
			if ( (int) filemtime( $file ) < $cutoff ) {
				@unlink( $file );
			}
		}
	}

	public function render_shortcode(): string {
		$allow_upload      = $this->allow_custom_upload();
		$post_result       = null;
		$submitted_values  = [];
		$field_errors      = [];
		$global_error_msg  = '';
		$global_success    = '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$is_post_fallback = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) && isset( $_POST['mv_b2b_post_submit'] );
		if ( $is_post_fallback ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$nonce = isset( $_POST['mv_b2b_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mv_b2b_nonce'] ) ) : '';
			if ( ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, 'mv_b2b_quote_post' ) ) {
				$global_error_msg = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
			} else {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				$raw_post = wp_unslash( $_POST );
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				$post_result = $this->process_quote_submission( is_array( $raw_post ) ? $raw_post : [], is_array( $_FILES ) ? $_FILES : [] );
				$payload     = $post_result['payload'];
				if ( ! empty( $payload['submitted'] ) ) {
					$global_success = (string) ( $payload['message'] ?? 'Zapytanie B2B zostało zapisane.' );
				} else {
					$global_error_msg = (string) ( $payload['message'] ?? 'Sprawdź poprawność formularza.' );
					$field_errors     = is_array( $payload['field_errors'] ?? null ) ? $payload['field_errors'] : [];
					$submitted_values = is_array( $raw_post ) ? $raw_post : [];
				}
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$has_url_prefill = isset( $_GET['van_size'] ) || isset( $_GET['modules'] ) || isset( $_GET['finish'] ) || isset( $_GET['addons'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$van_size        = isset( $_GET['van_size'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['van_size'] ) ) : (string) ( $submitted_values['van_size'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_mods        = isset( $_GET['modules'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['modules'] ) ) : (string) ( $submitted_values['modules'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$finish          = isset( $_GET['finish'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['finish'] ) ) : (string) ( $submitted_values['finish'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_addons      = isset( $_GET['addons'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['addons'] ) ) : (string) ( $submitted_values['addons'] ?? '' );

		$prefill_eval      = null;
		$prefill_error_msg = '';
		if ( '' !== $van_size || '' !== $raw_mods ) {
			$modules = '' !== trim( $raw_mods ) ? array_values( array_filter( array_map( 'trim', explode( ',', $raw_mods ) ) ) ) : [];
			$addons  = '' !== trim( $raw_addons ) ? array_values( array_filter( array_map( 'trim', explode( ',', $raw_addons ) ) ) ) : [];
			$eval    = $this->engine->evaluate(
				[
					'van_size' => '' !== $van_size ? $van_size : 'L1',
					'modules'  => $modules,
					'finish'   => '' !== $finish ? $finish : 'birch_plywood',
					'addons'   => $addons,
				]
			);
			if ( ! empty( $eval['valid'] ) ) {
				$prefill_eval = $eval;
			} elseif ( $has_url_prefill ) {
				$prefill_error_msg = (string) ( $eval['message'] ?? 'Przekazana konfiguracja 3D zawiera kolizję lub niepełny zestaw modułów.' );
			}
		} elseif ( $has_url_prefill ) {
			$prefill_error_msg = 'Link z konfiguratora 3D nie zawiera wybranego zestawu modułów.';
		}

		$unit_price        = $prefill_eval ? (int) ( $prefill_eval['snapshot']['total_price'] ?? 0 ) : 0;
		$raw_fleet_val     = isset( $submitted_values['fleet_size'] ) ? (string) $submitted_values['fleet_size'] : '3';
		$parsed_fleet      = B2B_Pricing::parse_fleet_size( $raw_fleet_val );
		$calc_fleet        = $parsed_fleet ?? 3;
		$initial_estimate  = B2B_Pricing::calculate_fleet_estimate( $unit_price, $calc_fleet );
		$configurator_url  = home_url( '/konfigurator/' );
		$sample_pdf_url    = rest_url( 'moduvan/v1/b2b/sample-blueprint' );
		$edit_config_query = $prefill_eval
			? '?' . http_build_query(
				array_filter(
					[
						'van_size' => (string) ( $prefill_eval['canonical']['van_size'] ?? '' ),
						'modules'  => implode( ',', (array) ( $prefill_eval['canonical']['modules'] ?? [] ) ),
						'finish'   => (string) ( $prefill_eval['canonical']['finish'] ?? '' ),
						'addons'   => implode( ',', (array) ( $prefill_eval['canonical']['addons'] ?? [] ) ),
					]
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			)
			: ( $has_url_prefill ? '?' . http_build_query(
				array_filter(
					[
						'van_size' => $van_size,
						'modules'  => $raw_mods,
						'finish'   => $finish,
						'addons'   => $raw_addons,
					]
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			) : '' );
		$blueprint_pdf_url = $prefill_eval ? rest_url( 'moduvan/v1/configurator/quote-pdf' ) . $edit_config_query : $sample_pdf_url;

		$fleet_classes       = B2B_Pricing::allowed_fleet_classes();
		$fmt_pln             = static fn( int $pln ): string => number_format( $pln, 0, ',', ' ' ) . ' zł';
		$selected_fleet_cls  = B2B_Pricing::sanitize_fleet_class( (string) ( $submitted_values['fleet_class'] ?? 'L1' ) ) ?: 'L1';
		$selected_bp_mode    = ( $allow_upload && 'upload' === (string) ( $submitted_values['blueprint_mode'] ?? 'demo' ) ) ? 'upload' : 'demo';
		$mobile_layout_label = $prefill_eval
			? ( (string) $prefill_eval['canonical']['van_size'] . ' · ' . count( (array) $prefill_eval['canonical']['modules'] ) . ' mod.' )
			: ( 'Klasa ' . $selected_fleet_cls );
		$mobile_price_label  = $initial_estimate['individual_quote']
			? 'Do uzgodnienia'
			: ( $initial_estimate['has_price'] ? $fmt_pln( (int) $initial_estimate['estimated_total_gross'] ) . ' brutto' : $initial_estimate['tier_label'] );

		ob_start();
		?>
		<div class="mv-b2b-page">
			<section class="mv-hero-band mv-hero-band--compact mv-b2b-hero" aria-labelledby="mv-b2b-hero-title">
				<div class="mv-hero-split mv-b2b-hero__inner">
					<div class="mv-hero-split__copy">
						<p class="mv-hero-split__spec mv-mono">B2B &amp; Floty · Faktura VAT 23% · Wyceny flotowe</p>
						<h1 id="mv-b2b-hero-title" class="mv-hero-split__title">Wycena zabudowy dla firm i flot</h1>
						<p class="mv-hero-split__lead">
							Zamawiasz zabudowy dla wypożyczalni kamperów, aut serwisowych lub floty firmowej? Prześlij układ z konfiguratora 3D lub rzut roboczy i uzyskaj orientacyjny kosztorys flotowy.
						</p>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--copper-dark" href="#formularz-b2b">Wypełnij zapytanie B2B</a>
							<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( $configurator_url . $edit_config_query ); ?>">
								<?php echo $prefill_eval ? 'Edytuj układ w 3D &rarr;' : 'Dobierz moduły w 3D &rarr;'; ?>
							</a>
						</div>
					</div>
					<div class="mv-realizacje-stats" aria-label="Warunki oferty flotowej B2B">
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">&minus;5% / &minus;8%</strong>
							<span>progi rabatowe dla 3–9 aut, 10+ wycena indywidualna</span>
						</div>
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">2–3 dni</strong>
							<span>montaż na auto z zachowaniem kotew M8</span>
						</div>
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">VAT 23%</strong>
							<span>automatyczne uzupełnianie danych firmy po NIP</span>
						</div>
					</div>
				</div>
			</section>

			<section id="formularz-b2b" class="mv-b2b-wrap" data-mv-b2b-section>
				<div class="mv-b2b-layout">
					<form class="mv-b2b-form" method="post" action="#formularz-b2b" enctype="multipart/form-data" data-mv-b2b-form data-mv-nip-widget data-target-prefix="b2b_" data-unit-price="<?php echo esc_attr( (string) $unit_price ); ?>" novalidate>
						<?php if ( function_exists( 'wp_nonce_field' ) ) : ?>
							<?php wp_nonce_field( 'mv_b2b_quote_post', 'mv_b2b_nonce' ); ?>
						<?php endif; ?>
						<input type="hidden" name="mv_b2b_post_submit" value="1">
						<input type="hidden" name="van_size" value="<?php echo esc_attr( $prefill_eval ? (string) $prefill_eval['canonical']['van_size'] : '' ); ?>">
						<input type="hidden" name="modules" value="<?php echo esc_attr( $prefill_eval ? implode( ',', (array) $prefill_eval['canonical']['modules'] ) : '' ); ?>">
						<input type="hidden" name="finish" value="<?php echo esc_attr( $prefill_eval ? (string) $prefill_eval['canonical']['finish'] : '' ); ?>">
						<input type="hidden" name="addons" value="<?php echo esc_attr( $prefill_eval ? implode( ',', (array) ( $prefill_eval['canonical']['addons'] ?? [] ) ) : '' ); ?>">

						<div class="mv-hp-field" aria-hidden="true">
							<label for="b2b_website">Strona internetowa (zostaw puste)</label>
							<input id="b2b_website" name="website" type="text" tabindex="-1" autocomplete="off" value="">
						</div>

						<?php if ( $prefill_eval ) : ?>
							<div class="mv-b2b-attached-badge" data-mv-b2b-attached>
								<strong>Układ 3D dołączony</strong>
								<span><?php echo esc_html( (string) $prefill_eval['snapshot']['van_label'] . ' · ' . count( (array) $prefill_eval['canonical']['modules'] ) . ' moduły (' . $fmt_pln( $unit_price ) . ' / szt.)' ); ?></span>
							</div>
						<?php elseif ( '' !== $prefill_error_msg ) : ?>
							<div class="mv-alert mv-alert--error mv-b2b-prefill-warn" data-mv-b2b-prefill-error role="alert">
								<div>
									<strong>Przekazany układ 3D nie może zostać wyceniony:</strong>
									<p><?php echo esc_html( $prefill_error_msg ); ?></p>
								</div>
								<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $configurator_url . $edit_config_query ); ?>">Popraw układ w konfiguratorze 3D &rarr;</a>
							</div>
						<?php endif; ?>

						<div class="mv-b2b-form__head">
							<h2>Dane firmy i parametry zapytania</h2>
							<p>Wpisz NIP, aby automatycznie uzupełnić dane firmy, określ liczbę pojazdów i wybierz sposób przekazania specyfikacji.</p>
						</div>

						<div class="mv-b2b-grid">
							<div class="mv-field mv-field--full mv-b2b-nip-row<?php echo ! empty( $field_errors['nip'] ) ? ' has-error' : ''; ?>">
								<label for="b2b_nip">NIP (opcjonalnie)</label>
								<div class="mv-field__inline">
									<input id="b2b_nip" name="nip" type="text" inputmode="numeric" placeholder="np. 5261040828" value="<?php echo esc_attr( (string) ( $submitted_values['nip'] ?? '' ) ); ?>">
									<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-nip-lookup aria-label="Pobierz dane firmy z Białej Listy VAT MF">Pobierz dane</button>
								</div>
								<span class="mv-nip-status" data-mv-nip-status aria-live="polite"></span>
								<span class="mv-field-error" data-mv-field-error="nip" role="alert"<?php echo empty( $field_errors['nip'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['nip'] ?? '' ) ); ?></span>
							</div>

							<div class="mv-field<?php echo ! empty( $field_errors['company'] ) ? ' has-error' : ''; ?>">
								<label for="b2b_company">Nazwa firmy *</label>
								<input id="b2b_company" name="company" type="text" required placeholder="np. Flota Kamperowa Sp. z o.o." value="<?php echo esc_attr( (string) ( $submitted_values['company'] ?? '' ) ); ?>">
								<span class="mv-field-error" data-mv-field-error="company" role="alert"<?php echo empty( $field_errors['company'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['company'] ?? '' ) ); ?></span>
							</div>

							<div class="mv-field<?php echo ! empty( $field_errors['email'] ) ? ' has-error' : ''; ?>">
								<label for="b2b_email">Adres e-mail *</label>
								<input id="b2b_email" name="email" type="email" required placeholder="biuro@firma.example" value="<?php echo esc_attr( (string) ( $submitted_values['email'] ?? '' ) ); ?>">
								<span class="mv-field-error" data-mv-field-error="email" role="alert"<?php echo empty( $field_errors['email'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['email'] ?? '' ) ); ?></span>
							</div>

							<div class="mv-field">
								<label for="b2b_phone">Telefon kontaktowy</label>
								<input id="b2b_phone" name="phone" type="tel" placeholder="np. 500 000 000" value="<?php echo esc_attr( (string) ( $submitted_values['phone'] ?? '' ) ); ?>">
							</div>

							<div class="mv-field<?php echo ! empty( $field_errors['fleet_size'] ) ? ' has-error' : ''; ?>">
								<label for="b2b_fleet_size">Liczba pojazdów *</label>
								<input id="b2b_fleet_size" name="fleet_size" type="number" min="1" max="100" step="1" value="<?php echo esc_attr( $raw_fleet_val ); ?>" required data-mv-fleet-size>
								<span class="mv-field-error" data-mv-field-error="fleet_size" role="alert"<?php echo empty( $field_errors['fleet_size'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['fleet_size'] ?? '' ) ); ?></span>
							</div>

							<div class="mv-field mv-field--full">
								<label for="b2b_address_1">Adres siedziby</label>
								<input id="b2b_address_1" name="address" type="text" placeholder="Ulica, kod pocztowy, miasto" value="<?php echo esc_attr( (string) ( $submitted_values['address'] ?? '' ) ); ?>">
							</div>
						</div>

						<?php if ( ! $prefill_eval ) : ?>
							<div class="mv-field">
								<label for="b2b_fleet_class">Klasa pojazdów we flocie</label>
								<select id="b2b_fleet_class" name="fleet_class" data-mv-fleet-class>
									<?php foreach ( $fleet_classes as $fc_key => $fc_label ) : ?>
										<option value="<?php echo esc_attr( $fc_key ); ?>"<?php echo $fc_key === $selected_fleet_cls ? ' selected' : ''; ?>><?php echo esc_html( $fc_label ); ?></option>
									<?php endforeach; ?>
								</select>
								<span class="mv-b2b-inline-hint">Chcesz dokładnie wycenić układ modułów? <a href="<?php echo esc_url( $configurator_url ); ?>">Skonfiguruj 1 szt. w 3D &rarr;</a></span>
							</div>
						<?php endif; ?>

						<fieldset class="mv-fieldgroup">
							<legend class="mv-fieldgroup__legend">Rzut zabudowy / specyfikacja</legend>
							<?php if ( $allow_upload ) : ?>
								<div class="mv-choices">
									<label class="mv-choice<?php echo 'demo' === $selected_bp_mode ? ' is-selected' : ''; ?>">
										<input type="radio" name="blueprint_mode" value="demo"<?php echo 'demo' === $selected_bp_mode ? ' checked' : ''; ?>>
										<span class="mv-choice__body">
											<?php if ( $prefill_eval ) : ?>
												<span class="mv-choice__title">Dołącz specyfikację z mojego układu 3D (PDF)</span>
												<span class="mv-choice__meta">
													Dołącza automatycznie wygenerowaną specyfikację PDF dla wybranego zestawu z konfiguratora 3D — bez wgrywania plików z dysku.
													<a class="mv-b2b-sample-link" href="<?php echo esc_url( $blueprint_pdf_url ); ?>" target="_blank" rel="noopener noreferrer">Podgląd specyfikacji PDF</a>
												</span>
											<?php else : ?>
												<span class="mv-choice__title">Bez załącznika — wycena na podstawie opisu i klasy vana</span>
												<span class="mv-choice__meta">
													Wyślij zapytanie bez pliku z dysku — podczas konsultacji omówimy wymiary lub oprzemy się na standardowym rzucie.
													<a class="mv-b2b-sample-link" href="<?php echo esc_url( $sample_pdf_url ); ?>" target="_blank" rel="noopener noreferrer">Podgląd przykładowego rzutu (PDF)</a>
												</span>
											<?php endif; ?>
										</span>
									</label>
									<label class="mv-choice<?php echo 'upload' === $selected_bp_mode ? ' is-selected' : ''; ?>">
										<input type="radio" name="blueprint_mode" value="upload"<?php echo 'upload' === $selected_bp_mode ? ' checked' : ''; ?>>
										<span class="mv-choice__body">
											<span class="mv-choice__title">Załącz własny rzut / specyfikację (PDF, PNG, JPG do 2 MB)</span>
											<span class="mv-choice__meta">Plik trafia do prywatnego katalogu pracowni bez dostępu publicznego (PDF, PNG lub JPG do 2 MB).</span>
										</span>
									</label>
								</div>
								<div class="mv-field<?php echo ! empty( $field_errors['blueprint_file'] ) ? ' has-error' : ''; ?>" data-mv-upload-row<?php echo 'upload' === $selected_bp_mode ? '' : ' hidden'; ?>>
									<label for="b2b_blueprint_file">Wybierz plik rzutu (PDF / PNG / JPG, do 2 MB) *</label>
									<input id="b2b_blueprint_file" name="blueprint_file" type="file" accept=".pdf,.png,.jpg,.jpeg">
									<span class="mv-field-error" data-mv-field-error="blueprint_file" role="alert"<?php echo empty( $field_errors['blueprint_file'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['blueprint_file'] ?? '' ) ); ?></span>
								</div>
							<?php else : ?>
								<input type="hidden" name="blueprint_mode" value="demo">
								<div class="mv-choice is-selected">
									<span class="mv-choice__body">
										<?php if ( $prefill_eval ) : ?>
											<span class="mv-choice__title">Specyfikacja z mojego układu 3D (PDF)</span>
											<span class="mv-choice__meta">
												Do zapytania zostanie dołączona automatycznie wygenerowana specyfikacja PDF dla wybranego zestawu z konfiguratora 3D.
												<a class="mv-b2b-sample-link" href="<?php echo esc_url( $blueprint_pdf_url ); ?>" target="_blank" rel="noopener noreferrer">Podgląd specyfikacji PDF</a>
											</span>
										<?php else : ?>
											<span class="mv-choice__title">Wycena na podstawie opisu i klasy vana</span>
											<span class="mv-choice__meta">
												Podczas konsultacji omówimy wymiary lub oprzemy się na standardowym rzucie.
												<a class="mv-b2b-sample-link" href="<?php echo esc_url( $sample_pdf_url ); ?>" target="_blank" rel="noopener noreferrer">Podgląd przykładowego rzutu (PDF)</a>
											</span>
										<?php endif; ?>
									</span>
								</div>
							<?php endif; ?>
						</fieldset>

						<div class="mv-field">
							<label for="b2b_notes">Uwagi do zabudowy flotowej</label>
							<textarea id="b2b_notes" name="notes" rows="3" placeholder="Dodatkowe wymagania dotyczące gniazd 230V/12V, zabudowy serwisowej lub harmonogramu dostaw"><?php echo esc_textarea( (string) ( $submitted_values['notes'] ?? '' ) ); ?></textarea>
						</div>

						<div class="mv-consents">
							<label class="mv-checkbox">
								<input type="checkbox" name="rodo_consent" value="1" required<?php echo ! empty( $submitted_values['rodo_consent'] ) ? ' checked' : ''; ?>>
								<span>Wyrażam zgodę na przetworzenie zapytania ofertowego B2B i kontakt zwrotny (RODO). *</span>
							</label>
							<span class="mv-field-error" data-mv-field-error="rodo_consent" role="alert"<?php echo empty( $field_errors['rodo_consent'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['rodo_consent'] ?? '' ) ); ?></span>
							<?php if ( ! \ModuVanCore\Demo_Guards::is_public_demo() ) : ?>
								<label class="mv-checkbox">
									<input type="checkbox" name="newsletter_optin" value="1"<?php echo ! empty( $submitted_values['newsletter_optin'] ) ? ' checked' : ''; ?>>
									<span>Zapisz mnie do newslettera ModuVan (nowe moduły, terminy warsztatów i oferta dla flot).</span>
								</label>
							<?php endif; ?>
						</div>

						<div class="mv-b2b-mobile-summary" data-mv-b2b-mobile-summary>
							<div><span>Pojazdy</span><strong class="mv-mono mv-tabular" data-mv-mobile-fleet-count><?php echo esc_html( (string) $calc_fleet ); ?> szt.</strong></div>
							<div><span>Układ</span><strong data-mv-mobile-fleet-layout><?php echo esc_html( $mobile_layout_label ); ?></strong></div>
							<div><span>Szacunek</span><strong class="mv-mono mv-tabular" data-mv-mobile-fleet-price><?php echo esc_html( $mobile_price_label ); ?></strong></div>
						</div>

						<div class="mv-alert mv-alert--error" data-mv-b2b-error role="alert" tabindex="-1"<?php echo '' === $global_error_msg ? ' hidden' : ''; ?>><?php echo esc_html( $global_error_msg ); ?></div>
						<div class="mv-alert mv-alert--success" data-mv-b2b-success role="status" tabindex="-1"<?php echo '' === $global_success ? ' hidden' : ''; ?>><?php echo esc_html( $global_success ); ?></div>

						<button type="submit" class="mv-btn mv-btn--primary" data-mv-b2b-submit>Wyślij zapytanie o wycenę B2B</button>
					</form>

					<aside class="mv-b2b-aside" aria-label="Kalkulator i podsumowanie wyceny flotowej">
						<div class="mv-b2b-calc-card" data-mv-b2b-calc>
							<p class="mv-section-kicker mv-mono">Szacunek flotowy</p>
							<h3>Podsumowanie zestawu i rabatu</h3>

							<?php if ( is_array( $prefill_eval ) ) : ?>
								<?php $snap = $prefill_eval['snapshot']; ?>
								<ul class="mv-b2b-summary__list">
									<li><strong>Rozmiar vana:</strong> <?php echo esc_html( (string) $snap['van_label'] ); ?></li>
									<li><strong>Moduły:</strong> <?php echo esc_html( implode( ', ', (array) $snap['module_labels'] ) ); ?></li>
									<li><strong>Wykończenie:</strong> <?php echo esc_html( (string) $snap['finish_label'] ); ?></li>
									<?php if ( ! empty( $snap['addon_labels'] ) && is_array( $snap['addon_labels'] ) ) : ?>
										<li><strong>Dodatki:</strong> <?php echo esc_html( implode( ', ', $snap['addon_labels'] ) ); ?></li>
									<?php endif; ?>
									<li><strong>Cena 1 szt.:</strong> <span class="mv-tabular"><?php echo esc_html( $fmt_pln( $unit_price ) ); ?> brutto</span></li>
								</ul>

								<dl class="mv-b2b-calc-rows">
									<div>
										<dt>Liczba pojazdów</dt>
										<dd class="mv-mono mv-tabular" data-mv-fleet-count><?php echo esc_html( (string) $initial_estimate['fleet_size'] ); ?> szt.</dd>
									</div>
									<div>
										<dt>Próg rabatowy</dt>
										<dd><span class="mv-b2b-tier-badge" data-mv-fleet-tier><?php echo esc_html( $initial_estimate['tier_label'] ); ?></span></dd>
									</div>
									<div>
										<dt>Rabat flotowy</dt>
										<dd class="mv-mono mv-tabular" data-mv-fleet-savings>
											<?php
											if ( $initial_estimate['individual_quote'] ) {
												echo 'Indywidualny';
											} elseif ( $initial_estimate['discount_amount_gross'] > 0 ) {
												echo esc_html( '−' . $fmt_pln( $initial_estimate['discount_amount_gross'] ) );
											} else {
												echo '0 zł';
											}
											?>
										</dd>
									</div>
									<div class="mv-b2b-calc-rows__total">
										<dt>Orientacyjnie brutto</dt>
										<dd class="mv-mono mv-tabular" data-mv-fleet-gross><?php echo $initial_estimate['individual_quote'] ? 'Do uzgodnienia' : esc_html( $fmt_pln( (int) $initial_estimate['estimated_total_gross'] ) ); ?></dd>
									</div>
									<div>
										<dt>Szacunek netto (VAT 23%)</dt>
										<dd class="mv-mono mv-tabular" data-mv-fleet-net><?php echo $initial_estimate['individual_quote'] ? 'Do uzgodnienia' : esc_html( $fmt_pln( (int) $initial_estimate['estimated_total_net'] ) ); ?></dd>
									</div>
									<div data-mv-fleet-catalog-row<?php echo $initial_estimate['individual_quote'] ? '' : ' hidden'; ?>>
										<dt>Katalogowo (bez rabatu)</dt>
										<dd class="mv-mono mv-tabular" data-mv-fleet-catalog><?php echo esc_html( $fmt_pln( (int) $initial_estimate['catalog_total_gross'] ) ); ?> brutto</dd>
									</div>
								</dl>

								<a class="mv-btn mv-btn--secondary mv-btn--sm mv-b2b-calc-link" href="<?php echo esc_url( $configurator_url . $edit_config_query ); ?>">Zmień układ w konfiguratorze 3D &rarr;</a>
							<?php else : ?>
								<p class="mv-b2b-calc-empty">Nie wybrano jeszcze konkretnej konfiguracji 3D. Możesz wysłać zapytanie opisowe albo najpierw dobrać moduły w konfiguratorze.</p>
								<dl class="mv-b2b-calc-rows">
									<div>
										<dt>Liczba pojazdów</dt>
										<dd class="mv-mono mv-tabular" data-mv-fleet-count><?php echo esc_html( (string) $initial_estimate['fleet_size'] ); ?> szt.</dd>
									</div>
									<div>
										<dt>Kwalifikujący się próg</dt>
										<dd><span class="mv-b2b-tier-badge" data-mv-fleet-tier><?php echo esc_html( $initial_estimate['tier_label'] ); ?></span></dd>
									</div>
								</dl>
								<ul class="mv-b2b-tiers-list">
									<li><span>3–4 pojazdy</span><strong class="mv-mono">&minus;5%</strong></li>
									<li><span>5–9 pojazdów</span><strong class="mv-mono">&minus;8%</strong></li>
									<li><span>10+ pojazdów</span><strong class="mv-mono">Do uzgodnienia</strong></li>
								</ul>
								<a class="mv-btn mv-btn--secondary mv-btn--sm mv-b2b-calc-link" href="<?php echo esc_url( $configurator_url ); ?>">Otwórz konfigurator 3D &rarr;</a>
							<?php endif; ?>
						</div>

						<div class="mv-b2b-benefits">
							<h3>Dlaczego pracownia ModuVan dla flot?</h3>
							<ul>
								<li><strong>Powtarzalność CNC:</strong> każdy element tniemy z jednego projektu CAD/CAM, co ułatwia serwis i doposażanie kolejnych aut.</li>
								<li><strong>Bezinwazyjny montaż M8:</strong> moduły kotwimy do fabrycznych punktów podłogi — ułatwia to zwrot pojazdów po leasingu.</li>
								<li><strong>Harmonogram dopasowany do floty:</strong> planujemy montaż kolejno pod odbiory aut z salonu lub okna serwisowe firmy.</li>
							</ul>
						</div>
					</aside>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/b2b/quote',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_quote_submission' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/b2b/sample-blueprint',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_sample_blueprint_pdf' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_sample_blueprint_pdf(): void {
		$defaults = $this->catalog->get_catalog()['defaults'];
		$eval     = $this->engine->evaluate( $defaults );
		$pdf_bin  = Quote_Pdf::render( $eval );

		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="moduvan-przykladowy-rzut-demo.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf_bin ) );
		header( 'Cache-Control: public, max-age=3600' );
		echo $pdf_bin; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public function handle_quote_submission( WP_REST_Request $request ): WP_REST_Response {
		$json   = $request->get_json_params();
		$params = is_array( $json ) && [] !== $json ? $json : $request->get_params();
		$result = $this->process_quote_submission( $params, $request->get_file_params() );

		return new WP_REST_Response( $result['payload'], $result['status'] );
	}

	/**
	 * Shared B2B quote validation, persistence, and mail dispatch for REST + POST fallback.
	 *
	 * @param array<string, mixed> $params Submitted fields.
	 * @param array<string, mixed> $files  Uploaded files array.
	 * @return array{status: int, payload: array<string, mixed>}
	 */
	private function process_quote_submission( array $params, array $files ): array {
		$honeypot = trim( (string) ( $params['website'] ?? '' ) );
		if ( '' !== $honeypot ) {
			return [
				'status'  => 422,
				'payload' => [
					'submitted' => false,
					'code'      => 'spam_detected',
					'message'   => 'Zgłoszenie zostało odrzucone przez filtr antyspamowy.',
				],
			];
		}

		$rate_check = $this->check_rate_limit();
		if ( $rate_check ) {
			return [
				'status'  => 429,
				'payload' => $rate_check,
			];
		}

		$company     = sanitize_text_field( (string) ( $params['company'] ?? '' ) );
		$email       = sanitize_email( (string) ( $params['email'] ?? '' ) );
		$phone       = sanitize_text_field( (string) ( $params['phone'] ?? '' ) );
		$address     = sanitize_text_field( (string) ( $params['address'] ?? '' ) );
		$nip_raw     = sanitize_text_field( (string) ( $params['nip'] ?? '' ) );
		$fleet_size  = B2B_Pricing::parse_fleet_size( $params['fleet_size'] ?? null );
		$fleet_class = B2B_Pricing::sanitize_fleet_class( sanitize_text_field( (string) ( $params['fleet_class'] ?? '' ) ) );
		$notes       = sanitize_textarea_field( (string) ( $params['notes'] ?? '' ) );
		$rodo        = filter_var( $params['rodo_consent'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$newsletter  = filter_var( $params['newsletter_optin'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$bp_mode     = sanitize_key( (string) ( $params['blueprint_mode'] ?? 'demo' ) );
		if ( ! in_array( $bp_mode, [ 'demo', 'upload' ], true ) ) {
			$bp_mode = 'demo';
		}

		$field_errors = [];
		$primary_code = 'validation_error';

		if ( '' === $company ) {
			$field_errors['company'] = 'Podaj nazwę firmy.';
		}
		if ( ! is_email( $email ) ) {
			$field_errors['email'] = 'Podaj poprawny adres e-mail.';
		}
		if ( null === $fleet_size ) {
			$field_errors['fleet_size'] = 'Podaj całkowitą liczbę pojazdów od 1 do 100.';
			$primary_code               = 'invalid_fleet_size';
		}
		if ( ! $rodo ) {
			$field_errors['rodo_consent'] = 'Zaznacz wymaganą zgodę na przetworzenie zapytania.';
		}

		$normalized_nip = '';
		if ( '' !== trim( $nip_raw ) ) {
			$nip_check = Nip_Validator::normalize_and_validate( $nip_raw );
			if ( ! $nip_check['valid'] ) {
				$field_errors['nip'] = $nip_check['message'];
				if ( 'validation_error' === $primary_code ) {
					$primary_code = 'invalid_nip';
				}
			} else {
				$normalized_nip = $nip_check['normalized'];
			}
		}

		$bp_file = null;
		if ( 'upload' === $bp_mode ) {
			if ( ! $this->allow_custom_upload() ) {
				$field_errors['blueprint_file'] = 'Wgrywanie własnych plików jest wyłączone w publicznym trybie demo.';
				$primary_code                   = 'upload_disabled_in_public_demo';
			} else {
				$bp_file = isset( $files['blueprint_file'] ) && is_array( $files['blueprint_file'] ) ? $files['blueprint_file'] : null;
				$err     = $bp_file ? (int) ( $bp_file['error'] ?? UPLOAD_ERR_NO_FILE ) : UPLOAD_ERR_NO_FILE;
				if ( ! $bp_file || UPLOAD_ERR_NO_FILE === $err ) {
					$field_errors['blueprint_file'] = 'Dodaj plik PDF, PNG lub JPG (maks. 2 MB) albo wybierz opcję bez wgrywania pliku.';
					$primary_code                   = 'upload_missing';
				}
			}
		}

		if ( [] !== $field_errors ) {
			$first_err = (string) reset( $field_errors );
			return [
				'status'  => 422,
				'payload' => [
					'submitted'    => false,
					'code'         => $primary_code,
					'message'      => count( $field_errors ) > 1 ? 'Popraw zaznaczone pola formularza przed wysyłką.' : $first_err,
					'field_errors' => $field_errors,
				],
			];
		}

		$config_eval = null;
		$van_size    = sanitize_text_field( (string) ( $params['van_size'] ?? '' ) );
		$raw_modules = $params['modules'] ?? [];
		if ( is_string( $raw_modules ) && '' !== trim( $raw_modules ) ) {
			$raw_modules = array_values( array_filter( array_map( 'trim', explode( ',', $raw_modules ) ) ) );
		}
		$raw_addons = $params['addons'] ?? [];
		if ( is_string( $raw_addons ) && '' !== trim( $raw_addons ) ) {
			$raw_addons = array_values( array_filter( array_map( 'trim', explode( ',', $raw_addons ) ) ) );
		} elseif ( ! is_array( $raw_addons ) ) {
			$raw_addons = [];
		}
		if ( '' !== $van_size && is_array( $raw_modules ) && [] !== $raw_modules ) {
			$finish      = sanitize_text_field( (string) ( $params['finish'] ?? 'birch_plywood' ) );
			$config_eval = $this->engine->evaluate(
				[
					'van_size' => $van_size,
					'modules'  => $raw_modules,
					'finish'   => $finish,
					'addons'   => $raw_addons,
				]
			);
			if ( empty( $config_eval['valid'] ) ) {
				return [
					'status'  => (int) ( $config_eval['http_status'] ?? 422 ),
					'payload' => $config_eval,
				];
			}
		}

		$blueprint_ref = is_array( $config_eval ) ? 'specyfikacja-konfiguratora-3d.pdf' : 'sample-demo-blueprint.pdf';
		if ( 'upload' === $bp_mode && is_array( $bp_file ) ) {
			$upload_res = $this->store_private_upload( $bp_file );
			if ( is_wp_error( $upload_res ) ) {
				return [
					'status'  => 422,
					'payload' => [
						'submitted'    => false,
						'code'         => $upload_res->get_error_code(),
						'message'      => $upload_res->get_error_message(),
						'field_errors' => [ 'blueprint_file' => $upload_res->get_error_message() ],
					],
				];
			}
			$blueprint_ref = $upload_res;
		}

		$unit_price     = is_array( $config_eval ) ? (int) ( $config_eval['snapshot']['total_price'] ?? 0 ) : 0;
		$fleet_estimate = B2B_Pricing::calculate_fleet_estimate( $unit_price, (int) $fleet_size );

		$post_id = wp_insert_post(
			[
				'post_type'    => self::CPT_SLUG,
				'post_status'  => 'private',
				'post_title'   => sprintf( 'Zapytanie B2B: %s (%d szt.)', $company, $fleet_size ),
				'post_content' => $notes,
			],
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return [
				'status'  => 500,
				'payload' => [
					'submitted' => false,
					'code'      => 'save_failed',
					'message'   => $post_id->get_error_message(),
				],
			];
		}

		update_post_meta( $post_id, '_b2b_company', $company );
		update_post_meta( $post_id, '_b2b_nip', $normalized_nip );
		update_post_meta( $post_id, '_b2b_email', $email );
		update_post_meta( $post_id, '_b2b_phone', $phone );
		update_post_meta( $post_id, '_b2b_address', $address );
		update_post_meta( $post_id, '_b2b_fleet_size', $fleet_size );
		update_post_meta( $post_id, '_b2b_fleet_class', $fleet_class );
		update_post_meta( $post_id, '_b2b_blueprint_mode', $bp_mode );
		update_post_meta( $post_id, '_b2b_blueprint_ref', $blueprint_ref );
		update_post_meta( $post_id, '_b2b_fleet_estimate', wp_json_encode( $fleet_estimate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( is_array( $config_eval ) ) {
			update_post_meta( $post_id, '_b2b_config_snapshot', wp_json_encode( $config_eval['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}

		$brevo_result = null;
		if ( $newsletter && ! \ModuVanCore\Demo_Guards::is_public_demo() ) {
			$brevo_result = $this->brevo->subscribe(
				$email,
				[
					'COMPANY'    => $company,
					'FLEET_SIZE' => $fleet_size,
				]
			);
		}

		$this->send_quote_emails(
			$post_id,
			[
				'company'        => $company,
				'nip'            => $normalized_nip,
				'email'          => $email,
				'phone'          => $phone,
				'address'        => $address,
				'fleet_size'     => $fleet_size,
				'fleet_class'    => $fleet_class,
				'blueprint_mode' => $bp_mode,
				'blueprint_ref'  => $blueprint_ref,
				'notes'          => $notes,
				'snapshot'       => is_array( $config_eval ) ? ( $config_eval['snapshot'] ?? null ) : null,
				'fleet_estimate' => $fleet_estimate,
				'brevo'          => $brevo_result,
			]
		);

		return [
			'status'  => 200,
			'payload' => [
				'submitted'      => true,
				'quote_id'       => $post_id,
				'blueprint_ref'  => $blueprint_ref,
				'fleet_estimate' => $fleet_estimate,
				'brevo'          => $brevo_result,
				'message'        => sprintf( 'Zapytanie B2B #%d zostało przyjęte. Potwierdzenie i podsumowanie wysłaliśmy na podany adres e-mail.', $post_id ),
			],
		];
	}

	private function allow_custom_upload(): bool {
		if ( ! \ModuVanCore\Demo_Guards::is_public_demo() ) {
			return true;
		}
		if ( defined( 'MODUVAN_ALLOW_PUBLIC_UPLOAD' ) && MODUVAN_ALLOW_PUBLIC_UPLOAD ) {
			return true;
		}
		return '1' === getenv( 'MODUVAN_ALLOW_PUBLIC_UPLOAD' );
	}

	/**
	 * Send full summary notifications to controlled studio inbox and (in local/test env) client inbox.
	 *
	 * @param array<string, mixed> $ctx Submission summary data.
	 */
	private function send_quote_emails( int $post_id, array $ctx ): void {
		$admin_email = (string) get_option( 'admin_email', 'admin@moduvan.local' );
		$classes     = B2B_Pricing::allowed_fleet_classes();
		$class_label = '' !== (string) $ctx['fleet_class'] ? ( $classes[ $ctx['fleet_class'] ] ?? $ctx['fleet_class'] ) : 'wg konfiguratora / opisu';
		$est         = $ctx['fleet_estimate'];
		$snap        = $ctx['snapshot'];

		$config_lines = [ 'Konfiguracja 3D: brak (wycena wg klasy vana / opisu)' ];
		if ( is_array( $snap ) ) {
			$config_lines = [
				'Konfiguracja 3D:',
				' - Rozmiar vana: ' . (string) ( $snap['van_label'] ?? '' ),
				' - Moduły: ' . implode( ', ', (array) ( $snap['module_labels'] ?? [] ) ),
				' - Wykończenie: ' . (string) ( $snap['finish_label'] ?? '' ),
			];
			if ( ! empty( $snap['addon_labels'] ) && is_array( $snap['addon_labels'] ) ) {
				$config_lines[] = ' - Dodatki: ' . implode( ', ', $snap['addon_labels'] );
			}
			$config_lines[] = ' - Cena katalogowa 1 szt.: ' . number_format( (int) ( $snap['total_price'] ?? 0 ), 0, ',', ' ' ) . ' zł brutto';
		}

		$est_lines = [
			'Próg flotowy: ' . (string) ( $est['tier_label'] ?? '' ),
		];
		if ( ! empty( $est['individual_quote'] ) ) {
			$est_lines[] = 'Szacunek floty: Do uzgodnienia (indywidualny rabat)';
			if ( ! empty( $est['catalog_total_gross'] ) ) {
				$est_lines[] = 'Wartość katalogowa (bez rabatu): ' . number_format( (int) $est['catalog_total_gross'], 0, ',', ' ' ) . ' zł brutto';
			}
		} elseif ( ! empty( $est['has_price'] ) ) {
			$est_lines[] = 'Szacunek floty brutto: ' . number_format( (int) $est['estimated_total_gross'], 0, ',', ' ' ) . ' zł (oszczędność: ' . number_format( (int) $est['discount_amount_gross'], 0, ',', ' ' ) . ' zł)';
			$est_lines[] = 'Szacunek netto (VAT 23%): ' . number_format( (int) $est['estimated_total_net'], 0, ',', ' ' ) . ' zł';
		}

		$brevo_line = is_array( $ctx['brevo'] )
			? sprintf( 'Newsletter Brevo: %s (%s)', ! empty( $ctx['brevo']['ok'] ) ? 'zapisano' : 'błąd', (string) ( $ctx['brevo']['mode'] ?? '' ) )
			: 'Newsletter Brevo: nie wybrano';

		$admin_body = implode(
			"\n",
			array_merge(
				[
					"Nowe zapytanie B2B (#{$post_id})",
					'Firma: ' . $ctx['company'],
					'NIP: ' . ( '' !== $ctx['nip'] ? $ctx['nip'] : 'brak' ),
					'E-mail: ' . $ctx['email'],
					'Telefon: ' . ( '' !== $ctx['phone'] ? $ctx['phone'] : 'brak' ),
					'Adres: ' . ( '' !== $ctx['address'] ? $ctx['address'] : 'brak' ),
					sprintf( 'Liczba pojazdów: %d (%s)', (int) $ctx['fleet_size'], $class_label ),
					'Tryb rzutu: ' . $ctx['blueprint_mode'] . ' (' . $ctx['blueprint_ref'] . ')',
				],
				$config_lines,
				$est_lines,
				[
					$brevo_line,
					'Uwagi: ' . ( '' !== $ctx['notes'] ? $ctx['notes'] : 'brak' ),
				]
			)
		) . "\n";

		wp_mail( $admin_email, "ModuVan B2B: zapytanie #{$post_id} ({$ctx['company']})", $admin_body );

		if ( \ModuVanCore\Demo_Guards::allows_client_email() ) {
			$client_bp_label = 'upload' === $ctx['blueprint_mode']
				? 'plik własny (' . $ctx['blueprint_ref'] . ')'
				: ( 'specyfikacja-konfiguratora-3d.pdf' === $ctx['blueprint_ref']
					? 'specyfikacja PDF z konfiguratora 3D'
					: 'bez załącznika (wycena na podstawie opisu / standardowego rzutu)' );

			$client_body = implode(
				"\n",
				array_merge(
					[
						"Potwierdzenie zapytania B2B #{$post_id} — ModuVan",
						'',
						'Dziękujemy za przesłanie zapytania flotowego dla firmy: ' . $ctx['company'] . '.',
						sprintf( 'Liczba pojazdów: %d (%s)', (int) $ctx['fleet_size'], $class_label ),
					],
					$config_lines,
					$est_lines,
					[
						'Załączona specyfikacja: ' . $client_bp_label,
						'',
						'Nasz zespół skontaktuje się w dni robocze w celu potwierdzenia terminu i szczegółów oferty.',
					]
				)
			) . "\n";

			wp_mail( (string) $ctx['email'], "ModuVan: potwierdzenie zapytania B2B #{$post_id}", $client_body );
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function check_rate_limit(): ?array {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return null;
		}
		$ip = sanitize_text_field( (string) ( $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1' ) );
		if ( '' === $ip ) {
			return null;
		}
		$key   = 'mv_b2b_rl_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 10 ) {
			return [
				'submitted' => false,
				'code'      => 'rate_limited',
				'message'   => 'Zbyt wiele zapytań z tego adresu w krótkim czasie. Odczekaj kilka minut.',
			];
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		return null;
	}

	/**
	 * Store uploaded blueprint inside a non-public directory with strict MIME/size checks.
	 *
	 * @param array<string, mixed> $file Uploaded file array.
	 * @return string|\WP_Error Stored filename or error.
	 */
	private function store_private_upload( array $file ) {
		if ( ! empty( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new \WP_Error( 'upload_error', 'Nie udało się przesłać pliku rzutu (sprawdź rozmiar do 2 MB).' );
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 || $size > self::MAX_UPLOAD_SIZE ) {
			return new \WP_Error( 'upload_too_large', 'Maksymalny rozmiar pliku rzutu to 2 MB.' );
		}

		$orig_name = (string) ( $file['name'] ?? '' );
		$ext       = strtolower( pathinfo( $orig_name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'pdf', 'png', 'jpg', 'jpeg' ], true ) ) {
			return new \WP_Error( 'upload_invalid_ext', 'Dozwolone formaty pliku rzutu to PDF, PNG oraz JPG.' );
		}

		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$mime = function_exists( 'mime_content_type' ) && is_file( $tmp ) ? (string) mime_content_type( $tmp ) : '';
		if ( ! in_array( $mime, [ 'application/pdf', 'image/png', 'image/jpeg' ], true ) ) {
			return new \WP_Error( 'upload_invalid_mime', 'Niedozwolony typ zawartości pliku.' );
		}

		$dir = $this->get_private_upload_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Require all denied\nDeny from all\n" );
		}
		$index_php = $dir . '/index.php';
		if ( ! file_exists( $index_php ) ) {
			file_put_contents( $index_php, "<?php\n// Silence is golden.\n" );
		}

		$stored_name = 'b2b-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 10, false, false ) . '.' . $ext;
		$dest        = $dir . '/' . $stored_name;
		if ( ! @move_uploaded_file( $tmp, $dest ) && ! @rename( $tmp, $dest ) ) {
			return new \WP_Error( 'upload_move_failed', 'Nie udało się zapisać pliku w prywatnym katalogu.' );
		}

		return $stored_name;
	}

	private function get_private_upload_dir(): string {
		$upload_dir = wp_upload_dir();
		return rtrim( (string) $upload_dir['basedir'], '/' ) . '/moduvan-private-b2b';
	}
}
