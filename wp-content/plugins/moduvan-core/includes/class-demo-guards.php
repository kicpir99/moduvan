<?php
/**
 * Demo environment HTTP and indexing guards.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ensures demo deployments emit noindex HTTP headers.
 */
final class Demo_Guards {

	public function register(): void {
		add_action( 'send_headers', [ $this, 'send_noindex_header' ] );
		add_action( 'phpmailer_init', [ $this, 'restrict_public_demo_recipients' ], PHP_INT_MAX );
	}

	public static function is_demo_mode(): bool {
		return ( defined( 'MODUVAN_DEMO_MODE' ) && MODUVAN_DEMO_MODE ) || '1' === getenv( 'MODUVAN_DEMO_MODE' );
	}

	public static function is_public_demo(): bool {
		return self::is_demo_mode() && ! in_array( wp_get_environment_type(), [ 'local', 'development' ], true );
	}

	public static function allows_client_email(): bool {
		return ! self::is_public_demo() || '1' === getenv( 'MODUVAN_ALLOW_PUBLIC_CLIENT_EMAIL' );
	}

	/**
	 * Keep WordPress and WooCommerce notifications in the controlled demo inbox.
	 */
	public function restrict_public_demo_recipients( $mailer ): void {
		if ( self::allows_client_email() ) {
			return;
		}

		$mailer->clearAllRecipients();
		$mailer->clearReplyTos();
		$recipient = sanitize_email( (string) get_option( 'admin_email' ) );
		if ( is_email( $recipient ) ) {
			$mailer->addAddress( $recipient );
		}
	}

	public function send_noindex_header(): void {
		if ( headers_sent() ) {
			return;
		}

		if ( $this->is_demo_or_discouraged() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
	}

	private function is_demo_or_discouraged(): bool {
		return self::is_demo_mode() || '0' === (string) get_option( 'blog_public', '1' );
	}
}
