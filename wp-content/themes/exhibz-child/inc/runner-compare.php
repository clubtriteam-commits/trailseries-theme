<?php
declare( strict_types=1 );
/**
 * Runner comparison (/runner/?runner=A&vs=B[&vs2=C]), owner-approved mockup
 * 2026-11-27 (docs/mockups/runner-compare.html): head-to-head by pairs,
 * common races, career numbers, starts and streaks per race, records on
 * shared courses, form by year.
 *
 * Everything is computed from tsr_runner_rows(); nothing is stored.
 * Head-to-head counts only starts on the same race, year and distance, and
 * compares times (not places: places are per gender table).
 *
 * @package exhibz-child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Time difference in seconds → "+3:17" / "−1:05" / "+1:02:03". */
function tsr_runner_gap( int $d ): string {
	$a = abs( $d );
	$t = $a >= 3600 ? tsr_runner_hms( $a ) : sprintf( '%d:%02d', intdiv( $a, 60 ), $a % 60 );
	return ( $d < 0 ? '−' : '+' ) . $t;
}

/** 4.47 min → "4:28". */
function tsr_runner_pace( float $min ): string {
	$s = (int) round( $min * 60 );
	return sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
}

/**
 * The compare form: a collapsed panel with the runner search (same
 * autocomplete as the main search) and the runners met most often.
 *
 * @param string                      $slot  Query param the picked name goes to ('vs' or 'vs2').
 * @param list<array{0:string,1:int}> $mates Shortcuts, [ name, races together ].
 * @param array<string,string>        $keep  Other query params to keep (e.g. vs when adding vs2).
 */
function tsr_runner_compare_picker( string $name, string $slot, string $label, array $mates, string $page, string $index_url, array $keep, string $button = 'Сравни с друг бегач' ): void {
	$id = 'tsr-cmp-' . $slot;
	?>
	<details class="tsr-cmp-open">
		<summary class="tsr-cmp-btn">
			<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 4 3 8l4 4"/><path d="M3 8h13"/><path d="m17 20 4-4-4-4"/><path d="M21 16H8"/></svg>
			<?php echo esc_html( $button ); ?>
		</summary>
		<div class="tsr-cmp-pick">
			<form class="tsr-runner-search tsr-cmp-form" method="get" action="<?php echo esc_url( $page ); ?>" data-tsr-runner-search data-index="<?php echo esc_url( $index_url ); ?>">
				<input type="hidden" name="runner" value="<?php echo esc_attr( $name ); ?>">
				<?php foreach ( $keep as $k => $v ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
				<?php endforeach; ?>
				<label class="tsr-cmp-pick__l" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<input id="<?php echo esc_attr( $id ); ?>" class="tsr-runner-search__input" type="search" name="<?php echo esc_attr( $slot ); ?>" data-tsr-rs-input placeholder="Име и фамилия" autocomplete="off" autocorrect="off" autocapitalize="none" enterkeyhint="search" spellcheck="false" required>
				<button class="tsr-runner-search__btn" type="submit">Сравни</button>
			</form>
			<?php if ( array() !== $mates ) : ?>
				<p class="tsr-cmp-pick__h">Бягали сте заедно</p>
				<ul class="tsr-cmp-mates">
					<?php foreach ( $mates as $m ) : ?>
						<li><a href="<?php echo esc_url( add_query_arg( array_merge( array( 'runner' => rawurlencode( $name ) ), array_map( 'rawurlencode', $keep ), array( $slot => rawurlencode( $m[0] ) ) ), $page ) ); ?>" rel="nofollow"><b><?php echo esc_html( $m[0] ); ?></b><span><?php echo esc_html( tsr_runner_count( $m[1], 'общо състезание', 'общи състезания' ) ); ?></span></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	</details>
	<?php
}

/**
 * Years each race was held (has results), by race name.
 *
 * @return array<string, list<int>>
 */
function tsr_runner_held_years(): array {
	static $held = null;
	if ( null === $held ) {
		$held = array();
		foreach ( tsr_results_index() as $e ) {
			$y = (int) $e['season'];
			if ( $y > 0 && '' !== $e['event_base'] ) {
				$held[ tsr_runner_event_name( $e['event_base'] ) ][ $y ] = true;
			}
		}
		foreach ( $held as $k => $ys ) {
			$ys = array_keys( $ys );
			sort( $ys );
			$held[ $k ] = $ys;
		}
	}
	return $held;
}

/**
 * Longest run of consecutive editions of a race (as held, so a cancelled
 * year does not break it) that the runner started.
 *
 * @param list<int> $years Years the runner started this race.
 * @return array{0:int,1:int,2:int} [ length, first year, last year ]
 */
function tsr_runner_streak( string $event, array $years ): array {
	$mine = array_flip( $years );
	$held = tsr_runner_held_years()[ $event ] ?? array();
	$held = array_values( array_unique( array_merge( $held, $years ) ) );
	sort( $held );
	$best = array( 0, 0, 0 );
	$run  = 0;
	$from = 0;
	foreach ( $held as $y ) {
		if ( isset( $mine[ $y ] ) ) {
			if ( 0 === $run ) {
				$from = $y;
			}
			++$run;
			if ( $run > $best[0] ) {
				$best = array( $run, $from, $y );
			}
		} else {
			$run = 0;
		}
	}
	return $best;
}

/**
 * Summary numbers of one runner for the comparison.
 *
 * @param list<array<string,mixed>> $rows tsr_runner_rows().
 * @return array<string,mixed>
 */
function tsr_runner_cmp_stats( array $rows ): array {
	$fins  = array_values( array_filter( $rows, static fn( array $r ): bool => $r['fin'] ) );
	$clean = array_values( array_filter( $fins, static fn( array $r ): bool => ! $r['odd'] ) );
	$years = array_values( array_unique( array_column( $rows, 'year' ) ) );
	sort( $years );
	$races = array(); // "event|year" → the start (a finish with a time wins over another start there)
	foreach ( $rows as $r ) {
		$k = $r['event'] . '|' . $r['year'];
		if ( ! isset( $races[ $k ] ) || ( null === $races[ $k ]['sec'] && null !== $r['sec'] ) ) {
			$races[ $k ] = $r;
		}
	}
	return array(
		'starts' => count( $rows ),
		'fins'   => count( $fins ),
		'years'  => $years,
		'km'     => array_sum( array_map( 'tsr_runner_row_km', $fins ) ),
		'up'     => (int) array_sum( array_column( $fins, 'up' ) ),
		'podium' => count( array_filter( $fins, static fn( array $r ): bool => null !== $r['place'] && $r['place'] <= 3 ) ),
		'wins'   => count( array_filter( $fins, static fn( array $r ): bool => 1 === $r['place'] ) ),
		'pct'    => tsr_runner_avg( $clean, 'pct' ),
		'eff'    => tsr_runner_avg( $clean, 'eff' ),
		'races'  => $races,
	);
}

/** Two starts on the same distance with a usable time each. */
function tsr_runner_cmp_same( array $a, array $b ): bool {
	return $a['km'] > 0 && abs( $a['km'] - $b['km'] ) < 0.05
		&& null !== $a['sec'] && null !== $b['sec'] && ! $a['odd'] && ! $b['odd'];
}

/**
 * Print the comparison of 2–3 runners.
 *
 * @param list<array{name:string, rows:list<array<string,mixed>>}> $people First one is the profile owner.
 */
function tsr_runner_compare_print( array $people, string $page, string $index_url ): void {
	$people = array_slice( $people, 0, 3 );
	$n      = count( $people );
	$keys   = array( 'a', 'b', 'c' );
	$st     = array_map( static fn( array $p ): array => tsr_runner_cmp_stats( $p['rows'] ), $people );
	$firsts = array_map( static fn( array $p ): string => explode( ' ', $p['name'] )[0], $people );
	$short  = count( array_unique( $firsts ) ) === $n ? $firsts : array_column( $people, 'name' );
	$names  = array_column( $people, 'name' );

	// Link to the same comparison with other people in it.
	$link = static function ( array $list ) use ( $page ): string {
		$list = array_values( $list );
		$args = array( 'runner' => rawurlencode( $list[0] ) );
		if ( isset( $list[1] ) ) {
			$args['vs'] = rawurlencode( $list[1] );
		}
		if ( isset( $list[2] ) ) {
			$args['vs2'] = rawurlencode( $list[2] );
		}
		return add_query_arg( $args, $page );
	};
	$dot = static fn( int $i ): string => '<i class="tsr-cmp-dot is-' . $keys[ $i ] . '" aria-hidden="true"></i>';

	// ── Pairs: common races and head-to-head ──
	$pairs = array();
	for ( $i = 0; $i < $n; $i++ ) {
		for ( $j = $i + 1; $j < $n; $j++ ) {
			$common = array_values( array_intersect( array_keys( $st[ $i ]['races'] ), array_keys( $st[ $j ]['races'] ) ) );
			$w      = array( 0, 0 );
			$gaps   = array();
			foreach ( $common as $k ) {
				$a = $st[ $i ]['races'][ $k ];
				$b = $st[ $j ]['races'][ $k ];
				if ( tsr_runner_cmp_same( $a, $b ) && $a['sec'] !== $b['sec'] ) {
					++$w[ $a['sec'] < $b['sec'] ? 0 : 1 ];
					$gaps[] = $b['sec'] - $a['sec'];
				}
			}
			$pairs[] = array( 'i' => $i, 'j' => $j, 'common' => $common, 'w' => $w, 'gap' => array() !== $gaps ? (int) round( array_sum( $gaps ) / count( $gaps ) ) : null );
		}
	}
	$all = array_keys( $st[0]['races'] );
	for ( $i = 1; $i < $n; $i++ ) {
		$all = array_values( array_intersect( $all, array_keys( $st[ $i ]['races'] ) ) );
	}
	// Tabs of common races: everyone first (3 runners), then each pair.
	$groups = array();
	if ( 3 === $n ) {
		$groups[] = array( 'who' => array( 0, 1, 2 ), 'keys' => $all, 'label' => 'И тримата' );
	}
	foreach ( $pairs as $p ) {
		$groups[] = array( 'who' => array( $p['i'], $p['j'] ), 'keys' => $p['common'], 'label' => '' );
	}
	?>

	<section class="tsr-rp-summary tsr-cmp-head" aria-labelledby="tsr-cmp-title">
		<p class="tsr-rp-kicker" id="tsr-cmp-title">Сравнение на бегачи</p>
		<div class="tsr-cmp-names tsr-cmp-names--<?php echo (int) $n; ?>">
			<?php foreach ( $people as $i => $p ) : ?>
				<?php
				$ys   = $st[ $i ]['years'];
				$rest = $names;
				unset( $rest[ $i ] );
				?>
				<div class="tsr-cmp-who is-<?php echo esc_attr( $keys[ $i ] ); ?>">
					<h2><a href="<?php echo esc_url( add_query_arg( 'runner', rawurlencode( $p['name'] ), $page ) ); ?>"><?php echo esc_html( $p['name'] ); ?></a></h2>
					<p><?php echo esc_html( tsr_runner_count( $st[ $i ]['starts'], 'старт', 'старта' ) . ' · ' . tsr_runner_count( count( $ys ), 'сезон', 'сезона' ) . ' · ' . ( min( $ys ) === max( $ys ) ? min( $ys ) : min( $ys ) . '–' . max( $ys ) ) ); ?></p>
					<a class="tsr-cmp-who__x" href="<?php echo esc_url( 1 === count( $rest ) ? add_query_arg( 'runner', rawurlencode( (string) reset( $rest ) ), $page ) : $link( $rest ) ); ?>" rel="nofollow">махни</a>
				</div>
			<?php endforeach; ?>
			<?php if ( 2 === $n ) : ?>
				<div class="tsr-cmp-add">
					<?php tsr_runner_compare_picker( $names[0], 'vs2', 'Трети бегач за сравнението', array(), $page, $index_url, array( 'vs' => $names[1] ), '+1 Добави бегач' ); ?>
				</div>
			<?php endif; ?>
		</div>

		<div class="tsr-cmp-pairs">
			<?php foreach ( $pairs as $p ) : ?>
				<?php $same = $p['w'][0] + $p['w'][1]; ?>
				<div class="tsr-cmp-pair">
					<div class="tsr-cmp-pair__n"><?php echo $dot( $p['i'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo esc_html( $short[ $p['i'] ] ); ?></div>
					<div class="tsr-cmp-pair__s"><?php echo esc_html( $p['w'][0] . ' : ' . $p['w'][1] ); ?>
						<small><?php echo esc_html( tsr_runner_count( count( $p['common'] ), 'общо състезание', 'общи състезания' ) . ( $same > 0 ? ', ' . $same . ' на една дистанция' : '' ) ); ?></small>
					</div>
					<div class="tsr-cmp-pair__n"><?php echo esc_html( $short[ $p['j'] ] ); ?><?php echo $dot( $p['j'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				</div>
			<?php endforeach; ?>
		</div>

		<p class="tsr-rp-insight">
			<?php
			if ( 2 === $n ) {
				$p = $pairs[0];
				if ( array() === $p['common'] ) {
					echo esc_html( 'Още не са бягали на едно и също състезание.' );
				} else {
					echo esc_html( 'Бягали са на едно и също състезание ' . tsr_runner_count( count( $p['common'] ), 'път', 'пъти' ) . '.' );
					if ( null !== $p['gap'] && 0 !== $p['gap'] ) {
						echo ' На една дистанция средната разлика е <b>' . esc_html( ltrim( tsr_runner_gap( $p['gap'] ), '+−' ) . ' мин' ) . '</b> в полза на ' . esc_html( $short[ $p['gap'] > 0 ? 0 : 1 ] ) . '.';
					}
				}
			} else {
				$most = $pairs[0];
				foreach ( $pairs as $p ) {
					if ( count( $p['common'] ) > count( $most['common'] ) ) {
						$most = $p;
					}
				}
				echo esc_html( array() === $all ? 'Тримата още не са били заедно на едно състезание.' : 'Тримата са били заедно на едно и също състезание ' . tsr_runner_count( count( $all ), 'път', 'пъти' ) . '.' );
				if ( array() !== $most['common'] ) {
					echo ' Най-често се срещат ' . esc_html( $short[ $most['i'] ] . ' и ' . $short[ $most['j'] ] ) . ': <b>' . esc_html( tsr_runner_count( count( $most['common'] ), 'общо състезание', 'общи състезания' ) ) . '</b>.';
				}
			}
			?>
		</p>
	</section>

	<div class="tsr-rp-grid tsr-cmp">

		<?php // ── Common races ── ?>
		<section class="tsr-rp-card" aria-labelledby="tsr-cmp-common" data-tsr-cmp-tabs>
			<h2 id="tsr-cmp-common">Общи състезания</h2>
			<p class="tsr-rp-card__sub">Подредени по време. Сиво е друга дистанция, тя не се брои в резултата горе.</p>
			<?php if ( count( $groups ) > 1 ) : ?>
				<div class="tsr-cmp-tabs" role="tablist" aria-label="Кои общи състезания" hidden>
					<?php foreach ( $groups as $gi => $g ) : ?>
						<button class="tsr-cmp-tab" type="button" role="tab" id="tsr-cmp-tab-<?php echo (int) $gi; ?>" aria-controls="tsr-cmp-panel-<?php echo (int) $gi; ?>" aria-selected="<?php echo 0 === $gi ? 'true' : 'false'; ?>">
							<?php
							if ( '' !== $g['label'] ) {
								echo esc_html( $g['label'] );
							} else {
								foreach ( $g['who'] as $w ) {
									echo $dot( $w ); // phpcs:ignore WordPress.Security.EscapeOutput
								}
								echo '<span class="screen-reader-text">' . esc_html( implode( ' и ', array_map( static fn( int $w ): string => $short[ $w ], $g['who'] ) ) ) . '</span>';
							}
							echo ' · ' . count( $g['keys'] );
							?>
						</button>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<?php foreach ( $groups as $gi => $g ) : ?>
				<div class="tsr-cmp-panel" id="tsr-cmp-panel-<?php echo (int) $gi; ?>" role="tabpanel" aria-labelledby="tsr-cmp-tab-<?php echo (int) $gi; ?>">
					<?php if ( count( $groups ) > 1 ) : ?>
						<h3 class="tsr-cmp-panel__h"><?php echo esc_html( implode( ', ', array_map( static fn( int $w ): string => $short[ $w ], $g['who'] ) ) ); ?></h3>
					<?php endif; ?>
					<?php if ( array() === $g['keys'] ) : ?>
						<p class="tsr-cmp-empty">Няма общо състезание.</p>
					<?php endif; ?>
					<?php
					$ks = $g['keys'];
					usort( $ks, static fn( string $x, string $y ): int => $st[ $g['who'][0] ]['races'][ $y ]['order'] <=> $st[ $g['who'][0] ]['races'][ $x ]['order'] );
					foreach ( $ks as $k ) :
						$res = array();
						$kms = array();
						foreach ( $g['who'] as $w ) {
							$r     = $st[ $w ]['races'][ $k ];
							$res[] = array( $w, $r );
							$kms[ (string) $r['km'] ] = ( $kms[ (string) $r['km'] ] ?? 0 ) + 1;
						}
						arsort( $kms );
						$main = (float) array_key_first( $kms );
						$ref  = $res[0][1];
						foreach ( $res as $x ) {
							if ( abs( $x[1]['km'] - $main ) < 0.05 ) {
								$ref = $x[1];
								break;
							}
						}
						usort(
							$res,
							static fn( array $x, array $y ): int => array( abs( $x[1]['km'] - $main ) < 0.05 ? 0 : 1, $x[1]['sec'] ?? PHP_INT_MAX ) <=> array( abs( $y[1]['km'] - $main ) < 0.05 ? 0 : 1, $y[1]['sec'] ?? PHP_INT_MAX )
						);
						?>
						<div class="tsr-cmp-race">
							<div class="tsr-cmp-race__t">
								<a href="<?php echo esc_url( $ref['url'] ); ?>"><?php echo esc_html( $ref['event'] . ' ' . $ref['year'] ); ?></a>
								<span><?php echo esc_html( ( $main > 0 ? tsr_runner_km( $main ) : '' ) . ( null !== $ref['up'] ? ' · ' . $ref['up'] . ' м D+' : '' ) ); ?></span>
							</div>
							<?php foreach ( $res as $x ) : ?>
								<?php
								$r   = $x[1];
								$off = abs( $r['km'] - $main ) >= 0.05;
								?>
								<div class="tsr-cmp-res<?php echo $off ? ' is-off' : ''; ?>">
									<?php echo $dot( $x[0] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
									<span class="tsr-cmp-res__n"><?php echo esc_html( $short[ $x[0] ] ); ?><?php if ( $off && $r['km'] > 0 ) : ?> <span class="tsr-rp-tag"><?php echo esc_html( tsr_runner_km( $r['km'] ) ); ?></span><?php endif; ?></span>
									<span class="tsr-cmp-res__t"><?php echo esc_html( null !== $r['sec'] ? tsr_runner_hms( $r['sec'] ) : ( $r['fin'] ? '-' : $r['status'] ) ); ?></span>
									<span class="tsr-cmp-res__p"><?php echo esc_html( null !== $r['place'] ? 'място ' . $r['place'] . ' от ' . $r['n'] : '' ); ?></span>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		</section>

		<?php // ── Career ── ?>
		<?php
		$metrics = array(
			array( 'Участия', array_map( static fn( array $s ): ?float => (float) $s['starts'], $st ), true, static fn( float $v ): string => tsr_runner_num( $v ) ),
			array( 'Сезони', array_map( static fn( array $s ): ?float => (float) count( $s['years'] ), $st ), true, static fn( float $v ): string => tsr_runner_num( $v ) ),
			array( 'Км в състезания', array_map( static fn( array $s ): ?float => (float) $s['km'], $st ), true, static fn( float $v ): string => tsr_runner_num( $v ) ),
			array( 'Изкачване, м', array_map( static fn( array $s ): ?float => $s['up'] > 0 ? (float) $s['up'] : null, $st ), true, static fn( float $v ): string => tsr_runner_num( $v ) ),
			array( 'Подиуми', array_map( static fn( array $s ): ?float => (float) $s['podium'], $st ), true, static fn( float $v ): string => tsr_runner_num( $v ) ),
			array( 'Победи', array_map( static fn( array $s ): ?float => (float) $s['wins'], $st ), true, static fn( float $v ): string => tsr_runner_num( $v ) ),
			array( 'Среден процентил', array_map( static fn( array $s ): ?float => $s['pct'], $st ), true, static fn( float $v ): string => round( $v ) . '%' ),
			array( 'Темпо, мин на изравнен км', array_map( static fn( array $s ): ?float => $s['eff'], $st ), false, static fn( float $v ): string => tsr_runner_pace( $v ) ),
			array( 'Завършени', array_map( static fn( array $s ): ?float => $s['starts'] > 0 ? 100 * $s['fins'] / $s['starts'] : null, $st ), true, static fn( float $v ): string => round( $v ) . '%' ),
		);
		?>
		<section class="tsr-rp-card" aria-labelledby="tsr-cmp-career">
			<h2 id="tsr-cmp-career">Цялата кариера</h2>
			<p class="tsr-rp-card__sub">Най-добрата стойност е удебелена. Темпото е на „изравнен“ км (100 м изкачване = 1 км), по-малко е по-бързо.</p>
			<div class="tsr-cmp-met">
				<?php foreach ( $metrics as $m ) : ?>
					<?php
					$vals = array_filter( $m[1], static fn( $v ): bool => null !== $v );
					if ( array() === $vals || max( $vals ) <= 0 ) {
						continue;
					}
					$best = $m[2] ? max( $vals ) : min( $vals );
					?>
					<div class="tsr-cmp-met__g">
						<div class="tsr-cmp-met__h"><?php echo esc_html( $m[0] ); ?></div>
						<?php foreach ( $m[1] as $i => $v ) : ?>
							<?php $w = null === $v ? 0 : (int) round( 100 * ( $m[2] ? $v / max( $vals ) : min( $vals ) / $v ) ); ?>
							<div class="tsr-cmp-met__r">
								<span class="screen-reader-text"><?php echo esc_html( $people[ $i ]['name'] ); ?>:</span>
								<div class="tsr-cmp-met__t" aria-hidden="true"><i class="is-<?php echo esc_attr( $keys[ $i ] ); ?>" style="width:<?php echo (int) max( 2, $w ); ?>%"></i></div>
								<b<?php echo ( null !== $v && abs( $v - $best ) < 1e-9 && count( $vals ) > 1 ) ? ' class="is-best"' : ''; ?>><?php echo esc_html( null === $v ? '-' : $m[3]( $v ) ); ?></b>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</section>

		<?php // ── Starts per race + streaks ── ?>
		<?php
		$events = array();
		foreach ( $st as $i => $s ) {
			foreach ( $s['races'] as $r ) {
				$events[ $r['event'] ][ $i ][] = (int) $r['year'];
			}
		}
		$rows_ev = array();
		foreach ( $events as $ev => $by ) {
			$together = null;
			foreach ( range( 0, $n - 1 ) as $i ) {
				$ys       = $by[ $i ] ?? array();
				$together = null === $together ? $ys : array_values( array_intersect( $together, $ys ) );
			}
			$cells = array();
			$sum   = 0;
			foreach ( range( 0, $n - 1 ) as $i ) {
				$ys        = array_values( array_unique( $by[ $i ] ?? array() ) );
				$sum      += count( $ys );
				$cells[]   = array( count( $ys ), array() !== $ys ? tsr_runner_streak( $ev, $ys ) : array( 0, 0, 0 ) );
			}
			$rows_ev[] = array( $ev, $cells, count( (array) $together ), $sum );
		}
		usort( $rows_ev, static fn( array $x, array $y ): int => array( $y[3], $x[0] ) <=> array( $x[3], $y[0] ) );
		?>
		<section class="tsr-rp-card tsr-rp-span" aria-labelledby="tsr-cmp-races">
			<h2 id="tsr-cmp-races">Участия по състезания</h2>
			<p class="tsr-rp-card__sub">Колко пъти всеки е стартирал на всяко състезание и най-дългата поредица поредни издания. Последната колона е колко пъти са били там заедно.</p>
			<div class="tsr-cmp-scroll">
				<table class="tsr-cmp-tbl">
					<thead>
						<tr>
							<th scope="col">Състезание</th>
							<?php foreach ( $people as $i => $p ) : ?>
								<th scope="col"><?php echo $dot( $i ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <?php echo esc_html( $short[ $i ] ); ?></th>
							<?php endforeach; ?>
							<th scope="col">Заедно</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows_ev as $re ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $re[0] ); ?></th>
								<?php foreach ( $re[1] as $i => $c ) : ?>
									<?php if ( 0 === $c[0] ) : ?>
										<td class="is-zero">-</td>
									<?php else : ?>
										<td>
											<span class="tsr-cmp-pip is-<?php echo esc_attr( $keys[ $i ] ); ?>"><?php echo (int) $c[0]; ?></span>
											<?php if ( $c[1][0] >= 2 ) : ?>
												<small title="<?php echo esc_attr( $c[1][1] . '–' . $c[1][2] ); ?>"><?php echo esc_html( $c[1][0] . ' подред (' . $c[1][1] . '–' . $c[1][2] . ')' ); ?></small>
											<?php endif; ?>
										</td>
									<?php endif; ?>
								<?php endforeach; ?>
								<td class="tsr-cmp-tog"><?php echo $re[2] > 0 ? (int) $re[2] : '-'; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<th scope="row">Общо</th>
							<?php foreach ( $st as $s ) : ?>
								<td><?php echo (int) count( $s['races'] ); ?></td>
							<?php endforeach; ?>
							<td><?php echo (int) count( $all ); ?></td>
						</tr>
					</tfoot>
				</table>
			</div>
		</section>

		<?php // ── Records on shared courses ── ?>
		<?php
		$courses = array();
		foreach ( $people as $i => $p ) {
			foreach ( $p['rows'] as $r ) {
				if ( ! $r['fin'] || null === $r['sec'] || $r['odd'] || $r['km'] <= 0 ) {
					continue;
				}
				$ck = $r['event'] . '|' . $r['km'];
				$courses[ $ck ]['runs'][ $i ] = ( $courses[ $ck ]['runs'][ $i ] ?? 0 ) + 1;
				if ( ! isset( $courses[ $ck ]['best'][ $i ] ) || $r['sec'] < $courses[ $ck ]['best'][ $i ]['sec'] ) {
					$courses[ $ck ]['best'][ $i ] = $r;
				}
			}
		}
		$courses = array_filter( $courses, static fn( array $c ): bool => count( $c['best'] ) >= 2 );
		uasort( $courses, static fn( array $x, array $y ): int => array( count( $y['best'] ), array_sum( $y['runs'] ) ) <=> array( count( $x['best'] ), array_sum( $x['runs'] ) ) );
		?>
		<?php if ( array() !== $courses ) : ?>
			<section class="tsr-rp-card" aria-labelledby="tsr-cmp-prs">
				<h2 id="tsr-cmp-prs">Лични рекорди на общите трасета</h2>
				<p class="tsr-rp-card__sub">Най-доброто време на всеки на трасета, бягани поне от двама (същото състезание и дистанция).</p>
				<ul class="tsr-cmp-prs">
					<?php foreach ( array_slice( $courses, 0, 8, true ) as $ck => $c ) : ?>
						<?php
						[ $ev, $km ] = explode( '|', (string) $ck );
						$fast        = min( array_map( static fn( array $r ): int => (int) $r['sec'], $c['best'] ) );
						?>
						<li>
							<div class="tsr-cmp-prs__c"><?php echo esc_html( $ev . ' · ' . tsr_runner_km( (float) $km ) ); ?></div>
							<?php foreach ( range( 0, $n - 1 ) as $i ) : ?>
								<?php $r = $c['best'][ $i ] ?? null; ?>
								<div class="tsr-cmp-res<?php echo null === $r ? ' is-off' : ''; ?>">
									<?php echo $dot( $i ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
									<span class="tsr-cmp-res__n"><?php echo esc_html( $short[ $i ] ); ?></span>
									<span class="tsr-cmp-res__t<?php echo ( null !== $r && $r['sec'] === $fast ) ? ' is-best' : ''; ?>"><?php echo esc_html( null !== $r ? tsr_runner_hms( (int) $r['sec'] ) : '-' ); ?></span>
									<span class="tsr-cmp-res__p"><?php echo esc_html( null !== $r ? $r['year'] . ' · ' . tsr_runner_count( (int) $c['runs'][ $i ], 'участие', 'участия' ) : 'не е бягал(а)' ); ?></span>
								</div>
							<?php endforeach; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

		<?php // ── Form by year ── ?>
		<?php
		$series = array();
		$yrs    = array();
		foreach ( $people as $i => $p ) {
			$by = array();
			foreach ( $p['rows'] as $r ) {
				if ( $r['fin'] && ! $r['odd'] && null !== $r['pct'] ) {
					$by[ $r['year'] ][] = $r['pct'];
				}
			}
			ksort( $by );
			foreach ( $by as $y => $v ) {
				$series[ $i ][ $y ] = array_sum( $v ) / count( $v );
				$yrs[ $y ]          = true;
			}
		}
		$yrs = array_keys( $yrs );
		sort( $yrs );
		?>
		<?php if ( count( $yrs ) >= 2 ) : ?>
			<?php
			$x0 = 44;
			$x1 = 630;
			$xs = static fn( int $y ): float => round( $x0 + ( $x1 - $x0 ) * ( $y - $yrs[0] ) / ( end( $yrs ) - $yrs[0] ), 1 );
			$ys = static fn( float $v ): float => round( 16 + ( 100 - $v ) * 1.6, 1 );
			$colors = array( '#00739c', '#c4480f', '#15803d' );
			$step   = max( 1, (int) ceil( count( $yrs ) / 9 ) );
			?>
			<section class="tsr-rp-card tsr-rp-span" aria-labelledby="tsr-cmp-form">
				<h2 id="tsr-cmp-form">Форма по години</h2>
				<p class="tsr-rp-card__sub">Среден процентил за годината: колко от финиширалите в същата дистанция и пол са изпреварени. Години без старт се прескачат.</p>
				<ul class="tsr-rp-legend">
					<?php foreach ( $people as $i => $p ) : ?>
						<li><?php echo $dot( $i ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo esc_html( $p['name'] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<svg class="tsr-cmp-chart" viewBox="0 0 650 200" role="img" aria-label="<?php echo esc_attr( 'Среден процентил по години за ' . implode( ', ', $names ) ); ?>">
					<?php foreach ( array( 100, 75, 50, 25, 0 ) as $g ) : ?>
						<line x1="<?php echo (int) $x0; ?>" x2="<?php echo (int) $x1; ?>" y1="<?php echo esc_attr( (string) $ys( $g ) ); ?>" y2="<?php echo esc_attr( (string) $ys( $g ) ); ?>" stroke="#e2e6ea" stroke-width="1"/>
						<text x="<?php echo (int) $x0 - 8; ?>" y="<?php echo esc_attr( (string) ( $ys( $g ) + 4 ) ); ?>" text-anchor="end"><?php echo (int) $g; ?>%</text>
					<?php endforeach; ?>
					<?php foreach ( $yrs as $yi => $y ) : ?>
						<?php if ( 0 === $yi % $step || $y === end( $yrs ) ) : ?>
							<text x="<?php echo esc_attr( (string) $xs( $y ) ); ?>" y="194" text-anchor="middle"><?php echo (int) $y; ?></text>
						<?php endif; ?>
					<?php endforeach; ?>
					<?php foreach ( $series as $i => $pts ) : ?>
						<?php $pp = array_map( static fn( int $y, float $v ): string => $xs( $y ) . ',' . $ys( $v ), array_keys( $pts ), $pts ); ?>
						<?php if ( count( $pp ) > 1 ) : ?>
							<polyline fill="none" stroke="<?php echo esc_attr( $colors[ $i ] ); ?>" stroke-width="2.5" stroke-linejoin="round" points="<?php echo esc_attr( implode( ' ', $pp ) ); ?>"/>
						<?php endif; ?>
						<g fill="<?php echo esc_attr( $colors[ $i ] ); ?>">
							<?php foreach ( $pts as $y => $v ) : ?>
								<circle cx="<?php echo esc_attr( (string) $xs( (int) $y ) ); ?>" cy="<?php echo esc_attr( (string) $ys( $v ) ); ?>" r="3.5"><title><?php echo esc_html( $people[ $i ]['name'] . ', ' . $y . ': ' . round( $v ) . '%' ); ?></title></circle>
							<?php endforeach; ?>
						</g>
					<?php endforeach; ?>
				</svg>
			</section>
		<?php endif; ?>

	</div><!-- .tsr-cmp -->

	<p class="tsr-rp-report">Сравнението е по резултатите в протоколите. Победа в двубоя се брои само на едно и също състезание, година и дистанция, по време.</p>
	<?php
}
