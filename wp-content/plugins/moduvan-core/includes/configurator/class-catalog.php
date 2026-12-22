<?php
/**
 * Authoritative Stage 2 catalog for the ModuVan 3D configurator (L1/L2, 3 modules, 2 finishes).
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Configurator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides van dimensions, modules, finishes, and authoritative pricing.
 */
final class Catalog {

	/**
	 * Backwards-compatible alias for Stage 1 callers.
	 *
	 * @return array<string, mixed>
	 */
	public function get_stage1_catalog(): array {
		return $this->get_catalog();
	}

	/**
	 * Return full Stage 2 catalog definition.
	 *
	 * @return array<string, mixed>
	 */
	public function get_catalog(): array {
		return [
			'stage'     => 2,
			'currency'  => 'PLN',
			'van_sizes' => [
				'L1' => [
					'id'             => 'L1',
					'label'          => 'Van L1 — np. Transporter, Trafic, Transit Custom',
					'base_label'     => 'Podłoga i szyny montażowe L1',
					'length_mm'      => 2400,
					'width_mm'       => 1700,
					'height_mm'      => 1550,
					'base_price'     => 4200,
					'base_weight_kg' => 48,
					'wheel_arches'   => [
						'length_mm'  => 780,
						'width_mm'   => 220,
						'height_mm'  => 310,
						'z_start_mm' => 1090,
					],
				],
				'L2' => [
					'id'             => 'L2',
					'label'          => 'Van L2H2 — np. Ducato, Boxer, Crafter, Sprinter',
					'base_label'     => 'Podłoga i szyny montażowe L2',
					'length_mm'      => 3100,
					'width_mm'       => 1750,
					'height_mm'      => 1750,
					'base_price'     => 5400,
					'base_weight_kg' => 62,
					'wheel_arches'   => [
						'length_mm'  => 820,
						'width_mm'   => 230,
						'height_mm'  => 320,
						'z_start_mm' => 1580,
					],
				],
			],
			'groups'    => [
				'bed'     => [
					'id'    => 'bed',
					'label' => 'Łóżko',
				],
				'kitchen' => [
					'id'    => 'kitchen',
					'label' => 'Szafka kuchenna',
				],
				'worktop' => [
					'id'    => 'worktop',
					'label' => 'Blat roboczy',
				],
			],
			'modules'   => [
				'bed_longitudinal' => [
					'id'            => 'bed_longitudinal',
					'group'         => 'bed',
					'label'         => 'Łóżko wzdłużne (lewa ściana)',
					'short_label'   => 'Łóżko wzdłużne',
					'price'         => 3400,
					'weight_kg'     => 42,
					'dimensions_mm' => [
						'length' => 1850,
						'width'  => 1050,
						'height' => 440,
					],
					'aabb_by_van'   => [
						'L1' => [
							'x' => [ 0, 1050 ],
							'y' => [ 0, 440 ],
							'z' => [ 550, 2400 ],
						],
						'L2' => [
							'x' => [ 0, 1050 ],
							'y' => [ 0, 440 ],
							'z' => [ 1250, 3100 ],
						],
					],
				],
				'bed_transverse'   => [
					'id'            => 'bed_transverse',
					'group'         => 'bed',
					'label'         => 'Łóżko poprzeczne (tył zabudowy)',
					'short_label'   => 'Łóżko poprzeczne',
					'price'         => 3600,
					'weight_kg'     => 45,
					'dimensions_mm' => [
						'length' => 1350,
						'width'  => 1700,
						'height' => 440,
					],
					'aabb_by_van'   => [
						'L1' => [
							'x' => [ 0, 1700 ],
							'y' => [ 0, 440 ],
							'z' => [ 1050, 2400 ],
						],
						'L2' => [
							'x' => [ 0, 1750 ],
							'y' => [ 0, 440 ],
							'z' => [ 1750, 3100 ],
						],
					],
				],
				'kitchen_compact'  => [
					'id'            => 'kitchen_compact',
					'group'         => 'kitchen',
					'label'         => 'Szafka kuchenna kompaktowa (prawa ściana)',
					'short_label'   => 'Szafka kuchenna kompaktowa',
					'price'         => 2200,
					'weight_kg'     => 28,
					'dimensions_mm' => [
						'length' => 850,
						'width'  => 450,
						'height' => 820,
					],
					'aabb_by_van'   => [
						'L1' => [
							'x' => [ 1250, 1700 ],
							'y' => [ 0, 820 ],
							'z' => [ 80, 930 ],
						],
						'L2' => [
							'x' => [ 1300, 1750 ],
							'y' => [ 0, 820 ],
							'z' => [ 80, 930 ],
						],
					],
				],
				'kitchen_full'     => [
					'id'            => 'kitchen_full',
					'group'         => 'kitchen',
					'label'         => 'Szafka kuchenna pełna (prawa ściana)',
					'short_label'   => 'Szafka kuchenna pełna',
					'price'         => 2900,
					'weight_kg'     => 36,
					'dimensions_mm' => [
						'length' => 1200,
						'width'  => 480,
						'height' => 820,
					],
					'aabb_by_van'   => [
						'L1' => [
							'x' => [ 1220, 1700 ],
							'y' => [ 0, 820 ],
							'z' => [ 80, 1280 ],
						],
						'L2' => [
							'x' => [ 1270, 1750 ],
							'y' => [ 0, 820 ],
							'z' => [ 80, 1280 ],
						],
					],
				],
				'worktop_fold'     => [
					'id'            => 'worktop_fold',
					'group'         => 'worktop',
					'label'         => 'Blat składany z szyną (lewa ściana przód)',
					'short_label'   => 'Blat składany',
					'price'         => 1150,
					'weight_kg'     => 14,
					'dimensions_mm' => [
						'length' => 720,
						'width'  => 460,
						'height' => 760,
					],
					'aabb_by_van'   => [
						'L1' => [
							'x' => [ 0, 460 ],
							'y' => [ 0, 760 ],
							'z' => [ 80, 800 ],
						],
						'L2' => [
							'x' => [ 0, 460 ],
							'y' => [ 0, 760 ],
							'z' => [ 80, 800 ],
						],
					],
				],
			],
			'finishes'  => [
				'birch_plywood' => [
					'id'        => 'birch_plywood',
					'label'     => 'Sklejka brzozowa naturalna (15 mm, olejowosk matowy)',
					'price'     => 0,
					'color_hex' => '#D8BE96',
				],
				'hpl_graphite'  => [
					'id'        => 'hpl_graphite',
					'label'     => 'Laminat HPL grafitowy na sklejce (15 mm)',
					'price'     => 1400,
					'color_hex' => '#4A524E',
				],
			],
			'addons'    => [
				'upper_cabinet_left' => [
					'id'          => 'upper_cabinet_left',
					'label'       => 'Szafka górna podsufitowa (lewa ściana)',
					'short_label' => 'Szafka górna',
					'price'       => 1450,
					'weight_kg'   => 14,
					'meta'        => '1400 × 280 × 280 mm · montaż podsufitowy',
					'aabb_by_van' => [
						'L1' => [
							'x' => [ 0, 280 ],
							'y' => [ 1190, 1470 ],
							'z' => [ 680, 2080 ],
						],
						'L2' => [
							'x' => [ 0, 280 ],
							'y' => [ 1390, 1670 ],
							'z' => [ 1100, 2700 ],
						],
					],
				],
				'power_pack_12v'     => [
					'id'          => 'power_pack_12v',
					'label'       => 'Pakiet elektryczny 12V + LiFePO4 100Ah',
					'short_label' => 'Pakiet 12V LiFePO4',
					'price'       => 3200,
					'weight_kg'   => 18,
					'meta'        => 'Akumulator LiFePO4 100Ah + ładowarka DC-DC + gniazda 12V/USB',
					'aabb_by_van' => [
						'L1' => [
							'x' => [ 40, 380 ],
							'y' => [ 0, 250 ],
							'z' => [ 110, 410 ],
						],
						'L2' => [
							'x' => [ 40, 380 ],
							'y' => [ 0, 250 ],
							'z' => [ 110, 410 ],
						],
					],
				],
				'heater_2kw'         => [
					'id'          => 'heater_2kw',
					'label'       => 'Ogrzewanie postojowe 2 kW (diesel)',
					'short_label' => 'Ogrzewanie 2 kW',
					'price'       => 2600,
					'weight_kg'   => 9,
					'meta'        => 'Nagrzewnica 2 kW + panel termostatu + nawiew przy przegrodzie',
					'aabb_by_van' => [
						'L1' => [
							'x' => [ 620, 940 ],
							'y' => [ 0, 190 ],
							'z' => [ 40, 250 ],
						],
						'L2' => [
							'x' => [ 650, 970 ],
							'y' => [ 0, 190 ],
							'z' => [ 40, 250 ],
						],
					],
				],
			],
			'defaults'  => [
				'van_size' => 'L1',
				'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
				'finish'   => 'birch_plywood',
				'addons'   => [],
			],
		];
	}
}
