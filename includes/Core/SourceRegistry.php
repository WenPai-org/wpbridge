<?php
/**
 * 源注册表管理
 *
 * @package WPBridge
 * @since 0.6.0
 */

namespace WPBridge\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 源注册表管理类
 */
class SourceRegistry {

	const OPTION_NAME = 'wpbridge_source_registry';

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

	const SIGNATURE_NONE    = 'none';
	const SIGNATURE_ED25519 = 'ed25519'; // wenpai-lint-disable-line copy-hard-bans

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
	 * 获取已持久化的源列表（含预置源）
	 */
	private function get_stored_sources(): array {
		if ( null === $this->cached_sources ) {
			$raw                  = get_option( self::OPTION_NAME, [] );
			$this->cached_sources = is_array( $raw ) ? $raw : [];
			$this->ensure_preset_sources();
		}
		return $this->cached_sources;
	}

	/**
	 * 获取单个已持久化的注册表源记录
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
	 * 获取所有源（统一读取注册表与尚未同步的旧版 wpbridge_sources）
	 */
	public function get_all(): array {
		$stored = $this->get_stored_sources();
		$legacy = $this->get_unmerged_legacy_sources( $stored );
		return empty( $legacy ) ? $stored : array_merge( $stored, $legacy );
	}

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
	 * 将 SourceModel 无损映射为 SourceRegistry 存储数组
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
			\WPBridge\UpdateSource\SourceType::VENDOR        => self::TYPE_VENDOR,
		];

		$base_url = '';
		if ( function_exists( 'wp_parse_url' ) ) {
			$parsed = wp_parse_url( $source->api_url );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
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

	public function get_enabled(): array {
		return array_filter( $this->get_all(), fn( $s ) => ! empty( $s['enabled'] ) );
	}

	public function get_by_type( string $type ): array {
		return array_filter( $this->get_all(), fn( $s ) => ( $s['type'] ?? '' ) === $type );
	}

	public function get( string $source_key ): ?array {
		foreach ( $this->get_all() as $source ) {
			if ( ( $source['source_key'] ?? '' ) === $source_key ) {
				return $source;
			}
		}
		return null;
	}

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
	 * @return string|false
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
		$this->cached_sources = $sources;
		if ( update_option( self::OPTION_NAME, $sources, false ) ) {
			return $source['source_key'];
		}
		return false;
	}

	/**
	 * 更新源
	 */
	public function update( string $source_key, array $data ): bool {
		$sources = $this->get_stored_sources();
		foreach ( $sources as $index => $source ) {
			if ( ( $source['source_key'] ?? '' ) === $source_key ) {
				unset( $data['source_key'] );
				$sources[ $index ]               = array_merge( $source, $data );
				$sources[ $index ]['updated_at'] = current_time( 'mysql' );
				$this->cached_sources            = $sources;
				return update_option( self::OPTION_NAME, $sources, false );
			}
		}

		$legacy = $this->get( $source_key );
		if ( null !== $legacy ) {
			unset( $legacy['auth_token'], $data['source_key'] );
			$promoted               = $this->normalize_source( array_merge( $legacy, $data, [ 'source_key' => $source_key ] ) );
			$promoted['updated_at'] = current_time( 'mysql' );
			$sources[]              = $promoted;
			$this->cached_sources   = $sources;
			return update_option( self::OPTION_NAME, $sources, false );
		}

		return false;
	}

	/**
	 * 删除源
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
				$this->cached_sources = $sources;
				return update_option( self::OPTION_NAME, $sources, false );
			}
		}
		return false;
	}

	/**
	 * 启用或禁用源
	 */
	public function toggle( string $source_key, bool $enabled ): bool {
		$source = $this->get_stored( $source_key );
		if ( null === $source ) {
			return $this->update( $source_key, [ 'enabled' => $enabled ] );
		}
		$sources = $this->get_stored_sources();
		foreach ( $sources as $index => $candidate ) {
			if ( ( $candidate['source_key'] ?? '' ) === $source_key ) {
				$sources[ $index ] = array_merge( $source, [ 'enabled' => $enabled ] );
				break;
			}
		}
		$this->cached_sources = $sources;
		return update_option( self::OPTION_NAME, $sources, false );
	}

	private function normalize_source( array $source ): array {
		return wp_parse_args(
			$source,
			[
				'source_key'           => '',
				'name'                 => '',
				'type'                 => self::TYPE_CUSTOM,
				'base_url'             => '',
				'api_url'              => '',
				'slug'                 => '',
				'item_type'            => 'plugin',
				'branch'               => '',
				'did'                  => '',
				'public_key'           => '',
				'artifact_public_keys' => [],
				'signature_scheme'     => self::SIGNATURE_NONE,
				'signature_required'   => false,
				'trust_level'          => 50,
				'enabled'              => true,
				'default_priority'     => 50,
				'auth_type'            => self::AUTH_NONE,
				'auth_secret_ref'      => '',
				'headers'              => [],
				'capabilities'         => [],
				'rate_limit'           => [],
				'cache_ttl'            => 43200,
				'is_preset'            => false,
				'is_inline'            => false,
				'metadata'             => [],
				'last_checked_at'      => null,
				'created_at'           => current_time( 'mysql' ),
				'updated_at'           => current_time( 'mysql' ),
			]
		);
	}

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

	private function get_preset_sources(): array {
		$now = current_time( 'mysql' );
		return [
			$this->normalize_source(
				[
					'source_key'       => 'wporg',
					'name'             => 'WordPress.org',
					'type'             => self::TYPE_WPORG,
					'base_url'         => 'https://wordpress.org',
					'api_url'          => 'https://api.wordpress.org',
					'trust_level'      => 100,
					'enabled'          => true,
					'default_priority' => 100,
					'capabilities'     => [ 'plugins', 'themes', 'core', 'translations' ],
					'is_preset'        => true,
					'created_at'       => $now,
					'updated_at'       => $now,
				]
			),
			$this->normalize_source(
				[
					'source_key'       => 'wenpai-mirror',
					'name'             => '文派开源更新源',
					'type'             => self::TYPE_JSON,
					'base_url'         => 'https://wenpai.org',
					'api_url'          => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
					'trust_level'      => 90,
					'enabled'          => true,
					'default_priority' => 10,
					'capabilities'     => [ 'plugins', 'themes' ],
					'is_preset'        => true,
					'created_at'       => $now,
					'updated_at'       => $now,
				]
			),
			$this->normalize_source(
				[
					'source_key'       => 'fair-aspirecloud',
					'name'             => 'FAIR AspireCloud',
					'type'             => self::TYPE_FAIR,
					'base_url'         => 'https://aspirepress.org',
					'api_url'          => 'https://api.aspirecloud.io/v1',
					'signature_scheme' => self::SIGNATURE_ED25519,
					'trust_level'      => 85,
					'enabled'          => false,
					'default_priority' => 20,
					'capabilities'     => [ 'plugins', 'themes', 'fair_did' ],
					'is_preset'        => true,
					'created_at'       => $now,
					'updated_at'       => $now,
				]
			),
		];
	}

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
			self::TYPE_VENDOR        => '授权商城',
		];
	}

	public function clear_cache(): void {
		$this->cached_sources = null;
	}
}
