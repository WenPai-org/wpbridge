<?php
/**
 * Multisite M1 option store adapter for WPBridge (MULTISITE-STD-2026-20).
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Core;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Bridges WenPai\PluginCore\Storage\MultisiteOptionStore (M1) with WPBridge Settings.
 */
final class MultisiteStore {

	public const STORE_OPTION          = 'wpbridge_ms_store';
	public const NETWORK_ENABLE_OPTION = 'wpbridge_network_enabled';

	/** @var \WenPai\PluginCore\Storage\MultisiteOptionStore|null */
	private static $store = null;

	/** @var bool */
	private static bool $hooks_registered = false;

	/** @var bool */
	private static bool $cleanup_registered = false;

	/**
	 * Canonical default settings for WPBridge.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'debug_mode'             => false,
			'cache_ttl'              => 43200,
			'request_timeout'        => 10,
			'fallback_enabled'       => true,
			'signature_verification' => true,
			'backup_enabled'         => true,
		];
	}

	/**
	 * Map of option keys lockable via wp-config.php constants.
	 *
	 * @return array<string, string>
	 */
	public static function constant_map(): array {
		return [
			'signature_verification' => 'WPBRIDGE_SIGNATURE_VERIFICATION',
			'backup_enabled'         => 'WPBRIDGE_BACKUP_ENABLED',
			'fallback_enabled'       => 'WPBRIDGE_FALLBACK_ENABLED',
			'cache_ttl'              => 'WPBRIDGE_CACHE_TTL',
			'request_timeout'        => 'WPBRIDGE_REQUEST_TIMEOUT',
			'debug_mode'             => 'WPBRIDGE_DEBUG_MODE',
		];
	}

	/**
	 * Ensure PluginCore runtime is loaded.
	 */
	public static function ensure_core_loaded(): bool {
		if ( class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' ) ) {
			return true;
		}
		$base   = defined( 'WPBRIDGE_PATH' ) ? WPBRIDGE_PATH : dirname( __DIR__, 2 ) . '/';
		$loader = $base . 'lib/wenpai-admin-ui/core/load.php';
		if ( is_readable( $loader ) ) {
			require_once $loader;
		}
		if ( ! class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' ) && function_exists( 'wenpai_plugin_core_boot' ) ) {
			wenpai_plugin_core_boot();
		}
		return class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' );
	}

	/**
	 * Return shared MultisiteOptionStore instance (M1).
	 *
	 * @param bool $fresh Force fresh store instance.
	 * @return \WenPai\PluginCore\Storage\MultisiteOptionStore|null
	 */
	public static function store( bool $fresh = false ) {
		if ( ! self::ensure_core_loaded() ) {
			return null;
		}
		if ( $fresh || null === self::$store ) {
			self::$store = new \WenPai\PluginCore\Storage\MultisiteOptionStore(
				'wpbridge',
				self::STORE_OPTION,
				\WenPai\PluginCore\Storage\MultisiteOptionStore::MODE_NETWORK_DEFAULT_SITE_OVERRIDE,
				[
					'defaults'      => self::defaults(),
					'constant_map'  => self::constant_map(),
					'autoload'      => false,
					'lock_meta_key' => '_network_locked',
				]
			);
		}
		return self::$store;
	}

	/**
	 * Register subsite tamper guard and deleted-site cleanup hooks.
	 */
	public static function init(): void {
		if ( ! self::$hooks_registered && function_exists( 'add_filter' ) ) {
			add_filter( 'pre_update_option_' . Settings::OPTION_SETTINGS, [ __CLASS__, 'enforce_subsite_save' ], 10, 2 );
			self::$hooks_registered = true;
		}
		self::register_cleanup_hook();
	}

	/**
	 * Register `wp_delete_site` cleanup hook.
	 */
	public static function register_cleanup_hook(): void {
		if ( self::$cleanup_registered ) {
			return;
		}
		$store = self::store();
		if ( null !== $store ) {
			$store->register_site_delete_cleanup( [ __CLASS__, 'cleanup_deleted_site_extras' ] );
			self::$cleanup_registered = true;
		}
	}

	/**
	 * Reset static state for isolated unit tests.
	 */
	public static function reset_for_tests(): void {
		self::$store              = null;
		self::$hooks_registered   = false;
		self::$cleanup_registered = false;
	}

	/**
	 * Remove per-site options when a subsite is deleted.
	 *
	 * @param int|object $blog_id Blog ID or WP_Site.
	 */
	public static function cleanup_deleted_site_extras( $blog_id ): void {
		$bid = is_object( $blog_id ) && isset( $blog_id->blog_id ) ? (int) $blog_id->blog_id : (int) $blog_id;
		if ( $bid <= 0 ) {
			return;
		}
		$keys = [
			Settings::OPTION_SETTINGS,
			Settings::OPTION_SOURCES,
			Settings::OPTION_AI_SETTINGS,
			'wpbridge_source_registry',
			'wpbridge_version_locks',
			'wpbridge_logs',
			self::STORE_OPTION,
			'wpbridge_telemetry_opt_in',
			'wenpai_eco_services_wpbridge',
			'_wpbridge_demo_backup',
			'_wpbridge_demo_state',
			'_wpbridge_demo_seeded_at',
		];
		if ( class_exists( '\WenPai\PluginCore\Storage\OptionMergeHelper' ) ) {
			\WenPai\PluginCore\Storage\OptionMergeHelper::delete_site_options_for_blog( $bid, $keys );
		} elseif ( function_exists( 'delete_blog_option' ) ) {
			foreach ( $keys as $k ) {
				delete_blog_option( $bid, $k );
			}
		}
	}

	/**
	 * Whether Multisite network defaults are active.
	 */
	public static function is_network_enabled(): bool {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) || ! function_exists( 'get_site_option' ) ) {
			return false;
		}
		$flag = get_site_option( self::NETWORK_ENABLE_OPTION, null );
		if ( null !== $flag && false !== $flag ) {
			return (bool) $flag && '0' !== (string) $flag;
		}
		$store = self::store();
		$raw   = null !== $store ? $store->read_raw( true ) : [];
		unset( $raw['_network_locked'] );
		return ! empty( $raw );
	}

	/**
	 * Whether subsite menu hide policy is checked on the network.
	 */
	public static function is_subsite_menu_hidden(): bool {
		$store = self::store();
		if ( null !== $store ) {
			return $store->is_subsite_menu_hidden();
		}
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) || ! function_exists( 'get_site_option' ) ) {
			return false;
		}
		return (bool) get_site_option( 'wenpai_core_hide_subsite_menu_wpbridge', false );
	}

	/**
	 * Whether the WPBridge menu should be hidden for the current subsite user.
	 */
	public static function should_hide_menu_for_current_site(): bool {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return false;
		}
		$store = self::store();
		return null !== $store && $store->should_hide_subsite_menu();
	}

	/**
	 * Persist subsite menu visibility flag.
	 */
	public static function set_subsite_menu_hidden( bool $hidden ): bool {
		$store = self::store();
		return null !== $store && $store->set_subsite_menu_hidden( $hidden );
	}

	/**
	 * Return network-locked setting keys.
	 *
	 * @return string[]
	 */
	public static function get_locked_keys(): array {
		if ( ! self::is_network_enabled() ) {
			return [];
		}
		$all_keys = array_keys( self::defaults() );
		$store    = self::store();
		$net_raw  = null !== $store ? $store->read_raw( true ) : [];
		if ( isset( $net_raw['_network_locked'] ) && is_array( $net_raw['_network_locked'] ) ) {
			if ( in_array( '*', $net_raw['_network_locked'], true ) ) {
				return $all_keys;
			}
			return array_values( array_intersect( $all_keys, array_map( 'strval', $net_raw['_network_locked'] ) ) );
		}
		return [];
	}

	/**
	 * Update network-locked setting keys.
	 *
	 * @param string[] $keys Keys to lock across subsites.
	 */
	public static function set_locked_keys( array $keys ): bool {
		$all_keys = array_keys( self::defaults() );
		$clean    = array_values( array_unique( array_intersect( $all_keys, array_map( 'strval', $keys ) ) ) );
		$store    = self::store();
		return null !== $store && $store->set_network_locked_keys( $clean );
	}

	/**
	 * Check whether a setting key is locked by constant or network policy.
	 */
	public static function is_key_locked( string $key ): bool {
		$consts = self::constant_map();
		if ( isset( $consts[ $key ] ) && defined( $consts[ $key ] ) ) {
			return true;
		}
		return in_array( $key, self::get_locked_keys(), true );
	}

	/**
	 * Sanitize settings array against canonical types and bounds.
	 *
	 * @param array<string, mixed> $raw Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( array $raw ): array {
		$valid_ttls = [ 3600, 21600, 43200, 86400 ];
		$ttl        = isset( $raw['cache_ttl'] ) ? (int) $raw['cache_ttl'] : 43200;
		if ( ! in_array( $ttl, $valid_ttls, true ) ) {
			$ttl = 43200;
		}
		$timeout = isset( $raw['request_timeout'] ) ? max( 5, min( 60, (int) $raw['request_timeout'] ) ) : 10;
		return [
			'signature_verification' => ! empty( $raw['signature_verification'] ),
			'backup_enabled'         => ! empty( $raw['backup_enabled'] ),
			'fallback_enabled'       => array_key_exists( 'fallback_enabled', $raw ) ? ! empty( $raw['fallback_enabled'] ) : true,
			'cache_ttl'              => $ttl,
			'request_timeout'        => $timeout,
			'debug_mode'             => ! empty( $raw['debug_mode'] ),
		];
	}

	/**
	 * Read network-level default settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function read_network_values(): array {
		$defaults = self::defaults();
		$store    = self::store();
		$raw      = null !== $store ? $store->read_raw( true ) : [];
		unset( $raw['_network_locked'] );
		return array_merge( $defaults, array_intersect_key( $raw, $defaults ) );
	}

	/**
	 * Save network-level default settings.
	 *
	 * @param array<string, mixed> $raw     Submitted network values.
	 * @param bool                 $enabled Whether network inheritance is enabled.
	 */
	public static function save_network_values( array $raw, bool $enabled = true ): bool {
		if ( function_exists( 'update_site_option' ) ) {
			update_site_option( self::NETWORK_ENABLE_OPTION, $enabled ? 1 : 0 );
		}
		$current   = self::read_network_values();
		$sanitized = self::sanitize_settings( array_merge( $current, $raw ) );
		$store     = self::store();
		return null !== $store && $store->save( $sanitized, true );
	}

	/**
	 * Resolve effective settings across defaults, network defaults, site overrides, locks, and constants.
	 *
	 * @param array<string, mixed> $local_stored Per-site stored settings.
	 * @return array<string, mixed>
	 */
	public static function resolve_effective_settings( array $local_stored ): array {
		$defaults = self::defaults();
		$out      = array_merge( $defaults, $local_stored );

		if ( self::is_network_enabled() ) {
			$store   = self::store();
			$net_raw = null !== $store ? $store->read_raw( true ) : [];
			unset( $net_raw['_network_locked'] );
			$net_vals = array_intersect_key( $net_raw, $defaults );
			$locked   = self::get_locked_keys();

			$out = array_merge( $defaults, $net_vals );
			foreach ( $local_stored as $k => $v ) {
				if ( in_array( (string) $k, $locked, true ) ) {
					continue;
				}
				$out[ $k ] = $v;
			}
		}

		foreach ( self::constant_map() as $opt_k => $const_name ) {
			if ( defined( $const_name ) ) {
				$out[ $opt_k ] = constant( $const_name );
			}
		}

		return $out;
	}

	/**
	 * Server-side tamper protection preventing subsites from overwriting locked keys.
	 *
	 * @param mixed $new_value Candidate new option value.
	 * @param mixed $old_value Existing option value.
	 * @return mixed
	 */
	public static function enforce_subsite_save( $new_value, $old_value ) {
		if ( class_exists( '\WPBridge\Demo\DemoFixtures', false ) && \WPBridge\Demo\DemoFixtures::is_restoring() ) {
			return $new_value;
		}
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return $new_value;
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return $new_value;
		}
		if ( ! is_array( $new_value ) ) {
			return $new_value;
		}
		$old_arr = is_array( $old_value ) ? $old_value : [];
		$net_raw = self::is_network_enabled() && null !== self::store() ? self::store()->read_raw( true ) : [];
		foreach ( array_keys( $new_value ) as $k ) {
			$k_str = (string) $k;
			if ( self::is_key_locked( $k_str ) ) {
				if ( array_key_exists( $k_str, $old_arr ) ) {
					$new_value[ $k_str ] = $old_arr[ $k_str ];
				} elseif ( array_key_exists( $k_str, $net_raw ) ) {
					$new_value[ $k_str ] = $net_raw[ $k_str ];
				} else {
					unset( $new_value[ $k_str ] );
				}
			}
		}
		$store = self::store();
		if ( null !== $store ) {
			$store->save( array_intersect_key( $new_value, self::defaults() ), false );
		}
		return $new_value;
	}
}
