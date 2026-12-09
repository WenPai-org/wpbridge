<?php
/**
 * 源注册表管理
 *
 * 方案 B：项目优先架构 - 源注册表层
 *
 * @package WPBridge
 * @since 0.6.0
 */

namespace WPBridge\Core;

use WPBridge\HubSpoke\CredentialBoundary;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 源注册表管理类
 *
 * 管理所有可用的更新源（WP.org、FAIR、自定义等）
 */
class SourceRegistry {

	/**
	 * 选项名称
	 */
	const OPTION_NAME = 'wpbridge_source_registry';

	/**
	 * 源类型枚举
	 */
	const TYPE_WPORG         = 'wporg';
	const TYPE_FAIR          = 'fair';
	const TYPE_CUSTOM        = 'custom';
	const TYPE_GIT           = 'git';
	const TYPE_MIRROR        = 'mirror';
	const TYPE_JSON          = 'json';
	const TYPE_ARKPRESS      = 'arkpress';
	const TYPE_ASPIRECLOUD   = 'aspirecloud';
	const TYPE_PUC           = 'puc';
	const TYPE_ZIP           = 'zip';
	const TYPE_BRIDGE_SERVER = 'bridge_server';
	const TYPE_VENDOR        = 'vendor';
	const TYPE_HUB_SPOKE     = 'hub_spoke';

	/**
	 * 签名方案
	 */
	const SIGNATURE_NONE    = 'none';
	const SIGNATURE_ED25519 = 'ed25519';

	/**
	 * 认证类型
	 */
	const AUTH_NONE    = 'none';
	const AUTH_BASIC   = 'basic';
	const AUTH_BEARER  = 'bearer';
	const AUTH_TOKEN   = 'token';
	const AUTH_API_KEY = 'api_key';
	const AUTH_HMAC    = 'hmac';

	/**
	 * 缓存的源列表
	 *
	 * @var array|null
	 */
	private ?array $cached_sources = null;

	/**
	 * 获取已持久化在 wpbridge_source_registry 中的源列表（含预置源）
	 *
	 * @return array
	 */
	private function get_stored_sources(): array {
		if ( null === $this->cached_sources ) {
			$raw = get_option( self::OPTION_NAME, [] );
			$this->cached_sources = is_array( $raw ) ? $raw : [];
			$this->ensure_preset_sources();
		}
		return $this->cached_sources;
	}

	/**
	 * 获取单个已持久化的注册表源记录（不含仅存在于 wpbridge_sources 的内存合并项）
	 *
	 * @param string $source_key 源唯一键.
	 * @return array|null
	 */
	public function get_stored( string $source_key ): ?array {
		foreach ( $this->get_stored_sources() as $source ) {
			if ( ( $source['source_key'] ?? '' ) === $source_key ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * 获取所有源（统一读取 wpbridge_source_registry 与尚未同步的 wpbridge_sources）
	 *
	 * @return array
	 */
	public function get_all(): array {
		$stored = $this->get_stored_sources();
		$legacy = $this->get_unmerged_legacy_sources( $stored );
		return empty( $legacy ) ? $stored : array_merge( $stored, $legacy );
	}

	/**
	 * 统一读取入口：读取 wpbridge_sources 中尚未同步到注册表的自定义源并在内存中归一化，
	 * 不污染持久化缓存，不在只读路径触发写库.
	 *
	 * @param array $stored_sources 已持久化的注册表源列表.
	 * @return array
	 */
	private function get_unmerged_legacy_sources( array $stored_sources ): array {
		$legacy_option  = class_exists( Settings::class ) ? Settings::OPTION_SOURCES : 'wpbridge_sources';
		$legacy_sources = get_option( $legacy_option, [] );
		if ( ! is_array( $legacy_sources ) || empty( $legacy_sources ) ) {
			return [];
		}

		if ( ! class_exists( \WPBridge\UpdateSource\SourceType::class ) ) {
			$type_file = dirname( __DIR__ ) . '/UpdateSource/SourceType.php';
			if ( is_file( $type_file ) ) {
				require_once $type_file;
			}
		}
		if ( ! class_exists( \WPBridge\UpdateSource\SourceModel::class ) ) {
			$model_file = dirname( __DIR__ ) . '/UpdateSource/SourceModel.php';
			if ( is_file( $model_file ) ) {
				require_once $model_file;
			}
		}
		if ( ! class_exists( \WPBridge\UpdateSource\SourceModel::class ) ) {
			return [];
		}

		$existing_keys = array_column( $stored_sources, 'source_key' );
		$merged        = [];
		foreach ( $legacy_sources as $legacy ) {
			if ( ! is_array( $legacy ) ) {
				continue;
			}
			$id = (string) ( $legacy['id'] ?? '' );
			if ( '' === $id || 'wenpai-open' === $id || in_array( $id, $existing_keys, true ) ) {
				continue;
			}

			$model               = \WPBridge\UpdateSource\SourceModel::from_array( $legacy );
			$entry               = self::model_to_registry_data( $model );
			$entry['source_key'] = $id;
			$normalized          = $this->normalize_source( $entry );
			if ( ! empty( $legacy['auth_token'] ) ) {
				$normalized['auth_token'] = $legacy['auth_token'];
			}
			$merged[]        = $normalized;
			$existing_keys[] = $id;
		}

		return $merged;
	}

	/**
	 * 将 SourceModel 无损映射为 SourceRegistry 存储数组（保留 BRIDGE_SERVER/slug/metadata/auth_type）.
	 *
	 * @param \WPBridge\UpdateSource\SourceModel $source   源模型.
	 * @param array|null                         $existing 已存在的注册表记录.
	 * @return array
	 */
	public static function model_to_registry_data( \WPBridge\UpdateSource\SourceModel $source, ?array $existing = null ): array {
		$type_map = [
			\WPBridge\UpdateSource\SourceType::JSON          => self::TYPE_JSON,
			\WPBridge\UpdateSource\SourceType::GITHUB        => self::TYPE_GIT,
			\WPBridge\UpdateSource\SourceType::GITLAB        => self::TYPE_GIT,
			\WPBridge\UpdateSource\SourceType::GITEE         => self::TYPE_GIT,
			\WPBridge\UpdateSource\SourceType::WENPAI_GIT    => self::TYPE_GIT,
			\WPBridge\UpdateSource\SourceType::ZIP           => self::TYPE_ZIP,
			\WPBridge\UpdateSource\SourceType::ARKPRESS      => self::TYPE_ARKPRESS,
			\WPBridge\UpdateSource\SourceType::ASPIRECLOUD   => self::TYPE_ASPIRECLOUD,
			\WPBridge\UpdateSource\SourceType::FAIR          => self::TYPE_FAIR,
			\WPBridge\UpdateSource\SourceType::PUC           => self::TYPE_PUC,
			\WPBridge\UpdateSource\SourceType::BRIDGE_SERVER => self::TYPE_BRIDGE_SERVER,
			\WPBridge\UpdateSource\SourceType::HUB_SPOKE     => self::TYPE_HUB_SPOKE,
			\WPBridge\UpdateSource\SourceType::VENDOR        => self::TYPE_VENDOR,
		];

		$base_url = '';
		if ( function_exists( 'wp_parse_url' ) ) {
			$parsed = wp_parse_url( $source->api_url );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback only when WordPress URL helpers are not loaded.
			$parsed = parse_url( $source->api_url );
		}
		if ( is_array( $parsed ) && ! empty( $parsed['scheme'] ) && ! empty( $parsed['host'] ) ) {
			$base_url = $parsed['scheme'] . '://' . $parsed['host'];
			if ( ! empty( $parsed['port'] ) ) {
				$base_url .= ':' . $parsed['port'];
			}
		}

		$existing_meta = is_array( $existing['metadata'] ?? null ) ? $existing['metadata'] : [];
		$metadata      = array_merge( $existing_meta, $source->metadata );
		if ( '' !== $source->type ) {
			$metadata['source_type'] = $source->type;
		}

		$explicit_scheme = $source->get_auth_scheme();
		$existing_auth   = (string) ( $existing['auth_type'] ?? self::AUTH_NONE );
		if ( '' !== $explicit_scheme ) {
			$auth_type = $explicit_scheme;
		} elseif ( '' !== $source->auth_token ) {
			$auth_type = ( '' !== $existing_auth && self::AUTH_NONE !== $existing_auth ) ? $existing_auth : self::AUTH_TOKEN;
		} else {
			$auth_type = self::AUTH_NONE;
		}

		$artifact_keys = is_array( $metadata['artifact_public_keys'] ?? null )
			? $metadata['artifact_public_keys']
			: ( is_array( $existing['artifact_public_keys'] ?? null ) ? $existing['artifact_public_keys'] : [] );

		$signature_required = ! empty( $metadata['signature_required'] ) || ! empty( $existing['signature_required'] );
		$headers            = is_array( $metadata['headers'] ?? null )
			? $metadata['headers']
			: ( is_array( $existing['headers'] ?? null ) ? $existing['headers'] : [] );

		return [
			'name'                 => $source->name,
			'type'                 => $type_map[ $source->type ] ?? self::TYPE_CUSTOM,
			'base_url'             => $base_url,
			'api_url'              => $source->api_url,
			'slug'                 => $source->slug,
			'item_type'            => $source->item_type,
			'branch'               => $source->branch,
			'enabled'              => $source->enabled,
			'default_priority'     => $source->priority,
			'auth_type'            => $auth_type,
			'auth_secret_ref'      => (string) ( $existing['auth_secret_ref'] ?? '' ),
			'headers'              => $headers,
			'artifact_public_keys' => $artifact_keys,
			'signature_required'   => $signature_required,
			'is_preset'            => $source->is_preset,
			'is_inline'            => $source->is_inline,
			'metadata'             => $metadata,
		];
	}

	/**
	 * 获取启用的源
	 *
	 * @return array
	 */
	public function get_enabled(): array {
		return array_filter( $this->get_all(), fn( $s ) => ! empty( $s['enabled'] ) );
	}

	/**
	 * 按类型获取源
	 *
	 * @param string $type 源类型
	 * @return array
	 */
	public function get_by_type( string $type ): array {
		return array_filter( $this->get_all(), fn( $s ) => ( $s['type'] ?? '' ) === $type );
	}

	/**
	 * 获取单个源
	 *
	 * @param string $source_key 源唯一键
	 * @return array|null
	 */
	public function get( string $source_key ): ?array {
		foreach ( $this->get_all() as $source ) {
			if ( ( $source['source_key'] ?? '' ) === $source_key ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * 通过 DID 获取源
	 *
	 * @param string $did 源 DID
	 * @return array|null
	 */
	public function get_by_did( string $did ): ?array {
		foreach ( $this->get_all() as $source ) {
			if ( ( $source['did'] ?? '' ) === $did ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * 添加源
	 *
	 * @param array $source 源数据
	 * @return string|false 成功返回 source_key，失败返回 false
	 */
	public function add( array $source ) {
		$sources = $this->get_stored_sources();

		if ( empty( $source['source_key'] ) ) {
			$source['source_key'] = 'src_' . wp_generate_uuid4();
		}

		if ( $this->get_stored( $source['source_key'] ) ) {
			return false;
		}

		$source               = $this->normalize_source( $source );
		$sources[]            = $source;
		$result = CredentialBoundary::guarded_write( $source, [], function () use ( $sources ): bool {
			$this->cached_sources = $sources;
			return update_option( self::OPTION_NAME, $sources, false );
		} );
		if ( $result ) {
			return $source['source_key'];
		}
		return false;
	}

	/**
	 * 更新源
	 *
	 * @param string $source_key 源唯一键
	 * @param array  $data       更新数据
	 * @return bool
	 */
	public function update( string $source_key, array $data ): bool {
		$sources = $this->get_stored_sources();

		foreach ( $sources as $index => $source ) {
			if ( ( $source['source_key'] ?? '' ) === $source_key ) {
				unset( $data['source_key'] );
				$sources[ $index ]               = array_merge( $source, $data );
				$sources[ $index ]['updated_at'] = current_time( 'mysql' );
				return CredentialBoundary::guarded_write( $data, $source, function () use ( $sources ): bool {
					$this->cached_sources = $sources;
					return update_option( self::OPTION_NAME, $sources, false );
				} );
			}
		}

		// 若该源此前仅存在于旧版 wpbridge_sources，则在更新时按需提升为注册表存储项（剥离内联 auth_token）.
		$legacy = $this->get( $source_key );
		if ( null !== $legacy ) {
			unset( $legacy['auth_token'], $data['source_key'] );
			$promoted               = $this->normalize_source( array_merge( $legacy, $data, [ 'source_key' => $source_key ] ) );
			$promoted['updated_at'] = current_time( 'mysql' );
			$sources[]              = $promoted;
			return CredentialBoundary::guarded_write( $data, $legacy, function () use ( $sources ): bool {
				$this->cached_sources = $sources;
				return update_option( self::OPTION_NAME, $sources, false );
			} );
		}

		return false;
	}

	/**
	 * 删除源
	 *
	 * @param string $source_key 源唯一键
	 * @return bool
	 */
	public function delete( string $source_key ): bool {
		$sources = $this->get_stored_sources();

		foreach ( $sources as $index => $source ) {
			if ( ( $source['source_key'] ?? '' ) === $source_key ) {
				if ( ! empty( $source['is_preset'] ) ) {
					return false;
				}
				unset( $sources[ $index ] );
				$sources              = array_values( $sources );
				return CredentialBoundary::guarded_write( [], $source, function () use ( $sources ): bool {
					$this->cached_sources = $sources;
					return update_option( self::OPTION_NAME, $sources, false );
				} );
			}
		}
		return false;
	}

	/**
	 * 启用/禁用源
	 *
	 * @param string $source_key 源唯一键
	 * @param bool   $enabled    是否启用
	 * @return bool
	 */
	public function toggle( string $source_key, bool $enabled ): bool {
		$source = $this->get_stored( $source_key );
		if ( null === $source ) {
			return $this->update( $source_key, [ 'enabled' => $enabled ] );
		}
		$updated = array_merge( $source, [ 'enabled' => $enabled ] );
		$sources = $this->get_stored_sources();
		foreach ( $sources as $index => $candidate ) {
			if ( ( $candidate['source_key'] ?? '' ) === $source_key ) { $sources[ $index ] = $updated; break; }
		}
		return CredentialBoundary::guarded_write( $updated, $enabled ? [] : $source, function () use ( $sources ): bool {
			$this->cached_sources = $sources;
			return update_option( self::OPTION_NAME, $sources, false );
		} );
	}

	/**
	 * 规范化源数据
	 *
	 * @param array $source 源数据
	 * @return array
	 */
	private function normalize_source( array $source ): array {
		return wp_parse_args(
			$source,
			[
				'source_key'         => '',
				'name'               => '',
				'type'               => self::TYPE_CUSTOM,
				'base_url'           => '',
				'api_url'            => '',
				'slug'               => '',
				'item_type'          => 'plugin',
				'branch'             => '',
				'did'                => '',
				'public_key'         => '',
				'artifact_public_keys' => [],
				'signature_scheme'   => self::SIGNATURE_NONE,
				'signature_required' => false,
				'trust_level'        => 50,
				'enabled'            => true,
				'default_priority'   => 50,
				'auth_type'          => self::AUTH_NONE,
				'auth_secret_ref'    => '',
				'headers'            => [],
				'capabilities'       => [],
				'rate_limit'         => [],
				'cache_ttl'          => 43200,
				'is_preset'          => false,
				'is_inline'          => false,
				'metadata'           => [],
				'last_checked_at'    => null,
				'created_at'         => current_time( 'mysql' ),
				'updated_at'         => current_time( 'mysql' ),
			]
		);
	}

	/**
	 * 确保预置源存在
	 */
	private function ensure_preset_sources(): void {
		$existing_keys = array_column( $this->cached_sources, 'source_key' );
		$needs_update  = false;

		foreach ( $this->get_preset_sources() as $preset ) {
			if ( ! in_array( $preset['source_key'], $existing_keys, true ) ) {
				$this->cached_sources[] = $preset;
				$needs_update           = true;
			}
		}

		if ( $needs_update ) {
			update_option( self::OPTION_NAME, $this->cached_sources, false );
		}
	}

	/**
	 * 获取预置源列表
	 *
	 * @return array
	 */
	private function get_preset_sources(): array {
		$now = current_time( 'mysql' );
		return [
			[
				'source_key'         => 'wporg',
				'name'               => 'WordPress.org',
				'type'               => self::TYPE_WPORG,
				'base_url'           => 'https://wordpress.org',
				'api_url'            => 'https://api.wordpress.org',
				'did'                => '',
				'public_key'         => '',
				'artifact_public_keys' => [],
				'signature_scheme'   => self::SIGNATURE_NONE,
				'signature_required' => false,
				'trust_level'        => 100,
				'enabled'            => true,
				'default_priority'   => 100,
				'auth_type'          => self::AUTH_NONE,
				'auth_secret_ref'    => '',
				'headers'            => [],
				'capabilities'       => [ 'plugins', 'themes', 'core', 'translations' ],
				'rate_limit'         => [],
				'cache_ttl'          => 43200,
				'is_preset'          => true,
				'created_at'         => $now,
				'updated_at'         => $now,
			],
			[
				'source_key'         => 'wenpai-mirror',
				'name'               => '文派开源更新源',
				'type'               => self::TYPE_JSON,
				'base_url'           => 'https://wenpai.org',
				'api_url'            => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
				'did'                => '',
				'public_key'         => '',
				'artifact_public_keys' => [],
				'signature_scheme'   => self::SIGNATURE_NONE,
				'signature_required' => false,
				'trust_level'        => 90,
				'enabled'            => true,
				'default_priority'   => 10,
				'auth_type'          => self::AUTH_NONE,
				'auth_secret_ref'    => '',
				'headers'            => [],
				'capabilities'       => [ 'plugins', 'themes' ],
				'rate_limit'         => [],
				'cache_ttl'          => 43200,
				'is_preset'          => true,
				'created_at'         => $now,
				'updated_at'         => $now,
			],
			[
				'source_key'         => 'fair-aspirecloud',
				'name'               => 'FAIR AspireCloud',
				'type'               => self::TYPE_FAIR,
				'base_url'           => 'https://aspirepress.org',
				'api_url'            => 'https://api.aspirecloud.io/v1',
				'did'                => '',
				'public_key'         => '',
				'artifact_public_keys' => [],
				'signature_scheme'   => self::SIGNATURE_ED25519,
				'signature_required' => false,
				'trust_level'        => 85,
				'enabled'            => false,
				'default_priority'   => 20,
				'auth_type'          => self::AUTH_NONE,
				'auth_secret_ref'    => '',
				'headers'            => [],
				'capabilities'       => [ 'plugins', 'themes', 'fair_did' ],
				'rate_limit'         => [],
				'cache_ttl'          => 43200,
				'is_preset'          => true,
				'created_at'         => $now,
				'updated_at'         => $now,
			],
		];
	}

	/**
	 * 获取源类型标签
	 *
	 * @return array
	 */
	public static function get_type_labels(): array {
		return [
			self::TYPE_WPORG         => 'WordPress.org',
			self::TYPE_FAIR          => 'FAIR',
			self::TYPE_CUSTOM        => '自定义',
			self::TYPE_GIT           => 'Git 仓库',
			self::TYPE_MIRROR        => '镜像',
			self::TYPE_JSON          => 'JSON API',
			self::TYPE_ARKPRESS      => 'ArkPress',
			self::TYPE_ASPIRECLOUD   => 'AspireCloud',
			self::TYPE_PUC           => 'PUC Server',
			self::TYPE_ZIP           => 'ZIP URL',
			self::TYPE_BRIDGE_SERVER => 'Bridge Server',
			self::TYPE_HUB_SPOKE     => 'WPBridge Hub',
			self::TYPE_VENDOR        => '供应商',
		];
	}

	/**
	 * 清除缓存
	 */
	public function clear_cache(): void {
		$this->cached_sources = null;
	}
}
