<?php
/**
 * 文派生态联动集成（白标显示、站点诊断汇总与文派叶子服务状态上报）
 *
 * @package WPBridge
 * @since   1.3.0
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Commercial\BridgeManager;
use WPBridge\Core\BackupManager;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Core\VersionLock;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 提供文派套件统一钩子：
 * - `wenpai_site_diagnostics` / `wenpai_admin_ui_site_diagnostics`
 * - `wpcy_service_status`（键名 `wporg`）
 * - `wenpai_plugin_display` 白标元信息读取
 */
final class SuiteIntegration {

	/**
	 * 是否已注册钩子。
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * 幂等注册生态联动钩子。
	 */
	public static function init(): void {
		if ( self::$initialized || ! function_exists( 'add_filter' ) ) {
			return;
		}

		add_filter( 'wenpai_site_diagnostics', [ __CLASS__, 'filter_site_diagnostics' ], 15 );
		add_filter( 'wenpai_admin_ui_site_diagnostics', [ __CLASS__, 'filter_site_diagnostics' ], 15 );
		add_filter( 'wpcy_service_status', [ __CLASS__, 'filter_service_status' ], 15, 2 );
		add_filter( 'wpbridge_site_summary', [ __CLASS__, 'filter_site_summary' ] );

		self::$initialized = true;
	}

	/**
	 * 检测站点是否已安装并启用文派叶子（WPCY）。
	 * FAIR 联邦源接管 WordPress.org 官方源链路，需与文派叶子联动后才允许开启。
	 */
	public static function is_wpcy_active(): bool {
		$detected = defined( 'WPCY_VERSION' )
			|| defined( 'CHINA_YES_VERSION' )
			|| class_exists( 'WenPai\\ChinaYes\\Plugin', false )
			|| class_exists( 'WP_China_Yes', false );

		if ( class_exists( '\\Wenpai_Admin_UI', false ) && method_exists( '\\Wenpai_Admin_UI', 'is_required_plugin_active' ) ) {
			$kit_active     = \Wenpai_Admin_UI::is_required_plugin_active( 'wp-china-yes' );
			$has_kit_filter = function_exists( 'has_filter' )
				&& ( false !== has_filter( 'wenpai_is_wp-china-yes_active' ) || false !== has_filter( 'wenpai_is_wp_china_yes_active' ) );
			$active         = $has_kit_filter ? $kit_active : ( $detected || $kit_active );
		} else {
			$active = $detected;
		}

		return function_exists( 'apply_filters' )
			? (bool) apply_filters( 'wpbridge_is_wpcy_active', $active )
			: $active;
	}

	/**
	 * 检测站点是否已安装并启用文派小蜜蜂（WPBee）。
	 */
	public static function is_wpbee_active(): bool {
		$active = defined( 'WPBEE_VERSION' )
			|| defined( 'WPBEE_CONNECT_VERSION' )
			|| class_exists( 'WPBee_Connect_Admin', false );

		if ( ! $active && function_exists( 'get_option' ) ) {
			$plugins = get_option( 'active_plugins', [] );
			if ( is_array( $plugins ) ) {
				foreach ( [ 'wpbee/wpbee.php', 'wpbee-connect/wpbee-connect.php' ] as $file ) {
					if ( in_array( $file, $plugins, true ) ) {
						$active = true;
						break;
					}
				}
			}
		}

		return function_exists( 'apply_filters' )
			? (bool) apply_filters( 'wpbridge_is_wpbee_active', $active )
			: $active;
	}

	/**
	 * 解析文派小蜜蜂后台入口地址（优先走 Wenpai_Admin_Menu 套件路由）。
	 */
	public static function wpbee_settings_url(): string {
		if ( class_exists( '\\Wenpai_Admin_Menu', false ) ) {
			if ( method_exists( '\\Wenpai_Admin_Menu', 'plugin_url' ) && function_exists( 'admin_url' ) && function_exists( 'add_query_arg' ) ) {
				$url = (string) \Wenpai_Admin_Menu::plugin_url( 'wpbee' );
				if ( '' !== $url ) {
					return $url;
				}
			}
			if ( method_exists( '\\Wenpai_Admin_Menu', 'url' ) ) {
				$direct = (string) \Wenpai_Admin_Menu::url( 'wpbee' );
				if ( '' !== $direct ) {
					return $direct;
				}
			}
		}
		$fallback = 'admin' . '.php?page=wpbee';
		return function_exists( 'admin_url' ) ? (string) admin_url( $fallback ) : $fallback;
	}

	/**
	 * 供文派小蜜蜂（WPBee）等多站运维插件读取只读摘要（锁定数、快照数、更新源状态，不含任何密钥）。
	 *
	 * @param mixed $summary 现有摘要数组。
	 * @return array<string, mixed>
	 */
	public static function filter_site_summary( $summary = [] ): array {
		$base         = is_array( $summary ) ? $summary : [];
		$snapshot     = self::collect_channel_snapshot();
		$locked_count = 0;
		$backup_count = 0;

		try {
			if ( class_exists( VersionLock::class ) ) {
				$locks        = VersionLock::get_instance()->get_all();
				$locked_count = is_array( $locks ) ? count( $locks ) : 0;
			}
			if ( class_exists( BackupManager::class ) ) {
				foreach ( BackupManager::get_instance()->get_all() as $list ) {
					if ( is_array( $list ) ) {
						$backup_count += count( $list );
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return array_merge(
			$base,
			[
				'version'         => $snapshot['version'],
				'state'           => $snapshot['state'],
				'enabled_sources' => $snapshot['enabled_sources'],
				'vendor_count'    => $snapshot['vendor_count'],
				'locked_count'    => $locked_count,
				'backup_count'    => $backup_count,
				'wpcy_active'     => self::is_wpcy_active(),
				'summary'         => $snapshot['summary'],
			]
		);
	}

	/**
	 * 重置初始化状态（仅供单元测试使用）。
	 *
	 * @internal
	 */
	public static function reset_for_tests(): void {
		self::$initialized = false;
	}

	/**
	 * 读取白标后的品牌与链接元信息（遵循 `wenpai_plugin_display` 契约）。
	 *
	 * @return array<string, mixed>
	 */
	public static function display(): array {
		$defaults = [
			'brand'        => __( '文派云桥', 'wpbridge' ), // wenpai-lint-disable-line copy-hard-bans
			'plugin_name'  => 'WPBridge',
			'menu_label'   => '',
			'homepage_url' => 'https://wpcy.com/bridge',
			'help_url'     => '',
			'docs_url'     => 'https://wpcy.com/document',
			'feedback_url' => 'https://meta.cyberforums.com/new-topic?category_id=2&tags=wpbridge',
			'icon_style'   => 'brand',
			'logo_url'     => '',
			'hide_logo'    => false,
			'whitelabel'   => false,
			'hide_links'   => null,
		];
		$filtered = function_exists( 'apply_filters' )
			? apply_filters( 'wenpai_plugin_display', $defaults, 'wpbridge' ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 套件级白标显示契约。
			: $defaults;
		$filtered = is_array( $filtered ) ? $filtered : $defaults;

		$str = static fn( string $k, string $fb = '' ): string => isset( $filtered[ $k ] ) && is_string( $filtered[ $k ] ) ? trim( $filtered[ $k ] ) : $fb;
		$brand       = '' !== $str( 'brand' ) ? $str( 'brand' ) : $defaults['brand'];
		$plugin_name = '' !== $str( 'plugin_name' ) ? $str( 'plugin_name' ) : $defaults['plugin_name'];
		$const_wl    = defined( 'WPCY_WHITELABEL' ) && (bool) constant( 'WPCY_WHITELABEL' );
		$const_hide  = defined( 'WPCY_WHITELABEL_HIDE_LINKS' ) && (bool) constant( 'WPCY_WHITELABEL_HIDE_LINKS' );
		$whitelabel  = ! empty( $filtered['whitelabel'] ) || $const_wl || $brand !== $defaults['brand'] || ! empty( $filtered['hide_links'] ) || $const_hide;
		if ( $whitelabel && $brand === $defaults['brand'] ) {
			$brand = __( '更新中心', 'wpbridge' );
		}
		$hide_links  = ( array_key_exists( 'hide_links', $filtered ) && null !== $filtered['hide_links'] )
			? ( (bool) $filtered['hide_links'] || $const_hide )
			: ( $whitelabel || $const_hide );

		$homepage_url = $str( 'homepage_url', $defaults['homepage_url'] );
		$docs_url     = $str( 'docs_url', $defaults['docs_url'] );
		$feedback_url = $str( 'feedback_url', $defaults['feedback_url'] );
		if ( $whitelabel && $hide_links ) {
			$homepage_url = $homepage_url === $defaults['homepage_url'] ? '' : $homepage_url;
			$docs_url     = $docs_url === $defaults['docs_url'] ? '' : $docs_url;
			$feedback_url = $feedback_url === $defaults['feedback_url'] ? '' : $feedback_url;
		}

		return [
			'brand'        => $brand,
			'plugin_name'  => $plugin_name,
			'menu_label'   => $str( 'menu_label' ),
			'homepage_url' => $homepage_url,
			'help_url'     => $str( 'help_url' ),
			'docs_url'     => $docs_url,
			'feedback_url' => $feedback_url,
			'icon_style'   => 'font' === strtolower( $str( 'icon_style', 'brand' ) ) ? 'font' : 'brand',
			'logo_url'     => $str( 'logo_url' ),
			'hide_logo'    => ! empty( $filtered['hide_logo'] ) || ( defined( 'WPCY_WHITELABEL_HIDE_LOGO' ) && (bool) constant( 'WPCY_WHITELABEL_HIDE_LOGO' ) ),
			'whitelabel'   => $whitelabel,
			'hide_links'   => $hide_links,
		];
	}

	/**
	 * 汇总当前更新源与通道状态（仅含脱敏统计，绝不含任何密钥或令牌）。
	 *
	 * @return array{
	 *     version: string,
	 *     total_sources: int,
	 *     enabled_sources: int,
	 *     healthy_sources: int,
	 *     degraded_sources: int,
	 *     failed_sources: int,
	 *     vendor_count: int,
	 *     core_channel: string,
	 *     state: string,
	 *     summary: string
	 * }
	 */
	public static function collect_channel_snapshot(): array {
		$version          = defined( 'WPBRIDGE_VERSION' ) ? (string) WPBRIDGE_VERSION : '1.4.0';
		$total_sources    = 0;
		$enabled_sources  = 0;
		$healthy_sources  = 0;
		$degraded_sources = 0;
		$failed_sources   = 0;
		$vendor_count     = 0;

		try {
			$settings_obj   = new Settings();
			$source_manager = new SourceManager( $settings_obj );
			$sources        = $source_manager->get_all();
			$seen_ids       = [];

			foreach ( $sources as $source ) {
				$sid = (string) ( $source->id ?? '' );
				if ( '' !== $sid ) {
					$seen_ids[ $sid ] = true;
				}
				++$total_sources;
				if ( ! empty( $source->enabled ) ) {
					++$enabled_sources;
					if ( function_exists( 'get_transient' ) && '' !== $sid ) {
						$cached = get_transient( 'wpbridge_health_' . $sid );
						if ( is_array( $cached ) && isset( $cached['status'] ) ) {
							if ( 'healthy' === $cached['status'] ) {
								++$healthy_sources;
							} elseif ( 'degraded' === $cached['status'] ) {
								++$degraded_sources;
							} elseif ( 'failed' === $cached['status'] ) {
								++$failed_sources;
							}
						}
					}
				}
			}

			$has_registry_vendor = false;
			try {
				$registry_all = ( new SourceRegistry() )->get_all();
				foreach ( $registry_all as $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$skey = (string) ( $entry['source_key'] ?? '' );
					if ( ( $entry['type'] ?? '' ) === SourceRegistry::TYPE_VENDOR ) {
						$has_registry_vendor = true;
						$vendor_enabled      = ! empty( $entry['enabled'] );
						if ( $vendor_enabled ) {
							++$vendor_count;
						}
						if ( '' === $skey || ! isset( $seen_ids[ $skey ] ) ) {
							++$total_sources;
							if ( $vendor_enabled ) {
								++$enabled_sources;
							}
						}
					}
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}

			if ( ! $has_registry_vendor && 0 === $vendor_count && class_exists( BridgeManager::class ) && class_exists( RemoteConfig::class ) ) {
				try {
					$bridge_manager = new BridgeManager( $settings_obj, RemoteConfig::get_instance() );
					$vendor_count   = count( $bridge_manager->get_vendor_manager()->get_vendors( true ) );
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		if ( 0 === $total_sources ) {
			// 文派开源更新源为核心必选通道，未写入自定义源表时仍默认生效。
			$total_sources   = 1;
			$enabled_sources = 1;
		}

		if ( 0 === $enabled_sources ) {
			$state        = 'warn';
			$channel_text = __( '未启用更新源', 'wpbridge' );
		} elseif ( $failed_sources > 0 && $failed_sources >= $enabled_sources ) {
			$state        = 'bad';
			$channel_text = sprintf(
				/* translators: %d: failed source count */
				__( '%d 个更新源连接失败', 'wpbridge' ),
				$failed_sources
			);
		} elseif ( $failed_sources > 0 || $degraded_sources > 0 ) {
			$state        = 'warn';
			$channel_text = sprintf(
				/* translators: 1: enabled source count, 2: abnormal source count */
				__( '%1$d 个更新源已启用 · %2$d 项异常', 'wpbridge' ),
				$enabled_sources,
				$failed_sources + $degraded_sources
			);
		} else {
			$state        = 'ok';
			$channel_text = sprintf(
				/* translators: 1: enabled source count, 2: total source count */
				__( '%1$d/%2$d 个更新源已启用 · 通道正常', 'wpbridge' ),
				$enabled_sources,
				$total_sources
			);
		}

		$parts = [ $channel_text ];
		if ( $vendor_count > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: connected commercial mall count */
				__( '%d 个商业商城已连接', 'wpbridge' ),
				$vendor_count
			);
		}

		$display = self::display();

		return [
			'version'          => $version,
			'total_sources'    => $total_sources,
			'enabled_sources'  => $enabled_sources,
			'healthy_sources'  => $healthy_sources,
			'degraded_sources' => $degraded_sources,
			'failed_sources'   => $failed_sources,
			'vendor_count'     => $vendor_count,
			'core_channel'     => ! empty( $display['whitelabel'] ) ? '' : 'updates.wenpai.net',
			'state'            => $state,
			'summary'          => implode( ' · ', $parts ),
		];
	}

	/**
	 * 过滤 `wenpai_site_diagnostics` 与 `wenpai_admin_ui_site_diagnostics`：
	 * 向文派叶子帮助页提供 WPBridge 版本与更新源通道状态（不含任何密钥）。
	 *
	 * @param mixed $entries 现有诊断条目数组。
	 * @return array<string|int, mixed>
	 */
	public static function filter_site_diagnostics( $entries ): array {
		if ( ! is_array( $entries ) ) {
			$entries = [];
		}
		$ms_meta = isset( $entries['wpbridge']['multisite'] ) && is_array( $entries['wpbridge']['multisite'] ) ? $entries['wpbridge']['multisite'] : null;

		$snapshot = self::collect_channel_snapshot();
		$display  = self::display();

		$entries['wpbridge'] = [
			'slug'        => 'wpbridge',
			'label'       => $display['brand'],
			'plugin_name' => ! empty( $display['whitelabel'] ) ? $display['brand'] : $display['plugin_name'],
			'version'     => $snapshot['version'],
			'summary'     => $snapshot['summary'],
		];
		if ( null !== $ms_meta ) {
			$entries['wpbridge']['multisite'] = $ms_meta;
		}

		return $entries;
	}

	/**
	 * 过滤 `wpcy_service_status`：填充键名 `wporg`，向文派叶子服务页提供实时状态与后台直达链接。
	 *
	 * @param mixed $status   现有服务状态表。
	 * @param mixed $settings 文派叶子设置快照（可选）。
	 * @return array<string, array<string, string>>
	 */
	public static function filter_service_status( $status, $settings = [] ): array {
		unset( $settings );
		if ( ! is_array( $status ) ) {
			$status = [];
		}

		$snapshot = self::collect_channel_snapshot();

		if ( 'bad' === $snapshot['state'] ) {
			$pill         = __( '异常', 'wpbridge' );
			$action_label = __( '查看诊断', 'wpbridge' );
			$action_url   = AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] );
		} elseif ( 'warn' === $snapshot['state'] ) {
			$pill         = 0 === $snapshot['enabled_sources'] ? __( '待配置', 'wpbridge' ) : __( '降级', 'wpbridge' );
			$action_label = __( '管理更新源', 'wpbridge' );
			$action_url   = AdminPage::page_url( [ 'tab' => 'sources' ] );
		} else {
			$pill         = __( '运行中', 'wpbridge' );
			$action_label = __( '管理更新源', 'wpbridge' );
			$action_url   = AdminPage::page_url( [ 'tab' => 'sources' ] );
		}

		$status['wporg'] = [
			'summary'      => $snapshot['summary'],
			'pill'         => $pill,
			'state'        => $snapshot['state'],
			'action_label' => $action_label,
			'action_url'   => $action_url,
		];

		return $status;
	}
}
