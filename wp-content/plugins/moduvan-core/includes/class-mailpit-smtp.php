<?php
/**
 * Lightweight SMTP mailer routing for local Mailpit and production Brevo SMTP.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes wp_mail() through SMTP when MODUVAN_SMTP_HOST is configured.
 * Supports unauthenticated local Mailpit and authenticated TLS/SSL SMTP (e.g. Brevo).
 */
final class Mailpit_Smtp {

	public function register(): void {
		add_action( 'phpmailer_init', [ $this, 'configure_phpmailer' ] );
		add_filter( 'wp_mail_from', [ $this, 'filter_mail_from' ] );
		add_filter( 'wp_mail_from_name', [ $this, 'filter_mail_from_name' ] );
	}

	/**
	 * Read setting from environment variable or fallback PHP constant (wp-config.php).
	 */
	private static function read_setting( string $name ): string {
		$val = getenv( $name );
		if ( is_string( $val ) && '' !== trim( $val ) ) {
			return trim( $val );
		}

		if ( defined( $name ) ) {
			$const = constant( $name );
			if ( is_scalar( $const ) && '' !== trim( (string) $const ) ) {
				return trim( (string) $const );
			}
		}

		return '';
	}

	/**
	 * Resolve SMTP settings from raw values.
	 *
	 * @param array{host?:string,port?:int|string,user?:string,pass?:string,secure?:string} $env Raw SMTP configuration.
	 * @return array{enabled:bool,host?:string,port?:int,auth?:bool,username?:string,password?:string,secure?:string,auto_tls?:bool}
	 */
	public static function resolve_config( array $env ): array {
		$host = isset( $env['host'] ) ? trim( (string) $env['host'] ) : '';
		if ( '' === $host ) {
			return [ 'enabled' => false ];
		}

		$username = isset( $env['user'] ) ? trim( (string) $env['user'] ) : '';
		$password = isset( $env['pass'] ) ? (string) $env['pass'] : '';
		$has_auth = ( '' !== $username && '' !== trim( $password ) );

		$raw_port = isset( $env['port'] ) ? (int) $env['port'] : 0;
		$port     = $raw_port > 0 ? $raw_port : ( $has_auth ? 587 : 1025 );

		$raw_secure = isset( $env['secure'] ) ? strtolower( trim( (string) $env['secure'] ) ) : '';
		if ( 'none' === $raw_secure ) {
			$smtp_secure = '';
			$auto_tls    = false;
		} elseif ( 'ssl' === $raw_secure ) {
			$smtp_secure = 'ssl';
			$auto_tls    = true;
		} elseif ( 'tls' === $raw_secure ) {
			$smtp_secure = 'tls';
			$auto_tls    = true;
		} elseif ( $has_auth ) {
			$smtp_secure = ( 465 === $port ) ? 'ssl' : 'tls';
			$auto_tls    = true;
		} else {
			$smtp_secure = '';
			$auto_tls    = false;
		}

		return [
			'enabled'  => true,
			'host'     => $host,
			'port'     => $port,
			'auth'     => $has_auth,
			'username' => $has_auth ? $username : '',
			'password' => $has_auth ? $password : '',
			'secure'   => $smtp_secure,
			'auto_tls' => $auto_tls,
		];
	}

	/**
	 * Configure PHPMailer for local Mailpit or authenticated production SMTP (e.g. Brevo).
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 */
	public function configure_phpmailer( $phpmailer ): void {
		$config = self::resolve_config(
			[
				'host'   => self::read_setting( 'MODUVAN_SMTP_HOST' ),
				'port'   => self::read_setting( 'MODUVAN_SMTP_PORT' ),
				'user'   => self::read_setting( 'MODUVAN_SMTP_USER' ),
				'pass'   => self::read_setting( 'MODUVAN_SMTP_PASS' ),
				'secure' => self::read_setting( 'MODUVAN_SMTP_SECURE' ),
			]
		);

		if ( empty( $config['enabled'] ) ) {
			return;
		}

		$phpmailer->isSMTP();
		$phpmailer->Host        = $config['host'];
		$phpmailer->Port        = $config['port'];
		$phpmailer->SMTPAuth    = $config['auth'];
		$phpmailer->SMTPAutoTLS = $config['auto_tls'];
		$phpmailer->SMTPSecure  = $config['secure'];

		if ( $config['auth'] ) {
			$phpmailer->Username = $config['username'];
			$phpmailer->Password = $config['password'];
		}
	}

	public function filter_mail_from( string $from ): string {
		$env_from = self::read_setting( 'MODUVAN_SMTP_FROM' );
		if ( '' !== $env_from && is_email( $env_from ) ) {
			return $env_from;
		}

		return $from;
	}

	public function filter_mail_from_name( string $name ): string {
		$env_name = self::read_setting( 'MODUVAN_SMTP_FROM_NAME' );
		if ( '' !== $env_name ) {
			return $env_name;
		}

		return $name;
	}
}
