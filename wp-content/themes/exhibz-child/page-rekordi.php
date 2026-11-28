<?php
declare( strict_types=1 );
/**
 * Template Name: Рекорди
 *
 * Course records, separately for men and women (owner-approved mockup,
 * 2026-11-28). The data comes from tsr_course_records() (inc/records.php).
 *
 * Layout: record holders, then the races of this year's calendar as cards
 * (the distances of each race's latest edition, men and women side by side),
 * then every other course, distance and race folded per race.
 *
 * @package exhibz-child
 */

get_header();

$tsr_data     = tsr_course_records();
$tsr_records  = $tsr_data['records'];
$tsr_editions = $tsr_data['editions'];
$tsr_runner   = home_url( '/runner/' );

// Races of this year's calendar, in calendar order.
$tsr_cal_all = tsr_runner_calendar();
$tsr_cal     = $tsr_cal_all[ (int) gmdate( 'Y' ) ] ?? array();
asort( $tsr_cal );

// Current cards: each calendar race with the distances of its latest edition.
$tsr_cards = array();
$tsr_used  = array(); // race|course|km => shown in a card
foreach ( $tsr_cal as $tsr_race => $tsr_ts ) {
	if ( ! isset( $tsr_editions[ $tsr_race ] ) ) {
		continue;
	}
	$tsr_last = (int) array_key_first( $tsr_editions[ $tsr_race ] );
	$tsr_rows = array();
	foreach ( $tsr_editions[ $tsr_race ][ $tsr_last ] as $tsr_km ) {
		$tsr_course = tsr_record_course( $tsr_race, (float) $tsr_km, $tsr_last );
		$tsr_pair   = $tsr_records[ $tsr_race ][ $tsr_course ][ $tsr_km ] ?? array();
		if ( array() === $tsr_pair ) {
			continue;
		}
		$tsr_rows[]                                                  = array( 'km' => (float) $tsr_km, 'course' => $tsr_course, 'pair' => $tsr_pair );
		$tsr_used[ $tsr_race . '|' . $tsr_course . '|' . $tsr_km ] = true;
	}
	if ( array() !== $tsr_rows ) {
		$tsr_courses = array_values( array_unique( array_filter( array_column( $tsr_rows, 'course' ) ) ) );
		$tsr_cards[] = array(
			'race'   => $tsr_race,
			'ts'     => (int) $tsr_ts,
			'course' => 1 === count( $tsr_courses ) && count( array_filter( array_column( $tsr_rows, 'course' ) ) ) === count( $tsr_rows ) ? $tsr_courses[0] : '',
			'rows'   => $tsr_rows,
		);
	}
}

// Everything else, per race: grouped by course.
$tsr_old = array();
foreach ( $tsr_records as $tsr_race => $tsr_courses ) {
	foreach ( $tsr_courses as $tsr_course => $tsr_kms ) {
		foreach ( $tsr_kms as $tsr_km => $tsr_pair ) {
			if ( isset( $tsr_used[ $tsr_race . '|' . $tsr_course . '|' . $tsr_km ] ) ) {
				continue;
			}
			$tsr_old[ $tsr_race ][ $tsr_course ][] = array( 'km' => (float) $tsr_km, 'pair' => $tsr_pair );
		}
	}
}
foreach ( $tsr_old as $tsr_race => $tsr_groups ) {
	// Old courses first ("старо трасе до …", "трасе 2021"), then the other distances.
	uksort( $tsr_groups, static fn( string $a, string $b ): int => array( '' === $a || str_starts_with( $a, 'ново' ) ? 1 : 0, $a ) <=> array( '' === $b || str_starts_with( $b, 'ново' ) ? 1 : 0, $b ) );
	foreach ( $tsr_groups as $tsr_course => $tsr_list ) {
		usort( $tsr_list, static fn( array $a, array $b ): int => $a['km'] <=> $b['km'] );
		$tsr_groups[ $tsr_course ] = $tsr_list;
	}
	$tsr_old[ $tsr_race ] = $tsr_groups;
}

// Record holders: most records over every course, distance and gender.
$tsr_holders = array();
foreach ( $tsr_records as $tsr_courses ) {
	foreach ( $tsr_courses as $tsr_kms ) {
		foreach ( $tsr_kms as $tsr_pair ) {
			foreach ( $tsr_pair as $tsr_g => $tsr_rec ) {
				$tsr_k                  = $tsr_g . '|' . $tsr_rec['name'];
				$tsr_holders[ $tsr_k ] = ( $tsr_holders[ $tsr_k ] ?? 0 ) + 1;
			}
		}
	}
}
arsort( $tsr_holders );
$tsr_holders = array_slice( $tsr_holders, 0, 4, true );

$tsr_profile = static fn( string $name ): string => add_query_arg( 'runner', rawurlencode( $name ), $tsr_runner );

/** One record cell (men or women). */
$tsr_cell = static function ( ?array $rec, string $g, bool $link_protocol, ?array $other = null ) use ( $tsr_profile ): void {
	$cls = 'F' === $g ? ' is-f' : '';
	echo '<div class="tsr-rec__cell' . esc_attr( $cls ) . '"><span class="tsr-rec__lab">' . ( 'F' === $g ? 'Жени' : 'Мъже' ) . '</span>';
	if ( null === $rec ) {
		echo '<span class="tsr-rec__none">няма рекорд</span></div>';
		return;
	}
	echo '<span class="tsr-rec__t">' . esc_html( tsr_runner_hms( (int) $rec['sec'] ) ) . '<span class="tsr-rec__p">' . esc_html( tsr_record_pace( (int) $rec['sec'], (float) $rec['km'] ) ) . '</span></span>';
	echo '<a class="tsr-rec__n" href="' . esc_url( $tsr_profile( (string) $rec['name'] ) ) . '">' . esc_html( (string) $rec['name'] ) . '</a>';
	echo '<span class="tsr-rec__y">' . ( (int) $rec['year'] > 0 ? (int) $rec['year'] : '-' );
	if ( $link_protocol ) {
		echo ' · <a href="' . esc_url( (string) get_permalink( (int) $rec['post_id'] ) ) . '">протокол</a>';
	}
	echo '</span>';
	if ( 'F' === $g && null !== $other && (int) $rec['sec'] < (int) $other['sec'] ) {
		echo '<span class="tsr-rec__fast">по-бърза от рекорда при мъжете</span>';
	}
	echo '</div>';
};

$tsr_cats = static function ( int $i, int $n ): array {
	if ( $n < 2 ) {
		return array( '', '' );
	}
	if ( 0 === $i ) {
		return array( 'къса', 's' );
	}
	if ( $n - 1 === $i ) {
		return array( 'дълга', 'l' );
	}
	return array( 'средна', 'm' );
};

$tsr_slug = static fn( string $race ): string => 'rec-' . sanitize_title( $race );
?>

<div class="tsr-page-hero">
	<div class="tsr-container">
		<p class="tsr-page-hero__kicker">TrailSeries.bg</p>
		<h1 class="tsr-page-hero__title">Рекорди на трасетата</h1>
		<p class="tsr-page-hero__subtitle">Най-бързото време на всяко трасе и дистанция, отделно за мъже и жени.</p>
	</div>
</div>

<main id="main" class="tsr-page-content tsr-rec" data-tsr-rec>
	<?php if ( array() === $tsr_records ) : ?>
		<div class="tsr-container">
			<p class="tsr-empty">Все още няма импортирани резултати или рекордите се изчисляват. Опитайте отново след малко.</p>
		</div>
	<?php else : ?>

		<div class="tsr-rec__bar" data-tsr-rec-bar>
			<div class="tsr-container tsr-rec__bar-in">
				<label class="tsr-rec__search">
					<span class="screen-reader-text">Търси състезание или бегач</span>
					<svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="m20 20-4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
					<input type="search" placeholder="Търси състезание или бегач" data-tsr-rec-q>
				</label>
				<div class="tsr-rec__seg" role="group" aria-label="Пол">
					<button type="button" aria-pressed="true" data-g="">Двете</button>
					<button type="button" aria-pressed="false" data-g="m">Мъже</button>
					<button type="button" aria-pressed="false" data-g="f">Жени</button>
				</div>
				<nav class="tsr-rec__jump" aria-label="Към състезание">
					<?php foreach ( $tsr_cards as $tsr_c ) : ?>
						<a href="#<?php echo esc_attr( $tsr_slug( $tsr_c['race'] ) ); ?>"><?php echo esc_html( $tsr_c['race'] ); ?></a>
					<?php endforeach; ?>
					<a href="#rec-old">Стари трасета</a>
				</nav>
			</div>
		</div>

		<div class="tsr-container">
			<?php tsr_page_breadcrumbs( 'Рекорди' ); ?>

			<?php if ( current_user_can( 'manage_options' ) && ( array() !== $tsr_data['suspect'] || array() !== $tsr_data['nogender'] ) ) : ?>
				<section class="tsr-prose-section tsr-notice tsr-notice--info">
					<h2>За проверка (виждат се само от администратор)</h2>
					<?php if ( array() !== $tsr_data['suspect'] ) : ?>
						<p>Времена с темпо под 3:00 мин/км: извън рекордите, докато не се провери протоколът.</p>
						<ul>
							<?php foreach ( $tsr_data['suspect'] as $tsr_s ) : ?>
								<li><a href="<?php echo esc_url( (string) get_permalink( (int) $tsr_s['post_id'] ) ); ?>"><?php echo esc_html( $tsr_s['race'] . ' ' . ( $tsr_s['year'] ?: '' ) . ', ' . tsr_runner_km( (float) $tsr_s['km'] ) ); ?></a>: <?php echo esc_html( $tsr_s['name'] . ', ' . $tsr_s['time'] . ' (' . tsr_record_pace( (int) $tsr_s['sec'], (float) $tsr_s['km'] ) . ')' ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php if ( array() !== $tsr_data['nogender'] ) : ?>
						<p>Бързи времена от таблици с мъже и жени заедно, за които полът на бегача не е известен: не са в рекордите.</p>
						<ul>
							<?php foreach ( $tsr_data['nogender'] as $tsr_s ) : ?>
								<li><a href="<?php echo esc_url( (string) get_permalink( (int) $tsr_s['post_id'] ) ); ?>"><?php echo esc_html( $tsr_s['race'] . ' ' . ( $tsr_s['year'] ?: '' ) . ', ' . tsr_runner_km( (float) $tsr_s['km'] ) ); ?></a>: <?php echo esc_html( $tsr_s['name'] . ', ' . $tsr_s['time'] ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<?php if ( array() !== $tsr_holders ) : ?>
				<div class="tsr-rec__sh"><h2>Рекордьори</h2><p>Най-много рекорди, всички трасета и години</p></div>
				<div class="tsr-rec__holders">
					<?php foreach ( $tsr_holders as $tsr_k => $tsr_n ) : ?>
						<?php [ $tsr_g, $tsr_name ] = explode( '|', $tsr_k, 2 ); ?>
						<div class="tsr-rec__holder<?php echo 'F' === $tsr_g ? ' is-f' : ''; ?>">
							<b><?php echo (int) $tsr_n; ?></b>
							<div><a href="<?php echo esc_url( $tsr_profile( $tsr_name ) ); ?>"><?php echo esc_html( $tsr_name ); ?></a><span><?php echo esc_html( ( 1 === $tsr_n ? 'рекорд' : 'рекорда' ) . ( 'F' === $tsr_g ? ' при жените' : ' при мъжете' ) ); ?></span></div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( array() !== $tsr_cards ) : ?>
				<div class="tsr-rec__sh"><h2>Актуални трасета</h2><p>Дистанциите от последното издание на всяко състезание от календара</p></div>
				<div class="tsr-rec__cards">
					<?php foreach ( $tsr_cards as $tsr_c ) : ?>
						<article class="tsr-rec__card" id="<?php echo esc_attr( $tsr_slug( $tsr_c['race'] ) ); ?>" data-s="<?php echo esc_attr( mb_strtolower( $tsr_c['race'] . ' ' . implode( ' ', array_map( static fn( array $r ): string => implode( ' ', array_column( $r['pair'], 'name' ) ), $tsr_c['rows'] ) ) ) ); ?>">
							<div class="tsr-rec__ch">
								<h3><?php echo esc_html( $tsr_c['race'] ); ?><?php if ( '' !== $tsr_c['course'] ) : ?> <span class="tsr-rec__course"><?php echo esc_html( $tsr_c['course'] ); ?></span><?php endif; ?></h3>
								<span><?php echo esc_html( gmdate( 'j', $tsr_c['ts'] ) . ' ' . tsr_bg_month( (int) gmdate( 'n', $tsr_c['ts'] ) ) ); ?></span>
							</div>
							<div class="tsr-rec__colh" aria-hidden="true"><span></span><span>Мъже</span><span class="is-f">Жени</span></div>
							<?php $tsr_n = count( $tsr_c['rows'] ); ?>
							<?php foreach ( $tsr_c['rows'] as $tsr_i => $tsr_r ) : ?>
								<?php [ $tsr_cl, $tsr_cc ] = $tsr_cats( $tsr_i, $tsr_n ); ?>
								<div class="tsr-rec__row">
									<div class="tsr-rec__k"><b><?php echo esc_html( tsr_runner_km( $tsr_r['km'] ) ); ?></b><?php if ( '' !== $tsr_cl ) : ?><i class="is-<?php echo esc_attr( $tsr_cc ); ?>"><?php echo esc_html( $tsr_cl ); ?></i><?php endif; ?><?php if ( '' === $tsr_c['course'] && '' !== $tsr_r['course'] ) : ?><small><?php echo esc_html( $tsr_r['course'] ); ?></small><?php endif; ?></div>
									<?php $tsr_cell( $tsr_r['pair']['M'] ?? null, 'M', true ); ?>
									<?php $tsr_cell( $tsr_r['pair']['F'] ?? null, 'F', true, $tsr_r['pair']['M'] ?? null ); ?>
								</div>
							<?php endforeach; ?>
						</article>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( array() !== $tsr_old ) : ?>
				<div class="tsr-rec__sh" id="rec-old"><h2>Стари трасета и предишни издания</h2><p>Трасета и дистанции, които вече не се бягат</p></div>
				<?php foreach ( $tsr_old as $tsr_race => $tsr_groups ) : ?>
					<?php
					$tsr_years = array_keys( $tsr_editions[ $tsr_race ] ?? array() );
					$tsr_cnt   = array_sum( array_map( 'count', $tsr_groups ) );
					$tsr_names = array();
					foreach ( $tsr_groups as $tsr_list ) {
						foreach ( $tsr_list as $tsr_r ) {
							$tsr_names = array_merge( $tsr_names, array_column( $tsr_r['pair'], 'name' ) );
						}
					}
					?>
					<details class="tsr-rec__old" data-s="<?php echo esc_attr( mb_strtolower( $tsr_race . ' ' . implode( ' ', $tsr_names ) ) ); ?>">
						<summary><?php echo esc_html( $tsr_race ); ?><span><?php echo esc_html( ( array() !== $tsr_years ? ( min( $tsr_years ) === max( $tsr_years ) ? min( $tsr_years ) : min( $tsr_years ) . '–' . max( $tsr_years ) ) . ' · ' : '' ) . $tsr_cnt . ( 1 === $tsr_cnt ? ' дистанция' : ' дистанции' ) ); ?></span></summary>
						<?php foreach ( $tsr_groups as $tsr_course => $tsr_list ) : ?>
							<?php if ( count( $tsr_groups ) > 1 || '' !== $tsr_course ) : ?>
								<div class="tsr-rec__grp"><?php echo esc_html( '' === $tsr_course ? 'Други дистанции' : ( str_starts_with( $tsr_course, 'ново' ) ? 'Други дистанции · ' . $tsr_course : mb_strtoupper( mb_substr( $tsr_course, 0, 1 ) ) . mb_substr( $tsr_course, 1 ) ) ); ?></div>
							<?php endif; ?>
							<?php foreach ( $tsr_list as $tsr_r ) : ?>
								<div class="tsr-rec__row">
									<div class="tsr-rec__k"><b><?php echo esc_html( tsr_runner_km( $tsr_r['km'] ) ); ?></b></div>
									<?php $tsr_cell( $tsr_r['pair']['M'] ?? null, 'M', true ); ?>
									<?php $tsr_cell( $tsr_r['pair']['F'] ?? null, 'F', true, $tsr_r['pair']['M'] ?? null ); ?>
								</div>
							<?php endforeach; ?>
						<?php endforeach; ?>
					</details>
				<?php endforeach; ?>
			<?php endif; ?>
			<p class="tsr-rec__empty" data-tsr-rec-empty hidden>Няма състезание или бегач с това име.</p>
		</div>
	<?php endif; ?>
</main>

<?php get_footer(); ?>
