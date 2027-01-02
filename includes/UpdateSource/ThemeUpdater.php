<?php
/**
 * 主题更新器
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
 * 主题更新器类
 */
class ThemeUpdater {

	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 源解析器（方案 B）
	 *
	 * @var SourceResolver
	 */
	private SourceResolver $source_resolver;

	/**
	 * 降级策略
	 *
	 * @var FallbackStrategy
	 */
	private FallbackStrategy $fallback_strategy;

	/**
	 * 缓存键前缀
	 *
	 * @var string
	 */
	const CACHE_PREFIX = 'wpbridge_theme_update_';

	/**
	 * 异步主题更新检查 WP-Cron 钩子（避免常规 admin_init 同步外部 HTTP 阻塞）
	 *
	 * @var string
	 */
	const ASYNC_CRON_HOOK = 'wpbridge_async_check_theme_updates';

	/**
	 * 异步持久化重入保护标记
	 *
	 * @var bool
	 */
	private bool $is_persisting_async = false;

	/**
	 * 当前请求内已执行显式 force-check 强刷的主题 slug 集合
	 *
	 * @var array<string, bool>
	 */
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

		// 主题更新检查
		add_filter( 'pre_set_site_transient_update_themes', [ $this, 'check_updates' ], 10, 1 );
		// WP-Cron 异步刷新主题更新缓存
		add_action( self::ASYNC_CRON_HOOK, [ $this, 'run_async_check_updates' ] );

		// 主题信息
		add_filter( 'themes_api', [ $this, 'theme_info' ], 10, 3 );

		// 主题下载包过滤与完整性校验
		add_filter( 'upgrader_pre_download', [ $this, 'filter_download' ], 6, 4 );
	}

	/**
	 * 执行异步 WP-Cron 主题更新刷新并回写 update_themes transient
	 */
	public function run_async_check_updates(): void {
		if ( $this->is_persisting_async ) {
			return;
		}
		UpdateCheckContext::run_in_async_refresh(
			function (): void {
				$current = get_site_transient( 'update_themes' );
				$updated = $this->check_updates( is_object( $current ) ? $current : new \stdClass() );
				$this->is_persisting_async = true;
				try {
					set_site_transient( 'update_themes', $updated );
				} finally {
					$this->is_persisting_async = false;
				}
			}
		);
	}

	/**
	 * 检查主题更新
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

		// 获取已安装的主题
		$themes           = wp_get_themes();
		$defer_sync_http  = UpdateCheckContext::should_defer_sync_http();
		$force_check      = ! $defer_sync_http && UpdateCheckContext::has_force_check_flag();
		$schedule_refresh = false;

		foreach ( $themes as $slug => $theme ) {
			$version              = (string) $theme->get( 'Version' );
			$resolved             = $this->source_resolver->resolve( 'theme:' . $slug, $slug, 'theme' );
			$mode                 = $resolved['mode'];
			$matching_sources     = $resolved['sources'];
			$allow_wporg_fallback = ! empty( $resolved['has_wporg'] );

			if ( $mode === ItemSourceManager::MODE_DISABLED ) {
				$this->mark_no_update( $transient, $slug, $version );
				continue;
			}

			if ( empty( $matching_sources ) ) {
				if ( $mode === ItemSourceManager::MODE_CUSTOM ) {
					$this->mark_no_update( $transient, $slug, $version );
				}
				continue;
			}

			$take_over = ( $mode === ItemSourceManager::MODE_CUSTOM ) || ! $allow_wporg_fallback;
			if ( $take_over ) {
				unset( $transient->response[ $slug ] );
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
						$this->mark_no_update( $transient, $slug, $version );
						continue;
					}
					$transient->response[ $slug ] = $cached['update'];
					unset( $transient->no_update[ $slug ] );
				} elseif ( $take_over ) {
					$this->mark_no_update( $transient, $slug, $version );
				}
				continue;
			}

			if ( $defer_sync_http ) {
				$schedule_refresh = true;
				$this->apply_stale_snapshot( $transient, $slug, $version, $take_over );
				continue;
			}

			// 检查更新（仅限 Cron、显式手动检查更新或纯后台 CLI）
			$update_info = $this->check_theme_update( $slug, $version, $matching_sources );

			if ( null !== $update_info ) {
				$update_data = $this->build_theme_update_array( $slug, $update_info );
				if ( ! $this->remember_integrity( $update_data ) ) {
					$this->mark_no_update( $transient, $slug, $version );
					continue;
				}

				$transient->response[ $slug ] = $update_data;
				unset( $transient->no_update[ $slug ] );

				set_transient( $cache_key, [ 'update' => $update_data ], $this->settings->get_cache_ttl() );
				Logger::info( '主题更新可用', [ 'theme' => $slug, 'current' => $version, 'new' => $update_info->version ] );
			} else {
				if ( $take_over ) {
					$this->mark_no_update( $transient, $slug, $version );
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
	 * 标记主题为无可用更新
	 */
	private function mark_no_update( object $transient, string $slug, string $version ): void {
		unset( $transient->response[ $slug ] );
		$transient->no_update[ $slug ] = [
			'theme'       => $slug,
			'new_version' => $version,
		];
	}

	/**
	 * 组装主题更新元数据数组
	 */
	private function build_theme_update_array( string $slug, UpdateInfo $update_info ): array {
		return [
			'theme'                   => $slug,
			'slug'                    => $slug,
			'new_version'             => $update_info->version,
			'url'                     => $update_info->details_url,
			'package'                 => $update_info->download_url,
			'requires'                => $update_info->requires,
			'requires_php'            => $update_info->requires_php,
			'sha256'                  => $update_info->sha256,
			'signature_scheme'        => $update_info->signature_scheme,
			'signature_kid'           => $update_info->signature_kid,
			'signature'               => $update_info->signature,
			'signature_required'      => $update_info->signature_required,
			'artifact_size'           => $update_info->artifact_size,
			'artifact_file'           => $update_info->artifact_file,
			'artifact_signed_at'      => $update_info->artifact_signed_at,
			'_wpbridge_artifact_keys' => $update_info->artifact_public_keys,
		];
	}

	/**
	 * 常规后台请求缓存过期时，仅从本地 _stale 快照回填有效主题更新（零外部 HTTP）
	 */
	private function apply_stale_snapshot( object $transient, string $slug, string $version, bool $take_over ): void {
		$stale = UpdateCheckContext::get_valid_stale_update( 'theme', $slug, $version );
		if ( null !== $stale ) {
			$update_data = $this->build_theme_update_array( $slug, $stale );
			if ( $this->remember_integrity( $update_data ) ) {
				$transient->response[ $slug ] = $update_data;
				unset( $transient->no_update[ $slug ] );
				return;
			}
		}
		if ( $take_over ) {
			$this->mark_no_update( $transient, $slug, $version );
		}
	}

	/**
	 * 检查单个主题更新
	 *
	 * @param string        $slug    主题 slug
	 * @param string        $version 当前版本
	 * @param SourceModel[] $sources 更新源列表
	 * @return UpdateInfo|null
	 */
	private function check_theme_update( string $slug, string $version, array $sources ): ?UpdateInfo {
		$cache_key = 'update_info_theme_' . md5( $slug . get_site_url() );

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
					Logger::error( '检查主题更新时发生错误', [ 'source' => $source->id, 'slug' => $slug, 'error' => $e->getMessage() ] );
					throw $e;
				}
			},
			$cache_key
		);

		return $result instanceof UpdateInfo ? $result : null;
	}

	/**
	 * 获取主题信息
	 *
	 * @param false|object|array $result 结果
	 * @param string             $action 动作
	 * @param object             $args   参数
	 * @return false|object|array
	 */
	public function theme_info( $result, $action, $args ) {
		if ( 'theme_information' !== $action ) {
			return $result;
		}

		$slug = $args->slug ?? '';

		if ( empty( $slug ) ) {
			return $result;
		}

		$item_key = 'theme:' . $slug;
		$resolved = $this->source_resolver->resolve( $item_key, $slug, 'theme' );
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

		// 转换为 themes_api 响应格式
		return (object) [
			'name'           => $info['name'] ?? $slug,
			'slug'           => $slug,
			'version'        => $info['version'] ?? '',
			'download_link'  => $info['download_url'] ?? $info['package'] ?? '',
			'requires'       => $info['requires'] ?? '',
			'requires_php'   => $info['requires_php'] ?? '',
			'last_updated'   => $info['last_updated'] ?? '',
			'sections'       => $info['sections'] ?? [],
			'screenshot_url' => $info['screenshot_url'] ?? '',
		];
	}

	/**
	 * 过滤主题更新包下载（支持认证头透传、JIT 预签名下载、受保护源与 PackageIntegrityVerifier 完整性/Zip Slip 校验）
	 *
	 * @param mixed  $reply      是否已处理
	 * @param string $package    下载包 URL
	 * @param mixed  $upgrader   升级器实例
	 * @param array  $hook_extra 升级上下文
	 * @return mixed
	 */
	public function filter_download( $reply, $package, $upgrader = null, $hook_extra = [] ) {
		unset( $upgrader );
		return SourcePackageDownloader::filter_download(
			$reply,
			$package,
			'theme',
			$this->source_resolver,
			$this->settings,
			is_array( $hook_extra ) ? $hook_extra : []
		);
	}

	/**
	 * 记录主题更新包的 SHA-256 摘要、签名元数据与本地信任公钥环.
	 *
	 * @param array $update 主题更新数组.
	 * @return bool
	 */
	private function remember_integrity( array $update ): bool {
		$keys               = is_array( $update['_wpbridge_artifact_keys'] ?? null ) ? $update['_wpbridge_artifact_keys'] : [];
		$signature_required = ! empty( $update['signature_required'] )
			|| ( [] !== $keys && Settings::is_signature_verification_enabled( $this->settings ) );
		$remembered         = PackageIntegrityVerifier::remember(
			(string) ( $update['package'] ?? '' ),
			(string) ( $update['sha256'] ?? '' ),
			$this->settings->get_cache_ttl(),
			[
				'slug'                 => $update['slug'] ?? $update['theme'] ?? '',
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
				'受保护主题更新签名元数据无效，拒绝展示更新',
				[ 'theme' => (string) ( $update['theme'] ?? $update['slug'] ?? '' ) ]
			);
			return false;
		}
		return true;
	}

	/**
	 * 清除主题更新缓存
	 *
	 * @param string|null $slug 主题 slug，为空则清除所有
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
		delete_site_transient( 'update_themes' );
	}
}
