<?php
/**
 * Idempotent seed script for ModuVan Stage 0.
 *
 * Executed via: wp eval-file /scripts/seed.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$summary = [
	'pages_created'      => 0,
	'pages_updated'      => 0,
	'categories_created' => 0,
	'products_created'   => 0,
	'products_updated'   => 0,
	'menu_items_created' => 0,
	'menu_items_updated' => 0,
];

/**
 * Find a post by slug across active statuses without creating duplicates.
 */
$find_post_by_slug = static function ( string $slug, string $post_type = 'page' ): ?WP_Post {
	$posts = get_posts(
		[
			'name'        => $slug,
			'post_type'   => $post_type,
			'post_status' => [ 'publish', 'draft', 'private', 'pending' ],
			'numberposts' => 1,
		]
	);

	return ! empty( $posts ) && $posts[0] instanceof WP_Post ? $posts[0] : null;
};

/**
 * Create or update a page idempotently by slug.
 */
$upsert_page = static function ( string $slug, string $title, string $content ) use ( $find_post_by_slug, &$summary ): int {
	$existing = $find_post_by_slug( $slug, 'page' );

	$postarr = [
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => $slug,
		'post_title'   => $title,
		'post_content' => $content,
	];

	if ( $existing ) {
		$postarr['ID'] = $existing->ID;
		$result        = wp_update_post( $postarr, true );
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( 'Failed updating page ' . $slug . ': ' . $result->get_error_message() );
		}
		++$summary['pages_updated'];
		return (int) $result;
	}

	$result = wp_insert_post( $postarr, true );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( 'Failed inserting page ' . $slug . ': ' . $result->get_error_message() );
	}
	++$summary['pages_created'];
	return (int) $result;
};

// 1. Remove default WordPress sample post and page if present.
foreach ( [ 'hello-world', 'witaj-swiecie' ] as $sample_post_slug ) {
	$post = $find_post_by_slug( $sample_post_slug, 'post' );
	if ( $post ) {
		wp_delete_post( $post->ID, true );
	}
}

foreach ( [ 'sample-page', 'przykladowa-strona' ] as $sample_page_slug ) {
	$page = $find_post_by_slug( $sample_page_slug, 'page' );
	if ( $page ) {
		wp_delete_post( $page->ID, true );
	}
}

// 2. Configure WooCommerce base settings (idempotent).
$wc_options = [
	'woocommerce_currency'                           => 'PLN',
	'woocommerce_currency_pos'                       => 'right_space',
	'woocommerce_price_thousand_sep'                 => ' ',
	'woocommerce_price_decimal_sep'                  => ',',
	'woocommerce_price_num_decimals'                 => '2',
	'woocommerce_default_country'                    => 'PL',
	'woocommerce_enable_guest_checkout'              => 'yes',
	'woocommerce_enable_signup_and_login_from_checkout' => 'no',
	'woocommerce_coming_soon'                        => 'no',
	'woocommerce_store_pages_only'                   => 'no',
	'woocommerce_task_list_hidden'                   => 'yes',
	'woocommerce_onboarding_profile'                 => [
		'completed' => true,
		'skipped'   => true,
	],
];

foreach ( $wc_options as $option_key => $option_value ) {
	update_option( $option_key, $option_value );
}

// 3. Create or update required Polish pages.
$home_content = <<<'HTML'
<!-- wp:heading {"level":1} -->
<h1 class="wp-block-heading">ModuVan — modułowe zabudowy kamperów</h1>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Polska pracownia modułowych zabudów do vanów. Wybierz gotowe moduły DIY, skonfiguruj układ zabudowy 3D lub zapisz się na warsztaty budowy kampera.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons">
<!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/konfigurator/">Konfigurator 3D</a></div>
<!-- /wp:button -->

<!-- wp:button {"className":"is-style-outline"} -->
<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="/sklep/">Sklep</a></div>
<!-- /wp:button -->

<!-- wp:button {"className":"is-style-outline"} -->
<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="/warsztaty/">Warsztaty i montaż</a></div>
<!-- /wp:button -->
</div>
<!-- /wp:buttons -->
HTML;

$pages_spec = [
	'strona-glowna' => [
		'title'   => 'Strona główna',
		'content' => '[moduvan_home]',
	],
	'konfigurator'  => [
		'title'   => 'Konfigurator 3D',
		'content' => '[moduvan_configurator]',
	],
	'sklep'         => [
		'title'   => 'Sklep',
		'content' => '',
	],
	'koszyk'        => [
		'title'   => 'Koszyk',
		'content' => '[woocommerce_cart]',
	],
	'zamowienie'    => [
		'title'   => 'Zamówienie',
		'content' => '[woocommerce_checkout]',
	],
	'moje-konto'    => [
		'title'   => 'Moje konto',
		'content' => '[woocommerce_my_account]',
	],
	'warsztaty'     => [
		'title'   => 'Warsztaty i montaż',
		'content' => '[moduvan_workshops]',
	],
	'rezerwacja'    => [
		'title'   => 'Rezerwacja pomiaru',
		'content' => '[moduvan_measurement_booking]',
	],
	'realizacje'    => [
		'title'   => 'Realizacje',
		'content' => '[moduvan_realizacje_map]',
	],
	'wycena-b2b'    => [
		'title'   => 'Wycena B2B',
		'content' => '[moduvan_b2b_quote]',
	],
	'kontakt'              => [
		'title'   => 'Kontakt',
		'content' => '[moduvan_contact]',
	],
	'polityka-prywatnosci' => [
		'title'   => 'Polityka prywatności',
		'content' => <<<'HTML'
<!-- wp:paragraph -->
<p>Niniejsza polityka prywatności opisuje zasady przetwarzania danych osobowych oraz wykorzystywania plików cookies w serwisie <strong>ModuVan</strong> — pracowni modułowych zabudów kamperów w Krakowie.</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":2} -->
<h2 class="wp-block-heading">1. Cele i zakres przetwarzania danych</h2>
<!-- /wp:heading -->

<!-- wp:list -->
<ul class="wp-block-list">
<li><strong>Formularz kontaktowy i wyceny B2B:</strong> imię i nazwisko, dane firmy (w tym NIP), adres e-mail, numer telefonu oraz opis zabudowy lub załączona specyfikacja służą wyłącznie przygotowaniu odpowiedzi i oferty.</li>
<li><strong>Rezerwacje pomiaru laserowego i warsztatów:</strong> dane kontaktowe oraz informacje o pojeździe wykorzystywane są do potwierdzenia terminu i organizacji wizyty w pracowni.</li>
<li><strong>Zamówienia w sklepie:</strong> dane adresowe, rozliczeniowe i wybrane parametry zabudowy służą realizacji zamówienia oraz obsłudze płatności i dostawy.</li>
</ul>
<!-- /wp:list -->

<!-- wp:heading {"level":2} -->
<h2 class="wp-block-heading">2. Pliki cookies i załączniki</h2>
<!-- /wp:heading -->

<!-- wp:list -->
<ul class="wp-block-list">
<li>Załączniki techniczne przesyłane w zapytaniach B2B trafiają do prywatnego katalogu bez dostępu publicznego i są cyklicznie usuwane po obsłudze zapytania.</li>
<li>Serwis wykorzystuje niezbędne pliki cookies sesyjne do obsługi koszyka oraz opcjonalne pliki analityczne po wyrażeniu zgody w ustawieniach cookies w stopce strony.</li>
</ul>
<!-- /wp:list -->
HTML,
	],
];

$page_ids = [];
foreach ( $pages_spec as $slug => $spec ) {
	$page_ids[ $slug ] = $upsert_page( $slug, $spec['title'], $spec['content'] );
}

// Assign front page & WooCommerce core pages.
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $page_ids['strona-glowna'] );
update_option( 'woocommerce_shop_page_id', $page_ids['sklep'] );
update_option( 'woocommerce_cart_page_id', $page_ids['koszyk'] );
update_option( 'woocommerce_checkout_page_id', $page_ids['zamowienie'] );
update_option( 'woocommerce_myaccount_page_id', $page_ids['moje-konto'] );
update_option( 'wp_page_for_privacy_policy', $page_ids['polityka-prywatnosci'] );
update_option( 'woocommerce_checkout_privacy_policy_text', 'Twoje dane osobowe zostaną wykorzystane do realizacji zamówienia oraz innych celów opisanych w naszej [privacy_policy].' );

// Remove default English WooCommerce pages if they were auto-created with different IDs.
$protected_ids = array_values( $page_ids );
foreach ( [ 'shop', 'cart', 'checkout', 'my-account', 'refund_returns' ] as $default_wc_slug ) {
	$wc_default_page = $find_post_by_slug( $default_wc_slug, 'page' );
	if ( $wc_default_page && ! in_array( $wc_default_page->ID, $protected_ids, true ) ) {
		wp_delete_post( $wc_default_page->ID, true );
	}
}

// 4. Build primary navigation menu idempotently.
$menu_name   = 'ModuVan Menu Główne';
$menu_object = wp_get_nav_menu_object( $menu_name );
if ( ! $menu_object ) {
	$menu_id = wp_create_nav_menu( $menu_name );
	if ( is_wp_error( $menu_id ) ) {
		throw new RuntimeException( 'Failed creating menu: ' . $menu_id->get_error_message() );
	}
} else {
	$menu_id = (int) $menu_object->term_id;
}

$desired_menu_items = [
	'konfigurator' => 'Konfigurator 3D',
	'sklep'        => 'Sklep',
	'warsztaty'    => 'Warsztaty',
	'realizacje'   => 'Realizacje',
	'wycena-b2b'   => 'Wycena B2B',
	'kontakt'      => 'Kontakt',
	'koszyk'       => 'Koszyk',
];

$existing_items = wp_get_nav_menu_items( $menu_id, [ 'post_status' => 'any' ] );
$existing_by_key = [];
if ( is_array( $existing_items ) ) {
	foreach ( $existing_items as $item ) {
		$seed_key = (string) get_post_meta( $item->ID, '_moduvan_seed_key', true );
		if ( '' !== $seed_key && ! isset( $existing_by_key[ $seed_key ] ) ) {
			$existing_by_key[ $seed_key ] = $item;
		} else {
			// Remove duplicate or unkeyed items so menu remains exact.
			wp_delete_post( $item->ID, true );
		}
	}
}

// Remove stale keys no longer in desired list.
foreach ( $existing_by_key as $seed_key => $item ) {
	if ( ! array_key_exists( $seed_key, $desired_menu_items ) ) {
		wp_delete_post( $item->ID, true );
		unset( $existing_by_key[ $seed_key ] );
	}
}

$position = 1;
foreach ( $desired_menu_items as $slug => $label ) {
	$target_page_id = $page_ids[ $slug ];
	$db_id          = isset( $existing_by_key[ $slug ] ) ? (int) $existing_by_key[ $slug ]->ID : 0;

	$item_id = wp_update_nav_menu_item(
		$menu_id,
		$db_id,
		[
			'menu-item-title'     => $label,
			'menu-item-object'    => 'page',
			'menu-item-object-id' => $target_page_id,
			'menu-item-type'      => 'post_type',
			'menu-item-status'    => 'publish',
			'menu-item-position'  => $position,
		]
	);

	if ( is_wp_error( $item_id ) ) {
		throw new RuntimeException( 'Failed updating menu item ' . $slug . ': ' . $item_id->get_error_message() );
	}

	update_post_meta( (int) $item_id, '_moduvan_seed_key', $slug );
	if ( 0 === $db_id ) {
		++$summary['menu_items_created'];
	} else {
		++$summary['menu_items_updated'];
	}
	++$position;
}

$locations            = get_theme_mod( 'nav_menu_locations', [] );
$locations            = is_array( $locations ) ? $locations : [];
$locations['primary'] = $menu_id;
set_theme_mod( 'nav_menu_locations', $locations );

// 5. Create product categories idempotently by slug.
$categories_spec = [
	'zabudowy-modulowe' => [
		'name'        => 'Zabudowy modułowe',
		'description' => 'Konfigurowalne zestawy zabudowy kamperów i vanów.',
	],
	'akcesoria'         => [
		'name'        => 'Akcesoria',
		'description' => 'Akcesoria montażowe i wykończeniowe ModuVan.',
	],
	'warsztaty'         => [
		'name'        => 'Warsztaty',
		'description' => 'Warsztaty budowy kampera i vouchery szkoleniowe.',
	],
];

$category_ids = [];
foreach ( $categories_spec as $cat_slug => $cat_data ) {
	$existing_term = get_term_by( 'slug', $cat_slug, 'product_cat' );
	if ( $existing_term instanceof WP_Term ) {
		$category_ids[ $cat_slug ] = (int) $existing_term->term_id;
	} else {
		$inserted = wp_insert_term(
			$cat_data['name'],
			'product_cat',
			[
				'slug'        => $cat_slug,
				'description' => $cat_data['description'],
			]
		);
		if ( is_wp_error( $inserted ) ) {
			throw new RuntimeException( 'Failed creating category ' . $cat_slug . ': ' . $inserted->get_error_message() );
		}
		$category_ids[ $cat_slug ] = (int) $inserted['term_id'];
		++$summary['categories_created'];
	}
}

// 5b. Create shipping classes idempotently by slug.
$shipping_classes_spec = [
	'paleta' => [
		'name'        => 'Gabaryt / Paleta',
		'description' => 'Zabudowy modułowe wymagające transportu paletowego lub odbioru osobistego.',
	],
	'paczka' => [
		'name'        => 'Kurier / Mała paczka',
		'description' => 'Małe akcesoria i maty wysyłane przesyłką kurierską.',
	],
];

$shipping_class_ids = [];
foreach ( $shipping_classes_spec as $sc_slug => $sc_data ) {
	$existing_sc = get_term_by( 'slug', $sc_slug, 'product_shipping_class' );
	if ( $existing_sc instanceof WP_Term ) {
		wp_update_term(
			(int) $existing_sc->term_id,
			'product_shipping_class',
			[
				'name'        => $sc_data['name'],
				'description' => $sc_data['description'],
			]
		);
		$shipping_class_ids[ $sc_slug ] = (int) $existing_sc->term_id;
	} else {
		$inserted_sc = wp_insert_term(
			$sc_data['name'],
			'product_shipping_class',
			[
				'slug'        => $sc_slug,
				'description' => $sc_data['description'],
			]
		);
		if ( is_wp_error( $inserted_sc ) ) {
			throw new RuntimeException( 'Failed creating shipping class ' . $sc_slug . ': ' . $inserted_sc->get_error_message() );
		}
		$shipping_class_ids[ $sc_slug ] = (int) $inserted_sc['term_id'];
	}
}

// 6. Create or update Stage 2 simple products idempotently by SKU.
if ( ! class_exists( 'WC_Product_Simple' ) ) {
	throw new RuntimeException( 'WooCommerce is not loaded; WC_Product_Simple is unavailable.' );
}

// Enable WooCommerce reviews and ratings cleanly for demo visitors & showcase.
update_option( 'woocommerce_enable_reviews', 'yes' );
update_option( 'woocommerce_enable_review_rating', 'yes' );
update_option( 'woocommerce_review_rating_required', 'yes' );
update_option( 'woocommerce_review_rating_verification_required', 'no' );
update_option( 'woocommerce_review_rating_verification_label', 'yes' );

/**
 * Build non-variation visible product attributes from label => value pairs.
 *
 * @param array<string, string|array<int, string>> $attr_map
 * @return array<int, WC_Product_Attribute>
 */
$build_static_attributes = static function ( array $attr_map, int $start_pos = 0 ): array {
	$list = [];
	$pos  = $start_pos;
	foreach ( $attr_map as $label => $vals ) {
		$attr = new WC_Product_Attribute();
		$attr->set_name( (string) $label );
		$attr->set_options( is_array( $vals ) ? array_values( $vals ) : [ (string) $vals ] );
		$attr->set_position( $pos );
		$attr->set_visible( true );
		$attr->set_variation( false );
		$list[] = $attr;
		++$pos;
	}
	return $list;
};

$products_spec = [
	[
		'sku'               => 'MV-CONFIG-SET',
		'slug'              => 'zestaw-zabudowy-moduvan',
		'name'              => 'Zestaw zabudowy ModuVan (Konfigurator 3D)',
		'price'             => '4200',
		'manage_stock'      => false,
		'stock_quantity'    => null,
		'virtual'           => false,
		'shipping_class'    => 'paleta',
		'category_slug'     => 'zabudowy-modulowe',
		'menu_order'        => 1,
		'weight'            => '98',
		'dimensions'        => [ 'length' => '195', 'width' => '120', 'height' => '82' ],
		'attributes'        => [
			'Rozmiar bazy' => [ 'L1 (240 × 150 cm)', 'L2H2 (310 × 175 cm)' ],
			'Wykończenie'  => [ 'Sklejka brzozowa 15 mm (olejowosk)', 'Laminat HPL antracyt / dąb' ],
			'Mocowanie'    => 'Kotwy M8 + szyny podłogowe Airline',
			'Realizacja'   => 'Wysyłka na palecie lub odbiór osobisty w Krakowie (montaż w pracowni wyceniany osobno)',
		],
		'short_description' => 'Konfigurowalna zabudowa do furgonów L1 i L2H2. Cena bazowa 4 200 zł obejmuje podstawowy stelaż łóżka L1 ze sklejki; moduły, wykończenie i instalacje dobierasz w konfiguratorze 3D.',
		'description'       => '<p>Modułowy system zabudowy kampera ModuVan frezowany na maszynach CNC ze sklejki brzozowej klasy 1/1 lub odpornego laminatu HPL. Cena bazowa 4 200 zł dotyczy podstawowego zestawu bazowego L1 (stelaż łóżka ze sklejki wraz z osprzętem montażowym).</p><h4>Najważniejsze cechy</h4><ul><li><strong>Weryfikacja kolizji w czasie rzeczywistym:</strong> konfigurator 3D sprawdza prześwity nadkoli, długość łóżka oraz strefę otwierania kuchni przed dodaniem do koszyka.</li><li><strong>Gotowe kotwienie bez wiercenia w podłużnicach:</strong> wykorzystuje fabryczne punkty M8 oraz systemowe szyny podłogowe Airline.</li><li><strong>Modułowa rozbudowa:</strong> zacznij od samego łóżka i kuchni, a blat roboczy, szafkę górną czy instalację 12V dołóż teraz lub później.</li><li><strong>Wycena PDF i konsultacja B2B:</strong> bezpośrednio z konfiguratora pobierzesz zestawienie wymiarów, masy i ceny w PDF.</li></ul><p><em>Uwaga:</em> przedmiotem oferty jest zabudowa meblowa wraz z osprzętem montażowym (bez pojazdu bazowego). Odbiór osobisty w pracowni w Krakowie jest bezpłatny; montaż zabudowy przez nasz zespół wyceniamy osobno.</p>',
		'meta'              => [],
	],
	[
		'sku'               => 'MV-MOD-KITCHEN-COMP',
		'slug'              => 'szafka-kuchenna-kompaktowa-diy',
		'name'              => 'Szafka kuchenna kompaktowa DIY (sklejka 15 mm)',
		'price'             => '2200',
		'manage_stock'      => true,
		'stock_quantity'    => 8,
		'virtual'           => false,
		'shipping_class'    => 'paleta',
		'category_slug'     => 'zabudowy-modulowe',
		'menu_order'        => 2,
		'weight'            => '34',
		'dimensions'        => [ 'length' => '85', 'width' => '45', 'height' => '82' ],
		'attributes'        => [
			'Materiał'        => 'Sklejka brzozowa 15 mm CNC (olejowosk)',
			'Wyposażenie'     => 'Zlew ze stali nierdzewnej, bateria 12V, 2 szuflady z blokadą',
			'Kompatybilność'  => 'Furgony L1 oraz L2H2 (lewa lub prawa strona przy przesuwnych drzwiach)',
		],
		'short_description' => 'Gotowy moduł kuchenny 850 × 450 × 820 mm ze sklejki brzozowej CNC, ze zlewem ze stali szczotkowanej i dwiema szufladami.',
		'description'       => '<p>Kompaktowa szafka kuchenna zaprojektowana tak, aby zmieścić się przy wejściu przez boczne drzwi przesuwne w furgonach L1 i L2H2 bez ograniczania przejścia w głąb kabiny.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Wpuszczany zlew ze stali nierdzewnej:</strong> w zestawie wylewka z mikroprzełącznikiem 12V oraz syfon przygotowany pod standardowy zbiornik 20L.</li><li><strong>Szuflady z blokadą jazdy:</strong> dwie pojemne szuflady na prowadnicach kulkowych o pełnym wysuwie z zatrzaskiem zapobiegającym otwarciu na zakrętach.</li><li><strong>Olejowoskowany blat roboczy:</strong> zabezpieczony przed wodą i plamami spożywczymi naturalnym twardym olejem woskowym.</li></ul><p>Moduł wysyłamy w formie gotowej do wstawienia lub jako płaską paczkę DIY ze wszystkimi okuciami w komplecie.</p>',
		'meta'              => [],
	],
	[
		'sku'                 => 'MV-SYNC-TABLE-01',
		'slug'                => 'stolik-skladany-na-szyne-moduvan',
		'name'                => 'Stolik składany na szynę ModuVan',
		'price'               => '890',
		'sale_price'          => '790',
		'omnibus_prior_price' => 890.0,
		'manage_stock'        => true,
		'stock_quantity'      => 12,
		'virtual'             => false,
		'shipping_class'      => 'paczka',
		'category_slug'       => 'zabudowy-modulowe',
		'menu_order'          => 3,
		'weight'              => '6.5',
		'dimensions'          => [ 'length' => '72', 'width' => '46', 'height' => '4' ],
		'attributes'          => [
			'Materiał'    => 'Olejowoskowana sklejka brzozowa 15 mm',
			'Mocowanie'   => 'Czarna szyna aluminiowa wypinana + noga składana z blokadą',
			'W komplecie' => 'Blat 720 × 460 mm, szyna ścienna z zaczepami, noga teleskopowa, wkręty mocujące',
		],
		'short_description'   => 'Składany stolik roboczo-jadalniany ze sklejki brzozowej 15 mm z aluminiowym zaczepem na szynę ścienną.',
		'description'         => '<p>Lekki blat jadalniano-roboczy 720 × 460 mm, który w kilka sekund wpinasz w listwę ścienną lub bok modułu kuchennego. Po złożeniu nogi podporowej ma zaledwie 4 cm grubości i mieści się w bocznym schowku.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Płynna regulacja pozycji:</strong> aluminiowy profil pozwala przesuwać blat wzdłuż szyny lub całkowicie go wypiąć na zewnątrz auta.</li><li><strong>Składana noga teleskopowa:</strong> anodowane aluminium z pokrętłem poziomującym do nierównego podłoża.</li><li><strong>Zaokrąglone krawędzie CNC:</strong> wykończone twardym olejowoskiem odpornym na wilgoć i kubki z kawą.</li></ul>',
		'meta'                => [],
	],
	[
		'sku'                 => 'MV-POWER-12V',
		'slug'                => 'skrzynka-zasilania-12v-lifepo4',
		'name'                => 'Skrzynka zasilania 12V LiFePO4 100Ah Plug & Play',
		'price'               => '3200',
		'sale_price'          => '2890',
		'omnibus_prior_price' => 3200.0,
		'manage_stock'        => true,
		'stock_quantity'      => 6,
		'virtual'             => false,
		'shipping_class'      => 'paczka',
		'category_slug'       => 'akcesoria',
		'menu_order'          => 6,
		'weight'              => '14.5',
		'dimensions'          => [ 'length' => '42', 'width' => '26', 'height' => '28' ],
		'attributes'          => [
			'Akumulator'   => 'LiFePO4 12,8V 100Ah (1280 Wh) z wbudowanym BMS',
			'Panel złączy' => 'Frontowy panel z wyłącznikiem głównym, 2× gniazdo 12V, 2× USB-C PD 65W, Anderson 50A i wskaźnik LED',
			'Obudowa'      => 'Aluminium malowane proszkowo + pokrywa ze sklejki brzozowej (420 × 260 × 280 mm)',
		],
		'short_description'   => 'Gotowy moduł energetyczny 12V z akumulatorem LiFePO4 100Ah, gniazdami USB-C PD, 12V oraz szybkozłączem Anderson.',
		'description'         => '<p>Samowystarczalna skrzynka zasilania 12V typu Plug &amp; Play stworzona dla osób, które nie chcą prowadzić skomplikowanej wiązki elektrycznej przez całą karoserię. Wystarczy podpiąć przewód główny szybkozłączem Anderson i gotowe.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Ogniwo LiFePO4 100Ah (1280 Wh):</strong> ponad 3000 cykli pracy i wbudowany układ BMS chroniący przed głębokim rozładowaniem oraz zwarciem.</li><li><strong>Komplet wyjść na froncie:</strong> 2× USB-C PD do laptopów, 2× gniazda 12V pod lodówkę kompresorową oraz czytelny wskaźnik naładowania LED.</li><li><strong>Gotowość pod solar / ładowarkę DC-DC:</strong> osobne gniazdo Anderson 50A do szybkiego podpięcia panelu dachowego lub ładowania z alternatora.</li></ul>',
		'meta'                => [],
	],
	[
		'sku'               => 'MV-INSUL-MAT',
		'slug'              => 'mata-izolacyjna-kauczukowa',
		'name'              => 'Mata izolacyjna kauczukowa 19 mm (paczka 2,5 m²)',
		'price'             => '195',
		'manage_stock'      => true,
		'stock_quantity'    => 40,
		'virtual'           => false,
		'shipping_class'    => 'paczka',
		'category_slug'     => 'akcesoria',
		'menu_order'        => 7,
		'weight'            => '5.8',
		'dimensions'        => [ 'length' => '100', 'width' => '50', 'height' => '38' ],
		'attributes'        => [
			'Powierzchnia paczki' => '2,5 m² (grubość 19 mm)',
			'Materiał'            => 'Kauczuk zamkniętokomórkowy samoprzylepny',
			'Zastosowanie'        => 'Ściany, dach, drzwi oraz nadkola furgonów',
		],
		'short_description' => 'Samoprzylepna mata termiczno-akustyczna 19 mm. Sprzedawana w pełnych paczkach po 2,5 m² — z kalkulatorem metrażu.',
		'description'       => '<p>Elastyczna izolacja kauczukowa o zamkniętej strukturze komórkowej, przeznaczona do wygłuszenia oraz izolacji termicznej blaszanych ścian, sufitu i nadkoli furgonu. Struktura zamknięta nie chłonie wilgoci i zapobiega skraplaniu pary na karoserii.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Mocna warstwa samoprzylepna:</strong> zbrojona siatka klejowa trzyma pewnie zarówno na płaskiej blasze, jak i w przetłoczeniach dachu.</li><li><strong>Wygodny kalkulator paczek:</strong> wpisz potrzebną powierzchnię w m², a sklep sam przeliczy liczbę pełnych kartonów po 2,5 m².</li><li><strong>Bezpieczna w zamkniętych wnętrzach:</strong> bezpyłowa, pozbawiona włókien szklanych i uciążliwego zapachu.</li></ul>',
		'meta'              => [
			'_moduvan_pack_area_m2' => '2.5',
		],
	],
	[
		'sku'               => 'MV-ACC-HOOKS',
		'slug'              => 'uchwyty-mocujace-moduvan',
		'name'              => 'Uchwyty mocujące ModuVan (komplet 4 szt.)',
		'price'             => '149',
		'manage_stock'      => true,
		'stock_quantity'    => 25,
		'virtual'           => false,
		'shipping_class'    => 'paczka',
		'category_slug'     => 'akcesoria',
		'menu_order'        => 8,
		'weight'            => '1.4',
		'dimensions'        => [ 'length' => '18', 'width' => '12', 'height' => '6' ],
		'attributes'        => [
			'Zawartość zestawu' => '4× kątownik stalowy 4 mm, 4× śruba nierdzewna M8, 4× podkładka, 4× nakrętka młoteczkowa',
			'Wykończenie'       => 'Stal malowana proszkowo (antracyt)',
		],
		'short_description' => 'Zestaw 4 stalowych uchwytów do szybkiego kotwienia modułów w przestrzeni ładunkowej.',
		'description'       => '<p>Komplet czterech masywnych kątowników montażowych ze stali konstrukcyjnej o grubości 4 mm, przygotowanych pod fabryczne punkty kotwienia M8 lub gniazda nakrętek pływających w szynach Airline.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Szybki demontaż zabudowy:</strong> odkręcenie czterech śrub pozwala wyjąć cały moduł bez użycia elektronarzędzi.</li><li><strong>Ochrona antykorozyjna:</strong> trwała powłoka proszkowa w kolorze antracytowym dopasowana do okuć ModuVan.</li></ul>',
		'meta'              => [],
	],
	[
		'sku'               => 'MV-SYNC-RAIL-02',
		'slug'              => 'szyna-montazowa-aluminiowa-airline-2000-mm',
		'name'              => 'Szyna montażowa aluminiowa Airline 2000 mm',
		'price'             => '185',
		'manage_stock'      => true,
		'stock_quantity'    => 18,
		'virtual'           => false,
		'shipping_class'    => 'paczka',
		'category_slug'     => 'akcesoria',
		'menu_order'        => 9,
		'weight'            => '2.6',
		'dimensions'        => [ 'length' => '200', 'width' => '4', 'height' => '2' ],
		'attributes'        => [
			'Profil'      => 'Aluminium anodowane L-track (2000 × 40 × 12 mm)',
			'W komplecie' => 'Szyna 2000 mm + 2× szybkozłączka z uchem (wkręty stożkowe M5 dobierane osobno do podłoża)',
		],
		'short_description' => 'Anodowana szyna L-track o długości 2000 mm do kotwienia modułów, bagażu i akcesoriów wyprawowych.',
		'description'       => '<p>Systemowa listwa Airline (L-track) w profilu półokrągłym, którą łatwo zamontujesz zarówno w podłodze ze sklejki 15 mm, jak i na profilach bocznych nadwozia. Umożliwia zmianę rozstawu mebli oraz pewne spinanie rowerów i skrzyń transportowych.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Podwójne szybkozłączki w cenie:</strong> wpinasz pas lub oczko w dowolnym otworze co 25 mm.</li><li><strong>Otwory pod śruby stożkowe:</strong> gotowe nawiercenia ułatwiają równy montaż bez wystawania łbów.</li></ul>',
		'meta'              => [],
	],
	[
		'sku'               => 'MV-SYNC-WATER-03',
		'slug'              => 'kanister-wody-czystej-20l-z-kranikiem-i-pasem',
		'name'              => 'Kanister wody czystej 20L z kranikiem i pasem',
		'price'             => '165',
		'manage_stock'      => true,
		'stock_quantity'    => 14,
		'virtual'           => false,
		'shipping_class'    => 'paczka',
		'category_slug'     => 'akcesoria',
		'menu_order'        => 10,
		'weight'            => '1.3',
		'dimensions'        => [ 'length' => '38', 'width' => '20', 'height' => '34' ],
		'attributes'        => [
			'Pojemność'         => '20 l (HDPE dopuszczony do kontaktu z wodą pitną, bez BPA)',
			'Wymiary zbiornika' => '380 × 200 × 340 mm (mieści się w szafce kompaktowej ModuVan)',
			'Wyposażenie'       => 'Kranik spustowy + pas mocujący z klamrą',
		],
		'short_description' => 'Spożywczy zbiornik HDPE 20L mieszczący się w szafce kompaktowej ModuVan, z kranikiem spustowym i pasem mocującym.',
		'description'       => '<p>Wąski, wysoki kanister 20-litrowy dopasowany wymiarowo do dolnej komory szafki kuchennej ModuVan. Przezroczyste tworzywo pozwala jednym rzutem oka ocenić zapas wody.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Bezpieczne tworzywo HDPE:</strong> bez BPA, neutralne zapachowo nawet w wyższych temperaturach latem.</li><li><strong>Pas unieruchamiający w zestawie:</strong> taśma z aluminiową klamrą zapobiega przesuwaniu pełnego zbiornika podczas jazdy.</li></ul>',
		'meta'              => [],
	],
	[
		'sku'               => 'MV-SYNC-LED-04',
		'slug'              => 'listwa-led-12v-ciepla-biel-600-mm-z-wylacznikiem',
		'name'              => 'Listwa LED 12V ciepła biel 600 mm z wyłącznikiem',
		'price'             => '129',
		'manage_stock'      => true,
		'stock_quantity'    => 22,
		'virtual'           => false,
		'shipping_class'    => 'paczka',
		'category_slug'     => 'akcesoria',
		'menu_order'        => 11,
		'weight'            => '0.45',
		'dimensions'        => [ 'length' => '60', 'width' => '3', 'height' => '2' ],
		'attributes'        => [
			'Barwa i moc'            => '3000K ciepła biel · 7W / 12V DC',
			'Wyprowadzenie przewodu' => 'Przewód zasilający 1,5 m (2×0,75 mm²) z tyłu profilu, zakończony wtykiem 12V',
			'Obudowa'                => 'Czarny profil aluminiowy + mleczny klosz + włącznik dotykowy + 2 uchwyty montażowe',
		],
		'short_description' => 'Aluminiowa listwa 12V w czarnym anodowanym profilu z rozpraszaczem mlecznym, światło 3000K i wbudowany włącznik.',
		'description'       => '<p>Podszafkowe oświetlenie LED 12V o długości 600 mm zaprojektowane do montażu pod szafką górną oraz nad blatem kuchennym. Ciepła barwa 3000K daje przytulne światło bez oślepiania wieczorem.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Zintegrowany włącznik:</strong> sterujesz światłem bezpośrednio na profilu bez dokładania osobnych przełączników na ścianie.</li><li><strong>Niski pobór prądu (0,58 A):</strong> zaledwie 7 W przy pracy bezpośrednio z instalacji 12V lub skrzynki ModuVan Power Box.</li></ul>',
		'meta'              => [],
	],
	[
		'sku'               => 'MV-VOUCHER-WORKSHOP',
		'slug'              => 'voucher-warsztat-budowy-kampera',
		'name'              => 'Voucher na warsztat budowy kampera ModuVan',
		'price'             => '690',
		'manage_stock'      => false,
		'stock_quantity'    => null,
		'virtual'           => true,
		'shipping_class'    => '',
		'category_slug'     => 'warsztaty',
		'menu_order'        => 12,
		'weight'            => '',
		'dimensions'        => [],
		'attributes'        => [],
		'short_description' => 'Elektroniczny voucher z unikalnym kodem na 1-dniowe warsztaty praktyczne w pracowni ModuVan.',
		'description'       => '<p>Produkt wirtualny bez kosztów wysyłki — świetny pomysł na prezent lub rezerwację miejsca z wyprzedzeniem. Po opłaceniu zamówienia system automatycznie generuje unikalny kod vouchera (<code>MV-VCH-...</code>) i przesyła go w potwierdzeniu e-mail.</p><h4>Co obejmuje 8-godzinny dzień warsztatowy?</h4><ul><li><strong>Izolacja i przygotowanie blachy:</strong> praca na prawdziwych profilach furgonu (maty kauczukowe, paroizolacja, kotwy M8).</li><li><strong>Montaż podłogi i szyn Airline:</strong> wyznaczanie poziomów i bezpieczne kotwienie zabudowy bez wiercenia w podłużnicach.</li><li><strong>Podstawy 12V i stolarki:</strong> podłączanie skrzynki LiFePO4, pompy wody, oświetlenia LED oraz regulacja zawiasów i prowadnic.</li></ul><p>Kod realizujesz jednym kliknięciem w formularzu zapisów na podstronie <a href="/warsztaty/">Warsztaty i montaż</a> (wartość pokrywa 1 miejsce o wartości 690 zł).</p>',
		'meta'              => [],
	],
];

foreach ( $products_spec as $product_data ) {
	$existing_id = wc_get_product_id_by_sku( $product_data['sku'] );
	$is_new      = $existing_id <= 0;
	$product     = $is_new ? new WC_Product_Simple() : wc_get_product( $existing_id );

	if ( ! $product instanceof WC_Product ) {
		$product = new WC_Product_Simple();
		$is_new  = true;
	}

	$product->set_name( $product_data['name'] );
	$product->set_slug( $product_data['slug'] );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'visible' );
	$product->set_sku( $product_data['sku'] );
	$product->set_regular_price( $product_data['price'] );
	$product->set_sale_price( isset( $product_data['sale_price'] ) ? (string) $product_data['sale_price'] : '' );
	$product->set_virtual( (bool) $product_data['virtual'] );
	$product->set_short_description( $product_data['short_description'] );
	$product->set_description( $product_data['description'] );
	$product->set_category_ids( [ $category_ids[ $product_data['category_slug'] ] ] );
	$product->set_menu_order( (int) ( $product_data['menu_order'] ?? 0 ) );

	if ( '' !== (string) ( $product_data['weight'] ?? '' ) ) {
		$product->set_weight( (string) $product_data['weight'] );
	} else {
		$product->set_weight( '' );
	}

	if ( ! empty( $product_data['dimensions'] ) && is_array( $product_data['dimensions'] ) ) {
		$product->set_length( (string) ( $product_data['dimensions']['length'] ?? '' ) );
		$product->set_width( (string) ( $product_data['dimensions']['width'] ?? '' ) );
		$product->set_height( (string) ( $product_data['dimensions']['height'] ?? '' ) );
	} else {
		$product->set_length( '' );
		$product->set_width( '' );
		$product->set_height( '' );
	}

	if ( ! empty( $product_data['attributes'] ) && is_array( $product_data['attributes'] ) ) {
		$product->set_attributes( $build_static_attributes( $product_data['attributes'] ) );
	} else {
		$product->set_attributes( [] );
	}

	if ( ! empty( $product_data['shipping_class'] ) && isset( $shipping_class_ids[ $product_data['shipping_class'] ] ) ) {
		$product->set_shipping_class_id( $shipping_class_ids[ $product_data['shipping_class'] ] );
	} else {
		$product->set_shipping_class_id( 0 );
	}

	if ( $product_data['manage_stock'] ) {
		$product->set_manage_stock( true );
		$product->set_stock_quantity( (int) $product_data['stock_quantity'] );
		$product->set_stock_status( 'instock' );
	} else {
		$product->set_manage_stock( false );
		$product->set_stock_status( 'instock' );
	}

	$saved_id = $product->save();
	foreach ( $product_data['meta'] as $meta_k => $meta_v ) {
		update_post_meta( $saved_id, $meta_k, $meta_v );
	}

	if ( ! empty( $product_data['omnibus_prior_price'] ) && isset( $product_data['sale_price'] ) ) {
		if ( class_exists( '\\ModuVanCore\\Shop\\Omnibus_Price' ) ) {
			update_post_meta( $saved_id, \ModuVanCore\Shop\Omnibus_Price::META_SALE_STARTED_AT, time() - 86400 );
			update_post_meta(
				$saved_id,
				\ModuVanCore\Shop\Omnibus_Price::META_HISTORY,
				[
					[
						'price' => round( (float) $product_data['omnibus_prior_price'], 2 ),
						'ts'    => time() - ( 10 * 86400 ),
					],
				]
			);
		}
	} else {
		delete_post_meta( $saved_id, '_moduvan_sale_started_at' );
	}

	if ( $is_new ) {
		++$summary['products_created'];
	} else {
		++$summary['products_updated'];
	}
}

// 6b. Create or update variable product with Omnibus 30-day promotion history (MV-MATTRESS-VAR).
$var_parent_id = wc_get_product_id_by_sku( 'MV-MATTRESS-VAR' );
$var_is_new    = $var_parent_id <= 0;
$var_product   = $var_is_new ? new WC_Product_Variable() : wc_get_product( $var_parent_id );
if ( ! $var_product instanceof WC_Product_Variable ) {
	$var_product = new WC_Product_Variable();
	$var_is_new  = true;
}

$attr_size = new WC_Product_Attribute();
$attr_size->set_name( 'Rozmiar' );
$attr_size->set_options( [ 'L1 (185x105 cm)', 'L2 (195x120 cm)' ] );
$attr_size->set_position( 0 );
$attr_size->set_visible( true );
$attr_size->set_variation( true );

$attr_color = new WC_Product_Attribute();
$attr_color->set_name( 'Kolor' );
$attr_color->set_options( [ 'Zieleń leśna', 'Antracyt' ] );
$attr_color->set_position( 1 );
$attr_color->set_visible( true );
$attr_color->set_variation( true );

$mattress_static_attrs = $build_static_attributes(
	[
		'Wypełnienie' => 'Pianka wysokoelastyczna HR35 (grubość 10 cm)',
		'Pokrowiec'   => 'Tkanina tapicerska hydrofobowa, zamek błyskawiczny (pranie 30°C)',
	],
	2
);

$var_product->set_name( 'Materac składany ModuVan (3-częściowy)' );
$var_product->set_slug( 'materac-skladany-moduvan' );
$var_product->set_status( 'publish' );
$var_product->set_catalog_visibility( 'visible' );
$var_product->set_sku( 'MV-MATTRESS-VAR' );
$var_product->set_weight( '9.2' );
$var_product->set_length( '95' );
$var_product->set_width( '65' );
$var_product->set_height( '32' );
$var_product->set_short_description( 'Trzyczęściowy materac tapicerowany do łóżek ModuVan L1 i L2 w promocji z informacją Omnibus 30 dni.' );
$var_product->set_description( '<p>Składany materac 3-częściowy uszyty dokładnie pod wymiary wysuwanych stelaży ModuVan L1 (185 × 105 cm) oraz L2 (195 × 120 cm). W ciągu dnia składa się w wygodne siedzisko na tylnej sekcji łóżka.</p><h4>Najważniejsze cechy</h4><ul><li><strong>Pianka HR35 o grubości 10 cm:</strong> optymalne podparcie kręgosłupa bez wyczuwania łączeń stelaża.</li><li><strong>Tkanina łatwoczyszcząca:</strong> hydrofobowa tapicerka z ukrytymi zamkami pozwalającymi wyprać pokrowce w 30°C.</li><li><strong>Szybkie składanie harmonijkowe:</strong> trzy segmenty połączone mocną listwą materiałową nie rozjeżdżają się w nocy.</li></ul>' );
$var_product->set_category_ids( [ $category_ids['akcesoria'] ] );
$var_product->set_shipping_class_id( $shipping_class_ids['paczka'] );
$var_product->set_menu_order( 4 );
$var_product->set_attributes( array_merge( [ $attr_size, $attr_color ], $mattress_static_attrs ) );
$var_parent_id = $var_product->save();

if ( $var_is_new ) {
	++$summary['products_created'];
} else {
	++$summary['products_updated'];
}

$variations_spec = [
	[
		'sku'     => 'MV-MATTRESS-L1-GRN',
		'attrs'   => [ 'rozmiar' => 'L1 (185x105 cm)', 'kolor' => 'Zieleń leśna' ],
		'regular' => '1290',
		'sale'    => '1090',
	],
	[
		'sku'     => 'MV-MATTRESS-L1-ANT',
		'attrs'   => [ 'rozmiar' => 'L1 (185x105 cm)', 'kolor' => 'Antracyt' ],
		'regular' => '1290',
		'sale'    => '1090',
	],
	[
		'sku'     => 'MV-MATTRESS-L2-GRN',
		'attrs'   => [ 'rozmiar' => 'L2 (195x120 cm)', 'kolor' => 'Zieleń leśna' ],
		'regular' => '1490',
		'sale'    => '1290',
	],
	[
		'sku'     => 'MV-MATTRESS-L2-ANT',
		'attrs'   => [ 'rozmiar' => 'L2 (195x120 cm)', 'kolor' => 'Antracyt' ],
		'regular' => '1490',
		'sale'    => '1290',
	],
];

foreach ( $variations_spec as $v_data ) {
	$v_id  = wc_get_product_id_by_sku( $v_data['sku'] );
	$var   = $v_id > 0 ? wc_get_product( $v_id ) : new WC_Product_Variation();
	if ( ! $var instanceof WC_Product_Variation ) {
		$var = new WC_Product_Variation();
	}

	$var->set_parent_id( $var_parent_id );
	$var->set_sku( $v_data['sku'] );
	$var->set_status( 'publish' );
	$var->set_attributes( $v_data['attrs'] );
	$var->set_regular_price( $v_data['regular'] );
	$var->set_sale_price( $v_data['sale'] );
	$var->set_stock_status( 'instock' );
	$var->set_shipping_class_id( $shipping_class_ids['paczka'] );
	$saved_v_id = $var->save();

	if ( class_exists( '\\ModuVanCore\\Shop\\Omnibus_Price' ) ) {
		update_post_meta( $saved_v_id, \ModuVanCore\Shop\Omnibus_Price::META_SALE_STARTED_AT, time() - 86400 );
		update_post_meta(
			$saved_v_id,
			\ModuVanCore\Shop\Omnibus_Price::META_HISTORY,
			[
				[
					'price' => round( (float) $v_data['regular'], 2 ),
					'ts'    => time() - ( 10 * 86400 ),
				],
			]
		);
	}
}
WC_Product_Variable::sync( $var_parent_id );

// 6c. Create or update 2nd variable product: magnetic thermal cab shades (MV-THERMAL-SHADES).
$shades_parent_id = wc_get_product_id_by_sku( 'MV-THERMAL-SHADES' );
$shades_is_new    = $shades_parent_id <= 0;
$shades_product   = $shades_is_new ? new WC_Product_Variable() : wc_get_product( $shades_parent_id );
if ( ! $shades_product instanceof WC_Product_Variable ) {
	$shades_product = new WC_Product_Variable();
	$shades_is_new  = true;
}

$attr_cab = new WC_Product_Attribute();
$attr_cab->set_name( 'Wersja kabiny' );
$attr_cab->set_options( [ 'L1 (Transporter / Trafic)', 'L2H2 (Ducato / Boxer / Sprinter)' ] );
$attr_cab->set_position( 0 );
$attr_cab->set_visible( true );
$attr_cab->set_variation( true );

$shades_static_attrs = $build_static_attributes(
	[
		'Komplet'                  => 'Osłona szyby przedniej + 2× szyby boczne kabiny + torba transportowa',
		'Modele i roczniki L1'     => 'VW Transporter T5 / T6 / T6.1 (2003–2024), Renault Trafic III / Opel Vivaro B (od 2014)',
		'Modele i roczniki L2H2'   => 'Fiat Ducato X250 / X290, Peugeot Boxer II, Citroën Jumper II (od 2006), Mercedes Sprinter W906 / W907 (od 2006)',
		'Mocowanie'                => 'Magnesy neodymowe wszyte w lamówkę + 7-warstwowa izolacja termiczna',
	],
	1
);

$shades_product->set_name( 'Zestaw mat termicznych na szyby kabiny (magnetyczne)' );
$shades_product->set_slug( 'zestaw-mat-termicznych-na-szyby-kabiny' );
$shades_product->set_status( 'publish' );
$shades_product->set_catalog_visibility( 'visible' );
$shades_product->set_sku( 'MV-THERMAL-SHADES' );
$shades_product->set_weight( '2.2' );
$shades_product->set_length( '65' );
$shades_product->set_width( '24' );
$shades_product->set_height( '18' );
$shades_product->set_short_description( 'Pikowany 3-częściowy komplet osłon termicznych na przednią i boczne szyby kabiny z wszytymi magnesami neodymowymi, docinany pod konkretny model i rocznik furgonu.' );
$shades_product->set_description( '<p>Wielowarstwowe maty termiczno-zaciemniające docinane pod kształt szyb przedniej kabiny kierowcy. Ograniczają nagrzewanie wnętrza latem, zapobiegają wychładzaniu zimą oraz gwarantują prywatność na postoju bez przyssawek odpadających od szyby.</p><h4>Najważniejsze cechy i dopasowanie do pojazdu</h4><ul><li><strong>Wszyte magnesy neodymowe:</strong> błyskawiczny montaż przy krawędziach drzwi bez klejenia rzepów do podsufitki.</li><li><strong>Dopasowanie do kabiny L1:</strong> VW Transporter T5/T6/T6.1 (2003–2024) oraz Renault Trafic III / Vivaro B (od 2014).</li><li><strong>Dopasowanie do kabiny L2H2:</strong> Fiat Ducato X250/X290, Peugeot Boxer II, Citroën Jumper II (od 2006) oraz Mercedes Sprinter W906/W907 (od 2006).</li><li><strong>Dokładny krój w zamówieniu:</strong> w uwagach przy kasie podaj model, generację i rocznik auta (oraz czy lusterko ma czujnik deszczu), abyśmy spakowali właściwy komplet.</li></ul>' );
$shades_product->set_category_ids( [ $category_ids['akcesoria'] ] );
$shades_product->set_shipping_class_id( $shipping_class_ids['paczka'] );
$shades_product->set_menu_order( 5 );
$shades_product->set_attributes( array_merge( [ $attr_cab ], $shades_static_attrs ) );
$shades_parent_id = $shades_product->save();

if ( $shades_is_new ) {
	++$summary['products_created'];
} else {
	++$summary['products_updated'];
}

$shades_variations = [
	[
		'sku'     => 'MV-THERMAL-L1',
		'attrs'   => [ 'wersja-kabiny' => 'L1 (Transporter / Trafic)' ],
		'regular' => '420',
	],
	[
		'sku'     => 'MV-THERMAL-L2',
		'attrs'   => [ 'wersja-kabiny' => 'L2H2 (Ducato / Boxer / Sprinter)' ],
		'regular' => '460',
	],
];

foreach ( $shades_variations as $sv_data ) {
	$sv_id = wc_get_product_id_by_sku( $sv_data['sku'] );
	$svar  = $sv_id > 0 ? wc_get_product( $sv_id ) : new WC_Product_Variation();
	if ( ! $svar instanceof WC_Product_Variation ) {
		$svar = new WC_Product_Variation();
	}

	$svar->set_parent_id( $shades_parent_id );
	$svar->set_sku( $sv_data['sku'] );
	$svar->set_status( 'publish' );
	$svar->set_attributes( $sv_data['attrs'] );
	$svar->set_regular_price( $sv_data['regular'] );
	$svar->set_stock_status( 'instock' );
	$svar->set_shipping_class_id( $shipping_class_ids['paczka'] );
	$svar->save();
}
WC_Product_Variable::sync( $shades_parent_id );

// 7. Configure shipping zone "Polska" with 3 idempotent methods (local_pickup + parcel + pallet).
$target_zone = null;
foreach ( WC_Shipping_Zones::get_zones() as $zone_row ) {
	if ( 'Polska' === ( $zone_row['zone_name'] ?? '' ) ) {
		$target_zone = new WC_Shipping_Zone( (int) $zone_row['id'] );
		break;
	}
}

if ( ! $target_zone instanceof WC_Shipping_Zone ) {
	$target_zone = new WC_Shipping_Zone();
	$target_zone->set_zone_name( 'Polska' );
	$target_zone->set_zone_order( 0 );
	$target_zone->save();
}

$target_zone->set_locations(
	[
		[
			'code' => 'PL',
			'type' => 'country',
		],
	]
);
$target_zone->save();

$saved_parcel_id = (int) get_option( 'moduvan_shipping_parcel_instance_id', 0 );
$saved_pallet_id = (int) get_option( 'moduvan_shipping_pallet_instance_id', 0 );

$pickup_id = 0;
$parcel_id = 0;
$pallet_id = 0;

foreach ( $target_zone->get_shipping_methods( false, 'admin' ) as $method ) {
	$inst_id = (int) $method->get_instance_id();
	if ( 'local_pickup' === $method->id && 0 === $pickup_id ) {
		$pickup_id = $inst_id;
	} elseif ( 'flat_rate' === $method->id ) {
		$title = strtolower( (string) $method->get_title() );
		if ( ( $saved_parcel_id > 0 && $inst_id === $saved_parcel_id ) || ( 0 === $parcel_id && str_contains( $title, 'kurier' ) ) ) {
			$parcel_id = $inst_id;
		} elseif ( ( $saved_pallet_id > 0 && $inst_id === $saved_pallet_id ) || ( 0 === $pallet_id && str_contains( $title, 'palet' ) ) ) {
			$pallet_id = $inst_id;
		} else {
			$target_zone->delete_shipping_method( $inst_id );
		}
	} else {
		$target_zone->delete_shipping_method( $inst_id );
	}
}

if ( 0 === $pickup_id ) {
	$pickup_id = (int) $target_zone->add_shipping_method( 'local_pickup' );
}
if ( 0 === $parcel_id ) {
	$parcel_id = (int) $target_zone->add_shipping_method( 'flat_rate' );
}
if ( 0 === $pallet_id ) {
	$pallet_id = (int) $target_zone->add_shipping_method( 'flat_rate' );
}

update_option(
	'woocommerce_local_pickup_' . $pickup_id . '_settings',
	[
		'title'      => 'Odbiór osobisty w pracowni ModuVan',
		'tax_status' => 'taxable',
		'cost'       => '0',
	]
);
update_option(
	'woocommerce_flat_rate_' . $parcel_id . '_settings',
	[
		'title'      => 'Kurier (małe paczki)',
		'tax_status' => 'taxable',
		'cost'       => '25',
	]
);
update_option(
	'woocommerce_flat_rate_' . $pallet_id . '_settings',
	[
		'title'      => 'Dostawa paletowa (zabudowy i koszyk mieszany)',
		'tax_status' => 'taxable',
		'cost'       => '290',
	]
);

update_option( 'moduvan_shipping_parcel_instance_id', $parcel_id );
update_option( 'moduvan_shipping_pallet_instance_id', $pallet_id );

// Order zone methods so paid delivery is selected before free studio pickup by default.
global $wpdb;
$zone_methods_table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
foreach ( [
	$parcel_id => 1,
	$pallet_id => 2,
	$pickup_id => 3,
] as $inst_id => $order ) {
	if ( $inst_id > 0 ) {
		$wpdb->update(
			$zone_methods_table,
			[ 'method_order' => $order ],
			[ 'instance_id' => $inst_id ],
			[ '%d' ],
			[ '%d' ]
		);
	}
}
if ( class_exists( 'WC_Cache_Helper' ) ) {
	WC_Cache_Helper::get_transient_version( 'shipping', true );
}

// Configure cart options: disable global 240-country calculator and enable coupons.
update_option( 'woocommerce_enable_shipping_calc', 'no' );
update_option( 'woocommerce_enable_coupons', 'yes' );

// Seed 1 realistic store coupon idempotently (AKCESORIA10: 10% off Akcesoria category).
if ( class_exists( 'WC_Coupon' ) && function_exists( 'wc_get_coupon_id_by_code' ) ) {
	$existing_coupon_id = (int) wc_get_coupon_id_by_code( 'AKCESORIA10' );
	$coupon             = new WC_Coupon( $existing_coupon_id );
	$coupon->set_code( 'AKCESORIA10' );
	$coupon->set_discount_type( 'percent' );
	$coupon->set_amount( '10' );
	$coupon->set_description( 'Rabat 10% na akcesoria ModuVan' );
	if ( ! empty( $category_ids['akcesoria'] ) ) {
		$coupon->set_product_categories( [ (int) $category_ids['akcesoria'] ] );
	}
	$coupon->save();
}

// 8. Configure Stage 2 Stripe Sandbox settings idempotently (preserving manual keys when env is empty).
$stripe_settings = get_option( 'woocommerce_stripe_settings', [] );
$stripe_settings = is_array( $stripe_settings ) ? $stripe_settings : [];
$stripe_settings['enabled']  = 'yes';
$stripe_settings['testmode'] = 'yes';
$stripe_settings['title']    = 'Karta płatnicza / BLIK (Stripe)';

$env_pub = trim( (string) ( getenv( 'STRIPE_TEST_PUBLISHABLE_KEY' ) ?: '' ) );
$env_sec = trim( (string) ( getenv( 'STRIPE_TEST_SECRET_KEY' ) ?: '' ) );
$env_wh  = trim( (string) ( getenv( 'STRIPE_TEST_WEBHOOK_SECRET' ) ?: '' ) );
if ( '' !== $env_pub ) {
	$stripe_settings['test_publishable_key'] = $env_pub;
}
if ( '' !== $env_sec ) {
	$stripe_settings['test_secret_key'] = $env_sec;
}
if ( '' !== $env_wh ) {
	$stripe_settings['test_webhook_secret'] = $env_wh;
}
update_option( 'woocommerce_stripe_settings', $stripe_settings );

// Keep BACS/COD enabled alongside Stripe.
update_option(
	'woocommerce_bacs_settings',
	[
		'enabled'      => 'yes',
		'title'        => 'Przelew bankowy tradycyjny',
		'description'  => 'Opłać zamówienie przelewem na rachunek pracowni ModuVan.',
		'instructions' => 'Dane do przelewu i numer zamówienia znajdziesz w potwierdzeniu e-mail.',
	]
);

update_option(
	'woocommerce_cod_settings',
	[
		'enabled'            => 'yes',
		'title'              => 'Płatność przy odbiorze w pracowni',
		'description'        => 'Rozliczenie kartą lub gotówką przy odbiorze osobistym w Krakowie.',
		'instructions'       => 'Poinformujemy Cię e-mailowo, gdy zamówienie będzie gotowe do odbioru w pracowni.',
		'enable_for_methods' => [ 'local_pickup' ],
		'enable_for_virtual' => 'no',
	]
);

// 9. Import 3 WebP assets into WordPress Media Library idempotently.
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

$seed_images = [
	'l1-sklejka' => [
		'file'  => 'realizacja-l1-sklejka.webp',
		'title' => 'Zabudowa ModuVan L1 ze sklejki brzozowej',
	],
	'l2-hpl'     => [
		'file'  => 'realizacja-l2-hpl.webp',
		'title' => 'Zabudowa ModuVan L2 z laminatem HPL i kuchnią',
	],
	'l2-sprinter' => [
		'file'  => 'realizacja-l2-sprinter.webp',
		'title' => 'Zabudowa ModuVan L2H2 ze sklejki z łóżkiem poprzecznym',
	],
	'l1-hpl'      => [
		'file'  => 'realizacja-l1-hpl.webp',
		'title' => 'Zabudowa ModuVan L1 w laminacie HPL antracyt',
	],
	'l2-sklejka'  => [
		'file'  => 'realizacja-l2-sklejka.webp',
		'title' => 'Zabudowa ModuVan L2H2 ze sklejki brzozowej z pełną kuchnią',
	],
	'l1-poprzeczne' => [
		'file'  => 'realizacja-l1-poprzeczne.webp',
		'title' => 'Zabudowa ModuVan L1 ze sklejki z łóżkiem poprzecznym',
	],
	'workshop'   => [
		'file'  => 'warsztat-pracownia.webp',
		'title' => 'Pracownia stolarska ModuVan podczas montażu modułów',
	],
	'workshop-build' => [
		'file'  => 'warsztat-zajecia.webp',
		'title' => 'Przygotowanie podłogi, izolacji i formatek CNC w pracowni ModuVan',
	],
	'ducato-bok' => [
		'file'  => 'realizacja-ducato-bok.webp',
		'title' => 'Fiat Ducato L2H2 HPL — widok wnętrza przez boczne drzwi przesuwne',
	],
	'ducato-detal' => [
		'file'  => 'realizacja-ducato-detal.webp',
		'title' => 'Fiat Ducato L2H2 HPL — detal kuchni, blatu składanego i szyny Airline',
	],
	't6-bok' => [
		'file'  => 'realizacja-t6-bok.webp',
		'title' => 'VW Transporter T6.1 L1 — widok wnętrza przez boczne drzwi przesuwne',
	],
	't6-detal' => [
		'file'  => 'realizacja-t6-detal.webp',
		'title' => 'VW Transporter T6.1 L1 — detal szafki górnej LED, kuchni i szyny Airline',
	],
	'sprinter-bok' => [
		'file'  => 'realizacja-sprinter-bok.webp',
		'title' => 'Mercedes Sprinter L2H2 — widok wnętrza przez boczne drzwi przesuwne',
	],
	'sprinter-detal' => [
		'file'  => 'realizacja-sprinter-detal.webp',
		'title' => 'Mercedes Sprinter L2H2 — detal stolika na szynie i kanistra wody 20 l',
	],
	'trafic-bok' => [
		'file'  => 'realizacja-trafic-bok.webp',
		'title' => 'Renault Trafic L1 HPL — widok wnętrza przez boczne drzwi przesuwne',
	],
	'trafic-detal' => [
		'file'  => 'realizacja-trafic-detal.webp',
		'title' => 'Renault Trafic L1 HPL — detal zabudowy i skrzynki zasilania 12V',
	],
	'boxer-bok' => [
		'file'  => 'realizacja-boxer-bok.webp',
		'title' => 'Peugeot Boxer L2H2 — widok pełnej zabudowy przez boczne drzwi przesuwne',
	],
	'boxer-detal' => [
		'file'  => 'realizacja-boxer-detal.webp',
		'title' => 'Peugeot Boxer L2H2 — detal pełnej kuchni, blatu i szafki górnej LED',
	],
	'transit-bok' => [
		'file'  => 'realizacja-transit-bok.webp',
		'title' => 'Ford Transit Custom L1 — widok wnętrza przez boczne drzwi przesuwne',
	],
	'transit-detal' => [
		'file'  => 'realizacja-transit-detal.webp',
		'title' => 'Ford Transit Custom L1 — pikowane maty termiczne na szybach przedniej kabiny',
	],
	'prod-szafka-kuchenna' => [
		'file'  => 'prod-szafka-kuchenna.webp',
		'title' => 'Szafka kuchenna kompaktowa DIY ze sklejki brzozowej',
	],
	'prod-stolik-skladany' => [
		'file'  => 'prod-stolik-skladany.webp',
		'title' => 'Stolik składany na szynę ModuVan',
	],
	'prod-materac' => [
		'file'  => 'prod-materac.webp',
		'title' => 'Materac składany ModuVan 3-częściowy',
	],
	'prod-materac-antracyt' => [
		'file'  => 'prod-materac-antracyt.webp',
		'title' => 'Materac składany ModuVan 3-częściowy — Antracyt',
	],
	'prod-maty-termiczne' => [
		'file'  => 'prod-maty-termiczne.webp',
		'title' => 'Zestaw mat termicznych na szyby kabiny',
	],
	'prod-maty-termiczne-kabina' => [
		'file'  => 'prod-maty-termiczne-kabina.webp',
		'title' => 'Maty termiczne magnetyczne założone na szyby kabiny furgonu',
	],
	'prod-zasilanie-12v' => [
		'file'  => 'prod-zasilanie-12v.webp',
		'title' => 'Skrzynka zasilania 12V LiFePO4 100Ah Plug & Play',
	],
	'prod-mata-izolacyjna' => [
		'file'  => 'prod-mata-izolacyjna.webp',
		'title' => 'Mata izolacyjna kauczukowa 19 mm',
	],
	'prod-uchwyty' => [
		'file'  => 'prod-uchwyty.webp',
		'title' => 'Uchwyty mocujące ModuVan komplet 4 szt.',
	],
	'prod-szyna-airline' => [
		'file'  => 'prod-szyna-airline.webp',
		'title' => 'Szyna montażowa aluminiowa Airline 2000 mm',
	],
	'prod-kanister-20l' => [
		'file'  => 'prod-kanister-20l.webp',
		'title' => 'Kanister wody czystej 20L z kranikiem',
	],
	'prod-listwa-led' => [
		'file'  => 'prod-listwa-led.webp',
		'title' => 'Listwa LED 12V ciepła biel 600 mm',
	],
	'prod-voucher-warsztat' => [
		'file'  => 'prod-voucher-warsztat.webp',
		'title' => 'Voucher podarunkowy na warsztaty budowy kampera ModuVan',
	],
];

$media_ids     = [];
$upload_dir    = wp_upload_dir();
$plugin_imgdir = WP_PLUGIN_DIR . '/moduvan-core/assets/images';

foreach ( $seed_images as $key => $img_spec ) {
	$src_path = $plugin_imgdir . '/' . $img_spec['file'];
	if ( ! file_exists( $src_path ) ) {
		continue;
	}
	$src_hash = (string) md5_file( $src_path );

	$existing_att = get_posts(
		[
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => 1,
			'meta_key'       => '_moduvan_seed_media_key',
			'meta_value'     => $key,
		]
	);

	if ( ! empty( $existing_att ) ) {
		$att_id      = (int) $existing_att[0]->ID;
		$stored_hash = (string) get_post_meta( $att_id, '_moduvan_seed_media_hash', true );
		$attached    = get_attached_file( $att_id );
		if ( '' !== $src_hash && $stored_hash !== $src_hash && is_string( $attached ) && '' !== $attached ) {
			wp_mkdir_p( dirname( $attached ) );
			copy( $src_path, $attached );
			$meta = wp_generate_attachment_metadata( $att_id, $attached );
			wp_update_attachment_metadata( $att_id, $meta );
			update_post_meta( $att_id, '_moduvan_seed_media_hash', $src_hash );
		}
		update_post_meta( $att_id, '_wp_attachment_image_alt', $img_spec['title'] );
		$media_ids[ $key ] = $att_id;
		continue;
	}

	$target_dir = $upload_dir['path'];
	wp_mkdir_p( $target_dir );
	$dest_path = $target_dir . '/' . $img_spec['file'];
	copy( $src_path, $dest_path );

	$attach_id = wp_insert_attachment(
		[
			'guid'           => $upload_dir['url'] . '/' . $img_spec['file'],
			'post_mime_type' => 'image/webp',
			'post_title'     => $img_spec['title'],
			'post_content'   => '',
			'post_status'    => 'inherit',
		],
		$dest_path
	);

	if ( ! is_wp_error( $attach_id ) ) {
		$meta = wp_generate_attachment_metadata( (int) $attach_id, $dest_path );
		wp_update_attachment_metadata( (int) $attach_id, $meta );
		update_post_meta( (int) $attach_id, '_moduvan_seed_media_key', $key );
		update_post_meta( (int) $attach_id, '_moduvan_seed_media_hash', $src_hash );
		update_post_meta( (int) $attach_id, '_wp_attachment_image_alt', $img_spec['title'] );
		$media_ids[ $key ] = (int) $attach_id;
	}
}

// 9b. Assign WebP product images to all 12 products idempotently by SKU.
$product_image_map = [
	'MV-CONFIG-SET'       => 'l1-sklejka',
	'MV-MOD-KITCHEN-COMP' => 'prod-szafka-kuchenna',
	'MV-SYNC-TABLE-01'    => 'prod-stolik-skladany',
	'MV-MATTRESS-VAR'     => 'prod-materac',
	'MV-THERMAL-SHADES'   => 'prod-maty-termiczne',
	'MV-POWER-12V'        => 'prod-zasilanie-12v',
	'MV-INSUL-MAT'        => 'prod-mata-izolacyjna',
	'MV-ACC-HOOKS'        => 'prod-uchwyty',
	'MV-SYNC-RAIL-02'     => 'prod-szyna-airline',
	'MV-SYNC-WATER-03'    => 'prod-kanister-20l',
	'MV-SYNC-LED-04'      => 'prod-listwa-led',
	'MV-VOUCHER-WORKSHOP' => 'prod-voucher-warsztat',
];

foreach ( $product_image_map as $sku => $img_key ) {
	if ( empty( $media_ids[ $img_key ] ) ) {
		continue;
	}
	$prod_id = wc_get_product_id_by_sku( $sku );
	if ( $prod_id > 0 ) {
		$prod_obj = wc_get_product( $prod_id );
		if ( $prod_obj instanceof WC_Product ) {
			$prod_obj->set_image_id( (int) $media_ids[ $img_key ] );
			if ( 'MV-CONFIG-SET' === $sku ) {
				$gallery_keys = [ 'l2-hpl', 'l2-sprinter' ];
				$gallery_ids  = [];
				foreach ( $gallery_keys as $gkey ) {
					if ( ! empty( $media_ids[ $gkey ] ) ) {
						$gallery_ids[] = (int) $media_ids[ $gkey ];
					}
				}
				$prod_obj->set_gallery_image_ids( $gallery_ids );
			} elseif ( 'MV-THERMAL-SHADES' === $sku ) {
				$prod_obj->set_gallery_image_ids( ! empty( $media_ids['prod-maty-termiczne-kabina'] ) ? [ (int) $media_ids['prod-maty-termiczne-kabina'] ] : [] );
			} elseif ( 'MV-MATTRESS-VAR' === $sku ) {
				$prod_obj->set_gallery_image_ids( ! empty( $media_ids['prod-materac-antracyt'] ) ? [ (int) $media_ids['prod-materac-antracyt'] ] : [] );
				$var_image_map = [
					'MV-MATTRESS-L1-GRN' => 'prod-materac',
					'MV-MATTRESS-L2-GRN' => 'prod-materac',
					'MV-MATTRESS-L1-ANT' => 'prod-materac-antracyt',
					'MV-MATTRESS-L2-ANT' => 'prod-materac-antracyt',
				];
				foreach ( $var_image_map as $v_sku => $v_img_key ) {
					if ( empty( $media_ids[ $v_img_key ] ) ) {
						continue;
					}
					$vid = wc_get_product_id_by_sku( $v_sku );
					if ( $vid > 0 ) {
						$vobj = wc_get_product( $vid );
						if ( $vobj instanceof WC_Product ) {
							$vobj->set_image_id( (int) $media_ids[ $v_img_key ] );
							$vobj->save();
						}
					}
				}
			} else {
				$prod_obj->set_gallery_image_ids( [] );
			}
			$prod_obj->save();
			if ( $prod_obj instanceof WC_Product_Variable ) {
				WC_Product_Variable::sync( $prod_id );
			}
		}
	}
}

// 10. Create or update 6 "realizacja" CPT posts with ACF Free metadata, presets, and captioned Gutenberg Gallery.
$build_gallery_block = static function ( array $gallery_items ): string {
	$inner = '';
	foreach ( $gallery_items as $g_item ) {
		$aid     = (int) ( $g_item['id'] ?? 0 );
		$alt     = trim( (string) ( $g_item['alt'] ?? '' ) );
		$caption = trim( (string) ( $g_item['caption'] ?? '' ) );
		if ( $aid <= 0 ) {
			continue;
		}
		$url = wp_get_attachment_url( $aid );
		if ( ! $url ) {
			continue;
		}
		$caption_html = '' !== $caption
			? "\n<figcaption class=\"wp-element-caption\">" . esc_html( $caption ) . '</figcaption>'
			: '';
		$inner       .= sprintf(
			"<!-- wp:image {\"id\":%d,\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n"
			. "<figure class=\"wp-block-image size-large\"><img src=\"%s\" alt=\"%s\" class=\"wp-image-%d\"/>%s</figure>\n"
			. "<!-- /wp:image -->\n",
			$aid,
			esc_url( $url ),
			esc_attr( $alt ),
			$aid,
			$caption_html
		);
	}
	return "<!-- wp:gallery {\"columns\":2,\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery has-nested-images columns-2 is-cropped\">\n{$inner}</figure>\n<!-- /wp:gallery -->";
};

$realizacje_spec = [
	[
		'slug'                => 'fiat-ducato-l2-krakow',
		'title'               => 'Fiat Ducato L2H2, zabudowa wyprawowa HPL',
		'excerpt'             => 'Zabudowa L2H2 w antracytowym HPL z łóżkiem wzdłużnym, pełną kuchnią, składanym stolikiem i pakietem zasilania 12V.',
		'body_html'           => '<p>Przykładowa realizacja L2H2 przygotowana pod dłuższe wyjazdy we dwie osoby (projekt poglądowy). Antracytowy laminat HPL dobrze znosi częste użytkowanie i zachlapania wokół zlewu, a pod podłogą poprowadziliśmy wiązkę pod skrzynkę LiFePO4 100Ah.</p><h4>Zakres zabudowy</h4><ul><li>Łóżko wzdłużne L2 po lewej stronie ze skrzyniami bagażowymi i materacem 3-częściowym (antracyt)</li><li>Pełna szafka kuchenna w HPL ze zlewem stalowym, baterią 12V i zbiornikiem wody 20 l</li><li>Składany stolik przy wejściu z przodu oraz podłoga ze sklejki z wpuszczoną szyną Airline</li><li>Komplet magnetycznych mat termicznych na przednią kabinę i niezależna skrzynka zasilania 12V</li></ul>',
		'thumb_key'           => 'l2-hpl',
		'gallery'             => [
			[
				'key'     => 'ducato-bok',
				'alt'     => 'Fiat Ducato L2H2 HPL — widok wnętrza przez otwarte prawe drzwi przesuwne',
				'caption' => 'Widok przez prawe drzwi przesuwne: kuchnia HPL przy wejściu, łóżko wzdłużne i listwowany sufit LED.',
			],
			[
				'key'     => 'ducato-detal',
				'alt'     => 'Fiat Ducato L2H2 HPL — zbliżenie na kuchnię, składany stolik i szynę podłogową Airline',
				'caption' => 'Detal wykonania: fronty HPL z odsłoniętą krawędzią sklejki brzozowej, zlew ze stali i szyna Airline z uchem M8.',
			],
		],
		'product_skus'        => [ 'MV-CONFIG-SET', 'MV-POWER-12V', 'MV-THERMAL-SHADES' ],
		'configurator_preset' => [
			'van_size' => 'L2',
			'modules'  => [ 'bed_longitudinal', 'kitchen_full', 'worktop_fold' ],
			'finish'   => 'hpl_graphite',
			'addons'   => [ 'power_pack_12v' ],
		],
		'fields'              => [
			'miasto'          => 'Kraków',
			'model_vana'      => 'Fiat Ducato L2H2',
			'rozmiar_vana'    => 'L2H2',
			'wykonczenie'     => 'hpl_graphite',
			'powierzchnia_m2' => 5.4,
			'czas_montazu'    => '3 dni robocze',
			'gps_lat'         => 50.0647,
			'gps_lng'         => 19.9450,
		],
	],
	[
		'slug'                => 'vw-transporter-l1-warszawa',
		'title'               => 'VW Transporter T6.1 L1, kompakt ze sklejki',
		'excerpt'             => 'Układ L1 z olejowoskowanej sklejki brzozowej z łóżkiem wzdłużnym, szafką górną LED i kompaktową kuchnią przy drzwiach.',
		'body_html'           => '<p>Zabudowa krótkiego vana L1 do codziennych dojazdów i weekendowych wyjazdów (projekt poglądowy). Układ zostawia swobodne przejście przez środek furgonu, więc w razie potrzeby da się przewozić sprzęt sportowy na szynie podłogowej.</p><h4>Zakres zabudowy</h4><ul><li>Łóżko wzdłużne ze sklejki brzozowej 15 mm z dwiema szufladami od tyłu i zielonym materacem HR35</li><li>Kompaktowa szafka kuchenna po prawej ze stali nierdzewnej i baterią z mikroprzełącznikiem</li><li>Podwieszona szafka górna z ciepłym oświetleniem podszafkowym LED 12V</li><li>Podłoga przykręcona do fabrycznych kotew M8 z pojedynczą listwą Airline</li></ul>',
		'thumb_key'           => 'l1-sklejka',
		'gallery'             => [
			[
				'key'     => 't6-bok',
				'alt'     => 'VW Transporter T6.1 L1 — widok wnętrza przez otwarte prawe drzwi przesuwne',
				'caption' => 'Widok przez prawe drzwi przesuwne: kompaktowa kuchnia, szafka górna z oświetleniem LED i szyna Airline w podłodze.',
			],
			[
				'key'     => 't6-detal',
				'alt'     => 'VW Transporter T6.1 L1 — zbliżenie na szafkę górną LED, zlew stalowy i ucho M8 w szynie Airline',
				'caption' => 'Detal zabudowy T6.1: podszafkowe oświetlenie LED 2700K, zielony materac HR35 i punkt kotwiczenia M8 w podłodze.',
			],
		],
		'product_skus'        => [ 'MV-CONFIG-SET', 'MV-MOD-KITCHEN-COMP', 'MV-MATTRESS-VAR' ],
		'configurator_preset' => [
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'birch_plywood',
			'addons'   => [ 'upper_cabinet_left' ],
		],
		'fields'              => [
			'miasto'          => 'Warszawa',
			'model_vana'      => 'VW Transporter T6.1 L1',
			'rozmiar_vana'    => 'L1',
			'wykonczenie'     => 'birch_plywood',
			'powierzchnia_m2' => 4.1,
			'czas_montazu'    => '2 dni robocze',
			'gps_lat'         => 52.2297,
			'gps_lng'         => 21.0122,
		],
	],
	[
		'slug'                => 'mercedes-sprinter-l2-wroclaw',
		'title'               => 'Mercedes Sprinter L2H2, łóżko poprzeczne, kuchnia i blat',
		'excerpt'             => 'Zabudowa L2H2 ze sklejki olejowoskowanej z tylnym łóżkiem poprzecznym, wysokim przejściem do kabiny i składanym blatem.',
		'body_html'           => '<p>Układ L2H2 z łóżkiem zamontowanym poprzecznie z tyłu zostawia z przodu bardzo dużo miejsca dziennego (projekt poglądowy). W dzień dwie osoby wygodnie mieszczą się przy składanym stoliku na lewej ścianie naprzeciwko szafki kuchennej.</p><h4>Zakres zabudowy</h4><ul><li>Łóżko poprzeczne na pełną szerokość nadwozia z głębokim bagażnikiem i szufladami pod spodem</li><li>Kompaktowa kuchnia za nadkolem z kanistrem wody czystej 20 l na pasie mocującym</li><li>Składany stolik 720 × 460 mm na aluminiowej szynie ściennej</li><li>Ściany wyklejone matą kauczukową 19 mm oraz filcem tapicerskim, sufit listwowany ze sklejki</li></ul>',
		'thumb_key'           => 'l2-sprinter',
		'gallery'             => [
			[
				'key'     => 'sprinter-bok',
				'alt'     => 'Mercedes Sprinter L2H2 — widok wnętrza przez otwarte prawe drzwi przesuwne',
				'caption' => 'Widok przez drzwi boczne: kompaktowa kuchnia po prawej, rozkładany stolik na przeciwległej ścianie i tylne łóżko poprzeczne.',
			],
			[
				'key'     => 'sprinter-detal',
				'alt'     => 'Mercedes Sprinter L2H2 — zbliżenie na stolik składany ze sklejki 15 mm i kanister 20 l na pasie',
				'caption' => 'Detal wykonania: stolik ze sklejki brzozowej na szynie ściennej oraz kanister wody czystej 20 l w dolnej szafce.',
			],
		],
		'product_skus'        => [ 'MV-CONFIG-SET', 'MV-SYNC-TABLE-01', 'MV-SYNC-WATER-03' ],
		'configurator_preset' => [
			'van_size' => 'L2',
			'modules'  => [ 'bed_transverse', 'kitchen_compact', 'worktop_fold' ],
			'finish'   => 'birch_plywood',
			'addons'   => [],
		],
		'fields'              => [
			'miasto'          => 'Wrocław',
			'model_vana'      => 'Mercedes Sprinter L2H2',
			'rozmiar_vana'    => 'L2H2',
			'wykonczenie'     => 'birch_plywood',
			'powierzchnia_m2' => 5.6,
			'czas_montazu'    => '3 dni robocze',
			'gps_lat'         => 51.1079,
			'gps_lng'         => 17.0385,
		],
	],
	[
		'slug'                => 'renault-trafic-l1-gdansk',
		'title'               => 'Renault Trafic L1, wersja HPL z pakietem 12V',
		'excerpt'             => 'Kompaktowa zabudowa L1 w matowym laminacie HPL antracyt z szyną podłogową Airline i skrzynką zasilania 12V LiFePO4.',
		'body_html'           => '<p>Projekt poglądowy zbudowany pod wyjazdy nad zatokę i szybkie wypady z deską na dachu. Matowe fronty z laminatu HPL z odsłoniętą krawędzią sklejki brzozowej łatwo przetrzeć z piasku i wilgoci, a skrzynka 12V zasila lodówkę bez ingerencji w instalację auta.</p><h4>Zakres zabudowy</h4><ul><li>Łóżko wzdłużne z laminatu HPL antracyt oraz trzyczęściowy materac w grafitowej tapicerce</li><li>Kompaktowa szafka kuchenna po prawej stronie oraz zabudowa nadkola ze sklejki</li><li>Wpuszczona w podłogę aluminiowa szyna Airline 2000 mm do przypięcia bagażu</li><li>Moduł energetyczny 12V LiFePO4 100Ah Plug &amp; Play z gniazdami USB-C PD</li></ul>',
		'thumb_key'           => 'l1-hpl',
		'gallery'             => [
			[
				'key'     => 'trafic-bok',
				'alt'     => 'Renault Trafic L1 HPL — widok wnętrza przez otwarte prawe drzwi przesuwne',
				'caption' => 'Widok przez prawe drzwi przesuwne: kompaktowa kuchnia i łóżko wzdłużne w matowym laminacie HPL z krawędzią sklejki.',
			],
			[
				'key'     => 'trafic-detal',
				'alt'     => 'Renault Trafic L1 HPL — zbliżenie na skrzynkę zasilania 12V LiFePO4 i szynę podłogową Airline',
				'caption' => 'Detal instalacji: niezależna skrzynka 12V LiFePO4 ze sklejkowym wiekiem oraz wpuszczona szyna Airline z uchem M8.',
			],
		],
		'product_skus'        => [ 'MV-CONFIG-SET', 'MV-SYNC-RAIL-02', 'MV-POWER-12V' ],
		'configurator_preset' => [
			'van_size' => 'L1',
			'modules'  => [ 'bed_longitudinal', 'kitchen_compact' ],
			'finish'   => 'hpl_graphite',
			'addons'   => [ 'power_pack_12v' ],
		],
		'fields'              => [
			'miasto'          => 'Gdańsk',
			'model_vana'      => 'Renault Trafic L1',
			'rozmiar_vana'    => 'L1',
			'wykonczenie'     => 'hpl_graphite',
			'powierzchnia_m2' => 4.2,
			'czas_montazu'    => '2 dni robocze',
			'gps_lat'         => 54.3520,
			'gps_lng'         => 18.6466,
		],
	],
	[
		'slug'                => 'peugeot-boxer-l2-poznan',
		'title'               => 'Peugeot Boxer L2H2, sklejka i pełna kuchnia',
		'excerpt'             => 'Przestronna konfiguracja L2H2 z naturalnej sklejki brzozowej, szafką górną z oświetleniem LED i długim blatem roboczym.',
		'body_html'           => '<p>Wariant L2H2 zaprojektowany jako mobilne biuro i baza wyjazdowa dla dwóch osób (projekt poglądowy). Długa zabudowa kuchenna mieści większy zapas prowiantu, a górne szafki nad łóżkiem porządkują odzież i drobiazgi.</p><h4>Zakres zabudowy</h4><ul><li>Łóżko wzdłużne w sklejce olejowoskowanej z zielonym materacem i głęboką szufladą</li><li>Pełna szafka kuchenna po prawej stronie z wydłużonym blatem i baterią 12V</li><li>Szafka górna z ciepłą listwą LED 600 mm i wbudowanym włącznikiem dotykowym</li><li>Wyciszenie nadwozia matą kauczukową 19 mm oraz szyna Airline w podłodze</li></ul>',
		'thumb_key'           => 'l2-sklejka',
		'gallery'             => [
			[
				'key'     => 'boxer-bok',
				'alt'     => 'Peugeot Boxer L2H2 — widok zabudowy z pełną kuchnią przez otwarte drzwi boczne',
				'caption' => 'Widok z boku: pełnowymiarowy blok kuchenny po prawej, łóżko wzdłużne po lewej oraz górna szafka z listwą LED.',
			],
			[
				'key'     => 'boxer-detal',
				'alt'     => 'Peugeot Boxer L2H2 — zbliżenie na długi blat kuchni, frezowane fronty i szafkę górną LED',
				'caption' => 'Detal stolarski: olejowany blat pełnej kuchni z frezowanymi uchwytami szuflad oraz ciepła listwa LED pod szafką górną.',
			],
		],
		'product_skus'        => [ 'MV-CONFIG-SET', 'MV-MOD-KITCHEN-COMP', 'MV-SYNC-LED-04' ],
		'configurator_preset' => [
			'van_size' => 'L2',
			'modules'  => [ 'bed_longitudinal', 'kitchen_full' ],
			'finish'   => 'birch_plywood',
			'addons'   => [ 'upper_cabinet_left' ],
		],
		'fields'              => [
			'miasto'          => 'Poznań',
			'model_vana'      => 'Peugeot Boxer L2H2',
			'rozmiar_vana'    => 'L2H2',
			'wykonczenie'     => 'birch_plywood',
			'powierzchnia_m2' => 5.5,
			'czas_montazu'    => '3 dni robocze',
			'gps_lat'         => 52.4064,
			'gps_lng'         => 16.9252,
		],
	],
	[
		'slug'                => 'ford-transit-l1-zakopane',
		'title'               => 'Ford Transit Custom L1, łóżko poprzeczne i pakiet zimowy',
		'excerpt'             => 'Zwarta zabudowa L1 z łóżkiem poprzecznym, izolacją kauczukową 19 mm, magnetycznymi matami na kabinę i kompaktową kuchnią.',
		'body_html'           => '<p>Koncepcja L1 przygotowana pod chłodniejsze wyjazdy w góry (projekt poglądowy). Poprzeczne spanie skraca strefę nocną, dzięki czemu z przodu zmieściły się szafka kuchenna oraz opuszczany stolik przy ścianie grodziowej.</p><h4>Zakres zabudowy</h4><ul><li>Tylne łóżko poprzeczne z dwiema pojemnymi szufladami na sprzęt narciarski i buty</li><li>Kompaktowa kuchnia za prawym nadkolem oraz rozkładany stolik na przegrodzie</li><li>Pełna izolacja termiczno-akustyczna 19 mm w ścianach, suficie i nadkolach</li><li>Trzyczęściowy komplet magnetycznych mat termicznych na szyby przedniej kabiny</li></ul>',
		'thumb_key'           => 'l1-poprzeczne',
		'gallery'             => [
			[
				'key'     => 'transit-bok',
				'alt'     => 'Ford Transit Custom L1 — widok wnętrza przez otwarte prawe drzwi przesuwne',
				'caption' => 'Widok przez prawe drzwi przesuwne: kompaktowa kuchnia ze zlewem, stolik składany oraz tylne łóżko poprzeczne.',
			],
			[
				'key'     => 'transit-detal',
				'alt'     => 'Ford Transit Custom L1 — pikowane magnetyczne maty termiczne na szybach przedniej kabiny',
				'caption' => 'Pakiet zimowy od wewnątrz: magnetyczne maty termiczne na szybie czołowej i bocznych obok stolika oraz kuchni.',
			],
		],
		'product_skus'        => [ 'MV-CONFIG-SET', 'MV-INSUL-MAT', 'MV-THERMAL-SHADES' ],
		'configurator_preset' => [
			'van_size' => 'L1',
			'modules'  => [ 'bed_transverse', 'kitchen_compact', 'worktop_fold' ],
			'finish'   => 'birch_plywood',
			'addons'   => [],
		],
		'fields'              => [
			'miasto'          => 'Zakopane',
			'model_vana'      => 'Ford Transit Custom L1',
			'rozmiar_vana'    => 'L1',
			'wykonczenie'     => 'birch_plywood',
			'powierzchnia_m2' => 4.0,
			'czas_montazu'    => '2 dni robocze',
			'gps_lat'         => 49.2992,
			'gps_lng'         => 19.9496,
		],
	],
];

foreach ( $realizacje_spec as $r_data ) {
	$gallery_items = [];
	foreach ( $r_data['gallery'] as $g_spec ) {
		$g_key = is_array( $g_spec ) ? (string) ( $g_spec['key'] ?? '' ) : (string) $g_spec;
		if ( '' !== $g_key && isset( $media_ids[ $g_key ] ) ) {
			$gallery_items[] = [
				'id'      => $media_ids[ $g_key ],
				'alt'     => is_array( $g_spec ) ? (string) ( $g_spec['alt'] ?? '' ) : '',
				'caption' => is_array( $g_spec ) ? (string) ( $g_spec['caption'] ?? '' ) : '',
			];
		}
	}

	$content = $r_data['body_html'] . "\n\n" . $build_gallery_block( $gallery_items );

	$existing_r = $find_post_by_slug( $r_data['slug'], 'realizacja' );
	$r_postarr  = [
		'post_type'    => 'realizacja',
		'post_status'  => 'publish',
		'post_name'    => $r_data['slug'],
		'post_title'   => $r_data['title'],
		'post_excerpt' => $r_data['excerpt'],
		'post_content' => $content,
	];

	if ( $existing_r ) {
		$r_postarr['ID'] = $existing_r->ID;
		$r_id            = (int) wp_update_post( $r_postarr );
	} else {
		$r_id = (int) wp_insert_post( $r_postarr );
	}

	if ( $r_id > 0 ) {
		if ( isset( $media_ids[ $r_data['thumb_key'] ] ) ) {
			set_post_thumbnail( $r_id, $media_ids[ $r_data['thumb_key'] ] );
		}
		update_post_meta( $r_id, '_mv_related_product_skus', $r_data['product_skus'] ?? [] );
		update_post_meta( $r_id, '_mv_configurator_preset', $r_data['configurator_preset'] ?? [] );
		foreach ( $r_data['fields'] as $fk => $fv ) {
			if ( function_exists( 'update_field' ) ) {
				update_field( $fk, $fv, $r_id );
			}
			update_post_meta( $r_id, $fk, $fv );
		}
	}
}

// 11. Create or update 2 Saturday workshop editions idempotently by slug.
$next_workshop_saturday = static function ( int $min_days_ahead ): string {
	$dt = new DateTimeImmutable( 'today', new DateTimeZone( 'Europe/Warsaw' ) );
	$dt = $dt->modify( '+' . $min_days_ahead . ' days' );
	while ( 6 !== (int) $dt->format( 'N' ) ) {
		$dt = $dt->modify( '+1 day' );
	}
	return $dt->format( 'Y-m-d' );
};

$saturday_1 = $next_workshop_saturday( 14 );
$saturday_dt = new DateTimeImmutable( $saturday_1, new DateTimeZone( 'Europe/Warsaw' ) );

$workshops_spec = [
	[
		'slug'         => 'warsztat-budowy-kampera-krakow-1',
		'title'        => 'Warsztat budowy kampera od podstaw (edycja 1)',
		'rolling_slot' => 0,
		'date'         => $saturday_1,
		'hours'        => '09:00–17:00',
		'city'         => 'Kraków',
		'address'      => 'ul. Przykładowa 12, 30-001 Kraków',
		'capacity'     => 6,
		'price'        => 690,
	],
	[
		'slug'         => 'warsztat-budowy-kampera-krakow-2',
		'title'        => 'Warsztat budowy kampera od podstaw (edycja 2)',
		'rolling_slot' => 1,
		'date'         => $saturday_dt->modify( '+14 days' )->format( 'Y-m-d' ),
		'hours'        => '09:00–17:00',
		'city'         => 'Kraków',
		'address'      => 'ul. Przykładowa 12, 30-001 Kraków',
		'capacity'     => 4,
		'price'        => 690,
	],
	[
		'slug'         => 'warsztat-budowy-kampera-krakow-3',
		'title'        => 'Warsztat budowy kampera od podstaw (edycja 3)',
		'rolling_slot' => 2,
		'date'         => $saturday_dt->modify( '+28 days' )->format( 'Y-m-d' ),
		'hours'        => '09:00–17:00',
		'city'         => 'Kraków',
		'address'      => 'ul. Przykładowa 12, 30-001 Kraków',
		'capacity'     => 6,
		'price'        => 690,
	],
	[
		'slug'         => 'warsztat-budowy-kampera-krakow-4',
		'title'        => 'Warsztat budowy kampera od podstaw (edycja 4)',
		'rolling_slot' => 3,
		'date'         => $saturday_dt->modify( '+42 days' )->format( 'Y-m-d' ),
		'hours'        => '09:00–17:00',
		'city'         => 'Kraków',
		'address'      => 'ul. Przykładowa 12, 30-001 Kraków',
		'capacity'     => 6,
		'price'        => 690,
	],
];

$workshop_ids = [];
foreach ( $workshops_spec as $w_data ) {
	$existing_w = $find_post_by_slug( $w_data['slug'], 'moduvan_workshop' );
	$w_postarr  = [
		'post_type'    => 'moduvan_workshop',
		'post_status'  => 'publish',
		'post_name'    => $w_data['slug'],
		'post_title'   => $w_data['title'],
		'post_content' => 'Jednodniowe zajęcia praktyczne w pracowni ModuVan.',
	];

	if ( $existing_w ) {
		$w_postarr['ID'] = $existing_w->ID;
		$w_id            = (int) wp_update_post( $w_postarr );
	} else {
		$w_id = (int) wp_insert_post( $w_postarr );
	}

	if ( $w_id > 0 ) {
		$workshop_ids[ $w_data['slug'] ] = $w_id;
		update_post_meta( $w_id, '_mv_workshop_rolling_slot', (string) $w_data['rolling_slot'] );
		update_post_meta( $w_id, '_mv_workshop_date', $w_data['date'] );
		update_post_meta( $w_id, '_mv_workshop_hours', $w_data['hours'] );
		update_post_meta( $w_id, '_mv_workshop_city', $w_data['city'] );
		update_post_meta( $w_id, '_mv_workshop_address', $w_data['address'] );
		update_post_meta( $w_id, '_mv_workshop_capacity', $w_data['capacity'] );
		update_post_meta( $w_id, '_mv_workshop_price', $w_data['price'] );
	}
}

// 11b. Seed realistic partial workshop occupancy idempotently by _moduvan_seed_booking_key.
$demo_bookings_spec = [
	'demo-ws-seed-1' => [
		'workshop_slug' => 'warsztat-budowy-kampera-krakow-1',
		'seats'         => 4, // leaves 2 / 6
	],
	'demo-ws-seed-2' => [
		'workshop_slug' => 'warsztat-budowy-kampera-krakow-2',
		'seats'         => 3, // leaves 1 / 4
	],
	'demo-ws-seed-3' => [
		'workshop_slug' => 'warsztat-budowy-kampera-krakow-3',
		'seats'         => 2, // leaves 4 / 6
	],
];

foreach ( $demo_bookings_spec as $seed_key => $b_spec ) {
	$wid = (int) ( $workshop_ids[ $b_spec['workshop_slug'] ] ?? 0 );
	if ( $wid <= 0 ) {
		continue;
	}

	$existing_b = get_posts(
		[
			'post_type'      => 'moduvan_booking',
			'post_status'    => [ 'private', 'publish' ],
			'posts_per_page' => 1,
			'meta_key'       => '_moduvan_seed_booking_key',
			'meta_value'     => $seed_key,
		]
	);

	$seats = (int) $b_spec['seats'];
	if ( ! empty( $existing_b ) ) {
		$bid = (int) $existing_b[0]->ID;
	} else {
		$bid = (int) wp_insert_post(
			[
				'post_type'   => 'moduvan_booking',
				'post_status' => 'private',
				'post_title'  => sprintf( 'Warsztat #%d: Zgłoszenie demonstracyjne (%d os.)', $wid, $seats ),
			]
		);
	}

	if ( $bid > 0 ) {
		update_post_meta( $bid, '_moduvan_seed_booking_key', $seed_key );
		update_post_meta( $bid, '_mv_booking_type', 'workshop' );
		update_post_meta( $bid, '_mv_workshop_id', (string) $wid );
		update_post_meta( $bid, '_mv_seats', $seats );
		update_post_meta( $bid, '_mv_price_to_pay', $seats * 690 );
		update_post_meta( $bid, '_mv_client_name', 'Zgłoszenie demonstracyjne' );
		update_post_meta( $bid, '_mv_client_email', 'demo@moduvan.local' );
	}
}

// 12. Seed demo workshop voucher code idempotently (never resetting redeemed state).
$demo_vouchers = get_option( 'moduvan_demo_vouchers', [] );
$demo_vouchers = is_array( $demo_vouchers ) ? $demo_vouchers : [];
if ( ! in_array( 'MV-VCH-DEMO2026', $demo_vouchers, true ) ) {
	$demo_vouchers[] = 'MV-VCH-DEMO2026';
	update_option( 'moduvan_demo_vouchers', $demo_vouchers, false );
}

// 12b. Seed 7 idempotent showcase product reviews keyed by _moduvan_seed_review_key.
$demo_reviews = [
	[
		'key'     => 'demo-rev-1',
		'sku'     => 'MV-CONFIG-SET',
		'author'  => 'Marek W., Trafic L1',
		'email'   => 'marek.w@moduvan.local',
		'rating'  => 5,
		'days'    => 18,
		'content' => 'W konfiguratorze chciałem wcisnąć pełną kuchnię i składany blat do Trafika L1, ale wyskoczyła kolizja. Zmieniłem szafkę na kompaktową i po dostawie wszystko normalnie siadło na fabrycznych kotwach M8, bez przeróbek.',
	],
	[
		'key'     => 'demo-rev-2',
		'sku'     => 'MV-CONFIG-SET',
		'author'  => 'Karolina N., Ducato L2H2',
		'email'   => 'karolina.n@moduvan.local',
		'rating'  => 5,
		'days'    => 9,
		'content' => 'Wzięliśmy L2H2 w antracytowym HPL i pakiet 12V. Paleta przyszła dobrze zabezpieczona, nic nie brakowało. We dwójkę skręciliśmy wszystko w jedną sobotę, chociaż z poziomowaniem podłogi trochę się zeszło.',
	],
	[
		'key'     => 'demo-rev-3',
		'sku'     => 'MV-MOD-KITCHEN-COMP',
		'author'  => 'Paweł D., Transporter T6',
		'email'   => 'pawel.d@moduvan.local',
		'rating'  => 5,
		'days'    => 14,
		'content' => 'Pojechaliśmy z nią w Bieszczady i na szutrze nic nie tłucze. Najbardziej bałem się, że szuflady wyskoczą na zakrętach, ale zatrzaski trzymają mocno.',
	],
	[
		'key'     => 'demo-rev-4',
		'sku'     => 'MV-MATTRESS-VAR',
		'author'  => 'Anna B., Boxer L2H2',
		'email'   => 'anna.b@moduvan.local',
		'rating'  => 4,
		'days'    => 12,
		'content' => 'Materac jest twardszy niż myślałam, ale po kilku nocach dobrze się śpi i w ogóle nie czuć łączeń pod spodem. Gwiazdkę odejmuję za czas oczekiwania, na zielony pokrowiec czekaliśmy prawie tydzień dłużej niż podano.',
	],
	[
		'key'     => 'demo-rev-5',
		'sku'     => 'MV-INSUL-MAT',
		'author'  => 'Łukasz S., Sprinter L2H2',
		'email'   => 'lukasz.s@moduvan.local',
		'rating'  => 5,
		'days'    => 11,
		'content' => 'Wpisałem metraż ścian i dachu Sprintera w kalkulator i zamówiłem tyle paczek, ile pokazał. Został mi mały kawałek na docinki, więc wyliczenie trafione. Klej trzyma jak szalony, tylko trzeba dobrze odtłuścić blachę i nie pomylić się przy pierwszym przyłożeniu.',
	],
	[
		'key'     => 'demo-rev-6',
		'sku'     => 'MV-POWER-12V',
		'author'  => 'Michał R., DIY L1',
		'email'   => 'michal.r@moduvan.local',
		'rating'  => 5,
		'days'    => 6,
		'content' => 'Nie chciało mi się ciągnąć instalacji przez całego busa, więc ta skrzynka oszczędziła mi masę roboty. Lodówka kompresorowa chodzi trzecią dobę na jednym ładowaniu, a przez USB-C normalnie ładuję laptopa do pracy.',
	],
	[
		'key'     => 'demo-rev-7',
		'sku'     => 'MV-VOUCHER-WORKSHOP',
		'author'  => 'Natalia P.',
		'email'   => 'natalia.p@moduvan.local',
		'rating'  => 5,
		'days'    => 4,
		'content' => 'Kupiłam mężowi na urodziny, bo od roku planuje przerobić busa. Kod przyszedł mailem zaraz po płatności, a termin na sobotę w Krakowie wybrał sobie sam w dwie minuty.',
	],
];

$reviewed_product_ids = [];
foreach ( $demo_reviews as $rev ) {
	$prod_id = wc_get_product_id_by_sku( $rev['sku'] );
	if ( $prod_id <= 0 ) {
		continue;
	}

	$existing_rev_ids = get_comments(
		[
			'meta_key'   => '_moduvan_seed_review_key',
			'meta_value' => $rev['key'],
			'status'     => 'any',
			'type'       => 'review',
			'number'     => 1,
			'fields'     => 'ids',
		]
	);

	$rev_ts   = gmdate( 'Y-m-d H:i:s', time() - ( (int) $rev['days'] * 86400 ) );
	$rev_data = [
		'comment_post_ID'      => $prod_id,
		'comment_author'       => $rev['author'],
		'comment_author_email' => $rev['email'],
		'comment_author_url'   => '',
		'comment_content'      => $rev['content'],
		'comment_type'         => 'review',
		'comment_parent'       => 0,
		'user_id'              => 0,
		'comment_date'         => get_date_from_gmt( $rev_ts ),
		'comment_date_gmt'     => $rev_ts,
		'comment_approved'     => 1,
	];

	if ( ! empty( $existing_rev_ids ) ) {
		$rev_id                    = (int) $existing_rev_ids[0];
		$rev_data['comment_ID']    = $rev_id;
		wp_update_comment( $rev_data );
	} else {
		$rev_id = (int) wp_insert_comment( $rev_data );
	}

	if ( $rev_id > 0 ) {
		update_comment_meta( $rev_id, '_moduvan_seed_review_key', $rev['key'] );
		update_comment_meta( $rev_id, 'rating', (int) $rev['rating'] );
		update_comment_meta( $rev_id, 'verified', 0 );
		$reviewed_product_ids[ $prod_id ] = true;
	}
}

foreach ( array_keys( $reviewed_product_ids ) as $rev_prod_id ) {
	if ( class_exists( 'WC_Comments' ) ) {
		WC_Comments::clear_transients( (int) $rev_prod_id );
	}
}

echo "[moduvan-seed] Summary: " . wp_json_encode( $summary ) . PHP_EOL;
