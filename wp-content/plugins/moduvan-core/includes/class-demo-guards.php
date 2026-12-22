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
		if ( defined( 'MODUVAN_DEMO_MODE' ) && MODUVAN_DEMO_MODE ) {
			return true;
		}

		if ( getenv( 'MODUVAN_DEMO_MODE' ) === '1' ) {
			return true;
		}

		return '0' === (string) get_option( 'blog_public', '1' );
	}
}
