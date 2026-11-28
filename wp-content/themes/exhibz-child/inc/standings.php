<?php
/**
 * Season standings (годишен ранкинг), shared by /klasiraniya/ and the runner
 * profile. Moved out of page-klasiraniya.php on 2026-11-28 (owner: the profile
 * shows rank and points even when the ranking page has not been opened lately).
 * The logic is unchanged; only $current_season became the $season argument.
 *
 * @package exhibz-child
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Seasons that have results or an official old-site table, newest first.
 *
 * @return list<int>
 */
function tsr_standings_seasons(): array {
	static $memo = null;
	if ( null !== $memo ) {
		return $memo;
	}

	// Seasons from the small cached index (audit H3): the previous per-post
	// get_post_meta() loop loaded every post's meta, results blob included —
	// ~980 queries per view even when the standings themselves were cached.
	$season_years = array();
	foreach ( tsr_results_index() as $tsr_entry ) {
		// Series season (audit H1): 2012–2020 races count for the October-to-
		// October season they belong to, not their calendar year.
		if ( '' === $tsr_entry['series'] ) {
			continue;
		}
		$season_years[ (int) $tsr_entry['series'] ] = true;
	}
	// Seasons with an official old-site table are offered even if none of their
	// results were imported (audit H1 step 2).
	foreach ( array_keys( TSR_Official_Standings::seasons() ) as $tsr_os ) {
		$season_years[ (int) $tsr_os ] = true;
	}
	krsort( $season_years );
	$memo = array_keys( $season_years );
	return $memo;
}

/**
 * Return points earned for a given place, distance category and bonus flag.
 *
 * @param int    $place    Place number (1-based).
 * @param string $cat      Distance category: short|medium|long (a legacy
 *                         'bonus' value means 21+ km and scores as long).
 * @param bool   $is_bonus True when the race is one of the season's two
 *                         designated bonus races.
 * @return int Points, or 0 if outside the scoring window.
 */
function tsr_points( int $place, string $cat, bool $is_bonus = false ): int {
	if ( $is_bonus ) {
		$max = 20;
	} else {
		$max = match ( $cat ) {
			'short'         => 5,
			'medium'        => 10,
			'long', 'bonus' => 15, // legacy 'bonus' cat = 21+ km distance, not a designated bonus race
			default         => 0,
		};
	}
	if ( 0 === $max || $place < 1 || $place > $max ) {
		return 0;
	}
	return $max + 1 - $place;
}

/**
 * Standings of one season: computed from the results, or the official table
 * of the old site where there is one. Cached in a transient keyed by the
 * cache generation, so a results write makes a fresh key.
 *
 * @return array{standings: array{m: list<array<string, mixed>>, f: list<array<string, mixed>>}, has_cat_meta: bool, official_full: bool}
 */
function tsr_season_standings( int $season ): array {
	static $memo = array();
	if ( isset( $memo[ $season ] ) ) {
		return $memo[ $season ];
	}
	$available = tsr_standings_seasons();

	// -- Bonus race designation ---------------------------------------------------
	//
	// Exactly two races per season score as bonus (top 20, 21 - place). They are
	// identified by legacy page slug + distance, because the designation changes
	// per season and a distance category alone cannot express it (e.g. in 2025
	// The Cactus Run 21km is a regular long race while Buhovo HM 21km is bonus).
	//
	// 'slug' is the legacy page slug — the bare post_name of the page's first
	// imported section; sibling sections extend it as "{slug}-{cat}" (single
	// dash: sanitize_title collapses the importer's "--"). 'km' matches against
	// the `_tsr_distance_km` meta, so BOTH gender categories of the designated
	// distance score as bonus. Seasons set in the 'tsr_bonus_races' option
	// override these defaults.
	$tsr_bonus_defaults = array(
		2025 => array(
			array( 'slug' => '7-hills-run25-results', 'km' => 26.0 ),          // 7 Hills Run 26km (Hardcore edition)
			array( 'slug' => 'buhovo-half-marathon25-results', 'km' => 21.0 ), // Buhovo Half Marathon'25
		),
	);
	$tsr_bonus_races = (array) get_option( 'tsr_bonus_races', array() ) + $tsr_bonus_defaults;

	// tsr_race_gender() comes from the trailseries-results plugin
	// (includes/event-heuristics.php) — page-runner.php's duplicate-post
	// dedup needs the same detector, so it is no longer private to this
	// template.


	// -- Compute standings for the selected season ---------------------------------
	//
	// Results-derived transient: recomputing means a meta query plus a JSON
	// decode of every season post per page view. The key embeds the cache
	// generation (tsr_cache_gen(), functions.php), so any results write —
	// import, admin edit, post deletion — makes a fresh key and the stale
	// entry expires on its own TTL. On a cache hit the compute path below
	// runs over an empty post list and the cached standings are restored
	// after the (no-op) sort.
	$tsr_standings_key  = sprintf( 'tsr_standings5_g%d_s%d', tsr_cache_gen(), $season );
	// Audit H5: only a season that has results may compute or cache anything.
	// `?sezon=<any other int>` used to write a fresh transient per value; it
	// now renders the same empty standings straight away.
	$tsr_standings_hit  = in_array( $season, $available, true )
		? get_transient( $tsr_standings_key )
		: array( 'standings' => array( 'm' => array(), 'f' => array() ), 'has_cat_meta' => false );
	// Audit H1 step 2 / Q2: a past season with an official table shows it as
	// the old site published it — no calculation, no transient.
	$tsr_official      = in_array( $season, $available, true ) ? TSR_Official_Standings::get( $season ) : null;
	$tsr_official_full = null !== $tsr_official && 'full' === $tsr_official['kind'];
	if ( $tsr_official_full ) {
		$tsr_standings_hit = array(
			'standings'    => array( 'm' => $tsr_official['m'], 'f' => $tsr_official['f'] ),
			'has_cat_meta' => true,
		);
	}
	$tsr_need_compute   = ! is_array( $tsr_standings_hit );

	/**
	 * @var array<'m'|'f', array<string, array{points:int, finishes:int, podiums:int, name:string}>> $standings
	 */
	$standings = array( 'm' => array(), 'f' => array() );

	$tsr_season_ids = array_keys( array_filter(
		tsr_results_index(),
		static fn( array $e ): bool => (string) $season === $e['series']
	) );
	$race_posts = ( ! $tsr_need_compute || array() === $tsr_season_ids ) ? array() : get_posts(
		array(
			'post_type'   => 'ts_result',
			'numberposts' => -1,
			'post_status' => 'publish',
			'post__in'    => $tsr_season_ids,
		)
	);

	$has_cat_meta = false;

	$tsr_season_bonus = $tsr_bonus_races[ $season ] ?? array();

	// -- Names-hash dedup -----------------------------------------------------------
	//
	// A handful of legacy source pages published byte-identical result tables
	// under two URLs (twin legacy pages, repeated sections). Those imported as
	// distinct posts sharing the same `_tsr_names_sha256`, and counting both
	// would double every athlete's points. Within the season, byte-identical
	// posts score exactly once. When an identical group carries CONFLICTING
	// gender markers (one slug says мъже, another жени) the data's true gender
	// is unknowable — the whole group is skipped rather than guessed, since a
	// wrong guess corrupts one column and a double count corrupts both.
	$tsr_hash_groups = array();
	foreach ( $race_posts as $rpost ) {
		$tsr_hash = (string) get_post_meta( $rpost->ID, '_tsr_names_sha256', true );
		if ( '' !== $tsr_hash ) {
			$tsr_hash_groups[ $tsr_hash ][] = $rpost;
		}
	}
	$tsr_dedup_skip = array(); // post ID => true when this post must not score.
	foreach ( $tsr_hash_groups as $tsr_group ) {
		if ( count( $tsr_group ) < 2 ) {
			continue;
		}
		$tsr_group_genders = array();
		foreach ( $tsr_group as $tsr_gp ) {
			$tsr_g = tsr_race_gender( $tsr_gp );
			if ( '' !== $tsr_g ) {
				$tsr_group_genders[ $tsr_g ] = true;
			}
		}
		if ( count( $tsr_group_genders ) > 1 ) {
			foreach ( $tsr_group as $tsr_gp ) {
				$tsr_dedup_skip[ $tsr_gp->ID ] = true;
			}
			continue;
		}
		// Same data, same (or undetermined) gender: keep one representative.
		// Prefer a post that can actually score correctly — detectable gender
		// first, then populated distance-category meta — and break remaining
		// ties on lowest ID so the choice is stable across page loads.
		$tsr_rep = null;
		foreach ( $tsr_group as $tsr_gp ) {
			if ( null === $tsr_rep ) {
				$tsr_rep = $tsr_gp;
				continue;
			}
			$tsr_rank = static function ( WP_Post $p ): array {
				return array(
					'' !== tsr_race_gender( $p ) ? 0 : 1,
					'' !== (string) get_post_meta( $p->ID, '_tsr_distance_cat', true ) ? 0 : 1,
					$p->ID,
				);
			};
			if ( $tsr_rank( $tsr_gp ) < $tsr_rank( $tsr_rep ) ) {
				$tsr_rep = $tsr_gp;
			}
		}
		foreach ( $tsr_group as $tsr_gp ) {
			if ( $tsr_gp->ID !== $tsr_rep->ID ) {
				$tsr_dedup_skip[ $tsr_gp->ID ] = true;
			}
		}
	}

	// -- Bonus races by distance rank (season 14 / 2026, owner's rule) -------------
	//
	// In these races every distance scores by its rank among the race's own
	// distances (TSR_Scoring: longest 20, then 15, 10, 5), not by its length
	// category. Listed by race name (lower case `_tsr_event_base`); other seasons
	// can be added through the 'tsr_bonus_events' option. Earlier calculated
	// seasons have no bonus races.
	$tsr_bonus_events = (array) get_option( 'tsr_bonus_events', array() ) + array(
		2026 => array( 'the cactus run', '7 hills run', 'buhovo half marathon' ),
	);
	$tsr_bonus_names  = array_map( 'mb_strtolower', (array) ( $tsr_bonus_events[ $season ] ?? array() ) );
	$tsr_bonus_kms    = array(); // race name => distances of all its tables this season
	if ( array() !== $tsr_bonus_names ) {
		foreach ( $race_posts as $rpost ) {
			$tsr_b  = mb_strtolower( (string) get_post_meta( $rpost->ID, '_tsr_event_base', true ) );
			$tsr_km = (float) get_post_meta( $rpost->ID, '_tsr_distance_km', true );
			if ( $tsr_km > 0 && in_array( $tsr_b, $tsr_bonus_names, true ) ) {
				$tsr_bonus_kms[ $tsr_b ][] = $tsr_km;
			}
		}
	}

	foreach ( $race_posts as $rpost ) {
		if ( isset( $tsr_dedup_skip[ $rpost->ID ] ) ) {
			continue; // byte-identical duplicate of a post that already scores (or gender-conflicted group).
		}

		$gender = tsr_race_gender( $rpost );
		if ( '' === $gender ) {
			continue; // skip categories with undetermined gender (kids, mixed, etc.)
		}
		$gender_key = 'M' === $gender ? 'm' : 'f';

		$cat = (string) ( get_post_meta( $rpost->ID, '_tsr_distance_cat', true ) ?: '' );
		if ( '' !== $cat ) {
			$has_cat_meta = true;
		}

		// Designated bonus race? A post belongs to the designated legacy page when
		// its slug IS the page slug or extends it ("{page_slug}-{cat}" — note
		// sanitize_title collapses the importer's "--" separator to one dash), and
		// its distance matches. Prefix matching is collision-free: no legacy page
		// slug is a dash-prefix of another page's slug (manifest-verified).
		$tsr_km_meta = (string) get_post_meta( $rpost->ID, '_tsr_distance_km', true );
		$is_bonus    = false;
		foreach ( $tsr_season_bonus as $tsr_br ) {
			$tsr_slug_match = $rpost->post_name === $tsr_br['slug']
				|| str_starts_with( $rpost->post_name, $tsr_br['slug'] . '-' );
			if ( $tsr_slug_match
				&& '' !== $tsr_km_meta
				&& abs( (float) $tsr_km_meta - (float) $tsr_br['km'] ) < 0.25 ) {
				$is_bonus = true;
				break;
			}
		}

		// Bonus race of this season: the distance's rank decides the maximum.
		$tsr_rank_max = null;
		$tsr_base_lc  = mb_strtolower( (string) get_post_meta( $rpost->ID, '_tsr_event_base', true ) );
		if ( isset( $tsr_bonus_kms[ $tsr_base_lc ] ) ) {
			$tsr_rank_max = TSR_Scoring::bonus_max( $tsr_bonus_kms[ $tsr_base_lc ], (float) $tsr_km_meta );
			$has_cat_meta = true;
		}

		$json_raw = get_post_meta( $rpost->ID, '_tsr_result_set', true );
		if ( ! is_string( $json_raw ) || '' === $json_raw ) {
			continue;
		}
		$data = json_decode( $json_raw, true );
		if ( ! is_array( $data ) || empty( $data['rows'] ) ) {
			continue;
		}

		foreach ( $data['rows'] as $row ) {
			// Only confirmed finishers score. DNF rows can legally carry a place
			// number so we filter by status, never by place != null.
			if ( ( $row['status'] ?? '' ) !== 'FIN' ) {
				continue;
			}

			$place = is_int( $row['place'] ?? null ) ? $row['place'] : 0;
			if ( $place < 1 ) {
				continue;
			}

			$pts  = null !== $tsr_rank_max
				? TSR_Scoring::points( $place, $tsr_rank_max )
				: ( ( '' !== $cat || $is_bonus ) ? tsr_points( $place, $cat, $is_bonus ) : 0 );
			// Owner-confirmed spellings of one person count as one athlete (M2).
			$name = tsr_runner_canonical( trim( ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) ) );
			$key  = mb_strtolower( $name );

			if ( ! isset( $standings[ $gender_key ][ $key ] ) ) {
				$standings[ $gender_key ][ $key ] = array(
					'name'     => $name,
					'points'   => 0,
					'finishes' => 0,
					'podiums'  => 0,
					'p1'       => 0, // wins, seconds, thirds — tie-break after the podium count
					'p2'       => 0,
					'p3'       => 0,
				);
			}
			$standings[ $gender_key ][ $key ]['points']   += $pts;
			$standings[ $gender_key ][ $key ]['finishes'] += 1;
			if ( $place >= 1 && $place <= 3 ) {
				$standings[ $gender_key ][ $key ]['podiums']      += 1;
				$standings[ $gender_key ][ $key ][ 'p' . $place ] += 1;
			}
		}
	}

	// Order (owner's rule, 2026-11-13): points; on equal points more podiums;
	// on equal podiums the better podiums (more wins, then more second places,
	// then more thirds). Finishes and the name only make the order stable.
	$tsr_sort_fn = static function ( array $a, array $b ): int {
		foreach ( array( 'points', 'podiums', 'p1', 'p2', 'p3', 'finishes' ) as $tsr_k ) {
			if ( $a[ $tsr_k ] !== $b[ $tsr_k ] ) {
				return $b[ $tsr_k ] <=> $a[ $tsr_k ];
			}
		}
		return strcmp( $a['name'], $b['name'] );
	};
	uasort( $standings['m'], $tsr_sort_fn );
	uasort( $standings['f'], $tsr_sort_fn );
	$standings['m'] = array_values( $standings['m'] );
	$standings['f'] = array_values( $standings['f'] );

	if ( $tsr_need_compute ) {
		set_transient(
			$tsr_standings_key,
			array(
				'standings'    => $standings,
				'has_cat_meta' => $has_cat_meta,
			),
			12 * HOUR_IN_SECONDS
		);
	} else {
		$standings    = $tsr_standings_hit['standings'];
		$has_cat_meta = (bool) $tsr_standings_hit['has_cat_meta'];
	}

	$memo[ $season ] = array(
		'standings'     => $standings,
		'has_cat_meta'  => (bool) $has_cat_meta,
		'official_full' => $tsr_official_full,
	);
	return $memo[ $season ];
}
