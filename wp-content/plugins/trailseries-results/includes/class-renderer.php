<?php
declare( strict_types=1 );
/**
 * The single rendering path for results tables. Takes a TSR_Result_Set (and
 * the race distance, used only to derive the pace) and nothing else — there
 * is no parameter for choosing, hiding or reordering columns, which is what
 * makes the unified layout structural rather than conventional. Themes call
 * tsr_render_results() / the shortcode and get the canonical table.
 *
 * Shown columns (ADR-006, owner 2026-11-27): Място | Бегач (name, team
 * below) | № | Време | Изоставане | мин/км, then splits. Gap and pace are
 * computed from the stored times; nothing is stored.
 *
 * @package trailseries-results
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TSR_Renderer {

	private function __construct() {}

	/**
	 * @param float|null $km Race distance in km; null or 0 = unknown (pace shows "-").
	 */
	public static function table( TSR_Result_Set $set, ?float $km = null ): string {
		$best = self::winner_seconds( $set );

		$html = '<div class="tsr-results-wrap tsr-results-wrap--race"><table class="tsr-results tsr-results--race">';

		$html .= '<thead><tr>';
		$labels = $set->column_labels();
		$keys   = TSR_Schema::DISPLAY_COLUMNS;
		for ( $i = 1, $n = count( $labels ) - count( $keys ); $i <= $n; $i++ ) {
			$keys[] = 'split-' . $i;
		}
		foreach ( array_values( $labels ) as $i => $label ) {
			$html .= '<th scope="col" class="tsr-col-' . esc_attr( $keys[ $i ] ) . '">' . esc_html( $label ) . '</th>';
		}
		$html .= '</tr></thead>';

		$lap_labels = array();
		foreach ( array_values( $set->split_labels() ) as $i => $l ) {
			$lap_labels[ 'split-' . ( $i + 1 ) ] = $l;
		}
		$html .= '<tbody>';
		foreach ( $set->rows() as $row ) {
			$podium = TSR_Status::Finished === $row->status && null !== $row->place && $row->place <= 3;
			$html  .= '<tr class="tsr-status-' . esc_attr( strtolower( $row->status->value ) ) . ( $podium ? ' is-podium' : '' ) . '">';
			foreach ( self::cells( $row, $best, $km ) as $class => $cell ) {
				// A lap column keeps its name next to the value, so a phone (no header row) can show it.
				$label = isset( $lap_labels[ $class ] ) ? ' data-label="' . esc_attr( $lap_labels[ $class ] ) . '"' : '';
				$html .= '<td class="tsr-col-' . esc_attr( $class ) . '"' . $label . '>' . $cell . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody>';

		$html .= '</table></div>';

		return $html;
	}

	/**
	 * The winner's time: the finisher placed highest (lowest place) with a
	 * usable time. Not simply the fastest time in the table — a protocol can
	 * list a faster time far down (a runner on another course, a typo), and
	 * every gap must still read from the winner. Without places: the fastest.
	 */
	public static function winner_seconds( TSR_Result_Set $set ): ?int {
		$best = null; // [ place, seconds ]
		foreach ( $set->rows() as $row ) {
			$s = self::seconds( $row );
			if ( null === $s ) {
				continue;
			}
			$key = array( $row->place ?? PHP_INT_MAX, $s );
			if ( null === $best || $key < $best ) {
				$best = $key;
			}
		}
		return null === $best ? null : $best[1];
	}

	/** Finish time in seconds of a finisher with a usable time, else null. */
	public static function seconds( TSR_Result_Row $row ): ?int {
		if ( ! in_array( $row->status, array( TSR_Status::Finished, TSR_Status::FinishedNoTime ), true ) || ! TSR_Schema::is_valid_time( $row->finish_time ) ) {
			return null;
		}
		[ $h, $m, $s ] = array_map( 'intval', explode( ':', $row->finish_time ) );
		$sec           = $h * 3600 + $m * 60 + $s;
		return $sec > 0 ? $sec : null; // 0:00:00 in a protocol is no time
	}

	/** 75 → "1:15", 3723 → "1:02:03". */
	private static function clock( int $s ): string {
		return $s >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ) : sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
	}

	/**
	 * Escaped cell HTML in canonical order: exactly TSR_Schema::DISPLAY_COLUMNS,
	 * then one cell per split. Adding a column requires changing TSR_Schema —
	 * this match() will throw on any key it doesn't know.
	 *
	 * @return array<string, string> class-suffix => escaped HTML
	 */
	private static function cells( TSR_Result_Row $row, ?int $best, ?float $km ): array {
		$sec   = self::seconds( $row );
		$gap   = ( null !== $sec && null !== $best && $sec > $best ) ? '+' . self::clock( $sec - $best ) : '';
		$cells = array();
		foreach ( TSR_Schema::DISPLAY_COLUMNS as $column ) {
			$cells[ $column ] = match ( $column ) {
				// DNF / DNS / DSQ stand in the place column (owner 2026-11-28): that is the result.
				'place'       => in_array( $row->status, array( TSR_Status::DidNotFinish, TSR_Status::DidNotStart, TSR_Status::Disqualified ), true )
					? '<span class="tsr-place tsr-place--flag">' . esc_html( $row->status->value ) . '</span>'
					: ( null === $row->place || TSR_Status::Finished !== $row->status
						? '<span class="tsr-place">-</span>'
						: '<span class="tsr-place' . ( $row->place <= 3 ? ' is-p' . $row->place : '' ) . '">' . (int) $row->place . '</span>' ),
				'runner'      => '<span class="tsr-runner">' . esc_html( trim( $row->first_name . ' ' . $row->last_name ) ) . '</span>'
					. ( '' !== trim( $row->team ) ? '<span class="tsr-team">' . esc_html( $row->team ) . '</span>' : '' ),
				'bib'         => esc_html( $row->bib ),
				'finish_time' => self::time_cell( $row ) . ( '' !== $gap ? '<span class="tsr-gap-m">' . esc_html( $gap ) . '</span>' : '' ),
				'gap'         => '' !== $gap ? esc_html( $gap ) : '-',
				'pace'        => ( null !== $sec && null !== $km && $km > 0 ) ? esc_html( self::clock( (int) round( $sec / $km ) ) ) : '-',
			};
		}
		foreach ( $row->splits as $i => $split ) {
			$cells[ 'split-' . ( $i + 1 ) ] = esc_html( $split ?? '-' );
		}
		return $cells;
	}

	/** The finish time; for a non-finisher, the status in its place (there is no status column). */
	private static function time_cell( TSR_Result_Row $row ): string {
		return match ( $row->status ) {
			TSR_Status::Finished       => '<b class="tsr-time">' . esc_html( $row->finish_time ) . '</b>',
			TSR_Status::FinishedNoTime => '' !== $row->finish_time ? '<b class="tsr-time">' . esc_html( $row->finish_time ) . '</b>' : '<span class="tsr-flag">финиш без време</span>',
			TSR_Status::OverTimeLimit  => trim( '<b class="tsr-time">' . esc_html( $row->finish_time ) . '</b> <span class="tsr-flag">извън лимита</span>' ),
			// DNF, DNS, DSQ are set by the timing (a person) and shown in the place column. A time here is only a
			// compromise (e.g. one lap) and is shown as a plain, muted time; no time = a dash.
			default                    => '' !== $row->finish_time
				? '<span class="tsr-time tsr-time--dnf">' . esc_html( $row->finish_time ) . '</span>'
				: '<span class="tsr-time tsr-time--dnf">-</span>',
		};
	}
}
