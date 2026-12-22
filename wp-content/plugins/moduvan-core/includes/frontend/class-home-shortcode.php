<?php
/**
 * Homepage shortcode [moduvan_home] implementing Hybrid A+B ("Dark-Anchored Nordic Overland").
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Frontend;

use ModuVanCore\Configurator\Configurator_Engine;
use ModuVanCore\Projects\Realizacja_Cpt;
use ModuVanCore\Seo\Schema_Markup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the ModuVan homepage: full-bleed split graphite hero, asymmetric bento,
 * dark CNC craftsmanship band, realizacje preview, reviews, and smooth FAQ accordion.
 */
final class Home_Shortcode {

	public function register(): void {
		add_shortcode( 'moduvan_home', [ $this, 'render_shortcode' ] );
	}

	public function render_shortcode(): string {
		$hero_img     = MODUVAN_CORE_URL . 'assets/images/realizacja-l1-sklejka.webp';
		$bento_img    = MODUVAN_CORE_URL . 'assets/images/realizacja-l2-hpl.webp';
		$workshop_img = MODUVAN_CORE_URL . 'assets/images/warsztat-pracownia.webp';
		$projects     = array_slice( Realizacja_Cpt::get_all_projects(), 0, 3 );
		$faqs         = Schema_Markup::get_default_faqs();
		$conf_url     = home_url( '/konfigurator/' );
		$shop_url     = home_url( '/sklep/' );
		$workshop_url = home_url( '/warsztaty/' );
		$booking_url  = home_url( '/rezerwacja/' );
		$proj_url     = home_url( '/realizacje/' );
		$b2b_url         = home_url( '/wycena-b2b/' );
		$min_price       = ( new Configurator_Engine() )->get_minimum_valid_price();
		$min_price_label = number_format( $min_price, 0, ',', ' ' ) . ' zł';

		ob_start();
		?>
		<div class="mv-home" data-mv-home>
			<section class="mv-hero-band" aria-labelledby="mv-hero-title">
				<div class="mv-hero-split">
					<div class="mv-hero-split__copy">
						<p class="mv-hero-split__spec mv-mono">Zabudowy do vanów L1 i L2H2 · Sklejka 15 mm CNC</p>
						<h1 id="mv-hero-title" class="mv-hero-split__title">Modułowe zabudowy kamperów ze sklejki</h1>
						<p class="mv-hero-split__lead">
							Gotowe moduły do samodzielnego montażu na fabrycznych kotwach oraz zabudowy pod indywidualny pomiar vana. Dobierz układ w konfiguratorze 3D od <span class="mv-mono"><?php echo esc_html( $min_price_label ); ?></span> brutto.
						</p>
						<div class="mv-hero-split__actions">
							<a class="mv-btn mv-btn--copper-dark" href="<?php echo esc_url( $conf_url ); ?>">Skonfiguruj zabudowę</a>
							<a class="mv-btn mv-btn--ghost-dark" href="<?php echo esc_url( $shop_url ); ?>">Przejdź do sklepu</a>
						</div>
					</div>
					<div class="mv-hero-split__media">
						<img src="<?php echo esc_url( $hero_img ); ?>" alt="Wnętrze kompaktowego kampera L1 z zabudową z naturalnej sklejki brzozowej w naturalnym świetle" width="1280" height="720">
					</div>
				</div>
			</section>

			<section class="mv-home-section" aria-labelledby="mv-paths-heading" data-mv-reveal>
				<div class="mv-home-section__head">
					<h2 id="mv-paths-heading">System modułowy i pracownia w jednym miejscu</h2>
				</div>

				<div class="mv-bento">
					<article class="mv-bento__featured" data-mv-reveal>
						<div class="mv-bento__media">
							<img src="<?php echo esc_url( $bento_img ); ?>" alt="Zabudowa kuchenna L2 wykończona laminatem HPL i naturalną sklejką" width="1280" height="720" loading="lazy">
						</div>
						<div class="mv-bento__body">
							<span class="mv-bento__spec mv-mono">L1 / L2 · Kontrola kolizji · Eksport PDF</span>
							<h3>Konfigurator 3D i wyceny B2B</h3>
							<p>Sprawdź w czasie rzeczywistym, czy wybrane łóżko, szafka kuchenna i blat mieszczą się w przestrzeni ładunkowej bez kolizji, pobierz wycenę PDF albo wyślij zapytanie flotowe.</p>
							<div class="mv-bento__actions">
								<a class="mv-btn mv-btn--primary mv-btn--sm" href="<?php echo esc_url( $conf_url ); ?>">Otwórz konfigurator 3D</a>
								<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $b2b_url ); ?>">Wycena B2B i floty</a>
							</div>
						</div>
					</article>

					<div class="mv-bento__stack">
						<article class="mv-bento__card" data-mv-reveal>
							<span class="mv-bento__spec mv-mono">Kalkulator maty w m² · Moduły DIY · Paleta / Kurier</span>
							<h3>Sklep z gotowymi modułami i matami</h3>
							<p>Zamów pojedyncze komponenty, materace L1/L2, uchwyty do szyn podłogowych oraz maty izolacyjne przeliczane z metrów kwadratowych na pełne paczki.</p>
							<div class="mv-bento__actions">
								<a class="mv-bento__reveal-link" href="<?php echo esc_url( $shop_url ); ?>">Przejdź do sklepu <span aria-hidden="true">&rarr;</span></a>
							</div>
						</article>

						<article class="mv-bento__card" data-mv-reveal>
							<span class="mv-bento__spec mv-mono">Pomiar laserowy · Limit miejsc · Vouchery</span>
							<h3>Warsztaty budowy kampera i pomiar</h3>
							<p>Zarezerwuj termin precyzyjnego pomiaru auta w dzień roboczy albo dołącz do praktycznych warsztatów montażowych w krakowskiej pracowni.</p>
							<div class="mv-bento__actions">
								<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $workshop_url ); ?>">Zapisz się na warsztat</a>
								<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $booking_url ); ?>">Zarezerwuj pomiar</a>
							</div>
						</article>
					</div>
				</div>
			</section>

			<?php if ( [] !== $projects ) : ?>
				<section class="mv-home-section" aria-labelledby="mv-projects-heading" data-mv-reveal>
					<div class="mv-home-section__head">
						<h2 id="mv-projects-heading">Ostatnie realizacje z pracowni</h2>
						<a class="mv-btn mv-btn--secondary mv-btn--sm" href="<?php echo esc_url( $proj_url ); ?>">Zobacz mapę realizacji</a>
					</div>
					<div class="mv-project-grid">
						<?php foreach ( $projects as $item ) : ?>
							<article class="mv-project-card" data-mv-reveal>
								<?php if ( '' !== $item['thumbnail'] ) : ?>
									<a class="mv-project-card__media" href="<?php echo esc_url( $item['permalink'] ); ?>">
										<img class="mv-project-card__img" src="<?php echo esc_url( $item['thumbnail'] ); ?>" alt="<?php echo esc_attr( $item['title'] ); ?>" loading="lazy">
										<?php if ( '' !== (string) ( $item['rozmiar'] ?? '' ) ) : ?>
											<span class="mv-project-card__badge mv-mono"><?php echo esc_html( (string) $item['rozmiar'] ); ?></span>
										<?php endif; ?>
									</a>
								<?php endif; ?>
								<div class="mv-project-card__body">
									<h3><a href="<?php echo esc_url( $item['permalink'] ); ?>"><?php echo esc_html( $item['title'] ); ?></a></h3>
									<p class="mv-project-card__meta mv-mono">
										<span><?php echo esc_html( $item['miasto'] ); ?></span>
										<span><?php echo esc_html( $item['model_vana'] ); ?></span>
										<span><?php echo esc_html( number_format( (float) $item['powierzchnia_m2'], 1, ',', ' ' ) ); ?> m²</span>
										<span><?php echo esc_html( $item['czas_montazu'] ); ?></span>
									</p>
								</div>
							</article>
						<?php endforeach; ?>
					</div>
				</section>
			<?php endif; ?>

			<section class="mv-craft-band" aria-labelledby="mv-craft-heading" data-mv-reveal>
				<div class="mv-craft-band__inner">
					<div class="mv-craft-band__grid">
						<div class="mv-craft-band__copy">
							<h2 id="mv-craft-heading">Jak powstaje zabudowa w pracowni</h2>
							<p class="mv-craft-band__lead">Projektujemy każdy moduł pod fabryczne punkty kotwiczenia w podłodze furgonu, bez wiercenia karoserii i zbędnej masy własnej.</p>
							<ol class="mv-craft-steps">
								<li>
									<span class="mv-craft-steps__num mv-mono">01</span>
									<div>
										<strong>Pomiar przestrzeni L1 lub L2</strong>
										<p>Sprawdzamy rozstaw nadkoli i szerokość przejścia w przedziale ładunkowym przed cięciem płyt.</p>
									</div>
								</li>
								<li>
									<span class="mv-craft-steps__num mv-mono">02</span>
									<div>
										<strong>Frezowanie CNC ze sklejki i HPL</strong>
										<p>Tniemy sklejkę brzozową 15 mm oraz fronty pokryte laminatem HPL z krawędzią chroniącą przed wilgocią.</p>
									</div>
								</li>
								<li>
									<span class="mv-craft-steps__num mv-mono">03</span>
									<div>
										<strong>Montaż w jeden weekend</strong>
										<p>Gotowe skrzynie blokujesz śrubami w fabrycznych szynach albo montujesz z nami podczas warsztatów.</p>
									</div>
								</li>
							</ol>
						</div>
						<div class="mv-craft-band__media">
							<img src="<?php echo esc_url( $workshop_img ); ?>" alt="Stół warsztatowy i precyzyjna obróbka sklejki brzozowej w pracowni ModuVan" width="1200" height="800" loading="lazy">
						</div>
					</div>
				</div>
			</section>

			<section class="mv-home-section" aria-labelledby="mv-reviews-heading" data-mv-reveal>
				<h2 id="mv-reviews-heading">Opinie klientów</h2>
				<div class="mv-reviews-grid">
					<blockquote class="mv-review-card">
						<p>„Moduł łóżka wzdłużnego i kompaktowa szafka weszły do naszego T6.1 na fabryczne kotwy bez wiercenia podłogi. Montaż zamknęliśmy w jeden weekend.”</p>
						<footer>Tomasz K., Warszawa (VW Transporter L1)</footer>
					</blockquote>
					<blockquote class="mv-review-card">
						<p>„Wycena PDF z konfiguratora ułatwiła akceptację budżetu dla trzech aut serwisowo-wyprawowych, a laminat HPL bardzo dobrze znosi wilgoć.”</p>
						<footer>Karolina M., Kraków (Fiat Ducato L2H2)</footer>
					</blockquote>
				</div>
			</section>

			<section class="mv-home-section mv-home-section--faq" aria-labelledby="mv-faq-heading" data-mv-reveal>
				<h2 id="mv-faq-heading">Najczęstsze pytania</h2>
				<div class="mv-faq-list">
					<?php foreach ( $faqs as $faq ) : ?>
						<details class="mv-faq-item" data-mv-faq-details>
							<summary class="mv-faq-trigger">
								<span><?php echo esc_html( $faq['question'] ); ?></span>
								<svg class="mv-faq-trigger__icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path class="mv-faq-plus-v" d="M12 5v14"/><path d="M5 12h14"/></svg>
							</summary>
							<div class="mv-faq-panel">
								<p><?php echo esc_html( $faq['answer'] ); ?></p>
							</div>
						</details>
					<?php endforeach; ?>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
