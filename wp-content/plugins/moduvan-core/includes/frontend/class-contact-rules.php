<?php
/**
 * Pure validation and header sanitization rules for the ModuVan contact form.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stateless rules for contact form validation and safe e-mail header construction.
 */
final class Contact_Rules {

	public const MAX_MESSAGE_LENGTH = 2000;

	/**
	 * Allowed inquiry topic labels.
	 *
	 * @return array<string, string>
	 */
	public static function allowed_topics(): array {
		return [
			'konsultacja' => 'Konsultacja techniczna zabudowy',
			'zamowienie'  => 'Zamówienie i dostawa paletowa',
			'b2b'         => 'Wycena B2B i floty',
			'warsztaty'   => 'Warsztaty budowy kampera',
		];
	}

	/**
	 * Strip CR/LF and RFC header delimiters from a sender display name before building Reply-To.
	 */
	public static function sanitize_header_name( string $name ): string {
		$cleaned = preg_replace( '/[\r\n<>",;:@]+/u', ' ', $name );
		$single  = preg_replace( '/\s+/u', ' ', is_string( $cleaned ) ? $cleaned : $name );
		$trimmed = trim( is_string( $single ) ? $single : '' );

		if ( '' === $trimmed ) {
			return '';
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $trimmed, 0, 80, 'UTF-8' ) : substr( $trimmed, 0, 80 );
	}

	/**
	 * Validate raw contact submission payload and return sanitized values + per-field error map.
	 *
	 * @param array<string, mixed> $input Raw submission fields.
	 * @return array{
	 *   valid: bool,
	 *   field_errors: array<string, string>,
	 *   clean: array{name: string, email: string, phone: string, topic: string, topic_label: string, message: string, rodo: bool}
	 * }
	 */
	public static function validate_submission( array $input ): array {
		$name    = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) ( $input['name'] ?? '' ) ) ) ?? '' );
		$email   = trim( (string) ( $input['email'] ?? '' ) );
		$phone   = trim( (string) ( $input['phone'] ?? '' ) );
		$topic   = trim( (string) ( $input['topic'] ?? '' ) );
		$message = trim( strip_tags( (string) ( $input['message'] ?? '' ) ) );
		$rodo    = filter_var( $input['rodo'] ?? false, FILTER_VALIDATE_BOOLEAN );

		if ( '' === $topic ) {
			$topic = 'konsultacja';
		}

		$topics       = self::allowed_topics();
		$field_errors = [];

		$name_len = function_exists( 'mb_strlen' ) ? mb_strlen( $name, 'UTF-8' ) : strlen( $name );
		if ( $name_len < 2 || $name_len > 120 ) {
			$field_errors['name'] = 'Podaj imię i nazwisko (od 2 do 120 znaków).';
		}

		if ( '' === $email || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			$field_errors['email'] = 'Podaj poprawny adres e-mail.';
		}

		if ( '' !== $phone ) {
			$phone_len = function_exists( 'mb_strlen' ) ? mb_strlen( $phone, 'UTF-8' ) : strlen( $phone );
			if ( $phone_len > 30 || 1 !== preg_match( '/^[0-9+\-\s()]+$/', $phone ) ) {
				$field_errors['phone'] = 'Podaj poprawny numer telefonu lub zostaw pole puste.';
			}
		}

		if ( ! array_key_exists( $topic, $topics ) ) {
			$field_errors['topic'] = 'Wybierz poprawny temat zapytania z listy.';
			$topic                 = 'konsultacja';
		}

		$msg_len = function_exists( 'mb_strlen' ) ? mb_strlen( $message, 'UTF-8' ) : strlen( $message );
		if ( $msg_len < 5 ) {
			$field_errors['message'] = 'Wpisz treść wiadomości (minimum 5 znaków).';
		} elseif ( $msg_len > self::MAX_MESSAGE_LENGTH ) {
			$field_errors['message'] = sprintf( 'Wiadomość może mieć maksymalnie %d znaków.', self::MAX_MESSAGE_LENGTH );
		}

		if ( ! $rodo ) {
			$field_errors['rodo'] = 'Zaznacz wymaganą zgodę na kontakt zwrotny.';
		}

		return [
			'valid'        => [] === $field_errors,
			'field_errors' => $field_errors,
			'clean'        => [
				'name'        => $name,
				'email'       => $email,
				'phone'       => $phone,
				'topic'       => $topic,
				'topic_label' => $topics[ $topic ],
				'message'     => $message,
				'rodo'        => $rodo,
			],
		];
	}
}
