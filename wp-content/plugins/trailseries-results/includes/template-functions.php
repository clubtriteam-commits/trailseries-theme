<?php
declare( strict_types=1 );
/**
 * Public template API. This is the entire surface the theme is allowed to use:
 * it accepts a post ID and returns the canonical table — no column options.
 *
 * @package trailseries-results
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the canonical results table for a ts_result post.
 *
 * @param int $post_id A ts_result post ID.
 * @return string Table HTML, or '' when the post has no results data.
 */
function tsr_render_results( int $post_id ): string {
	try {
		$set = TSR_Repository::load( $post_id );
	} catch ( Exception $e ) {
		// Out-of-schema data must never render half-broken. Surface loudly
		// to admins, render nothing to visitors.
		if ( current_user_can( 'manage_options' ) ) {
			return '<p class="tsr-error">' . esc_html(
				sprintf(
					/* translators: 1: post ID, 2: error message */
					__( 'Results data for post %1$d failed validation: %2$s', 'trailseries-results' ),
					$post_id,
					$e->getMessage()
				)
			) . '</p>';
		}
		return '';
	}

	if ( null === $set ) {
		return '';
	}

	$km = (float) get_post_meta( $post_id, '_tsr_distance_km', true );
	return TSR_Renderer::table( $set, $km > 0 ? $km : null );
}

/**
 * Finishers, non-finishers and winner of a ts_result post, for headings
 * (the theme's section cards). Null when the post has no valid results.
 *
 * @return array{fin:int, out:int, winner:string, time:string}|null
 */
function tsr_results_summary( int $post_id ): ?array {
	try {
		$set = TSR_Repository::load( $post_id );
	} catch ( Exception $e ) {
		return null;
	}
	if ( null === $set ) {
		return null;
	}
	$out  = array( 'fin' => 0, 'out' => 0, 'winner' => '', 'time' => '' );
	$best = null; // [ place, seconds ]: same winner rule as the table's gap column
	foreach ( $set->rows() as $row ) {
		$s = TSR_Renderer::seconds( $row );
		if ( TSR_Status::Finished === $row->status || TSR_Status::FinishedNoTime === $row->status ) {
			++$out['fin'];
		} else {
			++$out['out'];
		}
		if ( null !== $s && ( null === $best || array( $row->place ?? PHP_INT_MAX, $s ) < $best ) ) {
			$best          = array( $row->place ?? PHP_INT_MAX, $s );
			$out['winner'] = trim( $row->first_name . ' ' . $row->last_name );
			$out['time']   = $row->finish_time;
		}
	}
	return $out;
}

add_shortcode(
	'trailseries_results',
	static function ( $atts ): string {
		$atts = shortcode_atts( array( 'id' => get_the_ID() ), $atts, 'trailseries_results' );
		$id   = (int) $atts['id'];
		return $id > 0 ? tsr_render_results( $id ) : '';
	}
);
