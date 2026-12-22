<?php
/**
 * Lightweight zero-dependency PDF 1.4 generator for ModuVan configuration quotes.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Pdf;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders an official ModuVan PDF quote directly from a server-evaluated config.
 */
final class Quote_Pdf {

	/**
	 * Map Polish UTF-8 characters to custom single-byte codes declared in /Differences.
	 *
	 * @var array<string, int>
	 */
	private const PL_BYTE_MAP = [
		'ą' => 0x80,
		'ć' => 0x81,
		'ę' => 0x82,
		'ł' => 0x83,
		'ń' => 0x84,
		'ó' => 0x85,
		'ś' => 0x86,
		'ź' => 0x87,
		'ż' => 0x88,
		'Ą' => 0x89,
		'Ć' => 0x8A,
		'Ę' => 0x8B,
		'Ł' => 0x8C,
		'Ń' => 0x8D,
		'Ó' => 0x8E,
		'Ś' => 0x8F,
		'Ź' => 0x90,
		'Ż' => 0x91,
		'×' => 0x78,
		'—' => 0x2D,
		'–' => 0x2D,
	];

	/**
	 * Render binary PDF 1.4 document from server evaluation result.
	 *
	 * @param array<string, mixed> $evaluation Result from Configurator_Engine::evaluate().
	 */
	public static function render( array $evaluation ): string {
		$snapshot = is_array( $evaluation['snapshot'] ?? null ) ? $evaluation['snapshot'] : [];
		$van      = (string) ( $snapshot['van_label'] ?? ( $evaluation['canonical']['van_size'] ?? 'L1' ) );
		$finish   = (string) ( $snapshot['finish_label'] ?? '' );
		$weight   = (int) ( $snapshot['total_weight_kg'] ?? ( $evaluation['total_weight_kg'] ?? 0 ) );
		$total    = (int) ( $snapshot['total_price'] ?? ( $evaluation['total_price'] ?? 0 ) );
		$hash     = (string) ( $evaluation['config_hash'] ?? '' );
		$short_id = strtoupper( substr( $hash ?: 'DEMO0000', 0, 8 ) );
		$issued   = gmdate( 'd.m.Y' );
		$valid_to = gmdate( 'd.m.Y', time() + ( 14 * 86400 ) );

		$lines = [];
		// Header bar.
		$lines[] = '0.08 0.10 0.09 rg';
		$lines[] = '48 742 499 54 re f';
		$lines[] = '1 1 1 rg';
		$lines[] = self::text_cmd( 'F2', 18, 64, 768, 'ModuVan - Wycena zabudowy kampera' );
		$lines[] = self::text_cmd( 'F1', 10, 64, 752, "Numer referencyjny: MV-{$short_id}   |   Data: {$issued}   |   Ważność: {$valid_to}" );

		// Validity & pricing notice box.
		$lines[] = '0.94 0.92 0.89 rg';
		$lines[] = '48 706 499 24 re f';
		$lines[] = '0.20 0.24 0.22 rg';
		$lines[] = self::text_cmd( 'F1', 9, 58, 715, 'Wycena orientacyjna na podstawie konfiguratora 3D ModuVan (ceny brutto z VAT 23%, ważna 14 dni).' );

		// Configuration metadata.
		$lines[] = '0.12 0.14 0.13 rg';
		$lines[] = self::text_cmd( 'F2', 12, 48, 676, 'Parametry skonfigurowanej zabudowy' );
		$lines[] = self::text_cmd( 'F1', 10, 48, 656, 'Rozmiar pojazdu: ' . $van );
		$lines[] = self::text_cmd( 'F1', 10, 48, 640, 'Wykończenie: ' . $finish );
		$lines[] = self::text_cmd( 'F1', 10, 48, 624, 'Szacowana masa zabudowy: ' . $weight . ' kg' );

		// Breakdown table header.
		$lines[] = '0.85 0.82 0.77 RG 1 w';
		$lines[] = '48 598 m 547 598 l S';
		$lines[] = self::text_cmd( 'F2', 11, 48, 582, 'Pozycja wyceny' );
		$lines[] = self::text_cmd( 'F2', 11, 458, 582, 'Cena brutto' );
		$lines[] = '48 574 m 547 574 l S';

		$y         = 554;
		$breakdown = is_array( $evaluation['breakdown'] ?? null ) ? $evaluation['breakdown'] : [];
		foreach ( $breakdown as $row ) {
			$label     = (string) ( $row['label'] ?? '' );
			$price_str = number_format( (int) ( $row['price'] ?? 0 ), 0, ',', ' ' ) . ' PLN';
			$lines[]   = self::text_cmd( 'F1', 10, 48, $y, $label );
			$lines[]   = self::text_cmd( 'F1', 10, 458, $y, $price_str );
			$y        -= 20;
		}

		$lines[] = "48 {$y} m 547 {$y} l S";
		$y      -= 24;
		$total_s = number_format( $total, 0, ',', ' ' ) . ' PLN';
		$lines[] = self::text_cmd( 'F2', 13, 48, $y, 'Suma końcowa brutto:' );
		$lines[] = self::text_cmd( 'F2', 13, 458, $y, $total_s );

		// Footer.
		$lines[] = '0.35 0.38 0.36 rg';
		$lines[] = self::text_cmd( 'F1', 8.5, 48, 72, 'Kontrolny skrót konfiguracji (SHA-256): ' . $hash );
		$lines[] = self::text_cmd( 'F1', 8.5, 48, 58, 'Wycena wygenerowana po stronie serwera ModuVan. Ceny zawierają 23% VAT.' );

		$stream  = implode( "\n", $lines ) . "\n";
		$enc     = '<< /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences [ '
			. '128 /aogonek /cacute /eogonek /lslash /nacute /oacute /sacute /zacute /zdotaccent '
			. '/Aogonek /Cacute /Eogonek /Lslash /Nacute /Oacute /Sacute /Zacute /Zdotaccent ] >>';

		$objects = [
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>',
			4 => "<< /Length " . strlen( $stream ) . " >>\nstream\n{$stream}endstream",
			5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding {$enc} >>",
			6 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding {$enc} >>",
		];

		$pdf     = "%PDF-1.4\n";
		$offsets = [ 0 ];
		foreach ( $objects as $num => $body ) {
			$offsets[ $num ] = strlen( $pdf );
			$pdf            .= "{$num} 0 obj\n{$body}\nendobj\n";
		}

		$xref_offset = strlen( $pdf );
		$count       = count( $objects ) + 1;
		$pdf        .= "xref\n0 {$count}\n0000000000 65535 f \n";
		foreach ( $objects as $num => $_ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $num ] );
		}
		$pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref_offset}\n%%EOF\n";

		return $pdf;
	}

	private static function text_cmd( string $font, float $size, int $x, int $y, string $text ): string {
		$encoded = self::encode_pdf_text( $text );
		return sprintf( "BT /%s %.1F Tf %d %d Td (%s) Tj ET", $font, $size, $x, $y, $encoded );
	}

	private static function encode_pdf_text( string $utf8 ): string {
		$out   = '';
		$chars = preg_split( '//u', $utf8, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return '';
		}

		foreach ( $chars as $ch ) {
			if ( isset( self::PL_BYTE_MAP[ $ch ] ) ) {
				$out .= chr( self::PL_BYTE_MAP[ $ch ] );
			} elseif ( strlen( $ch ) === 1 ) {
				$byte = ord( $ch );
				if ( '\\' === $ch || '(' === $ch || ')' === $ch ) {
					$out .= '\\' . $ch;
				} elseif ( $byte >= 32 && $byte <= 126 ) {
					$out .= $ch;
				} else {
					$out .= '?';
				}
			} else {
				$out .= '?';
			}
		}

		return $out;
	}
}
