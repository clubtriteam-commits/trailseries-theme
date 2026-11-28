<?php
declare( strict_types=1 );
/**
 * Runner profile (/runner/): search index for the autocomplete and the
 * profile itself (owner-approved mockup, 2026-11-14 — docs/RUNNER-PROFILE-AUDIT.md).
 *
 * Nothing here changes stored results. One person = one canonical name
 * (tsr_runner_canonical(): automatic Cyrillic/Latin merges + owner aliases).
 *
 * @package exhibz-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ── Search index ─────────────────────────────────────────────────────────────

/**
 * One entry per runner for the autocomplete:
 * [ name, starts, last race year, club (latest known), other spelling ].
 * No ages. Built once per results cache generation.
 *
 * @return list<array{0:string,1:int,2:int,3:string,4:string}>
 */
function tsr_runner_search_index(): array {
	$key    = 'tsr_runner_search_g' . tsr_cache_gen();
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	global $wpdb;
	$index  = tsr_results_index();
	$people = array();
	$seen   = array(); // names hash: a table published twice counts once
	foreach ( array_chunk( array_keys( $index ), 100 ) as $chunk ) {
		$in = implode( ',', array_map( 'intval', $chunk ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$blobs = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_tsr_result_set' AND post_id IN ( {$in} ) ORDER BY post_id" );
		foreach ( $blobs as $blob ) {
			$entry = $index[ (int) $blob->post_id ];
			if ( '' !== $entry['hash'] ) {
				if ( isset( $seen[ $entry['hash'] ] ) ) {
					continue;
				}
				$seen[ $entry['hash'] ] = true;
			}
			$data = json_decode( (string) $blob->meta_value, true );
			if ( ! isset( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
				continue;
			}
			$year = (int) $entry['season'];
			foreach ( $data['rows'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$raw = trim( (string) preg_replace( '/\s+/u', ' ', ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) ) );
				if ( '' === $raw ) {
					continue;
				}
				$name = tsr_runner_canonical( $raw );
				$k    = mb_strtolower( $name );
				$p    = &$people[ $k ];
				if ( null === $p ) {
					$p = array( $name, 0, 0, '', '', 0 );
				}
				++$p[1];
				$team = trim( (string) ( $row['team'] ?? '' ) );
				if ( $year >= $p[2] ) {
					$p[2] = $year;
				}
				if ( '' !== $team && $year >= $p[5] ) {
					$p[3] = $team;
					$p[5] = $year;
				}
				// The spelling in the other script, to tell the visitor it is the same person.
				if ( '' === $p[4] && mb_strtolower( $raw ) !== $k && (bool) preg_match( '/\p{Cyrillic}/u', $raw ) !== (bool) preg_match( '/\p{Cyrillic}/u', $name ) ) {
					$p[4] = $raw;
				}
				unset( $p );
			}
		}
	}
	$out = array();
	foreach ( $people as $p ) {
		$out[] = array( $p[0], $p[1], $p[2], $p[3], $p[4] );
	}
	usort( $out, static fn( array $a, array $b ): int => array( $b[1], $a[0] ) <=> array( $a[1], $b[0] ) );
	set_transient( $key, $out, 12 * HOUR_IN_SECONDS );
	return $out;
}

add_action( 'rest_api_init', static function (): void {
	register_rest_route(
		'tsr/v1',
		'/runners',
		array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true', // the same names as the public results tables
			'callback'            => static function (): WP_REST_Response {
				$res = new WP_REST_Response( tsr_runner_search_index() );
				// The URL carries the cache generation (?g=), so it can be cached hard.
				$res->header( 'Cache-Control', 'public, max-age=86400' );
				$res->header( 'X-Robots-Tag', 'noindex' );
				return $res;
			},
		)
	);
} );

add_action( 'wp_enqueue_scripts', static function (): void {
	if ( ! is_page_template( 'page-runner.php' ) ) {
		return;
	}
	$dir = get_stylesheet_directory();
	$uri = get_stylesheet_directory_uri();
	foreach ( array( 'runner-search', 'runner-profile', 'runner-compare' ) as $name ) {
		wp_enqueue_script( 'tsr-' . $name, "{$uri}/js/{$name}.js", array(), (string) filemtime( "{$dir}/js/{$name}.js" ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}
}, 25 );

// ── Overview (page before a search) ──────────────────────────────────────────

/**
 * Series totals for the /runner/ start page (owner-approved mockup
 * 2026-11-20): runners, starts, finishes, km, races, runners per season,
 * runners by number of starts and the "Клуб 50+" list. One person = one
 * canonical name, a table published twice counts once (same rules as the
 * search index). Built once per results cache generation.
 *
 * @return array{runners:int, starts:int, fin:int, km:int, races:int, seasons:int, per_year:array<int,int>, buckets:array<string,int>, club:list<array{0:string,1:int}>}
 */
function tsr_runner_overview(): array {
	$key    = 'tsr_runner_overview_g' . tsr_cache_gen();
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	global $wpdb;
	$index  = tsr_results_index();
	$seen   = array();
	$people = array(); // lower-case name => [ name, starts ]
	$years  = array(); // season => [ name => true ]
	$races  = array();
	$starts = 0;
	$fin    = 0;
	$km     = 0.0;
	foreach ( array_chunk( array_keys( $index ), 100 ) as $chunk ) {
		$in = implode( ',', array_map( 'intval', $chunk ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$blobs = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_tsr_result_set' AND post_id IN ( {$in} ) ORDER BY post_id" );
		foreach ( $blobs as $blob ) {
			$entry = $index[ (int) $blob->post_id ];
			if ( '' !== $entry['hash'] ) {
				if ( isset( $seen[ $entry['hash'] ] ) ) {
					continue;
				}
				$seen[ $entry['hash'] ] = true;
			}
			$data = json_decode( (string) $blob->meta_value, true );
			if ( ! isset( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
				continue;
			}
			$year = (int) $entry['season'];
			if ( $year > 0 ) {
				$races[ tsr_runner_event_name( $entry['event_base'] ) . '|' . $year ] = true;
			}
			foreach ( $data['rows'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$raw = trim( (string) preg_replace( '/\s+/u', ' ', ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) ) );
				if ( '' === $raw ) {
					continue;
				}
				$name = tsr_runner_canonical( $raw );
				$k    = mb_strtolower( $name );
				if ( ! isset( $people[ $k ] ) ) {
					$people[ $k ] = array( $name, 0 );
				}
				++$people[ $k ][1];
				++$starts;
				if ( 'FIN' === ( $row['status'] ?? '' ) ) {
					++$fin;
					$km += (float) $entry['km'];
				}
				if ( $year > 0 ) {
					$years[ $year ][ $k ] = true;
				}
			}
		}
	}
	ksort( $years );
	$buckets = array( '1 старт' => 0, '2–4' => 0, '5–9' => 0, '10–24' => 0, '25–49' => 0, '50+' => 0 );
	foreach ( $people as $p ) {
		$s = $p[1];
		$b = $s >= 50 ? '50+' : ( $s >= 25 ? '25–49' : ( $s >= 10 ? '10–24' : ( $s >= 5 ? '5–9' : ( $s >= 2 ? '2–4' : '1 старт' ) ) ) );
		++$buckets[ $b ];
	}
	$club = array_values( array_filter( $people, static fn( array $p ): bool => $p[1] >= 50 ) );
	usort( $club, static fn( array $a, array $b ): int => array( $b[1], $a[0] ) <=> array( $a[1], $b[0] ) );
	$out = array(
		'runners'  => count( $people ),
		'starts'   => $starts,
		'fin'      => $fin,
		'km'       => (int) round( $km ),
		'races'    => count( $races ),
		'seasons'  => count( $years ),
		'per_year' => array_map( 'count', $years ),
		'buckets'  => $buckets,
		'club'     => array_slice( $club, 0, 12 ),
	);
	set_transient( $key, $out, 12 * HOUR_IN_SECONDS );
	return $out;
}

/** The /runner/ start page: hero with the search, what a profile shows, the series in numbers, Клуб 50+. */
function tsr_runner_overview_print( string $index_url ): void {
	$o     = tsr_runner_overview();
	$page  = get_permalink();
	$img   = get_stylesheet_directory_uri() . '/images/history/2024-cactus-run.jpg';
	$n     = static fn( float $v ): string => tsr_runner_num( $v );
	$max   = max( array( 1 ) + $o['per_year'] );
	$now   = (int) wp_date( 'Y' );
	$total = max( 1, array_sum( $o['buckets'] ) );
	$first = (int) array_key_first( $o['per_year'] ?: array( 2012 => 0 ) );
	?>
	<section class="tsr-rs-hero">
		<div class="tsr-container tsr-rs-hero__grid">
			<div>
				<p class="tsr-rs-hero__k">Бегаческа статистика</p>
				<h1 class="tsr-rs-hero__title">Намери своите резултати</h1>
				<p class="tsr-rs-hero__sub">Всеки старт, всяко време и всяко класиране в Trail Series от <?php echo esc_html( (string) $first ); ?> г. насам - на една страница.</p>
				<form class="tsr-runner-search tsr-rs-box" method="get" action="<?php echo esc_url( $page ); ?>" role="search" data-tsr-runner-search data-index="<?php echo esc_url( $index_url ); ?>">
					<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2.4"/><path d="M16.5 16.5L21 21" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg>
					<label class="screen-reader-text" for="tsr-runner-name">Имена на бегача</label>
					<input id="tsr-runner-name" type="search" name="runner" placeholder="Име и фамилия" autocomplete="off" autocorrect="off" autocapitalize="none" enterkeyhint="search" spellcheck="false">
					<button type="submit">Търси</button>
				</form>
				<p class="tsr-rs-hero__hint">Името както е в протокола - на кирилица или латиница. Подсказките излизат още докато пишеш.</p>
			</div>
			<div class="tsr-rs-hero__ph">
				<img src="<?php echo esc_url( $img ); ?>" alt="Бегач на The Cactus Run 2024 над Панчарево" width="1600" height="1066" fetchpriority="high">
				<span class="tsr-rs-hero__credit">📷 KrisoK · The Cactus Run 2024</span>
				<div class="tsr-rs-fl tsr-rs-fl--b"><i aria-hidden="true">🏃</i><div><b><?php echo esc_html( $n( $o['runners'] ) ); ?></b><small>бегачи от <?php echo esc_html( (string) $first ); ?> г.</small></div></div>
				<div class="tsr-rs-fl tsr-rs-fl--a"><i aria-hidden="true">⛰️</i><div><b><?php echo esc_html( $n( $o['km'] ) ); ?> км</b><small>пробягани общо</small></div></div>
			</div>
		</div>
	</section>

	<main id="main">
	<section class="tsr-rs-sec">
		<div class="tsr-container tsr-rs-what">
			<div>
				<h2 class="tsr-rs-h2">Какво ще видиш</h2>
				<ul class="tsr-rs-steps">
					<li><i aria-hidden="true">📅</i><div><b>Всички стартове по сезони</b><span>Кога, къде, коя дистанция - с линк към пълното класиране.</span></div></li>
					<li><i aria-hidden="true">⏱️</i><div><b>Лични рекорди по трасе</b><span>Най-доброто ти време на всяко трасе и колко си напреднал.</span></div></li>
					<li><i aria-hidden="true">🏅</i><div><b>Километри и класирания</b><span>Общо пробягани километри, подиуми и най-добро място.</span></div></li>
				</ul>
			</div>
			<div class="tsr-rs-card" aria-hidden="true">
				<span class="tsr-rs-card__tag">Пример</span>
				<div class="tsr-rs-me"><span class="tsr-rs-av">ТИ</span><div><b>Твоето име</b><span>в Trail Series от 2019 г.</span></div></div>
				<div class="tsr-rs-kpi"><div><b>24</b><span>старта</span></div><div><b>312</b><span>км</span></div><div><b>6</b><span>сезона</span></div><div><b>3.</b><span>най-добро място</span></div></div>
				<div class="tsr-rs-tl">
					<?php foreach ( array( 2019 => 30, 2020 => 15, 2021 => 45, 2022 => 60, 2023 => 100, 2024 => 75, 2025 => 90 ) as $y => $h ) : ?>
						<span data-y="<?php echo esc_attr( (string) $y ); ?>" style="height:<?php echo (int) $h; ?>%"></span>
					<?php endforeach; ?>
				</div>
				<div class="tsr-rs-pb"><div><span>The Cactus Run · 15 км</span><b>1:21:40</b></div><div><span>Seven Hills Run · 13 км</span><b>1:05:12</b></div></div>
			</div>
		</div>
	</section>

	<section class="tsr-rs-sec tsr-rs-sec--alt">
		<div class="tsr-container">
			<h2 class="tsr-rs-h2">Trail Series в числа</h2>
			<p class="tsr-rs-lead">Всички резултати от <?php echo esc_html( (string) $first ); ?> г. до днес</p>
			<div class="tsr-rs-nums">
				<div class="tsr-rs-num tsr-rs-num--hl"><b><?php echo esc_html( $n( $o['runners'] ) ); ?></b><span>бегачи</span><small>са тичали поне веднъж</small></div>
				<div class="tsr-rs-num"><b><?php echo esc_html( $n( $o['starts'] ) ); ?></b><span>старта</span><small><?php echo esc_html( $n( $o['fin'] ) ); ?> финиширали</small></div>
				<div class="tsr-rs-num"><b><?php echo esc_html( $n( $o['km'] ) ); ?></b><span>километра</span><small>≈ <?php echo esc_html( number_format( $o['km'] / 40075, 1, ',', '' ) ); ?> пъти около Земята 🌍</small></div>
				<div class="tsr-rs-num"><b><?php echo esc_html( $n( $o['races'] ) ); ?></b><span>състезания</span><small>за <?php echo esc_html( (string) $o['seasons'] ); ?> сезона</small></div>
			</div>
			<div class="tsr-rs-charts">
				<figure class="tsr-rs-ch">
					<figcaption><h3>Бегачи по години</h3><p>Различни бегачи с поне един старт през сезона<?php echo isset( $o['per_year'][ $now ] ) ? ' · ' . esc_html( (string) $now ) . ' - до момента' : ''; ?></p></figcaption>
					<div class="tsr-rs-cols" role="img" aria-label="<?php echo esc_attr( implode( ', ', array_map( static fn( $y, $v ) => $y . ': ' . $v, array_keys( $o['per_year'] ), $o['per_year'] ) ) ); ?>">
						<?php foreach ( $o['per_year'] as $y => $v ) : ?>
							<?php
							$cls = $y >= $now ? ' is-now' : ( $v === $max ? ' is-peak' : '' );
							$pct = round( $v / $max * 100, 1 );
							?>
							<div class="tsr-rs-col<?php echo esc_attr( $cls ); ?>" title="<?php echo esc_attr( $y . ': ' . $n( $v ) . ' бегачи' ); ?>">
								<i style="height:<?php echo esc_attr( (string) $pct ); ?>%"></i>
								<?php if ( '' !== $cls ) : ?><em style="bottom:calc(<?php echo esc_attr( (string) $pct ); ?>% + 4px)"><?php echo esc_html( $n( $v ) ); ?></em><?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
					<div class="tsr-rs-yrs" aria-hidden="true">
						<?php foreach ( array_keys( $o['per_year'] ) as $y ) : ?><span>'<?php echo esc_html( substr( (string) $y, 2 ) ); ?></span><?php endforeach; ?>
					</div>
				</figure>
				<figure class="tsr-rs-ch">
					<figcaption><h3>Колко пъти бягат</h3><p>Бегачи по брой стартове</p></figcaption>
					<div class="tsr-rs-hb">
						<?php foreach ( $o['buckets'] as $label => $v ) : ?>
							<?php $pc = round( $v / $total * 100 ); ?>
							<div><span><?php echo esc_html( $label ); ?></span><i style="width:<?php echo esc_attr( (string) round( $v / max( 1, max( $o['buckets'] ) ) * 100, 1 ) ); ?>%"></i><b><?php echo esc_html( $n( $v ) . ' · ' . ( $pc >= 1 ? $pc . '%' : '<1%' ) ); ?></b></div>
						<?php endforeach; ?>
					</div>
					<?php if ( $o['buckets']['50+'] > 0 ) : ?>
						<p class="tsr-rs-foot">Повечето идват веднъж - а <?php echo esc_html( (string) $o['buckets']['50+'] ); ?> души имат над 50 старта.</p>
					<?php endif; ?>
				</figure>
			</div>
		</div>
	</section>

	<?php if ( $o['club'] ) : ?>
		<section class="tsr-rs-sec">
			<div class="tsr-container">
				<h2 class="tsr-rs-h2">Клуб 50+</h2>
				<p class="tsr-rs-lead">Бегачите с най-много стартове в Trail Series - натисни за профила</p>
				<ol class="tsr-rs-club">
					<?php foreach ( $o['club'] as $p ) : ?>
						<li><a href="<?php echo esc_url( add_query_arg( 'runner', rawurlencode( $p[0] ), $page ) ); ?>"><span><?php echo esc_html( $p[0] ); ?></span><b><?php echo esc_html( (string) $p[1] ); ?> старта</b></a></li>
					<?php endforeach; ?>
				</ol>
			</div>
		</section>
	<?php endif; ?>
	</main>
	<?php
}

// ── Lookup (moved from page-runner.php so the comparison can reuse it) ───────

const TSR_RUNNER_MAX_ROWS    = 500; // more matching rows than this → ask to refine
const TSR_RUNNER_MAX_CHOICES = 50;  // names shown in the "which runner?" list

/**
 * Lightweight guess of a runner's gender from Bulgarian first-name
 * morphology: names ending in "а"/"я" are overwhelmingly female, everything
 * else is treated as male. Known exceptions exist (e.g. "Никола", "Илия"
 * are male names ending in "а"). This is a tie-breaker for duplicate-post
 * dedup, not an authoritative gender field (the schema has none), so a rare
 * misclassification only affects which of two IDENTICAL rows is shown.
 *
 * @return string 'M' or 'F'; '' only when the name is empty.
 */
function tsr_guess_runner_gender( string $first_name ): string {
	$first_name = trim( $first_name );
	if ( '' === $first_name ) {
		return '';
	}
	$last_char = mb_strtolower( mb_substr( $first_name, -1, 1, 'UTF-8' ), 'UTF-8' );
	return in_array( $last_char, array( 'а', 'я' ), true ) ? 'F' : 'M';
}

/**
 * Find one runner's starts for a search query.
 *
 * Searches every _tsr_result_set JSON (narrowed by the cached name index,
 * audit H3) for rows whose first + last name (either order, or any merged
 * spelling) contains the query. An exact full-name match wins; several
 * different names give `choices` instead of merging different people
 * (audit H4). Byte-identical duplicate tables (same `_tsr_names_sha256`,
 * different category label, e.g. Palakaria 10.7КМ under both Жени and МЪЖЕ)
 * resolve to one row: the post whose detected gender matches the runner's
 * guessed gender, else the lowest post ID.
 *
 * Each candidate also carries, from the same decoded table, the finishers
 * placed just before and after (`prev`/`next`: [canonical name, seconds])
 * and every canonical name in the table (`mates`), for the comparison.
 *
 * @return array{error:string, too_many:bool, choices:list<array{name:string,starts:int}>, more:int, final:list<array<string,mixed>>}
 */
function tsr_runner_find( string $query ): array {
	$q   = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $query ) ) );
	$out = array( 'error' => '', 'too_many' => false, 'choices' => array(), 'more' => 0, 'final' => array() );
	if ( mb_strlen( $q ) < 3 ) {
		$out['error'] = 'Въведете поне 3 знака.';
		return $out;
	}
	if ( count( explode( ' ', $q ) ) < 2 ) {
		// One word ("Jared"): never merge different people (audit H4), so
		// list every runner with a name word starting with it to choose from.
		$fold  = static fn( string $w ): string => TSR_Runner_Merge::fold_word( $w );
		$qf    = $fold( $q );
		$exact = array();
		$start = array();
		foreach ( tsr_runner_search_index() as $p ) {
			$hit = 0; // 2 = a whole name word ("Ivan", "Иван"), 1 = a word starting with it ("Ivanov")
			foreach ( preg_split( '/[\s\-]+/u', mb_strtolower( $p[0] . ' ' . $p[4] ) ) ?: array() as $w ) {
				if ( '' === $w ) {
					continue;
				}
				$wf = $fold( $w );
				if ( $w === $q || ( '' !== $qf && $wf === $qf ) ) {
					$hit = 2;
					break;
				}
				if ( str_starts_with( $w, $q ) || ( '' !== $qf && str_starts_with( $wf, $qf ) ) ) {
					$hit = 1;
				}
			}
			if ( $hit ) {
				$row = array( 'name' => (string) $p[0], 'starts' => (int) $p[1], 'meta' => implode( ' · ', array_filter( array( (string) $p[3], $p[2] ? 'последно ' . $p[2] : '' ) ) ) );
				if ( 2 === $hit ) {
					$exact[] = $row;
				} else {
					$start[] = $row;
				}
			}
		}
		$out['choices'] = array_merge( $exact, $start ); // each part keeps the index order: most starts first
		if ( array() === $out['choices'] ) {
			$out['error'] = 'Няма бегач с такова име. Въведете име и фамилия, както са в протокола.';
			return $out;
		}
		// "Ivan" → every Ivan / Иван (owner 2026-11-27), most starts first.
		$out['more']    = max( 0, count( $out['choices'] ) - 400 );
		$out['choices'] = array_slice( $out['choices'], 0, 400 );
		return $out;
	}

	$name_index = tsr_runner_name_index();
	$match_ids  = array();
	foreach ( get_posts( array(
		'post_type'      => 'ts_result',
		'posts_per_page' => -1,
		'post_status'    => 'publish',
		'fields'         => 'ids',
	) ) as $id ) {
		if ( isset( $name_index[ $id ] ) && false !== mb_strpos( $name_index[ $id ], $q ) ) {
			$match_ids[] = (int) $id;
		}
	}
	_prime_post_caches( $match_ids, false, true );

	$cands = array();
	foreach ( $match_ids as $post_id ) {
		$post = get_post( $post_id );
		$raw  = $post ? get_post_meta( $post_id, '_tsr_result_set', true ) : '';
		if ( '' === $raw ) {
			continue;
		}
		$data = json_decode( $raw, true );
		if ( ! isset( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
			continue;
		}
		$hash  = (string) get_post_meta( $post_id, '_tsr_names_sha256', true );
		// Meta first (canonical, set by backfill-meta), heuristics as
		// fallback, same precedence as page-rezultati.php.
		$year  = (int) get_post_meta( $post_id, '_tsr_season', true )
			?: ( tsr_title_year( $post->post_title )
				?? tsr_slug_year( tsr_slug_base( $post ) )
				?? 0 );
		$event = (string) get_post_meta( $post_id, '_tsr_event_base', true )
			?: tsr_event_base_name( $post->post_title )
			?: $post->post_title;
		$dist  = tsr_dist_label_from_title( $post->post_title );
		$idx   = tsr_results_index()[ $post_id ] ?? array();

		// Field size, finishers by place and every name in the table.
		$fin_n    = 0;
		$by_place = array();
		$names    = array();
		foreach ( $data['rows'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$canon = tsr_runner_canonical( trim( (string) preg_replace( '/\s+/u', ' ', ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) ) ) );
			if ( '' !== $canon ) {
				$names[] = $canon;
			}
			if ( 'FIN' === ( $row['status'] ?? '' ) ) {
				++$fin_n;
				if ( isset( $row['place'] ) && is_int( $row['place'] ) && '' !== $canon ) {
					$by_place[ $row['place'] ] ??= array( $canon, tsr_runner_seconds( (string) ( $row['finish_time'] ?? '' ) ) );
				}
			}
		}

		foreach ( $data['rows'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$fn    = (string) ( $row['first_name'] ?? '' );
			$ln    = (string) ( $row['last_name'] ?? '' );
			$fl    = mb_strtolower( trim( $fn . ' ' . $ln ) );
			$lf    = mb_strtolower( trim( $ln . ' ' . $fn ) );
			// An aliased spelling matches, and is shown, as its canonical name (M2).
			$full  = trim( $fn . ' ' . $ln );
			$canon = tsr_runner_canonical( $full );
			if ( $canon !== $full ) {
				$full = $canon;
				$fl   = mb_strtolower( $canon );
				$lf   = $fl;
			}
			// A merged runner (Cyrillic + Latin spellings) is found under any spelling.
			$hit   = false;
			$whole = false;
			foreach ( array_merge( array( $fl, $lf ), tsr_runner_spellings( $full ) ) as $h ) {
				if ( false !== mb_strpos( $h, $q ) ) {
					$hit   = true;
					$whole = $whole || $h === $q;
				}
			}
			if ( ! $hit ) {
				continue;
			}
			if ( count( $cands ) >= TSR_RUNNER_MAX_ROWS ) {
				$out['too_many'] = true;
				return $out;
			}
			$status  = (string) ( $row['status'] ?? '' );
			$place   = ( isset( $row['place'] ) && is_int( $row['place'] ) ) ? $row['place'] : null;
			$placed  = 'FIN' === $status && null !== $place;
			$cands[] = array(
				'fl'      => $fl,
				'whole'   => $whole,
				'full'    => $full,
				'post_id' => $post_id,
				'hash'    => '' !== $hash ? $hash : null,
				'gender'  => tsr_race_gender( $post ),
				'name'    => $fn,
				'year'    => $year,
				'event'   => $event,
				'dist'    => $dist,
				'place'   => $place,
				'time'    => (string) ( $row['finish_time'] ?? '' ),
				'status'  => $status,
				'url'     => get_permalink( $post ),
				'n'       => $fin_n,
				'km'      => (string) ( $idx['km'] ?? '' ),
				'series'  => (string) ( $idx['series'] ?? '' ),
				'cat'     => (string) get_post_meta( $post_id, '_tsr_distance_cat', true ),
				'team'    => trim( (string) ( $row['team'] ?? '' ) ),
				'prev'    => $placed ? ( $by_place[ $place - 1 ] ?? null ) : null,
				'next'    => $placed ? ( $by_place[ $place + 1 ] ?? null ) : null,
				'mates'   => $names,
			);
		}
	}

	// An exact full-name match (either order) wins; otherwise several
	// different names → let the visitor choose.
	$exact = array_values( array_filter( $cands, static fn( array $c ): bool => $c['whole'] ) );
	if ( array() !== $exact ) {
		$cands = $exact;
	} else {
		$people = array();
		foreach ( $cands as $c ) {
			$people[ $c['fl'] ] ??= array( 'name' => $c['full'], 'starts' => 0 );
			++$people[ $c['fl'] ]['starts'];
		}
		if ( count( $people ) > 1 ) {
			usort( $people, static fn( array $a, array $b ): int => array( $b['starts'], $a['name'] ) <=> array( $a['starts'], $b['name'] ) );
			$out['choices'] = array_slice( $people, 0, TSR_RUNNER_MAX_CHOICES );
			$out['more']    = max( 0, count( $people ) - TSR_RUNNER_MAX_CHOICES );
			return $out;
		}
	}

	// Resolve duplicate-hash groups to one candidate each.
	$by_hash = array();
	foreach ( $cands as $c ) {
		if ( null === $c['hash'] ) {
			$out['final'][] = $c;
		} else {
			$by_hash[ $c['hash'] ][] = $c;
		}
	}
	foreach ( $by_hash as $group ) {
		if ( count( $group ) > 1 ) {
			$guess = tsr_guess_runner_gender( $group[0]['name'] );
			$rank  = static fn( array $c ): array => array( ( '' !== $guess && $c['gender'] === $guess ) ? 0 : 1, $c['post_id'] );
			usort( $group, static fn( array $a, array $b ): int => $rank( $a ) <=> $rank( $b ) );
		}
		$out['final'][] = $group[0];
	}
	return $out;
}

/**
 * Runners met most often: other names in the same result tables, counted
 * once per race (event + year).
 *
 * @param list<array<string,mixed>> $final tsr_runner_find()['final'].
 * @return list<array{0:string,1:int}> [ name, races together ], most first.
 */
function tsr_runner_mates( array $final, string $self, int $limit = 5 ): array {
	$seen  = array();
	$count = array();
	foreach ( $final as $c ) {
		$race = tsr_runner_event_name( (string) $c['event'] ) . '|' . $c['year'];
		foreach ( $c['mates'] as $m ) {
			if ( $m === $self || isset( $seen[ $m ][ $race ] ) ) {
				continue;
			}
			$seen[ $m ][ $race ] = true;
			$count[ $m ]         = ( $count[ $m ] ?? 0 ) + 1;
		}
	}
	$out = array();
	foreach ( $count as $m => $n ) {
		$out[] = array( (string) $m, $n );
	}
	usort( $out, static fn( array $a, array $b ): int => array( $b[1], $a[0] ) <=> array( $a[1], $b[0] ) );
	return array_slice( $out, 0, $limit );
}

// ── Helpers ──────────────────────────────────────────────────────────────────

/** One name per race across its spellings over the years ("The Chrismas Run", "GOLYAM SECHKO RUN"). */
function tsr_runner_event_name( string $base ): string {
	static $needles = array(
		'7 hills' => '7 Hills Run', 'baba marta' => 'Baba Marta Run', 'birthday' => 'Birthday Run', 'boyana' => 'Boyana X Trail',
		'buhovo half' => 'Buhovo Half Marathon', 'buhovo' => 'Buhovo Trail Run', 'golyam se' => 'Golyam Sechko Run',
		'golyamse' => 'Golyam Sechko Run', 'iran' => 'iRan Run', 'lyulin' => 'Lyulin Trail Run', 'malak se' => 'Malak Sechko Run',
		'palakaria' => 'Palakaria', 'палакария' => 'Palakaria', 'pancharevo' => 'Pancharevo Night Run',
		'pirin skyrun' => 'Pirin Skyrun', 'pirin vertical' => 'Pirin Vertical', 'simeonovo' => 'Simeonovo Run',
		'cactus' => 'The Cactus Run', 'christmas' => 'The Christmas Run', 'chrismas' => 'The Christmas Run', 'коледн' => 'The Christmas Run',
	);
	$b = mb_strtolower( $base );
	foreach ( $needles as $needle => $name ) {
		if ( false !== mb_strpos( $b, $needle ) ) {
			return $name;
		}
	}
	return trim( $base );
}

/**
 * The measured track of a race distance (data/tracks.json): same race, GPX
 * distance within 1 km of the results' distance; a track of that year wins.
 *
 * @return array{km: float, up: int}|null
 */
function tsr_runner_track( string $event_name, float $km, int $year ): ?array {
	static $by = null;
	if ( null === $by ) {
		$by = array();
		foreach ( tsr_tracks_events() as $event ) {
			$name = tsr_runner_event_name( (string) ( $event['name'] ?? '' ) );
			foreach ( (array) ( $event['tracks'] ?? array() ) as $t ) {
				if ( ! empty( $t['distance_km'] ) && isset( $t['ascent_m'] ) ) {
					$by[ $name ][] = array( (float) $t['distance_km'], (int) $t['ascent_m'], (int) ( $t['year'] ?? 0 ) );
				}
			}
		}
		// The half marathon's shorter distance runs the Buhovo Trail Run course.
		$by['Buhovo Half Marathon'] = array_merge( $by['Buhovo Half Marathon'] ?? array(), $by['Buhovo Trail Run'] ?? array() );
	}
	$best = null;
	foreach ( $by[ $event_name ] ?? array() as $t ) {
		$diff = abs( $t[0] - $km );
		if ( $diff > 1.0 ) {
			continue;
		}
		$score = array( $diff, $t[2] === $year ? 0 : 1 );
		if ( null === $best || $score < $best[0] ) {
			$best = array( $score, $t );
		}
	}
	return null === $best ? null : array( 'km' => $best[1][0], 'up' => $best[1][1] );
}

/** "1:02:03" → seconds, or null. */
function tsr_runner_seconds( string $time ): ?int {
	return preg_match( '/^(\d{1,3}):([0-5]\d):([0-5]\d)$/', $time, $m ) ? (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3] : null;
}

/** Seconds → "1:02:03". */
function tsr_runner_hms( int $s ): string {
	return sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 );
}

/** 15.0 → "15 км", 10.75 → "10,75 км". */
function tsr_runner_km( float $km ): string {
	return str_replace( '.', ',', rtrim( rtrim( number_format( $km, 2, '.', '' ), '0' ), '.' ) ) . ' км';
}

/** 26481 → "26 481". */
function tsr_runner_num( float $n ): string {
	return number_format( round( $n ), 0, ',', "\u{00a0}" );
}

/**
 * Calendar start times: race year → lower-case race name → timestamp
 * (evcal_srow holds the typed local time as a UTC timestamp).
 *
 * @return array<int, array<string, int>>
 */
function tsr_runner_calendar(): array {
	static $cal = null;
	if ( null === $cal ) {
		$cal = array();
		if ( post_type_exists( 'ajde_events' ) ) {
			foreach ( get_posts( array( 'post_type' => 'ajde_events', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids' ) ) as $eid ) {
				$title = html_entity_decode( get_the_title( $eid ), ENT_QUOTES, 'UTF-8' );
				$ts    = (int) get_post_meta( $eid, 'evcal_srow', true );
				$year  = tsr_title_year( $title ) ?? (int) gmdate( 'Y', $ts );
				$cal[ $year ][ tsr_runner_event_name( tsr_event_base_name( $title ) ) ] = $ts;
			}
		}
	}
	return $cal;
}

// ── Profile data ─────────────────────────────────────────────────────────────

/**
 * Starts of one runner with everything the profile shows, oldest first.
 *
 * @param list<array<string, mixed>> $cands Rows collected by page-runner.php.
 * @return list<array<string, mixed>>
 */
function tsr_runner_rows( array $cands ): array {
	$cal  = tsr_runner_calendar();
	$rows = array();
	$seen = array();
	foreach ( $cands as $c ) {
		$event = tsr_runner_event_name( (string) $c['event'] );
		$year  = (int) $c['year'];
		$km    = (float) $c['km'];
		$fin   = 'FIN' === $c['status'];
		$sec   = tsr_runner_seconds( (string) $c['time'] );
		$sec   = ( null !== $sec && $sec > 0 ) ? $sec : null; // a 0:00:00 in the table is no time
		// The same result in two tables of one race (a republished table) is one start.
		$dup = implode( '|', array( $event, $year, $km, (string) $c['place'], (string) $c['time'], $c['status'] ) );
		if ( isset( $seen[ $dup ] ) ) {
			continue;
		}
		$seen[ $dup ] = true;
		$track = $km > 0 ? tsr_runner_track( $event, $km, $year ) : null;
		$ts    = $cal[ $year ][ $event ] ?? 0;
		$rows[] = array(
			'event'  => $event,
			'year'   => $year,
			'series' => (int) $c['series'],
			'order'  => $year * 10000 + ( $ts > 0 ? (int) gmdate( 'n', $ts ) * 100 + (int) gmdate( 'j', $ts ) : tsr_race_usual_month( (string) $c['event'] ) * 100 ),
			'id'     => (int) $c['post_id'],
			'km'     => $km,
			'cat'    => 'bonus' === $c['cat'] ? 'long' : (string) $c['cat'], // legacy 'bonus' = 21+ km
			'half'   => 'bonus' === $c['cat'],
			'place'  => $fin ? $c['place'] : null,
			'n'      => (int) $c['n'],
			'sec'    => $fin ? $sec : null,
			'status' => (string) $c['status'],
			'fin'    => $fin,
			'pct'    => ( $fin && null !== $c['place'] && $c['n'] > 0 ) ? (int) round( 100 * ( $c['n'] - $c['place'] ) / $c['n'] ) : null,
			'tkm'    => $track['km'] ?? null,
			'up'     => $track['up'] ?? null,
			'eff'    => ( $fin && null !== $sec && null !== $track ) ? $sec / 60 / ( $track['km'] + $track['up'] / 100 ) : null,
			'team'   => (string) $c['team'],
			'url'    => (string) $c['url'],
			'odd'    => false,
			'pr'     => false,
			'prev'   => $c['prev'] ?? null,
			'next'   => $c['next'] ?? null,
		);
	}
	usort( $rows, static fn( array $a, array $b ): int => array( $a['order'], $a['id'] ) <=> array( $b['order'], $b['id'] ) );

	// A time far faster than the runner's own level on comparable terrain
	// means the distance in the page title is wrong (a shortened course):
	// kept in the history, left out of records and averages.
	$eff = array_values( array_filter( array_column( $rows, 'eff' ), static fn( $e ): bool => null !== $e ) );
	if ( count( $eff ) >= 4 ) {
		sort( $eff );
		$median = $eff[ intdiv( count( $eff ), 2 ) ];
		foreach ( $rows as &$r ) {
			$r['odd'] = null !== $r['eff'] && $r['eff'] < 0.6 * $median;
		}
		unset( $r );
	}

	// Personal record per repeated course (same race + distance, 2+ finishes).
	$best = array();
	$runs = array();
	foreach ( $rows as $i => $r ) {
		if ( ! $r['fin'] || null === $r['sec'] || $r['km'] <= 0 || $r['odd'] ) {
			continue;
		}
		$k          = $r['event'] . '|' . $r['km'];
		$runs[ $k ] = ( $runs[ $k ] ?? 0 ) + 1;
		if ( ! isset( $best[ $k ] ) || $r['sec'] < $rows[ $best[ $k ] ]['sec'] ) {
			$best[ $k ] = $i;
		}
	}
	foreach ( $best as $k => $i ) {
		$rows[ $i ]['pr'] = $runs[ $k ] > 1;
	}
	return $rows;
}

/** Average of the non-null values of a column, or null. */
function tsr_runner_avg( array $rows, string $col ): ?float {
	$v = array_filter( array_column( $rows, $col ), static fn( $x ): bool => null !== $x );
	return array() === $v ? null : array_sum( $v ) / count( $v );
}

/** Kilometres of a start: the measured track, else the distance in the results. */
function tsr_runner_row_km( array $r ): float {
	return (float) ( $r['tkm'] ?? $r['km'] );
}

/** "5 старта" / "1 старт". */
function tsr_runner_count( int $n, string $one, string $many ): string {
	return $n . "\u{00a0}" . ( 1 === $n ? $one : $many );
}

/**
 * The runner's line in the season standings, if that table is cached
 * (it is computed by /klasiraniya/; the profile never recomputes it).
 *
 * @return array{rank:int, points:int, of:int}|null
 */
function tsr_runner_standing( string $name, int $season ): ?array {
	$hit = get_transient( sprintf( 'tsr_standings5_g%d_s%d', tsr_cache_gen(), $season ) );
	if ( ! is_array( $hit ) || ! isset( $hit['standings'] ) ) {
		return null;
	}
	foreach ( array( 'm', 'f' ) as $g ) {
		foreach ( (array) ( $hit['standings'][ $g ] ?? array() ) as $i => $a ) {
			if ( 0 === strcasecmp( (string) $a['name'], $name ) ) {
				return array( 'rank' => $i + 1, 'points' => (int) $a['points'], 'of' => count( $hit['standings'][ $g ] ) );
			}
		}
	}
	return null;
}

// ── Profile output ───────────────────────────────────────────────────────────

/**
 * Print the whole profile.
 *
 * @param list<array<string, mixed>> $rows  tsr_runner_rows().
 * @param list<array{0:string,1:int}>  $mates tsr_runner_mates(): offered first in "Сравни".
 */
function tsr_runner_profile_print( string $name, array $rows, array $mates = array(), string $index_url = '' ): void {
	$page = (string) get_permalink();
	$fins   = array_values( array_filter( $rows, static fn( array $r ): bool => $r['fin'] ) );
	$clean  = array_values( array_filter( $fins, static fn( array $r ): bool => ! $r['odd'] ) );
	$years  = array_values( array_unique( array_column( $rows, 'year' ) ) );
	$starts = count( $rows );
	$km     = array_sum( array_map( 'tsr_runner_row_km', $fins ) );
	$up     = (int) array_sum( array_column( $fins, 'up' ) );
	$podium = array_values( array_filter( $fins, static fn( array $r ): bool => null !== $r['place'] && $r['place'] <= 3 ) );
	$placed = array_values( array_filter( $fins, static fn( array $r ): bool => null !== $r['place'] ) );
	$best   = null;
	foreach ( $placed as $r ) {
		if ( null === $best || $r['place'] < $best['place'] ) {
			$best = $r;
		}
	}
	$avg_pct = tsr_runner_avg( $clean, 'pct' );
	$club    = '';
	$aka     = array();
	foreach ( $rows as $r ) {
		if ( '' !== $r['team'] ) {
			$club = $r['team'];
		}
	}
	foreach ( tsr_runner_alias_map() as $spelling => $canon ) {
		if ( $canon === $name && (string) $spelling !== mb_strtolower( $name ) ) {
			$aka[] = mb_convert_case( (string) $spelling, MB_CASE_TITLE );
		}
	}
	$last = $rows[ $starts - 1 ];

	// Current season = the newest season with results.
	$season = 0;
	foreach ( tsr_results_index() as $e ) {
		$season = max( $season, (int) $e['series'] );
	}
	$cur  = array_values( array_filter( $rows, static fn( array $r ): bool => $r['series'] === $season ) );
	$prev = array_values( array_filter( $rows, static fn( array $r ): bool => $r['series'] === $season - 1 ) );
	$cal  = tsr_runner_calendar()[ $season ] ?? array();
	asort( $cal );
	$now  = time();
	$next = null;
	foreach ( $cal as $ev => $ts ) {
		if ( $ts > $now ) {
			$next = array( 'event' => $ev, 'ts' => $ts );
			break;
		}
	}
	?>

	<section class="tsr-rp-summary" aria-label="Обобщение">
		<p class="tsr-rp-kicker">Профил на бегач</p>
		<h2 class="tsr-rp-name"><?php echo esc_html( $name ); ?></h2>
		<p class="tsr-rp-sub">
			<?php
			echo esc_html( tsr_runner_count( count( $years ), 'сезон', 'сезона' ) . ' · от ' . min( $years ) . ' г.' );
			if ( '' !== $club ) {
				echo ' · клуб <b>' . esc_html( $club ) . '</b>';
			}
			?>
		</p>
		<?php if ( array() !== $aka ) : ?>
			<p class="tsr-rp-aka">В протоколите и като: <?php echo esc_html( implode( ', ', array_slice( $aka, 0, 3 ) ) ); ?></p>
		<?php endif; ?>

		<p class="tsr-rp-insight">
			<?php
			$same = array_values( array_filter( $clean, static fn( array $r ): bool => $r['cat'] === $last['cat'] && null !== $r['pct'] ) );
			$top  = array() !== $same ? max( array_column( $same, 'pct' ) ) : null;
			$what = '<b>' . esc_html( $last['event'] . ( $last['km'] > 0 ? ' ' . tsr_runner_km( $last['km'] ) : '' ) ) . '</b> (' . (int) $last['year'] . ')';
			$cats = array( 'short' => 'къса', 'medium' => 'средна', 'long' => 'дълга' );
			if ( 1 === $starts && $last['fin'] && null !== $last['pct'] ) {
				echo 'Първи старт в Trail Series: ' . $what . ' - място ' . (int) $last['place'] . ' от ' . (int) $last['n'] . '.'; // phpcs:ignore WordPress.Security.EscapeOutput -- parts escaped above.
			} elseif ( $last['fin'] && null !== $last['pct'] && ! $last['odd'] && count( $same ) >= 3 && $last['pct'] === $top && isset( $cats[ $last['cat'] ] ) ) {
				echo 'На ' . $what . ' изпревари <b>' . (int) $last['pct'] . '%</b> от финиширалите - най-доброто представяне на ' . esc_html( $cats[ $last['cat'] ] ) . ' дистанция от ' . count( $same ) . ' старта.'; // phpcs:ignore WordPress.Security.EscapeOutput
			} elseif ( $last['fin'] && null !== $last['pct'] ) {
				echo 'Последен старт: ' . $what . ' - място ' . (int) $last['place'] . ' от ' . (int) $last['n'] . ', пред ' . (int) $last['pct'] . '% от финиширалите.'; // phpcs:ignore WordPress.Security.EscapeOutput
			} else {
				echo 'Последен старт: ' . $what . '.'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			?>
		</p>

		<div class="tsr-rp-kpis">
			<?php
			$kpis = array(
				array( (string) $starts, 1 === $starts ? 'старт' : 'старта', tsr_runner_count( count( $fins ), 'финиш', 'финиша' ) . ' (' . (int) round( 100 * count( $fins ) / $starts ) . '%)' ),
				array( tsr_runner_num( $km ), 'км в състезания', $up > 0 ? 'по измерените трасета' : 'по дистанциите в протоколите' ),
				array( $up > 0 ? tsr_runner_num( $up ) : '-', 'м изкачване', $up >= 8849 ? str_replace( '.', ',', (string) ( floor( $up / 884.9 ) / 10 ) ) . ' × Еверест' : 'където има измерено трасе' ),
				array(
					(string) count( $podium ),
					1 === count( $podium ) ? 'подиум' : 'подиума',
					array() !== $podium
						? '🥇 ' . count( array_filter( $podium, static fn( $r ) => 1 === $r['place'] ) ) . ' · 🥈 ' . count( array_filter( $podium, static fn( $r ) => 2 === $r['place'] ) ) . ' · 🥉 ' . count( array_filter( $podium, static fn( $r ) => 3 === $r['place'] ) )
						: ( null !== $best ? 'най-близо: място ' . $best['place'] : '' ),
				),
				array( null !== $best ? (string) $best['place'] : '-', 'най-добро място', null !== $best ? $best['event'] . ' ' . $best['year'] : '' ),
				array( null !== $avg_pct ? round( $avg_pct ) . '%' : '-', 'среден процентил', 'изпреварени финиширали' ),
			);
			foreach ( $kpis as $k ) {
				printf( '<div class="tsr-rp-kpi"><div class="tsr-rp-kpi__n">%s</div><div class="tsr-rp-kpi__l">%s</div><div class="tsr-rp-kpi__s">%s</div></div>', esc_html( $k[0] ), esc_html( $k[1] ), esc_html( $k[2] ) );
			}
			?>
		</div>

		<?php tsr_runner_compare_picker( $name, 'vs', 'С кого да сравня ' . explode( ' ', $name )[0] . '?', $mates, $page, $index_url, array() ); ?>
	</section>

	<div class="tsr-rp-grid">

		<?php // ── Season ─────────────────────────────────────────────────── ?>
		<section class="tsr-rp-card" aria-labelledby="tsr-rp-season">
			<h2 id="tsr-rp-season"><?php echo esc_html( tsr_season_label( $season ) ); ?></h2>
			<p class="tsr-rp-card__sub">Къде си в момента и какво остава.</p>
			<?php
			// Owner 2026-11-28 (mockup approved): tiles, the next race as a block with the runner's history there,
			// and the season's races as a list (run / missed / upcoming) instead of struck-through chips.
			$done = array();
			foreach ( $cur as $r ) {
				if ( ! isset( $done[ $r['event'] ] ) || ( $r['fin'] && ! $done[ $r['event'] ]['fin'] ) ) {
					$done[ $r['event'] ] = $r;
				}
			}
			$ran      = count( array_filter( $done, static fn( array $r ): bool => (bool) $r['fin'] ) );
			$total    = max( count( $cal ), $ran );
			$left     = count( array_filter( $cal, static fn( int $ts ): bool => $ts > $now ) );
			$standing = array() !== $cur ? tsr_runner_standing( $name, $season ) : null;
			$rank_url = home_url( '/klasiraniya/' );
			?>
			<div class="tsr-rp-sn__tiles">
				<div class="tsr-rp-sn__tile"><small>Стартове</small><b><?php echo esc_html( $ran . ' от ' . $total ); ?></b><span><?php echo esc_html( $left > 0 ? ( 1 === $left ? 'остава 1 състезание' : 'остават ' . $left . ' състезания' ) : 'сезонът приключи' ); ?></span></div>
				<?php if ( null !== $standing ) : ?>
					<div class="tsr-rp-sn__tile"><small>Място в ранкинга</small><b><?php echo (int) $standing['rank']; ?></b><span><?php echo esc_html( 'от ' . $standing['of'] ); ?></span></div>
					<div class="tsr-rp-sn__tile"><small>Точки</small><b><?php echo (int) $standing['points']; ?></b><span><a href="<?php echo esc_url( $rank_url ); ?>">годишен ранкинг</a></span></div>
				<?php else : ?>
					<div class="tsr-rp-sn__tile"><small>Последен старт</small><b><?php echo (int) $last['year']; ?></b><span><?php echo esc_html( $last['event'] ); ?></span></div>
					<div class="tsr-rp-sn__tile"><small>Точки</small><b><?php echo array() === $cur ? '0' : '-'; // a start this season but the ranking cache is cold: do not claim 0 points. ?></b><span><a href="<?php echo esc_url( $rank_url ); ?>">годишен ранкинг</a></span></div>
				<?php endif; ?>
			</div>

			<?php if ( null !== $next ) : ?>
				<?php
				$there = array_reverse( array_values( array_filter( $rows, static fn( array $r ): bool => $r['event'] === $next['event'] ) ) );
				$ok    = array_values( array_filter( $there, static fn( array $r ): bool => $r['fin'] && null !== $r['sec'] && ! $r['odd'] ) );
				usort( $ok, static fn( array $a, array $b ): int => $a['sec'] <=> $b['sec'] );
				$days  = (int) ceil( ( $next['ts'] - $now ) / DAY_IN_SECONDS );
				?>
				<div class="tsr-rp-sn__next">
					<div class="tsr-rp-sn__k">Следващо състезание</div>
					<div class="tsr-rp-sn__h">
						<div class="tsr-rp-sn__n"><?php echo esc_html( $next['event'] ); ?></div>
						<div class="tsr-rp-sn__d"><?php echo esc_html( gmdate( 'j', $next['ts'] ) . ' ' . tsr_bg_month( (int) gmdate( 'n', $next['ts'] ) ) ); ?> · <?php echo $days <= 0 ? '<b>днес</b>' : ( 1 === $days ? '<b>утре</b>' : 'след <b>' . (int) $days . ' дни</b>' ); ?></div>
					</div>
					<div class="tsr-rp-sn__past">
						<?php if ( array() === $there ) : ?>
							Още не си го бягал.
						<?php else : ?>
							Бягал си го <b><?php echo esc_html( tsr_runner_count( count( $there ), 'път', 'пъти' ) ); ?></b>.
							<?php if ( array() !== $ok ) : ?>
								Най-добро време: <b><?php echo esc_html( tsr_runner_hms( $ok[0]['sec'] ) ); ?></b><?php echo esc_html( $ok[0]['km'] > 0 ? ' на ' . tsr_runner_km( $ok[0]['km'] ) : '' ); ?>.
							<?php endif; ?>
							<ul>
								<?php foreach ( array_slice( $there, 0, 4 ) as $r ) : ?>
									<li>
										<span><?php echo esc_html( $r['year'] . ( $r['km'] > 0 ? ' · ' . tsr_runner_km( $r['km'] ) : '' ) . ( ( $r['fin'] && null !== $r['place'] ) ? ' · място ' . $r['place'] . ' от ' . $r['n'] : '' ) ); ?></span>
										<span><?php echo esc_html( null !== $r['sec'] ? tsr_runner_hms( $r['sec'] ) : $r['status'] ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( array() !== $cal ) : ?>
				<ul class="tsr-rp-sn__races" aria-label="Състезания от сезона">
					<?php $ri = 0; ?>
					<?php foreach ( $cal as $ev => $ts ) : ?>
						<?php
						++$ri;
						$r       = $done[ $ev ] ?? null;
						$is_next = null !== $next && $next['event'] === $ev && null === $r;
						$medal   = ( null !== $r && $r['fin'] && null !== $r['place'] && $r['place'] >= 1 && $r['place'] <= 3 ) ? array( 1 => 'is-g', 2 => 'is-s', 3 => 'is-b' )[ (int) $r['place'] ] : '';
						?>
						<?php if ( null !== $r ) : ?>
							<li class="tsr-rp-sn__race">
								<span class="tsr-rp-sn__i <?php echo esc_attr( '' !== $medal ? $medal : ( $r['fin'] ? 'is-done' : '' ) ); ?>" aria-hidden="true"><?php echo '' !== $medal ? (int) $r['place'] : ( $r['fin'] ? '✓' : '–' ); ?></span>
								<span class="tsr-rp-sn__rn"><a href="<?php echo esc_url( $r['url'] ); ?>"><?php echo esc_html( $ev ); ?></a><?php if ( $r['pr'] ) : ?> <span class="tsr-rp-tag tsr-rp-tag--ok">личен рекорд</span><?php endif; ?></span>
								<span class="tsr-rp-sn__rt"><?php echo esc_html( null !== $r['sec'] ? tsr_runner_hms( $r['sec'] ) : $r['status'] ); ?></span>
								<span class="tsr-rp-sn__rm"><?php echo esc_html( ( $r['km'] > 0 ? tsr_runner_km( $r['km'] ) : '' ) . ( ( $r['fin'] && null !== $r['place'] ) ? ( $r['km'] > 0 ? ' · ' : '' ) . 'място ' . $r['place'] . ' от ' . $r['n'] : '' ) ); ?></span>
								<span class="tsr-rp-sn__rp"><?php echo $r['fin'] ? ( null !== $r['pct'] ? 'пред ' . (int) $r['pct'] . '%' : '' ) : 'без финиш'; ?></span>
							</li>
						<?php elseif ( $ts > $now ) : ?>
							<li class="tsr-rp-sn__race<?php echo $is_next ? ' is-next' : ' is-future'; ?>">
								<span class="tsr-rp-sn__i" aria-hidden="true"><?php echo (int) $ri; ?></span>
								<span class="tsr-rp-sn__rn"><?php echo esc_html( $ev ); ?></span>
								<span class="tsr-rp-sn__rt"></span>
								<span class="tsr-rp-sn__rm"><?php echo esc_html( gmdate( 'j', $ts ) . ' ' . tsr_bg_month( (int) gmdate( 'n', $ts ) ) ); ?></span>
								<span class="tsr-rp-sn__rp">предстои</span>
							</li>
						<?php else : ?>
							<li class="tsr-rp-sn__race is-miss">
								<span class="tsr-rp-sn__i" aria-hidden="true"><?php echo (int) $ri; ?></span>
								<span class="tsr-rp-sn__rn"><?php echo esc_html( $ev ); ?></span>
								<span class="tsr-rp-sn__rt"></span>
								<span class="tsr-rp-sn__rm">минало</span>
								<span class="tsr-rp-sn__rp">без участие</span>
							</li>
						<?php endif; ?>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( array() !== $cur && array() !== $prev ) : ?>
				<div class="tsr-rp-cmp" aria-label="Сравнение с миналия сезон">
					<?php
					$delta = static function ( float $a, float $b, string $unit ) use ( $season ): string {
						$d = $a - $b;
						if ( abs( $d ) < 0.5 ) {
							return '<em>без промяна</em>';
						}
						return sprintf( '<em class="%s">%s%d%s спрямо %d</em>', $d > 0 ? 'is-up' : 'is-down', $d > 0 ? '+' : '−', abs( round( $d ) ), esc_html( $unit ), $season - 1 );
					};
					$ck = array_sum( array_map( 'tsr_runner_row_km', array_filter( $cur, static fn( $r ) => $r['fin'] ) ) );
					$pk = array_sum( array_map( 'tsr_runner_row_km', array_filter( $prev, static fn( $r ) => $r['fin'] ) ) );
					$cp = tsr_runner_avg( array_filter( $cur, static fn( $r ) => ! $r['odd'] ), 'pct' );
					$pp = tsr_runner_avg( array_filter( $prev, static fn( $r ) => ! $r['odd'] ), 'pct' );
					// phpcs:disable WordPress.Security.EscapeOutput -- $delta() returns escaped markup.
					echo '<div><b>' . count( $cur ) . '</b><span>' . ( 1 === count( $cur ) ? 'старт' : 'старта' ) . '</span>' . $delta( count( $cur ), count( $prev ), '' ) . '</div>';
					echo '<div><b>' . esc_html( tsr_runner_num( $ck ) ) . '</b><span>км</span>' . $delta( $ck, $pk, ' км' ) . '</div>';
					if ( null !== $cp && null !== $pp ) {
						echo '<div><b>' . (int) round( $cp ) . '%</b><span>процентил</span>' . $delta( $cp, $pp, ' п.п.' ) . '</div>';
					}
					// phpcs:enable
					?>
				</div>
			<?php endif; ?>
		</section>

		<?php // ── Charts (drawn by js/runner-profile.js from the data below) ── ?>
		<?php if ( count( $fins ) >= 3 ) : ?>
			<section class="tsr-rp-card tsr-rp-chart" aria-labelledby="tsr-rp-form" hidden data-tsr-rp-chart>
				<h2 id="tsr-rp-form">Форма</h2>
				<p class="tsr-rp-card__sub">Всяко квадратче е един старт. Числото показва колко процента от финиширалите в същата дистанция и пол си изпреварил.</p>
				<div data-chart="form"></div>
				<ul class="tsr-rp-legend tsr-rp-legend--form"><li><i style="background:#0b4f6c"></i>90 и повече: в първите 10%</li><li><i style="background:#2f8fb5"></i>75–89: в първата четвърт</li><li><i style="background:#a9d8ea"></i>50–74: в горната половина</li><li><i style="background:#e3eef3;box-shadow:inset 0 0 0 1px #c5d3da"></i>под 50: в долната половина</li></ul>
				<p class="tsr-rp-readout" aria-live="polite">Докосни квадратче, за да видиш състезанието.</p>
			</section>
			<?php if ( count( $years ) >= 2 ) : ?>
				<section class="tsr-rp-card tsr-rp-chart" aria-labelledby="tsr-rp-vol" hidden data-tsr-rp-chart>
					<h2 id="tsr-rp-vol">Обем по години</h2>
					<p class="tsr-rp-card__sub">Километри в състезания; числото над колоната е броят стартове.</p>
					<div data-chart="volume"></div>
				</section>
				<section class="tsr-rp-card tsr-rp-chart" aria-labelledby="tsr-rp-pace" hidden data-tsr-rp-chart>
					<h2 id="tsr-rp-pace">Темпо спрямо терена</h2>
					<p class="tsr-rp-card__sub">Минути на „изравнен“ километър (100 м изкачване = 1 км). Сравнимо между различни трасета; по-ниско е по-бързо.</p>
					<div data-chart="pace"></div>
				</section>
			<?php endif; ?>
			<script type="application/json" id="tsr-rp-data"><?php
			echo wp_json_encode( // phpcs:ignore WordPress.Security.EscapeOutput -- JSON in a data block.
				array_map(
					static fn( array $r ): array => array( 'e' => $r['event'], 'y' => $r['year'], 'km' => $r['km'], 'k' => tsr_runner_row_km( $r ), 'cat' => $r['cat'], 'pl' => $r['place'], 'n' => $r['n'], 'sec' => $r['sec'], 'pct' => $r['pct'], 'eff' => null !== $r['eff'] ? round( $r['eff'], 3 ) : null, 'odd' => $r['odd'], 'fin' => $r['fin'] ),
					$rows
				),
				JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
			);
			?></script>
		<?php endif; ?>

		<?php // ── Achievements (owner-approved mockup 2026-11-27: goals, medals by kind and tier) ── ?>
		<?php
		// [ kind, medal text, title, note, earned, progress 0..1, tier, what is left, out of reach this season ]
		$badge  = static fn( string $kind, string $icon, string $title, string $note, bool $earned, float $prog = 1, string $tier = '', string $left = '', bool $off = false ): array => compact( 'kind', 'icon', 'title', 'note', 'earned', 'prog', 'tier', 'left', 'off' );
		$tier_of = static function ( int $v, array $steps ): string {
			$t = '';
			foreach ( $steps as $min => $name ) {
				if ( $v >= $min ) {
					$t = $name;
				}
			}
			return $t;
		};
		$next_txt = null !== $next ? 'Следващият: ' . $next['event'] . ', ' . gmdate( 'j', $next['ts'] ) . ' ' . tsr_bg_month_short( (int) gmdate( 'n', $next['ts'] ) ) . '.' : '';
		$badges   = array();

		// Starts: one medal for the highest step reached, the next step as a goal.
		$steps   = array( 10 => 'bronze', 25 => 'silver', 50 => 'gold', 100 => 'plat', 150 => 'plat' );
		$reached = 0;
		foreach ( array_keys( $steps ) as $t ) {
			if ( $starts >= $t ) {
				$reached = $t;
			}
		}
		if ( $reached > 0 ) {
			$badges[] = $badge( 'start', (string) $reached, $reached . ' старта', $rows[ $reached - 1 ]['event'] . ' ' . $rows[ $reached - 1 ]['year'], true, 1, $steps[ $reached ] );
		}
		foreach ( array_keys( $steps ) as $t ) {
			if ( $starts < $t ) {
				$badges[] = $badge( 'start', (string) $t, $t . ' старта', $starts . ' от ' . $t, false, $starts / $t, '', trim( 'Още ' . tsr_runner_count( $t - $starts, 'старт', 'старта' ) . '. ' . $next_txt ) );
				break;
			}
		}
		if ( array() !== $cal ) {
			$coll    = array_intersect( array_keys( $cal ), array_unique( array_column( $fins, 'event' ) ) );
			$missing = array_values( array_diff( array_keys( $cal ), $coll ) );
			$badges[] = array() === $missing
				? $badge( 'start', count( $cal ) . '/' . count( $cal ), 'Колекционер', 'финиш на всяко състезание от календара', true, 1, 'gold' )
				: $badge( 'start', count( $coll ) . '/' . count( $cal ), 'Колекционер', 'финиш на всяко състезание от календара', false, count( $coll ) / count( $cal ), '', 'Липсва' . ( count( $missing ) > 1 ? 'т' : '' ) . ': ' . implode( ', ', array_slice( $missing, 0, 3 ) ) . ( count( $missing ) > 3 ? ' и още ' . ( count( $missing ) - 3 ) : '' ) . '.' );
		}

		// Keeping at it.
		$streak = 1;
		for ( $i = count( $years ) - 1; $i > 0 && 1 === $years[ $i ] - $years[ $i - 1 ]; $i-- ) {
			++$streak;
		}
		if ( $streak >= 2 ) {
			$badges[] = $badge( 'keep', (string) $streak, $streak . ' поредни години', $years[ count( $years ) - $streak ] . '–' . max( $years ) . ', без прекъсване', true, 1, $tier_of( $streak, array( 2 => 'bronze', 4 => 'silver', 7 => 'gold' ) ) );
		}
		if ( $starts >= 5 && count( $fins ) === $starts ) {
			$badges[] = $badge( 'keep', '100%', 'Винаги до финала', $starts . ' от ' . $starts . ' старта завършени', true, 1, $tier_of( $starts, array( 5 => 'silver', 20 => 'gold', 50 => 'plat' ) ) );
		}
		if ( array() !== $cal ) {
			$left_ev = array();
			$missed  = array();
			foreach ( $cal as $ev => $ts ) {
				if ( ! isset( $done[ $ev ] ) ) {
					if ( $ts <= $now ) {
						$missed[] = $ev;
					} else {
						$left_ev[] = $ev;
					}
				}
			}
			$badges[] = array() === $missed && array() === $left_ev
				? $badge( 'keep', count( $cal ) . '/' . count( $cal ), 'Пълен сезон', $season . ': всички ' . count( $cal ) . ' състезания', true, 1, 'gold' )
				: ( array() !== $missed
					? $badge( 'keep', count( $done ) . '/' . count( $cal ), 'Пълен сезон', $season . ': пропуснат' . ( count( $missed ) > 1 ? 'и' : '' ) . ' ' . implode( ', ', array_slice( $missed, 0, 2 ) ) . ( count( $missed ) > 2 ? ' и още ' . ( count( $missed ) - 2 ) : '' ) . '. Опитай пак през ' . ( $season + 1 ) . '.', false, count( $done ) / count( $cal ), '', '', true )
					: $badge( 'keep', count( $done ) . '/' . count( $cal ), 'Пълен сезон', $season . ': ' . count( $done ) . ' от ' . count( $cal ) . ' състезания', false, count( $done ) / count( $cal ), '', 'Остава' . ( count( $left_ev ) > 1 ? 'т' : '' ) . ': ' . implode( ', ', $left_ev ) . '.' ) );
		}

		// Mountain.
		$cats_have = array_intersect( array( 'short', 'medium', 'long' ), array_unique( array_column( $fins, 'cat' ) ) );
		$cat_names = array( 'short' => 'къса', 'medium' => 'средна', 'long' => 'дълга' );
		$badges[]  = 3 === count( $cats_have )
			? $badge( 'mtn', 'К·С·Д', 'Всички дистанции', 'къса, средна и дълга', true, 1, 'gold' )
			: $badge( 'mtn', 'К·С·Д', 'Всички дистанции', count( $cats_have ) . ' от 3: къса, средна, дълга', false, count( $cats_have ) / 3, '', 'Липсва ' . implode( ' и ', array_map( static fn( string $c ): string => $cat_names[ $c ], array_values( array_diff( array_keys( $cat_names ), $cats_have ) ) ) ) . ' дистанция.' );
		$halves = array_values( array_filter( $fins, static fn( array $r ): bool => $r['half'] ) );
		if ( array() !== $halves ) {
			$badges[] = $badge( 'mtn', '21', 'Полумаратон в планината', $halves[0]['event'] . ', ' . $halves[0]['year'], true, 1, 'gold' );
		}
		if ( $up > 0 ) {
			$ev     = (int) floor( $up / 8849 );
			$with   = array_values( array_filter( $fins, static fn( array $r ): bool => null !== $r['up'] && $r['up'] > 0 ) );
			$per    = array() !== $with ? array_sum( array_column( $with, 'up' ) ) / count( $with ) : 0;
			$need   = ( $ev + 1 ) * 8849 - $up;
			if ( $ev >= 1 ) {
				$badges[] = $badge( 'mtn', $ev . '×', 1 === $ev ? 'Един Еверест' : $ev . ' Евереста', tsr_runner_num( $up ) . ' м изкачване', true, 1, $tier_of( $ev, array( 1 => 'bronze', 2 => 'silver', 5 => 'gold' ) ) );
			}
			$badges[] = $badge( 'mtn', ( $ev + 1 ) . '×', 0 === $ev ? 'Един Еверест' : ( $ev + 1 ) . ' Евереста', tsr_runner_num( $up ) . ' от ' . tsr_runner_num( ( $ev + 1 ) * 8849 ) . ' м', false, $up / ( ( $ev + 1 ) * 8849 ), '', 'Още ' . tsr_runner_num( $need ) . ' м изкачване' . ( $per > 0 ? ', около ' . tsr_runner_count( (int) ceil( $need / $per ), 'състезание', 'състезания' ) : '' ) . '.' );
		}

		// Results.
		if ( array() !== $podium ) {
			$wins     = count( array_filter( $podium, static fn( array $r ): bool => 1 === $r['place'] ) );
			$badges[] = $badge( 'res', (string) count( $podium ), 'На подиума', tsr_runner_count( count( $podium ), 'път', 'пъти' ) . ' в топ 3' . ( $wins > 0 ? ', ' . tsr_runner_count( $wins, 'победа', 'победи' ) : '' ), true, 1, $tier_of( count( $podium ), array( 1 => 'bronze', 5 => 'silver', 20 => 'gold' ) ) );
		}

		$earned = array_values( array_filter( $badges, static fn( array $b ): bool => $b['earned'] ) );
		$locked = array_values( array_filter( $badges, static fn( array $b ): bool => ! $b['earned'] ) );
		$goals  = array_values( array_filter( $locked, static fn( array $b ): bool => ! $b['off'] ) );
		usort( $goals, static fn( array $a, array $b ): int => $b['prog'] <=> $a['prog'] );
		$goals  = array_slice( $goals, 0, 2 );
		$kinds  = array( 'start' => 'Участия', 'keep' => 'Постоянство', 'mtn' => 'Планина', 'res' => 'Резултати' );
		$tiers  = array( 'bronze' => 'бронз', 'silver' => 'сребро', 'gold' => 'злато', 'plat' => 'платина' );
		$pct    = static fn( array $b ): string => ( preg_match( '#^\d+/\d+$#', $b['icon'] ) ? $b['icon'] : (int) floor( 100 * min( 1, $b['prog'] ) ) . '%' );
		?>
		<section class="tsr-rp-card tsr-rp-span tsr-ach" aria-labelledby="tsr-rp-badges">
			<div class="tsr-ach__head">
				<div>
					<h2 id="tsr-rp-badges">Постижения</h2>
					<p class="tsr-rp-card__sub">Цветът на медала показва вида, рамката показва нивото: бронз, сребро, злато, платина.</p>
				</div>
				<div class="tsr-ach__tally">
					<b><?php echo (int) count( $earned ); ?></b> от <?php echo (int) count( $badges ); ?>
					<span class="tsr-ach__segs" aria-hidden="true"><?php echo str_repeat( '<i class="is-on"></i>', count( $earned ) ) . str_repeat( '<i></i>', count( $locked ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				</div>
			</div>

			<?php if ( array() !== $goals ) : ?>
				<div class="tsr-ach__goals">
					<?php foreach ( $goals as $gi => $b ) : ?>
						<div class="tsr-ach__goal">
							<div class="tsr-ach__ring is-<?php echo esc_attr( $b['kind'] ); ?>" style="--p:<?php echo (int) round( 100 * min( 1, $b['prog'] ) ); ?>" role="img" aria-label="<?php echo esc_attr( 'Напредък ' . (int) floor( 100 * min( 1, $b['prog'] ) ) . '%' ); ?>"><span><?php echo esc_html( $pct( $b ) ); ?></span></div>
							<div class="tsr-ach__gt">
								<div class="tsr-ach__gk"><?php echo 0 === $gi ? 'Най-близо' : 'Следваща цел'; ?></div>
								<b><?php echo esc_html( $b['title'] ); ?></b>
								<span><?php echo esc_html( '' !== $b['left'] ? $b['left'] : $b['note'] ); ?></span>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( array() !== $earned ) : ?>
				<div class="tsr-ach__groups">
					<?php foreach ( $kinds as $k => $label ) : ?>
						<?php
						$in = array_values( array_filter( $earned, static fn( array $b ): bool => $b['kind'] === $k ) );
						if ( array() === $in ) {
							continue;
						}
						?>
						<div class="tsr-ach__grp is-<?php echo esc_attr( $k ); ?>">
							<h3><i aria-hidden="true"></i><?php echo esc_html( $label ); ?></h3>
							<ul class="tsr-ach__medals">
								<?php foreach ( $in as $b ) : ?>
									<li>
										<div class="tsr-ach__medal is-<?php echo esc_attr( $k ); ?> t-<?php echo esc_attr( '' !== $b['tier'] ? $b['tier'] : 'gold' ); ?>" aria-hidden="true"><?php echo esc_html( $b['icon'] ); ?><small><?php echo esc_html( $tiers[ '' !== $b['tier'] ? $b['tier'] : 'gold' ] ); ?></small></div>
										<b><?php echo esc_html( $b['title'] ); ?><span class="screen-reader-text"><?php echo esc_html( ', ' . $tiers[ '' !== $b['tier'] ? $b['tier'] : 'gold' ] ); ?></span></b>
										<span><?php echo esc_html( $b['note'] ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php
			// Owner 2026-11-28: how many starts ended as DNF and as DSQ, shown next to the achievements.
			$tsr_out = array_count_values( array_column( $rows, 'status' ) );
			?>
			<div class="tsr-ach__out">
				<h3>Без класиране</h3>
				<ul>
					<li><b><?php echo (int) ( $tsr_out['DNF'] ?? 0 ); ?></b><div><strong>DNF</strong><span>пъти без финиш</span></div></li>
					<li><b><?php echo (int) ( $tsr_out['DSQ'] ?? 0 ); ?></b><div><strong>DSQ</strong><span>пъти дисквалифициран</span></div></li>
				</ul>
			</div>

			<?php if ( array() !== $locked ) : ?>
				<div class="tsr-ach__locked">
					<h3>Предстоят</h3>
					<ul>
						<?php foreach ( $locked as $b ) : ?>
							<li class="<?php echo $b['off'] ? 'is-off' : ''; ?>">
								<div class="tsr-ach__lring is-<?php echo esc_attr( $b['kind'] ); ?>" style="--p:<?php echo (int) round( 100 * min( 1, $b['prog'] ) ); ?>" role="img" aria-label="<?php echo esc_attr( 'Напредък ' . (int) floor( 100 * min( 1, $b['prog'] ) ) . '%' ); ?>"><span><?php echo esc_html( $pct( $b ) ); ?></span></div>
								<div><b><?php echo esc_html( $b['title'] ); ?></b><span><?php echo esc_html( $b['note'] ); ?></span></div>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		</section>

		<?php // ── Personal records ───────────────────────────────────────── ?>
		<?php
		$courses = array();
		foreach ( $clean as $r ) {
			if ( null !== $r['sec'] && $r['km'] > 0 ) {
				$courses[ $r['event'] . '|' . $r['km'] ][] = $r;
			}
		}
		$courses = array_filter( $courses, static fn( array $a ): bool => count( $a ) >= 2 );
		uasort( $courses, static fn( array $a, array $b ): int => array( count( $b ), $b[ count( $b ) - 1 ]['year'] ) <=> array( count( $a ), $a[ count( $a ) - 1 ]['year'] ) );
		?>
		<?php if ( array() !== $courses ) : ?>
			<?php
			// Owner 2026-11-28 (mockup approved): one row per attempt (year, bar, time) instead of a sparkline.
			$tsr_diff = static fn( int $d ): string => $d >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $d, 3600 ), intdiv( $d % 3600, 60 ), $d % 60 ) : sprintf( '%d:%02d', intdiv( $d, 60 ), $d % 60 );
			?>
			<section class="tsr-rp-card" aria-labelledby="tsr-rp-prs">
				<h2 id="tsr-rp-prs">Лични рекорди</h2>
				<p class="tsr-rp-card__sub">Трасета, които си бягал поне два пъти. По-къса лента означава по-бързо време.</p>
				<ul class="tsr-rp-prs">
					<?php foreach ( array_slice( $courses, 0, 6 ) as $runs ) : ?>
						<?php
						$pr = $runs[0];
						foreach ( $runs as $r ) {
							if ( $r['sec'] < $pr['sec'] ) {
								$pr = $r;
							}
						}
						$la = $runs[ count( $runs ) - 1 ];
						$mx = max( array_column( $runs, 'sec' ) );
						// Best of the other attempts: what the record is compared with when the last start set it.
						$other = null;
						foreach ( $runs as $r ) {
							if ( $r !== $pr && ( null === $other || $r['sec'] < $other['sec'] ) ) {
								$other = $r;
							}
						}
						?>
						<li class="tsr-rp-pr2">
							<div class="tsr-rp-pr2__h">
								<div class="tsr-rp-pr2__c"><?php echo esc_html( $pr['event'] ); ?> <span>· <?php echo esc_html( tsr_runner_km( $pr['km'] ) ); ?></span></div>
								<div class="tsr-rp-pr2__best"><?php echo esc_html( tsr_runner_hms( $pr['sec'] ) ); ?><small>рекорд · <?php echo (int) $pr['year']; ?></small></div>
							</div>
							<?php foreach ( $runs as $r ) : ?>
								<div class="tsr-rp-try<?php echo $r === $pr ? ' is-pr' : ''; ?>">
									<span class="tsr-rp-try__y"><?php echo (int) $r['year']; ?></span>
									<span class="tsr-rp-try__b" aria-hidden="true"><i style="width:<?php echo esc_attr( (string) round( 100 * $r['sec'] / $mx, 1 ) ); ?>%"></i></span>
									<span class="tsr-rp-try__t"><?php echo esc_html( tsr_runner_hms( $r['sec'] ) ); ?></span>
									<?php if ( $r === $pr ) : ?>
										<span class="tsr-rp-tag tsr-rp-tag--ok">рекорд</span>
									<?php else : ?>
										<span class="tsr-rp-tag tsr-rp-tag--diff">+<?php echo esc_html( $tsr_diff( $r['sec'] - $pr['sec'] ) ); ?></span>
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
							<p class="tsr-rp-pr2__say">
								<?php if ( $la === $pr && null !== $other && $other['sec'] > $pr['sec'] ) : ?>
									Последното участие е и най-бързото: <b>с <?php echo esc_html( $tsr_diff( $other['sec'] - $pr['sec'] ) ); ?> по-бързо</b> от <?php echo (int) $other['year']; ?>.
								<?php elseif ( $la['sec'] === $pr['sec'] ) : ?>
									Последното участие (<?php echo (int) $la['year']; ?>) е <b>със същото време</b> като рекорда.
								<?php else : ?>
									Последно участие (<?php echo (int) $la['year']; ?>): <b><?php echo esc_html( $tsr_diff( $la['sec'] - $pr['sec'] ) ); ?> по-бавно</b> от рекорда.
								<?php endif; ?>
							</p>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<?php // ── History ────────────────────────────────────────────────── ?>
		<section class="tsr-rp-card<?php echo array() === $courses ? ' tsr-rp-span' : ''; ?>" aria-labelledby="tsr-rp-hist">
			<h2 id="tsr-rp-hist">История на стартовете</h2>
			<p class="tsr-rp-card__sub">Всеки старт: място, време и колко от финиширалите си изпреварил.</p>
			<?php
			$tsr_medal = static fn( array $r ): string => ( $r['fin'] && null !== $r['place'] && $r['place'] >= 1 && $r['place'] <= 3 ) ? array( 1 => 'is-g', 2 => 'is-s', 3 => 'is-b' )[ (int) $r['place'] ] : '';
			?>
			<?php foreach ( array_reverse( $years ) as $yi => $year ) : ?>
				<?php
				$list = array_reverse( array_values( array_filter( $rows, static fn( array $r ): bool => $r['year'] === $year ) ) );
				$ykm  = array_sum( array_map( 'tsr_runner_row_km', array_filter( $list, static fn( $r ) => $r['fin'] ) ) );
				?>
				<details class="tsr-rp-year tsr-rp-year--v2"<?php echo 0 === $yi ? ' open' : ''; ?>>
					<summary>
						<b class="tsr-rp-year__y"><?php echo $year > 0 ? (int) $year : 'Без година'; ?></b>
						<span class="tsr-rp-year__m"><?php echo esc_html( tsr_runner_count( count( $list ), 'старт', 'старта' ) . ' · ' . round( $ykm ) . ' км' ); ?></span>
						<em class="tsr-rp-year__w" aria-hidden="true">
							<?php foreach ( array_reverse( $list ) as $r ) : ?>
								<i class="<?php echo esc_attr( $tsr_medal( $r ) ); ?>"><?php echo ( $r['fin'] && null !== $r['place'] ) ? (int) $r['place'] : '–'; ?></i>
							<?php endforeach; ?>
						</em>
					</summary>
					<?php foreach ( $list as $r ) : ?>
						<?php $placed = $r['fin'] && null !== $r['place']; ?>
						<div class="tsr-rp-run2<?php echo null === $r['sec'] ? ' is-out' : ''; ?>">
							<div class="tsr-rp-run2__p">
								<b class="<?php echo esc_attr( $tsr_medal( $r ) ); ?>"><?php echo $placed ? (int) $r['place'] : '–'; ?></b>
								<?php if ( $r['n'] > 0 ) : ?><small><?php echo esc_html( 'от ' . $r['n'] ); ?></small><?php endif; ?>
							</div>
							<div class="tsr-rp-run2__e">
								<a href="<?php echo esc_url( $r['url'] ); ?>"><?php echo esc_html( $r['event'] ); ?></a>
								<?php if ( $r['pr'] ) : ?><span class="tsr-rp-tag tsr-rp-tag--ok">личен рекорд</span><?php endif; ?>
								<?php if ( $r['odd'] ) : ?><span class="tsr-rp-tag tsr-rp-tag--warn" title="Времето не отговаря на дистанцията в протокола">скъсено трасе?</span><?php endif; ?>
							</div>
							<div class="tsr-rp-run2__t"><?php echo esc_html( null !== $r['sec'] ? tsr_runner_hms( $r['sec'] ) : $r['status'] ); ?></div>
							<div class="tsr-rp-run2__k"><?php echo esc_html( ( $r['km'] > 0 ? tsr_runner_km( $r['km'] ) : 'дистанция -' ) . ( null !== $r['up'] ? ' · ' . $r['up'] . ' м изкачване' : '' ) ); ?></div>
							<div class="tsr-rp-run2__pc">
								<?php if ( null !== $r['pct'] ) : ?>
									пред <b><?php echo (int) $r['pct']; ?>%</b> от финиширалите
								<?php elseif ( ! $r['fin'] ) : ?>
									без финиш
								<?php endif; ?>
							</div>
							<?php if ( null !== $r['pct'] ) : ?>
								<div class="tsr-rp-bar" aria-hidden="true"><i style="width:<?php echo (int) max( 2, $r['pct'] ); ?>%"></i></div>
							<?php endif; ?>
							<?php
							// Owner 2026-11-27: compare with the finisher just ahead / just behind.
							$nb = array();
							foreach ( array( 'prev' => 'пред теб', 'next' => 'след теб' ) as $side => $label ) {
								$o = $r[ $side ];
								if ( is_array( $o ) && $o[0] !== $name ) {
									$gap  = ( null !== $r['sec'] && null !== $o[1] && $o[1] > 0 ) ? tsr_runner_gap( $o[1] - $r['sec'] ) : '';
									$nb[] = sprintf(
										'<a href="%s" rel="nofollow">%s</a> (%s)',
										esc_url( add_query_arg( array( 'runner' => rawurlencode( $name ), 'vs' => rawurlencode( $o[0] ) ), $page ) ),
										esc_html( $o[0] ),
										esc_html( $label . ( '' !== $gap ? ', ' . $gap : '' ) )
									);
								}
							}
							if ( array() !== $nb ) {
								echo '<div class="tsr-rp-run2__vs">Сравни се с: ' . implode( ' · ', $nb ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
							}
							?>
						</div>
					<?php endforeach; ?>
				</details>
			<?php endforeach; ?>
		</section>

	</div><!-- .tsr-rp-grid -->

	<?php
	// Merging / splitting profiles is done by the organisers on request.
	$mail = 'mailto:info@trailseries.bg?subject=' . rawurlencode( 'Профил на бегач: ' . $name ) . '&body=' . rawurlencode( "Здравейте,\n\nпрофилът „{$name}“ в trailseries.bg не е точен:\n\n[ ] липсват мои резултати (под друго изписване на името: ...)\n[ ] в профила има чужди резултати (състезание и година: ...)\n\n" . home_url( '/runner/?runner=' . rawurlencode( $name ) ) );
	?>
	<p class="tsr-rp-report">
		Липсват твои резултати или виждаш чужди? Имената се обединяват автоматично само когато данните са еднозначни.
		Пиши ни на <a href="<?php echo esc_url( $mail ); ?>">info@trailseries.bg</a> и ще го оправим.
	</p>
	<?php
}
