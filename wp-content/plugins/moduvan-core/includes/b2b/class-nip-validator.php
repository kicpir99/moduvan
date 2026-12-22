<?php
/**
 * Polish NIP checksum validator and MF Biała Lista VAT lookup.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\B2B;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates Polish tax IDs (NIP) and fetches company metadata from Biała Lista VAT MF.
 */
final class Nip_Validator {

	public const SOURCE_LABEL = 'Biała Lista VAT MF';

	/**
	 * Normalize and validate a Polish NIP using the official modulo-11 checksum.
	 *
	 * @return array{valid:bool, normalized:string, message:string}
	 */
	public static function normalize_and_validate( string $nip ): array {
		$clean = strtoupper( preg_replace( '/[\s\-]+/', '', trim( $nip ) ) ?? '' );
		if ( str_starts_with( $clean, 'PL' ) ) {
			$clean = substr( $clean, 2 );
		}

		if ( ! preg_match( '/^\d{10}$/', $clean ) ) {
			return [
				'valid'      => false,
				'normalized' => $clean,
				'message'    => 'Numer NIP musi składać się z 10 cyfr.',
			];
		}

		if ( '0000000000' === $clean ) {
			return [
				'valid'      => false,
				'normalized' => $clean,
				'message'    => 'Podany numer NIP jest nieprawidłowy.',
			];
		}

		$weights = [ 6, 5, 7, 2, 3, 4, 5, 6, 7 ];
		$sum     = 0;
		for ( $i = 0; $i < 9; ++$i ) {
			$sum += (int) $clean[ $i ] * $weights[ $i ];
		}

		$checksum = $sum % 11;
		if ( 10 === $checksum || $checksum !== (int) $clean[9] ) {
			return [
				'valid'      => false,
				'normalized' => $clean,
				'message'    => 'Nieprawidłowa suma kontrolna numeru NIP.',
			];
		}

		return [
			'valid'      => true,
			'normalized' => $clean,
			'message'    => 'Numer NIP jest poprawny.',
		];
	}

	/**
	 * Query the Polish Ministry of Finance VAT Whitelist API (Biała Lista VAT MF).
	 *
	 * @return array<string, mixed>
	 */
	public static function lookup_mf_whitelist( string $nip ): array {
		$validation = self::normalize_and_validate( $nip );
		if ( ! $validation['valid'] ) {
			return [
				'valid_checksum' => false,
				'found'          => false,
				'nip'            => $validation['normalized'],
				'source'         => self::SOURCE_LABEL,
				'message'        => $validation['message'],
			];
		}

		$normalized = $validation['normalized'];
		$cache_key  = 'mv_mf_nip_' . $normalized;
		$cached     = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;
		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( ! function_exists( 'wp_remote_get' ) ) {
			return [
				'valid_checksum' => true,
				'found'          => false,
				'nip'            => $normalized,
				'source'         => self::SOURCE_LABEL,
				'message'        => 'Środowisko WordPress HTTP nie jest dostępne.',
			];
		}

		$date     = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Warsaw' ) ) )->format( 'Y-m-d' );
		$endpoint = sprintf( 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/%s?date=%s', $normalized, $date );
		$response = wp_remote_get(
			$endpoint,
			[
				'timeout' => 8,
				'headers' => [ 'Accept' => 'application/json' ],
			]
		);

		if ( is_wp_error( $response ) ) {
			return [
				'valid_checksum' => true,
				'found'          => false,
				'nip'            => $normalized,
				'source'         => self::SOURCE_LABEL,
				'api_available'  => false,
				'message'        => 'Nie udało się połączyć z API Biała Lista VAT MF. Suma kontrolna NIP jest poprawna.',
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code && 404 !== $code ) {
			return [
				'valid_checksum' => true,
				'found'          => false,
				'nip'            => $normalized,
				'source'         => self::SOURCE_LABEL,
				'api_available'  => false,
				'message'        => sprintf(
					'Rejestr Biała Lista VAT MF jest chwilowo niedostępny (HTTP %d). Suma kontrolna NIP jest poprawna — możesz wpisać dane firmy ręcznie.',
					$code
				),
			];
		}

		$subject = is_array( $body['result']['subject'] ?? null ) ? $body['result']['subject'] : null;
		if ( 404 === $code || null === $subject ) {
			$result = [
				'valid_checksum' => true,
				'found'          => false,
				'nip'            => $normalized,
				'source'         => self::SOURCE_LABEL,
				'api_available'  => true,
				'message'        => 'Brak aktywnego podmiotu w rejestrze Biała Lista VAT MF (suma kontrolna NIP poprawna).',
			];
			if ( function_exists( 'set_transient' ) ) {
				set_transient( $cache_key, $result, 1800 );
			}
			return $result;
		}

		$address_raw = (string) ( $subject['workingAddress'] ?: ( $subject['residenceAddress'] ?: '' ) );
		$parsed_addr = self::parse_polish_address( $address_raw );

		$result = [
			'valid_checksum' => true,
			'found'          => true,
			'nip'            => $normalized,
			'source'         => self::SOURCE_LABEL,
			'api_available'  => true,
			'name'           => (string) ( $subject['name'] ?? '' ),
			'status_vat'     => (string) ( $subject['statusVat'] ?? '' ),
			'regon'          => (string) ( $subject['regon'] ?? '' ),
			'address_raw'    => $address_raw,
			'street'         => $parsed_addr['street'],
			'postcode'       => $parsed_addr['postcode'],
			'city'           => $parsed_addr['city'],
			'message'        => 'Dane pobrane z rejestru Biała Lista VAT MF.',
		];

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $result, HOUR_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Split a Polish address string into street, postcode, and city where possible.
	 *
	 * @return array{street:string, postcode:string, city:string}
	 */
	private static function parse_polish_address( string $raw ): array {
		$street   = trim( $raw );
		$postcode = '';
		$city     = '';

		if ( preg_match( '/^(.*?),\s*(\d{2}-\d{3})\s+(.+)$/u', $raw, $m ) ) {
			$street   = trim( $m[1] );
			$postcode = trim( $m[2] );
			$city     = trim( $m[3] );
		}

		return [
			'street'   => $street,
			'postcode' => $postcode,
			'city'     => $city,
		];
	}
}
