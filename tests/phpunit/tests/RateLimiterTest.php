<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use OTSW\Search\Query_Normalizer;
use OTSW\Search\Rate_Limiter;

/**
 * Exercises the DB fallback path (APCu is not loaded in the test CLI,
 * matching hosts without the extension) — the atomic UPSERT against
 * otsw_rate_limits that replaced the old non-atomic transient pair.
 */
final class RateLimiterTest extends TestCase {

	protected function setUp(): void {
		otsw_tests_reset();
	}

	protected function tearDown(): void {
		// test_fails_open_when_the_table_is_missing installs a fake-DB
		// handler and error that otsw_tests_reset() does not clear; without
		// this any later DB-path test silently fails open.
		global $wpdb;
		$wpdb->handler    = null;
		$wpdb->last_error = '';
	}

	/**
	 * Rate_Limiter::allow() folds Query_Normalizer::site_scope() into every
	 * key itself now (so one site's visitor can't exhaust another's limit
	 * when APCu is shared across a PHP-FPM pool) — tests that inspect the
	 * DB fallback's stored row by literal key must account for that prefix.
	 */
	private function scopedKey( string $key ): string {
		return Query_Normalizer::site_scope() . '_' . $key;
	}

	public function test_allows_up_to_max_then_denies(): void {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertTrue( Rate_Limiter::allow( 'k', 5, 60 ), "request $i should be allowed" );
		}
		$this->assertFalse( Rate_Limiter::allow( 'k', 5, 60 ) );
		$this->assertFalse( Rate_Limiter::allow( 'k', 5, 60 ) );
	}

	/**
	 * Regression: raw apcu_inc()/apcu_store() calls (the fast path just
	 * below the DB fallback this file otherwise exercises) share one flat
	 * key space across every site a PHP-FPM pool serves — not just blogs in
	 * one Multisite network, but entirely separate WordPress installations
	 * on the same host, a standard shared-hosting pattern. An unscoped key
	 * built only from an IP hash would let one site's visitor exhaust a
	 * completely different site's rate limit. Verifies two different sites
	 * (different blog IDs, the Multisite case) get independently-tracked
	 * counters for what would otherwise be an identical key.
	 */
	public function test_same_key_on_different_sites_is_tracked_independently(): void {
		$GLOBALS['otsw_test_blog_id'] = 1;
		Rate_Limiter::allow( 'shared-ip-hash', 1, 60 );

		$GLOBALS['otsw_test_blog_id'] = 2;
		$this->assertTrue( Rate_Limiter::allow( 'shared-ip-hash', 1, 60 ), 'a different site must not inherit another site\'s exhausted limit' );
	}

	public function test_keys_are_independent(): void {
		$this->assertTrue( Rate_Limiter::allow( 'a', 1, 60 ) );
		$this->assertFalse( Rate_Limiter::allow( 'a', 1, 60 ) );
		$this->assertTrue( Rate_Limiter::allow( 'b', 1, 60 ) );
	}

	public function test_denied_requests_keep_incrementing_the_counter(): void {
		// Unlike the old transient pair (which stopped writing once denied,
		// specifically to avoid extending that key's TTL), the atomic UPSERT
		// always increments in one statement — a read-then-conditionally-write
		// would reintroduce the exact race this replaced the transients to
		// avoid. This is harmless here: the window is bucketed to wall-clock
		// time (see test_window_start_is_bucketed_to_wall_clock_time), not
		// extended by writes, so a flood of denied requests can never keep a
		// window open longer than it would have run anyway.
		Rate_Limiter::allow( 'k', 1, 60 );
		Rate_Limiter::allow( 'k', 1, 60 ); // denied
		Rate_Limiter::allow( 'k', 1, 60 ); // denied
		$this->assertSame( 3, $GLOBALS['otsw_test_rate_limits'][ $this->scopedKey( 'k' ) ]['hits'] );
	}

	public function test_window_start_is_bucketed_to_wall_clock_time(): void {
		// Fixed-window semantics: the bucket is floor(time()/window)*window,
		// not "starts at the first request" — this is what makes the atomic
		// UPSERT correct: every concurrent caller for the same key computes
		// the identical window boundary independently, with no coordination.
		Rate_Limiter::allow( 'k', 10, 100 );
		$expected = (int) floor( time() / 100 ) * 100;
		$this->assertSame( $expected, $GLOBALS['otsw_test_rate_limits'][ $this->scopedKey( 'k' ) ]['window_start'] );
	}

	public function test_a_new_window_resets_the_counter(): void {
		$GLOBALS['otsw_test_rate_limits'][ $this->scopedKey( 'k' ) ] = array( 'window_start' => 0, 'hits' => 999 );
		Rate_Limiter::allow( 'k', 10, 60 );
		$this->assertSame( 1, $GLOBALS['otsw_test_rate_limits'][ $this->scopedKey( 'k' ) ]['hits'] );
	}

	// ── resolved_search_limit() ───────────────────────────────────────────────
	//
	// Single source of truth for both Search_Handler::check_permissions()
	// (the REST route) and the MU cache-bypass fast path — a regression here
	// would silently drift the two paths onto different effective limits
	// again, the exact bug this method was added to close.

	public function test_resolved_search_limit_defaults_to_sixty_per_sixty_seconds(): void {
		$this->assertSame( array( 60, 60 ), Rate_Limiter::resolved_search_limit() );
	}

	public function test_resolved_search_limit_reads_configured_options(): void {
		update_option( 'otsw_rate_limit_requests', 5 );
		update_option( 'otsw_rate_limit_window', 3600 );

		$this->assertSame( array( 5, 3600 ), Rate_Limiter::resolved_search_limit() );
	}

	public function test_resolved_search_limit_clamps_to_a_minimum_of_one(): void {
		// A blank/zero submission must never silently disable rate limiting
		// (max_requests=0 would make Rate_Limiter::allow() always deny, and a
		// window of 0 would divide by zero in the window-bucket calculation).
		update_option( 'otsw_rate_limit_requests', 0 );
		update_option( 'otsw_rate_limit_window', -5 );

		$this->assertSame( array( 1, 1 ), Rate_Limiter::resolved_search_limit() );
	}

	public function test_fails_open_when_the_table_is_missing(): void {
		// A missing otsw_rate_limits table (fresh install mid-upgrade, or
		// "Delete All Data" racing a request) must never block search traffic —
		// it's a temporary gap, not a reason to 403 every visitor.
		global $wpdb;
		$wpdb->handler = static function ( string $sql, string $type ) use ( $wpdb ) {
			if ( 'query' === $type && str_contains( $sql, 'otsw_rate_limits' ) ) {
				$wpdb->last_error = "Table 'wp_otsw_rate_limits' doesn't exist";
				return false;
			}
			return null;
		};

		$this->assertTrue( Rate_Limiter::allow( 'k', 1, 60 ) );
		$this->assertTrue( Rate_Limiter::allow( 'k', 1, 60 ), 'still allowed — the missing table never lets a real count accumulate' );
	}

	// ── APCu path ────────────────────────────────────────────────────────────
	// Simulated via the namespaced shadows in tests/phpunit/overrides.php,
	// which mirror real APCu: apcu_inc() on a missing key CREATES it with TTL
	// 0 (never expires). The limiter used to rely on apcu_inc() failing for
	// a missing key to set the window TTL, so on any host with APCu every
	// counter lived forever and an IP was blocked for good after
	// max_requests total searches.

	private function withApcu(): void {
		$GLOBALS['otsw_test_apcu']     = array();
		$GLOBALS['otsw_test_apcu_now'] = 1000;
	}

	public function test_apcu_path_allows_up_to_max_then_denies(): void {
		$this->withApcu();
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertTrue( Rate_Limiter::allow( 'k', 3, 60 ), "request $i should be allowed" );
		}
		$this->assertFalse( Rate_Limiter::allow( 'k', 3, 60 ) );
	}

	public function test_apcu_counter_is_created_with_the_window_ttl(): void {
		$this->withApcu();
		Rate_Limiter::allow( 'k', 5, 60 );

		$this->assertSame( 1060, $GLOBALS['otsw_test_apcu_expires'][ $this->scopedKey( 'k' ) ] ?? null, 'counter must expire at the end of its window, never 0' );
	}

	public function test_apcu_denied_ip_is_allowed_again_after_the_window(): void {
		$this->withApcu();
		$this->assertTrue( Rate_Limiter::allow( 'k', 2, 60 ) );
		$this->assertTrue( Rate_Limiter::allow( 'k', 2, 60 ) );
		$this->assertFalse( Rate_Limiter::allow( 'k', 2, 60 ) );

		$GLOBALS['otsw_test_apcu_now'] = 1061; // window over
		$this->assertTrue( Rate_Limiter::allow( 'k', 2, 60 ), 'a new window must start fresh' );
		$this->assertSame( 1, $GLOBALS['otsw_test_apcu'][ $this->scopedKey( 'k' ) ] );
	}

	public function test_apcu_hits_within_a_window_do_not_extend_it(): void {
		$this->withApcu();
		Rate_Limiter::allow( 'k', 100, 60 );
		$GLOBALS['otsw_test_apcu_now'] = 1050;
		Rate_Limiter::allow( 'k', 100, 60 );

		$this->assertSame( 1060, $GLOBALS['otsw_test_apcu_expires'][ $this->scopedKey( 'k' ) ] );
	}

	public function test_apcu_non_integer_value_reseeds_instead_of_blocking(): void {
		$this->withApcu();
		$GLOBALS['otsw_test_apcu'][ $this->scopedKey( 'k' ) ] = 'garbage';

		$this->assertTrue( Rate_Limiter::allow( 'k', 1, 60 ) );
		$this->assertSame( 1, $GLOBALS['otsw_test_apcu'][ $this->scopedKey( 'k' ) ] );
	}

	public function test_apcu_keys_are_scoped_per_site(): void {
		// Two installs on one PHP-FPM pool share APCu; one site's visitor
		// must not exhaust another site's limit.
		$this->withApcu();
		$this->assertTrue( Rate_Limiter::allow( 'k', 1, 60 ) );
		$this->assertFalse( Rate_Limiter::allow( 'k', 1, 60 ) );

		$GLOBALS['otsw_test_home_url'] = 'https://other-store.test';
		$this->assertTrue( Rate_Limiter::allow( 'k', 1, 60 ) );
	}

	public function test_apcu_path_does_not_write_the_db_table(): void {
		$this->withApcu();
		Rate_Limiter::allow( 'k', 5, 60 );

		$this->assertArrayNotHasKey( $this->scopedKey( 'k' ), $GLOBALS['otsw_test_rate_limits'] ?? array() );
	}

	// ── allow_search(): once per request ─────────────────────────────────────

	public function test_allow_search_charges_once_per_request(): void {
		Rate_Limiter::allow_search( '198.51.100.1' );
		Rate_Limiter::allow_search( '198.51.100.1' );

		$this->assertSame( 1, $GLOBALS['otsw_test_rate_limits'][ $this->scopedKey( 'otsw_rl_' . md5( '198.51.100.1' ) ) ]['hits'] );
	}

	public function test_allow_search_memoizes_a_denial_too(): void {
		update_option( 'otsw_rate_limit_requests', 1 );
		$this->assertTrue( Rate_Limiter::allow_search( '198.51.100.5' ) );
		Rate_Limiter::reset_request_state();
		$this->assertFalse( Rate_Limiter::allow_search( '198.51.100.5' ) );
		$this->assertFalse( Rate_Limiter::allow_search( '198.51.100.5' ), 'a denied request must not get a second chance later in the same request' );
	}

	public function test_allow_search_uses_the_configured_limit(): void {
		update_option( 'otsw_rate_limit_requests', 2 );
		for ( $i = 0; $i < 2; $i++ ) {
			Rate_Limiter::reset_request_state();
			$this->assertTrue( Rate_Limiter::allow_search( '198.51.100.2' ) );
		}
		Rate_Limiter::reset_request_state();
		$this->assertFalse( Rate_Limiter::allow_search( '198.51.100.2' ) );
	}

	public function test_allow_search_memo_is_per_ip(): void {
		update_option( 'otsw_rate_limit_requests', 1 );
		$this->assertTrue( Rate_Limiter::allow_search( '198.51.100.3' ) );
		$this->assertTrue( Rate_Limiter::allow_search( '198.51.100.4' ) );
	}
}
