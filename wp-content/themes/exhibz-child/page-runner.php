<?php
declare( strict_types=1 );
/**
 * Template Name: Профил на бегач
 *
 * Shows a runner's full history across all TrailSeries races.
 * URL: /runner/?runner=Ivan+Ivanov
 * Comparison (owner-approved mockup 2026-11-27, docs/mockups/runner-compare.html):
 * /runner/?runner=A&vs=B[&vs2=C]
 *
 * The query param is deliberately NOT "name": that is a reserved WordPress
 * public query var (post slug) — WP_Query::parse_query() checks it before
 * pagename, so /runner/?name=X hijacks the main query into a single-post
 * lookup for slug "x" and 404s before this template ever runs.
 *
 * The search itself (matching, exact-name rule, duplicate-table dedup) is
 * tsr_runner_find() in inc/runner.php.
 *
 * @package exhibz-child
 */

// ── Input ─────────────────────────────────────────────────────────────────────

// phpcs:disable WordPress.Security.NonceVerification -- read-only GET search.
$tsr_runner_query = trim( sanitize_text_field( wp_unslash( $_GET['runner'] ?? '' ) ) );
$tsr_vs_query     = array();
foreach ( array( 'vs', 'vs2' ) as $tsr_k ) {
	$tsr_v = trim( sanitize_text_field( wp_unslash( $_GET[ $tsr_k ] ?? '' ) ) );
	if ( '' !== $tsr_v ) {
		$tsr_vs_query[ $tsr_k ] = $tsr_v;
	}
}
// phpcs:enable
$tsr_searching = '' !== $tsr_runner_query;

if ( $tsr_searching ) {
	// Search and comparison pages are never indexed (audit H4).
	add_filter(
		'wp_robots',
		static function ( array $robots ): array {
			$robots['noindex'] = true;
			if ( empty( $robots['nofollow'] ) ) { // staging (blog_public=0) already says nofollow
				$robots['follow'] = true;
			}
			return $robots;
		}
	);
}

$tsr_found = $tsr_searching ? tsr_runner_find( $tsr_runner_query ) : null;
$tsr_name  = ( null !== $tsr_found && array() !== $tsr_found['final'] ) ? (string) $tsr_found['final'][0]['full'] : '';

// ── Comparison: each extra runner resolves through the same search ───────────

$tsr_people  = array(); // [ [ 'name' => …, 'rows' => tsr_runner_rows() ], … ]
$tsr_vs_note = array(); // slot → [ 'text' => …, 'choices' => list ]
if ( '' !== $tsr_name ) {
	$tsr_people[] = array( 'name' => $tsr_name, 'rows' => tsr_runner_rows( $tsr_found['final'] ) );
	foreach ( $tsr_vs_query as $tsr_slot => $tsr_q ) {
		$tsr_f = tsr_runner_find( $tsr_q );
		if ( '' !== $tsr_f['error'] ) {
			$tsr_vs_note[ $tsr_slot ] = array( 'text' => 'За сравнение: ' . $tsr_f['error'], 'choices' => array() );
		} elseif ( $tsr_f['too_many'] ) {
			$tsr_vs_note[ $tsr_slot ] = array( 'text' => 'Твърде много съвпадения за „' . $tsr_q . '". Въведете пълните име и фамилия.', 'choices' => array() );
		} elseif ( array() !== $tsr_f['choices'] ) {
			$tsr_vs_note[ $tsr_slot ] = array( 'text' => 'Няколко бегачи отговарят на „' . $tsr_q . '". С кого да сравня?', 'choices' => $tsr_f['choices'] );
		} elseif ( array() === $tsr_f['final'] ) {
			$tsr_vs_note[ $tsr_slot ] = array( 'text' => 'Не е намерен бегач „' . $tsr_q . '" за сравнение.', 'choices' => array() );
		} else {
			$tsr_n = (string) $tsr_f['final'][0]['full'];
			if ( ! in_array( $tsr_n, array_column( $tsr_people, 'name' ), true ) ) {
				$tsr_people[] = array( 'name' => $tsr_n, 'rows' => tsr_runner_rows( $tsr_f['final'] ) );
			}
		}
	}
}

get_header();

$tsr_index_url = add_query_arg( 'g', tsr_cache_gen(), rest_url( 'tsr/v1/runners' ) );
if ( ! $tsr_searching ) {
	// Start page before a search (owner-approved mockup 2026-11-20).
	tsr_runner_overview_print( $tsr_index_url );
	get_footer();
	return;
}
$tsr_page = get_permalink();
?>

<div class="tsr-page-hero">
	<div class="tsr-container">
		<p class="tsr-page-hero__kicker">TrailSeries.bg</p>
		<h1 class="tsr-page-hero__title">Бегаческа статистика</h1>
		<p class="tsr-page-hero__subtitle">Стартове, лични рекорди и постижения на всеки бегач от 2012 г. насам</p>
	</div>
</div>

<main id="main" class="tsr-page-content">
	<div class="tsr-container">

		<?php tsr_page_breadcrumbs( 'Бегаческа статистика' ); ?>

		<form class="tsr-runner-search" method="get" action="" data-tsr-runner-search data-index="<?php echo esc_url( $tsr_index_url ); ?>">
			<label class="screen-reader-text" for="tsr-runner-name">Имена на бегача</label>
			<input
				id="tsr-runner-name"
				class="tsr-runner-search__input"
				type="search"
				name="runner"
				placeholder="Търси бегач: име, фамилия…"
				value="<?php echo esc_attr( $tsr_runner_query ); ?>"
				autocomplete="off"
				autocorrect="off"
				autocapitalize="none"
				enterkeyhint="search"
				spellcheck="false">
			<button class="tsr-runner-search__btn" type="submit">Търси</button>
		</form>

		<?php if ( '' !== $tsr_found['error'] ) : ?>

			<div class="tsr-notice tsr-notice--info">
				<p><?php echo esc_html( $tsr_found['error'] ); ?></p>
			</div>

		<?php elseif ( $tsr_found['too_many'] ) : ?>

			<div class="tsr-notice tsr-notice--info">
				<p>Твърде много съвпадения за „<?php echo esc_html( $tsr_runner_query ); ?>". Въведете пълните име и фамилия.</p>
			</div>

		<?php elseif ( array() !== $tsr_found['choices'] ) : ?>

			<div class="tsr-notice tsr-notice--info">
				<p><?php echo esc_html( ( count( $tsr_found['choices'] ) + $tsr_found['more'] ) . ' бегачи отговарят на „' . $tsr_runner_query . '". Изберете:' ); ?></p>
			</div>
			<ul class="tsr-runner-choices">
				<?php foreach ( $tsr_found['choices'] as $tsr_choice ) : ?>
					<li>
						<a href="<?php echo esc_url( add_query_arg( array_merge( array_map( 'rawurlencode', $tsr_vs_query ), array( 'runner' => rawurlencode( $tsr_choice['name'] ) ) ), $tsr_page ) ); ?>"><?php echo esc_html( $tsr_choice['name'] ); ?></a>
						<span class="tsr-runner-choices__count">- <?php echo esc_html( tsr_runner_count( (int) $tsr_choice['starts'], 'старт', 'старта' ) . ( ! empty( $tsr_choice['meta'] ) ? ' · ' . $tsr_choice['meta'] : '' ) ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $tsr_found['more'] > 0 ) : ?>
				<p class="tsr-runner-choices__more">… и още <?php echo esc_html( (string) $tsr_found['more'] ); ?>. Уточнете търсенето.</p>
			<?php endif; ?>

		<?php elseif ( '' === $tsr_name ) : ?>

			<div class="tsr-notice tsr-notice--info">
				<p>Не е намерен бегач с имена „<?php echo esc_html( $tsr_runner_query ); ?>" в базата с резултати. Проверете правописа и въведете името така, както е в протокола.</p>
			</div>

		<?php else : ?>

			<?php foreach ( $tsr_vs_note as $tsr_slot => $tsr_note ) : ?>
				<div class="tsr-notice tsr-notice--info">
					<p><?php echo esc_html( $tsr_note['text'] ); ?></p>
				</div>
				<?php if ( array() !== $tsr_note['choices'] ) : ?>
					<ul class="tsr-runner-choices">
						<?php foreach ( $tsr_note['choices'] as $tsr_choice ) : ?>
							<li>
								<a href="<?php echo esc_url( add_query_arg( array_merge( array( 'runner' => rawurlencode( $tsr_name ) ), array_map( 'rawurlencode', $tsr_vs_query ), array( $tsr_slot => rawurlencode( $tsr_choice['name'] ) ) ), $tsr_page ) ); ?>"><?php echo esc_html( $tsr_choice['name'] ); ?></a>
								<span class="tsr-runner-choices__count">- <?php echo esc_html( tsr_runner_count( (int) $tsr_choice['starts'], 'старт', 'старта' ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endforeach; ?>

			<?php
			if ( count( $tsr_people ) >= 2 ) {
				tsr_runner_compare_print( $tsr_people, (string) $tsr_page, $tsr_index_url );
			} else {
				tsr_runner_profile_print( $tsr_name, $tsr_people[0]['rows'], tsr_runner_mates( $tsr_found['final'], $tsr_name ), $tsr_index_url );
			}
			?>

		<?php endif; ?>

	</div><!-- .tsr-container -->
</main>

<?php get_footer(); ?>
