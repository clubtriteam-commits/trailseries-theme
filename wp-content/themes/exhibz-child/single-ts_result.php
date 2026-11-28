<?php
declare( strict_types=1 );
/**
 * Single race-result page.
 *
 * Two render modes:
 *
 *  - Standalone: a section post with no extending siblings renders its own
 *    hero + table, exactly as before (linked from /rezultati/ etc.).
 *
 *  - Hub: a post whose slug other posts extend ("{slug}-{cat}") renders ALL
 *    those sections as an accordion — one per category. This preserves the
 *    old site's single-page-multi-category format at the exact legacy URL
 *    (SEO, iron rule 3), e.g. /baba-marta-run26-results/ shows 16КМ МЪЖЕ,
 *    16КМ ЖЕНИ, 10КМ МЪЖЕ, ... together.
 *
 * Slug reality: bulk-import derives "{page_slug}--{cat_part}" but
 * wp_insert_post()'s sanitize_title() collapses the double dash, so stored
 * sibling slugs are "{page_slug}-{cat_part}" (Cyrillic parts URL-encoded).
 * Verified against the migration manifest: no legacy page slug is a dash
 * prefix of another page's slug, so a hub only ever absorbs its own page's
 * sections. The only prefix-extension pairs WITHIN a page are duplicate
 * category headers ("...-мъже" / "...-мъже-2"); a direct visit to such a
 * section URL therefore renders a mini-hub with its continuation table —
 * intended, since "-2" files are the same category's second table.
 *
 * Siblings are matched by slug prefix, NOT by _tsr_event_base/_tsr_season
 * meta: the prefix exactly reconstructs the legacy page (meta could merge two
 * different legacy pages of the same event+season, duplicating content), and
 * it works even before `wp tsr backfill-meta` has run. tsr_hub_sections()
 * itself returns post ID ascending (bulk-import order); the accordion
 * display re-orders that per ADR-004 (longest distance first, men before
 * women) via tsr_sort_results_by_distance_gender().
 *
 * The table itself comes from tsr_render_results() in the trailseries-results
 * plugin — the theme has no ability to alter columns, by design (ADR-002).
 *
 * @package exhibz-child
 */

get_header();

/**
 * Return all section posts of the legacy page this post heads, in original
 * page order (including the post itself), or [] when the post is not a hub.
 *
 * @param WP_Post $post Candidate hub post.
 * @return WP_Post[] Ordered sections, or empty array.
 */
function tsr_hub_sections( WP_Post $post ): array {
	global $wpdb;
	$sibling_ids = array_map(
		'intval',
		$wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = %s AND post_status = 'publish' AND post_name LIKE %s",
				$post->post_type,
				$wpdb->esc_like( $post->post_name . '-' ) . '%'
			)
		)
	);
	if ( array() === $sibling_ids ) {
		return array();
	}

	// The hub post was the page's first imported section; ID order = import
	// order = the legacy page's section order.
	$ids = array_merge( array( $post->ID ), $sibling_ids );
	sort( $ids );

	return array_values( array_filter( array_map( 'get_post', $ids ) ) );
}

/**
 * Category label for one section — bulk-import appends " — {category_raw}"
 * to the legacy page title, so take the part after the LAST em-dash.
 * Falls back to the slug's category part (everything after the hub slug,
 * URL-decoded for Cyrillic) when the title has no suffix.
 *
 * @param WP_Post $post     Section post.
 * @param string  $hub_slug post_name of the hub post heading this page.
 */
function tsr_section_label( WP_Post $post, string $hub_slug ): string {
	$pos = mb_strrpos( $post->post_title, ' — ' );
	if ( false !== $pos ) {
		$label = trim( mb_substr( $post->post_title, $pos + 3 ) );
		if ( '' !== $label ) {
			return $label;
		}
	}
	if ( str_starts_with( $post->post_name, $hub_slug . '-' ) ) {
		$cat_part = urldecode( substr( $post->post_name, strlen( $hub_slug ) + 1 ) );
		// Unnamed tables on very old pages produce "all", "all-2", ... parts.
		if ( preg_match( '/^all(?:-(\d+))?$/', $cat_part, $m ) ) {
			return isset( $m[1] ) ? 'Резултати - част ' . $m[1] : 'Резултати';
		}
		return mb_strtoupper( str_replace( '-', ' ', $cat_part ), 'UTF-8' );
	}
	return 'Резултати';
}

/**
 * Hub page heading: the legacy page title without this post's own
 * " — {category}" suffix (the old page's H1 had no category in it).
 */
function tsr_hub_title( WP_Post $post ): string {
	$pos = mb_strrpos( $post->post_title, ' — ' );
	return false !== $pos ? trim( mb_substr( $post->post_title, 0, $pos ) ) : $post->post_title;
}

/**
 * Heading of one section card: "21 км" + "Мъже" when the category label is
 * just distance (or a number of laps, e.g. "2 Laps Мъже") and gender (and the post knows both), else the label itself.
 *
 * @return array{0:string,1:string} [ title, gender pill ('' = none) ]
 */
function tsr_section_heading( WP_Post $post, string $label ): array {
	$km     = (float) get_post_meta( $post->ID, '_tsr_distance_km', true );
	$gender = function_exists( 'tsr_race_gender' ) ? tsr_race_gender( $post ) : '';
	if ( $km > 0 && in_array( $gender, array( 'M', 'F' ), true ) && preg_match( '/^\s*[\d.,]+\s*(?:KM|КМ|K|К|LAPS?)\.?\s*(?:МЪЖЕ|ЖЕНИ|MEN|WOMEN)?\s*$/iu', $label ) ) {
		return array( tsr_runner_km( $km ), 'M' === $gender ? 'Мъже' : 'Жени' );
	}
	return array( $label, '' );
}

/**
 * One results section: card heading with finishers and winner, then the table.
 */
function tsr_section_print( WP_Post $section, string $label, bool $open ): void {
	[ $title, $pill ] = tsr_section_heading( $section, $label );
	$sum              = function_exists( 'tsr_results_summary' ) ? tsr_results_summary( $section->ID ) : null;
	?>
	<details class="tsr-result-hub__section"<?php echo $open ? ' open' : ''; ?>>
		<summary class="tsr-result-hub__summary">
			<span class="tsr-rh__d"><?php echo esc_html( $title ); ?></span>
			<?php if ( '' !== $pill ) : ?>
				<span class="tsr-rh__g"><?php echo esc_html( $pill ); ?></span>
			<?php endif; ?>
			<?php if ( null !== $sum ) : ?>
				<span class="tsr-rh__m"><?php echo esc_html( tsr_runner_count( $sum['fin'], 'финиширал', 'финиширали' ) . ( $sum['out'] > 0 ? ' · ' . $sum['out'] . ' без финиш' : '' ) ); ?></span>
				<?php if ( '' !== $sum['winner'] ) : ?>
					<span class="tsr-rh__w"><?php echo esc_html( '1. ' . $sum['winner'] . ' · ' . $sum['time'] ); ?></span>
				<?php endif; ?>
			<?php endif; ?>
		</summary>
		<?php
		if ( function_exists( 'tsr_render_results' ) ) {
			echo tsr_render_results( $section->ID ); // phpcs:ignore WordPress.Security.EscapeOutput -- plugin renderer escapes all output.
		}
		?>
	</details>
	<?php
}

while ( have_posts() ) :
	the_post();

	// tsr_hub_sections() returns legacy page order (post ID ascending); the
	// accordion instead follows the site-wide results-listing rule (ADR-004):
	// longest distance first, men before women within a distance. Section 0
	// (below) is whichever category that leaves first, auto-expanded.
	$tsr_sections = tsr_sort_results_by_distance_gender( tsr_hub_sections( get_post() ) );
	$tsr_is_hub   = count( $tsr_sections ) > 1;
	$tsr_list     = $tsr_is_hub ? $tsr_sections : array( get_post() );

	// Hero (owner-approved mockup 2026-11-27): "Race 2026" in Bulgarian
	// order, then date, finishers and distances. Falls back to the legacy
	// page title when the race or year is not known.
	$tsr_year  = (int) get_post_meta( get_the_ID(), '_tsr_season', true );
	$tsr_event = tsr_runner_event_name( tsr_result_event_title( get_post() ) );
	$tsr_h1    = ( $tsr_year > 0 && '' !== $tsr_event ) ? $tsr_event . ' ' . $tsr_year : ( $tsr_is_hub ? tsr_hub_title( get_post() ) : get_the_title() );
	$tsr_ts    = tsr_runner_calendar()[ $tsr_year ][ $tsr_event ] ?? 0;
	$tsr_fin   = 0;
	$tsr_kms   = array();
	foreach ( $tsr_list as $tsr_s ) {
		$tsr_sum  = function_exists( 'tsr_results_summary' ) ? tsr_results_summary( $tsr_s->ID ) : null;
		$tsr_fin += null !== $tsr_sum ? $tsr_sum['fin'] : 0;
		$tsr_km   = (float) get_post_meta( $tsr_s->ID, '_tsr_distance_km', true );
		if ( $tsr_km > 0 ) {
			$tsr_kms[ (string) $tsr_km ] = $tsr_km;
		}
	}
	rsort( $tsr_kms );
	?>
	<div class="tsr-page-hero">
		<div class="tsr-container">
			<p class="tsr-page-hero__kicker">Резултати</p>
			<h1 class="tsr-page-hero__title"><?php echo esc_html( $tsr_h1 ); ?></h1>
			<p class="tsr-rh__meta">
				<?php if ( $tsr_ts > 0 ) : ?>
					<span><b><?php echo esc_html( gmdate( 'j', $tsr_ts ) . ' ' . tsr_bg_month( (int) gmdate( 'n', $tsr_ts ) ) . ' ' . gmdate( 'Y', $tsr_ts ) ); ?></b></span>
				<?php endif; ?>
				<?php if ( $tsr_fin > 0 ) : ?>
					<span><b><?php echo (int) $tsr_fin; ?></b> <?php echo 1 === $tsr_fin ? 'финиширал' : 'финиширали'; ?></span>
				<?php endif; ?>
				<?php if ( array() !== $tsr_kms ) : ?>
					<span><?php echo 1 === count( $tsr_kms ) ? 'дистанция' : 'дистанции'; ?> <b><?php echo esc_html( implode( ', ', array_map( 'tsr_runner_km', $tsr_kms ) ) ); ?></b></span>
				<?php endif; ?>
			</p>
		</div>
	</div>

	<main id="main" class="tsr-page-content">
		<div class="tsr-container">
			<?php if ( function_exists( 'tsr_render_breadcrumbs' ) ) {
					tsr_render_breadcrumbs( get_post() );
				} ?>
			<?php
			// Season / race / distance switchers (owner-approved 2026-11-14).
			$tsr_nav = tsr_results_nav( get_post(), $tsr_is_hub );
			if ( null !== $tsr_nav ) {
				tsr_results_nav_print( $tsr_nav );
			}
			?>
			<article <?php post_class( 'tsr-prose-section' ); ?>>

				<?php if ( trim( (string) get_the_content() ) !== '' ) : ?>
					<div class="entry-content">
						<?php the_content(); ?>
					</div>
				<?php endif; ?>

				<?php // Find a name; open / close every section (js/results-find.js). ?>
				<div class="tsr-rh__tools" data-tsr-results-find hidden>
					<label class="tsr-rh__find" for="tsr-rh-q">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
						<input id="tsr-rh-q" aria-label="Търси в резултатите" type="search" placeholder="Намери себе си: име или отбор" autocomplete="off" enterkeyhint="search">
					</label>
					<?php if ( $tsr_is_hub ) : ?>
						<div class="tsr-rh__btns">
							<button class="tsr-rh__btn" type="button" data-open="1">Отвори всички</button>
							<button class="tsr-rh__btn" type="button" data-open="0">Затвори всички</button>
						</div>
					<?php endif; ?>
					<p class="tsr-rh__status" role="status" aria-live="polite"></p>
				</div>

				<div class="tsr-result-hub">
					<?php
					foreach ( $tsr_list as $tsr_i => $tsr_section ) {
						tsr_section_print( $tsr_section, $tsr_is_hub ? tsr_section_label( $tsr_section, get_post()->post_name ) : tsr_section_label( $tsr_section, '' ), 0 === $tsr_i || ! $tsr_is_hub );
					}
					?>
				</div>

			</article>
		</div>
	</main>
	<?php
endwhile;

get_footer();