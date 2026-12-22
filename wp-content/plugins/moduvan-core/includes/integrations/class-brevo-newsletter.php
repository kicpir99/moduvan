<?php
/**
 * Brevo newsletter adapter (local test log when BREVO_API_KEY is empty).
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles newsletter opt-ins safely in demo/test mode and live Brevo API mode.
 */
final class Brevo_Newsletter {

	public const TEST_LOG_OPTION = 'moduvan_brevo_test_log';

	/**
	 * Subscribe a contact to Brevo or store a local test entry if API key is unset.
	 *
	 * @param array<string, mixed> $attributes Contact metadata.
	 * @return array<string, mixed>
	 */
	public function subscribe( string $email, array $attributes = [] ): array {
		$clean_email = sanitize_email( $email );
		if ( ! is_email( $clean_email ) ) {
			return [
				'ok'      => false,
				'mode'    => 'invalid',
				'message' => 'Nieprawidłowy adres e-mail dla newslettera.',
			];
		}

		$api_key = trim( (string) ( getenv( 'BREVO_API_KEY' ) ?: '' ) );
		if ( '' === $api_key ) {
			$log   = get_option( self::TEST_LOG_OPTION, [] );
			$log   = is_array( $log ) ? $log : [];
			$entry = [
				'email'       => $clean_email,
				'attributes'  => $attributes,
				'mode'        => 'test_local',
				'recorded_at' => gmdate( 'c' ),
			];
			$log[] = $entry;
			if ( count( $log ) > 50 ) {
				$log = array_slice( $log, -50 );
			}
			update_option( self::TEST_LOG_OPTION, $log, false );

			return [
				'ok'   => true,
				'mode' => 'test_local',
			];
		}

		$response = wp_remote_post(
			'https://api.brevo.com/v3/contacts',
			[
				'timeout' => 5,
				'headers' => [
					'accept'       => 'application/json',
					'content-type' => 'application/json',
					'api-key'      => $api_key,
				],
				'body'    => (string) wp_json_encode(
					[
						'email'         => $clean_email,
						'attributes'    => $attributes,
						'updateEnabled' => true,
					]
				),
			]
		);

		if ( is_wp_error( $response ) ) {
			return [
				'ok'      => false,
				'mode'    => 'brevo_api',
				'message' => $response->get_error_message(),
			];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		return [
			'ok'          => $code >= 200 && $code < 300,
			'mode'        => 'brevo_api',
			'status_code' => $code,
		];
	}
}
