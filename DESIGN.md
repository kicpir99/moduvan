# ModuVan — Design System (`Dark-Anchored Nordic Overland`)

**Kierunek:** Hybryda A+B (*Pracownia Techniczna / Nordic Overland* z grafitową ramą marki i ciepłym kamieniem dla stref zakupowych i roboczych).  
**Wrażenie docelowe (pierwsze 3 sekundy):** *Poważna, realna polska pracownia rzemieślnicza z nowoczesnym zapleczem 3D i e-commerce.*

---

## 1. Architektura stref: Ciemna rama marki vs. Jasne strefy robocze

- **Ciemna rama wizerunkowa (`#141917` / `#1D2320` / `#222926`):**
  - Przyklejony nagłówek główny (`.site-header-row-container-inner`)
  - Dzielone pełnoszerokościowe Hero na stronie głównej (`.mv-hero-band`)
  - Scena studyjna 3D w konfiguratorze (`.mv-stage` z tłem `#222926` i światłem kontrowym)
  - Sekcja procesu produkcyjnego w pracowni CNC (`.mv-craft-band`)
  - 3-kolumnowa stopka serwisu (`.mv-footer`)
- **Jasne strefy robocze (`#EFECE4` tło strony, `#FAF8F4` karty i panele):**
  - Asymetryczna sekcja ofertowa (`.mv-bento`), realizacje i FAQ na `/`
  - Panel wyboru modułów po prawej stronie konfiguratora 3D oraz widok Plan 2D
  - Sklep WooCommerce, karta produktu, koszyk, klasyczna kasa Stripe, kalkulator `m²`, B2B, rezerwacje, mapa Leaflet i `/kontakt/`

---

## 2. Paleta barw i kontrast WCAG

| Rola | Token CSS | Hex | Zastosowanie i kontrast |
| :--- | :--- | :--- | :--- |
| **Tło robocze (Kamień)** | `--mv-bg` | `#EFECE4` | Główne tło strony i stref e-commerce |
| **Powierzchnia kart (Alabaster)** | `--mv-surface` | `#FAF8F4` | Karty produktów, formularze, panel konfiguratora (bez sterylnej bieli `#FFFFFF`) |
| **Powierzchnia wyciszona** | `--mv-surface-muted` | `#E5DFD2` | Tła pasków pomocniczych i grupowania na jasnym |
| **Obramowanie (Jasne)** | `--mv-border` | `#D5CEBF` | Linie siatki, obrysy kart i pól formularzy |
| **Grafit (Rama marki)** | `--mv-dark` | `#141917` | Nagłówek, Hero, pas CNC, stopka, główny tekst na jasnym |
| **Grafit podniesiony** | `--mv-dark-elevated` | `#1D2320` | Ramki, karty i paski wewnątrz ciemnych sekcji |
| **Scena studyjna 3D** | `--mv-stage-3d` | `#222926` | Tło canvasa Three.js (wyraźne odcięcie od HPL i sklejki) |
| **Miedź CTA (Jasne sekcje)** | `--mv-copper` | `#A64A20` | Przyciski główne na `#EFECE4`/`#FAF8F4` z białym tekstem (`#FFFFFF`, kontrast **5,47:1**) |
| **Miedź CTA Hover (Jasne)** | `--mv-copper-hover` | `#8C3D19` | Stan hover głównych przycisków na jasnym |
| **Miedź CTA (Ciemne sekcje)** | `--mv-copper-light` | `#E99559` | Przyciski główne na `#141917`/`#1D2320` z tekstem `#141917` (kontrast **7,54:1**) |
| **Miedź CTA Hover (Ciemne)** | `--mv-copper-light-hover` | `#F2A872` | Stan hover przycisków na ciemnym |
| **Sklejka brzozowa** | `--mv-plywood` | `#D6B98C` | Numeracja kroków, akcent logo, materiał w 3D |
| **Zieleń sosnowa** | `--mv-pine` | `#1D3B2E` | Statusy poprawności / brak kolizji na jasnych tłach |
| **Błąd / Kolizja** | `--mv-danger` | `#B8322A` / `#FF6B6B` | `#B8322A` na jasnym, `#FF6B6B` / `#D9534F` w scenie 3D |
| **Tekst podstawowy / wyciszony** | `--mv-ink` / `--mv-ink-muted` | `#141917` / `#46504B` | Na ciemnym odpowiednio `#F2EFE9` i `#B7C1BC` |

Nadpisanie zmiennych Kadence (`--global-palette1`..`9` w `moduvan-child/style.css`) gwarantuje **zero** wycieku domyślnego niebieskiego (`#2B6CB0`) z Kadence/WooCommerce.

---

## 3. Typografia (Google Fonts `latin-ext`)

URL ładowania:
`https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500;12..96,600;12..96,700&family=JetBrains+Mono:wght@400;500;600&family=Source+Sans+3:wght@400;500;600;700&display=swap`

- **Display / Nagłówki (`h1`–`h4`, logo):** `'Bricolage Grotesque', system-ui, sans-serif` (wagi `500`, `600`, `700`).
- **Treść / UI / Nawigacja / Formularze:** `'Source Sans 3', system-ui, sans-serif` (wagi `400`, `500`, `600`, `700`).
- **Dane techniczne / Ceny / Wymiary / Wagi / SKU:** `'JetBrains Mono', monospace` z `font-variant-numeric: tabular-nums`.

---

## 4. Zasady kompozycji i mikro-interakcji

1. **Dzielone Hero na `#141917` (bez przygaszania fotografii):** lewa kolumna (~44%) to specyfikacja mono + `H1` + przycisk `#E99559` *Skonfiguruj zabudowę* i ghost *Przejdź do sklepu*; prawa kolumna (~56%) to pełnej jasności zdjęcie sklejki `realizacja-l1-sklejka.webp` bez ciemnego filtra na powierzchni drewna. Na mobile tekst i CTA są nad zdjęciem.
2. **Subtelny `Koszyk` w nagłówku:** wykończony delikatnym obrysem `rgba(255,255,255,0.24)` bez miedzianego wypełnienia, aby nie konkurował z głównym wejściem do konfiguratora. Licznik sztuk rozświetla się miedzianym `#E99559` dopiero przy `has-items`.
3. **Asymetryczne bento zamiast 3 równych kafelków z ikonkami:** wyróżniona duża karta Konfiguratora 3D ze zdjęciem `L2` obok stosu kart Sklepu i Warsztatów — z uniesieniem karty i odsłonięciem strzałki akcji przy najechaniu.
4. **Doświetlona ciemna scena 3D:** tło `#222926`, światło kluczowe + wypełniające + tylne światło kontrowe (`#F5E2C8`) oraz jasne krawędzie `#A8B3AD` dla wariantu `hpl_graphite`, aby bryły i odstępy laminatu HPL były wyraźnie widoczne.
5. **Ruch „wyważony i wyczuwalny”:** płynny akordeon FAQ oparty o `grid-template-rows: 0fr -> 1fr`, płynne wejścia sekcji przez `IntersectionObserver`, błysk przy przeliczeniu ceny oraz pełna obsługa `@media (prefers-reduced-motion: reduce)`.
