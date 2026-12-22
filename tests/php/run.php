<?php
/**
 * Minimal PHP 8.3 unit test runner for ModuVan Core (no external dependencies).
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/var/www/html/' );
}

$plugin_dir = '/var/www/html/wp-content/plugins/moduvan-core';
foreach (
	[
		$plugin_dir . '/includes/configurator/class-catalog.php',
		$plugin_dir . '/includes/configurator/class-configurator-engine.php',
		$plugin_dir . '/includes/shop/class-area-calculator.php',
		$plugin_dir . '/includes/shop/class-omnibus-price.php',
		$plugin_dir . '/includes/shop/class-cart-ux.php',
		$plugin_dir . '/includes/shop/class-order-received-ux.php',
		$plugin_dir . '/includes/b2b/class-nip-validator.php',
		$plugin_dir . '/includes/b2b/class-b2b-pricing.php',
		$plugin_dir . '/includes/pdf/class-quote-pdf.php',
		$plugin_dir . '/includes/bookings/class-booking-rules.php',
		$plugin_dir . '/includes/projects/class-project-rules.php',
		$plugin_dir . '/includes/frontend/class-contact-rules.php',
		$plugin_dir . '/includes/seo/class-schema-markup.php',
		$plugin_dir . '/includes/class-mailpit-smtp.php',
	] as $file
) {
	if ( file_exists( $file ) ) {
		require_once $file;
	}
}

function mv_assert_true( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Assertion failed (expected true): ' . $message );
	}
}

function mv_assert_false( bool $condition, string $message ): void {
	if ( $condition ) {
		throw new RuntimeException( 'Assertion failed (expected false): ' . $message );
	}
}

function mv_assert_same( mixed $expected, mixed $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException(
			sprintf(
				'Assertion failed (%s): expected %s, got %s',
				$message,
				var_export( $expected, true ),
				var_export( $actual, true )
			)
		);
	}
}

function mv_assert_contains( string $needle, string $haystack, string $message ): void {
	if ( ! str_contains( $haystack, $needle ) ) {
		throw new RuntimeException(
			sprintf( 'Assertion failed (%s): "%s" not found in "%s"', $message, $needle, $haystack )
		);
	}
}

require_once __DIR__ . '/ConfiguratorEngineTest.php';
require_once __DIR__ . '/Stage2LogicTest.php';
require_once __DIR__ . '/Stage3LogicTest.php';

$passed = 0;
$failed = 0;

$functions = get_defined_functions()['user'];
foreach ( $functions as $fn ) {
	if ( ! str_starts_with( $fn, 'test_' ) ) {
		continue;
	}
	try {
		$fn();
		echo "[PASS] {$fn}\n";
		++$passed;
	} catch ( Throwable $e ) {
		echo "[FAIL] {$fn}: {$e->getMessage()}\n";
		++$failed;
	}
}

echo sprintf( "\nSummary: %d passed, %d failed\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
