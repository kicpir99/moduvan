<?php
/**
 * Schema.org JSON-LD generator (LocalBusiness, FAQPage, Product).
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Seo;

use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Outputs structured data JSON-LD on frontend routes.
 */
final class Schema_Markup {

	public function register(): void {
		add_action( 'wp_head', [ $this, 'render_json_ld' ], 20 );
	}

	/**
	 * Shared FAQ list used both in [moduvan_home] and FAQPage JSON-LD.
	 *
	 * @return array<int, array{question:string, answer:string}>
	 */
	public static function get_default_faqs(): array {
		return [
			[
				'question' => 'Czy w cenie zawarty jest samochód, czy zabudowujecie moje auto?',
				'answer'   => 'Projektujemy i wykonujemy wyłącznie modułowe zabudowy wnętrz — nie sprzedajemy samych samochodów. Moduły dopasowujemy do furgonu klienta (L1 lub L2H2) po pomiarze albo wysyłamy gotowy zestaw DIY na palecie.',
			],
			[
				'question' => 'Ile trwa montaż gotowego zestawu zabudowy w pracowni?',
				'answer'   => 'Standardowy montaż modułów w wanie L1 lub L2 zajmuje od 2 do 3 dni roboczych po wcześniejszym pomiarze laserowym.',
			],
			[
				'question' => 'Czy moduły ze sklejki i HPL można zamontować samodzielnie?',
				'answer'   => 'Tak. Zestawy DIY wysyłamy na palecie z kompletem kotwień pod fabryczne punkty w podłodze i instrukcją krok po kroku.',
			],
			[
				'question' => 'Jak wyliczana jest cena w konfiguratorze 3D?',
				'answer'   => 'Przeglądarka przesyła wyłącznie identyfikatory wybranych opcji. Serwer sprawdza kolizje wymiarowe i oblicza cenę brutto bezpośrednio z cennika.',
			],
			[
				'question' => 'Czy prowadzicie warsztaty dla osób budujących pierwszego kampera?',
				'answer'   => 'Tak. W ramach jednodniowych warsztatów w małych grupach uczymy izolacji matą kauczukową, kotwienia modułów i bezpiecznego prowadzenia instalacji.',
			],
			[
				'question' => 'Jak przebiega płatność i realizacja zamówienia?',
				'answer'   => 'Akceptujemy przelew bankowy tradycyjny oraz płatność kartą lub gotówką przy odbiorze w pracowni w Krakowie. Akcesoria wysyłamy kurierem w 24–48 h, a zestawy modułowe dostarczamy na palecie lub montujemy na miejscu.',
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function build_local_business_schema( string $site_url ): array {
		return [
			'@context'    => 'https://schema.org',
			'@type'       => 'LocalBusiness',
			'name'        => 'ModuVan',
			'description' => 'Polska pracownia modułowych zabudów kamperów i vanów ze sklejki brzozowej i laminatu HPL.',
			'url'         => rtrim( $site_url, '/' ) . '/',
			'email'       => 'sklep@moduvan.local',
			'address'     => [
				'@type'           => 'PostalAddress',
				'addressLocality' => 'Kraków',
				'addressCountry'  => 'PL',
			],
			'priceRange'  => 'PLN',
		];
	}

	/**
	 * @param array<int, array{question:string, answer:string}> $faqs FAQ items.
	 * @return array<string, mixed>
	 */
	public static function build_faq_schema( array $faqs ): array {
		$entities = [];
		foreach ( $faqs as $item ) {
			$entities[] = [
				'@type'          => 'Question',
				'name'           => $item['question'],
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => $item['answer'],
				],
			];
		}

		return [
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => $entities,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function build_product_schema( WC_Product $product ): array {
		$schema = [
			'@context'    => 'https://schema.org',
			'@type'       => 'Product',
			'name'        => $product->get_name(),
			'description' => wp_strip_all_tags( $product->get_short_description() ?: $product->get_description() ),
			'sku'         => $product->get_sku(),
			'offers'      => [
				'@type'         => 'Offer',
				'priceCurrency' => 'PLN',
				'price'         => (string) $product->get_price(),
				'availability'  => $product->is_in_stock()
					? 'https://schema.org/InStock'
					: 'https://schema.org/OutOfStock',
				'url'           => get_permalink( $product->get_id() ),
			],
		];

		return $schema;
	}

	public function render_json_ld(): void {
		$schemas = [
			self::build_local_business_schema( home_url( '/' ) ),
		];

		if ( function_exists( 'is_front_page' ) && is_front_page() ) {
			$schemas[] = self::build_faq_schema( self::get_default_faqs() );
		}

		foreach ( $schemas as $schema ) {
			echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
		}
	}
}
