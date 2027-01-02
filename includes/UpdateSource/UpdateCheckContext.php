<?php
/**
 * 更新检查执行上下文判别与异步调度辅助类
 *
 * 区分 WP-Cron 后台任务、用户显式手动检查更新（如 force-check=1 / update-core.php /
 * wp_ajax_update-plugin / wp_ajax_wpbridge_check_updates）与常规后台页面 admin_init 渲染路径，
 * 确保常规后台请求零同步外部 HTTP 阻塞、非 Cron 请求零同步连续重试。
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Cache\CacheManager;
use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\UpdateSource\Handlers\UpdateInfo;

// 防止直接访问.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新检查上下文判别器
 */
class UpdateCheckContext {

	/**
	 * 当前是否正在执行 WPBridge 自身调度的异步刷新回调
	 *
	 * @var bool
	 */
	private static bool $running_async_refresh = false;

	/**
	 * 允许触发同步外部更新查询的显式 AJAX 动作白名单
	 *
	 * @var string[]
	 */
	const EXPLICIT_AJAX_ACTIONS = [
		'update-plugin',
		'update-theme',
		'wpbridge_check_updates',
	];

	/**
	 * 允许在 update.php 触发同步更新查询的升级动作白名单
	 *
	 * @var string[]
	 */
	const EXPLICIT_UPGRADE_ACTIONS = [
		'upgrade-plugin',
		'update-selected',
		'upgrade-theme',
		'update-selected-themes',
		'do-plugin-upgrade',
		'do-theme-upgrade',
	];

	/**
	 * 在异步刷新上下文中运行回调
	 *
	 * @param callable $callback 刷新回调.
	 * @return mixed
	 */
	public static function run_in_async_refresh( callable $callback ) {
		$previous                    = self::$running_async_refresh;
		self::$running_async_refresh = true;
		try {
			return $callback();
		} finally {
			self::$running_async_refresh = $previous;
		}
	}

	/**
	 * 当前是否处于 WP-Cron 或异步后台刷新上下文
	 *
	 * @return bool
	 */
	public static function is_cron_context(): bool {
		if ( self::$running_async_refresh ) {
			return true;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}
		return defined( 'DOING_CRON' ) && (bool) constant( 'DOING_CRON' );
	}

	/**
	 * 请求中是否携带显式 force-check=1 参数
	 *
	 * @return bool
	 */
	public static function has_force_check_flag(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只读路由提示：紧随下方即执行 wp_unslash + sanitize_text_field（保留非 WP 单测兼容）.
		$raw = $_GET['force-check'] ?? $_POST['force-check'] ?? '';
		if ( ! is_scalar( $raw ) ) {
			return false;
		}
		$flag = trim( (string) $raw );
		if ( function_exists( 'wp_unslash' ) ) {
			$flag = (string) wp_unslash( $flag );
		}
		if ( function_exists( 'sanitize_text_field' ) ) {
			$flag = sanitize_text_field( $flag );
		}
		return '' !== $flag && '0' !== $flag;
	}

	/**
	 * 当前是否为显式手动「检查更新 / 立即更新」请求
	 *
	 * @return bool
	 */
	public static function is_explicit_manual_update_request(): bool {
		if ( self::has_force_check_flag() ) {
			return true;
		}

		$script = self::current_script_basename();
		if ( 'update-core.php' === $script || self::is_doing_hook( 'load-update-core.php' ) || self::is_doing_hook( 'core_upgrade_preamble' ) ) {
			return true;
		}

		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( is_object( $screen ) && isset( $screen->id ) && in_array( (string) $screen->id, [ 'update-core', 'update-core-network' ], true ) ) {
				return true;
			}
		}

		foreach ( self::EXPLICIT_AJAX_ACTIONS as $ajax_action ) {
			if ( self::is_doing_hook( 'wp_ajax_' . $ajax_action ) ) {
				return true;
			}
		}

		$request_action = self::current_request_action();
		if ( '' !== $request_action && self::is_ajax_context( $script ) && in_array( $request_action, self::EXPLICIT_AJAX_ACTIONS, true ) ) {
			return true;
		}

		if ( ( 'update.php' === $script || self::is_doing_hook( 'load-update.php' ) ) && in_array( $request_action, self::EXPLICIT_UPGRADE_ACTIONS, true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * 当前是否为常规管理后台或交互式 Web 请求（区别于纯无头 CLI 脚本）
	 *
	 * @return bool
	 */
	public static function is_routine_admin_or_web_request(): bool {
		if ( self::is_doing_hook( 'admin_init' ) ) {
			return true;
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return true;
		}
		if ( 'cli' !== PHP_SAPI ) {
			return true;
		}
		return ! empty( $_SERVER['REQUEST_METHOD'] );
	}

	/**
	 * 当前是否应禁止同步外部 HTTP，改为仅读本地缓存并调度异步单次事件
	 *
	 * @return bool
	 */
	public static function should_defer_sync_http(): bool {
		if ( self::is_cron_context() || self::is_explicit_manual_update_request() ) {
			$defer = false;
		} else {
			$defer = self::is_routine_admin_or_web_request();
		}

		if ( function_exists( 'apply_filters' ) ) {
			return (bool) apply_filters( 'wpbridge_defer_sync_update_http', $defer );
		}

		return $defer;
	}

	/**
	 * 当前是否允许在同一更新源上执行同步连续重试（仅限 Cron 与纯后台无头 CLI）
	 *
	 * @return bool
	 */
	public static function allow_sync_retries(): bool {
		if ( self::is_cron_context() ) {
			return true;
		}
		if ( self::is_routine_admin_or_web_request() ) {
			return false;
		}
		return true;
	}

	/**
	 * 去重调度一次性 WP-Cron 异步更新检查事件
	 *
	 * @param string $hook Cron 钩子名.
	 * @return bool 是否新调度了事件.
	 */
	public static function schedule_single_refresh( string $hook ): bool {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		if ( function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( $hook ) ) {
			return false;
		}
		return (bool) wp_schedule_single_event( time(), $hook );
	}

	/**
	 * 从本地 _stale 缓存读取仍高于当前安装版本的历史更新快照（零网络请求）
	 *
	 * @param string $item_type       项目类型（plugin|theme）.
	 * @param string $slug            项目 slug.
	 * @param string $current_version 当前已安装版本.
	 * @return UpdateInfo|null
	 */
	public static function get_valid_stale_update( string $item_type, string $slug, string $current_version ): ?UpdateInfo {
		$key   = 'update_info_' . $item_type . '_' . md5( $slug . get_site_url() ) . '_stale';
		$stale = ( new CacheManager() )->get( $key );
		if ( is_array( $stale ) ) {
			$stale = UpdateInfo::from_array( $stale );
		}
		if ( ! ( $stale instanceof UpdateInfo ) || '' === $stale->version ) {
			return null;
		}
		if ( '' !== $current_version && ! version_compare( $stale->version, $current_version, '>' ) ) {
			return null;
		}
		return $stale;
	}

	/**
	 * 将源级签名策略与本地部署公钥环约束合并到 UpdateInfo
	 *
	 * @param UpdateInfo|null $info   更新信息.
	 * @param SourceModel     $source 更新源模型.
	 * @return UpdateInfo|null
	 */
	public static function enrich_update_info_for_source( ?UpdateInfo $info, SourceModel $source ): ?UpdateInfo {
		if ( ! ( $info instanceof UpdateInfo ) ) {
			return $info;
		}
		if ( empty( $info->artifact_public_keys ) && ! empty( $source->metadata['artifact_public_keys'] ) && is_array( $source->metadata['artifact_public_keys'] ) ) {
			$keyring = $source->metadata['artifact_public_keys'];
			if ( defined( 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS' ) && is_array( WPBRIDGE_ARTIFACT_PUBLIC_KEYS ) ) {
				$keyring = PackageIntegrityVerifier::restrict_to_deployment_keyring( WPBRIDGE_ARTIFACT_PUBLIC_KEYS, $keyring );
			}
			$info->artifact_public_keys = $keyring;
		}
		if ( ! empty( $source->metadata['signature_required'] ) ) {
			$info->signature_required = true;
		} elseif (
			! empty( $info->artifact_public_keys )
			&& ( ! class_exists( \WPBridge\Core\Settings::class ) || \WPBridge\Core\Settings::is_signature_verification_enabled() )
		) {
			$info->signature_required = true;
		}
		return $info;
	}

	/**
	 * 检测指定 action/filter 当前是否正在执行
	 *
	 * @param string $hook 钩子名.
	 * @return bool
	 */
	public static function is_doing_hook( string $hook ): bool {
		if ( function_exists( 'doing_action' ) && doing_action( $hook ) ) {
			return true;
		}
		if ( function_exists( 'doing_filter' ) && doing_filter( $hook ) ) {
			return true;
		}
		if ( function_exists( 'current_filter' ) && $hook === current_filter() ) {
			return true;
		}
		return ! empty( $GLOBALS['wp_current_filter'] )
			&& is_array( $GLOBALS['wp_current_filter'] )
			&& in_array( $hook, $GLOBALS['wp_current_filter'], true );
	}

	/**
	 * 获取当前管理脚本文件名（如 index.php / update-core.php / admin-ajax.php）
	 *
	 * @return string
	 */
	private static function current_script_basename(): string {
		global $pagenow;
		if ( is_string( $pagenow ) && '' !== $pagenow ) {
			return basename( $pagenow );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 紧随下方即执行 wp_unslash + sanitize_text_field + basename（保留非 WP 单测兼容）.
		$raw_script = $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '';
		if ( ! is_string( $raw_script ) || '' === $raw_script ) {
			return '';
		}
		if ( function_exists( 'wp_unslash' ) ) {
			$raw_script = (string) wp_unslash( $raw_script );
		}
		if ( function_exists( 'sanitize_text_field' ) ) {
			$raw_script = sanitize_text_field( $raw_script );
		}
		return basename( $raw_script );
	}

	/**
	 * 获取当前请求中的 action 参数（已清洗）
	 *
	 * @return string
	 */
	private static function current_request_action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只读路由提示：紧随下方即执行 wp_unslash + sanitize_key（保留非 WP 单测兼容）.
		$raw = $_GET['action'] ?? $_POST['action'] ?? '';
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$action = trim( (string) $raw );
		if ( function_exists( 'wp_unslash' ) ) {
			$action = (string) wp_unslash( $action );
		}
		return function_exists( 'sanitize_key' )
			? sanitize_key( $action )
			: (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $action ) );
	}

	/**
	 * 当前是否处于 admin-ajax 请求上下文
	 *
	 * @param string $script 当前脚本名.
	 * @return bool
	 */
	private static function is_ajax_context( string $script ): bool {
		if ( 'admin-ajax.php' === $script ) {
			return true;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return true;
		}
		return defined( 'DOING_AJAX' ) && (bool) constant( 'DOING_AJAX' );
	}
}
