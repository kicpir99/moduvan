<?php
/**
 * Unit tests for Stage 3 domain logic: Booking_Rules and Schema_Markup.
 */

declare(strict_types=1);

use ModuVanCore\Bookings\Booking_Rules;
use ModuVanCore\Frontend\Contact_Rules;
use ModuVanCore\Mailpit_Smtp;
use ModuVanCore\Projects\Project_Rules;
use ModuVanCore\Seo\Schema_Markup;
use ModuVanCore\Shop\Cart_Ux;

function test_measurement_slot_validation_rules(): void {
	mv_assert_true( class_exists( Booking_Rules::class ), 'Booking_Rules class must exist' );

	// Wednesday 2026-12-16 relative to 2026-12-09.
	$today = '2026-12-09';

	$past = Booking_Rules::validate_measurement_slot( '2026-12-08', '11:00', [], $today );
	mv_assert_false( $past['valid'], 'Past date must be rejected' );
	mv_assert_same( 'past_date', $past['code'], 'Past date code' );
	mv_assert_same( 422, $past['http_status'], 'Past date HTTP' );

	// 2026-12-12 is Saturday.
	$weekend = Booking_Rules::validate_measurement_slot( '2026-12-12', '11:00', [], $today );
	mv_assert_false( $weekend['valid'], 'Weekend must be rejected' );
	mv_assert_same( 'weekend_not_available', $weekend['code'], 'Weekend code' );
	mv_assert_same( 422, $weekend['http_status'], 'Weekend HTTP' );

	$bad_time = Booking_Rules::validate_measurement_slot( '2026-12-16', '22:00', [], $today );
	mv_assert_false( $bad_time['valid'], 'Unsupported time slot must be rejected' );
	mv_assert_same( 'invalid_slot', $bad_time['code'], 'Invalid slot code' );
	mv_assert_same( 422, $bad_time['http_status'], 'Invalid slot HTTP' );

	$ok = Booking_Rules::validate_measurement_slot( '2026-12-16', '11:00', [], $today );
	mv_assert_true( $ok['valid'], 'Weekday free slot must succeed' );
	mv_assert_same( '2026-12-16|11:00', $ok['slot_key'], 'Canonical slot key' );

	$booked = Booking_Rules::validate_measurement_slot( '2026-12-16', '11:00', [ '2026-12-16|11:00' ], $today );
	mv_assert_false( $booked['valid'], 'Already booked slot must be rejected' );
	mv_assert_same( 'slot_already_booked', $booked['code'], 'Booked code' );
	mv_assert_same( 409, $booked['http_status'], 'Booked HTTP 409' );

	// Same-day past and current slots relative to Europe/Warsaw time.
	$past_morning = Booking_Rules::validate_measurement_slot( '2026-12-16', '09:00', [], '2026-12-16', '16:36' );
	mv_assert_false( $past_morning['valid'], 'Earlier slot on the same day must be rejected' );
	mv_assert_same( 'past_slot', $past_morning['code'], 'Past slot code for 09:00' );
	mv_assert_same( 422, $past_morning['http_status'], 'Past slot HTTP 422' );

	$past_afternoon = Booking_Rules::validate_measurement_slot( '2026-12-16', '13:30', [], '2026-12-16', '16:36' );
	mv_assert_false( $past_afternoon['valid'], '13:30 at 16:36 must be rejected' );
	mv_assert_same( 'past_slot', $past_afternoon['code'], 'Past slot code for 13:30' );

	$exact_now = Booking_Rules::validate_measurement_slot( '2026-12-16', '13:30', [], '2026-12-16', '13:30' );
	mv_assert_false( $exact_now['valid'], 'Slot starting right now must be rejected' );
	mv_assert_same( 'past_slot', $exact_now['code'], 'Exact now slot code' );

	$future_same_day = Booking_Rules::validate_measurement_slot( '2026-12-16', '15:30', [], '2026-12-16', '13:30' );
	mv_assert_true( $future_same_day['valid'], 'Future slot later the same day must succeed' );
}

function test_workshop_capacity_and_voucher_rules(): void {
	mv_assert_true( class_exists( Booking_Rules::class ), 'Booking_Rules class must exist' );

	$ok = Booking_Rules::evaluate_workshop_registration( 6, 2, 1, 690.0, null );
	mv_assert_true( $ok['valid'], '1 seat out of 4 remaining must succeed' );
	mv_assert_same( 690.0, $ok['price_to_pay'], 'Full price for 1 seat' );
	mv_assert_same( 3, $ok['seats_left_after'], '3 seats left after booking' );

	$full = Booking_Rules::evaluate_workshop_registration( 6, 5, 2, 690.0, null );
	mv_assert_false( $full['valid'], 'Over capacity must fail' );
	mv_assert_same( 'workshop_full', $full['code'], 'Workshop full code' );
	mv_assert_same( 409, $full['http_status'], 'Workshop full HTTP 409' );

	$v_one = Booking_Rules::evaluate_workshop_registration(
		6,
		2,
		1,
		690.0,
		[ 'exists' => true, 'used' => false ]
	);
	mv_assert_true( $v_one['valid'], 'Unused voucher for 1 seat must succeed' );
	mv_assert_true( $v_one['voucher_applied'], 'Voucher applied flag' );
	mv_assert_same( 0.0, $v_one['price_to_pay'], '1 seat covered by voucher = 0 PLN' );

	$v_two = Booking_Rules::evaluate_workshop_registration(
		6,
		2,
		2,
		690.0,
		[ 'exists' => true, 'used' => false ]
	);
	mv_assert_true( $v_two['valid'], 'Unused voucher for 2 seats must succeed' );
	mv_assert_same( 690.0, $v_two['price_to_pay'], '1 seat covered by voucher, 1 paid = 690 PLN' );

	$v_used = Booking_Rules::evaluate_workshop_registration(
		6,
		2,
		1,
		690.0,
		[ 'exists' => true, 'used' => true ]
	);
	mv_assert_false( $v_used['valid'], 'Used voucher must fail' );
	mv_assert_same( 'voucher_already_used', $v_used['code'], 'Used voucher code' );
	mv_assert_same( 422, $v_used['http_status'], 'Used voucher HTTP' );

	$v_invalid = Booking_Rules::evaluate_workshop_registration(
		6,
		2,
		1,
		690.0,
		[ 'exists' => false, 'used' => false ]
	);
	mv_assert_false( $v_invalid['valid'], 'Unknown voucher must fail' );
	mv_assert_same( 'invalid_voucher', $v_invalid['code'], 'Invalid voucher code' );
	mv_assert_same( 422, $v_invalid['http_status'], 'Invalid voucher HTTP' );

	mv_assert_false( Booking_Rules::is_workshop_date_open( '2026-12-08', '2026-12-09' ), 'Past workshop date must be closed' );
	mv_assert_true( Booking_Rules::is_workshop_date_open( '2026-12-09', '2026-12-09' ), 'Same-day workshop date must be open' );
	mv_assert_true( Booking_Rules::is_workshop_date_open( '2026-12-20', '2026-12-09' ), 'Future workshop date must be open' );
	mv_assert_false( Booking_Rules::is_workshop_date_open( 'invalid', '2026-12-09' ), 'Invalid workshop date must be closed' );
}

function test_schema_markup_builders(): void {
	mv_assert_true( class_exists( Schema_Markup::class ), 'Schema_Markup class must exist' );

	$lb = Schema_Markup::build_local_business_schema( 'http://localhost:8080' );
	mv_assert_same( 'https://schema.org', $lb['@context'], 'Schema context' );
	mv_assert_same( 'LocalBusiness', $lb['@type'], 'LocalBusiness type' );
	mv_assert_same( 'ModuVan', $lb['name'], 'Business name' );

	$faqs = [
		[
			'question' => 'Ile trwa montaż zabudowy L1?',
			'answer'   => 'Standardowy montaż gotowych modułów trwa od 2 do 3 dni roboczych.',
		],
	];
	$faq = Schema_Markup::build_faq_schema( $faqs );
	mv_assert_same( 'https://schema.org', $faq['@context'], 'FAQ context' );
	mv_assert_same( 'FAQPage', $faq['@type'], 'FAQPage type' );
	mv_assert_same( 1, count( $faq['mainEntity'] ), 'FAQ mainEntity count' );
	mv_assert_same( 'Question', $faq['mainEntity'][0]['@type'], 'Question type' );
}

function test_project_rules_validation_and_search(): void {
	mv_assert_true( class_exists( Project_Rules::class ), 'Project_Rules class must exist' );

	// Polish diacritic normalization.
	mv_assert_same( 'gdansk', Project_Rules::normalize_search_text( 'Gdańsk' ), 'Gdańsk -> gdansk' );
	mv_assert_same( 'wroclaw', Project_Rules::normalize_search_text( '  Wrocław ' ), 'Wrocław -> wroclaw' );
	mv_assert_same( 'krakow lodz', Project_Rules::normalize_search_text( 'KRAKÓW Łódź' ), 'KRAKÓW Łódź -> krakow lodz' );

	// GPS coordinate parsing and rejection of empty / out-of-range / (0, 0).
	mv_assert_same( null, Project_Rules::parse_coordinates( '', '' ), 'Empty coordinates must return null' );
	mv_assert_same( null, Project_Rules::parse_coordinates( null, 19.9 ), 'Null lat must return null' );
	mv_assert_same( null, Project_Rules::parse_coordinates( 0, 0 ), 'Zero island (0, 0) must return null' );
	mv_assert_same( null, Project_Rules::parse_coordinates( 95.0, 19.9 ), 'Out-of-range lat must return null' );
	mv_assert_same( null, Project_Rules::parse_coordinates( 50.0, 185.0 ), 'Out-of-range lng must return null' );
	$valid_gps = Project_Rules::parse_coordinates( '50.0647', '19.9450' );
	mv_assert_same( [ 'lat' => 50.0647, 'lng' => 19.945 ], $valid_gps, 'Valid coordinate pair must parse to floats' );

	// Van size resolution: explicit ACF field wins, Transit L2H1 must NOT match L2H2.
	mv_assert_same( 'L1', Project_Rules::resolve_van_size( 'L1', 'Custom Van' ), 'Explicit L1' );
	mv_assert_same( 'L3H2', Project_Rules::resolve_van_size( 'L3H2', 'Ducato L2H2' ), 'Explicit L3H2 overrides model' );
	mv_assert_same( '', Project_Rules::resolve_van_size( 'inny', 'Ducato L2H2' ), 'Explicit inny returns empty' );
	mv_assert_same( '', Project_Rules::resolve_van_size( '', 'Ford Transit L2H1' ), 'Transit L2H1 must NOT resolve as L2H2' );
	mv_assert_same( 'L2H2', Project_Rules::resolve_van_size( '', 'Fiat Ducato L2H2' ), 'Strict L2H2 fallback' );
	mv_assert_same( 'L1', Project_Rules::resolve_van_size( '', 'VW Transporter T6.1 L1' ), 'Strict L1 fallback' );

	// Safe excerpt extraction without WP hooks.
	$manual = Project_Rules::build_safe_excerpt( '  Ręczny   opis projektu  ', '<p>Treść</p>', 5 );
	mv_assert_same( 'Ręczny opis projektu', $manual, 'Manual excerpt preserved and whitespace-collapsed' );
	$auto = Project_Rules::build_safe_excerpt( '', '<!-- wp:paragraph --><p>Jeden dwa trzy cztery pięć sześć</p><!-- /wp:paragraph -->', 4 );
	mv_assert_same( 'Jeden dwa trzy cztery…', $auto, 'Auto excerpt strips block comments & tags and truncates safely' );

	// Configurator CTA builder: mapped preset vs unmapped L3H2 fallback.
	$mapped = Project_Rules::build_configurator_cta(
		'http://localhost:8080/konfigurator/',
		'L2H2',
		'hpl_graphite',
		[
			'van_size' => 'L2',
			'modules'  => [ 'bed_longitudinal', 'kitchen_full', 'unknown_mod' ],
			'finish'   => 'hpl_graphite',
			'addons'   => [ 'power_pack_12v' ],
		]
	);
	mv_assert_true( $mapped['has_preset'], 'Mapped L2H2 HPL must have preset' );
	mv_assert_same( 'Skonfiguruj podobny w 3D', $mapped['label'], 'Mapped CTA label' );
	mv_assert_contains( 'van_size=L2', $mapped['url'], 'Mapped URL van_size=L2' );
	mv_assert_contains( 'finish=hpl_graphite', $mapped['url'], 'Mapped URL finish' );
	mv_assert_contains( 'bed_longitudinal', $mapped['url'], 'Mapped URL modules' );

	$fallback = Project_Rules::build_configurator_cta( 'http://localhost:8080/konfigurator/', 'L3H2', '', [] );
	mv_assert_false( $fallback['has_preset'], 'Unmapped L3H2 must fall back to generic CTA' );
	mv_assert_same( 'Otwórz konfigurator 3D', $fallback['label'], 'Unmapped CTA label' );
	mv_assert_same( 'http://localhost:8080/konfigurator/', $fallback['url'], 'Unmapped URL without params' );

	// Polish pluralization.
	mv_assert_same( 'przykładowa realizacja w Polsce', Project_Rules::pluralize_realizacje( 1 ), 'Singular 1' );
	mv_assert_same( 'przykładowe realizacje w Polsce', Project_Rules::pluralize_realizacje( 2 ), 'Plural 2' );
	mv_assert_same( 'przykładowe realizacje w Polsce', Project_Rules::pluralize_realizacje( 4 ), 'Plural 4' );
	mv_assert_same( 'przykładowych realizacji w Polsce', Project_Rules::pluralize_realizacje( 5 ), 'Genitive plural 5' );
	mv_assert_same( 'przykładowych realizacji w Polsce', Project_Rules::pluralize_realizacje( 6 ), 'Genitive plural 6' );
	mv_assert_same( 'przykładowych realizacji w Polsce', Project_Rules::pluralize_realizacje( 12 ), 'Genitive plural 12' );
	mv_assert_same( 'przykładowe realizacje w Polsce', Project_Rules::pluralize_realizacje( 22 ), 'Plural 22' );
}

function test_contact_rules_validation_and_header_sanitization(): void {
	mv_assert_true( class_exists( Contact_Rules::class ), 'Contact_Rules class must exist' );

	// Header sanitization removes CR/LF and delimiters.
	$clean_name = Contact_Rules::sanitize_header_name( "Jan <Test>\r\nBcc:evil@x.com; \"Admin\"" );
	mv_assert_false( str_contains( $clean_name, "\r" ), 'Header name strips CR' );
	mv_assert_false( str_contains( $clean_name, "\n" ), 'Header name strips LF' );
	mv_assert_false( str_contains( $clean_name, '<' ), 'Header name strips <' );
	mv_assert_false( str_contains( $clean_name, '>' ), 'Header name strips >' );
	mv_assert_false( str_contains( $clean_name, '@' ), 'Header name strips @' );

	// Valid submission with phone and topic.
	$ok = Contact_Rules::validate_submission(
		[
			'name'    => 'Jan Kowalski',
			'email'   => 'jan@moduvan.example',
			'phone'   => '+48 500 111 222',
			'topic'   => 'b2b',
			'message' => 'Pytanie o zabudowę L2H2 dla dwóch aut.',
			'rodo'    => '1',
		]
	);
	mv_assert_true( $ok['valid'], 'Valid contact submission passes' );
	mv_assert_same( 'Wycena B2B i floty', $ok['clean']['topic_label'], 'Topic label resolved' );

	// Invalid submission returns per-field errors.
	$bad = Contact_Rules::validate_submission(
		[
			'name'    => 'A',
			'email'   => 'not-an-email',
			'phone'   => 'abc###',
			'topic'   => 'hacked_topic',
			'message' => 'Hi',
			'rodo'    => false,
		]
	);
	mv_assert_false( $bad['valid'], 'Invalid contact submission fails' );
	mv_assert_true( isset( $bad['field_errors']['name'] ), 'Error for short name' );
	mv_assert_true( isset( $bad['field_errors']['email'] ), 'Error for invalid email' );
	mv_assert_true( isset( $bad['field_errors']['phone'] ), 'Error for invalid phone' );
	mv_assert_true( isset( $bad['field_errors']['topic'] ), 'Error for unknown topic' );
	mv_assert_true( isset( $bad['field_errors']['message'] ), 'Error for short message' );
	mv_assert_true( isset( $bad['field_errors']['rodo'] ), 'Error for unchecked rodo' );

	// Message exceeding 2000 chars fails.
	$too_long = Contact_Rules::validate_submission(
		[
			'name'    => 'Jan Kowalski',
			'email'   => 'jan@moduvan.example',
			'message' => str_repeat( 'a', 2001 ),
			'rodo'    => true,
		]
	);
	mv_assert_false( $too_long['valid'], 'Over 2000-char message fails' );
	mv_assert_true( isset( $too_long['field_errors']['message'] ), 'Message length error returned' );
}

function test_cart_ux_voucher_detection_and_edit_url(): void {
	mv_assert_true( class_exists( Cart_Ux::class ), 'Cart_Ux class must exist' );

	mv_assert_true( Cart_Ux::is_workshop_voucher_code( 'MV-VCH-DEMO2026' ), 'Exact voucher prefix matches' );
	mv_assert_true( Cart_Ux::is_workshop_voucher_code( '  mv-vch-abc12345 ' ), 'Lowercase/spaced voucher prefix matches' );
	mv_assert_false( Cart_Ux::is_workshop_voucher_code( 'AKCESORIA10' ), 'Store coupon must not be flagged as workshop voucher' );
	mv_assert_false( Cart_Ux::is_workshop_voucher_code( '' ), 'Empty code must return false' );

	$url = Cart_Ux::build_configurator_edit_url(
		'http://localhost:8080/konfigurator/',
		[
			'van_size' => 'L2',
			'modules'  => [ 'bed_longitudinal', 'kitchen_full' ],
			'finish'   => 'hpl_graphite',
			'addons'   => [ 'power_pack_12v', 'upper_cabinet' ],
		],
		'abc123key'
	);
	mv_assert_contains( 'http://localhost:8080/konfigurator/?', $url, 'Edit URL preserves base path' );
	mv_assert_contains( 'van_size=L2', $url, 'Edit URL includes van_size' );
	mv_assert_contains( 'modules=bed_longitudinal%2Ckitchen_full', $url, 'Edit URL encodes modules list' );
	mv_assert_contains( 'finish=hpl_graphite', $url, 'Edit URL includes finish' );
	mv_assert_contains( 'addons=power_pack_12v%2Cupper_cabinet', $url, 'Edit URL encodes addons' );
	mv_assert_contains( 'edit_cart_item=abc123key', $url, 'Edit URL preserves edit_cart_item key' );

	mv_assert_same(
		'http://localhost:8080/konfigurator/',
		Cart_Ux::build_configurator_edit_url( 'http://localhost:8080/konfigurator/', [] ),
		'Empty config returns bare configurator URL'
	);
}

function test_smtp_config_resolution_mailpit_and_brevo(): void {
	mv_assert_true( class_exists( Mailpit_Smtp::class ), 'Mailpit_Smtp class must exist' );

	// 1. Empty host disables SMTP routing.
	$disabled = Mailpit_Smtp::resolve_config( [ 'host' => '  ', 'port' => 587 ] );
	mv_assert_false( $disabled['enabled'], 'Empty host must disable SMTP' );

	// 2. Local Mailpit without auth/TLS.
	$mailpit = Mailpit_Smtp::resolve_config(
		[
			'host'   => 'mailpit',
			'port'   => '1025',
			'user'   => '',
			'pass'   => '',
			'secure' => '',
		]
	);
	mv_assert_true( $mailpit['enabled'], 'Mailpit must be enabled' );
	mv_assert_same( 'mailpit', $mailpit['host'], 'Mailpit host' );
	mv_assert_same( 1025, $mailpit['port'], 'Mailpit port' );
	mv_assert_false( $mailpit['auth'], 'Mailpit must not use auth' );
	mv_assert_same( '', $mailpit['secure'], 'Mailpit must not use TLS/SSL' );
	mv_assert_false( $mailpit['auto_tls'], 'Mailpit must disable auto TLS' );

	// 3. Brevo TLS on port 587 with empty explicit secure.
	$brevo = Mailpit_Smtp::resolve_config(
		[
			'host'   => 'smtp-relay.brevo.com',
			'port'   => '587',
			'user'   => 'smtp-user@example.com',
			'pass'   => 'dummy-pass',
			'secure' => '',
		]
	);
	mv_assert_true( $brevo['enabled'], 'Brevo must be enabled' );
	mv_assert_same( 587, $brevo['port'], 'Brevo port' );
	mv_assert_true( $brevo['auth'], 'Brevo must enable auth' );
	mv_assert_same( 'tls', $brevo['secure'], 'Brevo defaults to tls on 587' );
	mv_assert_true( $brevo['auto_tls'], 'Brevo enables auto TLS' );

	// 4. SSL on port 465 with auth.
	$ssl = Mailpit_Smtp::resolve_config(
		[
			'host' => 'smtp.example.com',
			'port' => 465,
			'user' => 'u',
			'pass' => 'p',
		]
	);
	mv_assert_same( 'ssl', $ssl['secure'], 'Port 465 with auth defaults to ssl' );
	mv_assert_true( $ssl['auto_tls'], 'SSL enables auto TLS' );

	// 5. Explicit secure=none with auth disables encryption.
	$none = Mailpit_Smtp::resolve_config(
		[
			'host'   => 'smtp.internal.local',
			'port'   => 2525,
			'user'   => 'u',
			'pass'   => 'p',
			'secure' => 'none',
		]
	);
	mv_assert_true( $none['auth'], 'Auth still enabled when explicit none' );
	mv_assert_same( '', $none['secure'], 'Explicit none clears secure' );
	mv_assert_false( $none['auto_tls'], 'Explicit none disables auto TLS' );
}
