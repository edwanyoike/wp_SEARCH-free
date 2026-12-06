<?php
declare(strict_types=1);

/**
 * Shared fixed-window rate limiter.
 *
 * Single implementation used by the search endpoint, the nonce-refresh
 * endpoint, and the expensive-fallback-tier guard in Search_Handler.
 *
 * APCu is used when available (atomic, sub-ms, no DB I/O). Without it, this
 * falls back to an atomic UPSERT against the otsw_rate_limits table rather
 * than a transient: get_transient()+set_transient() is two round trips with
 * no locking between them, so two concurrent workers can both read the same
 * (stale) count and each pass the limit check — confirmed as a real gap, not
 * theoretical, on a host with no APCu and no external object cache: 15
 * genuinely concurrent identical requests all executed independently with no
 * coordination at all. `INSERT ... ON DUPLICATE KEY UPDATE` is a single
 * atomic row-level operation in InnoDB, so this fallback holds the limit
 * exactly, the same guarantee APCu gives, on any host — no extension and no
 * external cache required.
 *
 * @package OzuLabs_Turbo_Search_For_WooCommerce
 */

namespace OTSW\Search;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Rate_Limiter {

	/**
	 * Resolve the administrator-configured search rate-limit bounds.
	 *
	 * Single source of truth for the option names, defaults, and the
	 * max(1, ...) clamp — used by both the REST route
	 * (Search_Handler::check_permissions()) and the MU cache-bypass fast
	 * path, so the two can never drift onto different effective limits for
	 * the same configured setting the way they once did (the MU path used to
	 * hardcode 60/minute regardless of this option).
	 *
	 * @return array{0: int, 1: int} [max_requests, window_seconds].
	 */
	public static function resolved_search_limit(): array {
		return array(
			max( 1, (int) get_option( 'otsw_rate_limit_requests', 60 ) ),
			max( 1, (int) get_option( 'otsw_rate_limit_window', MINUTE_IN_SECONDS ) ),
		);
	}

	/**
	 * Record one hit against $key and report whether it is within the limit.
	 *
	 * Fixed window: bucketed to wall-clock time (floor(time()/window) *
	 * window), not "starts at first request" — this is what makes the DB
	 * fallback's UPSERT atomic and portable: the same key always maps to the
	 * same window boundary regardless of which worker is asking.
	 *
	 * @param string $key            Counter key (caller includes any IP hash); this method
	 *                                folds in the site scope itself — see below.
	 * @param int    $max_requests   Maximum requests allowed per window.
	 * @param int    $window_seconds Window length in seconds.
	 * @return bool True when this request is allowed, false when over the limit.
	 */
	public static function allow( string $key, int $max_requests, int $window_seconds ): bool {
		// Folded in here, not left to each call site to remember: the APCu
		// path below shares one flat key space across every site a PHP-FPM
		// pool serves (see Query_Normalizer::site_scope()'s docblock), so an
		// unscoped IP-hash key would let one site's visitor exhaust a
		// completely different site's rate limit. The DB fallback is
		// already implicitly scoped via $wpdb->prefix, but scoping
		// unconditionally here keeps this a single, consistent key shape
		// regardless of backend rather than two different ones to reason
		// about.
		$key = Query_Normalizer::site_scope() . '_' . $key;

		if ( function_exists( 'apcu_inc' ) ) {
			// apcu_inc() on a missing key does NOT fail: since APCu 5.1.12 it
			// creates the key itself, with the $ttl argument as its lifetime
			// (default 0 = never expires). A "seed on failure" branch would
			// therefore never run, and every counter would live forever — one
			// IP's lifetime total, not a per-window count, blocking that IP
			// for good after $max_requests searches.
			//
			// apcu_add() atomically creates the window's counter with its
			// TTL only if it is absent (a no-op otherwise), so the window
			// starts at the first request and expires $window_seconds later.
			// The TTL is also passed to apcu_inc() so the tiny gap where the
			// key could expire between the two calls still re-creates it
			// with an expiry rather than a permanent one.
			apcu_add( $key, 0, $window_seconds );
			$success = false;
			$count   = apcu_inc( $key, 1, $success, $window_seconds );
			if ( ! $success || false === $count ) {
				// Unexpected (e.g. a non-integer value under this key): reseed
				// rather than block traffic over a cache-state problem.
				apcu_store( $key, 1, $window_seconds );
				$count = 1;
			}
			return $count <= $max_requests;
		}

		return self::allow_via_db( $key, $max_requests, $window_seconds );
	}

	/**
	 * Per-request memo for allow_search(), keyed by limiter key.
	 *
	 * @var array<string, bool>
	 */
	private static array $search_decisions = array();

	/**
	 * Charge the shopper search rate limit for this client, at most once per
	 * PHP request.
	 *
	 * The same request can reach the search limit up to three times: the
	 * MU cache-bypass fast path charges it, then on a cache miss falls
	 * through to the REST route, whose permission_callback runs once for
	 * dispatch and AGAIN in WordPress core's rest_send_allow_header() (it
	 * re-invokes every handler's permission_callback to build the Allow
	 * response header). Confirmed live on the Pro edition, which shares this
	 * code: each uncached search cost 3 units, so the default 60/min limit
	 * blocked a shopper after ~20 searches. The first call records the
	 * decision; any later call in the same request returns it unchanged.
	 *
	 * @param string $client_ip Client IP (after the otsw_get_client_ip filter).
	 * @return bool True when allowed.
	 */
	public static function allow_search( string $client_ip ): bool {
		$key = 'otsw_rl_' . md5( $client_ip );
		if ( ! array_key_exists( $key, self::$search_decisions ) ) {
			[ $max, $window ]               = self::resolved_search_limit();
			self::$search_decisions[ $key ] = self::allow( $key, $max, $window );
		}
		return self::$search_decisions[ $key ];
	}

	/**
	 * Clear the per-request memo. Only for tests, which run many simulated
	 * requests inside one PHP process.
	 *
	 * @internal
	 */
	public static function reset_request_state(): void {
		self::$search_decisions = array();
	}

	/**
	 * Atomic fallback for hosts without APCu.
	 *
	 * @param string $key            Fully prefixed counter key.
	 * @param int    $max_requests   Maximum requests allowed per window.
	 * @param int    $window_seconds Window length in seconds.
	 * @return bool
	 */
	private static function allow_via_db( string $key, int $max_requests, int $window_seconds ): bool {
		global $wpdb;
		$table        = $wpdb->prefix . 'otsw_rate_limits';
		$window_start = (int) floor( time() / $window_seconds ) * $window_seconds;

		$suppress = $wpdb->suppress_errors( true );
		// A fresh window resets the counter to 1; the same window increments
		// it. VALUES() reads the row this statement is about to insert, not
		// the pre-existing one, so the IF() compares "the window this request
		// belongs to" against "the window the stored row belongs to" —
		// exactly the fixed-window semantics above, enforced atomically by
		// MySQL's row lock during the upsert itself.
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'INSERT INTO %i (rl_key, window_start, hits) VALUES (%s, %d, 1)
			 ON DUPLICATE KEY UPDATE
				 hits = IF( window_start = VALUES(window_start), hits + 1, 1 ),
				 window_start = VALUES(window_start)',
			$table,
			$key,
			$window_start
		) );
		$error    = $wpdb->last_error;
		$hits_raw = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'SELECT hits FROM %i WHERE rl_key = %s',
			$table,
			$key
		) );
		$wpdb->suppress_errors( $suppress );

		// Fail open on anything that isn't a real count: a query error (table
		// missing — fresh install mid-upgrade, or "Delete All Data" raced with
		// a request; recreated on the next load either way), or no row at all.
		// The latter should be unreachable after a successful upsert — the row
		// this SELECT reads by primary key is the one the INSERT just wrote —
		// so treating it as "can't confirm a limit was hit" rather than "hit
		// the limit" is the safe direction to be wrong in either way: it never
		// blocks search traffic over an internal read failure.
		if ( '' !== $error || null === $hits_raw ) {
			return true;
		}

		return ( (int) $hits_raw ) <= $max_requests;
	}
}
