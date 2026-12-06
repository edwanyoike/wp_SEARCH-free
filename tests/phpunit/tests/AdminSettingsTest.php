<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use OTSW\Search\Activator;
use OTSW\Search\Admin_Settings;

final class AdminSettingsTest extends TestCase {

	private Fake_WPDB $wpdb;

	protected function setUp(): void {
		otsw_tests_reset();
		$this->wpdb      = new Fake_WPDB();
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	/** Invoke an AJAX handler and return its captured JSON response. */
	private function ajax( callable $handler ): OTSW_Test_JSON_Response {
		try {
			$handler();
		} catch ( OTSW_Test_JSON_Response $r ) {
			return $r;
		}
		$this->fail( 'handler did not send a JSON response' );
	}

	// ── Capability / nonce gates ─────────────────────────────────────────────

	public function test_all_handlers_reject_non_admins(): void {
		$GLOBALS['otsw_test_can'] = false;
		foreach ( array( 'ajax_dismiss_notice', 'ajax_rebuild_index', 'ajax_get_index_status', 'ajax_delete_all_data' ) as $handler ) {
			$r = $this->ajax( array( Admin_Settings::class, $handler ) );
			$this->assertFalse( $r->success, "$handler must be admin-only" );
			$this->assertSame( 403, $r->status, "$handler must return 403" );
		}
	}

	public function test_all_handlers_require_a_valid_nonce(): void {
		$GLOBALS['otsw_test_referer_ok'] = false;
		foreach ( array( 'ajax_dismiss_notice', 'ajax_rebuild_index', 'ajax_get_index_status', 'ajax_delete_all_data' ) as $handler ) {
			$r = $this->ajax( array( Admin_Settings::class, $handler ) );
			$this->assertFalse( $r->success, "$handler must verify the nonce" );
		}
	}

	// ── Notice dismissal ─────────────────────────────────────────────────────

	public function test_dismissal_is_stored_per_user_for_allowed_notices_only(): void {
		$_POST['notice_id'] = 'otsw_notice_no_cache';
		$r = $this->ajax( array( Admin_Settings::class, 'ajax_dismiss_notice' ) );
		$this->assertTrue( $r->success );
		$this->assertSame( '1', get_user_meta( 1, 'otsw_notice_no_cache_dismissed', true ) );

		$_POST['notice_id'] = 'arbitrary_meta_key';
		$r = $this->ajax( array( Admin_Settings::class, 'ajax_dismiss_notice' ) );
		$this->assertFalse( $r->success, 'unknown notice ids must be rejected (user_meta injection guard)' );
		unset( $_POST['notice_id'] );
	}

	// ── Rebuild trigger ──────────────────────────────────────────────────────

	public function test_rebuild_sets_state_and_enqueues_the_first_batch(): void {
		$r = $this->ajax( array( Admin_Settings::class, 'ajax_rebuild_index' ) );

		$this->assertTrue( $r->success );
		$this->assertSame( 1, get_option( 'otsw_is_indexing' ) );
		$this->assertSame( 0, get_option( 'otsw_reindex_processed' ) );
		$this->assertGreaterThan( 0, get_option( 'otsw_rebuild_epoch' ) );

		$batches = array_values( array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] ) );
		$this->assertCount( 1, $batches );
		$this->assertSame( 0, $batches[0]['args']['last_id'] );
		$this->assertSame( get_option( 'otsw_rebuild_epoch' ), $batches[0]['args']['epoch'] );

		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'CREATE TABLE IF NOT EXISTS', $sql );
		$this->assertStringContainsString( 'TRUNCATE TABLE', $sql );
	}

	// ── Delete all data ──────────────────────────────────────────────────────

	public function test_delete_all_data_drops_tables_and_deletes_only_listed_options(): void {
		update_option( 'otsw_cache_version', 9 );
		update_option( 'otsw_result_count', 6 );
		// A foreign otsw_-prefixed option (e.g. WooCommerce Subscriptions) must survive.
		update_option( 'otsw_report_cache_foreign', 'precious' );

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_delete_all_data' ) );

		$this->assertTrue( $r->success );
		$this->assertFalse( get_option( 'otsw_cache_version' ) );
		$this->assertFalse( get_option( 'otsw_result_count' ) );
		$this->assertSame( 'precious', get_option( 'otsw_report_cache_foreign' ), 'foreign otsw_ options must never be deleted' );

		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_otsw_search_index`', $sql );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_otsw_search_index_stage`', $sql );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_otsw_rate_limits`', $sql );

		$unscheduled = array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'unschedule_all' === $c['fn'] );
		$this->assertNotEmpty( $unscheduled );
	}

	public function test_delete_all_data_never_flushes_the_global_object_cache(): void {
		// Regression: this handler used to call wp_cache_flush(), which clears
		// every active plugin's cached objects (WooCommerce included), not
		// just this plugin's own data — a real cache-stampede risk on a large
		// store. The options this handler deletes already invalidate their
		// own cache entries via delete_option().
		$this->ajax( array( Admin_Settings::class, 'ajax_delete_all_data' ) );

		$this->assertSame( 0, $GLOBALS['otsw_test_cache_flush_calls'] ?? 0 );
	}

	// ── Status endpoint ──────────────────────────────────────────────────────

	public function test_status_reports_idle_state(): void {
		$GLOBALS['otsw_test_publish_count'] = 42;
		update_option( 'otsw_reindex_processed', 42 );

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertTrue( $r->success );
		$this->assertFalse( $r->payload['is_indexing'] );
		$this->assertSame( 42, $r->payload['processed'] );
		$this->assertSame( 42, $r->payload['total'] );
	}

	/**
	 * The "Last successful index: X ago" line is only ever server-rendered
	 * on full page load — this poll response is what the JS uses to move it
	 * forward once a rebuild finishes without needing a reload. Must match
	 * tab-settings.php's own human_time_diff() call/wording exactly, or the
	 * two would visibly disagree.
	 */
	public function test_status_includes_a_last_indexed_label_matching_the_page_render(): void {
		update_option( 'otsw_last_indexed', time() - 45 );

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame(
			sprintf( 'Last successful index: %s ago', human_time_diff( time() - 45 ) ),
			$r->payload['last_indexed_label']
		);
	}

	public function test_status_reports_never_indexed_when_no_successful_index_yet(): void {
		delete_option( 'otsw_last_indexed' );

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( 'Last successful index: never', $r->payload['last_indexed_label'] );
	}

	public function test_status_caps_processed_at_total(): void {
		$GLOBALS['otsw_test_publish_count'] = 10;
		update_option( 'otsw_reindex_processed', 25 ); // retried batches double-count

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( 10, $r->payload['processed'] );
	}

	// ── drive_one_rebuild_batch() ────────────────────────────────────────────
	//
	// Newly added: previously this status endpoint only observed the rebuild's
	// state, never advanced it — relying entirely on WP-Cron or Action
	// Scheduler's own background dispatch. Confirmed live in the Pro edition
	// that the analogous unbounded \ActionScheduler_QueueRunner::run() call
	// (which claims up to 25 actions and keeps looping for up to 30 seconds)
	// can drain an ENTIRE 2000-product rebuild's queue in one call, so a
	// progress bar driven that way sits at 0% and then jumps straight to
	// 100%. Every test below proves the bounded replacement claims exactly
	// one action, scoped to this plugin's own hook, and never falls back to
	// that unbounded loop.

	public function test_status_poll_processes_exactly_one_due_batch(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 1234 );
		update_option( 'otsw_rebuild_phase', 'batching' );
		// Keep a batch "pending" so the stuck-rebuild self-heal does not also
		// fire and confound the assertions.
		$this->wpdb->handler = static fn( string $sql, string $type ) => 'var' === $type ? 1 : null;
		$GLOBALS['otsw_test_as_due_actions'] = array( 501, 502, 503 );

		$this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertCount( 1, $GLOBALS['otsw_test_as_processed_actions'], 'exactly one due action should be processed per poll' );
		$this->assertSame( 501, $GLOBALS['otsw_test_as_processed_actions'][0]['id'] );
		$this->assertSame( array( 501 ), $GLOBALS['otsw_test_release_claim_calls'][0] ?? null, 'the claim must be released after processing' );
	}

	public function test_status_poll_claims_are_scoped_to_the_rebuild_hook(): void {
		// Never touches another plugin's unrelated pending Action Scheduler jobs.
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 1234 );
		update_option( 'otsw_rebuild_phase', 'batching' );
		$this->wpdb->handler = static fn( string $sql, string $type ) => 'var' === $type ? 1 : null;

		$this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertCount( 1, $GLOBALS['otsw_test_stake_claim_calls'] );
		$call = $GLOBALS['otsw_test_stake_claim_calls'][0];
		$this->assertSame( 1, $call['max_actions'], 'must claim at most one action per poll' );
		$this->assertSame( array( 'otsw_rebuild_index_batch' ), $call['hooks'] );
	}

	public function test_status_poll_never_uses_the_unbounded_queue_runner_loop(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 1234 );
		update_option( 'otsw_rebuild_phase', 'batching' );
		$this->wpdb->handler = static fn( string $sql, string $type ) => 'var' === $type ? 1 : null;
		$GLOBALS['otsw_test_as_due_actions'] = array( 501 );

		$this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( array(), $GLOBALS['otsw_test_queuerunner_run_calls'], 'the unbounded run() must never be called' );
	}

	public function test_status_poll_releases_the_claim_even_when_nothing_is_due(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 1234 );
		update_option( 'otsw_rebuild_phase', 'batching' );
		$this->wpdb->handler = static fn( string $sql, string $type ) => 'var' === $type ? 1 : null;
		$GLOBALS['otsw_test_as_due_actions'] = array(); // nothing due yet

		$this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( array(), $GLOBALS['otsw_test_as_processed_actions'] );
		$this->assertSame( array( array() ), $GLOBALS['otsw_test_release_claim_calls'], 'an empty claim must still be released, never left staked' );
	}

	public function test_status_poll_releases_the_claim_when_processing_throws(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 1234 );
		update_option( 'otsw_rebuild_phase', 'batching' );
		$this->wpdb->handler = static fn( string $sql, string $type ) => 'var' === $type ? 1 : null;
		$GLOBALS['otsw_test_as_due_actions']          = array( 501 );
		$GLOBALS['otsw_test_as_process_action_throws'] = true;

		$this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( array( array( 501 ) ), $GLOBALS['otsw_test_release_claim_calls'], 'a processing failure must not leave the action claimed' );
	}

	public function test_status_poll_does_not_drive_the_batch_when_not_indexing(): void {
		update_option( 'otsw_is_indexing', 0 );

		$this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( array(), $GLOBALS['otsw_test_stake_claim_calls'], 'idle status polls must never touch Action Scheduler at all' );
	}

	public function test_status_clears_stuck_flag_when_no_batch_is_pending(): void {
		update_option( 'otsw_is_indexing', 1 );
		// Handler: no in-progress row, no pending/in-progress rows at all.
		$this->wpdb->handler = static fn( string $sql, string $type ) => null;

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertFalse( $r->payload['is_indexing'] );
		$this->assertSame( 0, get_option( 'otsw_is_indexing' ) );
	}

	public function test_status_recovers_a_dead_batch_via_the_as_store_api(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 555 );
		$this->wpdb->handler = static function ( string $sql, string $type ) {
			if ( 'row' === $type && str_contains( $sql, "status = 'in-progress'" ) ) {
				return (object) array(
					'action_id' => 77,
					'args'      => json_encode( array( 'last_id' => 300, 'epoch' => 555 ) ),
					'age_s'     => 400, // > 300s: FPM killed it
				);
			}
			if ( 'var' === $type && str_contains( $sql, "IN ('pending','in-progress')" ) ) {
				return 1; // re-enqueued batch counts as active
			}
			return null;
		};

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertSame( array( 77 ), $GLOBALS['otsw_test_marked_failed'], 'must fail the action via the AS store API' );
		$this->assertTrue( $r->payload['recovering'] );
		$this->assertSame( 300, $r->payload['cursor'] );
		$requeued = array_values( array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] ) );
		$this->assertCount( 1, $requeued );
		$this->assertSame( 300, $requeued[0]['args']['last_id'] );
	}

	public function test_status_does_not_requeue_when_mark_failure_is_refused(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 555 );
		$GLOBALS['otsw_test_mark_failure_throws'] = true;
		$this->wpdb->handler = static function ( string $sql, string $type ) {
			if ( 'row' === $type && str_contains( $sql, "status = 'in-progress'" ) ) {
				return (object) array( 'action_id' => 77, 'args' => json_encode( array( 'last_id' => 300, 'epoch' => 555 ) ), 'age_s' => 400 );
			}
			if ( 'var' === $type ) {
				return 1;
			}
			return null;
		};

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$requeued = array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'enqueue_async' === $c['fn'] );
		$this->assertCount( 0, $requeued, 'a still-claimed action must not be raced by a duplicate chain' );
		$this->assertFalse( $r->payload['recovering'] );
	}

	// ── Self-healing: rebuild whose first batch never got dispatched ─────────
	//
	// Reproduces the exact failure found on narukistore.com: schedule_full_rebuild()
	// sets the epoch/is_indexing/cursor options and logs, but the
	// as_enqueue_async_action() call itself never lands (e.g. the request ran
	// out of memory right after). No batch action — pending, in-progress, or
	// complete — ever exists for that epoch.

	private function scriptNoActionsExistForAnyEpoch(): void {
		$this->wpdb->handler = static function ( string $sql, string $type ) {
			if ( 'row' === $type && str_contains( $sql, "status = 'in-progress'" ) ) {
				return null; // nothing ever ran, so nothing is stuck "in-progress" either
			}
			if ( 'var' === $type && str_contains( $sql, "IN ('pending','in-progress')" ) ) {
				return null; // zero active actions for the hook, any epoch
			}
			return null;
		};
	}

	public function test_status_resumes_from_the_cursor_when_no_batch_was_ever_dispatched(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 999 );
		update_option( 'otsw_rebuild_cursor', 450 );
		$this->scriptNoActionsExistForAnyEpoch();

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertTrue( $r->payload['is_indexing'], 'still indexing — a resume was dispatched, not a surrender' );
		$this->assertTrue( $r->payload['recovering'] );
		$this->assertSame( 450, $r->payload['cursor'] );
		$requeued = array_values( array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] ) );
		$this->assertCount( 1, $requeued );
		$this->assertSame( 450, $requeued[0]['args']['last_id'] );
		$this->assertSame( 999, $requeued[0]['args']['epoch'] );
	}

	public function test_status_retries_up_to_three_times_before_giving_up(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_rebuild_epoch', 999 );
		$this->scriptNoActionsExistForAnyEpoch();

		// Three polls resume automatically...
		for ( $i = 0; $i < 3; $i++ ) {
			$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );
			$this->assertTrue( $r->payload['recovering'], "attempt $i should still be recovering" );
		}

		// ...the fourth gives up and surfaces a real error instead of retrying forever.
		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertFalse( $r->payload['is_indexing'] );
		$this->assertFalse( $r->payload['recovering'] );
		$this->assertSame( 0, get_option( 'otsw_is_indexing' ) );
		$this->assertSame( 'stuck_no_batch_dispatched', get_option( 'otsw_last_rebuild_error' ) );
		$this->assertSame( 'stuck_no_batch_dispatched', $r->payload['last_error'] );
	}

	public function test_no_last_error_reported_while_still_indexing(): void {
		update_option( 'otsw_is_indexing', 1 );
		update_option( 'otsw_last_rebuild_error', 'stuck_no_batch_dispatched' ); // stale, from an earlier failure
		update_option( 'otsw_rebuild_epoch', 999 );
		$this->wpdb->handler = static fn( string $sql, string $type ) =>
			( 'var' === $type && str_contains( $sql, "IN ('pending','in-progress')" ) ) ? 1 : null; // an action is active

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_get_index_status' ) );

		$this->assertTrue( $r->payload['is_indexing'] );
		$this->assertSame( '', $r->payload['last_error'], 'an in-progress rebuild must not show a stale error from before' );
	}

	/**
	 * Regression (#3): the AJAX trigger duplicated the rebuild start inline
	 * without the start/swap lock. It must go through the same locked path
	 * as Indexer::start_rebuild(): lock → truncate staging → new epoch →
	 * unlock.
	 */
	public function test_rebuild_trigger_truncates_staging_and_moves_the_epoch_under_the_rebuild_lock(): void {
		$epoch_at_release = null;
		$this->wpdb->handler = static function ( string $sql, string $type ) use ( &$epoch_at_release ) {
			if ( str_contains( $sql, 'GET_LOCK' ) ) {
				return '1';
			}
			if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
				$epoch_at_release = get_option( 'otsw_rebuild_epoch' );
				return '1';
			}
			return Fake_WPDB::defaultRun( $sql, $type );
		};

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_rebuild_index' ) );

		$this->assertTrue( $r->success );
		$q        = $this->wpdb->queries;
		$lock     = array_key_first( array_filter( $q, static fn( $s ) => str_contains( $s, 'GET_LOCK' ) ) );
		$truncate = array_key_first( array_filter( $q, static fn( $s ) => str_contains( $s, 'TRUNCATE' ) ) );
		$release  = array_key_first( array_filter( $q, static fn( $s ) => str_contains( $s, 'RELEASE_LOCK' ) ) );
		$this->assertNotNull( $lock, 'the rebuild start must take the rebuild lock' );
		$this->assertTrue( $lock < $truncate && $truncate < $release, 'staging must be truncated while the lock is held' );
		$this->assertNotEmpty( $epoch_at_release, 'the new epoch must be recorded before the lock is released' );
	}

	public function test_rebuild_trigger_reports_failure_when_staging_setup_fails(): void {
		$this->wpdb->handler = static fn( string $sql, string $type ) =>
			str_contains( $sql, 'TRUNCATE' ) ? false : Fake_WPDB::defaultRun( $sql, $type );

		$r = $this->ajax( array( Admin_Settings::class, 'ajax_rebuild_index' ) );

		$this->assertFalse( $r->success, 'a rebuild that never started must not be reported as started' );
		$this->assertSame( 'rebuild_setup_failed', get_option( 'otsw_last_rebuild_error' ) );
	}

	public function test_rebuild_trigger_clears_a_stale_error(): void {
		update_option( 'otsw_last_rebuild_error', 'stuck_no_batch_dispatched' );

		$this->ajax( array( Admin_Settings::class, 'ajax_rebuild_index' ) );

		$this->assertFalse( get_option( 'otsw_last_rebuild_error' ) );
	}

	// ── Settings registration ────────────────────────────────────────────────

	public function test_min_chars_sanitizer_clamps_to_valid_range(): void {
		Admin_Settings::register_settings();
		$sanitize = $GLOBALS['otsw_test_registered_settings']['otsw_min_chars']['sanitize_callback'];

		$this->assertSame( 1, $sanitize( 0 ) );
		$this->assertSame( 3, $sanitize( -3 ) ); // absint() takes the absolute value
		$this->assertSame( 10, $sanitize( 50 ) );
		$this->assertSame( 3, $sanitize( 3 ) );
	}

	/**
	 * Regression: a blank/missing form submission (e.g. options.php processing
	 * every registered setting in a group, including ones absent from $_POST)
	 * used to save this as plain absint('') === 0, putting a literal LIMIT 0
	 * on every search query and disabling search entirely with no visible
	 * error. Confirmed in production on the Pro edition's same code path.
	 */
	public function test_result_count_sanitizer_never_allows_zero(): void {
		Admin_Settings::register_settings();
		$sanitize = $GLOBALS['otsw_test_registered_settings']['otsw_result_count']['sanitize_callback'];

		$this->assertSame( 1, $sanitize( 0 ) );
		$this->assertSame( 1, $sanitize( '' ) );
		$this->assertSame( 1, $sanitize( null ) );
		$this->assertSame( 20, $sanitize( 999 ) );
		$this->assertSame( 6, $sanitize( 6 ) );
	}

	public function test_rate_limit_sanitizers_clamp_to_valid_ranges(): void {
		Admin_Settings::register_settings();

		$requests = $GLOBALS['otsw_test_registered_settings']['otsw_rate_limit_requests']['sanitize_callback'];
		$this->assertSame( 5, $requests( 0 ), 'a blank/zero submission must not silently disable search behind a near-zero limit' );
		$this->assertSame( 1000, $requests( 999999 ) );
		$this->assertSame( 100, $requests( 100 ) );

		$window = $GLOBALS['otsw_test_registered_settings']['otsw_rate_limit_window']['sanitize_callback'];
		$this->assertSame( 10, $window( 0 ) );
		$this->assertSame( 3600, $window( 999999 ) );
		$this->assertSame( 60, $window( 60 ) );

		$fallback_requests = $GLOBALS['otsw_test_registered_settings']['otsw_fallback_rate_limit_requests']['sanitize_callback'];
		$this->assertSame( 1, $fallback_requests( 0 ) );
		$this->assertSame( 1000, $fallback_requests( 999999 ) );
		$this->assertSame( 10, $fallback_requests( 10 ) );

		$fallback_window = $GLOBALS['otsw_test_registered_settings']['otsw_fallback_rate_limit_window']['sanitize_callback'];
		$this->assertSame( 10, $fallback_window( 0 ) );
		$this->assertSame( 3600, $fallback_window( 999999 ) );
	}

	public function test_every_registered_setting_is_in_the_cleanup_list(): void {
		Admin_Settings::register_settings();
		$missing = array_diff( array_keys( $GLOBALS['otsw_test_registered_settings'] ), Activator::PLUGIN_OPTIONS );
		$this->assertSame( array(), array_values( $missing ) );
	}

	// ── Page rendering (views) ───────────────────────────────────────────────

	public function test_settings_tab_renders_status_and_form(): void {
		update_option( 'otsw_last_indexed', time() - 300 );
		$_GET['tab'] = 'settings';

		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'id="otsw-rebuild-btn"', $html );
		$this->assertStringContainsString( 'id="otsw-status-wrapper"', $html );
		$this->assertStringContainsString( 'Status: Idle / Complete', $html );
		$this->assertStringContainsString( '5 mins ago', $html );
		$this->assertStringNotContainsString( 'name="otsw_synonyms"', $html );
		$this->assertStringContainsString( 'settings_fields:otsw_settings_group', $html );
	}

	/**
	 * The version renders once, in the shared page shell (settings-page.php)
	 * that every tab includes — not per-tab — so this single assertion
	 * covers every tab, not just whichever one happens to be active.
	 */
	public function test_settings_page_shows_the_plugin_version(): void {
		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Version ' . OTSW_VERSION, $html );
	}

	public function test_settings_tab_shows_a_single_compact_pro_card_below_the_form(): void {
		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Turbo Search Pro', $html );
		$this->assertStringContainsString( 'https://ozulabs.com/plugins/turbo-search/', $html );
		// Only one Pro promotion on the whole page — the compact comparison
		// card — and it renders after the working Free settings form closes,
		// not above it.
		$this->assertSame( 1, substr_count( $html, 'class="card" style="max-width: 600px; margin-top: 20px; border-left: 4px solid #2E7D32;"' ) );
		$this->assertGreaterThan( strpos( $html, '</form>' ), strpos( $html, 'Turbo Search Pro' ), 'the Pro card must render after the Free settings form' );
		// No disabled placeholder controls advertising absent Pro functionality —
		// mentioning a Pro feature once in the comparison card's own copy is
		// fine, a fake disabled form control standing in for it is not.
		$this->assertDoesNotMatchRegularExpression( '/<textarea[^>]*\bdisabled\b[^>]*>/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<fieldset\s+disabled\b[^>]*>/', $html );
		$this->assertStringNotContainsString( 'th scope="row">Search Merchandising', $html );
	}

	public function test_data_tab_renders_uninstall_form_and_danger_zone(): void {
		$_GET['tab'] = 'data';

		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'name="otsw_delete_data_on_uninstall"', $html );
		$this->assertStringContainsString( 'settings_fields:otsw_data_settings_group', $html );
		$this->assertStringContainsString( 'id="otsw-delete-data-btn"', $html );
	}

	public function test_indexing_state_disables_the_rebuild_button(): void {
		update_option( 'otsw_is_indexing', 1 );

		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Status: Indexing', $html );
		$this->assertStringContainsString( "disabled='disabled'", $html );
	}

	public function test_docs_tab_renders_hook_documentation(): void {
		$_GET['tab'] = 'docs';

		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'otsw_indexed_product_data', $html );
		$this->assertStringContainsString( 'otsw_ranking_weights', $html );
		$this->assertStringContainsString( '[otsw_search]', $html );
		$this->assertStringContainsString( '[turbo_search]', $html );
	}

	public function test_unknown_tab_falls_back_to_settings(): void {
		$_GET['tab'] = '../../evil';

		ob_start();
		Admin_Settings::render_settings_page();
		$html = ob_get_clean();
		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'id="otsw-rebuild-btn"', $html );
	}

	public function test_render_is_blocked_for_non_admins(): void {
		$GLOBALS['otsw_test_can'] = false;

		ob_start();
		Admin_Settings::render_settings_page();
		$this->assertSame( '', ob_get_clean() );
	}

	// ── Admin notices ────────────────────────────────────────────────────────

	public function test_schema_error_notice_is_shown_and_escaped(): void {
		update_option( 'otsw_schema_error', "BLOB <b>column</b> can't have a default" );

		ob_start();
		Admin_Settings::render_admin_notices();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Search Index Table Could Not Be Created', $html );
		$this->assertStringContainsString( '&lt;b&gt;column&lt;/b&gt;', $html );
	}

	public function test_notices_only_render_on_our_own_screen(): void {
		update_option( 'otsw_schema_error', 'boom' );
		$GLOBALS['otsw_test_screen_id'] = 'edit-post';

		ob_start();
		Admin_Settings::render_admin_notices();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_dismissed_mu_notice_stays_hidden(): void {
		update_user_meta( 1, 'otsw_notice_mu_bypass_dismissed', '1' );

		ob_start();
		Admin_Settings::render_admin_notices();
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'otsw_notice_mu_bypass', $html );
	}

	// ── Asset enqueueing ─────────────────────────────────────────────────────

	public function test_admin_assets_enqueue_only_on_our_screen_with_config(): void {
		Admin_Settings::enqueue_admin_assets( 'edit.php' );
		$this->assertArrayNotHasKey( 'script', $GLOBALS['otsw_test_enqueued'] );

		Admin_Settings::enqueue_admin_assets( 'toplevel_page_otsw-fast-search' );
		$this->assertContains( 'otsw-admin-js', $GLOBALS['otsw_test_enqueued']['script'] );

		$config = json_decode( substr( $GLOBALS['otsw_test_inline_js']['otsw-admin-js'][0], strlen( 'const otswAdmin = ' ), -1 ), true );
		$this->assertSame( 'nonce-otsw_status', $config['nonces']['status'] );
		$this->assertSame( 'nonce-otsw_rebuild', $config['nonces']['rebuild'] );
		$this->assertArrayHasKey( 'confirmDelete', $config['i18n'] );
	}

	// ── Plugin row action links ──────────────────────────────────────────────

	public function test_plugin_row_gets_settings_and_upgrade_links_when_pro_is_not_active(): void {
		$GLOBALS['otsw_test_active_plugins'] = array();

		$links = Admin_Settings::add_plugin_action_links( array( 'Deactivate' ) );

		$this->assertStringContainsString( 'admin.php?page=otsw-fast-search', $links[0] );
		$this->assertSame( 'Deactivate', $links[1] );
		$this->assertStringContainsString( 'Upgrade to Pro', $links[2] );
		$this->assertStringContainsString( 'ozulabs.com/plugins/turbo-search', $links[2] );
	}

	public function test_plugin_row_omits_the_upgrade_link_when_pro_is_already_active(): void {
		$GLOBALS['otsw_test_active_plugins'] = array( 'ozulabs-turbo-search-for-woocommerce-pro/turbo-search-for-woocommerce.php' );

		$links = Admin_Settings::add_plugin_action_links( array( 'Deactivate' ) );

		foreach ( $links as $link ) {
			$this->assertStringNotContainsString( 'Upgrade to Pro', $link );
		}
	}
}
