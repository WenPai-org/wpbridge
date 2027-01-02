<?php
/**
 * 设置管理
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 设置管理类
 */
class Settings {

	const OPTION_SOURCES     = 'wpbridge_sources';
	const OPTION_SETTINGS    = 'wpbridge_settings';
	const OPTION_AI_SETTINGS = 'wpbridge_ai_settings';

	/**
	 * 默认设置
	 *
	 * @var array<string, mixed>
	 */
	private array $defaults = [
		'debug_mode'             => false,
		'cache_ttl'              => 43200,
		'request_timeout'        => 10,
		'fallback_enabled'       => true,
		'signature_verification' => true,
		'backup_enabled'         => true,
	];

	/**
	 * 缓存的设置
	 *
	 * @var array|null
	 */
	private ?array $cached_settings = null;

	/**
	 * 缓存的更新源
	 *
	 * @var array|null
	 */
	private ?array $cached_sources = null;

	/**
	 * 初始化默认设置
	 */
	public function init_defaults(): void {
		if ( false === get_option( self::OPTION_SETTINGS ) ) {
			update_option( self::OPTION_SETTINGS, $this->defaults, false );
		}

		if ( false === get_option( self::OPTION_SOURCES ) ) {
			update_option( self::OPTION_SOURCES, $this->get_preset_sources(), false );
		}

		if ( false === get_option( self::OPTION_AI_SETTINGS ) ) {
			update_option(
				self::OPTION_AI_SETTINGS,
				[
					'enabled'         => false,
					'mode'            => 'disabled',
					'whitelist'       => [ 'api.openai.com', 'api.anthropic.com' ],
					'custom_endpoint' => '',
				],
				false
			);
		}
	}

	/**
	 * 获取预置更新源
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_preset_sources(): array {
		return [
			[
				'id'         => 'wenpai-open',
				'name'       => __( '文派开源更新源', 'wpbridge' ),
				'type'       => 'json',
				'api_url'    => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
				'slug'       => '',
				'item_type'  => 'plugin',
				'auth_token' => '',
				'enabled'    => true,
				'priority'   => 10,
				'is_preset'  => true,
				'metadata'   => [],
			],
		];
	}

	/**
	 * 获取所有设置
	 *
	 * @return array<string, mixed>
	 */
	public function get_all(): array {
		if ( null === $this->cached_settings ) {
			$raw                   = get_option( self::OPTION_SETTINGS, [] );
			$local                 = is_array( $raw ) ? $raw : [];
			$this->cached_settings = class_exists( MultisiteStore::class )
				? MultisiteStore::resolve_effective_settings( $local )
				: wp_parse_args( $local, $this->defaults );
		}
		return $this->cached_settings;
	}

	/**
	 * 获取单个设置
	 *
	 * @param string $key     设置键.
	 * @param mixed  $default 默认值.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		$settings = $this->get_all();
		return $settings[ $key ] ?? $default;
	}

	/**
	 * 解析全局安装包签名校验开关（支持 wp-config 常量 WPBRIDGE_SIGNATURE_VERIFICATION 与多站点 M1 锁）.
	 *
	 * @param Settings|null $settings Optional settings instance.
	 * @return bool
	 */
	public static function is_signature_verification_enabled( ?self $settings = null ): bool {
		if ( defined( 'WPBRIDGE_SIGNATURE_VERIFICATION' ) ) {
			return (bool) constant( 'WPBRIDGE_SIGNATURE_VERIFICATION' );
		}
		if ( null !== $settings ) {
			return (bool) $settings->get( 'signature_verification', true );
		}
		$raw   = function_exists( 'get_option' ) ? get_option( self::OPTION_SETTINGS, [] ) : [];
		$local = is_array( $raw ) ? $raw : [];
		if ( class_exists( MultisiteStore::class ) ) {
			$effective = MultisiteStore::resolve_effective_settings( $local );
			return (bool) ( $effective['signature_verification'] ?? true );
		}
		return array_key_exists( 'signature_verification', $local )
			? (bool) $local['signature_verification']
			: true;
	}

	/**
	 * 更新单个设置
	 *
	 * @param string $key   设置键.
	 * @param mixed  $value 设置值.
	 * @return bool
	 */
	public function set( string $key, $value ): bool {
		$updated               = $this->get_all();
		$updated[ $key ]       = $value;
		$this->cached_settings = $updated;
		return update_option( self::OPTION_SETTINGS, $updated, false );
	}

	/**
	 * 批量更新设置
	 *
	 * @param array<string, mixed> $settings 设置数组.
	 * @return bool
	 */
	public function update( array $settings ): bool {
		$merged                = wp_parse_args( $settings, $this->get_all() );
		$this->cached_settings = $merged;
		return update_option( self::OPTION_SETTINGS, $merged, false );
	}

	/**
	 * 获取所有更新源
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_sources(): array {
		if ( null === $this->cached_sources ) {
			$raw                  = get_option( self::OPTION_SOURCES, [] );
			$this->cached_sources = is_array( $raw ) ? $raw : [];
		}
		return $this->cached_sources;
	}

	/**
	 * 获取启用的更新源
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_enabled_sources(): array {
		return array_filter(
			$this->get_sources(),
			static function ( $source ): bool {
				return is_array( $source ) && ! empty( $source['enabled'] );
			}
		);
	}

	/**
	 * 获取单个更新源
	 *
	 * @param string $id 源 ID.
	 * @return array<string, mixed>|null
	 */
	public function get_source( string $id ): ?array {
		foreach ( $this->get_sources() as $source ) {
			if ( is_array( $source ) && ( $source['id'] ?? '' ) === $id ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * 添加更新源
	 *
	 * @param array<string, mixed> $source 源数据.
	 * @return bool
	 */
	public function add_source( array $source ): bool {
		$sources = $this->get_sources();
		if ( empty( $source['id'] ) ) {
			$source['id'] = 'source_' . wp_generate_uuid4();
		}

		$source = wp_parse_args(
			$source,
			[
				'name'       => '',
				'type'       => 'json',
				'api_url'    => '',
				'slug'       => '',
				'item_type'  => 'plugin',
				'auth_token' => '',
				'enabled'    => true,
				'priority'   => 50,
				'is_preset'  => false,
				'metadata'   => [],
			]
		);

		$sources[]            = $source;
		$this->cached_sources = $sources;
		return update_option( self::OPTION_SOURCES, $sources, false );
	}

	/**
	 * 更新更新源
	 *
	 * @param string               $id   源 ID.
	 * @param array<string, mixed> $data 更新数据.
	 * @return bool
	 */
	public function update_source( string $id, array $data ): bool {
		$sources = $this->get_sources();
		foreach ( $sources as $index => $source ) {
			if ( is_array( $source ) && ( $source['id'] ?? '' ) === $id ) {
				$sources[ $index ]    = wp_parse_args( $data, $source );
				$this->cached_sources = $sources;
				return update_option( self::OPTION_SOURCES, $sources, false );
			}
		}
		return false;
	}

	/**
	 * 删除更新源
	 *
	 * @param string $id 源 ID.
	 * @return bool
	 */
	public function delete_source( string $id ): bool {
		$sources = $this->get_sources();
		foreach ( $sources as $index => $source ) {
			if ( is_array( $source ) && ( $source['id'] ?? '' ) === $id ) {
				if ( ! empty( $source['is_preset'] ) ) {
					return false;
				}
				unset( $sources[ $index ] );
				$sources              = array_values( $sources );
				$this->cached_sources = $sources;
				return update_option( self::OPTION_SOURCES, $sources, false );
			}
		}
		return false;
	}

	/**
	 * 启用或禁用更新源
	 *
	 * @param string $id      源 ID.
	 * @param bool   $enabled 是否启用.
	 * @return bool
	 */
	public function toggle_source( string $id, bool $enabled ): bool {
		$sources = $this->get_sources();
		foreach ( $sources as $index => $source ) {
			if ( is_array( $source ) && ( $source['id'] ?? '' ) === $id ) {
				$sources[ $index ]    = array_merge( $source, [ 'enabled' => $enabled ] );
				$this->cached_sources = $sources;
				return update_option( self::OPTION_SOURCES, $sources, false );
			}
		}
		return false;
	}

	/**
	 * 获取 AI 设置
	 *
	 * @return array<string, mixed>
	 */
	public function get_ai_settings(): array {
		return get_option(
			self::OPTION_AI_SETTINGS,
			[
				'enabled'         => false,
				'mode'            => 'disabled',
				'whitelist'       => [ 'api.openai.com', 'api.anthropic.com' ],
				'custom_endpoint' => '',
			]
		);
	}

	/**
	 * 更新 AI 设置
	 *
	 * @param array<string, mixed> $settings AI 设置.
	 * @return bool
	 */
	public function update_ai_settings( array $settings ): bool {
		$merged = wp_parse_args( $settings, $this->get_ai_settings() );
		return update_option( self::OPTION_AI_SETTINGS, $merged, false );
	}

	/**
	 * 是否启用调试模式
	 */
	public function is_debug(): bool {
		return (bool) $this->get( 'debug_mode', false );
	}

	/**
	 * 获取缓存 TTL
	 */
	public function get_cache_ttl(): int {
		return (int) $this->get( 'cache_ttl', 43200 );
	}

	/**
	 * 获取请求超时时间
	 */
	public function get_request_timeout(): int {
		return (int) $this->get( 'request_timeout', 10 );
	}

	/**
	 * 清除设置缓存
	 */
	public function clear_cache(): void {
		$this->cached_settings = null;
		$this->cached_sources  = null;
	}
}
