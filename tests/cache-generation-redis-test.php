<?php
/**
 * Offline unit tests for Wave 4A Redis / Memcached cache generation invalidation
 * in CacheManager, Plugin::clear_all_cache(), and HealthChecker::clear_all().
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = dirname( __DIR__ );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_PATH' ) ) {
	define( 'WPBRIDGE_PATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_VERSION' ) ) {
	define( 'WPBRIDGE_VERSION', '1.4.0' );
}

$GLOBALS['wpb_cg_ext_cache']    = true;
$GLOBALS['wpb_cg_obj_store']    = [];
$GLOBALS['wpb_cg_options']      = [];
$GLOBALS['wpb_cg_autoload']     = [];
$GLOBALS['wpb_cg_sql_queries']  = [];

function wp_using_ext_object_cache(): bool {
	return (bool) $GLOBALS['wpb_cg_ext_cache'];
}

function wp_cache_get( string $key, string $group = '' ) {
	$g = '' !== $group ? $group : 'default';
	return array_key_exists( $key, $GLOBALS['wpb_cg_obj_store'][ $g ] ?? [] )
		? $GLOBALS['wpb_cg_obj_store'][ $g ][ $key ]
		: false;
}

function wp_cache_set( string $key, $value, string $group = '', int $ttl = 0 ): bool {
	unset( $ttl );
	$g                                       = '' !== $group ? $group : 'default';
	$GLOBALS['wpb_cg_obj_store'][ $g ][ $key ] = $value;
	return true;
}

function wp_cache_delete( string $key, string $group = '' ): bool {
	$g = '' !== $group ? $group : 'default';
	unset( $GLOBALS['wpb_cg_obj_store'][ $g ][ $key ] );
	return true;
}

function get_option( string $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['wpb_cg_options'] ) ? $GLOBALS['wpb_cg_options'][ $key ] : $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
	$GLOBALS['wpb_cg_options'][ $key ]  = $value;
	$GLOBALS['wpb_cg_autoload'][ $key ] = $autoload;
	return true;
}

function delete_option( string $key ): bool {
	unset( $GLOBALS['wpb_cg_options'][ $key ], $GLOBALS['wpb_cg_autoload'][ $key ] );
	return true;
}

/**
 * Mirrors WordPress core transient routing:
 * - When wp_using_ext_object_cache() is true, transients live ONLY in the external object cache ('transient' group).
 * - When wp_using_ext_object_cache() is false, transients live in wp_options (_transient_* / _transient_timeout_*).
 */
function set_transient( string $transient, $value, int $expiration = 0 ): bool {
	if ( wp_using_ext_object_cache() ) {
		return wp_cache_set( $transient, $value, 'transient', $expiration );
	}
	if ( $expiration > 0 ) {
		$GLOBALS['wpb_cg_options'][ '_transient_timeout_' . $transient ] = time() + $expiration;
	}
	$GLOBALS['wpb_cg_options'][ '_transient_' . $transient ] = $value;
	return true;
}

function get_transient( string $transient ) {
	if ( wp_using_ext_object_cache() ) {
		return wp_cache_get( $transient, 'transient' );
	}
	return array_key_exists( '_transient_' . $transient, $GLOBALS['wpb_cg_options'] )
		? $GLOBALS['wpb_cg_options'][ '_transient_' . $transient ]
		: false;
}

function delete_transient( string $transient ): bool {
	if ( wp_using_ext_object_cache() ) {
		return wp_cache_delete( $transient, 'transient' );
	}
	unset(
		$GLOBALS['wpb_cg_options'][ '_transient_' . $transient ],
		$GLOBALS['wpb_cg_options'][ '_transient_timeout_' . $transient ]
	);
	return true;
}

function __( string $text, string $domain = 'default' ): string {
	unset( $domain );
	return $text;
}

class CacheGenStubWpdb {
	public string $options = 'wp_options';

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, ...$args ): string {
		$out = $query;
		foreach ( $args as $arg ) {
			$out = (string) preg_replace( '/%s/', "'" . (string) $arg . "'", $out, 1 );
		}
		return $out;
	}

	public function query( string $sql ): int {
		$GLOBALS['wpb_cg_sql_queries'][] = $sql;
		$deleted                         = 0;
		if ( preg_match_all( "/LIKE '([^']+)'/", $sql, $matches ) ) {
			foreach ( array_keys( $GLOBALS['wpb_cg_options'] ) as $opt_name ) {
				foreach ( $matches[1] as $like_pat ) {
					$regex = '/^';
					$len   = strlen( $like_pat );
					for ( $i = 0; $i < $len; ++$i ) {
						$ch = $like_pat[ $i ];
						if ( '\\' === $ch && $i + 1 < $len ) {
							$regex .= preg_quote( $like_pat[ ++$i ], '/' );
						} elseif ( '%' === $ch ) {
							$regex .= '.*';
						} elseif ( '_' === $ch ) {
							$regex .= '.';
						} else {
							$regex .= preg_quote( $ch, '/' );
						}
					}
					$regex .= '$/';
					if ( 1 === preg_match( $regex, $opt_name ) ) {
						unset( $GLOBALS['wpb_cg_options'][ $opt_name ] );
						++$deleted;
						break;
					}
				}
			}
		}
		return $deleted;
	}

	public function get_var( string $sql ): int {
		$GLOBALS['wpb_cg_sql_queries'][] = $sql;
		$count                           = 0;
		if ( preg_match( "/LIKE '([^']+)'/", $sql, $m ) ) {
			$prefix = rtrim( str_replace( [ '\\_', '\\%' ], [ '_', '%' ], $m[1] ), '%' );
			foreach ( array_keys( $GLOBALS['wpb_cg_options'] ) as $opt_name ) {
				if ( 0 === strpos( $opt_name, $prefix ) ) {
					++$count;
				}
			}
		}
		return $count;
	}
}

$GLOBALS['wpdb'] = new CacheGenStubWpdb();

spl_autoload_register(
	static function ( string $class ) use ( $repo_root ): void {
		$prefix = 'WPBridge\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$rel  = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) );
		$path = $repo_root . '/includes/' . $rel . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

use WPBridge\Cache\CacheManager;
use WPBridge\Cache\HealthChecker;
use WPBridge\Core\Plugin;
use WPBridge\UpdateSource\Handlers\HealthStatus;

$failures = 0;
$assert   = static function ( bool $cond, string $label ) use ( &$failures ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

// 1. Redis / Memcached persistent object cache mode: O(1) generation bump invalidates both wpbridge group and Redis transients
$cache = new CacheManager();
$assert( 1 === CacheManager::get_generation(), 'Initial cache generation defaults to 1' );
$assert( 'wpbridge_g1_pkg_alpha' === $cache->build_transient_key( 'pkg_alpha' ), 'Transient key embeds generation v1' );

$val = $cache->get_with_fallback(
	'pkg_alpha',
	static function () {
		return [ 'version' => '2.0.0' ];
	}
);
$assert( [ 'version' => '2.0.0' ] === $val, 'get_with_fallback populates cache on miss' );
$assert( [ 'version' => '2.0.0' ] === $cache->get( 'pkg_alpha' ), 'Cache hit returns stored value before flush' );
$assert( [ 'version' => '2.0.0' ] === $cache->get( 'pkg_alpha_stale' ), 'Stale fallback entry exists before flush' );
$assert( isset( $GLOBALS['wpb_cg_obj_store']['transient']['wpbridge_g1_pkg_alpha'] ), 'Redis transient group holds v1 key (not wp_options)' );

// Evict wpbridge group key to verify fallback to Redis transient group STILL gets invalidated after flush()!
unset( $GLOBALS['wpb_cg_obj_store']['wpbridge']['g1:pkg_alpha'] );
$assert( [ 'version' => '2.0.0' ] === $cache->get( 'pkg_alpha' ), 'Falls back to Redis transient group before flush' );

$GLOBALS['wpb_cg_sql_queries'] = [];
$cache->flush();

$assert( 2 === CacheManager::get_generation(), 'flush() increments wpbridge_cache_gen from 1 to 2' );
$assert( false === ( $GLOBALS['wpb_cg_autoload'][ CacheManager::CACHE_GEN_OPTION ] ?? true ), 'wpbridge_cache_gen is persisted with autoload=false' );
$assert( [] === $GLOBALS['wpb_cg_sql_queries'], 'flush() performs zero wp_options SQL LIKE scans in persistent object-cache mode' );
$assert( false === $cache->get( 'pkg_alpha' ), 'flush() immediately invalidates primary key in Redis transient group' );
$assert( false === $cache->get( 'pkg_alpha_stale' ), 'flush() immediately invalidates stale fallback key in Redis' );

// 2. Plugin::clear_all_cache() bumps generation under Redis
$cache->set( 'pkg_beta', [ 'version' => '3.1.0' ] );
$assert( [ 'version' => '3.1.0' ] === $cache->get( 'pkg_beta' ), 'pkg_beta cached at generation 2' );
Plugin::clear_all_cache();
$assert( 3 === CacheManager::get_generation(), 'Plugin::clear_all_cache() increments generation from 2 to 3' );
$assert( false === $cache->get( 'pkg_beta' ), 'Plugin::clear_all_cache() invalidates Redis cache in O(1)' );

// 3. HealthChecker::clear_all() invalidates health & cooldown in O(1) under Redis without wiping unrelated CacheManager keys
$cache->set( 'pkg_keep', [ 'version' => '4.0.0' ] );
$checker = new HealthChecker();
$checker->set_cooldown( 'mirror-1', 'HTTP 502' );
$assert( true === $checker->is_in_cooldown( 'mirror-1' ), 'mirror-1 enters cooldown before HealthChecker::clear_all()' );
$assert( $checker->get_status( 'mirror-1' ) instanceof HealthStatus, 'mirror-1 failed HealthStatus cached before clear_all()' );

$checker->clear_all();
$assert( false === $checker->is_in_cooldown( 'mirror-1' ), 'HealthChecker::clear_all() clears Redis cooldown in O(1)' );
$assert( null === $checker->get_status( 'mirror-1' ), 'HealthChecker::clear_all() clears Redis health status in O(1)' );
$assert( [ 'version' => '4.0.0' ] === $cache->get( 'pkg_keep' ), 'HealthChecker::clear_all() preserves unrelated package cache entries' );

// 4. Non-object-cache database mode: preserves prepared SQL cleanup of _transient_wpbridge_* rows
$GLOBALS['wpb_cg_ext_cache']   = false;
$GLOBALS['wpb_cg_sql_queries'] = [];
$cache->set( 'db_pkg', [ 'version' => '1.0.1' ], 600 );
$gen_before_db_flush = CacheManager::get_generation();
$assert( isset( $GLOBALS['wpb_cg_options'][ '_transient_wpbridge_g' . $gen_before_db_flush . '_db_pkg' ] ), 'DB mode writes generation-scoped _transient_wpbridge_* row to wp_options' );
$assert( 1 === ( $cache->get_stats()['transient_count'] ?? 0 ), 'get_stats() reports active DB transient count' );

$cache->flush();
$assert( $gen_before_db_flush + 1 === CacheManager::get_generation(), 'DB mode flush() increments generation' );
$assert( count( $GLOBALS['wpb_cg_sql_queries'] ) >= 2, 'DB mode flush() executes prepared DELETE SQL cleanup' );
$assert( ! isset( $GLOBALS['wpb_cg_options'][ '_transient_wpbridge_g' . $gen_before_db_flush . '_db_pkg' ] ), 'DB mode flush() deletes _transient_wpbridge_* rows from wp_options' );
$assert( false === $cache->get( 'db_pkg' ), 'DB mode cache entry is gone after flush()' );

if ( $failures > 0 ) {
	fwrite( STDERR, "FAILED: {$failures} assertion(s)\n" );
	exit( 1 );
}

echo "ALL CACHE GENERATION TESTS PASSED.\n";
