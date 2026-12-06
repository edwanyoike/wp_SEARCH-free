<?php
declare(strict_types=1);

/**
 * Namespaced shadows of PHP built-ins.
 *
 * Plugin classes live in OTSW\Search and call these functions unqualified, so
 * PHP resolves them here first — letting tests observe (and skip) real sleeps
 * in the cache-stampede poller without patching production code.
 */

namespace OTSW\Search;

function usleep( int $microseconds ): void {
	$GLOBALS['otsw_test_usleeps'][] = $microseconds;
}

/**
 * Deterministic overrides for dynamic_batch_size()'s inputs. Each falls
 * through to the real global-namespace function when the corresponding test
 * global isn't set, so most tests are unaffected and only ones that
 * specifically opt in (via otsw_test_loadavg / otsw_test_memory_usage /
 * otsw_test_memory_limit) get controlled values.
 */
function sys_getloadavg() {
	if ( array_key_exists( 'otsw_test_loadavg', $GLOBALS ) ) {
		return $GLOBALS['otsw_test_loadavg'];
	}
	return \sys_getloadavg();
}

function memory_get_usage( bool $real_usage = false ) {
	if ( array_key_exists( 'otsw_test_memory_usage', $GLOBALS ) ) {
		return $GLOBALS['otsw_test_memory_usage'];
	}
	return \memory_get_usage( $real_usage );
}

function ini_get( string $option ) {
	if ( 'memory_limit' === $option && array_key_exists( 'otsw_test_memory_limit', $GLOBALS ) ) {
		return $GLOBALS['otsw_test_memory_limit'];
	}
	return \ini_get( $option );
}

/**
 * Simulated APCu. APCu is not loaded in the test CLI, so the plugin's APCu
 * paths (Rate_Limiter's counters, the L1 result cache) are unreachable by
 * default. A test opts in by setting $GLOBALS['otsw_test_apcu'] to an array;
 * left unset, function_exists() reports the real (absent) extension and every
 * caller takes its existing fallback path, so other tests are unaffected.
 *
 * Tests advance $GLOBALS['otsw_test_apcu_now'] to make entries expire.
 */
function function_exists( string $name ): bool {
	if ( str_starts_with( $name, 'apcu_' ) && array_key_exists( 'otsw_test_apcu', $GLOBALS ) ) {
		return true;
	}
	return \function_exists( $name );
}

function otsw_test_apcu_now(): int {
	return (int) ( $GLOBALS['otsw_test_apcu_now'] ?? \time() );
}

/** True when $key exists and has not expired; drops it when expired. */
function otsw_test_apcu_live( string $key ): bool {
	if ( ! array_key_exists( $key, $GLOBALS['otsw_test_apcu'] ?? array() ) ) {
		return false;
	}
	$expires = $GLOBALS['otsw_test_apcu_expires'][ $key ] ?? 0;
	if ( $expires > 0 && otsw_test_apcu_now() >= $expires ) {
		unset( $GLOBALS['otsw_test_apcu'][ $key ], $GLOBALS['otsw_test_apcu_expires'][ $key ] );
		return false;
	}
	return true;
}

function otsw_test_apcu_set( string $key, $value, int $ttl ): void {
	$GLOBALS['otsw_test_apcu'][ $key ]         = $value;
	$GLOBALS['otsw_test_apcu_expires'][ $key ] = $ttl > 0 ? otsw_test_apcu_now() + $ttl : 0;
}

function apcu_fetch( string $key, &$success = null ) {
	$success = otsw_test_apcu_live( $key );
	return $success ? $GLOBALS['otsw_test_apcu'][ $key ] : false;
}

function apcu_store( string $key, $value, int $ttl = 0 ): bool {
	otsw_test_apcu_set( $key, $value, $ttl );
	return true;
}

/** Mirrors the real apcu_add(): stores only when the key is absent/expired. */
function apcu_add( string $key, $value, int $ttl = 0 ): bool {
	if ( otsw_test_apcu_live( $key ) ) {
		return false;
	}
	otsw_test_apcu_set( $key, $value, $ttl );
	return true;
}

/**
 * Mirrors the real apcu_inc() (APCu >= 5.1.12): a missing or expired key is
 * CREATED with value $step and lifetime $ttl (0 = never expires), and
 * $success is true. Rate_Limiter once relied on apcu_inc() failing for a
 * missing key to set the window TTL, so real counters never expired.
 */
function apcu_inc( string $key, int $step = 1, &$success = null, int $ttl = 0 ) {
	if ( ! otsw_test_apcu_live( $key ) ) {
		otsw_test_apcu_set( $key, $step, $ttl );
		$success = true;
		return $step;
	}
	$current = $GLOBALS['otsw_test_apcu'][ $key ];
	if ( ! is_int( $current ) ) {
		$success = false;
		return false;
	}
	$success                           = true;
	$GLOBALS['otsw_test_apcu'][ $key ] = $current + $step;
	return $GLOBALS['otsw_test_apcu'][ $key ];
}
