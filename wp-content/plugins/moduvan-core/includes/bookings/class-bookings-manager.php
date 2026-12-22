<?php
/**
 * Measurement slot bookings, workshop editions, capacity enforcement, and voucher redemption.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Bookings;

use DateTimeImmutable;
use DateTimeZone;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages /rezerwacja/ and /warsztaty/ shortcodes, CPTs, and REST endpoints.
 */
final class Bookings_Manager {

	public const CPT_BOOKING         = 'moduvan_booking';
	public const CPT_WORKSHOP        = 'moduvan_workshop';
	public const OPT_DEMO_VOUCHERS   = 'moduvan_demo_vouchers';
	public const OPT_REDEEMED        = 'moduvan_redeemed_vouchers';

	public function register(): void {
		add_action( 'init', [ $this, 'register_cpts' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_shortcode( 'moduvan_measurement_booking', [ $this, 'render_measurement_shortcode' ] );
		add_shortcode( 'moduvan_workshops', [ $this, 'render_workshops_shortcode' ] );
	}

	public function register_cpts(): void {
		register_post_type(
			self::CPT_WORKSHOP,
			[
				'labels'    => [
					'name'          => 'Edycje warsztatów',
					'singular_name' => 'Warsztat',
				],
				'public'    => false,
				'show_ui'   => true,
				'supports'  => [ 'title', 'editor', 'custom-fields' ],
				'menu_icon' => 'dashicons-hammer',
			]
		);

		register_post_type(
			self::CPT_BOOKING,
			[
				'labels'    => [
					'name'          => 'Rezerwacje i zapisy',
					'singular_name' => 'Rezerwacja',
				],
				'public'    => false,
				'show_ui'   => true,
				'supports'  => [ 'title', 'custom-fields' ],
				'menu_icon' => 'dashicons-calendar-alt',
			]
		);
	}

	public function register_rest_routes(): void {
		register_rest_route(
			'moduvan/v1',
			'/bookings/slots',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_get_slots' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/bookings/measurement',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_book_measurement' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/bookings/workshops',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_get_workshops' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/bookings/workshop',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_register_workshop' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'moduvan/v1',
			'/bookings/voucher-check',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_check_voucher' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	public function handle_get_slots( WP_REST_Request $request ): WP_REST_Response {
		$date = sanitize_text_field( (string) ( $request->get_param( 'date' ) ?? $this->next_business_day() ) );
		return new WP_REST_Response( $this->build_slots_payload( $date ), 200 );
	}

	public function handle_book_measurement( WP_REST_Request $request ): WP_REST_Response {
		$params    = $this->extract_params( $request );
		$date      = sanitize_text_field( (string) ( $params['date'] ?? '' ) );
		$time      = sanitize_text_field( (string) ( $params['time'] ?? '' ) );
		$name      = sanitize_text_field( (string) ( $params['name'] ?? '' ) );
		$email     = sanitize_email( (string) ( $params['email'] ?? '' ) );
		$phone     = sanitize_text_field( (string) ( $params['phone'] ?? '' ) );
		$van_model = sanitize_text_field( (string) ( $params['van_model'] ?? '' ) );
		$rodo      = filter_var( $params['rodo_consent'] ?? false, FILTER_VALIDATE_BOOLEAN );

		$scope_labels = [
			'configurator_set' => 'Montaż zestawu z konfiguratora 3D',
			'custom_build'     => 'Zabudowa indywidualna na wymiar',
			'consultation'     => 'Sama konsultacja i pomiar',
		];
		$raw_scope   = sanitize_key( (string) ( $params['visit_scope'] ?? 'configurator_set' ) );
		$visit_scope = array_key_exists( $raw_scope, $scope_labels ) ? $raw_scope : 'configurator_set';

		$size_labels = [
			'L1'    => 'L1 (kompakt, ok. 2,4 m)',
			'L2H2'  => 'L2H2 (standard, ok. 3,1 m)',
			'L3H2'  => 'L3H2 / L4H2 (zabudowa indywidualna na wymiar)',
			'other' => 'Inny / do sprawdzenia na miejscu',
		];
		$raw_size = sanitize_text_field( (string) ( $params['van_size'] ?? '' ) );
		$van_size = array_key_exists( $raw_size, $size_labels ) ? $raw_size : '';

		$raw_notes = sanitize_textarea_field( (string) ( $params['notes'] ?? '' ) );
		$notes     = function_exists( 'mb_substr' ) ? mb_substr( $raw_notes, 0, 500 ) : substr( $raw_notes, 0, 500 );

		if ( '' === $name || ! is_email( $email ) || '' === $van_model || ! $rodo ) {
			return new WP_REST_Response(
				[
					'booked'  => false,
					'code'    => 'validation_error',
					'message' => 'Podaj imię i nazwisko, poprawny adres e-mail, model vana oraz zaznacz zgodę RODO.',
				],
				422
			);
		}

		$lock_result = $this->with_db_lock(
			'moduvan_booking_slot_' . preg_replace( '/[^0-9\-]/', '', $date ),
			function () use ( $date, $time, $name, $email, $phone, $van_model, $visit_scope, $van_size, $notes ) {
				$booked_keys = $this->get_booked_slot_keys( $date );
				$check       = Booking_Rules::validate_measurement_slot( $date, $time, $booked_keys );
				if ( empty( $check['valid'] ) ) {
					return [
						'response' => new WP_REST_Response( $check, (int) $check['http_status'] ),
					];
				}

				$post_id = wp_insert_post(
					[
						'post_type'   => self::CPT_BOOKING,
						'post_status' => 'private',
						'post_title'  => sprintf( 'Pomiar %s %s (%s)', $check['date'], $check['time'], $name ),
					],
					true
				);

				if ( is_wp_error( $post_id ) ) {
					return [
						'response' => new WP_REST_Response(
							[
								'booked'  => false,
								'code'    => 'save_failed',
								'message' => $post_id->get_error_message(),
							],
							500
						),
					];
				}

				update_post_meta( $post_id, '_mv_booking_type', 'measurement' );
				update_post_meta( $post_id, '_mv_slot_key', $check['slot_key'] );
				update_post_meta( $post_id, '_mv_slot_date', $check['date'] );
				update_post_meta( $post_id, '_mv_slot_time', $check['time'] );
				update_post_meta( $post_id, '_mv_client_name', $name );
				update_post_meta( $post_id, '_mv_client_email', $email );
				update_post_meta( $post_id, '_mv_client_phone', $phone );
				update_post_meta( $post_id, '_mv_van_model', $van_model );
				update_post_meta( $post_id, '_mv_visit_scope', $visit_scope );
				update_post_meta( $post_id, '_mv_van_size', $van_size );
				update_post_meta( $post_id, '_mv_client_notes', $notes );

				return [
					'ok'      => true,
					'post_id' => $post_id,
					'check'   => $check,
				];
			}
		);

		if ( isset( $lock_result['response'] ) && $lock_result['response'] instanceof WP_REST_Response ) {
			return $lock_result['response'];
		}

		$post_id = (int) $lock_result['post_id'];
		$check   = (array) $lock_result['check'];

		$extra_lines = "Zakres wizyty: " . $scope_labels[ $visit_scope ] . "\n";
		if ( '' !== $van_size ) {
			$extra_lines .= "Rozmiar furgonu: " . $size_labels[ $van_size ] . "\n";
		}
		if ( '' !== $notes ) {
			$extra_lines .= "Uwagi: " . $notes . "\n";
		}

		$admin_email = (string) get_option( 'admin_email', 'admin@moduvan.local' );
		$subject     = sprintf( 'ModuVan: potwierdzenie pomiaru %s o %s', $check['date'], $check['time'] );
		$body        = sprintf(
			"Dziękujemy za rezerwację pomiaru laserowego w pracowni ModuVan.\n\nData: %s\nGodzina: %s (czas trwania: ok. 45 min)\nAdres pracowni: ul. Przykładowa 12, 30-001 Kraków\nPojazd: %s\n%sOsoba: %s (%s)\nNumer zgłoszenia: #%d\n",
			$this->format_polish_date( $check['date'] ) . ' (' . $check['date'] . ')',
			$check['time'],
			$van_model,
			$extra_lines,
			$name,
			$email,
			$post_id
		);
		wp_mail( $email, $subject, $body );
		wp_mail( $admin_email, 'ModuVan Pracownia: ' . $subject, $body );

		return new WP_REST_Response(
			[
				'booked'     => true,
				'booking_id' => $post_id,
				'slot_key'   => $check['slot_key'],
				'date'       => $check['date'],
				'time'       => $check['time'],
				'message'    => sprintf( 'Termin %s o godz. %s został zarezerwowany (#%d). Potwierdzenie wysłano na %s.', $check['date'], $check['time'], $post_id, $email ),
			],
			200
		);
	}

	public function handle_get_workshops(): WP_REST_Response {
		return new WP_REST_Response(
			[
				'workshops' => $this->get_workshops_data(),
			],
			200
		);
	}

	public function handle_register_workshop( WP_REST_Request $request ): WP_REST_Response {
		$params       = $this->extract_params( $request );
		$workshop_id  = (int) ( $params['workshop_id'] ?? 0 );
		$seats        = (int) ( $params['seats'] ?? 1 );
		$name         = sanitize_text_field( (string) ( $params['name'] ?? '' ) );
		$email        = sanitize_email( (string) ( $params['email'] ?? '' ) );
		$voucher_code = strtoupper( sanitize_text_field( (string) ( $params['voucher_code'] ?? '' ) ) );
		$rodo         = filter_var( $params['rodo_consent'] ?? false, FILTER_VALIDATE_BOOLEAN );

		if ( $workshop_id <= 0 || '' === $name || ! is_email( $email ) || ! $rodo ) {
			return new WP_REST_Response(
				[
					'registered' => false,
					'code'       => 'validation_error',
					'message'    => 'Wybierz termin warsztatów, podaj imię i nazwisko, poprawny e-mail oraz zaznacz zgodę RODO.',
				],
				422
			);
		}

		$workshop = get_post( $workshop_id );
		if ( ! $workshop || self::CPT_WORKSHOP !== $workshop->post_type || 'publish' !== $workshop->post_status ) {
			return new WP_REST_Response(
				[
					'registered' => false,
					'code'       => 'workshop_not_found',
					'message'    => 'Wybrana edycja warsztatów nie istnieje.',
				],
				404
			);
		}

		$lock_result = $this->with_db_lock(
			'moduvan_booking_workshop',
			function () use ( $workshop_id, $workshop, $seats, $name, $email, $voucher_code ) {
				$w_date = (string) get_post_meta( $workshop_id, '_mv_workshop_date', true );
				if ( ! Booking_Rules::is_workshop_date_open( $w_date ) ) {
					return [
						'response' => new WP_REST_Response(
							[
								'registered' => false,
								'code'       => 'workshop_expired',
								'message'    => 'Termin tej edycji warsztatów już minął. Wybierz jeden z nadchodzących terminów.',
							],
							422
						),
					];
				}

				$capacity    = (int) get_post_meta( $workshop_id, '_mv_workshop_capacity', true );
				$seat_price  = (float) get_post_meta( $workshop_id, '_mv_workshop_price', true );
				$seats_taken = $this->count_workshop_seats_taken( $workshop_id );

				$voucher_state = null;
				if ( '' !== $voucher_code ) {
					wp_cache_delete( self::OPT_REDEEMED, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					$voucher_state = $this->lookup_voucher_state( $voucher_code );
				}

				$eval = Booking_Rules::evaluate_workshop_registration(
					$capacity,
					$seats_taken,
					$seats,
					$seat_price,
					$voucher_state
				);

				if ( empty( $eval['valid'] ) ) {
					return [
						'response' => new WP_REST_Response( $eval, (int) $eval['http_status'] ),
					];
				}

				$post_id = wp_insert_post(
					[
						'post_type'   => self::CPT_BOOKING,
						'post_status' => 'private',
						'post_title'  => sprintf( 'Warsztat #%d: %s (%d os.)', $workshop_id, $name, $seats ),
					],
					true
				);

				if ( is_wp_error( $post_id ) ) {
					return [
						'response' => new WP_REST_Response(
							[
								'registered' => false,
								'code'       => 'save_failed',
								'message'    => $post_id->get_error_message(),
							],
							500
						),
					];
				}

				update_post_meta( $post_id, '_mv_booking_type', 'workshop' );
				update_post_meta( $post_id, '_mv_workshop_id', $workshop_id );
				update_post_meta( $post_id, '_mv_seats', $seats );
				update_post_meta( $post_id, '_mv_price_to_pay', $eval['price_to_pay'] );
				update_post_meta( $post_id, '_mv_voucher_code', $eval['voucher_applied'] ? $voucher_code : '' );
				update_post_meta( $post_id, '_mv_client_name', $name );
				update_post_meta( $post_id, '_mv_client_email', $email );

				if ( $eval['voucher_applied'] ) {
					$this->mark_voucher_redeemed( $voucher_code, $post_id );
				}

				return [
					'ok'      => true,
					'post_id' => $post_id,
					'w_date'  => $w_date,
					'eval'    => $eval,
				];
			}
		);

		if ( isset( $lock_result['response'] ) && $lock_result['response'] instanceof WP_REST_Response ) {
			return $lock_result['response'];
		}

		$post_id = (int) $lock_result['post_id'];
		$w_date  = (string) $lock_result['w_date'];
		$eval    = (array) $lock_result['eval'];
		$w_hours = (string) get_post_meta( $workshop_id, '_mv_workshop_hours', true );
		if ( '' === $w_hours ) {
			$w_hours = '09:00–17:00';
		}
		$w_city    = (string) get_post_meta( $workshop_id, '_mv_workshop_city', true );
		$w_address = (string) get_post_meta( $workshop_id, '_mv_workshop_address', true );
		if ( '' === $w_address ) {
			$w_address = 'ul. Przykładowa 12, 30-001 Kraków';
		}
		$payment_note = ( (float) $eval['price_to_pay'] <= 0.0 )
			? 'Udział pokryty voucherem (1 miejsce = 0,00 zł).'
			: 'Rozliczenie przelewem przed zajęciami lub w pracowni przed rozpoczęciem warsztatów.';

		$admin_email = (string) get_option( 'admin_email', 'admin@moduvan.local' );
		$subject     = sprintf( 'ModuVan: rezerwacja warsztatów %s (%s)', $w_date, $w_city );
		$body        = sprintf(
			"Potwierdzamy rezerwację miejsca na warsztatach budowy kampera ModuVan.\n\nEdycja: %s\nTermin: %s (%s), godz. %s\nMiejsce: %s\nLiczba miejsc: %d\nUżyty voucher: %s\nKwota do rozliczenia: %s zł\nPłatność: %s\nNumer zgłoszenia: #%d\n",
			$workshop->post_title,
			$this->format_polish_date( $w_date ),
			$w_date,
			$w_hours,
			$w_address,
			$seats,
			$eval['voucher_applied'] ? $voucher_code : 'brak',
			number_format( (float) $eval['price_to_pay'], 2, ',', ' ' ),
			$payment_note,
			$post_id
		);
		wp_mail( $email, $subject, $body );
		wp_mail( $admin_email, 'ModuVan Warsztaty: ' . $subject, $body );

		$client_msg = ( (float) $eval['price_to_pay'] <= 0.0 )
			? sprintf( 'Miejsce na warsztatach (#%d) zostało zarezerwowane z użyciem vouchera (kwota końcowa: 0,00 zł). Potwierdzenie wysłano na %s.', $post_id, $email )
			: sprintf(
				'Miejsce na warsztatach (#%d) zostało zarezerwowane. Kwota do rozliczenia: %s zł — potwierdzenie z harmonogramem wysłano na %s.',
				$post_id,
				number_format( (float) $eval['price_to_pay'], 2, ',', ' ' ),
				$email
			);

		return new WP_REST_Response(
			[
				'registered'       => true,
				'booking_id'       => $post_id,
				'workshop_id'      => $workshop_id,
				'seats'            => $seats,
				'seats_left_after' => $eval['seats_left_after'],
				'voucher_applied'  => $eval['voucher_applied'],
				'price_to_pay'     => $eval['price_to_pay'],
				'message'          => $client_msg,
			],
			200
		);
	}

	public function handle_check_voucher( WP_REST_Request $request ): WP_REST_Response {
		$code = strtoupper( sanitize_text_field( (string) ( $request->get_param( 'code' ) ?? '' ) ) );
		if ( '' === $code ) {
			return new WP_REST_Response(
				[
					'valid'   => false,
					'status'  => 'empty',
					'code'    => '',
					'message' => '',
				],
				200
			);
		}

		$state = $this->lookup_voucher_state( $code );
		if ( ! empty( $state['exists'] ) && empty( $state['used'] ) ) {
			return new WP_REST_Response(
				[
					'valid'   => true,
					'status'  => 'valid',
					'code'    => $code,
					'message' => 'Kod poprawny — 1 miejsce na warsztatach zostanie rozliczone voucherem (-690 zł).',
				],
				200
			);
		}

		if ( ! empty( $state['used'] ) ) {
			return new WP_REST_Response(
				[
					'valid'   => false,
					'status'  => 'used',
					'code'    => $code,
					'message' => 'Ten kod vouchera został już wykorzystany.',
				],
				200
			);
		}

		return new WP_REST_Response(
			[
				'valid'   => false,
				'status'  => 'invalid',
				'code'    => $code,
				'message' => 'Nie znaleziono takiego kodu vouchera.',
			],
			200
		);
	}

	public function render_measurement_shortcode(): string {
		$workshop_url = home_url( '/warsztaty/' );

		ob_start();
		?>
		<div class="mv-booking-page">
			<section class="mv-hero-band mv-hero-band--compact" aria-labelledby="mv-booking-hero-title">
				<div class="mv-hero-split mv-hero-split--single">
					<div class="mv-hero-split__copy">
						<p class="mv-hero-split__spec mv-mono">Kraków · Pon.–Pt. 09:00–15:30 · Pomiar laserowy 45 min · Bezpłatnie</p>
						<h1 id="mv-booking-hero-title" class="mv-hero-split__title">Rezerwacja pomiaru laserowego</h1>
						<p class="mv-hero-split__lead">
							Zarezerwuj wizytę swojego vana w pracowni ModuVan. Sprawdzimy rozstaw nadkoli, fabryczne punkty kotwiczenia i przygotujemy gotowy montaż modułów w 2–3 dni robocze.
						</p>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( $workshop_url ); ?>">&larr; Wróć do warsztatów i montażu</a>
						</div>
					</div>
				</div>
			</section>

			<section class="mv-booking-wrap" data-mv-measurement-booking>
				<?php echo $this->render_measurement_panel( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public function render_workshops_shortcode(): string {
		$workshops      = $this->get_workshops_data();
		$voucher_prod   = function_exists( 'wc_get_product_id_by_sku' ) ? wc_get_product_id_by_sku( 'MV-VOUCHER-WORKSHOP' ) : 0;
		$voucher_url    = $voucher_prod > 0 ? get_permalink( $voucher_prod ) : home_url( '/sklep/' );
		$workshop_photo = $this->resolve_workshop_hero_image();

		$selected_workshop = null;
		foreach ( $workshops as $candidate ) {
			if ( $candidate['seats_left'] > 0 ) {
				$selected_workshop = $candidate;
				break;
			}
		}
		if ( null === $selected_workshop && [] !== $workshops ) {
			$selected_workshop = $workshops[0];
		}

		$selected_id         = $selected_workshop ? (int) $selected_workshop['id'] : 0;
		$selected_price      = $selected_workshop ? (float) $selected_workshop['price'] : 690.0;
		$selected_seats_left = $selected_workshop ? (int) $selected_workshop['seats_left'] : 0;
		$initial_max_seats   = max( 1, min( 4, $selected_seats_left > 0 ? $selected_seats_left : 1 ) );

		$program_blocks = [
			[
				'hours' => '09:00–11:00',
				'title' => 'Pomiar vana i izolacja 19 mm',
				'desc'  => 'Wyznaczanie punktów kotwienia w podłodze i poprawne klejenie kauczuku bez mostków termicznych.',
			],
			[
				'hours' => '11:00–13:00',
				'title' => 'Podłoga i szyny Airline',
				'desc'  => 'Poziomowanie sklejki pod montaż modułów oraz wpuszczanie aluminiowych szyn do kotwienia.',
			],
			[
				'hours' => '13:30–15:30',
				'title' => 'Składanie modułów CNC',
				'desc'  => 'Praca z okuciami, zawiasami i montażem szafki kuchennej oraz stelaża łóżka na pokazowym vanie.',
			],
			[
				'hours' => '15:30–17:00',
				'title' => 'Instalacja 12V i odbiór',
				'desc'  => 'Podłączenie skrzynki LiFePO4 100Ah, taśm LED i dobór układu pod własny samochód.',
			],
		];

		$included_items = [
			'Bez własnego vana i narzędzi',
			'Formatki CNC i materiały na miejscu',
			'Kawa i ciepły obiad w pracowni',
			'Rozliczenie e-voucherem (-690 zł)',
		];

		$hero_seats_badge = '';
		$hero_seats_class = 'mv-hero-next-slot__seats--open';
		if ( $selected_workshop ) {
			$left = (int) $selected_workshop['seats_left'];
			$cap  = (int) $selected_workshop['capacity'];
			if ( 1 === $left ) {
				$hero_seats_badge = sprintf( 'Zostało %d / %d', $left, $cap );
				$hero_seats_class = 'mv-hero-next-slot__seats--low';
			} elseif ( $left <= 2 ) {
				$hero_seats_badge = sprintf( 'Zostały %d / %d', $left, $cap );
				$hero_seats_class = 'mv-hero-next-slot__seats--low';
			} else {
				$hero_seats_badge = sprintf( 'Wolne: %d / %d', $left, $cap );
			}
		}

		ob_start();
		?>
		<div class="mv-workshops-page" data-mv-workshops>
			<section class="mv-hero-band mv-hero-band--compact" aria-labelledby="mv-ws-hero-title">
				<div class="mv-hero-split">
					<div class="mv-hero-split__copy">
						<p class="mv-hero-split__spec mv-mono">Kraków · Warsztaty 09:00–17:00 · Grupy 4–6 osób</p>
						<h1 id="mv-ws-hero-title" class="mv-hero-split__title">Warsztaty budowy kampera i montaż w pracowni</h1>
						<p class="mv-hero-split__lead">
							Przez jedną sobotę w małej grupie przejdziesz przez izolację, montaż podłogi, składanie szafek CNC i instalację 12V — albo zlecisz nam gotowy montaż.
						</p>
						<?php if ( $selected_workshop ) : ?>
							<div class="mv-hero-next-slot">
								<div class="mv-hero-next-slot__main">
									<span class="mv-hero-next-slot__label mv-mono">Najbliższy wolny termin</span>
									<strong class="mv-hero-next-slot__date"><?php echo esc_html( $selected_workshop['date_label'] ); ?></strong>
									<span class="mv-hero-next-slot__sub mv-mono"><?php echo esc_html( $selected_workshop['hours'] . ' · ' . $selected_workshop['city'] ); ?></span>
								</div>
								<div class="mv-hero-next-slot__offer">
									<span class="mv-hero-next-slot__price mv-mono"><?php echo esc_html( number_format( (float) $selected_workshop['price'], 0, ',', ' ' ) ); ?> zł <small>/ os.</small></span>
									<span class="mv-hero-next-slot__seats mv-mono <?php echo esc_attr( $hero_seats_class ); ?>"><?php echo esc_html( $hero_seats_badge ); ?></span>
								</div>
							</div>
						<?php endif; ?>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--copper-dark" href="#terminy-warsztatow">Wybierz termin warsztatów</a>
							<a class="mv-btn mv-btn--ghost-dark" href="#pomiar">Zarezerwuj pomiar auta</a>
						</div>
					</div>
					<div class="mv-hero-split__media">
						<img src="<?php echo esc_url( $workshop_photo ); ?>" alt="Zajęcia praktyczne i montaż modułów ze sklejki brzozowej w pracowni ModuVan" width="1280" height="720" fetchpriority="high">
					</div>
				</div>
			</section>

			<div class="mv-workshops-wrap">
				<section class="mv-ws-program" aria-labelledby="mv-ws-program-heading">
					<div class="mv-section-head">
						<p class="mv-section-kicker mv-mono">01 / Program dnia</p>
						<h2 id="mv-ws-program-heading">Program dnia (09:00–17:00)</h2>
						<p>Praktyka przy stole stolarskim i wewnątrz vana szkoleniowego.</p>
					</div>

					<div class="mv-ws-program__grid">
						<?php foreach ( $program_blocks as $idx => $block ) : ?>
							<article class="mv-ws-block">
								<div class="mv-ws-block__head">
									<span class="mv-ws-block__num mv-mono">0<?php echo esc_html( (string) ( $idx + 1 ) ); ?></span>
									<span class="mv-ws-block__hours mv-mono"><?php echo esc_html( $block['hours'] ); ?></span>
								</div>
								<h3><?php echo esc_html( $block['title'] ); ?></h3>
								<p><?php echo esc_html( $block['desc'] ); ?></p>
							</article>
						<?php endforeach; ?>
					</div>

					<div class="mv-ws-included" aria-label="Co zawiera cena warsztatów">
						<strong class="mv-ws-included__title mv-mono">W cenie 690 zł / osoba:</strong>
						<ul class="mv-ws-included__list">
							<?php foreach ( $included_items as $inc ) : ?>
								<li><?php echo esc_html( $inc ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				</section>

				<section id="terminy-warsztatow" class="mv-ws-editions" aria-labelledby="mv-ws-editions-heading">
					<div class="mv-section-head">
						<p class="mv-section-kicker mv-mono">02 / Terminy i rezerwacja</p>
						<h2 id="mv-ws-editions-heading">Wybierz sobotnią edycję</h2>
					</div>

					<div class="mv-workshop-cards" data-mv-workshop-list>
						<?php foreach ( $workshops as $w ) : ?>
							<?php
							$is_selected = ( (int) $w['id'] === $selected_id );
							$is_soldout  = ( $w['seats_left'] <= 0 );
							$fill_pct    = $w['capacity'] > 0 ? min( 100, max( 0, (int) round( ( $w['seats_left'] / $w['capacity'] ) * 100 ) ) ) : 0;
							if ( $is_soldout ) {
								$status_class = 'mv-status-pill--soldout';
								$status_label = 'Wyprzedane';
							} elseif ( $w['seats_left'] <= 2 ) {
								$status_class = 'mv-status-pill--low';
								$status_label = 1 === $w['seats_left'] ? 'Ostatnie miejsce' : 'Ostatnie miejsca';
							} else {
								$status_class = 'mv-status-pill--open';
								$status_label = 'Dostępne';
							}
							?>
							<article
								class="mv-workshop-card <?php echo $is_selected ? 'is-selected' : ''; ?> <?php echo $is_soldout ? 'is-soldout' : ''; ?>"
								data-workshop-id="<?php echo esc_attr( (string) $w['id'] ); ?>"
								data-title="<?php echo esc_attr( $w['title'] ); ?>"
								data-date-label="<?php echo esc_attr( $w['date_label'] ); ?>"
								data-hours="<?php echo esc_attr( $w['hours'] ); ?>"
								data-city="<?php echo esc_attr( $w['city'] ); ?>"
								data-price="<?php echo esc_attr( (string) $w['price'] ); ?>"
								data-capacity="<?php echo esc_attr( (string) $w['capacity'] ); ?>"
								data-seats-left="<?php echo esc_attr( (string) $w['seats_left'] ); ?>"
							>
								<div class="mv-workshop-card__top">
									<span class="mv-status-pill <?php echo esc_attr( $status_class ); ?>" data-mv-status-pill><?php echo esc_html( $status_label ); ?></span>
									<span class="mv-workshop-card__price mv-mono"><?php echo esc_html( number_format( (float) $w['price'], 0, ',', ' ' ) ); ?> zł / os.</span>
								</div>

								<h3><?php echo esc_html( $w['date_label'] ); ?></h3>

								<p class="mv-workshop-card__subtitle">
									<span class="mv-mono"><?php echo esc_html( $w['hours'] . ' · ' . $w['city'] ); ?></span> · <?php echo esc_html( $w['title'] ); ?>
								</p>

								<div class="mv-workshop-card__capacity">
									<div class="mv-workshop-card__capacity-head">
										<span>Wolne miejsca</span>
										<strong class="mv-tabular"><span data-mv-seats-left><?php echo esc_html( (string) $w['seats_left'] ); ?></span> / <?php echo esc_html( (string) $w['capacity'] ); ?></strong>
									</div>
									<div class="mv-capacity-bar" aria-hidden="true">
										<span class="mv-capacity-bar__fill" data-mv-capacity-fill style="width: <?php echo esc_attr( (string) $fill_pct ); ?>%;"></span>
									</div>
								</div>

								<button
									type="button"
									class="mv-btn <?php echo $is_selected ? 'mv-btn--primary' : 'mv-btn--secondary'; ?> mv-btn--sm mv-workshop-card__btn"
									data-mv-select-workshop
									<?php disabled( $is_soldout ); ?>
								>
									<?php
									if ( $is_soldout ) {
										echo 'Brak miejsc';
									} elseif ( $is_selected ) {
										echo 'Wybrany termin ✓';
									} else {
										echo 'Wybierz ten termin';
									}
									?>
								</button>
							</article>
						<?php endforeach; ?>
					</div>

					<p class="mv-ws-custom-note">
						Potrzebujesz innego terminu lub zamkniętego warsztatu dla firmy albo grupy? <a href="<?php echo esc_url( home_url( '/kontakt/' ) ); ?>">Napisz do nas przez formularz kontaktowy &rarr;</a>
					</p>

					<div class="mv-ws-register-grid">
						<form id="mv-workshop-form" class="mv-b2b-form" data-mv-workshop-form novalidate>
							<h3>Formularz zapisu na warsztaty</h3>
							<div class="mv-b2b-grid">
								<div class="mv-field">
									<label for="mv_ws_select">Termin warsztatów *</label>
									<select id="mv_ws_select" name="workshop_id" required>
										<?php foreach ( $workshops as $w ) : ?>
											<option
												value="<?php echo esc_attr( (string) $w['id'] ); ?>"
												<?php selected( (int) $w['id'], $selected_id ); ?>
												<?php disabled( $w['seats_left'] <= 0 ); ?>
											>
												<?php echo esc_html( sprintf( '%s (%s · wolnych: %d)', $w['title'], $w['date_label'], $w['seats_left'] ) ); ?>
											</option>
										<?php endforeach; ?>
									</select>
								</div>

								<div class="mv-field">
									<label for="mv_ws_seats">Liczba miejsc *</label>
									<input id="mv_ws_seats" name="seats" type="number" min="1" max="<?php echo esc_attr( (string) $initial_max_seats ); ?>" value="1" required>
								</div>

								<div class="mv-field">
									<label for="mv_ws_name">Imię i nazwisko *</label>
									<input id="mv_ws_name" name="name" type="text" required placeholder="Marek Zieliński">
								</div>

								<div class="mv-field">
									<label for="mv_ws_email">Adres e-mail *</label>
									<input id="mv_ws_email" name="email" type="email" required placeholder="marek@moduvan.local">
								</div>

								<div class="mv-field mv-field--full">
									<label for="mv_ws_voucher">Kod vouchera ModuVan (opcjonalnie)</label>
									<div class="mv-field__inline">
										<input id="mv_ws_voucher" name="voucher_code" type="text" placeholder="np. MV-VCH-2026" autocomplete="off">
										<button type="button" class="mv-btn mv-btn--secondary mv-btn--sm" data-mv-check-voucher>Sprawdź kod</button>
									</div>
									<p class="mv-field__hint">Masz voucher podarunkowy ze sklepu? Wpisz kod — pokrywa jedno pełne miejsce (690 zł).</p>
									<p class="mv-voucher-status" data-mv-voucher-status role="status" hidden></p>
								</div>
							</div>

							<label class="mv-checkbox">
								<input type="checkbox" name="rodo_consent" value="1" required>
								<span>Wyrażam zgodę na przetworzenie zgłoszenia na warsztaty i wysłanie potwierdzenia e-mail (RODO). *</span>
							</label>

							<div class="mv-alert mv-alert--error" data-mv-msg-error role="alert" hidden></div>
							<div class="mv-alert mv-alert--success" data-mv-msg-success role="status" hidden></div>

							<p class="mv-ws-form-note">
								Zapis rezerwuje miejsce w wybranej edycji i wysyła potwierdzenie z harmonogramem dnia. Voucher pokrywa jedno miejsce (690 zł).
							</p>

							<button type="submit" class="mv-btn mv-btn--primary" data-mv-ws-submit>Zarezerwuj miejsce</button>
						</form>

						<aside class="mv-ws-summary" aria-label="Podsumowanie zapisu na warsztaty">
							<p class="mv-ws-summary__eyebrow mv-mono">Podsumowanie zapisu</p>
							<h3 class="mv-ws-summary__title" data-mv-sum-title><?php echo esc_html( $selected_workshop ? $selected_workshop['title'] : 'Wybierz edycję warsztatów' ); ?></h3>
							<p class="mv-ws-summary__meta" data-mv-sum-date><?php echo esc_html( $selected_workshop ? ( $selected_workshop['date_label'] . ' · ' . $selected_workshop['hours'] . ' · ' . $selected_workshop['city'] ) : '' ); ?></p>

							<dl class="mv-ws-summary__rows">
								<div>
									<dt>Uczestnicy (<number-flow data-mv-sum-seats>1</number-flow> × <span class="mv-mono" data-mv-sum-unit><?php echo esc_html( number_format( $selected_price, 0, ',', ' ' ) ); ?> zł</span>)</dt>
									<dd class="mv-mono"><number-flow data-mv-sum-subtotal><?php echo esc_html( number_format( $selected_price, 0, ',', ' ' ) ); ?></number-flow> zł</dd>
								</div>
								<div class="mv-ws-summary__discount" data-mv-sum-voucher-row hidden>
									<dt>Voucher (<span class="mv-mono" data-mv-sum-voucher-code></span>)</dt>
									<dd class="mv-mono">-<number-flow data-mv-sum-discount>690</number-flow> zł</dd>
								</div>
								<div class="mv-ws-summary__total">
									<dt>Do zapłaty</dt>
									<dd class="mv-mono" data-mv-sum-total-wrap><number-flow data-mv-sum-total><?php echo esc_html( number_format( $selected_price, 0, ',', ' ' ) ); ?></number-flow> zł</dd>
								</div>
							</dl>

							<div class="mv-ws-summary__gift">
								<p>Chcesz podarować udział na prezent lub rozliczyć go później?</p>
								<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $voucher_url ); ?>">Kup e-voucher w sklepie (690 zł) &rarr;</a>
							</div>
						</aside>
					</div>
				</section>
			</div>

			<section id="pomiar" class="mv-measurement-band" aria-labelledby="mv-ws-measurement-heading">
				<div class="mv-measurement-band__inner">
					<div class="mv-section-head">
						<p class="mv-section-kicker mv-mono">03 / Montaż w pracowni</p>
						<h2 id="mv-ws-measurement-heading">Wolisz gotowy montaż zamiast DIY?</h2>
						<p>Umów bezpłatny pomiar laserowy w Krakowie — gotowy zestaw zamontujemy w 2–3 dni robocze.</p>
					</div>
					<?php echo $this->render_measurement_teaser(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private function render_measurement_teaser(): string {
		$upcoming_days = $this->upcoming_business_days( 3 );
		$booking_url   = home_url( '/rezerwacja/' );

		ob_start();
		?>
		<div class="mv-measurement-grid">
			<div class="mv-measurement-info">
				<span class="mv-measurement-info__badge mv-mono">Bezpłatnie · Ok. 45 minut</span>
				<h3>Montaż w pracowni i pomiar laserowy</h3>
				<p class="mv-measurement-info__lead">
					Podczas wizyty mierzymy rozstaw nadkoli, prześwit i fabryczne punkty M8 w podłodze. Na podstawie pomiaru produkujemy moduły i montujemy je bez wiercenia karoserii.
				</p>
				<ol class="mv-craft-steps">
					<li>
						<span class="mv-craft-steps__num mv-mono">01</span>
						<div>
							<strong>Pomiar laserowy vana (45 min)</strong>
							<p>Weryfikacja wymiarów przed cięciem sklejki CNC i dobór kotew.</p>
						</div>
					</li>
					<li>
						<span class="mv-craft-steps__num mv-mono">02</span>
						<div>
							<strong>Produkcja modułów (10–14 dni)</strong>
							<p>Frezowanie wybranych skrzyń, okuć oraz testowa przymiarka na warsztacie.</p>
						</div>
					</li>
					<li>
						<span class="mv-craft-steps__num mv-mono">03</span>
						<div>
							<strong>Montaż pod klucz (2–3 dni robocze)</strong>
							<p>Gotowy zestaw montujemy na fabrycznych mocowaniach w krakowskiej pracowni.</p>
						</div>
					</li>
				</ol>
				<p class="mv-measurement-info__meta mv-mono">ul. Przykładowa 12, 30-001 Kraków · Pon.–Pt. 09:00–15:30</p>
			</div>

			<div class="mv-measurement-teaser-card">
				<div class="mv-measurement-teaser-card__head">
					<h3>Najbliższe wolne terminy pomiaru</h3>
					<p>Kliknij wybraną godzinę, aby przejść od razu do pełnego formularza rezerwacji z zaznaczonym terminem.</p>
				</div>

				<div class="mv-teaser-days">
					<?php foreach ( $upcoming_days as $day ) : ?>
						<?php $slots_data = $this->build_slots_payload( $day['date'] ); ?>
						<div class="mv-teaser-day">
							<span class="mv-teaser-day__label mv-mono"><?php echo esc_html( $day['aria_label'] ); ?></span>
							<div class="mv-teaser-day__slots">
								<?php foreach ( $slots_data['slots'] as $slot ) : ?>
									<?php if ( ! empty( $slot['available'] ) ) : ?>
										<?php
										$slot_href = add_query_arg(
											[
												'date' => $day['date'],
												'time' => $slot['time'],
											],
											$booking_url
										);
										?>
										<a class="mv-slot-chip mv-mono" href="<?php echo esc_url( $slot_href ); ?>">
											<?php echo esc_html( $slot['time'] ); ?>
										</a>
									<?php else : ?>
										<span class="mv-slot-chip is-booked mv-mono" aria-disabled="true">
											<?php echo esc_html( $slot['time'] ); ?> · Zajęty
										</span>
									<?php endif; ?>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="mv-measurement-teaser-card__foot">
					<a class="mv-btn mv-btn--primary" href="<?php echo esc_url( $booking_url ); ?>">
						Przejdź do pełnej rezerwacji pomiaru &rarr;
					</a>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private function render_measurement_panel( bool $standalone = true ): string {
		$req_date     = isset( $_GET['date'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$req_time     = isset( $_GET['time'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['time'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$default_date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $req_date ) ? $req_date : $this->next_business_day();
		$slots_data   = $this->build_slots_payload( $default_date );

		$selected_time = '';
		if ( '' !== $req_time ) {
			foreach ( $slots_data['slots'] as $slot ) {
				if ( $slot['time'] === $req_time && ! empty( $slot['available'] ) ) {
					$selected_time = $req_time;
					break;
				}
			}
		}

		$preselect_notice = '';
		if ( '' !== $req_time && '' === $selected_time ) {
			$preselect_notice = sprintf(
				'Wybrana z linku godzina %s (%s) jest już niedostępna. Wybierz inną wolną godzinę poniżej.',
				$req_time,
				$this->format_polish_date( $default_date )
			);
		}
		$slot_note_text = '' !== (string) $slots_data['reason'] ? (string) $slots_data['reason'] : $preselect_notice;

		$quick_days   = $this->upcoming_business_days( 5 );
		$tz_warsaw    = new DateTimeZone( 'Europe/Warsaw' );
		$today_warsaw = ( new DateTimeImmutable( 'today', $tz_warsaw ) )->format( 'Y-m-d' );
		$max_date     = ( new DateTimeImmutable( 'today', $tz_warsaw ) )
			->modify( '+' . Booking_Rules::MAX_DAYS_AHEAD . ' days' )
			->format( 'Y-m-d' );
		$conf_url     = home_url( '/konfigurator/' );
		$summary_text = '' !== $selected_time
			? ( $this->format_polish_date( $default_date ) . ' · ' . $selected_time )
			: ( $this->format_polish_date( $default_date ) . ' · wybierz godzinę powyżej' );

		ob_start();
		?>
		<div class="mv-measurement-grid" data-mv-measurement-booking>
			<div class="mv-measurement-info">
				<span class="mv-measurement-info__badge mv-mono">Bezpłatnie · Ok. 45 minut</span>
				<h3>Jak przygotować auto na pomiar</h3>
				<p class="mv-measurement-info__lead">
					Abyśmy mogli od razu zdjąć dokładne wymiary pod montaż na fabrycznych kotwach M8 i przygotować ofertę, zwróć uwagę na trzy rzeczy przed przyjazdem:
				</p>
				<ol class="mv-craft-steps">
					<li>
						<span class="mv-craft-steps__num mv-mono">01</span>
						<div>
							<strong>Opróżnij przestrzeń ładunkową</strong>
							<p>Zdejmij luźny ładunek z podłogi i okolic nadkoli, aby zmierzyć punkty mocowania.</p>
						</div>
					</li>
					<li>
						<span class="mv-craft-steps__num mv-mono">02</span>
						<div>
							<strong>Zarezerwuj ok. 45 minut na wizytę</strong>
							<p>Oprócz skanu wymiarów omawiamy układ łóżka, kuchni oraz warianty wykończenia.</p>
						</div>
					</li>
					<li>
						<span class="mv-craft-steps__num mv-mono">03</span>
						<div>
							<strong>Wjazd do hali (brama 3,2 m)</strong>
							<p>Mieścimy swobodnie furgony od L1 po wysokie L2H2 i L3H2 z bagażnikiem dachowym.</p>
						</div>
					</li>
				</ol>
				<p class="mv-measurement-info__meta mv-mono">ul. Przykładowa 12, 30-001 Kraków · Pon.–Pt. 09:00–15:30</p>
				<?php if ( $standalone ) : ?>
					<a class="mv-btn mv-btn--ghost-dark mv-measurement-info__cta" href="<?php echo esc_url( $conf_url ); ?>">Skonfiguruj zestaw w 3D przed wizytą &rarr;</a>
				<?php endif; ?>
			</div>

			<form class="mv-b2b-form" data-mv-measurement-form novalidate>
				<h3>Wybierz dzień, godzinę i zakres pomiaru</h3>

				<div class="mv-field">
					<span class="mv-field__label">Najbliższe wolne dni robocze:</span>
					<div class="mv-day-pills" role="group" aria-label="Szybki wybór dnia roboczego">
						<?php foreach ( $quick_days as $day ) : ?>
							<?php $is_def = ( $day['date'] === $default_date ); ?>
							<button
								type="button"
								class="mv-day-pill <?php echo $is_def ? 'is-active' : ''; ?>"
								data-mv-quick-date="<?php echo esc_attr( $day['date'] ); ?>"
								aria-label="<?php echo esc_attr( $day['aria_label'] ); ?>"
								aria-pressed="<?php echo $is_def ? 'true' : 'false'; ?>"
							>
								<span class="mv-day-pill__wd"><?php echo esc_html( $day['short_day'] ); ?></span>
								<strong class="mv-mono"><?php echo esc_html( $day['day_month'] ); ?></strong>
							</button>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="mv-field">
					<label for="mv_meas_date">Lub wybierz inną datę (poniedziałek–piątek) *</label>
					<input
						id="mv_meas_date"
						name="date"
						type="date"
						value="<?php echo esc_attr( $default_date ); ?>"
						min="<?php echo esc_attr( $today_warsaw ); ?>"
						max="<?php echo esc_attr( $max_date ); ?>"
						required
						data-mv-slot-date
					>
				</div>

				<fieldset class="mv-fieldgroup">
					<legend class="mv-fieldgroup__legend">Dostępna godzina pomiaru *</legend>
					<div class="mv-slot-grid" data-mv-slot-list>
						<?php foreach ( $slots_data['slots'] as $slot ) : ?>
							<?php $is_preselected = ( '' !== $selected_time && $slot['time'] === $selected_time ); ?>
							<button
								type="button"
								class="mv-slot-btn <?php echo $slot['booked'] ? 'is-booked' : ''; ?> <?php echo $is_preselected ? 'is-selected' : ''; ?>"
								data-mv-slot-time="<?php echo esc_attr( $slot['time'] ); ?>"
								aria-pressed="<?php echo $is_preselected ? 'true' : 'false'; ?>"
								<?php disabled( ! $slot['available'] ); ?>
							>
								<span><?php echo esc_html( $slot['time'] ); ?></span>
								<small><?php echo $slot['booked'] ? 'Zajęty' : ( ! empty( $slot['past'] ) ? 'Minął' : ( $slot['available'] ? 'Wolny' : 'Niedostępny' ) ); ?></small>
							</button>
						<?php endforeach; ?>
					</div>
					<p class="mv-slot-note" data-mv-slot-note role="status" <?php echo '' === $slot_note_text ? 'hidden' : ''; ?>><?php echo esc_html( $slot_note_text ); ?></p>
					<input type="hidden" name="time" value="<?php echo esc_attr( $selected_time ); ?>" data-mv-slot-input>
				</fieldset>

				<div class="mv-b2b-grid">
					<div class="mv-field">
						<label for="mv_meas_scope">Zakres planowanej wizyty</label>
						<select id="mv_meas_scope" name="visit_scope">
							<option value="configurator_set">Montaż zestawu z konfiguratora 3D</option>
							<option value="custom_build">Zabudowa indywidualna na wymiar</option>
							<option value="consultation">Sama konsultacja i pomiar</option>
						</select>
					</div>
					<div class="mv-field">
						<label for="mv_meas_size">Rozmiar przestrzeni ładunkowej</label>
						<select id="mv_meas_size" name="van_size">
							<option value="L1">L1 (kompakt, ok. 2,4 m)</option>
							<option value="L2H2" selected>L2H2 (standard, ok. 3,1 m)</option>
							<option value="L3H2">L3H2 / L4H2 (zabudowa indywidualna na wymiar)</option>
							<option value="other">Inny / do sprawdzenia na miejscu</option>
						</select>
					</div>
					<div class="mv-field">
						<label for="mv_meas_van">Model i rocznik vana *</label>
						<input id="mv_meas_van" name="van_model" type="text" placeholder="np. Fiat Ducato L2H2 2021" required>
					</div>
					<div class="mv-field">
						<label for="mv_meas_name">Imię i nazwisko *</label>
						<input id="mv_meas_name" name="name" type="text" required placeholder="Jan Nowak">
					</div>
					<div class="mv-field">
						<label for="mv_meas_email">Adres e-mail *</label>
						<input id="mv_meas_email" name="email" type="email" required placeholder="jan@moduvan.local">
					</div>
					<div class="mv-field">
						<label for="mv_meas_phone">Telefon kontaktowy</label>
						<input id="mv_meas_phone" name="phone" type="text" placeholder="500 000 000">
					</div>
					<div class="mv-field mv-field--full">
						<label for="mv_meas_notes">Dodatkowe uwagi (opcjonalnie)</label>
						<textarea id="mv_meas_notes" name="notes" rows="2" placeholder="np. obecna przegroda kabiny, okno boczne, lub wklejony link z konfiguratora 3D"></textarea>
					</div>
				</div>

				<label class="mv-checkbox">
					<input type="checkbox" name="rodo_consent" value="1" required>
					<span>Wyrażam zgodę na obsługę rezerwacji pomiaru i wysyłkę potwierdzenia e-mail (RODO). *</span>
				</label>

				<div class="mv-alert mv-alert--error" data-mv-msg-error role="alert" hidden></div>
				<div class="mv-alert mv-alert--success" data-mv-msg-success role="status" hidden></div>

				<div class="mv-meas-submit-bar">
					<p class="mv-meas-selected-summary<?php echo '' === $selected_time ? ' is-empty' : ''; ?>" data-mv-meas-summary>
						Wybrany termin: <strong><?php echo esc_html( $summary_text ); ?></strong>
					</p>
					<button type="submit" class="mv-btn mv-btn--primary" data-mv-meas-submit>Zarezerwuj bezpłatny pomiar</button>
				</div>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function build_slots_payload( string $date ): array {
		$booked     = $this->get_booked_slot_keys( $date );
		$slots      = [];
		$reason     = '';
		$past_count = 0;
		$dt         = DateTimeImmutable::createFromFormat( '!Y-m-d', trim( $date ), new DateTimeZone( 'Europe/Warsaw' ) );
		$is_wk      = ( false !== $dt && (int) $dt->format( 'N' ) >= 6 );

		foreach ( Booking_Rules::ALLOWED_SLOTS as $time ) {
			$check   = Booking_Rules::validate_measurement_slot( $date, $time, $booked );
			$is_past = ( 'past_slot' === (string) ( $check['code'] ?? '' ) );
			if ( $is_past ) {
				++$past_count;
			}
			if ( empty( $check['valid'] ) && '' === $reason && in_array( (string) ( $check['code'] ?? '' ), [ 'weekend_not_available', 'past_date', 'date_too_far', 'invalid_date' ], true ) ) {
				$reason = (string) ( $check['message'] ?? '' );
			}
			$slots[] = [
				'time'      => $time,
				'slot_key'  => $date . '|' . $time,
				'booked'    => in_array( $date . '|' . $time, $booked, true ),
				'past'      => $is_past,
				'available' => ! empty( $check['valid'] ),
			];
		}

		if ( '' === $reason && count( $slots ) > 0 && $past_count === count( $slots ) ) {
			$reason = 'Wszystkie dzisiejsze godziny pomiaru już minęły. Wybierz kolejny dzień roboczy.';
		}

		return [
			'date'       => $date,
			'is_weekend' => $is_wk,
			'reason'     => $reason,
			'slots'      => $slots,
		];
	}

	private function resolve_workshop_hero_image(): string {
		$dedicated_rel = 'assets/images/warsztat-zajecia.webp';
		if ( defined( 'MODUVAN_CORE_PATH' ) && file_exists( MODUVAN_CORE_PATH . $dedicated_rel ) ) {
			return MODUVAN_CORE_URL . $dedicated_rel;
		}
		return MODUVAN_CORE_URL . 'assets/images/warsztat-pracownia.webp';
	}

	private function format_polish_date( string $iso_date ): string {
		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d', trim( $iso_date ) );
		if ( false === $dt ) {
			return $iso_date;
		}

		$weekdays = [
			1 => 'Poniedziałek',
			2 => 'Wtorek',
			3 => 'Środa',
			4 => 'Czwartek',
			5 => 'Piątek',
			6 => 'Sobota',
			7 => 'Niedziela',
		];
		$months   = [
			1  => 'stycznia',
			2  => 'lutego',
			3  => 'marca',
			4  => 'kwietnia',
			5  => 'maja',
			6  => 'czerwca',
			7  => 'lipca',
			8  => 'sierpnia',
			9  => 'września',
			10 => 'października',
			11 => 'listopada',
			12 => 'grudnia',
		];

		$wd = $weekdays[ (int) $dt->format( 'N' ) ] ?? '';
		$mo = $months[ (int) $dt->format( 'n' ) ] ?? '';

		return sprintf( '%s, %d %s %s', $wd, (int) $dt->format( 'j' ), $mo, $dt->format( 'Y' ) );
	}

	/**
	 * @return array<int, array{date:string, short_day:string, day_month:string, aria_label:string}>
	 */
	private function upcoming_business_days( int $count = 5 ): array {
		$short_names = [
			1 => 'Pn',
			2 => 'Wt',
			3 => 'Śr',
			4 => 'Cz',
			5 => 'Pt',
		];
		$days = [];
		$dt   = new DateTimeImmutable( 'tomorrow', new DateTimeZone( 'Europe/Warsaw' ) );
		while ( count( $days ) < $count ) {
			$dow = (int) $dt->format( 'N' );
			if ( $dow <= 5 ) {
				$iso    = $dt->format( 'Y-m-d' );
				$days[] = [
					'date'       => $iso,
					'short_day'  => $short_names[ $dow ] ?? '',
					'day_month'  => $dt->format( 'd.m' ),
					'aria_label' => $this->format_polish_date( $iso ),
				];
			}
			$dt = $dt->modify( '+1 day' );
		}
		return $days;
	}

	/**
	 * @return array<int, string>
	 */
	private function get_booked_slot_keys( string $date ): array {
		$posts = get_posts(
			[
				'post_type'      => self::CPT_BOOKING,
				'post_status'    => [ 'private', 'publish' ],
				'posts_per_page' => -1,
				'meta_query'     => [
					[
						'key'   => '_mv_booking_type',
						'value' => 'measurement',
					],
					[
						'key'   => '_mv_slot_date',
						'value' => $date,
					],
				],
			]
		);

		$keys = [];
		foreach ( $posts as $post ) {
			$key = (string) get_post_meta( $post->ID, '_mv_slot_key', true );
			if ( '' !== $key ) {
				$keys[] = $key;
			}
		}

		$keys = array_merge( $keys, $this->get_demo_occupied_slot_keys( $date ) );
		return array_values( array_unique( $keys ) );
	}

	private function is_demo_mode(): bool {
		if ( function_exists( 'moduvan_is_demo_mode' ) ) {
			return (bool) moduvan_is_demo_mode();
		}

		if ( defined( 'MODUVAN_DEMO_MODE' ) && MODUVAN_DEMO_MODE ) {
			return true;
		}

		return '1' === getenv( 'MODUVAN_DEMO_MODE' );
	}

	/**
	 * Deterministic partial demo occupancy (1–2 booked slots per weekday, always leaving 2–3 free).
	 *
	 * @return array<int, string>
	 */
	private function get_demo_occupied_slot_keys( string $date ): array {
		if ( ! $this->is_demo_mode() ) {
			return [];
		}

		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d', trim( $date ) );
		if ( false === $dt || $dt->format( 'Y-m-d' ) !== trim( $date ) || (int) $dt->format( 'N' ) >= 6 ) {
			return [];
		}

		$slots = Booking_Rules::ALLOWED_SLOTS;
		$count = count( $slots );
		if ( $count < 3 ) {
			return [];
		}

		$hash = (int) sprintf( '%u', crc32( 'mv-demo-slot|' . $date ) );
		$idx1 = $hash % $count;
		$keys = [ $date . '|' . $slots[ $idx1 ] ];

		if ( ( ( $hash >> 3 ) % 5 ) < 2 ) {
			$idx2   = ( $idx1 + 1 + ( ( $hash >> 6 ) % ( $count - 1 ) ) ) % $count;
			$keys[] = $date . '|' . $slots[ $idx2 ];
		}

		return $keys;
	}

	/**
	 * When a rolling workshop edition expires, spawn a brand-new CPT edition with fresh 0 seats taken
	 * so historical bookings never carry over to future Saturday dates.
	 */
	private function roll_expired_rolling_workshops(): void {
		$rolling_posts = get_posts(
			[
				'post_type'      => self::CPT_WORKSHOP,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'meta_key'       => '_mv_workshop_rolling_slot',
			]
		);

		if ( empty( $rolling_posts ) ) {
			return;
		}

		$tz       = new DateTimeZone( 'Europe/Warsaw' );
		$today    = new DateTimeImmutable( 'today', $tz );
		$min_keep = $today->modify( '+2 days' );

		$needs_roll = [];
		foreach ( $rolling_posts as $post ) {
			$raw_date = (string) get_post_meta( $post->ID, '_mv_workshop_date', true );
			$dt       = DateTimeImmutable::createFromFormat( '!Y-m-d', trim( $raw_date ), $tz );
			if ( false === $dt || $dt < $min_keep ) {
				$needs_roll[] = $post;
			}
		}

		if ( empty( $needs_roll ) ) {
			return;
		}

		$this->with_db_lock(
			'moduvan_booking_workshop_roll',
			function () use ( $tz, $today, $min_keep ) {
				$current_posts = get_posts(
					[
						'post_type'      => self::CPT_WORKSHOP,
						'post_status'    => 'publish',
						'posts_per_page' => -1,
					]
				);

				$existing_index = [];
				foreach ( $current_posts as $cp ) {
					$c_date = (string) get_post_meta( $cp->ID, '_mv_workshop_date', true );
					$c_slot = (string) get_post_meta( $cp->ID, '_mv_workshop_rolling_slot', true );
					if ( '' !== $c_slot && '' !== $c_date ) {
						$existing_index[ $c_slot . '|' . $c_date ] = (int) $cp->ID;
					}
				}

				$base_sat = $today->modify( '+7 days' );
				while ( 6 !== (int) $base_sat->format( 'N' ) ) {
					$base_sat = $base_sat->modify( '+1 day' );
				}

				foreach ( $current_posts as $post ) {
					$raw_slot = get_post_meta( $post->ID, '_mv_workshop_rolling_slot', true );
					if ( '' === (string) $raw_slot ) {
						continue;
					}

					$raw_date = (string) get_post_meta( $post->ID, '_mv_workshop_date', true );
					$dt       = DateTimeImmutable::createFromFormat( '!Y-m-d', trim( $raw_date ), $tz );
					if ( false !== $dt && $dt >= $min_keep ) {
						continue;
					}

					$slot_idx   = max( 0, (int) $raw_slot );
					$rolled     = $base_sat->modify( '+' . ( $slot_idx * 14 ) . ' days' )->format( 'Y-m-d' );
					$target_key = (string) $raw_slot . '|' . $rolled;

					if ( ! isset( $existing_index[ $target_key ] ) ) {
						$new_id = wp_insert_post(
							[
								'post_type'   => self::CPT_WORKSHOP,
								'post_status' => 'publish',
								'post_title'  => $post->post_title,
								'post_name'   => sanitize_title( $post->post_name . '-' . $rolled ),
							],
							true
						);

						if ( ! is_wp_error( $new_id ) && $new_id > 0 ) {
							$copy_keys = [
								'_mv_workshop_city',
								'_mv_workshop_address',
								'_mv_workshop_hours',
								'_mv_workshop_price',
								'_mv_workshop_capacity',
							];
							foreach ( $copy_keys as $ck ) {
								$val = get_post_meta( $post->ID, $ck, true );
								if ( '' !== (string) $val ) {
									update_post_meta( (int) $new_id, $ck, $val );
								}
							}
							update_post_meta( (int) $new_id, '_mv_workshop_date', $rolled );
							update_post_meta( (int) $new_id, '_mv_workshop_rolling_slot', (string) $raw_slot );
							$existing_index[ $target_key ] = (int) $new_id;
						}
					}

					delete_post_meta( $post->ID, '_mv_workshop_rolling_slot' );
				}

				return [ 'ok' => true ];
			}
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function get_workshops_data(): array {
		$this->roll_expired_rolling_workshops();

		$posts = get_posts(
			[
				'post_type'      => self::CPT_WORKSHOP,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'meta_value',
				'meta_key'       => '_mv_workshop_date',
				'order'          => 'ASC',
			]
		);

		$list = [];
		foreach ( $posts as $post ) {
			$capacity    = (int) get_post_meta( $post->ID, '_mv_workshop_capacity', true );
			$seats_taken = $this->count_workshop_seats_taken( $post->ID );
			$raw_date    = (string) get_post_meta( $post->ID, '_mv_workshop_date', true );
			if ( ! Booking_Rules::is_workshop_date_open( $raw_date ) ) {
				continue;
			}
			$hours       = (string) get_post_meta( $post->ID, '_mv_workshop_hours', true );
			if ( '' === $hours ) {
				$hours = '09:00–17:00';
			}
			$list[]      = [
				'id'          => $post->ID,
				'slug'        => $post->post_name,
				'title'       => $post->post_title,
				'date'        => $raw_date,
				'date_label'  => $this->format_polish_date( $raw_date ),
				'hours'       => $hours,
				'city'        => (string) get_post_meta( $post->ID, '_mv_workshop_city', true ),
				'price'       => (float) get_post_meta( $post->ID, '_mv_workshop_price', true ),
				'capacity'    => $capacity,
				'seats_taken' => $seats_taken,
				'seats_left'  => max( 0, $capacity - $seats_taken ),
			];
		}

		usort(
			$list,
			static function ( array $a, array $b ): int {
				return strcmp( (string) $a['date'], (string) $b['date'] );
			}
		);

		return $list;
	}

	/**
	 * Execute a critical reservation section under a MariaDB GET_LOCK mutex.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T|array{response:WP_REST_Response}
	 */
	private function with_db_lock( string $lock_name, callable $callback, int $timeout = 5 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return $callback();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $timeout ) );
		if ( 1 !== (int) $acquired ) {
			return [
				'response' => new WP_REST_Response(
					[
						'booked'     => false,
						'registered' => false,
						'code'       => 'busy',
						'message'    => 'Trwa przetwarzanie równoległego zgłoszenia. Odśwież stronę i spróbuj ponownie.',
					],
					409
				),
			];
		}

		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	private function count_workshop_seats_taken( int $workshop_id ): int {
		$bookings = get_posts(
			[
				'post_type'      => self::CPT_BOOKING,
				'post_status'    => [ 'private', 'publish' ],
				'posts_per_page' => -1,
				'meta_query'     => [
					[
						'key'   => '_mv_booking_type',
						'value' => 'workshop',
					],
					[
						'key'   => '_mv_workshop_id',
						'value' => (string) $workshop_id,
					],
				],
			]
		);

		$total = 0;
		foreach ( $bookings as $b ) {
			$total += max( 1, (int) get_post_meta( $b->ID, '_mv_seats', true ) );
		}

		return $total;
	}

	/**
	 * @return array{exists:bool, used:bool}
	 */
	private function lookup_voucher_state( string $code ): array {
		$redeemed = get_option( self::OPT_REDEEMED, [] );
		$redeemed = is_array( $redeemed ) ? $redeemed : [];
		if ( isset( $redeemed[ $code ] ) ) {
			return [
				'exists' => true,
				'used'   => true,
			];
		}

		$demo_codes = get_option( self::OPT_DEMO_VOUCHERS, [] );
		if ( is_array( $demo_codes ) && in_array( $code, $demo_codes, true ) ) {
			return [
				'exists' => true,
				'used'   => false,
			];
		}

		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				[
					'status'     => [ 'processing', 'completed' ],
					'limit'      => 50,
					'meta_key'   => '_moduvan_voucher_codes',
					'meta_value' => $code,
					'meta_compare' => 'LIKE',
				]
			);
			foreach ( $orders as $order ) {
				$raw   = (string) $order->get_meta( '_moduvan_voucher_codes', true );
				$parts = array_map( 'trim', explode( ',', $raw ) );
				if ( in_array( $code, $parts, true ) ) {
					return [
						'exists' => true,
						'used'   => false,
					];
				}
			}
		}

		return [
			'exists' => false,
			'used'   => false,
		];
	}

	private function mark_voucher_redeemed( string $code, int $booking_id ): void {
		$redeemed          = get_option( self::OPT_REDEEMED, [] );
		$redeemed          = is_array( $redeemed ) ? $redeemed : [];
		$redeemed[ $code ] = [
			'booking_id'  => $booking_id,
			'redeemed_at' => gmdate( 'c' ),
		];
		update_option( self::OPT_REDEEMED, $redeemed, false );
	}

	private function next_business_day(): string {
		$dt = new DateTimeImmutable( 'tomorrow' );
		while ( (int) $dt->format( 'N' ) >= 6 ) {
			$dt = $dt->modify( '+1 day' );
		}
		return $dt->format( 'Y-m-d' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function extract_params( WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		if ( is_array( $json ) && [] !== $json ) {
			return $json;
		}
		$params = $request->get_params();
		return is_array( $params ) ? $params : [];
	}
}
