<?php
/**
 * Standard Demo-Data Fixture Pack engine for WPBridge (DEMO-STD-2026-21).
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Demo;

use WPBridge\Core\MultisiteStore;
use WPBridge\Core\Settings;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Offline synthetic demo seeder and snapshot restorer.
 */
final class DemoFixtures {

	public const BACKUP_OPTION    = '_wpbridge_demo_backup';
	public const STATE_OPTION     = '_wpbridge_demo_state';
	public const SEEDED_AT_OPTION = '_wpbridge_demo_seeded_at';

	/** @var bool */
	private static bool $restoring = false;

	/**
	 * Whether a demo snapshot restore is currently running.
	 */
	public static function is_restoring(): bool {
		return self::$restoring;
	}

	/**
	 * Site options snapshotted before seeding.
	 *
	 * @return string[]
	 */
	private static function site_option_keys(): array {
		return [
			Settings::OPTION_SETTINGS,
			Settings::OPTION_SOURCES,
			'wpbridge_version_locks',
			'wpbridge_logs',
			MultisiteStore::STORE_OPTION,
		];
	}

	/**
	 * Network options snapshotted before seeding.
	 *
	 * @return string[]
	 */
	private static function network_option_keys(): array {
		return [
			MultisiteStore::STORE_OPTION,
			MultisiteStore::NETWORK_ENABLE_OPTION,
			'wenpai_core_hide_subsite_menu_wpbridge',
		];
	}

	/**
	 * Detect current WordPress environment type.
	 */
	public static function environment_type(): string {
		if ( defined( 'WPBRIDGE_DEMO_ENV_OVERRIDE' ) && is_string( WPBRIDGE_DEMO_ENV_OVERRIDE ) ) {
			return WPBRIDGE_DEMO_ENV_OVERRIDE;
		}
		if ( function_exists( 'wp_get_environment_type' ) ) {
			return (string) wp_get_environment_type();
		}
		return 'production';
	}

	/**
	 * Seed synthetic demo fixtures for a target state.
	 *
	 * @return array<string, mixed>
	 */
	public static function seed( string $state = 'demo', bool $allow_prod = false ): array {
		$state = strtolower( trim( $state ) );
		if ( ! in_array( $state, DemoCatalog::states(), true ) ) {
			return [
				'ok'      => false,
				'code'    => 'invalid_state',
				'message' => sprintf( '不支持的演示状态：%s（可选：empty, demo, error, multisite）。', $state ),
			];
		}

		$env = self::environment_type();
		if ( 'production' === $env && ! $allow_prod ) {
			return [
				'ok'          => false,
				'code'        => 'production_refused',
				'environment' => $env,
				'message'     => '当前环境为 production，默认拒绝写入演示数据；如确需执行请显式传入 --allow-prod。',
			];
		}

		self::ensure_backup_snapshot();
		$preset = DemoCatalog::preset( $state );

		self::$restoring = true;
		try {
			if ( is_array( $preset['network'] ) ) {
				MultisiteStore::save_network_values( $preset['network']['values'], ! empty( $preset['network']['enabled'] ) );
				MultisiteStore::set_locked_keys( $preset['network']['locked'] );
				MultisiteStore::set_subsite_menu_hidden( ! empty( $preset['network']['hide_menu'] ) );
			}

			update_option( Settings::OPTION_SETTINGS, $preset['settings'], false );
			update_option( Settings::OPTION_SOURCES, $preset['sources'], false );
			update_option( 'wpbridge_version_locks', $preset['locks'], false );
			update_option( 'wpbridge_logs', $preset['logs'], false );

			if ( function_exists( 'set_transient' ) && function_exists( 'delete_transient' ) ) {
				delete_transient( 'wpbridge_health_wenpai-open' );
				foreach ( $preset['health'] as $sid => $hrow ) {
					set_transient( 'wpbridge_health_' . (string) $sid, $hrow, 3600 );
				}
			}

			$now = time();
			update_option( self::STATE_OPTION, $state, false );
			update_option( self::SEEDED_AT_OPTION, $now, false );
		} finally {
			self::$restoring = false;
		}

		return [
			'ok'          => true,
			'state'       => $state,
			'environment' => $env,
			'seeded_at'   => $now,
			'message'     => sprintf( '文派云桥演示数据已注入（state=%s）。', $state ), // wenpai-lint-disable-line copy-hard-bans
		];
	}

	/**
	 * Capture idempotent pre-seed backup snapshot once.
	 */
	private static function ensure_backup_snapshot(): void {
		$existing = get_option( self::BACKUP_OPTION, null );
		if ( is_array( $existing ) && isset( $existing['captured_at'] ) ) {
			return;
		}
		$sentinel = '__wpbridge_demo_absent__';
		$site     = [];
		foreach ( self::site_option_keys() as $k ) {
			$val        = get_option( $k, $sentinel );
			$site[ $k ] = ( $sentinel === $val ) ? [ 'exists' => false, 'value' => null ] : [ 'exists' => true, 'value' => $val ];
		}
		$network = [];
		if ( function_exists( 'get_site_option' ) ) {
			foreach ( self::network_option_keys() as $nk ) {
				$nval           = get_site_option( $nk, $sentinel );
				$network[ $nk ] = ( $sentinel === $nval ) ? [ 'exists' => false, 'value' => null ] : [ 'exists' => true, 'value' => $nval ];
			}
		}
		$health = function_exists( 'get_transient' ) ? get_transient( 'wpbridge_health_wenpai-open' ) : false;
		update_option(
			self::BACKUP_OPTION,
			[
				'captured_at' => time(),
				'site'        => $site,
				'network'     => $network,
				'health'      => false !== $health ? [ 'exists' => true, 'value' => $health ] : [ 'exists' => false, 'value' => null ],
			],
			false
		);
	}

	/**
	 * Restore pre-demo options and remove all `_wpbridge_demo_*` keys.
	 *
	 * @return array<string, mixed>
	 */
	public static function reset(): array {
		$backup = get_option( self::BACKUP_OPTION, null );
		if ( ! is_array( $backup ) ) {
			delete_option( self::STATE_OPTION );
			delete_option( self::SEEDED_AT_OPTION );
			delete_option( self::BACKUP_OPTION );
			return [
				'ok'       => true,
				'restored' => false,
				'message'  => '未检测到演示快照，已清理残留标记。',
			];
		}

		self::$restoring = true;
		try {
			if ( isset( $backup['network'] ) && is_array( $backup['network'] ) && function_exists( 'update_site_option' ) && function_exists( 'delete_site_option' ) ) {
				foreach ( $backup['network'] as $nk => $entry ) {
					if ( ! empty( $entry['exists'] ) ) {
						update_site_option( (string) $nk, $entry['value'] );
					} else {
						delete_site_option( (string) $nk );
					}
				}
			}
			if ( isset( $backup['site'] ) && is_array( $backup['site'] ) ) {
				foreach ( $backup['site'] as $k => $entry ) {
					if ( ! empty( $entry['exists'] ) ) {
						update_option( (string) $k, $entry['value'], false );
					} else {
						delete_option( (string) $k );
					}
				}
			}
			if ( function_exists( 'set_transient' ) && function_exists( 'delete_transient' ) && isset( $backup['health'] ) ) {
				if ( ! empty( $backup['health']['exists'] ) ) {
					set_transient( 'wpbridge_health_wenpai-open', $backup['health']['value'], 3600 );
				} else {
					delete_transient( 'wpbridge_health_wenpai-open' );
				}
			}
		} finally {
			self::$restoring = false;
		}

		delete_option( self::STATE_OPTION );
		delete_option( self::SEEDED_AT_OPTION );
		delete_option( self::BACKUP_OPTION );
		MultisiteStore::reset_for_tests();

		return [
			'ok'       => true,
			'restored' => true,
			'message'  => '文派云桥已恢复至演示前配置，演示快照已完全清理。', // wenpai-lint-disable-line copy-hard-bans
		];
	}

	/**
	 * Inspect current demo fixture status.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$backup = get_option( self::BACKUP_OPTION, null );
		$state  = (string) get_option( self::STATE_OPTION, '' );
		$seeded = (int) get_option( self::SEEDED_AT_OPTION, 0 );
		return [
			'active'      => is_array( $backup ) && '' !== $state,
			'state'       => '' !== $state ? $state : 'none',
			'seeded_at'   => $seeded,
			'has_backup'  => is_array( $backup ),
			'environment' => self::environment_type(),
		];
	}
}
