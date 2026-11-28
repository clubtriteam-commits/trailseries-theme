<?php
declare( strict_types=1 );
/**
 * Plausibility checks of one results table (owner rule 2026-11-28).
 *
 * The rule: the gap ("Изоставане") is measured from the finisher in place 1
 * (TSR_Renderer::winner_seconds()), never from the fastest time in the
 * table. A table where someone further down has a faster time than the
 * winner, or where times go backwards as places go up, is a protocol
 * problem (a runner in the wrong distance table, a typo, a DNF typed as a
 * time). Nothing here changes data: the same checks warn in the upload
 * preview before publishing and list old tables in an audit, and a person
 * decides.
 *
 * @package trailseries-results
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TSR_Result_Checks {

	/** Pace limits, min/km: faster or slower than this is not a trail race time. */
	public const PACE_MIN = 2.75;
	public const PACE_MAX = 20.0;

	/** Times going backwards by this many seconds or less are timing noise (chip vs gun), not reported. */
	public const ORDER_TOLERANCE = 5;

	private function __construct() {}

	/**
	 * Problems in one table, worst first.
	 *
	 * @param float|null $km Race distance; null = unknown (no pace check).
	 * @return list<array{type:string, place:?int, name:string, text:string}>
	 */
	public static function check( TSR_Result_Set $set, ?float $km = null ): array {
		$out     = array();
		$winner  = TSR_Renderer::winner_seconds( $set );
		$placed  = array(); // finishers with a place and a time, by place
		$has_one = false;
		foreach ( $set->rows() as $row ) {
			$name = trim( $row->first_name . ' ' . $row->last_name );
			$fin  = TSR_Status::Finished === $row->status;
			if ( $fin && 1 === $row->place ) {
				$has_one = true;
			}
			if ( $fin && preg_match( '/^0{1,3}:00:00$/', $row->finish_time ) ) {
				$out[] = array( 'type' => 'zero', 'place' => $row->place, 'name' => $name, 'text' => sprintf( 'Място %s, %s: финиш с време 0:00:00 (вероятно DNF).', $row->place ?? '-', $name ) );
				continue;
			}
			$sec = TSR_Renderer::seconds( $row );
			if ( null === $sec ) {
				continue;
			}
			if ( null !== $winner && $sec < $winner && 1 !== $row->place ) {
				$out[] = array( 'type' => 'faster', 'place' => $row->place, 'name' => $name, 'text' => sprintf( 'Място %s, %s: време %s е по-бързо от победителя (%s). Вероятно е от друга дистанция или е грешка в протокола.', $row->place ?? '-', $name, $row->finish_time, self::clock( $winner ) ) );
			}
			if ( null !== $km && $km > 0 ) {
				$pace = $sec / 60 / $km;
				if ( $pace < self::PACE_MIN || $pace > self::PACE_MAX ) {
					$out[] = array( 'type' => 'pace', 'place' => $row->place, 'name' => $name, 'text' => sprintf( 'Място %s, %s: темпо %s мин/км за %s км е неправдоподобно.', $row->place ?? '-', $name, self::pace( $pace ), rtrim( rtrim( number_format( $km, 2, '.', '' ), '0' ), '.' ) ) );
				}
			}
			if ( $fin && null !== $row->place ) {
				$placed[ $row->place ][] = array( $sec, $name );
			}
		}
		if ( ! $has_one && array() !== $placed ) {
			array_unshift( $out, array( 'type' => 'no-winner', 'place' => null, 'name' => '', 'text' => 'Няма финиширал на 1-во място: изоставането се смята от най-високото място с време.' ) );
		}
		// Times going backwards: a place with a faster time than the place above it.
		ksort( $placed );
		$prev = null;
		foreach ( $placed as $place => $list ) {
			foreach ( $list as [ $sec, $name ] ) {
				if ( null !== $prev && $sec < $prev[0] - self::ORDER_TOLERANCE && ( null === $winner || $sec >= $winner ) ) {
					$out[] = array( 'type' => 'order', 'place' => $place, 'name' => $name, 'text' => sprintf( 'Места %d и %d: времената не са по ред (%s, после %s). Едното вероятно е сгрешено.', $prev[2], $place, self::clock( $prev[0] ), self::clock( $sec ) ) );
				}
			}
			$prev = array( max( array_column( $list, 0 ) ), '', $place );
		}
		return $out;
	}

	/** 4.5 min → "4:30". */
	private static function pace( float $min ): string {
		$s = (int) round( $min * 60 );
		return sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
	}

	private static function clock( int $s ): string {
		return sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 );
	}
}
