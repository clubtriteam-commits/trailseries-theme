<?php
declare( strict_types=1 );
/**
 * Single calendar event (EventON `ajde_events`) — the site's own page.
 *
 * Owner-approved 2026-11-19 (mockup v3): photo hero (season, date, countdown,
 * place, start; registration / calendar file / directions / last results);
 * sticky section tabs; left column: about (description, "със съдействието
 * на", highlight cards), distances from data/tracks.json, programme, fees and
 * registration, getting there; right sidebar: key facts and the season's
 * cause block (Tools → Кауза на сезона); then course records (KOM / QOM,
 * owner's variant Г) and the event's partners. Owner content comes from the
 * admin box "Страница на събитието" (functions.php). Loaded through the
 * template_include filter in functions.php (priority 100, after EventON).
 *
 * Times: EventON stores the wall-clock time the organiser typed as a UTC
 * timestamp — always gmdate(), never wp_date().
 *
 * @package exhibz-child
 */

get_header();

while ( have_posts() ) :
	the_post();

	$tsr_id    = get_the_ID();
	$tsr_title = html_entity_decode( get_the_title(), ENT_QUOTES, 'UTF-8' );
	$tsr_race  = tsr_runner_event_name( tsr_event_base_name( $tsr_title ) );
	[ $tsr_start ] = tsr_event_times( $tsr_id );
	$tsr_year  = $tsr_start > 0 ? (int) gmdate( 'Y', $tsr_start ) : (int) ( tsr_title_year( $tsr_title ) ?? 0 );
	$tsr_place = trim( (string) get_post_meta( $tsr_id, 'evcal_location_raw', true ) );
	$tsr_today = strtotime( wp_date( 'Y-m-d', time(), new DateTimeZone( 'Europe/Sofia' ) ) . ' UTC' );
	$tsr_days  = $tsr_start > 0 ? (int) round( ( strtotime( gmdate( 'Y-m-d', $tsr_start ) . ' UTC' ) - $tsr_today ) / DAY_IN_SECONDS ) : null;
	$tsr_dirs  = tsr_event_directions_url( $tsr_id );
	$tsr_prog  = tsr_event_programme( $tsr_id );
	$tsr_desc  = trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $tsr_id ) ) );

	// Hero photo: this event's, else the latest photo of the same race.
	$tsr_photo_id = (int) get_post_thumbnail_id( $tsr_id );
	if ( ! $tsr_photo_id ) {
		foreach ( get_posts( array( 'post_type' => 'ajde_events', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'meta_value_num', 'meta_key' => 'evcal_srow', 'order' => 'DESC', 'fields' => 'ids' ) ) as $tsr_other ) { // phpcs:ignore WordPress.DB.SlowDBQuery -- ~20 events.
			if ( get_post_thumbnail_id( $tsr_other ) && tsr_runner_event_name( tsr_event_base_name( html_entity_decode( get_the_title( $tsr_other ), ENT_QUOTES, 'UTF-8' ) ) ) === $tsr_race ) {
				$tsr_photo_id = (int) get_post_thumbnail_id( $tsr_other );
				break;
			}
		}
	}

	// Current tracks of the race, longest first (ADR-004).
	$tsr_events_json = tsr_tracks_events();
	$tsr_tracks      = array();
	foreach ( $tsr_events_json as $tsr_te ) {
		if ( tsr_runner_event_name( (string) ( $tsr_te['name'] ?? '' ) ) === $tsr_race ) {
			foreach ( (array) ( $tsr_te['tracks'] ?? array() ) as $tsr_tr ) {
				if ( 'current' === tsr_track_status( $tsr_tr ) && null !== tsr_track_nominal_km( $tsr_tr ) ) {
					$tsr_tracks[] = $tsr_tr;
				}
			}
		}
	}
	usort( $tsr_tracks, static fn( array $a, array $b ): int => tsr_track_nominal_km( $b ) <=> tsr_track_nominal_km( $a ) );
	$tsr_profiles = $tsr_tracks ? tsr_track_profiles( $tsr_events_json ) : array();
	$tsr_colour   = static function ( array $tr ): string {
		return in_array( $tr['slug'] ?? '', TSR_TRACK_XL_SLUGS, true ) ? 'xl' : tsr_track_cat( tsr_track_nominal_km( $tr ) );
	};
	$tsr_km_label = static fn( array $tr ): string => str_replace( '.', ',', rtrim( rtrim( number_format( (float) tsr_track_nominal_km( $tr ), 1, '.', '' ), '0' ), '.' ) ) . ' км';

	// Latest edition with results (up to this event's year) for the hero button.
	$tsr_seasons = array(); // season => event_base
	foreach ( tsr_results_index() as $tsr_e ) {
		if ( tsr_runner_event_name( (string) $tsr_e['event_base'] ) === $tsr_race ) {
			$tsr_seasons[ (int) $tsr_e['season'] ] = $tsr_seasons[ (int) $tsr_e['season'] ] ?? (string) $tsr_e['event_base'];
		}
	}
	krsort( $tsr_seasons );
	$tsr_last = 0;
	foreach ( array_keys( $tsr_seasons ) as $tsr_s ) {
		if ( 0 === $tsr_year || $tsr_s <= $tsr_year ) {
			$tsr_last = $tsr_s;
			break;
		}
	}
	$tsr_last_url = $tsr_last ? tsr_event_results_url( $tsr_seasons[ $tsr_last ], $tsr_last ) : '';
	$tsr_records  = tsr_track_records();

	// Owner-edited content (admin box "Страница на събитието").
	$tsr_hl       = tsr_event_lines( $tsr_id, '_tsr_highlights' );
	$tsr_fees     = tsr_event_lines( $tsr_id, '_tsr_fees' );
	$tsr_go       = tsr_event_lines( $tsr_id, '_tsr_getting_there' );
	$tsr_reg      = (string) get_post_meta( $tsr_id, '_tsr_reg_url', true );
	if ( '' === $tsr_reg && null !== $tsr_days && $tsr_days >= 0 ) {
		$tsr_reg = TSR_REG_URL_DEFAULT; // upcoming race without its own link: the drace.bg front page lists them all
	} elseif ( null !== $tsr_days && $tsr_days < 0 ) {
		$tsr_reg = ''; // registration closed
	}
	$tsr_kids     = (string) get_post_meta( $tsr_id, '_tsr_kids', true );
	$tsr_surface  = (string) get_post_meta( $tsr_id, '_tsr_surface', true );
	$tsr_support  = (string) get_post_meta( $tsr_id, '_tsr_support', true );
	$tsr_sphoto   = (string) get_post_meta( $tsr_id, '_tsr_start_photo', true );
	$tsr_partners = tsr_event_partners( $tsr_id );
	$tsr_cause    = tsr_cause();
	$tsr_cause_on = $tsr_cause['on'] && '' !== $tsr_cause['title'] && '1' !== get_post_meta( $tsr_id, '_tsr_hide_cause', true );

	$tsr_runner_url = static fn( string $name ): string => add_query_arg( 'runner', rawurlencode( $name ), home_url( '/runner/' ) );
	$tsr_has_rec    = false;
	foreach ( $tsr_tracks as $tsr_tr ) {
		$tsr_has_rec = $tsr_has_rec || ! empty( $tsr_records['tracks'][ $tsr_tr['slug'] ] );
	}

	// schema.org SportsEvent — wall-clock time in Sofia with its real offset.
	if ( $tsr_start > 0 ) {
		$tsr_tz = new DateTimeZone( 'Europe/Sofia' );
		$tsr_ld = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'SportsEvent',
			'name'                => $tsr_title,
			'startDate'           => ( new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', $tsr_start ), $tsr_tz ) )->format( 'c' ),
			'eventStatus'         => 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
			'url'                 => get_permalink(),
			'organizer'           => array( '@type' => 'Organization', 'name' => 'TrailSeries.bg', 'url' => home_url( '/' ) ),
		);
		if ( '' !== $tsr_place ) {
			$tsr_ld['location'] = array( '@type' => 'Place', 'name' => $tsr_place, 'address' => $tsr_place . ', България' );
		}
		if ( $tsr_photo_id ) {
			$tsr_ld['image'] = array( (string) wp_get_attachment_image_url( $tsr_photo_id, 'large' ) );
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $tsr_ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
	}

	$tsr_headline = (string) get_post_meta( $tsr_id, '_tsr_headline', true );
	$tsr_slogo    = (string) get_post_meta( $tsr_id, '_tsr_support_logo', true );
	$tsr_has_about = '' !== $tsr_desc || '' !== $tsr_support || '' !== $tsr_headline;
	$tsr_ics       = ( $tsr_start > 0 && $tsr_days >= 0 ) ? add_query_arg( 'ics', '1', get_permalink() ) : '';

	// "от 13 €": the lowest paid fee of the list, in the list's own currency text.
	$tsr_from_fee = '';
	$tsr_low      = null;
	foreach ( $tsr_fees as $tsr_f ) {
		if ( preg_match( '/^\s*(\d+(?:[.,]\d+)?)\s*(.*)$/u', (string) ( $tsr_f[0] ?? '' ), $tsr_m ) && (float) str_replace( ',', '.', $tsr_m[1] ) > 0 ) {
			$tsr_v = (float) str_replace( ',', '.', $tsr_m[1] );
			if ( null === $tsr_low || $tsr_v < $tsr_low ) {
				$tsr_low      = $tsr_v;
				$tsr_from_fee = 'от ' . trim( $tsr_m[1] . ' ' . $tsr_m[2] );
			}
		}
	}
	$tsr_weekday = array( 'неделя', 'понеделник', 'вторник', 'сряда', 'четвъртък', 'петък', 'събота' );
	?>

<div class="tsr-ev tsr-ev2">
	<section class="tsr-ev__hero<?php echo $tsr_photo_id ? ' tsr-ev__hero--photo' : ''; ?>">
		<?php
		if ( $tsr_photo_id ) {
			echo wp_get_attachment_image( $tsr_photo_id, 'full', false, array( 'class' => 'tsr-ev__hero-img', 'alt' => '', 'sizes' => '100vw', 'loading' => 'eager', 'fetchpriority' => 'high' ) );
		}
		?>
		<div class="tsr-container">
			<p class="tsr-ev__kicker">Trail Series<?php echo $tsr_year ? ' · ' . esc_html( tsr_season_label( $tsr_year ) ) : ''; ?></p>
			<?php if ( $tsr_start > 0 ) : ?>
				<div class="tsr-ev__pills">
					<time class="tsr-ev__date" datetime="<?php echo esc_attr( gmdate( 'Y-m-d', $tsr_start ) ); ?>"><b><?php echo esc_html( gmdate( 'j', $tsr_start ) ); ?></b> <?php echo esc_html( tsr_bg_month_short( (int) gmdate( 'n', $tsr_start ) ) . ' ' . gmdate( 'Y', $tsr_start ) ); ?></time>
					<span class="tsr-ev__in<?php echo $tsr_days < 0 ? ' tsr-ev__in--past' : ''; ?>"><?php echo esc_html( $tsr_days < 0 ? 'преминало' : tsr_in_days( (int) $tsr_days ) ); ?></span>
				</div>
			<?php endif; ?>
			<h1 class="tsr-ev__title"><?php echo esc_html( $tsr_title ); ?></h1>
			<?php if ( '' !== $tsr_place || $tsr_start > 0 ) : ?>
				<p class="tsr-ev__where">
					<?php if ( '' !== $tsr_place ) : ?><b><?php echo esc_html( $tsr_place ); ?></b><?php endif; ?>
					<?php echo ( '' !== $tsr_place && $tsr_start > 0 ) ? ' · ' : ''; ?>
					<?php echo $tsr_start > 0 ? 'старт ' . esc_html( gmdate( 'H:i', $tsr_start ) ) : ''; ?>
				</p>
			<?php endif; ?>
			<div class="tsr-ev__cta">
				<?php if ( '' !== $tsr_reg && $tsr_days >= 0 ) : ?>
					<a class="tsr-ev__btn tsr-ev__btn--main" href="<?php echo esc_url( $tsr_reg ); ?>" target="_blank" rel="noopener">Регистрация<span class="screen-reader-text"> (нов прозорец)</span></a>
				<?php endif; ?>
				<?php if ( '' !== $tsr_dirs ) : ?>
					<a class="tsr-ev__btn" href="<?php echo esc_url( ( $tsr_go || '' !== $tsr_sphoto ) ? '#ev-go' : $tsr_dirs ); ?>"<?php echo ( $tsr_go || '' !== $tsr_sphoto ) ? '' : ' target="_blank" rel="noopener"'; ?>>
						<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11Zm0-8.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
						Как да стигна
					</a>
				<?php endif; ?>
				<?php if ( '' !== $tsr_last_url ) : ?>
					<a class="tsr-ev__btn" href="<?php echo esc_url( $tsr_last_url ); ?>">Резултати <?php echo esc_html( (string) $tsr_last ); ?></a>
				<?php endif; ?>
			</div>
		</div>
	</section>

	<main id="main" class="tsr-ev2__main">

		<?php // ── About + key facts ─────────────────────────────────────── ?>
		<section class="tsr-ev2__band" id="ev-about">
			<div class="tsr-container">
				<?php tsr_page_breadcrumbs( $tsr_title, array( array( 'label' => 'Календар', 'url' => home_url( '/calendar/' ) ) ) ); ?>
				<div class="tsr-ev2__about<?php echo $tsr_has_about ? '' : ' is-solo'; ?>">
					<?php if ( $tsr_has_about ) : ?>
						<div class="tsr-ev2__text">
							<span class="tsr-ev2__eyebrow">За състезанието</span>
							<?php if ( '' !== $tsr_headline ) : ?><h2 class="tsr-ev2__h2"><?php echo esc_html( $tsr_headline ); ?></h2><?php endif; ?>
							<?php if ( '' !== $tsr_desc ) : ?>
								<div class="tsr-ev2__desc tsr-single-content">
									<?php echo wp_kses_post( do_blocks( (string) get_post_field( 'post_content', $tsr_id ) ) ); ?>
								</div>
							<?php endif; ?>
							<?php if ( '' !== $tsr_support ) : ?>
								<p class="tsr-ev2__support">
									<span>Със съдействието на</span>
									<?php if ( '' !== $tsr_slogo ) : ?>
										<img src="<?php echo esc_url( $tsr_slogo ); ?>" alt="<?php echo esc_attr( $tsr_support ); ?>" loading="lazy" decoding="async">
									<?php else : ?>
										<b><?php echo esc_html( $tsr_support ); ?></b>
									<?php endif; ?>
								</p>
							<?php endif; ?>
						</div>
					<?php endif; ?>
					<aside class="tsr-ev2__fact" aria-label="Накратко">
						<?php if ( $tsr_start > 0 ) : ?>
							<div class="tsr-ev2__fact-top">
								<span class="tsr-ev2__fact-d"><?php echo esc_html( gmdate( 'j', $tsr_start ) ); ?></span>
								<div><b><?php echo esc_html( tsr_bg_month( (int) gmdate( 'n', $tsr_start ) ) . ' ' . gmdate( 'Y', $tsr_start ) ); ?></b><span><?php echo esc_html( $tsr_weekday[ (int) gmdate( 'w', $tsr_start ) ] . ' · старт ' . gmdate( 'H:i', $tsr_start ) ); ?></span></div>
							</div>
						<?php endif; ?>
						<dl>
							<?php if ( '' !== $tsr_place ) : ?><div><dt>Място</dt><dd><?php echo esc_html( $tsr_place ); ?></dd></div><?php endif; ?>
							<?php if ( $tsr_tracks ) : ?><div><dt>Дистанции</dt><dd><?php echo esc_html( implode( ' · ', array_map( static fn( array $t ): string => str_replace( ' км', '', $tsr_km_label( $t ) ), $tsr_tracks ) ) . ' км' ); ?></dd></div><?php endif; ?>
							<?php if ( '' !== $tsr_surface ) : ?><div><dt>Настилка</dt><dd><?php echo esc_html( $tsr_surface ); ?></dd></div><?php endif; ?>
							<?php if ( '' !== $tsr_kids ) : ?><div><dt>Детско бягане</dt><dd><?php echo esc_html( $tsr_kids ); ?></dd></div><?php endif; ?>
							<?php if ( '' !== $tsr_from_fee ) : ?><div><dt>Такса</dt><dd><?php echo esc_html( $tsr_from_fee ); ?></dd></div><?php endif; ?>
						</dl>
						<?php if ( ( '' !== $tsr_reg && $tsr_days >= 0 ) || '' !== $tsr_ics ) : ?>
							<div class="tsr-ev2__fact-cta">
								<?php if ( '' !== $tsr_reg && $tsr_days >= 0 ) : ?>
									<a class="tsr-ev2__btn" href="<?php echo esc_url( $tsr_reg ); ?>" target="_blank" rel="noopener">Регистрация<span class="screen-reader-text"> (нов прозорец)</span></a>
								<?php endif; ?>
								<?php if ( '' !== $tsr_ics ) : ?>
									<a class="tsr-ev2__cal" href="<?php echo esc_url( $tsr_ics ); ?>" rel="nofollow">Добави в календара</a>
								<?php endif; ?>
							</div>
						<?php endif; ?>
					</aside>
				</div>
			</div>
		</section>

		<?php // ── Highlights ────────────────────────────────────────────── ?>
		<?php if ( $tsr_hl ) : ?>
			<section class="tsr-ev2__band tsr-ev2__band--navy" aria-labelledby="ev-hl-h">
				<div class="tsr-container">
					<span class="tsr-ev2__eyebrow">Какво го прави специално</span>
					<h2 class="tsr-ev2__h2" id="ev-hl-h"><?php echo 3 === count( $tsr_hl ) ? 'Три неща, които да знаеш' : 'Какво да знаеш'; ?></h2>
					<div class="tsr-ev2__hl">
						<?php foreach ( $tsr_hl as $tsr_h ) : ?>
							<?php [ $tsr_ic, $tsr_ht, $tsr_hx ] = array_pad( count( $tsr_h ) >= 3 ? $tsr_h : array_merge( array( '' ), $tsr_h ), 3, '' ); ?>
							<article>
								<?php if ( '' !== $tsr_ic ) : ?><span class="tsr-ev2__hl-ic" aria-hidden="true"><?php echo esc_html( $tsr_ic ); ?></span><?php endif; ?>
								<h3><?php echo esc_html( $tsr_ht ); ?></h3>
								<?php if ( '' !== $tsr_hx ) : ?><p><?php echo esc_html( $tsr_hx ); ?></p><?php endif; ?>
							</article>
						<?php endforeach; ?>
					</div>
				</div>
			</section>
		<?php endif; ?>

		<?php // ── Distances with their records ──────────────────────────── ?>
		<?php if ( $tsr_tracks ) : ?>
			<section class="tsr-ev2__band tsr-ev2__band--grey" id="ev-dist" aria-labelledby="ev-dist-h">
				<div class="tsr-container">
					<span class="tsr-ev2__eyebrow">Трасета</span>
					<h2 class="tsr-ev2__h2" id="ev-dist-h"><?php echo $tsr_has_rec ? 'Дистанции и рекорди' : 'Дистанции'; ?></h2>
					<p class="tsr-ev2__sub">Измерени по GPX.<?php echo $tsr_has_rec ? ' Рекордите са на сегашните трасета.' : ''; ?></p>
					<div class="tsr-ev2__dists">
						<?php foreach ( $tsr_tracks as $tsr_tr ) : ?>
							<?php
							$tsr_c    = $tsr_colour( $tsr_tr );
							$tsr_laps = tsr_track_laps( $tsr_tr );
							$tsr_prof = $tsr_profiles[ (string) ( $tsr_tr['points_file'] ?? '' ) ] ?? array();
							$tsr_catn = array( 'short' => 'къса', 'medium' => 'средна', 'long' => 'дълга', 'xl' => 'дълга' )[ $tsr_c ] ?? '';
							$tsr_rec  = $tsr_records['tracks'][ $tsr_tr['slug'] ] ?? array();
							$tsr_from = tsr_track_records_from( $tsr_tr );
							$tsr_eff  = (float) $tsr_tr['distance_km'];
							?>
							<article class="tsr-ev2__dist tsr-ev--<?php echo esc_attr( $tsr_c ); ?>">
								<div class="tsr-ev2__dist-h">
									<h3><?php echo esc_html( $tsr_km_label( $tsr_tr ) ); ?></h3>
									<?php if ( '' !== $tsr_catn ) : ?><span class="tsr-ev__cat"><?php echo esc_html( $tsr_catn ); ?></span><?php endif; ?>
								</div>
								<dl class="tsr-ev2__stats">
									<div><dt>По GPX</dt><dd><?php echo esc_html( number_format_i18n( (float) $tsr_tr['distance_km'], 1 ) ); ?> км</dd></div>
									<?php if ( isset( $tsr_tr['ascent_m'] ) ) : ?><div><dt>Изкачване</dt><dd><?php echo esc_html( number_format_i18n( (int) $tsr_tr['ascent_m'] ) ); ?> м</dd></div><?php endif; ?>
									<?php if ( isset( $tsr_tr['highest_m'] ) ) : ?><div><dt>Най-висока точка</dt><dd><?php echo esc_html( number_format_i18n( (int) $tsr_tr['highest_m'] ) ); ?> м</dd></div><?php endif; ?>
									<div><dt>Обиколки</dt><dd><?php echo (int) max( 1, $tsr_laps ); ?></dd></div>
								</dl>
								<?php echo tsr_track_spark( $tsr_prof ); // phpcs:ignore WordPress.Security.EscapeOutput -- numeric SVG. ?>
								<?php if ( $tsr_rec ) : ?>
									<div class="tsr-ev2__recs">
										<?php foreach ( array( 'M' => 'Рекорд мъже', 'F' => 'Рекорд жени' ) as $tsr_g => $tsr_lab ) : ?>
											<?php
											if ( empty( $tsr_rec[ $tsr_g ] ) ) {
												continue;
											}
											$tsr_r    = $tsr_rec[ $tsr_g ];
											$tsr_pace = $tsr_eff > 0 ? (int) round( $tsr_r['s'] / $tsr_eff ) : 0;
											?>
											<div class="tsr-ev2__rec<?php echo 'F' === $tsr_g ? ' is-f' : ''; ?>">
												<span class="tsr-ev2__rec-l"><?php echo esc_html( $tsr_lab ); ?></span>
												<span class="tsr-ev2__rec-t"><?php echo esc_html( tsr_runner_hms( $tsr_r['s'] ) ); ?><?php if ( $tsr_pace > 0 ) : ?><small><?php echo esc_html( sprintf( '%d:%02d/км', intdiv( $tsr_pace, 60 ), $tsr_pace % 60 ) ); ?></small><?php endif; ?></span>
												<a href="<?php echo esc_url( $tsr_runner_url( $tsr_r['name'] ) ); ?>"><?php echo esc_html( $tsr_r['name'] ); ?></a>
												<span class="tsr-ev2__rec-y"><?php echo esc_html( (string) $tsr_r['year'] ); ?></span>
											</div>
										<?php endforeach; ?>
										<?php if ( $tsr_from > 0 ) : ?><p class="tsr-ev2__since"><?php echo esc_html( 'Трасето е от ' . $tsr_from . '.' ); ?></p><?php endif; ?>
									</div>
								<?php endif; ?>
								<a class="tsr-ev2__more" href="<?php echo esc_url( home_url( '/traseta/#t-' . $tsr_tr['slug'] ) ); ?>">Карта и профил<span class="screen-reader-text"> - <?php echo esc_html( $tsr_km_label( $tsr_tr ) ); ?></span> ›</a>
							</article>
						<?php endforeach; ?>
					</div>
					<?php if ( $tsr_has_rec ) : ?>
						<p class="tsr-ev2__note"><a href="<?php echo esc_url( add_query_arg( 'sabitie', sanitize_title( $tsr_race ), home_url( '/event/' ) ) ); ?>">Цялата история на състезанието ›</a></p>
					<?php endif; ?>
				</div>
			</section>
		<?php endif; ?>

		<?php // ── Programme and fees ────────────────────────────────────── ?>
		<?php if ( $tsr_prog || $tsr_fees ) : ?>
			<section class="tsr-ev2__band" id="ev-prog">
				<div class="tsr-container tsr-ev2__two<?php echo ( $tsr_prog && $tsr_fees ) ? '' : ' is-one'; ?>">
					<?php if ( $tsr_prog ) : ?>
						<div>
							<span class="tsr-ev2__eyebrow">В деня на старта</span>
							<h2 class="tsr-ev2__h2">Програма</h2>
							<ol class="tsr-ev2__tl">
								<?php foreach ( $tsr_prog as [ $tsr_t, $tsr_txt ] ) : ?>
									<li><b><?php echo esc_html( $tsr_t ); ?></b><span><?php echo esc_html( $tsr_txt ); ?></span></li>
								<?php endforeach; ?>
							</ol>
						</div>
					<?php endif; ?>
					<?php if ( $tsr_fees ) : ?>
						<div id="ev-fee">
							<span class="tsr-ev2__eyebrow">Участие</span>
							<h2 class="tsr-ev2__h2">Такси</h2>
							<div class="tsr-ev2__fees">
								<?php foreach ( $tsr_fees as $tsr_i => $tsr_f ) : ?>
									<?php [ $tsr_amt, $tsr_ft, $tsr_fn ] = array_pad( $tsr_f, 3, '' ); ?>
									<div class="tsr-ev2__fee<?php echo 0 === $tsr_i ? ' is-main' : ''; ?>">
										<b><?php echo esc_html( $tsr_amt ); ?></b>
										<?php if ( '' !== $tsr_ft ) : ?><strong><?php echo esc_html( $tsr_ft ); ?></strong><?php endif; ?>
										<?php if ( '' !== $tsr_fn ) : ?><span><?php echo esc_html( $tsr_fn ); ?></span><?php endif; ?>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endif; ?>
				</div>
			</section>
		<?php endif; ?>

		<?php // ── Getting there ─────────────────────────────────────────── ?>
		<?php if ( $tsr_go || '' !== $tsr_sphoto ) : ?>
			<section class="tsr-ev2__band tsr-ev2__band--grey" id="ev-go" aria-labelledby="ev-go-h">
				<div class="tsr-container tsr-ev2__go<?php echo '' !== $tsr_sphoto ? '' : ' is-one'; ?>">
					<?php if ( '' !== $tsr_sphoto ) : ?>
						<figure><?php echo tsr_url_image( $tsr_sphoto, 'Мястото на старта', '(max-width: 900px) calc(100vw - 2rem), 520px' ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?></figure>
					<?php endif; ?>
					<div>
						<span class="tsr-ev2__eyebrow">Локация</span>
						<h2 class="tsr-ev2__h2" id="ev-go-h">Как да стигна</h2>
						<?php if ( $tsr_go ) : ?>
							<ul>
								<?php foreach ( $tsr_go as $tsr_g ) : ?>
									<?php [ $tsr_ic, $tsr_gt, $tsr_gx ] = array_pad( count( $tsr_g ) >= 3 ? $tsr_g : array_merge( array( '' ), $tsr_g ), 3, '' ); ?>
									<li><i aria-hidden="true"><?php echo esc_html( $tsr_ic ); ?></i><div><b><?php echo esc_html( $tsr_gt ); ?></b><?php if ( '' !== $tsr_gx ) : ?><span><?php echo esc_html( $tsr_gx ); ?></span><?php endif; ?></div></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( '' !== $tsr_dirs ) : ?>
							<a class="tsr-ev2__btn tsr-ev2__btn--line" href="<?php echo esc_url( $tsr_dirs ); ?>" target="_blank" rel="noopener">Отвори в Google Maps<span class="screen-reader-text"> (нов прозорец)</span></a>
						<?php endif; ?>
					</div>
				</div>
			</section>
		<?php endif; ?>

		<?php // ── Cause and partners ────────────────────────────────────── ?>
		<?php if ( $tsr_cause_on || $tsr_partners || '' !== $tsr_slogo ) : ?>
			<section class="tsr-ev2__band">
				<div class="tsr-container">
					<?php if ( $tsr_cause_on ) : ?>
						<div class="tsr-ev2__cause">
							<span class="tsr-ev2__cause-i" aria-hidden="true">🎗</span>
							<div>
								<?php $tsr_ck = trim( (string) preg_replace( '/^[^\p{L}\p{N}]+/u', '', $tsr_cause['kicker'] ) ); // the icon beside it already carries the ribbon ?>
								<b><?php echo esc_html( ( '' !== $tsr_ck ? $tsr_ck . ': ' : '' ) . $tsr_cause['title'] ); ?></b>
								<?php if ( '' !== $tsr_cause['text'] ) : ?><span><?php echo esc_html( $tsr_cause['text'] ); ?></span><?php endif; ?>
							</div>
							<?php if ( $tsr_cause['links'] ) : ?>
								<p>
									<?php foreach ( $tsr_cause['links'] as [ $tsr_lt, $tsr_lu ] ) : ?>
										<a href="<?php echo esc_url( $tsr_lu ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $tsr_lt ); ?> ›</a>
									<?php endforeach; ?>
								</p>
							<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ( $tsr_partners || '' !== $tsr_slogo ) : ?>
						<div class="tsr-ev2__partners" aria-labelledby="ev-partners-h">
							<span class="tsr-ev2__eyebrow">Благодарим на</span>
							<h2 class="tsr-ev2__h2" id="ev-partners-h">Партньори</h2>
							<ul>
								<?php if ( '' !== $tsr_slogo ) : ?>
									<li><span><img src="<?php echo esc_url( $tsr_slogo ); ?>" alt="<?php echo esc_attr( $tsr_support ); ?>" loading="lazy" decoding="async"></span></li>
								<?php endif; ?>
								<?php foreach ( $tsr_partners as $tsr_p ) : ?>
									<?php
									$tsr_pu    = (string) get_post_meta( $tsr_p->ID, '_tsr_partner_url', true );
									$tsr_pname = get_the_title( $tsr_p );
									$tsr_pimg  = get_the_post_thumbnail( $tsr_p, 'medium', array( 'alt' => $tsr_pname, 'loading' => 'lazy', 'decoding' => 'async' ) );
									$tsr_inner = '' !== $tsr_pimg ? $tsr_pimg : '<em>' . esc_html( $tsr_pname ) . '</em>';
									?>
									<li>
										<?php if ( '' !== $tsr_pu ) : ?>
											<a href="<?php echo esc_url( $tsr_pu ); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr( $tsr_pname ); ?>"><?php echo $tsr_inner; // phpcs:ignore WordPress.Security.EscapeOutput -- core image markup / escaped name. ?></a>
										<?php else : ?>
											<span><?php echo $tsr_inner; // phpcs:ignore WordPress.Security.EscapeOutput -- core image markup / escaped name. ?></span>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
				</div>
			</section>
		<?php endif; ?>
	</main>
</div>

	<?php
endwhile;

get_footer();
