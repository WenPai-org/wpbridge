<?php
/**
 * 插件更新器
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Core\Settings;
use WPBridge\Core\Logger;
use WPBridge\UpdateSource\Handlers\UpdateInfo;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Cache\FallbackStrategy;
use WPBridge\Security\PackageIntegrityVerifier;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\\SourcePackageDownloader', false ) && file_exists( __DIR__ . '/SourcePackageDownloader.php' ) ) {
	require_once __DIR__ . '/SourcePackageDownloader.php';
}
if ( ! class_exists( __NAMESPACE__ . '\\UpdateCheckContext', false ) && file_exists( __DIR__ . '/UpdateCheckContext.php' ) ) {
	require_once __DIR__ . '/UpdateCheckContext.php';
}

/**
 * 插件更新器类
 */
class PluginUpdater {

	/** @var Settings 设置实例 */
	private Settings $settings;

	/** @var SourceResolver 源解析器 */
	private SourceResolver $source_resolver;

	/** @var FallbackStrategy 降级策略 */
	private FallbackStrategy $fallback_strategy;

	/** @var string 缓存键前缀 */
	const CACHE_PREFIX = 'wpbridge_plugin_update_';

	/** @var string 异步插件更新检查 WP-Cron 钩子 */
	const ASYNC_CRON_HOOK = 'wpbridge_async_check_updates';

	/** @var bool 异步持久化重入保护标记 */
	private bool $is_persisting_async = false;

	/** @var array<string, bool> 当前请求内已执行显式 force-check 强刷的插件 slug 集合 */
	private array $force_checked_slugs = [];

	/**
	 * 构造函数
	 *
	 * @param Settings $settings 设置实例
	 */
	public function __construct( Settings $settings ) {
		$this->settings          = $settings;
		$this->source_resolver   = new SourceResolver();
		$this->fallback_strategy = new FallbackStrategy( $settings );

		$this->init_hooks();
	}

	/**
	 * 初始化钩子
	 */
	private function init_hooks(): void {
		PackageIntegrityVerifier::init();
		// 插件更新检查
		add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_updates' ], 10, 1 );
		// WP-Cron 异步刷新插件更新缓存
		add_action( self::ASYNC_CRON_HOOK, [ $this, 'run_async_check_updates' ] );

		// 插件信息
		add_filter( 'plugins_api', [ $this, 'plugin_info' ], 10, 3 );

		// 下载包过滤（接收 4 个参数以获取 hook_extra）
		add_filter( 'upgrader_pre_download', [ $this, 'filter_download' ], 5, 4 );
	}

	/**
	 * 执行异步 WP-Cron 插件更新刷新并回写 update_plugins transient
	 */
	public function run_async_check_updates(): void {
		if ( $this->is_persisting_async ) {
			return;
		}
		UpdateCheckContext::run_in_async_refresh(
			function (): void {
				$current = get_site_transient( 'update_plugins' );
				$updated = $this->check_updates( is_object( $current ) ? $current : new \stdClass() );
				$this->is_persisting_async = true;
				try {
					set_site_transient( 'update_plugins', $updated );
				} finally {
					$this->is_persisting_async = false;
				}
			}
		);
	}

	/**
	 * 检查插件更新
	 *
	 * @param object $transient 更新 transient
	 * @return object
	 */
	public function check_updates( $transient ) {
		if ( ! is_object( $transient ) ) {
			$transient = new \stdClass();
		}

		if ( ! isset( $transient->response ) ) {
			$transient->response = [];
		}

		if ( ! isset( $transient->no_update ) ) {
			$transient->no_update = [];
		}

		if ( $this->is_persisting_async ) {
			return $transient;
		}

		// 获取已安装的插件
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins          = get_plugins();
		$defer_sync_http  = UpdateCheckContext::should_defer_sync_http();
		$force_check      = ! $defer_sync_http && UpdateCheckContext::has_force_check_flag();
		$schedule_refresh = false;

		foreach ( $plugins as $plugin_file => $plugin_data ) {
			// WPBridge 自身的更新只交给 WPBridge_Updater（带签名策略），这里不碰它的 offer 和完整性记录.
			if ( $this->is_self_plugin( $plugin_file ) ) {
				continue;
			}

			$slug                 = $this->get_plugin_slug( $plugin_file );
			$version              = (string) ( $plugin_data['Version'] ?? '' );
			$resolved             = $this->source_resolver->resolve( 'plugin:' . $plugin_file, $slug, 'plugin' );
			$mode                 = $resolved['mode'];
			$matching_sources     = $resolved['sources'];
			$allow_wporg_fallback = ! empty( $resolved['has_wporg'] );

			if ( $mode === ItemSourceManager::MODE_DISABLED ) {
				$this->mark_no_update( $transient, $plugin_file, $slug, $version );
				continue;
			}

			if ( empty( $matching_sources ) ) {
				if ( $mode === ItemSourceManager::MODE_CUSTOM ) {
					$this->mark_no_update( $transient, $plugin_file, $slug, $version );
				}
				continue;
			}

			$take_over = ( $mode === ItemSourceManager::MODE_CUSTOM ) || ! $allow_wporg_fallback;
			if ( $take_over ) {
				unset( $transient->response[ $plugin_file ] );
			}

			$cache_key   = self::CACHE_PREFIX . md5( $slug . get_site_url() );
			$bypass_once = $force_check && empty( $this->force_checked_slugs[ $slug ] );
			$cached      = $bypass_once ? false : get_transient( $cache_key );
			if ( $bypass_once ) {
				$this->force_checked_slugs[ $slug ] = true;
			}

			if ( false !== $cached ) {
				if ( ! empty( $cached['update'] ) ) {
					if ( ! $this->remember_integrity( (array) $cached['update'] ) ) {
						$this->mark_no_update( $transient, $plugin_file, $slug, $version );
						continue;
					}
					$transient->response[ $plugin_file ] = (object) $cached['update'];
					unset( $transient->no_update[ $plugin_file ] );
				} elseif ( $take_over ) {
					$this->mark_no_update( $transient, $plugin_file, $slug, $version );
				}
				continue;
			}

			// 常规 admin_init（非 Cron、非显式手动检查更新）：仅读本地快照并异步调度，绝不发同步外部 HTTP.
			if ( $defer_sync_http ) {
				$schedule_refresh = true;
				$this->apply_stale_snapshot( $transient, $plugin_file, $slug, $version, $take_over );
				continue;
			}

			// 检查更新（仅限 Cron、显式手动检查更新或纯后台 CLI）
			$update_info = $this->check_plugin_update( $slug, $version, $matching_sources );

			if ( null !== $update_info ) {
				$update_object         = $update_info->to_wp_update_object();
				$update_object->plugin = $plugin_file;
				if ( ! $this->remember_integrity( (array) $update_object ) ) {
					$this->mark_no_update( $transient, $plugin_file, $slug, $version );
					continue;
				}

				$transient->response[ $plugin_file ] = $update_object;
				unset( $transient->no_update[ $plugin_file ] );

				set_transient( $cache_key, [ 'update' => (array) $update_object ], $this->settings->get_cache_ttl() );
				Logger::info( '插件更新可用', [ 'plugin' => $plugin_file, 'current' => $version, 'new' => $update_info->version ] );
			} else {
				if ( $take_over ) {
					$this->mark_no_update( $transient, $plugin_file, $slug, $version );
				}
				set_transient( $cache_key, [ 'update' => null ], min( 300, $this->settings->get_cache_ttl() ) );
			}
		}

		if ( $schedule_refresh ) {
			UpdateCheckContext::schedule_single_refresh( self::ASYNC_CRON_HOOK );
		}

		return $transient;
	}

	/**
	 * 标记插件为无可用更新并移除潜在上游响应
	 */
	private function mark_no_update( object $transient, string $plugin_file, string $slug, string $version ): void {
		unset( $transient->response[ $plugin_file ] );
		$transient->no_update[ $plugin_file ] = (object) [
			'slug'        => $slug,
			'plugin'      => $plugin_file,
			'new_version' => $version,
		];
	}

	/**
	 * 常规后台请求缓存过期时，仅从本地 _stale 快照回填有效更新（零外部 HTTP）
	 */
	private function apply_stale_snapshot( object $transient, string $plugin_file, string $slug, string $version, bool $take_over ): void {
		$stale = UpdateCheckContext::get_valid_stale_update( 'plugin', $slug, $version );
		if ( null !== $stale ) {
			$update_object         = $stale->to_wp_update_object();
			$update_object->plugin = $plugin_file;
			if ( $this->remember_integrity( (array) $update_object ) ) {
				$transient->response[ $plugin_file ] = $update_object;
				unset( $transient->no_update[ $plugin_file ] );
				return;
			}
		}
		if ( $take_over ) {
			$this->mark_no_update( $transient, $plugin_file, $slug, $version );
		}
	}

	/**
	 * 检查单个插件更新
	 *
	 * @param string        $slug    插件 slug
	 * @param string        $version 当前版本
	 * @param SourceModel[] $sources 更新源列表
	 * @return UpdateInfo|null
	 */
	private function check_plugin_update( string $slug, string $version, array $sources ): ?UpdateInfo {
		$cache_key = 'update_info_plugin_' . md5( $slug . get_site_url() );

		$result = $this->fallback_strategy->execute_with_fallback(
			$sources,
			function ( SourceModel $source ) use ( $slug, $version ) {
				$handler = $source->get_handler();
				if ( null === $handler ) {
					Logger::warning( '无法获取处理器', [ 'source' => $source->id, 'type' => $source->type ] );
					return null;
				}
				try {
					return UpdateCheckContext::enrich_update_info_for_source( $handler->check_update( $slug, $version ), $source );
				} catch ( \Exception $e ) {
					Logger::error( '检查更新时发生错误', [ 'source' => $source->id, 'slug' => $slug, 'error' => $e->getMessage() ] );
					throw $e;
				}
			},
			$cache_key
		);

		return $result instanceof UpdateInfo ? $result : null;
	}

	/**
	 * 获取插件信息
	 *
	 * @param false|object|array $result 结果
	 * @param string             $action 动作
	 * @param object             $args   参数
	 * @return false|object|array
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		$slug = $args->slug ?? '';

		if ( empty( $slug ) || $this->is_self_plugin( (string) $slug ) ) {
			return $result;
		}

		$item_key = $this->get_item_key_from_slug( $slug );
		$resolved = $this->source_resolver->resolve( $item_key, $slug, 'plugin' );
		$mode     = $resolved['mode'];
		$sources  = $resolved['sources'];

		if ( $mode === ItemSourceManager::MODE_DISABLED || empty( $sources ) ) {
			return $result;
		}

		// 获取第一个匹配的源
		$source  = reset( $sources );
		$handler = $source->get_handler();

		if ( null === $handler ) {
			return $result;
		}

		$info = $handler->get_info( $slug );

		if ( null === $info ) {
			return $result;
		}

		// 转换为 plugins_api 响应格式
		$update_info = Handlers\UpdateInfo::from_array( $info );
		return $update_info->to_plugins_api_response( $info['name'] ?? $slug );
	}

	/**
	 * 从 slug 推断项目键
	 *
	 * @param string $slug 插件 slug
	 * @return string
	 */
	private function get_item_key_from_slug( string $slug ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_plugins();
		foreach ( $plugins as $plugin_file => $plugin_data ) {
			$plugin_slug = $this->get_plugin_slug( $plugin_file );
			if ( $plugin_slug === $slug ) {
				return 'plugin:' . $plugin_file;
			}
		}

		return 'plugin:' . $slug;
	}

	/**
	 * 过滤下载（支持已注册源域名/slug 泛化匹配、源鉴权头透传、JIT 预签名换取与完整性/Zip Slip 校验）
	 *
	 * @param mixed  $reply      是否已处理
	 * @param string $package    下载包 URL
	 * @param mixed  $upgrader   升级器
	 * @param array  $hook_extra 升级上下文
	 * @return mixed Existing reply, temporary file path, or WP_Error.
	 */
	public function filter_download( $reply, $package, $upgrader = null, $hook_extra = [] ) {
		unset( $upgrader );
		if ( false !== $reply || ! is_string( $package ) || 'https' !== strtolower( (string) wp_parse_url( $package, PHP_URL_SCHEME ) ) ) {
			return $reply;
		}

		// 快速跳过 WPBridge 自更新包（交由 WPBridge_Updater 独立签名守卫处理）
		if ( is_array( $hook_extra ) && ! empty( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) && $this->is_self_plugin( $hook_extra['plugin'] ) ) {
			return $reply;
		}
		$path = (string) wp_parse_url( $package, PHP_URL_PATH );
		if ( preg_match( '#/([a-z0-9][a-z0-9_-]{0,99})(?:/package|(?:-v?\d+\.\d+.*)?\.zip)?/?$#i', $path, $m ) && $this->is_self_plugin( strtolower( $m[1] ) ) ) {
			return $reply;
		}

		return SourcePackageDownloader::filter_download(
			$reply,
			$package,
			'plugin',
			$this->source_resolver,
			$this->settings,
			is_array( $hook_extra ) ? $hook_extra : [],
			function ( string $plugin_or_slug ): bool {
				return $this->is_self_plugin( $plugin_or_slug );
			},
			function ( string $slug ): string {
				return $this->get_item_key_from_slug( $slug );
			}
		);
	}

	/** Store digest, signature metadata and the local keyring for this update. */
	private function remember_integrity( array $update ): bool {
		$keys               = is_array( $update['_wpbridge_artifact_keys'] ?? null ) ? $update['_wpbridge_artifact_keys'] : [];
		$signature_required = ! empty( $update['signature_required'] )
			|| ( [] !== $keys && Settings::is_signature_verification_enabled( $this->settings ) );
		$remembered         = PackageIntegrityVerifier::remember(
			(string) ( $update['package'] ?? '' ),
			(string) ( $update['sha256'] ?? '' ),
			$this->settings->get_cache_ttl(),
			[
				'slug'                 => $update['slug'] ?? '',
				'version'              => $update['new_version'] ?? $update['version'] ?? '',
				'artifact_file'        => $update['artifact_file'] ?? '',
				'artifact_signed_at'   => $update['artifact_signed_at'] ?? '',
				'artifact_size'        => $update['artifact_size'] ?? 0,
				'signature_scheme'     => $update['signature_scheme'] ?? '',
				'signature_kid'        => $update['signature_kid'] ?? '',
				'signature'            => $update['signature'] ?? '',
				'signature_required'   => $signature_required,
				'artifact_public_keys' => $keys,
			]
		);
		if ( ! $remembered && $signature_required ) {
			Logger::error(
				'受保护更新签名元数据无效，拒绝展示更新',
				[ 'slug' => (string) ( $update['slug'] ?? '' ) ]
			);
			return false;
		}
		return true;
	}

	/**
	 * 是否是 WPBridge 自身（插件文件或 slug）.
	 *
	 * @param string $plugin_file_or_slug 插件文件路径或 slug.
	 * @return bool
	 */
	private function is_self_plugin( string $plugin_file_or_slug ): bool {
		if ( ! defined( 'WPBRIDGE_BASENAME' ) ) {
			return false;
		}
		return WPBRIDGE_BASENAME === $plugin_file_or_slug || dirname( WPBRIDGE_BASENAME ) === $plugin_file_or_slug;
	}

	/**
	 * 获取插件 slug
	 *
	 * @param string $plugin_file 插件文件路径
	 * @return string
	 */
	private function get_plugin_slug( string $plugin_file ): string {
		if ( strpos( $plugin_file, '/' ) !== false ) {
			return dirname( $plugin_file );
		}
		return str_replace( '.php', '', $plugin_file );
	}

	/**
	 * 清除插件更新缓存
	 *
	 * @param string|null $slug 插件 slug，为空则清除所有
	 */
	public function clear_cache( ?string $slug = null ): void {
		if ( null !== $slug ) {
			delete_transient( self::CACHE_PREFIX . md5( $slug . get_site_url() ) );
		} else {
			global $wpdb;
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_' . self::CACHE_PREFIX ) . '%'
				)
			);
		}

		// 清除 WordPress 更新缓存
		delete_site_transient( 'update_plugins' );
	}
}
