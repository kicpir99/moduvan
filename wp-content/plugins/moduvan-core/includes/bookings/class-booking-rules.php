<?php
/**
 * Pure domain rules for measurement slot booking, workshop capacity, and voucher redemption.
 *
 * @package ModuVanCore
 */

declare(strict_types=1);

namespace ModuVanCore\Bookings;

use DateTimeImmutable;
use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates measurement booking slots and workshop registrations.
 */
final class Booking_Rules {

	public const ALLOWED_SLOTS  = [ '09:00', '11:00', '13:30', '15:30' ];
	public const MAX_DAYS_AHEAD = 60;

	/**
	 * Validate a measurement appointment date and time against schedule, Europe/Warsaw time, and existing bookings.
	 *
	 * @param array<int, string> $booked_keys List of already booked "YYYY-MM-DD|HH:MM" keys.
	 * @return array<string, mixed>
	 */
	public static function validate_measurement_slot(
		string $date,
		string $time,
		array $booked_keys = [],
		?string $today = null,
		?string $now_time = null
	): array {
		$tz = new DateTimeZone( 'Europe/Warsaw' );
		$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', trim( $date ), $tz );
		if ( false === $dt || $dt->format( 'Y-m-d' ) !== trim( $date ) ) {
			return self::error( 422, 'invalid_date', 'Podaj poprawną datę pomiaru w formacie RRRR-MM-DD.' );
		}

		$now_warsaw = new DateTimeImmutable( 'now', $tz );
		$today_str  = $today ?? $now_warsaw->format( 'Y-m-d' );
		$today_dt   = DateTimeImmutable::createFromFormat( '!Y-m-d', $today_str, $tz );
		if ( false === $today_dt ) {
			$today_dt = new DateTimeImmutable( 'today', $tz );
		}

		if ( $dt < $today_dt ) {
			return self::error( 422, 'past_date', 'Nie można zarezerwować terminu w przeszłości.' );
		}

		$max_dt = $today_dt->modify( '+' . self::MAX_DAYS_AHEAD . ' days' );
		if ( $dt > $max_dt ) {
			return self::error( 422, 'date_too_far', 'Rezerwacje pomiarów przyjmujemy na maksymalnie 60 dni naprzód.' );
		}

		$day_of_week = (int) $dt->format( 'N' );
		if ( $day_of_week >= 6 ) {
			return self::error( 422, 'weekend_not_available', 'Pomiary wykonujemy od poniedziałku do piątku.' );
		}

		$clean_time = trim( $time );
		if ( ! in_array( $clean_time, self::ALLOWED_SLOTS, true ) ) {
			return self::error( 422, 'invalid_slot', 'Wybrana godzina nie jest dostępna w harmonogramie pracowni.' );
		}

		$slot_dt = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $dt->format( 'Y-m-d' ) . ' ' . $clean_time, $tz );
		if ( null === $today && null === $now_time ) {
			$now_dt = $now_warsaw;
		} elseif ( null !== $now_time ) {
			$now_dt = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $today_str . ' ' . trim( $now_time ), $tz ) ?: $today_dt;
		} else {
			$now_dt = $today_dt;
		}

		if ( false !== $slot_dt && $slot_dt <= $now_dt ) {
			return self::error( 422, 'past_slot', 'Ta godzina pomiaru już minęła. Wybierz późniejszą godzinę lub inny dzień.' );
		}

		$slot_key = $dt->format( 'Y-m-d' ) . '|' . $clean_time;
		if ( in_array( $slot_key, $booked_keys, true ) ) {
			return self::error( 409, 'slot_already_booked', 'Ten termin pomiaru został już zarezerwowany. Wybierz inną godzinę.' );
		}

		return [
			'valid'       => true,
			'http_status' => 200,
			'code'        => 'ok',
			'date'        => $dt->format( 'Y-m-d' ),
			'time'        => $clean_time,
			'slot_key'    => $slot_key,
			'message'     => 'Termin dostępny.',
		];
	}

	/**
	 * Evaluate workshop registration capacity and optional voucher discount (1 voucher = 1 seat).
	 *
	 * @param array{exists:bool, used:bool}|null $voucher_state Voucher lookup state or null.
	 * @return array<string, mixed>
	 */
	public static function evaluate_workshop_registration(
		int $capacity,
		int $seats_taken,
		int $requested_seats,
		float $seat_price,
		?array $voucher_state = null
	): array {
		if ( $requested_seats < 1 || $requested_seats > 4 ) {
			return self::error( 422, 'invalid_seats', 'Możesz zarezerwować od 1 do 4 miejsc w jednym zgłoszeniu.' );
		}

		$seats_left = max( 0, $capacity - $seats_taken );
		if ( $requested_seats > $seats_left ) {
			return self::error(
				409,
				'workshop_full',
				sprintf( 'Brak wystarczającej liczby miejsc (pozostało: %d).', $seats_left )
			);
		}

		$voucher_applied = false;
		$paid_seats      = $requested_seats;

		if ( null !== $voucher_state ) {
			if ( empty( $voucher_state['exists'] ) ) {
				return self::error( 422, 'invalid_voucher', 'Podany kod vouchera nie istnieje.' );
			}
			if ( ! empty( $voucher_state['used'] ) ) {
				return self::error( 422, 'voucher_already_used', 'Ten voucher został już wykorzystany.' );
			}
			$voucher_applied = true;
			$paid_seats      = max( 0, $requested_seats - 1 );
		}

		$price_to_pay     = round( $paid_seats * max( 0.0, $seat_price ), 2 );
		$seats_left_after = $seats_left - $requested_seats;

		return [
			'valid'            => true,
			'http_status'      => 200,
			'code'             => 'ok',
			'requested_seats'  => $requested_seats,
			'seats_left_after' => $seats_left_after,
			'voucher_applied'  => $voucher_applied,
			'price_to_pay'     => $price_to_pay,
			'message'          => 'Zgłoszenie zweryfikowane.',
		];
	}

	public static function is_workshop_date_open( string $iso_date, ?string $today = null ): bool {
		$trimmed = trim( $iso_date );
		$dt      = DateTimeImmutable::createFromFormat( 'Y-m-d', $trimmed );
		if ( false === $dt || $dt->format( 'Y-m-d' ) !== $trimmed ) {
			return false;
		}

		$today_str = $today ?? ( new DateTimeImmutable( 'today', new DateTimeZone( 'Europe/Warsaw' ) ) )->format( 'Y-m-d' );
		$today_dt  = DateTimeImmutable::createFromFormat( 'Y-m-d', $today_str );
		if ( false === $today_dt ) {
			$today_dt = new DateTimeImmutable( 'today', new DateTimeZone( 'Europe/Warsaw' ) );
		}

		return $dt >= $today_dt;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function error( int $http_status, string $code, string $message ): array {
		return [
			'valid'       => false,
			'http_status' => $http_status,
			'code'        => $code,
			'message'     => $message,
		];
	}
}
