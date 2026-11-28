<?php
/**
 * Course records (/rekordi/), separately for men and women (owner 2026-11-28).
 *
 * One record per race, course, distance and gender: the fastest finisher.
 * Race names are merged with tsr_runner_event_name(); a changed course keeps
 * its own records (tsr_course_since(), TSR_COURSE_ONEOFF). Kids runs and
 * relays hold no records; 0:00:00 is a DNF and a pace under 3:00 min/km
 * waits for a check (tsr_record_check()).
 *
 * Gender: the table's gender (meta, then the slug/title rules). A table with
 * both genders gives each row the gender of that runner's other, gendered
 * starts; a runner with none is left out and listed for the admin. Byte-
 * identical tables (same names hash) count once, and a group that carries
 * both a men's and a women's label is skipped, as in the standings.
 *
 * @package exhibz-child
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/** Course label of a result table: '' (one course), "трасе 2021", "ново трасе от 2025", "старо трасе до 2024". */
function tsr_record_course( string $race, float $km, int $year ): string {
	if ( in_array( $year, TSR_COURSE_ONEOFF[ $race ] ?? array(), true ) ) {
		return 'трасе ' . $year;
	}
	$since = $km > 0 ? tsr_course_since( $race, $km ) : 0;
	if ( $since > 0 && $year > 0 ) {
		return $year >= $since ? 'ново трасе от ' . $since : 'старо трасе до ' . ( $since - 1 );
	}
	return '';
}

/**
 * All records plus what the page needs to lay them out. Cached per results
 * cache generation.
 *
 * @return array{records: array<string, array<string, array<string, array<string, array<string, mixed>>>>>, editions: array<string, array<int, list<string>>>, suspect: list<array<string, mixed>>, nogender: list<array<string, mixed>>}
 */
function tsr_course_records(): array {
	static $memo = null;
	if ( null !== $memo ) {
		return $memo;
	}
	$key    = 'tsr_course_records8_g' . tsr_cache_gen();
	$cached = get_transient( $key );
	if ( is_array( $cached ) && isset( $cached['records'], $cached['editions'] ) ) {
		$memo = $cached;
		return $memo;
	}

	$index = tsr_results_index();

	// Byte-identical tables count once; a group labelled both men and women is skipped.
	$by_hash = array();
	foreach ( $index as $id => $e ) {
		if ( '' !== $e['hash'] ) {
			$by_hash[ $e['hash'] ][] = (int) $id;
		}
	}
	$skip = array();
	foreach ( $by_hash as $ids ) {
		if ( count( $ids ) < 2 ) {
			continue;
		}
		$gs = array_unique( array_filter( array_map( static fn( int $id ): string => in_array( $index[ $id ]['gender'], array( 'M', 'F' ), true ) ? $index[ $id ]['gender'] : '', $ids ) ) );
		sort( $ids );
		foreach ( $ids as $i => $id ) {
			if ( count( $gs ) > 1 || $i > 0 ) {
				$skip[ $id ] = true;
			}
		}
	}

	// Pass 1: rows of every table that counts, with the table's gender ('' = both).
	$tables = array();
	$known  = array(); // canonical name => gender from gendered tables
	foreach ( $index as $id => $e ) {
		$id = (int) $id;
		if ( isset( $skip[ $id ] ) || tsr_is_kids_or_relay( $id ) ) {
			continue;
		}
		$g = in_array( $e['gender'], array( 'M', 'F' ), true ) ? $e['gender'] : '';
		if ( '' === $g && 'mixed' !== $e['gender'] ) {
			$post = get_post( $id );
			$g    = $post instanceof WP_Post ? tsr_race_gender_from_text( $post ) : '';
		}
		$raw  = get_post_meta( $id, '_tsr_result_set', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || empty( $data['rows'] ) ) {
			continue;
		}
		$rows = array();
		foreach ( $data['rows'] as $row ) {
			if ( ! is_array( $row ) || 'FIN' !== ( $row['status'] ?? '' ) ) {
				continue;
			}
			$name = tsr_runner_canonical( trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ) );
			$time = trim( (string) ( $row['finish_time'] ?? '' ) );
			if ( '' === $name || '' === $time ) {
				continue;
			}
			$rows[] = array( $name, $time );
			if ( '' !== $g ) {
				$known[ mb_strtolower( $name ) ][ $g ] = true;
			}
		}
		$race     = tsr_runner_event_name( $e['event_base'] );
		$tables[] = array( $id, $race, (float) $e['km'], (string) $e['km'], (int) $e['season'], $g, $rows );
	}

	// Pass 2: records.
	$records  = array();
	$editions = array(); // race => year => list of km strings run that year
	$suspect  = array();
	$nogender = array();
	foreach ( $tables as [ $id, $race, $km, $km_s, $year, $g, $rows ] ) {
		if ( $km <= 0 ) {
			continue;
		}
		$editions[ $race ][ $year ][ $km_s ] = true;
		$course                              = tsr_record_course( $race, $km, $year );
		foreach ( $rows as [ $name, $time ] ) {
			$sec = tsr_time_to_seconds( $time );
			if ( PHP_INT_MAX === $sec ) {
				continue;
			}
			$check = tsr_record_check( $sec, $km );
			if ( 'zero' === $check ) {
				continue;
			}
			$rg = $g;
			if ( '' === $rg ) {
				$kg = array_keys( $known[ mb_strtolower( $name ) ] ?? array() );
				$rg = 1 === count( $kg ) ? $kg[0] : '';
			}
			$rec = array( 'sec' => $sec, 'time' => $time, 'name' => $name, 'year' => $year, 'post_id' => $id, 'km' => $km );
			if ( 'fast' === $check ) {
				$suspect[] = $rec + array( 'race' => $race );
				continue;
			}
			if ( '' === $rg ) {
				// Only worth checking when it would beat the record of either gender.
				$nogender[] = $rec + array( 'race' => $race, 'course' => $course, 'km_s' => $km_s );
				continue;
			}
			$cur = $records[ $race ][ $course ][ $km_s ][ $rg ] ?? null;
			if ( null === $cur || $sec < $cur['sec'] ) {
				$records[ $race ][ $course ][ $km_s ][ $rg ] = $rec;
			}
		}
	}
	$nogender = array_values( array_filter(
		$nogender,
		static function ( array $r ) use ( $records ): bool {
			foreach ( array( 'M', 'F' ) as $g ) {
				$cur = $records[ $r['race'] ][ $r['course'] ][ $r['km_s'] ][ $g ] ?? null;
				if ( null === $cur || $r['sec'] < $cur['sec'] ) {
					return true;
				}
			}
			return false;
		}
	) );
	foreach ( $editions as $race => $years ) {
		foreach ( $years as $y => $kms ) {
			$list = array_keys( $kms );
			usort( $list, static fn( $a, $b ): int => (float) $a <=> (float) $b );
			$editions[ $race ][ $y ] = $list;
		}
		krsort( $editions[ $race ] );
	}
	ksort( $records, SORT_NATURAL | SORT_FLAG_CASE );
	usort( $suspect, static fn( array $a, array $b ): int => array( $a['year'], $a['race'] ) <=> array( $b['year'], $b['race'] ) );

	$memo = array( 'records' => $records, 'editions' => $editions, 'suspect' => $suspect, 'nogender' => $nogender );
	set_transient( $key, $memo, 6 * HOUR_IN_SECONDS );
	return $memo;
}

/** "4:22/км" for a time over a distance. */
function tsr_record_pace( int $sec, float $km ): string {
	if ( $km <= 0 ) {
		return '';
	}
	$p = (int) round( $sec / $km );
	return sprintf( '%d:%02d/км', intdiv( $p, 60 ), $p % 60 );
}
