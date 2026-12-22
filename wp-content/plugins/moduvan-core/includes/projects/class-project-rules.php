<?php
/**
 * Pure domain rules for realizacja search normalization, GPS validation, van size resolution, safe excerpts, and 3D CTA links.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Projects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stateless helpers for realizacja catalog, map pins, and single views.
 */
final class Project_Rules {

	private const ALLOWED_MODULES = [
		'bed_longitudinal',
		'bed_transverse',
		'kitchen_compact',
		'kitchen_full',
		'worktop_fold',
	];

	private const ALLOWED_ADDONS = [
		'upper_cabinet_left',
		'power_pack_12v',
		'heater_2kw',
	];

	private const ALLOWED_FINISHES = [
		'birch_plywood',
		'hpl_graphite',
	];

	/**
	 * Normalize text for case- and diacritic-insensitive Polish search matching.
	 */
	public static function normalize_search_text( string $text ): string {
		$mapped = strtr(
			$text,
			[
				'ą' => 'a',
				'ć' => 'c',
				'ę' => 'e',
				'ł' => 'l',
				'ń' => 'n',
				'ó' => 'o',
				'ś' => 's',
				'ź' => 'z',
				'ż' => 'z',
				'Ą' => 'a',
				'Ć' => 'c',
				'Ę' => 'e',
				'Ł' => 'l',
				'Ń' => 'n',
				'Ó' => 'o',
				'Ś' => 's',
				'Ź' => 'z',
				'Ż' => 'z',
			]
		);

		$lower     = function_exists( 'mb_strtolower' ) ? mb_strtolower( $mapped, 'UTF-8' ) : strtolower( $mapped );
		$collapsed = preg_replace( '/\s+/u', ' ', $lower );

		return trim( is_string( $collapsed ) ? $collapsed : $lower );
	}

	/**
	 * Validate raw latitude/longitude pair and reject empty, out-of-range, or (0, 0) coordinates.
	 *
	 * @return array{lat: float, lng: float}|null
	 */
	public static function parse_coordinates( mixed $lat_raw, mixed $lng_raw ): ?array {
		if ( null === $lat_raw || '' === $lat_raw || false === $lat_raw ) {
			return null;
		}
		if ( null === $lng_raw || '' === $lng_raw || false === $lng_raw ) {
			return null;
		}
		if ( ! is_numeric( $lat_raw ) || ! is_numeric( $lng_raw ) ) {
			return null;
		}

		$lat = (float) $lat_raw;
		$lng = (float) $lng_raw;

		if ( ! is_finite( $lat ) || ! is_finite( $lng ) ) {
			return null;
		}
		if ( $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
			return null;
		}
		if ( abs( $lat ) < 0.00001 && abs( $lng ) < 0.00001 ) {
			return null;
		}

		return [
			'lat' => $lat,
			'lng' => $lng,
		];
	}

	/**
	 * Resolve normalized van size from explicit ACF select field or strict fallback on model name.
	 */
	public static function resolve_van_size( string $explicit_size, string $model_name ): string {
		$normalized_explicit = strtoupper( trim( $explicit_size ) );
		if ( '' !== $normalized_explicit ) {
			if ( in_array( $normalized_explicit, [ 'L1', 'L2H2', 'L3H2' ], true ) ) {
				return $normalized_explicit;
			}
			if ( 'INNY' === $normalized_explicit ) {
				return '';
			}
		}

		$model_trimmed = trim( $model_name );
		if ( '' === $model_trimmed ) {
			return '';
		}
		if ( 1 === preg_match( '/\bL2H2\b/i', $model_trimmed ) ) {
			return 'L2H2';
		}
		if ( 1 === preg_match( '/\bL3H\d\b/i', $model_trimmed ) ) {
			return 'L3H2';
		}
		if ( 1 === preg_match( '/\bL1(?:H\d)?\b/i', $model_trimmed ) ) {
			return 'L1';
		}

		return '';
	}

	/**
	 * Build an excerpt safely without invoking the_content filters (prevents recursion on empty excerpts).
	 */
	public static function build_safe_excerpt( string $raw_excerpt, string $raw_content, int $word_limit = 26 ): string {
		$source = trim( $raw_excerpt );
		if ( '' === $source ) {
			$source = $raw_content;
		}

		$without_blocks = preg_replace( '/<!--.*?-->/s', ' ', $source );
		$clean_html     = strip_tags( is_string( $without_blocks ) ? $without_blocks : $source );
		$decoded        = html_entity_decode( $clean_html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$collapsed      = preg_replace( '/\s+/u', ' ', $decoded );
		$text           = trim( is_string( $collapsed ) ? $collapsed : $decoded );

		if ( '' === $text ) {
			return '';
		}

		if ( '' !== trim( $raw_excerpt ) || $word_limit <= 0 ) {
			return $text;
		}

		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || count( $words ) <= $word_limit ) {
			return $text;
		}

		return implode( ' ', array_slice( $words, 0, $word_limit ) ) . '…';
	}

	/**
	 * Build configurator link and label matching this realization, falling back cleanly when unmapped.
	 *
	 * @param array<string, mixed> $preset Optional saved configurator preset meta.
	 * @return array{url: string, label: string, has_preset: bool}
	 */
	public static function build_configurator_cta( string $base_url, string $rozmiar, string $wykonczenie = '', array $preset = [] ): array {
		$preset_van = isset( $preset['van_size'] ) ? strtoupper( trim( (string) $preset['van_size'] ) ) : '';
		$van_size   = '';
		if ( in_array( $preset_van, [ 'L1', 'L2' ], true ) ) {
			$van_size = $preset_van;
		} elseif ( 'L1' === $rozmiar ) {
			$van_size = 'L1';
		} elseif ( 'L2H2' === $rozmiar ) {
			$van_size = 'L2';
		}

		$preset_finish = isset( $preset['finish'] ) ? trim( (string) $preset['finish'] ) : '';
		$raw_finish    = '' !== $preset_finish ? $preset_finish : trim( $wykonczenie );
		$finish        = in_array( $raw_finish, self::ALLOWED_FINISHES, true ) ? $raw_finish : '';

		$modules = [];
		if ( isset( $preset['modules'] ) && is_array( $preset['modules'] ) ) {
			foreach ( $preset['modules'] as $mod_id ) {
				$mod_key = trim( (string) $mod_id );
				if ( in_array( $mod_key, self::ALLOWED_MODULES, true ) && ! in_array( $mod_key, $modules, true ) ) {
					$modules[] = $mod_key;
				}
			}
		}

		$addons = [];
		if ( isset( $preset['addons'] ) && is_array( $preset['addons'] ) ) {
			foreach ( $preset['addons'] as $addon_id ) {
				$addon_key = trim( (string) $addon_id );
				if ( in_array( $addon_key, self::ALLOWED_ADDONS, true ) && ! in_array( $addon_key, $addons, true ) ) {
					$addons[] = $addon_key;
				}
			}
		}

		if ( '' === $van_size && '' === $finish && [] === $modules ) {
			return [
				'url'        => $base_url,
				'label'      => 'Otwórz konfigurator 3D',
				'has_preset' => false,
			];
		}

		$query = [];
		if ( '' !== $van_size ) {
			$query['van_size'] = $van_size;
		}
		if ( [] !== $modules ) {
			$query['modules'] = implode( ',', $modules );
		}
		if ( '' !== $finish ) {
			$query['finish'] = $finish;
		}
		if ( [] !== $addons ) {
			$query['addons'] = implode( ',', $addons );
		}

		$sep = str_contains( $base_url, '?' ) ? '&' : '?';

		return [
			'url'        => $base_url . $sep . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
			'label'      => 'Skonfiguruj podobny w 3D',
			'has_preset' => true,
		];
	}

	/**
	 * Return grammatically correct Polish label for realizacja count.
	 */
	public static function pluralize_realizacje( int $count ): string {
		$abs = abs( $count );
		if ( 1 === $abs ) {
			return 'przykładowa realizacja w Polsce';
		}

		$mod10  = $abs % 10;
		$mod100 = $abs % 100;
		if ( $mod10 >= 2 && $mod10 <= 4 && ( $mod100 < 12 || $mod100 > 14 ) ) {
			return 'przykładowe realizacje w Polsce';
		}

		return 'przykładowych realizacji w Polsce';
	}
}
