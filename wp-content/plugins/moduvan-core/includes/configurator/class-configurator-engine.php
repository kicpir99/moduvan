<?php
/**
 * Server-side validation, 3D AABB collision checks, and authoritative pricing.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Configurator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Evaluates a client configuration payload strictly from server catalog rules.
 */
final class Configurator_Engine {

	public const FORBIDDEN_PRICE_KEYS = [
		'price',
		'total',
		'total_price',
		'unit_price',
		'custom_price',
		'amount',
		'subtotal',
		'line_total',
	];

	private Catalog $catalog;

	public function __construct( ?Catalog $catalog = null ) {
		$this->catalog = $catalog ?? new Catalog();
	}

	/**
	 * Compute the lowest server-validated price across all valid single-module configurations.
	 */
	public function get_minimum_valid_price(): int {
		$catalog   = $this->catalog->get_catalog();
		$van_sizes = array_keys( $catalog['van_sizes'] ?? [] );
		$modules   = array_keys( $catalog['modules'] ?? [] );
		$finishes  = array_keys( $catalog['finishes'] ?? [] );

		$min_price = null;
		foreach ( $van_sizes as $van_size ) {
			foreach ( $modules as $module_id ) {
				foreach ( $finishes as $finish_id ) {
					$res = $this->evaluate(
						[
							'van_size' => $van_size,
							'modules'  => [ $module_id ],
							'finish'   => $finish_id,
						]
					);
					if ( ! empty( $res['valid'] ) && isset( $res['total_price'] ) ) {
						$price = (int) $res['total_price'];
						if ( null === $min_price || $price < $min_price ) {
							$min_price = $price;
						}
					}
				}
			}
		}

		return $min_price ?? 0;
	}

	/**
	 * Validate selected IDs, detect geometric collisions, and compute price.
	 *
	 * @param array<string, mixed> $payload Client payload containing only option IDs.
	 * @return array<string, mixed>
	 */
	public function evaluate( array $payload ): array {
		$forbidden_key = $this->find_forbidden_price_key( $payload );
		if ( null !== $forbidden_key ) {
			return $this->error_result(
				400,
				'client_price_forbidden',
				sprintf(
					'Cena jest wyliczana wyłącznie po stronie serwera. Niedozwolone pole w żądaniu: %s.',
					$forbidden_key
				)
			);
		}

		$catalog   = $this->catalog->get_catalog();
		$van_sizes = $catalog['van_sizes'];
		$modules   = $catalog['modules'];
		$finishes  = $catalog['finishes'];
		$addons    = $catalog['addons'] ?? [];

		$van_size = $payload['van_size'] ?? null;
		if ( ! is_string( $van_size ) || ! isset( $van_sizes[ $van_size ] ) ) {
			return $this->error_result(
				422,
				'invalid_van_size',
				'Wybrany rozmiar vana jest niedostępny. Dostępne rozmiary to L1 oraz L2.'
			);
		}

		$finish_id = $payload['finish'] ?? null;
		if ( ! is_string( $finish_id ) || ! isset( $finishes[ $finish_id ] ) ) {
			return $this->error_result(
				422,
				'invalid_finish',
				'Wybrane wykończenie jest niedostępne.'
			);
		}

		$raw_modules = $payload['modules'] ?? null;
		if ( ! is_array( $raw_modules ) || [] === $raw_modules ) {
			return $this->error_result(
				422,
				'no_modules_selected',
				'Wybierz co najmniej jeden moduł zabudowy, aby wyliczyć zestaw.'
			);
		}

		$seen_modules = [];
		$seen_groups  = [];
		foreach ( $raw_modules as $mod_id ) {
			if ( ! is_string( $mod_id ) || ! isset( $modules[ $mod_id ] ) ) {
				return $this->error_result(
					422,
					'invalid_module',
					'Wybrano nieznany lub niedostępny moduł zabudowy.'
				);
			}

			if ( isset( $seen_modules[ $mod_id ] ) ) {
				return $this->error_result(
					422,
					'duplicate_module_group',
					'Ten sam moduł został wskazany wielokrotnie.'
				);
			}

			$group = $modules[ $mod_id ]['group'];
			if ( isset( $seen_groups[ $group ] ) ) {
				$group_label = $catalog['groups'][ $group ]['label'] ?? $group;
				return $this->error_result(
					422,
					'duplicate_module_group',
					sprintf( 'W grupie "%s" można wybrać tylko jeden wariant modułu.', $group_label )
				);
			}

			$seen_modules[ $mod_id ] = true;
			$seen_groups[ $group ]   = true;
		}

		// Canonical order follows catalog definition order for deterministic hashes.
		$canonical_modules = [];
		foreach ( array_keys( $modules ) as $catalog_mod_id ) {
			if ( isset( $seen_modules[ $catalog_mod_id ] ) ) {
				$canonical_modules[] = $catalog_mod_id;
			}
		}

		$van = $van_sizes[ $van_size ];
		foreach ( $canonical_modules as $mod_id ) {
			$aabb = $modules[ $mod_id ]['aabb_by_van'][ $van_size ] ?? null;
			if ( null === $aabb || ! $this->fits_inside_van( $aabb, $van ) ) {
				return $this->error_result(
					422,
					'out_of_bounds',
					sprintf( 'Moduł "%s" nie mieści się w przestrzeni ładunkowej %s.', $modules[ $mod_id ]['label'], $van['label'] )
				);
			}
		}

		$raw_addons = $payload['addons'] ?? [];
		if ( ! is_array( $raw_addons ) ) {
			return $this->error_result(
				422,
				'invalid_addon',
				'Lista wybranych dodatków i instalacji ma nieprawidłowy format.'
			);
		}

		$seen_addons = [];
		foreach ( $raw_addons as $addon_id ) {
			if ( ! is_string( $addon_id ) || ! isset( $addons[ $addon_id ] ) ) {
				return $this->error_result(
					422,
					'invalid_addon',
					'Wybrano nieznany lub niedostępny dodatek instalacyjny.'
				);
			}
			if ( isset( $seen_addons[ $addon_id ] ) ) {
				return $this->error_result(
					422,
					'duplicate_addon',
					'Ten sam dodatek został wskazany wielokrotnie.'
				);
			}
			$seen_addons[ $addon_id ] = true;
		}

		$canonical_addons = [];
		foreach ( array_keys( $addons ) as $catalog_addon_id ) {
			if ( isset( $seen_addons[ $catalog_addon_id ] ) ) {
				$canonical_addons[] = $catalog_addon_id;
			}
		}

		$space_metrics = $this->compute_space_metrics( $canonical_modules, $modules, $van );
		$finish        = $finishes[ $finish_id ];
		$calc          = $this->build_breakdown_and_totals( $van, $canonical_modules, $modules, $finish, $canonical_addons, $addons );

		$collisions = $this->detect_collisions( $canonical_modules, $modules, $van_size );
		if ( [] !== $collisions ) {
			$first = $collisions[0];
			return [
				'valid'               => false,
				'http_status'         => 422,
				'code'                => 'module_collision',
				'message'             => sprintf(
					'Kolizja zabudowy w wanie %s: moduły "%s" i "%s" zachodzą na siebie na długości o %d mm. Wybierz krótszy wariant modułu lub przełącz van na rozmiar L2.',
					$van_size,
					$first['module_a_label'],
					$first['module_b_label'],
					$first['overlap_z_mm']
				),
				'collisions'          => $collisions,
				'space_metrics'       => $space_metrics,
				'total_price'         => null,
				'total_weight_kg'     => null,
				'breakdown'           => [],
				'estimated_weight_kg' => $calc['total_weight_kg'],
				'selected_breakdown'  => $calc['breakdown'],
				'canonical'           => [
					'van_size' => $van_size,
					'modules'  => $canonical_modules,
					'finish'   => $finish_id,
					'addons'   => $canonical_addons,
				],
			];
		}

		$total_price     = $calc['total_price'];
		$total_weight_kg = $calc['total_weight_kg'];
		$module_labels   = $calc['module_labels'];
		$addon_labels    = $calc['addon_labels'];
		$breakdown       = $calc['breakdown'];

		$canonical = [
			'van_size' => $van_size,
			'modules'  => $canonical_modules,
			'finish'   => $finish_id,
			'addons'   => $canonical_addons,
		];

		$config_hash = hash(
			'sha256',
			(string) json_encode( $canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
		);

		$snapshot = [
			'van_size'        => $van_size,
			'van_label'       => $van['label'],
			'modules'         => $canonical_modules,
			'module_labels'   => $module_labels,
			'finish'          => $finish_id,
			'finish_label'    => $finish['label'],
			'addons'          => $canonical_addons,
			'addon_labels'    => $addon_labels,
			'total_price'     => $total_price,
			'total_weight_kg' => $total_weight_kg,
			'space_metrics'   => $space_metrics,
			'currency'        => $catalog['currency'],
			'breakdown'       => $breakdown,
			'config_hash'     => $config_hash,
		];

		return [
			'valid'           => true,
			'http_status'     => 200,
			'code'            => 'ok',
			'message'         => 'Konfiguracja poprawna.',
			'collisions'      => [],
			'space_metrics'   => $space_metrics,
			'total_price'     => $total_price,
			'total_weight_kg' => $total_weight_kg,
			'currency'        => $catalog['currency'],
			'breakdown'       => $breakdown,
			'canonical'       => $canonical,
			'config_hash'     => $config_hash,
			'snapshot'        => $snapshot,
		];
	}

	/**
	 * Build itemised breakdown, price total, and weight total from catalog rules.
	 *
	 * @param array<string, mixed> $van               Van spec.
	 * @param array<int, string>   $canonical_modules Canonical module IDs.
	 * @param array<string, mixed> $modules           Catalog modules.
	 * @param array<string, mixed> $finish            Finish spec.
	 * @param array<int, string>   $canonical_addons  Canonical addon IDs.
	 * @param array<string, mixed> $addons            Catalog addons.
	 * @return array<string, mixed>
	 */
	private function build_breakdown_and_totals(
		array $van,
		array $canonical_modules,
		array $modules,
		array $finish,
		array $canonical_addons = [],
		array $addons = []
	): array {
		$total_price     = (int) $van['base_price'];
		$total_weight_kg = (int) $van['base_weight_kg'];

		$breakdown = [
			[
				'key'       => 'base',
				'label'     => $van['base_label'],
				'price'     => (int) $van['base_price'],
				'weight_kg' => (int) $van['base_weight_kg'],
			],
		];

		$module_labels = [];
		foreach ( $canonical_modules as $mod_id ) {
			$mod              = $modules[ $mod_id ];
			$total_price     += (int) $mod['price'];
			$total_weight_kg += (int) $mod['weight_kg'];
			$module_labels[]  = $mod['label'];
			$breakdown[]      = [
				'key'       => $mod_id,
				'label'     => $mod['label'],
				'price'     => (int) $mod['price'],
				'weight_kg' => (int) $mod['weight_kg'],
			];
		}

		$total_price += (int) $finish['price'];
		$breakdown[]  = [
			'key'       => $finish['id'],
			'label'     => 'Wykończenie: ' . $finish['label'],
			'price'     => (int) $finish['price'],
			'weight_kg' => 0,
		];

		$addon_labels = [];
		foreach ( $canonical_addons as $addon_id ) {
			$addon            = $addons[ $addon_id ];
			$total_price     += (int) $addon['price'];
			$total_weight_kg += (int) $addon['weight_kg'];
			$addon_labels[]   = $addon['label'];
			$breakdown[]      = [
				'key'       => $addon_id,
				'label'     => 'Dodatek: ' . $addon['label'],
				'price'     => (int) $addon['price'],
				'weight_kg' => (int) $addon['weight_kg'],
			];
		}

		return [
			'total_price'     => $total_price,
			'total_weight_kg' => $total_weight_kg,
			'module_labels'   => $module_labels,
			'addon_labels'    => $addon_labels,
			'breakdown'       => $breakdown,
		];
	}

	/**
	 * Compute cargo floor occupancy, free area, and minimum aisle clearance.
	 *
	 * @param array<int, string>   $canonical_modules Canonical module IDs.
	 * @param array<string, mixed> $modules           Catalog modules.
	 * @param array<string, mixed> $van               Van spec.
	 * @return array<string, mixed>
	 */
	private function compute_space_metrics( array $canonical_modules, array $modules, array $van ): array {
		$van_w     = (int) $van['width_mm'];
		$van_l     = (int) $van['length_mm'];
		$van_id    = (string) $van['id'];
		$bay_mm2   = (float) ( $van_w * $van_l );
		$floor_m2  = round( $bay_mm2 / 1000000.0, 2 );

		$rects = [];
		foreach ( $canonical_modules as $mod_id ) {
			$aabb = $modules[ $mod_id ]['aabb_by_van'][ $van_id ] ?? null;
			if ( is_array( $aabb ) ) {
				$rects[] = [
					'x0' => (int) $aabb['x'][0],
					'x1' => (int) $aabb['x'][1],
					'z0' => (int) $aabb['z'][0],
					'z1' => (int) $aabb['z'][1],
				];
			}
		}

		$rect_area = static function ( array $r ): float {
			return (float) ( max( 0, $r['x1'] - $r['x0'] ) * max( 0, $r['z1'] - $r['z0'] ) );
		};

		$intersect_2 = static function ( array $a, array $b ): array {
			return [
				'x0' => max( $a['x0'], $b['x0'] ),
				'x1' => min( $a['x1'], $b['x1'] ),
				'z0' => max( $a['z0'], $b['z0'] ),
				'z1' => min( $a['z1'], $b['z1'] ),
			];
		};

		$union_mm2 = 0.0;
		$n         = count( $rects );
		for ( $i = 0; $i < $n; ++$i ) {
			$union_mm2 += $rect_area( $rects[ $i ] );
		}
		for ( $i = 0; $i < $n; ++$i ) {
			for ( $j = $i + 1; $j < $n; ++$j ) {
				$union_mm2 -= $rect_area( $intersect_2( $rects[ $i ], $rects[ $j ] ) );
			}
		}
		for ( $i = 0; $i < $n; ++$i ) {
			for ( $j = $i + 1; $j < $n; ++$j ) {
				for ( $k = $j + 1; $k < $n; ++$k ) {
					$union_mm2 += $rect_area( $intersect_2( $intersect_2( $rects[ $i ], $rects[ $j ] ), $rects[ $k ] ) );
				}
			}
		}

		$union_mm2    = max( 0.0, min( $bay_mm2, $union_mm2 ) );
		$occupied_m2  = round( $union_mm2 / 1000000.0, 2 );
		$free_m2      = round( max( 0.0, $floor_m2 - $occupied_m2 ), 2 );
		$occupied_pct = $floor_m2 > 0 ? (int) round( ( $occupied_m2 / $floor_m2 ) * 100 ) : 0;

		$aisle_mm       = $van_w;
		$partial_rects  = array_values(
			array_filter(
				$rects,
				static fn( array $r ): bool => ( $r['x1'] - $r['x0'] ) < (int) round( $van_w * 0.85 )
			)
		);
		$pn             = count( $partial_rects );
		for ( $i = 0; $i < $pn; ++$i ) {
			$r          = $partial_rects[ $i ];
			$single_gap = max( $r['x0'], $van_w - $r['x1'] );
			$aisle_mm   = min( $aisle_mm, $single_gap );

			for ( $j = $i + 1; $j < $pn; ++$j ) {
				$o = $partial_rects[ $j ];
				if ( min( $r['z1'], $o['z1'] ) > max( $r['z0'], $o['z0'] ) ) {
					$gap      = max( 0, max( $r['x0'], $o['x0'] ) - min( $r['x1'], $o['x1'] ) );
					$aisle_mm = min( $aisle_mm, $gap );
				}
			}
		}

		return [
			'floor_area_m2'    => $floor_m2,
			'occupied_area_m2' => $occupied_m2,
			'free_area_m2'     => $free_m2,
			'occupied_pct'     => $occupied_pct,
			'aisle_width_mm'   => $aisle_mm,
		];
	}

	/**
	 * Detect client-supplied price/amount fields up to one nested level.
	 *
	 * @param array<mixed> $payload Request payload.
	 */
	private function find_forbidden_price_key( array $payload, int $depth = 0 ): ?string {
		foreach ( $payload as $key => $value ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), self::FORBIDDEN_PRICE_KEYS, true ) ) {
				return $key;
			}
			if ( $depth < 1 && is_array( $value ) ) {
				$nested = $this->find_forbidden_price_key( $value, $depth + 1 );
				if ( null !== $nested ) {
					return $nested;
				}
			}
		}

		return null;
	}

	/**
	 * Check whether module AABB stays within cargo bay dimensions.
	 *
	 * @param array<string, array{0:int,1:int}> $aabb Module box.
	 * @param array<string, mixed>              $van  Van spec.
	 */
	private function fits_inside_van( array $aabb, array $van ): bool {
		return $aabb['x'][0] >= 0 && $aabb['x'][1] <= $van['width_mm']
			&& $aabb['y'][0] >= 0 && $aabb['y'][1] <= $van['height_mm']
			&& $aabb['z'][0] >= 0 && $aabb['z'][1] <= $van['length_mm'];
	}

	/**
	 * Compute pairwise 3D AABB overlaps between selected modules.
	 *
	 * @param array<int, string>       $module_ids Canonical module IDs.
	 * @param array<string, mixed>     $modules    Catalog modules.
	 * @param string                   $van_size   Selected van size.
	 * @return array<int, array<string, mixed>>
	 */
	private function detect_collisions( array $module_ids, array $modules, string $van_size ): array {
		$collisions = [];
		$count      = count( $module_ids );

		for ( $i = 0; $i < $count; ++$i ) {
			for ( $j = $i + 1; $j < $count; ++$j ) {
				$id_a = $module_ids[ $i ];
				$id_b = $module_ids[ $j ];
				$box_a = $modules[ $id_a ]['aabb_by_van'][ $van_size ];
				$box_b = $modules[ $id_b ]['aabb_by_van'][ $van_size ];

				$overlap_x = min( $box_a['x'][1], $box_b['x'][1] ) - max( $box_a['x'][0], $box_b['x'][0] );
				$overlap_y = min( $box_a['y'][1], $box_b['y'][1] ) - max( $box_a['y'][0], $box_b['y'][0] );
				$overlap_z = min( $box_a['z'][1], $box_b['z'][1] ) - max( $box_a['z'][0], $box_b['z'][0] );

				if ( $overlap_x > 0 && $overlap_y > 0 && $overlap_z > 0 ) {
					$collisions[] = [
						'module_a'       => $id_a,
						'module_b'       => $id_b,
						'module_a_label' => $modules[ $id_a ]['label'],
						'module_b_label' => $modules[ $id_b ]['label'],
						'overlap_x_mm'   => $overlap_x,
						'overlap_y_mm'   => $overlap_y,
						'overlap_z_mm'   => $overlap_z,
						'overlap_aabb'   => [
							'x' => [ max( $box_a['x'][0], $box_b['x'][0] ), min( $box_a['x'][1], $box_b['x'][1] ) ],
							'y' => [ max( $box_a['y'][0], $box_b['y'][0] ), min( $box_a['y'][1], $box_b['y'][1] ) ],
							'z' => [ max( $box_a['z'][0], $box_b['z'][0] ), min( $box_a['z'][1], $box_b['z'][1] ) ],
						],
					];
				}
			}
		}

		return $collisions;
	}

	/**
	 * Build uniform error response structure.
	 *
	 * @return array<string, mixed>
	 */
	private function error_result( int $http_status, string $code, string $message ): array {
		return [
			'valid'           => false,
			'http_status'     => $http_status,
			'code'            => $code,
			'message'         => $message,
			'collisions'      => [],
			'total_price'     => null,
			'total_weight_kg' => null,
			'breakdown'       => [],
		];
	}
}
