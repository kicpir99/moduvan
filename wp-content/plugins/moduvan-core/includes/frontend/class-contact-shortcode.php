<?php
/**
 * Shortcode [moduvan_contact], native POST fallback, and REST endpoint /moduvan/v1/contact.
 *
 * @package moduvan-core
 */

declare(strict_types=1);

namespace ModuVanCore\Frontend;

use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Contact_Shortcode {

	/**
	 * Holds native POST fallback state between template_redirect and shortcode render.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $fallback_state = null;

	public function register(): void {
		add_shortcode( 'moduvan_contact', [ $this, 'render_shortcode' ] );
		add_action( 'template_redirect', [ $this, 'handle_post_fallback' ] );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Handle non-JS native POST submission before HTML output and apply PRG redirect on success.
	 */
	public function handle_post_fallback(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$is_post_fallback = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) && isset( $_POST['mv_contact_post_submit'] );
		if ( ! $is_post_fallback ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_post = wp_unslash( $_POST );
		$raw_post = is_array( $raw_post ) ? $raw_post : [];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce = isset( $_POST['mv_contact_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mv_contact_nonce'] ) ) : '';
		if ( ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, 'mv_contact_post' ) ) {
			$this->fallback_state = [
				'feedback_type'    => 'error',
				'feedback_msg'     => 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.',
				'field_errors'     => [],
				'submitted_values' => $raw_post,
			];
			return;
		}

		$res     = $this->process_contact_submission( $raw_post );
		$payload = $res['payload'];
		if ( ! empty( $payload['sent'] ) ) {
			$base_url     = function_exists( 'is_singular' ) && is_singular() ? (string) get_permalink() : home_url( '/kontakt/' );
			$redirect_url = add_query_arg( 'mv_contact_sent', '1', $base_url ) . '#formularz-kontaktowy';
			if ( function_exists( 'wp_safe_redirect' ) ) {
				wp_safe_redirect( $redirect_url );
				exit;
			}
			$this->fallback_state = [
				'feedback_type'    => 'success',
				'feedback_msg'     => (string) ( $payload['message'] ?? $this->get_success_message() ),
				'field_errors'     => [],
				'submitted_values' => [],
			];
			return;
		}

		$this->fallback_state = [
			'feedback_type'    => 'error',
			'feedback_msg'     => (string) ( $payload['message'] ?? 'Sprawdź poprawność pól formularza.' ),
			'field_errors'     => is_array( $payload['field_errors'] ?? null ) ? $payload['field_errors'] : [],
			'submitted_values' => $raw_post,
		];
	}

	public function register_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/contact',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_submit' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_submit( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) || [] === $params ) {
			$params = $request->get_body_params();
		}

		$result = $this->process_contact_submission( is_array( $params ) ? $params : [] );
		return new WP_REST_Response( $result['payload'], $result['status'] );
	}

	/**
	 * Validate and dispatch contact submission for both REST and native POST fallback.
	 *
	 * @param array<string, mixed> $params Raw request parameters.
	 * @return array{status: int, payload: array<string, mixed>}
	 */
	private function process_contact_submission( array $params ): array {
		$honeypot = trim( (string) ( $params['website'] ?? '' ) );
		if ( '' !== $honeypot ) {
			return [
				'status'  => 422,
				'payload' => [
					'sent'    => false,
					'code'    => 'spam_detected',
					'message' => 'Zgłoszenie zostało odrzucone przez filtr antyspamowy.',
				],
			];
		}

		$rate_limit = $this->check_rate_limit();
		if ( $rate_limit ) {
			return [
				'status'  => 429,
				'payload' => $rate_limit,
			];
		}

		if ( ( ! isset( $params['name'] ) || '' === trim( (string) $params['name'] ) ) && isset( $params['contact_name'] ) ) {
			$params['name'] = $params['contact_name'];
		}

		$validation = Contact_Rules::validate_submission( $params );
		if ( ! $validation['valid'] ) {
			$field_errors = $validation['field_errors'];
			$first_error  = (string) reset( $field_errors );
			return [
				'status'  => 422,
				'payload' => [
					'sent'         => false,
					'code'         => 'invalid_input',
					'message'      => count( $field_errors ) > 1 ? 'Popraw zaznaczone pola formularza przed wysłaniem.' : $first_error,
					'field_errors' => $field_errors,
				],
			];
		}

		$clean   = $validation['clean'];
		$to      = sanitize_email( (string) get_option( 'admin_email', 'admin@moduvan.local' ) );
		$subject = sprintf( '[ModuVan Kontakt] %s: %s', $clean['topic_label'], $clean['name'] );
		$body    = implode(
			"\n",
			[
				'Nowa wiadomość z formularza kontaktowego ModuVan:',
				'',
				'Nadawca: ' . $clean['name'],
				'E-mail: ' . $clean['email'],
				'Telefon: ' . ( '' !== $clean['phone'] ? $clean['phone'] : 'brak' ),
				'Temat: ' . $clean['topic_label'],
				'',
				'Treść wiadomości:',
				$clean['message'],
			]
		);

		$safe_name = Contact_Rules::sanitize_header_name( $clean['name'] );
		$reply_to  = '' !== $safe_name ? sprintf( 'Reply-To: %s <%s>', $safe_name, $clean['email'] ) : 'Reply-To: ' . $clean['email'];
		$headers   = [
			'Content-Type: text/plain; charset=UTF-8',
			$reply_to,
		];

		$sent = wp_mail( $to, $subject, $body, $headers );
		if ( ! $sent ) {
			return [
				'status'  => 500,
				'payload' => [
					'sent'    => false,
					'code'    => 'mail_failed',
					'message' => 'Nie udało się wysłać wiadomości. Spróbuj ponownie za chwilę.',
				],
			];
		}

		if ( $this->allow_client_email_dispatch() ) {
			$client_body = implode(
				"\n",
				[
					'Potwierdzenie otrzymania wiadomości — ModuVan',
					'',
					'Dziękujemy za kontakt z pracownią ModuVan. Otrzymaliśmy Twoje zapytanie w temacie: ' . $clean['topic_label'] . '.',
					'Treść:',
					$clean['message'],
					'',
					'Odpowiemy na podany adres e-mail w dni robocze w ciągu 24 godzin.',
				]
			);
			$client_sent = wp_mail(
				$clean['email'],
				'ModuVan: potwierdzenie otrzymania wiadomości',
				$client_body,
				[ 'Content-Type: text/plain; charset=UTF-8' ]
			);
			if ( ! $client_sent ) {
				error_log( sprintf( '[moduvan-contact] Failed to send client confirmation email to %s', $clean['email'] ) );
			}
		}

		return [
			'status'  => 200,
			'payload' => [
				'sent'    => true,
				'message' => $this->get_success_message(),
			],
		];
	}

	private function get_success_message(): string {
		return 'Wiadomość została wysłana. Odpowiemy w dni robocze w ciągu 24 godzin.';
	}

	public function render_shortcode(): string {
		$configurator_url = home_url( '/konfigurator/' );
		$booking_url      = home_url( '/rezerwacja/' );
		$b2b_url          = home_url( '/wycena-b2b/' );
		$privacy_url      = function_exists( 'get_privacy_policy_url' ) && '' !== (string) get_privacy_policy_url()
			? (string) get_privacy_policy_url()
			: home_url( '/polityka-prywatnosci/' );
		$topics           = Contact_Rules::allowed_topics();

		$submitted_values = [];
		$field_errors     = [];
		$feedback_msg     = '';
		$feedback_type    = '';

		if ( is_array( $this->fallback_state ) ) {
			$submitted_values = is_array( $this->fallback_state['submitted_values'] ?? null ) ? $this->fallback_state['submitted_values'] : [];
			$field_errors     = is_array( $this->fallback_state['field_errors'] ?? null ) ? $this->fallback_state['field_errors'] : [];
			$feedback_msg     = (string) ( $this->fallback_state['feedback_msg'] ?? '' );
			$feedback_type    = (string) ( $this->fallback_state['feedback_type'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_GET['mv_contact_sent'] ) && '1' === (string) $_GET['mv_contact_sent'] ) {
			$feedback_type = 'success';
			$feedback_msg  = $this->get_success_message();
		}

		$selected_topic = (string) ( $submitted_values['topic'] ?? 'konsultacja' );
		if ( ! array_key_exists( $selected_topic, $topics ) ) {
			$selected_topic = 'konsultacja';
		}

		ob_start();
		?>
		<div class="mv-contact-page">
			<section class="mv-hero-band mv-hero-band--compact mv-contact-hero" aria-labelledby="mv-contact-title">
				<div class="mv-hero-split mv-contact-hero__inner">
					<div class="mv-hero-split__copy">
						<p class="mv-hero-split__spec mv-mono">Zabudowy modułowe L1 i L2H2 · Konfigurator 3D · Pomiar w Krakowie</p>
						<h1 id="mv-contact-title" class="mv-hero-split__title">Kontakt z pracownią ModuVan</h1>
						<p class="mv-hero-split__lead">
							Masz pytania o dopasowanie modułów do konkretnego rocznika busa, wysyłkę paletową albo termin wizyty? Napisz przez formularz lub przejdź prosto do wyceny.
						</p>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--copper-dark" href="#formularz-kontaktowy">Napisz wiadomość</a>
							<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( $booking_url ); ?>">Umów bezpłatny pomiar &rarr;</a>
						</div>
					</div>
					<div class="mv-realizacje-stats" aria-label="Informacje o pracowni i ścieżkach kontaktu">
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">Pomiar 45 min</strong>
							<span>bezpłatna weryfikacja kotew M8 przed cięciem CNC</span>
						</div>
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">Wycena 3D i B2B</strong>
							<span>kosztorys pojedynczy lub flotowy w przeglądarce</span>
						</div>
						<div class="mv-realizacje-stat">
							<strong class="mv-mono">Odpowiedź w 24 h</strong>
							<span>w dni robocze bezpośrednio z pracowni w Krakowie</span>
						</div>
					</div>
				</div>
			</section>

			<section class="mv-contact-wrap" aria-label="Dane pracowni i formularz kontaktowy">
				<div class="mv-contact-grid">
					<div class="mv-contact-info" data-mv-reveal>
						<div class="mv-contact-details-card">
							<div class="mv-contact-details-card__head">
								<h2>Dane pracowni</h2>
							</div>
							<dl class="mv-contact-details">
								<div class="mv-contact-detail">
									<dt>
										<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
										<span>Pracownia montażowa</span>
									</dt>
									<dd>ul. Przykładowa 12, 30-001 Kraków<br>Poniedziałek – piątek, <span class="mv-mono">8:00–16:00</span></dd>
								</div>

								<div class="mv-contact-detail">
									<dt>
										<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
										<span>E-mail i telefon</span>
									</dt>
									<dd>kontakt@moduvan.example<br><span class="mv-mono">+48 12 000 00 00</span></dd>
								</div>
							</dl>
						</div>

						<div class="mv-contact-routes">
							<h2>Wybierz najszybszą ścieżkę</h2>
							<ul class="mv-contact-routes__list">
								<li>
									<a class="mv-contact-route-item" href="<?php echo esc_url( $configurator_url ); ?>">
										<span class="mv-contact-route-item__copy">
											<strong>Konfigurator 3D</strong>
											<span>Dobierz moduły L1 lub L2H2, sprawdź kolizje i policz cenę zestawu.</span>
										</span>
										<span class="mv-contact-route-item__arrow" aria-hidden="true">
											<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
										</span>
									</a>
								</li>
								<li>
									<a class="mv-contact-route-item" href="<?php echo esc_url( $booking_url ); ?>">
										<span class="mv-contact-route-item__copy">
											<strong>Pomiar laserowy w Krakowie</strong>
											<span>Zarezerwuj 45-minutową weryfikację kotew M8 na żywo w pracowni.</span>
										</span>
										<span class="mv-contact-route-item__arrow" aria-hidden="true">
											<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
										</span>
									</a>
								</li>
								<li>
									<a class="mv-contact-route-item" href="<?php echo esc_url( $b2b_url ); ?>">
										<span class="mv-contact-route-item__copy">
											<strong>Wycena B2B i flot</strong>
											<span>Sprawdź progi rabatowe &minus;5% / &minus;8% od 3 pojazdów lub wycenę 10+.</span>
										</span>
										<span class="mv-contact-route-item__arrow" aria-hidden="true">
											<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
										</span>
									</a>
								</li>
							</ul>
						</div>
					</div>

					<div id="formularz-kontaktowy" class="mv-card mv-contact-card" data-mv-reveal>
						<h2>Wyślij wiadomość</h2>
						<form class="mv-contact-form" method="post" action="#formularz-kontaktowy" data-mv-contact-form novalidate>
							<?php if ( function_exists( 'wp_nonce_field' ) ) : ?>
								<?php wp_nonce_field( 'mv_contact_post', 'mv_contact_nonce' ); ?>
							<?php endif; ?>
							<input type="hidden" name="mv_contact_post_submit" value="1">

							<div class="mv-hp-field" aria-hidden="true">
								<label for="mv-contact-website">Strona internetowa (zostaw puste)</label>
								<input id="mv-contact-website" name="website" type="text" tabindex="-1" autocomplete="off" value="">
							</div>

							<div class="mv-contact-row">
								<div class="mv-field<?php echo ! empty( $field_errors['name'] ) ? ' has-error' : ''; ?>">
									<label for="mv-contact-name">Imię i nazwisko *</label>
									<input id="mv-contact-name" name="contact_name" type="text" autocomplete="name" required placeholder="np. Jan Kowalski" value="<?php echo esc_attr( (string) ( $submitted_values['contact_name'] ?? $submitted_values['name'] ?? '' ) ); ?>" aria-invalid="<?php echo ! empty( $field_errors['name'] ) ? 'true' : 'false'; ?>"<?php echo ! empty( $field_errors['name'] ) ? ' aria-describedby="mv-contact-err-name"' : ''; ?>>
									<span id="mv-contact-err-name" class="mv-field-error" data-mv-field-error="name" role="alert"<?php echo empty( $field_errors['name'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['name'] ?? '' ) ); ?></span>
								</div>

								<div class="mv-field<?php echo ! empty( $field_errors['email'] ) ? ' has-error' : ''; ?>">
									<label for="mv-contact-email">Adres e-mail *</label>
									<input id="mv-contact-email" name="email" type="email" autocomplete="email" required placeholder="jan@example.com" value="<?php echo esc_attr( (string) ( $submitted_values['email'] ?? '' ) ); ?>" aria-invalid="<?php echo ! empty( $field_errors['email'] ) ? 'true' : 'false'; ?>"<?php echo ! empty( $field_errors['email'] ) ? ' aria-describedby="mv-contact-err-email"' : ''; ?>>
									<span id="mv-contact-err-email" class="mv-field-error" data-mv-field-error="email" role="alert"<?php echo empty( $field_errors['email'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['email'] ?? '' ) ); ?></span>
								</div>
							</div>

							<div class="mv-contact-row">
								<div class="mv-field<?php echo ! empty( $field_errors['phone'] ) ? ' has-error' : ''; ?>">
									<label for="mv-contact-phone">Telefon kontaktowy (opcjonalnie)</label>
									<input id="mv-contact-phone" name="phone" type="tel" autocomplete="tel" placeholder="np. +48 500 000 000" value="<?php echo esc_attr( (string) ( $submitted_values['phone'] ?? '' ) ); ?>" aria-invalid="<?php echo ! empty( $field_errors['phone'] ) ? 'true' : 'false'; ?>"<?php echo ! empty( $field_errors['phone'] ) ? ' aria-describedby="mv-contact-err-phone"' : ''; ?>>
									<span id="mv-contact-err-phone" class="mv-field-error" data-mv-field-error="phone" role="alert"<?php echo empty( $field_errors['phone'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['phone'] ?? '' ) ); ?></span>
								</div>

								<div class="mv-field<?php echo ! empty( $field_errors['topic'] ) ? ' has-error' : ''; ?>">
									<label for="mv-contact-topic">Temat zapytania</label>
									<select id="mv-contact-topic" name="topic" aria-invalid="<?php echo ! empty( $field_errors['topic'] ) ? 'true' : 'false'; ?>"<?php echo ! empty( $field_errors['topic'] ) ? ' aria-describedby="mv-contact-err-topic"' : ''; ?>>
										<?php foreach ( $topics as $t_key => $t_label ) : ?>
											<option value="<?php echo esc_attr( $t_key ); ?>"<?php echo $t_key === $selected_topic ? ' selected' : ''; ?>><?php echo esc_html( $t_label ); ?></option>
										<?php endforeach; ?>
									</select>
									<span id="mv-contact-err-topic" class="mv-field-error" data-mv-field-error="topic" role="alert"<?php echo empty( $field_errors['topic'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['topic'] ?? '' ) ); ?></span>
								</div>
							</div>

							<div class="mv-field<?php echo ! empty( $field_errors['message'] ) ? ' has-error' : ''; ?>">
								<label for="mv-contact-message">Wiadomość *</label>
								<textarea id="mv-contact-message" name="message" rows="5" maxlength="<?php echo esc_attr( (string) Contact_Rules::MAX_MESSAGE_LENGTH ); ?>" required placeholder="Opisz model busa (L1 lub L2H2), rocznik oraz planowany układ lub pytanie techniczne." aria-invalid="<?php echo ! empty( $field_errors['message'] ) ? 'true' : 'false'; ?>"<?php echo ! empty( $field_errors['message'] ) ? ' aria-describedby="mv-contact-err-message"' : ''; ?>><?php echo esc_textarea( (string) ( $submitted_values['message'] ?? '' ) ); ?></textarea>
								<span id="mv-contact-err-message" class="mv-field-error" data-mv-field-error="message" role="alert"<?php echo empty( $field_errors['message'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['message'] ?? '' ) ); ?></span>
							</div>

							<div class="mv-field mv-field--checkbox<?php echo ! empty( $field_errors['rodo'] ) ? ' has-error' : ''; ?>">
								<label class="mv-checkbox mv-contact-consent">
									<input type="checkbox" name="rodo" value="1" required<?php echo ! empty( $submitted_values['rodo'] ) ? ' checked' : ''; ?> aria-invalid="<?php echo ! empty( $field_errors['rodo'] ) ? 'true' : 'false'; ?>"<?php echo ! empty( $field_errors['rodo'] ) ? ' aria-describedby="mv-contact-err-rodo"' : ''; ?>>
									<span>Akceptuję kontakt zwrotny w celu odpowiedzi na zapytanie (zgodnie z RODO). * <a href="<?php echo esc_url( $privacy_url ); ?>" target="_blank" rel="noopener noreferrer">Polityka prywatności</a></span>
								</label>
								<span id="mv-contact-err-rodo" class="mv-field-error" data-mv-field-error="rodo" role="alert"<?php echo empty( $field_errors['rodo'] ) ? ' hidden' : ''; ?>><?php echo esc_html( (string) ( $field_errors['rodo'] ?? '' ) ); ?></span>
							</div>

							<div class="mv-alert<?php echo '' !== $feedback_type ? ' mv-alert--' . esc_attr( $feedback_type ) : ''; ?>" data-mv-contact-feedback role="status" aria-live="polite" tabindex="-1"<?php echo '' === $feedback_msg ? ' hidden' : ''; ?>><?php echo esc_html( $feedback_msg ); ?></div>

							<div class="mv-contact-form__footer">
								<button type="submit" class="mv-btn mv-btn--primary mv-contact-submit" data-mv-contact-submit>Wyślij wiadomość</button>
								<p class="mv-contact-submit-hint">Pola oznaczone * są wymagane.</p>
							</div>
						</form>
					</div>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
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
		$key   = 'mv_contact_rl_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= 8 ) {
			return [
				'sent'    => false,
				'code'    => 'rate_limited',
				'message' => 'Zbyt wiele wiadomości z tego adresu w krótkim czasie. Odczekaj kilka minut.',
			];
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		return null;
	}

	private function is_demo_mode(): bool {
		return ( defined( 'MODUVAN_DEMO_MODE' ) && MODUVAN_DEMO_MODE ) || getenv( 'MODUVAN_DEMO_MODE' ) === '1';
	}

	private function allow_client_email_dispatch(): bool {
		if ( ! $this->is_demo_mode() ) {
			return true;
		}
		$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'local';
		if ( in_array( $env, [ 'local', 'development' ], true ) ) {
			return true;
		}
		return getenv( 'MODUVAN_ALLOW_PUBLIC_CLIENT_EMAIL' ) === '1';
	}
}
