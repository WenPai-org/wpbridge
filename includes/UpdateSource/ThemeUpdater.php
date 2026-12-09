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

		// 主题信息
		add_filter( 'themes_api', [ $this, 'theme_info' ], 10, 3 );

		// 主题下载包过滤与完整性校验
		add_filter( 'upgrader_pre_download', [ $this, 'filter_download' ], 6, 4 );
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

		// 获取已安装的主题
		$themes = wp_get_themes();

		foreach ( $themes as $slug => $theme ) {
			$item_key             = 'theme:' . $slug;
			$resolved             = $this->source_resolver->resolve( $item_key, $slug, 'theme' );
			$mode                 = $resolved['mode'];
			$matching_sources     = $resolved['sources'];
			$allow_wporg_fallback = ! empty( $resolved['has_wporg'] );

			if ( $mode === ItemSourceManager::MODE_DISABLED ) {
				unset( $transient->response[ $slug ] );
				$transient->no_update[ $slug ] = [
					'theme'       => $slug,
					'new_version' => $theme->get( 'Version' ),
				];
				continue;
			}

			if ( empty( $matching_sources ) ) {
				if ( $mode === ItemSourceManager::MODE_CUSTOM ) {
					unset( $transient->response[ $slug ] );
					$transient->no_update[ $slug ] = [
						'theme'       => $slug,
						'new_version' => $theme->get( 'Version' ),
					];
				}
				continue;
			}

			$take_over = ( $mode === ItemSourceManager::MODE_CUSTOM ) || ! $allow_wporg_fallback;

			if ( $take_over ) {
				// 接管更新检查，清除默认响应
				unset( $transient->response[ $slug ] );
			}

			$version = $theme->get( 'Version' );

			// 尝试从缓存获取（使用 md5 哈希防止缓存污染）
			$cache_key = self::CACHE_PREFIX . md5( $slug . get_site_url() );
			$cached    = get_transient( $cache_key );

			if ( false !== $cached ) {
				if ( ! empty( $cached['update'] ) ) {
					if ( ! $this->remember_integrity( (array) $cached['update'] ) ) {
						unset( $transient->response[ $slug ] );
						$transient->no_update[ $slug ] = [
							'theme'       => $slug,
							'new_version' => $version,
						];
						continue;
					}
					$transient->response[ $slug ] = $cached['update'];
					unset( $transient->no_update[ $slug ] );
				} elseif ( $take_over ) {
						$transient->no_update[ $slug ] = [
							'theme'       => $slug,
							'new_version' => $version,
						];
				}
				continue;
			}

			// 检查更新
			$update_info = $this->check_theme_update( $slug, $version, $matching_sources );

			if ( null !== $update_info ) {
				$update_data = [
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

				if ( ! $this->remember_integrity( $update_data ) ) {
					unset( $transient->response[ $slug ] );
					$transient->no_update[ $slug ] = [
						'theme'       => $slug,
						'new_version' => $version,
					];
					continue;
				}

				$transient->response[ $slug ] = $update_data;
				unset( $transient->no_update[ $slug ] );

				// 缓存结果
				set_transient(
					$cache_key,
					[
						'update' => $update_data,
					],
					$this->settings->get_cache_ttl()
				);

				Logger::info(
					'主题更新可用',
					[
						'theme'   => $slug,
						'current' => $version,
						'new'     => $update_info->version,
					]
				);
			} else {
				if ( $take_over ) {
					$transient->no_update[ $slug ] = [
						'theme'       => $slug,
						'new_version' => $version,
					];
				}

				// 缓存无更新结果（短缓存，避免临时网络失败长期阻塞真正的更新）
				set_transient(
					$cache_key,
					[
						'update' => null,
					],
					min( 300, $this->settings->get_cache_ttl() )
				);
			}
		}

		return $transient;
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
					Logger::warning(
						'无法获取处理器',
						[
							'source' => $source->id,
							'type'   => $source->type,
						]
					);
					return null;
				}

				try {
					$info = $handler->check_update( $slug, $version );
					if ( $info instanceof UpdateInfo ) {
						if ( ! empty( $source->metadata['signature_required'] ) ) {
							$info->signature_required = true;
						}
						if ( empty( $info->artifact_public_keys ) && ! empty( $source->metadata['artifact_public_keys'] ) && is_array( $source->metadata['artifact_public_keys'] ) ) {
							$keyring = $source->metadata['artifact_public_keys'];
							if ( defined( 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS' ) && is_array( WPBRIDGE_ARTIFACT_PUBLIC_KEYS ) ) {
								$keyring = PackageIntegrityVerifier::restrict_to_deployment_keyring( WPBRIDGE_ARTIFACT_PUBLIC_KEYS, $keyring );
							}
							$info->artifact_public_keys = $keyring;
						}
					}
					return $info;
				} catch ( \Exception $e ) {
					Logger::error(
						'检查主题更新时发生错误',
						[
							'source' => $source->id,
							'slug'   => $slug,
							'error'  => $e->getMessage(),
						]
					);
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
		if ( ! isset( $this->source_resolver ) || ! isset( $this->settings ) ) {
			return $reply;
		}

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
		$remembered = PackageIntegrityVerifier::remember(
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
				'signature_required'   => $update['signature_required'] ?? false,
				'artifact_public_keys' => $update['_wpbridge_artifact_keys'] ?? [],
			]
		);
		if ( ! $remembered && ! empty( $update['signature_required'] ) ) {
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
