<?php
declare( strict_types=1 );
/**
 * Tools → Имена на бегачи: the owner decides which spellings of a runner's
 * name are one person (owner-approved mockup 2026-11-27,
 * docs/mockups/names-review.html). Admin only (manage_options).
 *
 * Three lists, all read from the published results:
 *   1. names with a Latin letter inside a Cyrillic word or the other way round;
 *   2. groups the automatic merge (TSR_Runner_Merge::plan) left apart on
 *      purpose (two results in one race, ages that do not fit);
 *   3. pairs of names one letter apart that never met in a race.
 *
 * Decisions only write the same maps `wp tsr alias` / `wp tsr alias-auto`
 * use: an owner alias (TSR_Runner_Alias::OPTION, which always wins over the
 * automatic merges), the "do not merge" list (TSR_Runner_Merge::BLOCK_OPTION)
 * or this page's own "different people" list. Stored results are never
 * changed (ADR-002). Every decision is logged with what it replaced, so it
 * can be undone.
 *
 * @package trailseries-results
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TSR_Runner_Review {

	private const SLUG      = 'tsr-runner-names';
	private const ACTION    = 'tsr_runner_names';
	private const CACHE     = 'tsr_runner_review_v2';
	private const DISMISSED = 'tsr_runner_review_dismissed'; // "a\nb" keys of pairs marked different
	private const LOG       = 'tsr_runner_review_log';
	private const PER_PAGE  = 20;

	/** Look-alike letters, Cyrillic → Latin. */
	private const C2L = array(
		'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X',
		'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x', 'к' => 'k',
	);

	private function __construct() {}

	public static function register(): void {
		add_action( 'admin_menu', static function (): void {
			add_management_page( 'Имена на бегачи', 'Имена на бегачи', 'manage_options', self::SLUG, array( self::class, 'render' ) );
		} );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		// New results → the lists are stale.
		add_action( 'tsr_results_updated', static fn() => delete_transient( self::CACHE ) );
	}

	// ── Data ────────────────────────────────────────────────────────────────

	/** @return array<string, string> The map the site uses. */
	private static function effective(): array {
		return TSR_Runner_Merge::effective( (array) get_option( TSR_Runner_Alias::OPTION, array() ), (array) get_option( TSR_Runner_Merge::OPTION, array() ) );
	}

	/**
	 * Everything the three lists need, cached until the next decision or
	 * results change.
	 *
	 * @return array{mixed:list<array>, groups:list<array>, pairs:list<array>}
	 */
	private static function data(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$eff    = self::effective();
		$manual = (array) get_option( TSR_Runner_Alias::OPTION, array() );
		$rows   = array(); // for TSR_Runner_Merge::plan(), same shape as `wp tsr alias-auto`
		$people = array(); // effective canonical name → stats
		$labels = array(); // race key → "Event 2019"
		$seen   = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'ts_result' AND post_status = 'publish' ORDER BY ID" ) );
		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			$in   = implode( ',', $chunk );
			$meta = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ( {$in} ) AND meta_key IN ( '_tsr_result_set', '_tsr_names_sha256', '_tsr_event_base', '_tsr_season', '_tsr_gender' )" ) as $m ) {
				$meta[ (int) $m->post_id ][ $m->meta_key ] = (string) $m->meta_value;
			}
			foreach ( $chunk as $id ) {
				$m    = $meta[ $id ] ?? array();
				$hash = $m['_tsr_names_sha256'] ?? '';
				if ( '' !== $hash && isset( $seen[ $hash ] ) ) {
					continue;
				}
				$seen[ $hash ] = true;
				$data = json_decode( $m['_tsr_result_set'] ?? '', true );
				if ( ! isset( $data['rows'] ) || ! is_array( $data['rows'] ) ) {
					continue;
				}
				$year            = (int) ( $m['_tsr_season'] ?? 0 );
				$race            = mb_strtolower( $m['_tsr_event_base'] ?? '' ) . '|' . $year;
				$labels[ $race ] = trim( ( $m['_tsr_event_base'] ?? '' ) . ' ' . ( $year ?: '' ) );
				$gender          = $m['_tsr_gender'] ?? '';
				foreach ( $data['rows'] as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$raw = trim( (string) preg_replace( '/\s+/u', ' ', ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) ) );
					if ( '' === $raw ) {
						continue;
					}
					$rows[] = array(
						'name'   => $raw,
						'race'   => $race,
						'year'   => $year,
						'age'    => isset( $row['age'] ) && is_int( $row['age'] ) ? $row['age'] : null,
						'bib'    => (string) ( $row['bib'] ?? '' ),
						'result' => ( $row['place'] ?? '' ) . '|' . ( $row['finish_time'] ?? '' ) . '|' . ( $row['status'] ?? '' ),
					);
					$name = TSR_Runner_Alias::canonical( $raw, $eff );
					$p    = &$people[ $name ];
					$p['n']                = ( $p['n'] ?? 0 ) + 1;
					$p['years'][ $year ]   = true;
					$p['races'][ $race ]   = true;
					if ( in_array( $gender, array( 'M', 'F' ), true ) ) {
						$p['g'][ $gender ] = true;
					}
					$team = trim( (string) ( $row['team'] ?? '' ) );
					if ( '' !== $team && $year >= ( $p['team_y'] ?? 0 ) ) {
						$p['team']   = $team;
						$p['team_y'] = $year;
					}
					unset( $p );
				}
			}
		}
		$info = static function ( string $name ) use ( $people, $eff ): array {
			$p  = $people[ TSR_Runner_Alias::canonical( $name, $eff ) ] ?? $people[ $name ] ?? array();
			$ys = array_keys( $p['years'] ?? array() );
			return array(
				'n'     => (int) ( $p['n'] ?? 0 ),
				'years' => array() === $ys ? '' : ( min( $ys ) === max( $ys ) ? (string) min( $ys ) : min( $ys ) . '–' . max( $ys ) ),
				'y0'    => array() === $ys ? 0 : min( $ys ),
				'y1'    => array() === $ys ? 0 : max( $ys ),
				'team'  => (string) ( $p['team'] ?? '' ),
			);
		};

		// 1. Mixed letters.
		$mixed = array();
		foreach ( $people as $name => $p ) {
			$fix = self::fix_mixed( (string) $name );
			if ( null !== $fix ) {
				$mixed[] = array( 'name' => (string) $name, 'fix' => $fix, 'n' => $p['n'] );
			}
		}
		usort( $mixed, static fn( array $a, array $b ): int => array( $b['n'], $a['name'] ) <=> array( $a['n'], $b['name'] ) );

		// 2. Groups the automatic merge left apart.
		$blocked = array_values( (array) get_option( TSR_Runner_Merge::BLOCK_OPTION, array() ) );
		$plan    = TSR_Runner_Merge::plan( $rows, $manual, $blocked );
		$by_name = array(); // spelling → race → list of results
		foreach ( $rows as $r ) {
			$by_name[ TSR_Runner_Alias::canonical( $r['name'], $manual ) ][ $r['race'] ][ $r['result'] ] = true;
		}
		$groups = array();
		foreach ( $plan['skipped'] as $g ) {
			if ( 'blocked' === $g['reason'] ) {
				continue;
			}
			// Spellings that already show as one name are one entry.
			$names = array();
			foreach ( $g['spellings'] as $s ) {
				$names[ TSR_Runner_Alias::canonical( $s, $eff ) ] = true;
			}
			$names = array_keys( $names );
			if ( count( $names ) < 2 ) {
				continue;
			}
			$list = array();
			foreach ( $names as $s ) {
				$list[] = array_merge( array( 'name' => $s ), $info( $s ) );
			}
			usort( $list, static fn( array $a, array $b ): int => $b['n'] <=> $a['n'] );
			// The races with two different results under these names.
			$races = array();
			foreach ( $g['spellings'] as $s ) {
				foreach ( $by_name[ $s ] ?? array() as $race => $results ) {
					foreach ( $results as $res => $t ) {
						$races[ $race ][ $res ] = true;
					}
				}
			}
			$clash = array();
			foreach ( $races as $race => $results ) {
				if ( count( $results ) > 1 ) {
					$clash[] = $labels[ $race ] ?? $race;
				}
			}
			// Pre-tick (two results in one race only): the biggest spelling and
			// every other one that never shares a race with it and has no
			// double entry of its own.
			$tick = array();
			if ( 'same-race' === $g['reason'] ) {
				$main_races = array();
				foreach ( $by_name[ $list[0]['name'] ] ?? array() as $race => $results ) {
					$main_races[ $race ] = count( $results );
				}
				foreach ( $list as $i => $s ) {
					$own   = $by_name[ $s['name'] ] ?? array();
					$twice = (bool) array_filter( $own, static fn( array $r ): bool => count( $r ) > 1 );
					$meets = 0 !== $i && array() !== array_intersect_key( $own, $main_races );
					if ( ! $twice && ! $meets ) {
						$tick[] = $s['name'];
					}
				}
				if ( count( $tick ) < 2 ) {
					$tick = array();
				}
			}
			$groups[] = array(
				'reason' => $g['reason'],
				'fold'   => TSR_Runner_Merge::fold_key( $g['spellings'][0] ),
				'list'   => $list,
				'clash'  => array_slice( $clash, 0, 3 ),
				'tick'   => $tick,
			);
		}
		usort( $groups, static fn( array $a, array $b ): int => array_sum( array_column( $b['list'], 'n' ) ) <=> array_sum( array_column( $a['list'], 'n' ) ) );

		// 3. Names one letter apart.
		$pairs     = array();
		$dismissed = array_flip( (array) get_option( self::DISMISSED, array() ) );
		$keys      = array();
		foreach ( array_keys( $people ) as $name ) {
			$k = TSR_Runner_Merge::fold_key( (string) $name );
			if ( substr_count( $k, ' ' ) >= 1 ) {
				$keys[ (string) $name ] = explode( ' ', $k );
			}
		}
		$bucket = array();
		foreach ( $keys as $name => $words ) {
			foreach ( $words as $wi => $w ) {
				$rest = $words;
				unset( $rest[ $wi ] );
				$rest  = implode( ' ', $rest );
				$cands = array( $w => true );
				for ( $c = 0, $l = strlen( $w ); $c < $l; $c++ ) {
					$cands[ substr( $w, 0, $c ) . substr( $w, $c + 1 ) ] = true;
				}
				foreach ( array_keys( $cands ) as $d ) {
					$bucket[ $rest . '|' . $d ][ $name ] = true;
				}
			}
		}
		$done = array();
		foreach ( $bucket as $names ) {
			if ( count( $names ) < 2 ) {
				continue;
			}
			$names = array_map( 'strval', array_keys( $names ) );
			foreach ( $names as $i => $a ) {
				foreach ( array_slice( $names, $i + 1 ) as $b ) {
					$id = self::pair_id( $a, $b );
					if ( isset( $done[ $id ] ) || isset( $dismissed[ $id ] ) ) {
						continue;
					}
					$done[ $id ] = true;
					$wa          = $keys[ $a ];
					$wb          = $keys[ $b ];
					if ( count( $wa ) !== count( $wb ) || $wa === $wb ) {
						continue; // same fold = list 2 (or already one person)
					}
					$diff = 0;
					foreach ( $wa as $j => $x ) {
						$y = $wb[ $j ];
						if ( $x === $y ) {
							continue;
						}
						// Петров / Петрова, Ковачки / Ковачка: a man and a woman of one family.
						$fem   = $x . 'a' === $y || $y . 'a' === $x
							|| ( strlen( $x ) === strlen( $y ) && substr( $x, 0, -1 ) === substr( $y, 0, -1 ) && in_array( substr( $x, -1 ) . substr( $y, -1 ), array( 'ia', 'ai' ), true ) );
						$diff += ( ! $fem && strlen( $x ) >= 4 && self::one_edit( $x, $y ) ) ? 1 : 99;
					}
					if ( 1 !== $diff ) {
						continue;
					}
					$pa = $people[ $a ];
					$pb = $people[ $b ];
					if ( array() !== array_intersect_key( $pa['races'], $pb['races'] ) ) {
						continue; // met in a race: two people
					}
					$ga = array_keys( $pa['g'] ?? array() );
					$gb = array_keys( $pb['g'] ?? array() );
					if ( 1 === count( $ga ) && 1 === count( $gb ) && $ga !== $gb ) {
						continue; // a men's and a women's table
					}
					$ia    = $info( $a );
					$ib    = $info( $b );
					$hints = array();
					$score = 0;
					if ( '' !== $ia['team'] && 0 === strcasecmp( $ia['team'], $ib['team'] ) ) {
						$hints[] = array( 'y', 'общ клуб' );
						$score  += 2;
					}
					if ( 1 === min( $ia['n'], $ib['n'] ) ) {
						$hints[] = array( 'y', 'едното име с 1 старт' );
						++$score;
					} else {
						$hints[] = array( 'n', 'и двете с по няколко старта' );
						--$score;
					}
					if ( $ia['y1'] < $ib['y0'] || $ib['y1'] < $ia['y0'] ) {
						$hints[] = array( 'o', 'годините не се застъпват' );
					}
					// The bigger profile keeps its name.
					[ $keep, $other, $ik, $io ] = $ia['n'] >= $ib['n'] ? array( $a, $b, $ia, $ib ) : array( $b, $a, $ib, $ia );
					$pairs[] = array( 'a' => $keep, 'b' => $other, 'ia' => $ik, 'ib' => $io, 'score' => $score, 'hints' => $hints, 'club' => $score >= 2, 'one' => 1 === min( $ia['n'], $ib['n'] ) );
				}
			}
		}
		usort( $pairs, static fn( array $x, array $y ): int => array( $y['score'], $y['ia']['n'], $x['a'] ) <=> array( $x['score'], $x['ia']['n'], $y['a'] ) );

		$out = array( 'mixed' => $mixed, 'groups' => $groups, 'pairs' => $pairs );
		set_transient( self::CACHE, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * A name with a word that mixes Cyrillic and Latin letters → the name with
	 * the odd letters switched to the word's main alphabet ('' when a letter
	 * has no look-alike, so the owner types it); null when nothing is mixed.
	 */
	private static function fix_mixed( string $name ): ?string {
		$l2c   = array_flip( self::C2L );
		$mixed = false;
		$ok    = true;
		$words = preg_split( '/(\s+)/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array();
		foreach ( $words as &$w ) {
			$cyr = preg_match_all( '/\p{Cyrillic}/u', $w );
			$lat = preg_match_all( '/[A-Za-z]/', $w );
			if ( ! $cyr || ! $lat ) {
				continue;
			}
			$mixed = true;
			$to    = $cyr >= $lat ? $l2c : self::C2L;
			$odd   = $cyr >= $lat ? '/[A-Za-z]/' : '/\p{Cyrillic}/u';
			$w     = (string) preg_replace_callback(
				$odd,
				static function ( array $m ) use ( $to, &$ok ): string {
					if ( isset( $to[ $m[0] ] ) ) {
						return $to[ $m[0] ];
					}
					$ok = false;
					return $m[0];
				},
				$w
			);
		}
		unset( $w );
		if ( ! $mixed ) {
			return null;
		}
		return $ok ? implode( '', $words ) : '';
	}

	/** Damerau–Levenshtein distance of at most 1. */
	private static function one_edit( string $a, string $b ): bool {
		$la = strlen( $a );
		$lb = strlen( $b );
		if ( abs( $la - $lb ) > 1 ) {
			return false;
		}
		$i = 0;
		while ( $i < $la && $i < $lb && $a[ $i ] === $b[ $i ] ) {
			++$i;
		}
		if ( $la === $lb ) {
			return substr( $a, $i + 1 ) === substr( $b, $i + 1 )
				|| ( $i + 1 < $la && $a[ $i ] === $b[ $i + 1 ] && $a[ $i + 1 ] === $b[ $i ] && substr( $a, $i + 2 ) === substr( $b, $i + 2 ) );
		}
		return $la > $lb ? substr( $a, $i + 1 ) === substr( $b, $i ) : substr( $a, $i ) === substr( $b, $i + 1 );
	}

	private static function pair_id( string $a, string $b ): string {
		$a = TSR_Runner_Alias::key( $a );
		$b = TSR_Runner_Alias::key( $b );
		return $a < $b ? "{$a}\n{$b}" : "{$b}\n{$a}";
	}

	// ── Decisions ───────────────────────────────────────────────────────────

	/**
	 * Show every spelling of these names as $canonical: every key that now
	 * resolves to one of them gets an owner alias to $canonical.
	 *
	 * @param list<string> $names
	 * @return array<string, string|null> What each touched key held before (for undo).
	 */
	private static function merge( array $names, string $canonical ): array {
		$manual  = (array) get_option( TSR_Runner_Alias::OPTION, array() );
		$eff     = self::effective();
		$targets = array();
		foreach ( array_merge( $names, array( $canonical ) ) as $n ) {
			$targets[ TSR_Runner_Alias::canonical( $n, $eff ) ] = true;
			$targets[ $n ] = true;
		}
		$keys = array();
		foreach ( array_keys( $targets ) as $t ) {
			$keys[ TSR_Runner_Alias::key( (string) $t ) ] = true;
		}
		foreach ( $eff as $k => $v ) {
			if ( isset( $targets[ $v ] ) ) {
				$keys[ (string) $k ] = true;
			}
		}
		$before = array();
		foreach ( array_keys( $keys ) as $k ) {
			$before[ $k ] = $manual[ $k ] ?? null;
			$manual[ $k ] = $canonical;
		}
		ksort( $manual );
		update_option( TSR_Runner_Alias::OPTION, $manual, false );
		return $before;
	}

	private static function log( string $text, array $undo ): void {
		$log = (array) get_option( self::LOG, array() );
		array_unshift( $log, array( 'id' => wp_generate_password( 10, false ), 't' => time(), 'text' => $text, 'undo' => $undo ) );
		update_option( self::LOG, array_slice( $log, 0, 300 ), false );
	}

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Нямате права.' );
		}
		check_admin_referer( self::ACTION );
		// phpcs:disable WordPress.Security.NonceVerification -- checked above.
		$op   = sanitize_key( wp_unslash( $_POST['op'] ?? '' ) );
		$tab  = sanitize_key( wp_unslash( $_POST['tab'] ?? 'mixed' ) );
		$text = static fn( string $k ): string => trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ) );
		$list = static fn( string $k ): array => array_values( array_filter( array_map( static fn( $v ): string => trim( sanitize_text_field( wp_unslash( (string) $v ) ) ), (array) ( $_POST[ $k ] ?? array() ) ) ) );
		// phpcs:enable
		$msg = '';

		if ( 'fix' === $op ) {
			$n = 0;
			// phpcs:ignore WordPress.Security.NonceVerification
			$tos = (array) ( $_POST['to'] ?? array() );
			// phpcs:ignore WordPress.Security.NonceVerification
			foreach ( (array) ( $_POST['from'] ?? array() ) as $i => $from ) {
				$from = trim( sanitize_text_field( wp_unslash( (string) $from ) ) );
				$to   = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( wp_unslash( (string) ( $tos[ $i ] ?? '' ) ) ) ) );
				if ( '' === $to || $to === $from || null === self::fix_mixed( $from ) ) {
					continue;
				}
				self::log( "Поправено: „{$from}“ → „{$to}“", array( 'manual' => self::merge( array( $from ), $to ), 'set' => $to ) );
				++$n;
			}
			$msg = "Поправени имена: {$n}.";
		} elseif ( 'merge' === $op ) {
			$names = $list( 'names' );
			$canon = $text( 'canonical' );
			if ( count( $names ) >= 2 && in_array( $canon, $names, true ) ) {
				self::log( 'Обединени: ' . implode( ', ', $names ) . " → „{$canon}“", array( 'manual' => self::merge( $names, $canon ), 'set' => $canon ) );
				$msg = "Обединени под „{$canon}“.";
			} else {
				$msg = 'Отметни поне две имена.';
			}
		} elseif ( 'block' === $op ) {
			$fold    = $text( 'fold' );
			$blocked = array_values( (array) get_option( TSR_Runner_Merge::BLOCK_OPTION, array() ) );
			if ( '' !== $fold && ! in_array( $fold, $blocked, true ) ) {
				$blocked[] = $fold;
				update_option( TSR_Runner_Merge::BLOCK_OPTION, $blocked, false );
				self::log( 'Различни хора: ' . implode( ', ', $list( 'names' ) ), array( 'block' => $fold ) );
			}
			$msg = 'Записано: различни хора.';
		} elseif ( 'pair' === $op ) {
			$a = $text( 'a' );
			$b = $text( 'b' );
			if ( '' !== $a && '' !== $b ) {
				self::log( "Един човек: „{$b}“ → „{$a}“", array( 'manual' => self::merge( array( $a, $b ), $a ), 'set' => $a ) );
				$msg = "Обединени под „{$a}“.";
			}
		} elseif ( 'apart' === $op ) {
			$a = $text( 'a' );
			$b = $text( 'b' );
			if ( '' !== $a && '' !== $b ) {
				$d   = (array) get_option( self::DISMISSED, array() );
				$d[] = self::pair_id( $a, $b );
				update_option( self::DISMISSED, array_values( array_unique( $d ) ), false );
				self::log( "Различни хора: „{$a}“ и „{$b}“", array( 'dismiss' => self::pair_id( $a, $b ) ) );
				$msg = 'Записано: различни хора.';
			}
		} elseif ( 'undo' === $op ) {
			$id  = $text( 'id' );
			$log = (array) get_option( self::LOG, array() );
			foreach ( $log as $i => $e ) {
				if ( ( $e['id'] ?? '' ) !== $id ) {
					continue;
				}
				$u = (array) $e['undo'];
				$kept = 0;
				if ( isset( $u['manual'] ) ) {
					$manual = (array) get_option( TSR_Runner_Alias::OPTION, array() );
					foreach ( (array) $u['manual'] as $k => $v ) {
						// Undo out of order must not bring back stale values: a key a
						// later decision has changed since is left as it is now.
						if ( isset( $u['set'] ) && ( $manual[ $k ] ?? null ) !== $u['set'] ) {
							++$kept;
							// The next newer decision on this key remembers this
							// decision's value as "before"; it must now remember
							// what was there before this one, or undoing it later
							// would quietly re-apply this decision.
							for ( $j = $i - 1; $j >= 0; $j-- ) {
								if ( array_key_exists( $k, (array) ( $log[ $j ]['undo']['manual'] ?? array() ) ) ) {
									if ( ( $log[ $j ]['undo']['manual'][ $k ] ?? null ) === $u['set'] ) {
										$log[ $j ]['undo']['manual'][ $k ] = $v;
									}
									break;
								}
							}
							continue;
						}
						if ( null === $v ) {
							unset( $manual[ $k ] );
						} else {
							$manual[ $k ] = $v;
						}
					}
					update_option( TSR_Runner_Alias::OPTION, $manual, false );
				}
				if ( isset( $u['block'] ) ) {
					update_option( TSR_Runner_Merge::BLOCK_OPTION, array_values( array_diff( (array) get_option( TSR_Runner_Merge::BLOCK_OPTION, array() ), array( $u['block'] ) ) ), false );
				}
				if ( isset( $u['dismiss'] ) ) {
					update_option( self::DISMISSED, array_values( array_diff( (array) get_option( self::DISMISSED, array() ), array( $u['dismiss'] ) ) ), false );
				}
				unset( $log[ $i ] );
				update_option( self::LOG, array_values( $log ), false );
				$msg = 'Отменено: ' . $e['text'] . ( $kept > 0 ? " ({$kept} изписвания не са върнати, защото по-късно решение ги е променило)." : '' );
				break;
			}
		}

		delete_transient( self::CACHE );
		do_action( 'tsr_results_updated' ); // profiles, standings, search: rebuilt with the new names
		$args = array( 'page' => self::SLUG, 'tab' => $tab, 'msg' => rawurlencode( $msg ) );
		// phpcs:ignore WordPress.Security.NonceVerification
		foreach ( array( 'paged', 'show' ) as $k ) {
			if ( isset( $_POST[ $k ] ) ) {
				$args[ $k ] = sanitize_key( wp_unslash( $_POST[ $k ] ) );
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'tools.php' ) ) );
		exit;
	}

	// ── Page ────────────────────────────────────────────────────────────────

	/** Hidden fields every form carries. */
	private static function form_open( string $op, string $tab, string $class = '' ): void {
		printf( '<form method="post" action="%s" class="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $class ) );
		wp_nonce_field( self::ACTION );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="op" value="%s"><input type="hidden" name="tab" value="%s">', esc_attr( self::ACTION ), esc_attr( $op ), esc_attr( $tab ) );
		// phpcs:disable WordPress.Security.NonceVerification -- display state only.
		foreach ( array( 'paged', 'show' ) as $k ) {
			if ( isset( $_GET[ $k ] ) ) {
				printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( sanitize_key( wp_unslash( $_GET[ $k ] ) ) ) );
			}
		}
		// phpcs:enable
	}

	private static function who( array $i ): string {
		return implode( ' · ', array_filter( array( $i['n'] . ( 1 === $i['n'] ? ' старт' : ' старта' ), $i['years'], '' !== $i['team'] ? 'клуб ' . $i['team'] : '' ) ) );
	}

	/** $b with the letters that differ from $a marked. */
	private static function mark( string $a, string $b ): string {
		$wa = preg_split( '/\s+/u', $a ) ?: array();
		$wb = preg_split( '/\s+/u', $b ) ?: array();
		if ( count( $wa ) !== count( $wb ) ) {
			return esc_html( $b );
		}
		$out = array();
		foreach ( $wb as $j => $w ) {
			$x = mb_strtolower( $wa[ $j ] );
			$y = mb_strtolower( $w );
			if ( $x === $y ) {
				$out[] = esc_html( $w );
				continue;
			}
			$lx = mb_strlen( $x );
			$ly = mb_strlen( $y );
			$p  = 0;
			while ( $p < $lx && $p < $ly && mb_substr( $x, $p, 1 ) === mb_substr( $y, $p, 1 ) ) {
				++$p;
			}
			$s = 0;
			while ( $s < $lx - $p && $s < $ly - $p && mb_substr( $x, $lx - 1 - $s, 1 ) === mb_substr( $y, $ly - 1 - $s, 1 ) ) {
				++$s;
			}
			$mid   = mb_substr( $w, $p, $ly - $p - $s );
			$out[] = esc_html( mb_substr( $w, 0, $p ) ) . ( '' !== $mid ? '<mark>' . esc_html( $mid ) . '</mark>' : '<mark class="gap" title="липсва буква"></mark>' ) . esc_html( mb_substr( $w, $ly - $s ) );
		}
		return implode( ' ', $out );
	}

	private static function pager( int $total, int $page, string $tab ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages < 2 ) {
			return;
		}
		echo '<p class="tsr-nr-pager">';
		for ( $p = 1; $p <= $pages; $p++ ) {
			// phpcs:ignore WordPress.Security.NonceVerification
			$url = add_query_arg( array( 'page' => self::SLUG, 'tab' => $tab, 'paged' => $p, 'show' => sanitize_key( wp_unslash( $_GET['show'] ?? '' ) ) ), admin_url( 'tools.php' ) );
			echo $p === $page ? '<b>' . (int) $p . '</b> ' : '<a href="' . esc_url( $url ) . '">' . (int) $p . '</a> ';
		}
		echo '</p>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Нямате права.' );
		}
		// phpcs:disable WordPress.Security.NonceVerification -- display state only.
		$tab  = sanitize_key( wp_unslash( $_GET['tab'] ?? 'mixed' ) );
		$page = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
		$show = sanitize_key( wp_unslash( $_GET['show'] ?? '' ) );
		$msg  = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : '';
		// phpcs:enable
		$d     = self::data();
		$log   = (array) get_option( self::LOG, array() );
		$fixes = count( array_filter( $d['mixed'], static fn( array $m ): bool => '' !== $m['fix'] ) );
		$tabs  = array(
			'mixed'  => array( 'Смесени букви', count( $d['mixed'] ) ),
			'groups' => array( 'Оставени отделно', count( $d['groups'] ) ),
			'pairs'  => array( 'С една буква разлика', count( $d['pairs'] ) ),
			'done'   => array( 'Решени', count( $log ) ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'mixed';
		}
		self::styles();
		?>
		<div class="wrap tsr-nr">
			<h1>Имена на бегачи</h1>
			<p class="tsr-nr-lead">Тук се решава кои изписвания са един и същи човек. Протоколите не се променят: записва се само кое име под кое се показва в профила, класиранията и търсачката. Всяко решение може да се отмени от „Решени“.</p>
			<?php if ( '' !== $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $t ) : ?>
					<a class="nav-tab<?php echo $k === $tab ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => $k ), admin_url( 'tools.php' ) ) ); ?>"><?php echo esc_html( $t[0] ); ?> <span class="tsr-nr-count<?php echo 'done' === $k || 0 === $t[1] ? ' is-zero' : ''; ?>"><?php echo (int) $t[1]; ?></span></a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'mixed' === $tab ) : ?>
				<p class="tsr-nr-intro">Латинска буква в кирилско име или обратното. Изглеждат еднакво, но търсачката и сортирането ги броят за различни. Където буквата няма двойник, напиши името сам.</p>
				<?php if ( array() === $d['mixed'] ) : ?>
					<p>Няма такива имена.</p>
				<?php else : ?>
					<?php self::form_open( 'fix', $tab, 'tsr-nr-box' ); ?>
						<table class="widefat striped">
							<thead><tr><th>Сега</th><th>Ще се показва като</th><th>Старта</th></tr></thead>
							<tbody>
								<?php foreach ( $d['mixed'] as $i => $m ) : ?>
									<tr>
										<td><?php echo self::mark_scripts( $m['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?><input type="hidden" name="from[<?php echo (int) $i; ?>]" value="<?php echo esc_attr( $m['name'] ); ?>"></td>
										<td><label class="screen-reader-text" for="tsr-fix-<?php echo (int) $i; ?>">Правилно изписване</label><input id="tsr-fix-<?php echo (int) $i; ?>" class="regular-text" type="text" name="to[<?php echo (int) $i; ?>]" value="<?php echo esc_attr( '' !== $m['fix'] ? $m['fix'] : $m['name'] ); ?>"><?php echo '' === $m['fix'] ? ' <span class="tsr-nr-warn">напиши го</span>' : ''; ?></td>
										<td><?php echo (int) $m['n']; ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<p class="tsr-nr-foot"><span>Записват се само редовете, в които името е променено.</span><button class="button button-primary" type="submit">Поправи всички (<?php echo (int) $fixes; ?>)</button></p>
					</form>
				<?php endif; ?>

			<?php elseif ( 'groups' === $tab ) : ?>
				<p class="tsr-nr-intro">Еднакви имена на кирилица и латиница, които системата не е обединила, защото нещо в данните подсказва, че може да са двама души. Отметни кои изписвания са един човек.</p>
				<?php if ( array() === $d['groups'] ) : ?>
					<p>Няма такива групи.</p>
				<?php endif; ?>
				<?php foreach ( array_slice( $d['groups'], ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $gi => $g ) : ?>
					<div class="tsr-nr-box tsr-nr-grp">
						<?php if ( 'age' === $g['reason'] ) : ?>
							<p class="tsr-nr-why is-age"><b>Възрастите не съвпадат.</b> По възрастите в протоколите изписванията са на хора, родени с повече от 2 години разлика. Може да са роднини.</p>
						<?php else : ?>
							<p class="tsr-nr-why"><b>Двама с това име в едно състезание.</b> <?php echo esc_html( array() !== $g['clash'] ? 'Два различни резултата в ' . implode( ', ', $g['clash'] ) . '.' : '' ); ?> <?php echo array() !== $g['tick'] ? 'Отметнати са изписванията, които никога не са били в едно състезание.' : ''; ?></p>
						<?php endif; ?>
						<?php self::form_open( 'merge', $tab ); ?>
							<?php foreach ( $g['list'] as $si => $s ) : ?>
								<?php $id = 'tsr-g' . $page . '-' . $gi . '-' . $si; ?>
								<p class="tsr-nr-sp">
									<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="names[]" value="<?php echo esc_attr( $s['name'] ); ?>"<?php checked( in_array( $s['name'], $g['tick'], true ) ); ?>>
									<label for="<?php echo esc_attr( $id ); ?>"><b><?php echo esc_html( $s['name'] ); ?></b></label>
									<span><?php echo esc_html( self::who( $s ) ); ?></span>
									<a href="<?php echo esc_url( home_url( '/runner/?runner=' . rawurlencode( $s['name'] ) ) ); ?>" target="_blank" rel="noopener">профил ↗</a>
								</p>
							<?php endforeach; ?>
							<p class="tsr-nr-act">
								<label for="tsr-gc-<?php echo (int) $gi; ?>">Показвай като</label>
								<select id="tsr-gc-<?php echo (int) $gi; ?>" name="canonical">
									<?php foreach ( $g['list'] as $s ) : ?>
										<option value="<?php echo esc_attr( $s['name'] ); ?>"><?php echo esc_html( $s['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<button class="button button-primary" type="submit">Обедини отметнатите</button>
							</p>
						</form>
						<?php self::form_open( 'block', $tab, 'tsr-nr-inline' ); ?>
							<input type="hidden" name="fold" value="<?php echo esc_attr( $g['fold'] ); ?>">
							<?php foreach ( $g['list'] as $s ) : ?>
								<input type="hidden" name="names[]" value="<?php echo esc_attr( $s['name'] ); ?>">
							<?php endforeach; ?>
							<button class="button tsr-nr-danger" type="submit">Различни хора са</button>
						</form>
					</div>
				<?php endforeach; ?>
				<?php self::pager( count( $d['groups'] ), $page, $tab ); ?>

			<?php elseif ( 'pairs' === $tab ) : ?>
				<?php
				$pairs = $d['pairs'];
				if ( 'club' === $show ) {
					$pairs = array_values( array_filter( $pairs, static fn( array $p ): bool => $p['club'] ) );
				} elseif ( 'one' === $show ) {
					$pairs = array_values( array_filter( $pairs, static fn( array $p ): bool => $p['one'] ) );
				}
				?>
				<p class="tsr-nr-intro">Двойки имена, които се различават с една буква и никога не са били на едно и също състезание. Част са печатни грешки, част са различни хора. Най-вероятните са най-отгоре. При „Един човек“ остава името с повече стартове.</p>
				<p class="tsr-nr-filter">
					Покажи:
					<?php foreach ( array( '' => 'Всички', 'club' => 'Само с общ клуб', 'one' => 'Едното име с 1 старт' ) as $k => $label ) : ?>
						<?php if ( $k === $show ) : ?>
							<b><?php echo esc_html( $label ); ?></b>
						<?php else : ?>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'pairs', 'show' => $k ), admin_url( 'tools.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php endif; ?>
					<?php endforeach; ?>
					<span>(<?php echo (int) count( $pairs ); ?>)</span>
				</p>
				<div class="tsr-nr-box">
					<?php if ( array() === $pairs ) : ?>
						<p class="tsr-nr-pair">Няма такива двойки.</p>
					<?php endif; ?>
					<?php foreach ( array_slice( $pairs, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $p ) : ?>
						<div class="tsr-nr-pair">
							<div class="tsr-nr-n"><b><a href="<?php echo esc_url( home_url( '/runner/?runner=' . rawurlencode( $p['a'] ) ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $p['a'] ); ?></a></b><span><?php echo esc_html( self::who( $p['ia'] ) ); ?></span></div>
							<div class="tsr-nr-n"><b><a href="<?php echo esc_url( home_url( '/runner/?runner=' . rawurlencode( $p['b'] ) ) ); ?>" target="_blank" rel="noopener"><?php echo self::mark( $p['a'], $p['b'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></a></b><span><?php echo esc_html( self::who( $p['ib'] ) ); ?></span></div>
							<div class="tsr-nr-hints">
								<?php $lvl = $p['score'] >= 2 ? array( 'hi', 'висока' ) : ( $p['score'] >= 1 ? array( 'mid', 'средна' ) : array( 'lo', 'ниска' ) ); ?>
								<span class="tsr-nr-score is-<?php echo esc_attr( $lvl[0] ); ?>"><?php echo esc_html( $lvl[1] ); ?></span>
								<?php foreach ( $p['hints'] as $h ) : ?>
									<span class="tsr-nr-h is-<?php echo esc_attr( $h[0] ); ?>"><?php echo esc_html( $h[1] ); ?></span>
								<?php endforeach; ?>
							</div>
							<div class="tsr-nr-pa">
								<?php self::form_open( 'pair', $tab, 'tsr-nr-inline' ); ?>
									<input type="hidden" name="a" value="<?php echo esc_attr( $p['a'] ); ?>"><input type="hidden" name="b" value="<?php echo esc_attr( $p['b'] ); ?>">
									<button class="button button-primary" type="submit">Един човек</button>
								</form>
								<?php self::form_open( 'apart', $tab, 'tsr-nr-inline' ); ?>
									<input type="hidden" name="a" value="<?php echo esc_attr( $p['a'] ); ?>"><input type="hidden" name="b" value="<?php echo esc_attr( $p['b'] ); ?>">
									<button class="button tsr-nr-danger" type="submit">Различни</button>
								</form>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
				<?php self::pager( count( $pairs ), $page, $tab ); ?>

			<?php else : ?>
				<p class="tsr-nr-intro">Всички решения, най-новите отгоре. „Отмени“ връща нещата както са били преди решението.</p>
				<?php if ( array() === $log ) : ?>
					<p>Още няма решения.</p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th>Кога</th><th>Решение</th><th></th></tr></thead>
						<tbody>
							<?php foreach ( $log as $e ) : ?>
								<tr>
									<td><?php echo esc_html( wp_date( 'j.m.Y H:i', (int) $e['t'] ) ); ?></td>
									<td><?php echo esc_html( (string) $e['text'] ); ?></td>
									<td>
										<?php self::form_open( 'undo', $tab, 'tsr-nr-inline' ); ?>
											<input type="hidden" name="id" value="<?php echo esc_attr( (string) $e['id'] ); ?>">
											<button class="button" type="submit">Отмени</button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/** The name with letters of the other alphabet marked. */
	private static function mark_scripts( string $name ): string {
		$out = '';
		foreach ( preg_split( '/(\s+)/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array() as $w ) {
			$cyr = preg_match_all( '/\p{Cyrillic}/u', $w );
			$lat = preg_match_all( '/[A-Za-z]/', $w );
			if ( ! $cyr || ! $lat ) {
				$out .= esc_html( $w );
				continue;
			}
			$odd = $cyr >= $lat ? '/[A-Za-z]/' : '/\p{Cyrillic}/u';
			foreach ( preg_split( '//u', $w, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $ch ) {
				$out .= preg_match( $odd, $ch ) ? '<mark title="буква от другата азбука">' . esc_html( $ch ) . '</mark>' : esc_html( $ch );
			}
		}
		return $out;
	}

	private static function styles(): void {
		?>
		<style>
			.tsr-nr-lead, .tsr-nr-intro { max-width: 80ch; color: #50575e; }
			.tsr-nr-count { display: inline-block; min-width: 22px; padding: 0 6px; margin-left: 4px; border-radius: 9px; background: #d63638; color: #fff; font-size: 11px; line-height: 18px; text-align: center; }
			.tsr-nr-count.is-zero { background: #8c8f94; }
			.nav-tab-active .tsr-nr-count:not(.is-zero) { background: #2271b1; }
			.tsr-nr mark { background: #ffd6d6; color: #b32d2e; font-weight: 700; padding: 0 1px; border-radius: 2px; }
			.tsr-nr mark.gap { display: inline-block; width: 4px; height: 1em; vertical-align: -2px; background: #d63638; }
			.tsr-nr-box { background: #fff; border: 1px solid #dcdcde; margin: 12px 0; }
			.tsr-nr-foot { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin: 0; padding: 10px; border-top: 1px solid #dcdcde; background: #f6f7f7; color: #50575e; }
			.tsr-nr-warn { color: #b32d2e; font-weight: 600; }
			.tsr-nr-grp { padding: 12px 14px; }
			.tsr-nr-why { margin: 0 0 8px; padding: 8px 10px; border-left: 4px solid #dba617; background: #fcf9e8; }
			.tsr-nr-why.is-age { border-left-color: #d63638; background: #fcf0f1; }
			.tsr-nr-sp { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; margin: 0; padding: 6px 0; border-top: 1px solid #f0f0f1; }
			.tsr-nr-sp span { color: #50575e; }
			.tsr-nr-act { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 10px 0 0; padding-top: 10px; border-top: 1px solid #dcdcde; }
			.tsr-nr-inline { display: inline-block; margin: 6px 6px 0 0; }
			.button.tsr-nr-danger { border-color: #b32d2e; color: #b32d2e; }
			.tsr-nr-filter a, .tsr-nr-filter b { margin: 0 6px; }
			.tsr-nr-pair { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr) minmax(0,1.1fr) auto; gap: 8px 16px; align-items: center; margin: 0; padding: 10px 14px; border-top: 1px solid #f0f0f1; }
			.tsr-nr-pair:first-child { border-top: 0; }
			.tsr-nr-n b { display: block; }
			.tsr-nr-n b a { text-decoration: none; color: #1d2327; }
			.tsr-nr-n span { color: #50575e; font-size: 13px; }
			.tsr-nr-hints { display: flex; flex-wrap: wrap; gap: 4px; }
			.tsr-nr-score, .tsr-nr-h { display: inline-block; padding: 1px 8px; border-radius: 9px; font-size: 12px; font-weight: 600; }
			.tsr-nr-score.is-hi, .tsr-nr-h.is-y { background: #edfaef; color: #00703c; }
			.tsr-nr-score.is-mid { background: #fcf9e8; color: #8a4b00; }
			.tsr-nr-score.is-lo, .tsr-nr-h.is-n { background: #fcf0f1; color: #b32d2e; }
			.tsr-nr-h.is-o { background: #f0f0f1; color: #50575e; }
			.tsr-nr-pa { text-align: right; }
			.tsr-nr-pager a, .tsr-nr-pager b { display: inline-block; min-width: 28px; padding: 2px 6px; text-align: center; }
			@media (max-width: 782px) {
				.tsr-nr-pair { grid-template-columns: minmax(0,1fr) minmax(0,1fr); }
				.tsr-nr-hints, .tsr-nr-pa { grid-column: 1 / -1; text-align: left; }
			}
		</style>
		<?php
	}
}
