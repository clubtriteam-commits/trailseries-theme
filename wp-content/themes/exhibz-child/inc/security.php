<?php
/**
 * Small security hardening (security check 2026-11-28, owner-approved).
 *
 * - The login name of the administrator is not published: author archives
 *   (/?author=1, /author/<name>/) answer 404, anonymous visitors get no REST
 *   users endpoints, oEmbed leaves the author out.
 * - Login: five failed attempts from one address lock that address for
 *   fifteen minutes; "wrong user" and "wrong password" give the same message.
 *
 * @package exhibz-child
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// ── Do not publish user names ───────────────────────────────────────────────

add_filter( 'rest_endpoints', static function ( array $endpoints ): array {
	if ( ! is_user_logged_in() ) {
		foreach ( array_keys( $endpoints ) as $route ) {
			if ( preg_match( '#^/wp/v2/users(/|$)#', (string) $route ) ) {
				unset( $endpoints[ $route ] );
			}
		}
	}
	return $endpoints;
} );

// Before redirect_canonical() (priority 10) turns /?author=1 into /author/<login>/.
add_action( 'template_redirect', static function (): void {
	if ( is_author() || '' !== (string) get_query_var( 'author_name' ) || (int) get_query_var( 'author' ) > 0 ) {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}
}, 1 );

add_filter( 'oembed_response_data', static function ( array $data ): array {
	unset( $data['author_name'], $data['author_url'] );
	return $data;
} );

add_filter( 'wp_sitemaps_add_provider', static fn( $provider, string $name ) => 'users' === $name ? false : $provider, 10, 2 );

// ── Login: limit failed attempts, one message for every failure ─────────────

/** Transient key of the visitor's address. */
function tsr_login_lock_key(): string {
	return 'tsr_lf_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- hashed.
}

const TSR_LOGIN_MAX_FAILS = 5;

// Last word on the result (after core's own checks at priority 20 and the cookie check at 30).
add_filter( 'authenticate', static function ( $user, $username = '', $password = '' ) {
	if ( '' === (string) $username && '' === (string) $password ) {
		return $user; // the login form is only being shown
	}
	if ( (int) get_transient( tsr_login_lock_key() ) >= TSR_LOGIN_MAX_FAILS ) {
		return new WP_Error( 'tsr_locked', 'Твърде много неуспешни опита за вход. Опитай отново след 15 минути.' );
	}
	return $user;
}, 99, 3 );

add_filter( 'authenticate', static function ( $user ) {
	if ( is_wp_error( $user ) && in_array( $user->get_error_code(), array( 'invalid_username', 'incorrect_password', 'invalid_email' ), true ) ) {
		return new WP_Error( 'tsr_bad_login', 'Грешно потребителско име или парола.' );
	}
	return $user;
}, 100 );

add_action( 'wp_login_failed', static function (): void {
	$n = (int) get_transient( tsr_login_lock_key() );
	if ( $n < TSR_LOGIN_MAX_FAILS ) { // while locked the clock is not extended
		set_transient( tsr_login_lock_key(), $n + 1, 15 * MINUTE_IN_SECONDS );
	}
} );

add_action( 'wp_login', static function (): void {
	delete_transient( tsr_login_lock_key() );
} );
