<?php
declare( strict_types=1 );
/**
 * Template Name: Ранкинг
 *
 * Template for the Ранкинг page (slug: klasiraniya — unchanged, legacy URL
 * per ADR-003; only the displayed name changed from "Класирания").
 *
 * Season standings split into Мъже / Жени columns, accumulated points per
 * athlete across all races in a season using the scoring rules from Правила.
 *
 * Points per race:
 *   short  (<8 km)      -> top 5 score,  1st = 5  (6 - place)
 *   medium (8-13.9 km)  -> top 10 score, 1st = 10 (11 - place)
 *   long   (14+ km)     -> top 15 score, 1st = 15 (16 - place)
 *   BONUS races         -> top 20 score, 1st = 20 (21 - place)
 *
 * Bonus is NOT a distance category -- each season designates exactly two
 * specific races (event + distance) as bonus; see $tsr_bonus_races below.
 * Note the legacy `_tsr_distance_cat` meta value 'bonus' (backfill assigned
 * it to all 21+ km races) is treated as 'long' here unless the race is in
 * the season's designated bonus list. Verified against the live Season 13
 * (2025) standings: Vincent Sliman 88, Leo Sliman 82, Ivan Venkov 60.
 *
 * Tiebreaker: equal points -> podium count (top-3 finishes) DESC.
 *
 * Dedup: posts within the season sharing the same `_tsr_names_sha256`
 * (byte-identical source tables published under two legacy URLs) score
 * once; identical groups with conflicting gender markers are skipped.
 *
 * Distance category comes from `_tsr_distance_cat` post meta; the distance
 * itself from `_tsr_distance_km`. When meta is absent the race earns 0
 * points. Run `wp tsr backfill-meta` to populate them.
 *
 * @package exhibz-child
 */

get_header();

// -- Season selection ---------------------------------------------------------

// Seasons with results or an official old-site table (inc/standings.php).
$available_seasons = tsr_standings_seasons();

$current_season = isset( $_GET['sezon'] ) ? (int) $_GET['sezon'] : ( $available_seasons[0] ?? (int) gmdate( 'Y' ) ); // phpcs:ignore WordPress.Security.NonceVerification

$current_season_label = tsr_season_label( $current_season );

// -- Standings ---------------------------------------------------------------
//
// Computed (or read from the cache) by tsr_season_standings() in
// inc/standings.php, which the runner profile uses too.
$tsr_st            = tsr_season_standings( $current_season );
$standings         = $tsr_st['standings'];
$has_cat_meta      = $tsr_st['has_cat_meta'];
$tsr_official_full = $tsr_st['official_full'];

// -- Presentation (audit M17 redesign) ---------------------------------------
//
// Season dropdown, Мъже/Жени tabs, top-3 podium and a table up to #50 per
// gender; "Покажи всички" (`&vsichki=1`) renders the full list server-side,
// so the default page stays small (both full lists used to be in the DOM).
const TSR_STANDINGS_TOP = 50;
// phpcs:disable WordPress.Security.NonceVerification
$tsr_show_all = isset( $_GET['vsichki'] );
$tsr_open_tab = ( isset( $_GET['pol'] ) && 'f' === $_GET['pol'] ) ? 'f' : 'm';
// phpcs:enable WordPress.Security.NonceVerification

$tsr_race_count = tsr_season_race_count( $current_season );

/**
 * One gender panel: podium (top 3) + table (#4 … #50, or all).
 *
 * @param array<int, array{points:int, finishes:int, podiums:int, name:string}> $rows Sorted.
 */
function tsr_render_standings_panel( array $rows, string $key, string $heading, bool $open, int $season, bool $show_all, ?callable $link_ok = null ): void {
	$runner_url  = static fn( string $name ): string => add_query_arg( 'runner', rawurlencode( $name ), home_url( '/runner/' ) );
	$link_ok     = $link_ok ?? static fn( string $name ): bool => true;
	// Official tables carry their published place and may lack podiums.
	$place       = static fn( array $a, int $i ): int => (int) ( $a['rank'] ?? ( $i + 1 ) );
	$has_podiums = array() !== array_filter( $rows, static fn( array $a ): bool => isset( $a['podiums'] ) );
	$name_html   = static function ( array $a, string $class = '' ) use ( $runner_url, $link_ok ): string {
		$cls = '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '';
		return $link_ok( $a['name'] )
			? '<a' . $cls . ' href="' . esc_url( $runner_url( $a['name'] ) ) . '">' . esc_html( $a['name'] ) . '</a>'
			: '<span' . $cls . '>' . esc_html( $a['name'] ) . '</span>';
	};
	$total      = count( $rows );
	$limit      = $show_all ? $total : min( $total, TSR_STANDINGS_TOP );
	?>
	<section class="tsr-standings-panel" id="tsr-panel-<?php echo esc_attr( $key ); ?>" role="tabpanel" aria-labelledby="tsr-tab-<?php echo esc_attr( $key ); ?>"<?php echo $open ? '' : ''; ?>>
		<h3 class="tsr-standings-panel__heading"><?php echo esc_html( $heading ); ?></h3>

		<?php if ( 0 === $total ) : ?>
			<p class="tsr-empty">Няма класирани.</p>
		<?php else : ?>

			<ol class="tsr-podium">
				<?php foreach ( array_slice( $rows, 0, 3 ) as $i => $a ) : ?>
					<li class="tsr-podium__item tsr-podium__item--<?php echo esc_attr( (string) ( $i + 1 ) ); ?>">
						<span class="tsr-podium__place" aria-hidden="true"><?php echo esc_html( (string) $place( $a, $i ) ); ?></span>
						<?php echo $name_html( $a, 'tsr-podium__name' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $name_html. ?>
						<span class="tsr-podium__pts"><?php echo esc_html( (string) $a['points'] ); ?> т.<?php if ( isset( $a['podiums'] ) ) : ?> <span class="tsr-podium__meta">· <?php echo esc_html( (string) $a['podiums'] ); ?> <?php echo 1 === (int) $a['podiums'] ? 'подиум' : 'подиума'; ?></span><?php endif; ?></span>
					</li>
				<?php endforeach; ?>
			</ol>

			<?php if ( $limit > 3 ) : ?>
				<div class="tsr-results-wrap">
					<table class="tsr-results tsr-standings-table">
						<caption class="screen-reader-text"><?php echo esc_html( $heading ); ?> - от <?php echo esc_html( (string) $place( $rows[3], 3 ) ); ?> до <?php echo esc_html( (string) $place( $rows[ $limit - 1 ], $limit - 1 ) ); ?> място</caption>
						<thead>
							<tr>
								<th scope="col">#</th>
								<th scope="col">Атлет</th>
								<th scope="col">Точки</th>
								<?php if ( $has_podiums ) : ?>
									<th scope="col">Подиуми</th>
								<?php endif; ?>
							</tr>
						</thead>
						<tbody>
							<?php for ( $i = 3; $i < $limit; $i++ ) : $a = $rows[ $i ]; ?>
								<?php // Top 10 run with an honorary orange bib next season. ?>
								<tr<?php echo $place( $a, $i ) <= 10 ? ' class="tsr-top10"' : ''; ?>>
									<td><?php echo esc_html( (string) $place( $a, $i ) ); ?></td>
									<td><?php echo $name_html( $a ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $name_html. ?></td>
									<td><?php echo esc_html( (string) $a['points'] ); ?></td>
									<?php if ( $has_podiums ) : ?>
										<td><?php echo esc_html( (string) ( $a['podiums'] ?? '' ) ); ?></td>
									<?php endif; ?>
								</tr>
							<?php endfor; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php if ( $total > TSR_STANDINGS_TOP ) : ?>
				<p class="tsr-standings-more">
					<?php if ( $show_all ) : ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'sezon' => $season, 'pol' => $key ), get_permalink() ) . '#tsr-panel-' . $key ); ?>">Покажи само първите <?php echo esc_html( (string) TSR_STANDINGS_TOP ); ?></a>
					<?php else : ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'sezon' => $season, 'pol' => $key, 'vsichki' => 1 ), get_permalink() ) . '#tsr-panel-' . $key ); ?>">Покажи всички <?php echo esc_html( (string) $total ); ?><span class="screen-reader-text"> - <?php echo esc_html( $heading ); ?></span></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>

		<?php endif; ?>
	</section>
	<?php
}
?>

<div class="tsr-page-hero">
	<div class="tsr-container">
		<p class="tsr-page-hero__kicker">TrailSeries.bg</p>
		<h1 class="tsr-page-hero__title">Ранкинг</h1>
		<p class="tsr-page-hero__subtitle">
			Годишно класиране по точки
		</p>
	</div>
</div>

<main id="main" class="tsr-page-content">
	<div class="tsr-container">

		<?php tsr_page_breadcrumbs( 'Ранкинг' ); ?>

		<?php
		// Season picker markup, printed inside the ranking bar next to the
		// gender tabs (design pass 2026-11-13) or alone when there is no table.
		ob_start();
		if ( count( $available_seasons ) > 0 ) {
			tsr_season_select(
				$available_seasons,
				$current_season,
				$tsr_race_count > 0 ? sprintf( '%d %s', $tsr_race_count, 1 === $tsr_race_count ? 'състезание' : 'състезания' ) : ''
			);
		}
		$tsr_season_form = (string) ob_get_clean();
		$tsr_has_table   = ! empty( $standings['m'] ) || ! empty( $standings['f'] );
		if ( ! $tsr_has_table ) {
			echo $tsr_season_form; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in tsr_season_select().
		}
		?>

		<h2 class="tsr-season-heading"><?php echo esc_html( $current_season_label ); ?></h2>

		<?php if ( ! empty( $standings['m'] ) || ! empty( $standings['f'] ) ) : ?>

			<?php if ( ! $has_cat_meta ) : ?>
				<div class="tsr-notice tsr-notice--info">
					<p>Класирането за този сезон показва само броя финиши - липсват данни за дистанциите.</p>
				</div>
			<?php endif; ?>

			<div class="tsr-standings" data-tsr-tabs>
				<div class="tsr-rank-bar">
				<div class="tsr-tabs" role="tablist" aria-label="Класиране по пол" hidden>
					<?php foreach ( array( 'm' => 'Мъже', 'f' => 'Жени' ) as $tsr_k => $tsr_h ) : ?>
						<button class="tsr-tabs__tab" type="button" role="tab" id="tsr-tab-<?php echo esc_attr( $tsr_k ); ?>"
							aria-controls="tsr-panel-<?php echo esc_attr( $tsr_k ); ?>"
							aria-selected="<?php echo $tsr_k === $tsr_open_tab ? 'true' : 'false'; ?>">
							<?php echo esc_html( $tsr_h ); ?>
							<span class="tsr-tabs__count"><?php echo esc_html( (string) count( $standings[ $tsr_k ] ) ); ?></span>
						</button>
					<?php endforeach; ?>
				</div>
				<?php echo $tsr_season_form; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in tsr_season_select(). ?>
				</div><!-- .tsr-rank-bar -->

				<?php
				// Official names come from the old standings page, not from the
				// results — link only those a runner profile exists for.
				$tsr_link_ok = null;
				if ( $tsr_official_full ) {
					$tsr_known = array();
					foreach ( tsr_runner_name_index() as $tsr_blob ) {
						foreach ( explode( "\n", $tsr_blob ) as $tsr_nm ) {
							$tsr_known[ (string) preg_replace( '/\s+/u', ' ', trim( $tsr_nm ) ) ] = true;
						}
					}
					$tsr_link_ok = static fn( string $n ): bool => isset( $tsr_known[ mb_strtolower( (string) preg_replace( '/\s+/u', ' ', trim( $n ) ) ) ] );
				}
				tsr_render_standings_panel( $standings['m'], 'm', 'Мъже', 'm' === $tsr_open_tab, $current_season, $tsr_show_all, $tsr_link_ok );
				tsr_render_standings_panel( $standings['f'], 'f', 'Жени', 'f' === $tsr_open_tab, $current_season, $tsr_show_all, $tsr_link_ok );
				?>
			</div>

			<p class="tsr-standings-note tsr-standings-note--top10">
				<span class="tsr-top10-mark" aria-hidden="true"></span>
				Първите десет мъже и първите десет жени в класирането бягат с почетен оранжев номер през следващия сезон.
			</p>
			<?php if ( $tsr_official_full ) : ?>
				<p class="tsr-standings-note">
					Официалното генерално класиране за сезона, както е публикувано от Trail Series.
					<?php if ( 2012 === $current_season ) : ?>
						Местата при мъжете са по реда в публикуваната таблица (в нея колоната „място“ повтаря точките).
					<?php endif; ?>
				</p>
			<?php else : ?>
				<p class="tsr-standings-note">
					При равен брой точки предимство има този с повече подиуми, а при равни подиуми - с по-предните.
					<a href="<?php echo esc_url( home_url( '/pravila/' ) ); ?>">Пълните правила за класиране</a>
				</p>
			<?php endif; ?>

		<?php else : ?>
			<p class="tsr-empty">Няма класиране за <?php echo esc_html( $current_season_label ); ?>.</p>
		<?php endif; ?>

	</div>
</main>

<?php
get_footer();
