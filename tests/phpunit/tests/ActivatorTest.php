<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use OTSW\Search\Activator;

final class ActivatorTest extends TestCase {

	private Fake_WPDB $wpdb;

	protected function setUp(): void {
		otsw_tests_reset();
		$this->wpdb      = new Fake_WPDB();
		$GLOBALS['wpdb'] = $this->wpdb;

		// Remove any MU file a previous test copied.
		foreach ( array( 'otsw-cache-bypass.php', 'wcs-cache-bypass.php' ) as $mu_filename ) {
			$mu = WPMU_PLUGIN_DIR . '/' . $mu_filename;
			if ( file_exists( $mu ) ) {
				unlink( $mu );
			}
		}
	}

	/** A `SHOW ENGINES` result set with a healthy, enabled InnoDB row. */
	private function innodbAvailableRows(): array {
		return array(
			array( 'Engine' => 'InnoDB', 'Support' => 'DEFAULT' ),
			array( 'Engine' => 'MyISAM', 'Support' => 'YES' ),
		);
	}

	/** Script the fake wpdb so create_tables() sees healthy tables. */
	private function healthyTables( string $create_suffix = '' ): void {
		$this->wpdb->handler = function ( string $sql, string $type ) use ( $create_suffix ) {
			if ( 'results' === $type && str_contains( $sql, 'SHOW ENGINES' ) ) {
				return $this->innodbAvailableRows();
			}
			if ( 'var' === $type && str_contains( $sql, 'SHOW TABLES' ) ) {
				// Echo back the requested table name → "exists".
				preg_match( "/LIKE '([^']+)'/", $sql, $m );
				return $m[1] ?? null;
			}
			if ( 'var' === $type && str_contains( $sql, 'VERSION()' ) ) {
				return '10.11.0-MariaDB';
			}
			if ( 'row' === $type && str_contains( $sql, 'SHOW CREATE TABLE' ) ) {
				return array( 'wp_otsw_search_index', 'CREATE TABLE ... FULLTEXT KEY search_data (title,sku,content)' . $create_suffix );
			}
			if ( 'row' === $type && str_contains( $sql, 'SHOW INDEX' ) ) {
				return null; // index missing → ALTER runs
			}
			return 'query' === $type ? 1 : null;
		};
	}

	// ── Schema migration on init ─────────────────────────────────────────────

	// ── Result-cache invalidation on plugin version change ───────────────────

	public function test_plugin_update_invalidates_cached_search_results_once(): void {
		// Regression (demo, 2.16.25): a release that changed ranking kept
		// serving the previous release's cached result lists for up to a day,
		// because otsw_cache_version (embedded in every result-cache key) only
		// moved on a reindex or a settings save — never on an update.
		$this->healthyTables();
		update_option( 'otsw_db_version', '0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		update_option( 'otsw_cache_version', 52 );
		update_option( 'otsw_plugin_version', '0.0.0-previous' );
		$key_before = \OTSW\Search\Query_Normalizer::cache_key( 'ear', 'KES', (int) get_option( 'otsw_cache_version' ) );

		Activator::init(); // first request on the new code

		$this->assertSame( 53, (int) get_option( 'otsw_cache_version' ) );
		$this->assertSame( OTSW_VERSION, get_option( 'otsw_plugin_version' ) );
		$key_after = \OTSW\Search\Query_Normalizer::cache_key( 'ear', 'KES', (int) get_option( 'otsw_cache_version' ) );
		$this->assertNotSame( $key_before, $key_after, 'the old release\'s cached entries must no longer be read' );

		Activator::init(); // every later request: no further bumps

		$this->assertSame( 53, (int) get_option( 'otsw_cache_version' ) );
	}

	public function test_unchanged_plugin_version_leaves_the_result_cache_alone(): void {
		$this->healthyTables();
		update_option( 'otsw_db_version', '0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		update_option( 'otsw_cache_version', 7 );
		update_option( 'otsw_plugin_version', OTSW_VERSION );

		Activator::init();

		$this->assertSame( 7, (int) get_option( 'otsw_cache_version' ) );
	}

	public function test_plugin_version_option_is_removed_by_uninstall_and_reset(): void {
		$this->assertContains( 'otsw_plugin_version', Activator::PLUGIN_OPTIONS );
	}

	public function test_version_bump_runs_migration_and_stores_new_version(): void {
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION ); // MU already current
		$this->healthyTables();

		Activator::init();

		$this->assertNotEmpty( $GLOBALS['otsw_test_dbdelta'], 'dbDelta must run on version bump' );
		$this->assertNotSame( '1.0.0', get_option( 'otsw_db_version' ) );
	}

	public function test_otsw_rate_limits_table_is_created_on_migration(): void {
		// Backs Rate_Limiter's atomic DB fallback (used on any host without
		// APCu) — shared by both editions, since search abuse protection
		// isn't a Pro feature. Missing this table silently falls open (every
		// request allowed) rather than erroring, so it's worth confirming it
		// actually gets created rather than relying on that fail-open path.
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();

		$statements = implode( "\n", $GLOBALS['otsw_test_dbdelta'] );
		$this->assertStringContainsString( 'otsw_rate_limits', $statements );
		$this->assertStringContainsString( 'PRIMARY KEY  (rl_key)', $statements );
	}

	public function test_current_version_skips_migration_and_table_probe_on_frontend(): void {
		// Simulate an up-to-date install: read the version Activator would store.
		$this->healthyTables();
		update_option( 'otsw_db_version', '0' );
		Activator::init(); // first run migrates and records the current version
		$current = get_option( 'otsw_db_version' );

		$GLOBALS['otsw_test_dbdelta'] = array();
		$this->wpdb->queries         = array();
		update_option( 'otsw_mu_version', OTSW_VERSION );

		Activator::init(); // frontend request (is_admin false), version current

		$this->assertSame( array(), $GLOBALS['otsw_test_dbdelta'] );
		$this->assertSame( array(), $this->wpdb->queries, 'no SHOW TABLES probe on frontend requests' );
		$this->assertSame( $current, get_option( 'otsw_db_version' ) );
	}

	public function test_upgrade_from_pre_150_triggers_one_full_rebuild(): void {
		update_option( 'otsw_db_version', '1.4.1' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();

		$batches = array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] );
		$this->assertCount( 1, $batches );
	}

	public function test_fresh_activation_marker_does_not_trigger_init_rebuild(): void {
		update_option( 'otsw_db_version', '0' ); // never installed before... but stored '0' means fresh
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();

		$batches = array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] );
		$this->assertCount( 0, $batches, 'activate() schedules the initial build; init() must not double it' );
	}

	// ── Legacy wcs_ prefix migration (1.11.9 and earlier → otsw_) ────────────

	public function test_legacy_wcs_prefix_migration_preserves_settings_and_triggers_rebuild(): void {
		// Regression: a site upgrading from 1.11.9 or earlier has no
		// otsw_db_version option at all — it reads as '0' via the default,
		// the exact same value a genuinely fresh install has — so the
		// rebuild an upgrade needs used to be silently skipped, leaving the
		// new otsw_search_index table empty. See
		// Activator::migrate_legacy_wcs_prefix()'s docblock.
		update_option( 'wcs_db_version', '1.10.0' );
		update_option( 'wcs_result_count', 12 ); // admin had customized this away from the default of 6
		update_option( 'wcs_mu_version', OTSW_VERSION );
		// A recurring event — registered with wp_schedule_event(), unlike the
		// single-shot retry jobs, so it reschedules itself forever unless
		// explicitly cleared.
		$GLOBALS['otsw_test_cron']['wcs_daily_transient_gc'] = time();
		// The pre-rename MU file, still sitting under its old name from
		// before the upgrade — must be gone before the new otsw-cache-bypass.php
		// is ever written, or WordPress loads both and fatals on the
		// duplicate otsw_-prefixed function declarations they share.
		$legacy_mu = WPMU_PLUGIN_DIR . '/wcs-cache-bypass.php';
		file_put_contents( $legacy_mu, '<?php // placeholder' );
		// The legacy-file deletion (like install_mu_plugin() itself) only
		// runs on admin requests — see delete_legacy_mu_file()'s call site
		// in Activator::init().
		$GLOBALS['otsw_test_is_admin'] = true;
		$this->healthyTables();

		Activator::init();

		$this->assertFileDoesNotExist( $legacy_mu, 'the pre-rename MU file must be removed during migration, not left alongside the new one' );

		// The admin's actual setting survives the rename instead of silently
		// reverting to the otsw_ default.
		$this->assertSame( 12, get_option( 'otsw_result_count' ) );
		// Old options are gone, not left behind as permanent orphans.
		$this->assertFalse( get_option( 'wcs_result_count' ) );
		$this->assertFalse( get_option( 'wcs_db_version' ) );
		// The orphaned recurring cron event is cleared, not left firing
		// forever with nothing listening.
		$this->assertArrayNotHasKey( 'wcs_daily_transient_gc', $GLOBALS['otsw_test_cron'] );
		// The rebuild actually fires — this is the bug: it used to be skipped.
		$batches = array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] );
		$this->assertCount( 1, $batches, 'an upgrading site must get its index rebuilt, not silently end up empty' );
		// Old tables are dropped rather than left as orphaned dead weight.
		$queries = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'UPDATE wp_usermeta SET meta_key = \'otsw_notice_mu_bypass_dismissed\' WHERE meta_key = \'wcs_notice_mu_bypass_dismissed\'', $queries, 'a dismissed notice must not reappear after updating' );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_wcs_search_index`', $queries );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_wcs_search_index_stage`', $queries );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_wcs_rate_limits`', $queries );
	}

	public function test_fresh_install_is_not_treated_as_a_legacy_upgrade(): void {
		// No wcs_db_version at all — must behave exactly like the existing
		// fresh-install path, not trigger a spurious "migration".
		update_option( 'otsw_db_version', '0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();

		$batches = array_filter( $GLOBALS['otsw_test_as_calls'], static fn( $c ) => 'otsw_rebuild_index_batch' === $c['hook'] && 'enqueue_async' === $c['fn'] );
		$this->assertCount( 0, $batches, 'a genuinely fresh install must not be mistaken for a legacy-prefix upgrade' );
	}

	// ── FULLTEXT parser detection ────────────────────────────────────────────

	public function test_parser_recorded_as_ngram_when_index_uses_ngram(): void {
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables( ' WITH PARSER `ngram`' );

		Activator::init();

		$this->assertSame( 'ngram', get_option( 'otsw_ft_parser' ) );
	}

	public function test_parser_recorded_as_default_without_ngram(): void {
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();

		$this->assertSame( 'default', get_option( 'otsw_ft_parser' ) );
	}

	// ── Schema failure surfacing ─────────────────────────────────────────────

	public function test_failed_table_creation_records_schema_error(): void {
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		// SHOW TABLES always misses → table never created.
		$this->wpdb->handler = static fn( string $sql, string $type ) => 'query' === $type ? 1 : null;
		$this->wpdb->last_error = 'BLOB, TEXT, GEOMETRY or JSON column can\'t have a default value';

		Activator::init();

		$this->assertNotEmpty( get_option( 'otsw_schema_error' ) );
	}

	public function test_successful_creation_clears_a_previous_schema_error(): void {
		update_option( 'otsw_schema_error', 'old failure' );
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();

		$this->assertFalse( get_option( 'otsw_schema_error' ) );
	}

	// ── InnoDB availability (defense only — see is_innodb_available()) ───────

	public function test_missing_innodb_records_a_clear_error_and_skips_create_table(): void {
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->wpdb->handler = static fn( string $sql, string $type ) =>
			( 'results' === $type && str_contains( $sql, 'SHOW ENGINES' ) )
				? array( array( 'Engine' => 'MyISAM', 'Support' => 'YES' ) ) // no InnoDB row at all
				: null;

		Activator::init();

		$error = (string) get_option( 'otsw_schema_error' );
		$this->assertStringContainsString( 'InnoDB', $error );
		$this->assertSame( array(), $GLOBALS['otsw_test_dbdelta'], 'CREATE TABLE must never be attempted when InnoDB is unavailable' );
	}

	public function test_innodb_support_disabled_records_a_clear_error(): void {
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->wpdb->handler = static fn( string $sql, string $type ) =>
			( 'results' === $type && str_contains( $sql, 'SHOW ENGINES' ) )
				? array( array( 'Engine' => 'InnoDB', 'Support' => 'DISABLED' ) )
				: null;

		Activator::init();

		$this->assertStringContainsString( 'InnoDB', (string) get_option( 'otsw_schema_error' ) );
		$this->assertSame( array(), $GLOBALS['otsw_test_dbdelta'] );
	}

	public function test_inconclusive_engine_check_fails_open_and_still_creates_tables(): void {
		// SHOW ENGINES itself unavailable/erroring must never block real table
		// creation on its own — the CREATE TABLE attempt is the authoritative
		// signal either way.
		update_option( 'otsw_db_version', '1.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();
		$inner_handler        = $this->wpdb->handler;
		$this->wpdb->handler = function ( string $sql, string $type ) use ( $inner_handler ) {
			if ( 'results' === $type && str_contains( $sql, 'SHOW ENGINES' ) ) {
				return null; // query failed
			}
			return $inner_handler( $sql, $type );
		};

		Activator::init();

		$this->assertNotEmpty( $GLOBALS['otsw_test_dbdelta'], 'table creation must proceed when the engine check itself is inconclusive' );
		$this->assertFalse( get_option( 'otsw_schema_error' ) );
	}

	// ── MU plugin self-update ────────────────────────────────────────────────
	//
	// Deliberately no cached "already installed" option anywhere in this
	// section's setup: install_mu_plugin() re-verifies the real file on
	// disk directly, every time it's called, rather than trusting a stored
	// flag — see its own docblock and init()'s call site for why. Every bug
	// this method has ever had (a duplicate legacy file surviving
	// activation, a failed replacement recorded as success) came from
	// exactly that kind of flag drifting out of sync with reality.

	public function test_missing_mu_file_is_installed_on_admin_requests(): void {
		$GLOBALS['otsw_test_is_admin'] = true;
		update_option( 'otsw_db_version', '99.0.0' ); // no migration noise
		$this->healthyTables();

		Activator::init();

		$this->assertFileEquals( OTSW_PLUGIN_DIR . 'mu-plugin/otsw-cache-bypass.php', WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php' );
	}

	public function test_already_current_mu_file_is_left_untouched(): void {
		$GLOBALS['otsw_test_is_admin'] = true;
		update_option( 'otsw_db_version', '99.0.0' );
		$this->healthyTables();
		Activator::init(); // installs the file once
		$installed_at = filemtime( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php' );
		// Ensure a rewrite (if one wrongly happened) would produce a
		// detectably different mtime rather than landing in the same second.
		usleep( 1100000 );

		Activator::init(); // steady state: content already matches

		clearstatcache( true, WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php' );
		$this->assertSame( $installed_at, filemtime( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php' ), 'an already-correct file must not be rewritten' );
	}

	/**
	 * Regression: install_mu_plugin() used to record success unconditionally
	 * before ever attempting to write the file — so if an outdated
	 * destination already existed and the attempt to replace it failed (an
	 * unwritable file, a locked-down mu-plugins directory), a stored
	 * "current version" flag still claimed success and nothing would ever
	 * retry. There is no such flag anymore — every admin request just
	 * re-checks the real file — but this proves a failed replacement at
	 * least leaves the existing (wrong) content genuinely untouched rather
	 * than partially overwritten.
	 *
	 * Directory-only permission tricks (as used elsewhere in this file for
	 * a delete failure) do NOT reproduce this: PHP's copy() can overwrite
	 * an existing file's *content* using only the file's own write bit —
	 * confirmed empirically — so this test makes the destination file
	 * itself unwritable too, which additionally blocks the pre-emptive
	 * "delete if unwritable" step, leaving the stale content untouched.
	 */
	public function test_failed_replacement_of_an_outdated_mu_file_leaves_it_untouched(): void {
		$GLOBALS['otsw_test_is_admin'] = true;
		update_option( 'otsw_db_version', '99.0.0' );
		$this->healthyTables();

		$destination = WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php';
		file_put_contents( $destination, '<?php // stale placeholder, does not match the bundled source' );
		chmod( $destination, 0444 );
		chmod( WPMU_PLUGIN_DIR, 0555 );
		try {
			Activator::init();
		} finally {
			chmod( WPMU_PLUGIN_DIR, 0755 );
			chmod( $destination, 0644 );
		}
		clearstatcache( true, $destination );

		$this->assertStringContainsString( 'stale placeholder', (string) file_get_contents( $destination ), 'the replacement must fail cleanly, not partially overwrite the existing file' );
	}

	public function test_a_later_successful_request_retries_and_replaces_a_previously_stale_mu_file(): void {
		$GLOBALS['otsw_test_is_admin'] = true;
		update_option( 'otsw_db_version', '99.0.0' );
		$this->healthyTables();

		$destination = WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php';
		file_put_contents( $destination, '<?php // stale placeholder, does not match the bundled source' );
		chmod( $destination, 0444 );
		chmod( WPMU_PLUGIN_DIR, 0555 );
		try {
			Activator::init(); // fails to replace it, as proven by the test above
		} finally {
			chmod( WPMU_PLUGIN_DIR, 0755 );
			chmod( $destination, 0644 );
		}
		clearstatcache( true, $destination );

		Activator::init(); // permissions are healthy again — this request must succeed
		clearstatcache( true, $destination );

		$this->assertFileEquals( OTSW_PLUGIN_DIR . 'mu-plugin/otsw-cache-bypass.php', $destination );
	}

	/**
	 * Regression: remove_mu_plugin() deliberately only checks the CURRENT
	 * site's own is_pro_edition_active() and admits it does not scan the
	 * rest of a Multisite network for another site still depending on the
	 * shared file (see its docblock) — so Free's own deactivation on one
	 * site can delete the file out from under a different site that still
	 * needs it. Confirms a missing file is repaired regardless of why it's
	 * missing, not just on a fresh install.
	 */
	public function test_frontend_requests_never_touch_the_mu_file(): void {
		$GLOBALS['otsw_test_is_admin'] = false;
		update_option( 'otsw_db_version', '99.0.0' );

		Activator::init();

		$this->assertFileDoesNotExist( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php', 'install_mu_plugin() must be admin-only — never touched by a front-end request' );
	}

	/**
	 * Regression: migrate_legacy_wcs_prefix() only attempts the legacy-file
	 * deletion while wcs_db_version is still present — it returns early and
	 * skips everything (including the deletion) the moment that option is
	 * gone. A site can reach "wcs_db_version already gone, but
	 * wcs-cache-bypass.php still physically present" without that migration
	 * ever running again — an interim build whose prefix rename had landed
	 * but whose MU filename rename hadn't yet (never actually distributed,
	 * but exactly the shape a partial/interrupted update could also leave
	 * behind), a restored backup, or a manually reintroduced file. Both
	 * files declare the same otsw_-prefixed functions, so installing the
	 * current file on top of that survivor fatals every request. This must
	 * be caught and fixed independently of the wcs_db_version gate.
	 */
	public function test_legacy_mu_file_is_removed_even_without_a_pending_prefix_migration(): void {
		$GLOBALS['otsw_test_is_admin'] = true;
		// No wcs_db_version at all — migrate_legacy_wcs_prefix() returns
		// early and does nothing, exactly as if this site had already fully
		// migrated on some earlier request.
		update_option( 'otsw_db_version', '99.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$legacy_mu = WPMU_PLUGIN_DIR . '/wcs-cache-bypass.php';
		file_put_contents( $legacy_mu, '<?php // placeholder' );
		$this->healthyTables();

		Activator::init();

		$this->assertFileDoesNotExist( $legacy_mu, 'the legacy file must be removed even with no pending wcs_ -> otsw_ option/table migration' );
		$this->assertFileExists( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php' );
	}

	/**
	 * Regression: install_mu_plugin() used to have no awareness of the
	 * legacy filename at all — it would write the current file regardless
	 * of whether a conflicting old one still existed. If deletion fails
	 * (no direct filesystem access, a locked-down host), that used to still
	 * let the new file get installed right alongside the surviving old one
	 * — the exact "both files loaded, fatal redeclare" state WPR-201
	 * describes. Installation must be skipped, not attempted, whenever the
	 * legacy file couldn't actually be removed.
	 */
	public function test_mu_install_is_skipped_when_the_legacy_file_cannot_be_deleted(): void {
		$GLOBALS['otsw_test_is_admin'] = true;
		update_option( 'otsw_db_version', '99.0.0' );
		update_option( 'otsw_mu_version', 'old-version' ); // must stay stale — see assertion below
		$legacy_mu = WPMU_PLUGIN_DIR . '/wcs-cache-bypass.php';
		file_put_contents( $legacy_mu, '<?php // placeholder' );
		$this->healthyTables();

		// Simulate a delete that silently fails: no write permission on the
		// containing directory means unlink() cannot remove the file even
		// though the fake filesystem layer reports "direct" access is
		// available (this test harness cannot simulate a false
		// get_direct_filesystem() return — see bootstrap.php's
		// get_filesystem_method()/WP_Filesystem() stubs, which always
		// succeed — so a real, unremovable file is the next best proof).
		chmod( WPMU_PLUGIN_DIR, 0555 );
		try {
			Activator::init();
		} finally {
			chmod( WPMU_PLUGIN_DIR, 0755 ); // restore, or every later test in this file loses the fixture dir
		}

		$this->assertFileExists( $legacy_mu, 'sanity check: the deletion must have actually failed for this test to prove anything' );
		$this->assertFileDoesNotExist( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php', 'the new file must never be installed alongside a legacy file that failed to delete' );
		$this->assertNotSame( OTSW_VERSION, get_option( 'otsw_mu_version' ), 'must not be recorded as current so the next admin request retries the deletion' );

		unlink( $legacy_mu ); // tearDown()-equivalent cleanup for this one test's own fixture
	}

	// ── Activation path (WPR-205: activate() used to bypass this guard) ─────

	/**
	 * Regression (WPR-205): the legacy-MU-file guard was added only to
	 * init()'s own calls to install_mu_plugin() — Activator::activate()'s
	 * own trailing call was left completely unguarded, so activating this
	 * version on a site with a surviving wcs-cache-bypass.php could install
	 * otsw-cache-bypass.php right alongside it and fatal the very next
	 * request. The guard now lives inside install_mu_plugin() itself, so
	 * every call site — including this one — inherits it automatically.
	 */
	public function test_activation_removes_a_surviving_legacy_mu_file_before_installing_the_current_one(): void {
		$legacy_mu = WPMU_PLUGIN_DIR . '/wcs-cache-bypass.php';
		file_put_contents( $legacy_mu, '<?php // placeholder' );
		$this->healthyTables();

		Activator::activate( false );

		$this->assertFileDoesNotExist( $legacy_mu, 'activation must remove a surviving legacy file, not just init()' );
		$this->assertFileExists( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php' );
	}

	public function test_activation_skips_mu_install_when_the_legacy_file_cannot_be_deleted(): void {
		$legacy_mu = WPMU_PLUGIN_DIR . '/wcs-cache-bypass.php';
		file_put_contents( $legacy_mu, '<?php // placeholder' );
		$this->healthyTables();

		// Same technique as test_mu_install_is_skipped_when_the_legacy_file_cannot_be_deleted() above.
		chmod( WPMU_PLUGIN_DIR, 0555 );
		try {
			Activator::activate( false );
		} finally {
			chmod( WPMU_PLUGIN_DIR, 0755 );
		}

		$this->assertFileExists( $legacy_mu, 'sanity check: the deletion must have actually failed for this test to prove anything' );
		$this->assertFileDoesNotExist( WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php', 'activation must never install the new file alongside a legacy file that failed to delete' );

		unlink( $legacy_mu );
	}

	// ── Cron bootstrap ───────────────────────────────────────────────────────

	public function test_daily_gc_is_scheduled_once(): void {
		update_option( 'otsw_db_version', '99.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();

		Activator::init();
		$first = $GLOBALS['otsw_test_cron']['otsw_daily_transient_gc'] ?? null;
		Activator::init();

		$this->assertNotNull( $first );
		$this->assertSame( $first, $GLOBALS['otsw_test_cron']['otsw_daily_transient_gc'] );
	}

	// ── Dynamic (per-product/per-rebuild) WP-Cron cleanup ────────────────────

	/**
	 * Regression: the three WP-Cron retry hooks added across the rebuild-
	 * reliability work (otsw_retry_rebuild_scheduling, otsw_retry_product_
	 * enqueue, otsw_retry_product_delete) are all scheduled with dynamic,
	 * per-call arguments (a product ID, or a rebuild epoch/cursor pair) —
	 * unlike otsw_daily_transient_gc, wp_next_scheduled()/wp_unschedule_
	 * event() can't clear "every pending instance" of them without already
	 * knowing each instance's exact args, and any number of distinct
	 * instances (different products, different rebuilds) can be pending at
	 * once. Deactivation and uninstall used to leave these all behind.
	 */
	public function test_clear_dynamic_cron_hooks_removes_every_pending_instance_regardless_of_args(): void {
		wp_schedule_single_event( time() + 30, 'otsw_retry_product_enqueue', array( 7 ) );
		wp_schedule_single_event( time() + 30, 'otsw_retry_product_enqueue', array( 8 ) );
		wp_schedule_single_event( time() + 30, 'otsw_retry_product_delete', array( 9 ) );
		wp_schedule_single_event( time() + 45, 'otsw_retry_rebuild_scheduling', array( 42, 500 ) );

		Activator::clear_dynamic_cron_hooks();

		$this->assertSame( array(), _get_cron_array(), 'every pending instance across every dynamic hook and timestamp must be cleared' );
	}

	public function test_clear_dynamic_cron_hooks_leaves_unrelated_hooks_alone(): void {
		update_option( 'otsw_db_version', '99.0.0' );
		update_option( 'otsw_mu_version', OTSW_VERSION );
		$this->healthyTables();
		Activator::init(); // schedules otsw_daily_transient_gc
		wp_schedule_single_event( time() + 30, 'otsw_retry_product_enqueue', array( 7 ) );

		Activator::clear_dynamic_cron_hooks();

		$this->assertNotNull( $GLOBALS['otsw_test_cron']['otsw_daily_transient_gc'] ?? null, 'an unrelated recurring hook must survive' );
		$remaining = _get_cron_array();
		foreach ( $remaining as $hooks_at_timestamp ) {
			$this->assertArrayNotHasKey( 'otsw_retry_product_enqueue', $hooks_at_timestamp );
		}
	}

	// ── Mutual exclusivity with the Pro edition ──────────────────────────────

	public function test_pro_edition_not_detected_when_absent(): void {
		$this->assertFalse( Activator::is_pro_edition_active() );
	}

	public function test_pro_edition_detected_when_active(): void {
		$GLOBALS['otsw_test_active_plugins'] = array( 'ozulabs-turbo-search-for-woocommerce-pro/turbo-search-for-woocommerce.php' );

		$this->assertTrue( Activator::is_pro_edition_active() );
	}

	public function test_unrelated_active_plugins_do_not_trigger_detection(): void {
		$GLOBALS['otsw_test_active_plugins'] = array( 'woocommerce/woocommerce.php' );

		$this->assertFalse( Activator::is_pro_edition_active() );
	}

	/**
	 * Regression: wp-content/mu-plugins/ is a single, network-wide directory
	 * — not per-site — and Free/Pro both install and use the exact same
	 * otsw-cache-bypass.php file. deactivate() used to remove it
	 * unconditionally, so migrating from Free to Pro on the same site (a
	 * supported, expected path — Free's own activation guard refuses to run
	 * alongside Pro) silently broke Pro's fast-path cache-bypass the moment
	 * an admin deactivated the now-redundant Free copy.
	 */
	public function test_deactivate_does_not_remove_the_shared_mu_file_when_pro_is_still_active(): void {
		$mu = WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php';
		file_put_contents( $mu, '<?php // placeholder' );
		$GLOBALS['otsw_test_active_plugins'] = array( 'ozulabs-turbo-search-for-woocommerce-pro/turbo-search-for-woocommerce.php' );

		Activator::deactivate();

		$this->assertFileExists( $mu, 'must not delete the MU file a still-active Pro install needs' );
	}

	public function test_deactivate_removes_the_mu_file_when_pro_is_not_active(): void {
		$mu = WPMU_PLUGIN_DIR . '/otsw-cache-bypass.php';
		file_put_contents( $mu, '<?php // placeholder' );

		Activator::deactivate();

		$this->assertFileDoesNotExist( $mu, 'a genuine removal (no other edition active) must still clean up' );
	}

	// ── Network site iteration (each_network_site) ───────────────────────────
	//
	// Regression coverage for the removed 1,000-site hard cap: activate()/
	// deactivate()/uninstall.php used to run a single `LIMIT 1000` query, so a
	// network above that size silently skipped every later site. Tested here
	// directly against each_network_site() rather than through activate()/
	// deactivate() themselves, which stay @codeCoverageIgnore (they need a
	// real multisite activation context) — this is the one piece of that path
	// that's meaningfully unit-testable in isolation.

	public function test_each_network_site_processes_every_site_across_multiple_pages(): void {
		$page_size                        = ( new ReflectionClass( Activator::class ) )->getConstant( 'NETWORK_SITE_PAGE_SIZE' );
		$GLOBALS['otsw_test_all_site_ids'] = range( 1, $page_size + 5 ); // more than one page

		$visited = array();
		Activator::each_network_site( function () use ( &$visited ) {
			$visited[] = end( $GLOBALS['otsw_test_current_blog_stack'] );
		} );

		$this->assertSame( range( 1, $page_size + 5 ), $visited, 'every site across every page must be visited, not just the first page' );
	}

	public function test_each_network_site_restores_blog_context_after_every_site(): void {
		$GLOBALS['otsw_test_all_site_ids'] = array( 5, 6, 7 );

		Activator::each_network_site( static function () {} );

		$this->assertSame( array( 5, 6, 7 ), $GLOBALS['otsw_test_switched_blogs'] );
		$this->assertSame( 3, $GLOBALS['otsw_test_restored_blogs_count'], 'restore_current_blog() must run once per switch_to_blog()' );
		$this->assertSame( array(), $GLOBALS['otsw_test_current_blog_stack'], 'no blog context should remain switched after the loop finishes' );
	}

	// ── Network-wide shared-resource check (MU file, notice usermeta) ───────
	// Regression: is_pro_edition_active() alone is same-site only, which is
	// correct for the search-index tables/options (already per-site via
	// switch_to_blog()'s effect on wpdb/get_option()) but wrong for the two
	// resources that are genuinely network-wide on Multisite — the MU file
	// (one shared directory) and notice-dismissal usermeta (one shared
	// users/usermeta table). is_shared_network_resource_still_needed() adds
	// a whole-network scan for those two call sites only.

	public function test_network_resource_check_falls_back_to_same_site_outside_multisite(): void {
		$GLOBALS['otsw_test_is_multisite'] = false;
		$GLOBALS['otsw_test_active_plugins'] = array( 'ozulabs-turbo-search-for-woocommerce-pro/turbo-search-for-woocommerce.php' );

		$this->assertTrue( Activator::is_shared_network_resource_still_needed() );

		$GLOBALS['otsw_test_active_plugins'] = array();

		$this->assertFalse( Activator::is_shared_network_resource_still_needed() );
	}

	public function test_network_resource_check_detects_pro_active_on_another_site(): void {
		$GLOBALS['otsw_test_is_multisite']   = true;
		$GLOBALS['otsw_test_all_site_ids']   = array( 1, 2, 3 );
		$GLOBALS['otsw_test_active_plugins'] = array( 'ozulabs-turbo-search-for-woocommerce-pro/turbo-search-for-woocommerce.php' );

		$this->assertTrue( Activator::is_shared_network_resource_still_needed(), 'Pro active anywhere in the network must be detected, not just on the current site' );
	}

	public function test_network_resource_check_detects_free_active_on_another_site(): void {
		$GLOBALS['otsw_test_is_multisite'] = true;
		$GLOBALS['otsw_test_all_site_ids'] = array( 1, 2, 3 );
		$free_basename                    = plugin_basename( OTSW_PLUGIN_DIR . 'turbo-search-for-woocommerce.php' );
		$GLOBALS['otsw_test_active_plugins'] = array( $free_basename );

		$this->assertTrue( Activator::is_shared_network_resource_still_needed(), 'Free active anywhere in the network must be detected too, not just Pro' );
	}

	public function test_network_resource_check_scans_every_site_and_returns_false_when_nowhere_active(): void {
		$GLOBALS['otsw_test_is_multisite']   = true;
		$GLOBALS['otsw_test_all_site_ids']   = array( 1, 2, 3 );
		$GLOBALS['otsw_test_active_plugins'] = array();

		$this->assertFalse( Activator::is_shared_network_resource_still_needed() );
		$this->assertSame( array( 1, 2, 3 ), $GLOBALS['otsw_test_switched_blogs'], 'must actually check every site before concluding nothing needs it' );
	}

	public function test_each_network_site_restores_blog_context_even_when_callback_throws(): void {
		$GLOBALS['otsw_test_all_site_ids'] = array( 1, 2, 3 );

		try {
			Activator::each_network_site( static function () {
				throw new \RuntimeException( 'simulated per-site failure' );
			} );
			$this->fail( 'expected the exception to propagate' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'simulated per-site failure', $e->getMessage() );
		}

		// The very first site's callback already threw, but restore_current_blog()
		// must still have run for it before the exception propagated.
		$this->assertSame( 1, $GLOBALS['otsw_test_restored_blogs_count'] );
		$this->assertSame( array(), $GLOBALS['otsw_test_current_blog_stack'] );
	}

	public function test_each_network_site_handles_an_empty_network(): void {
		$GLOBALS['otsw_test_all_site_ids'] = array();

		Activator::each_network_site( function () {
			$this->fail( 'callback must never run when there are no sites' );
		} );

		$this->assertSame( array(), $GLOBALS['otsw_test_switched_blogs'] );
	}
}
