<?php
/**
 * WordPress 6.9+ Core Abilities and EcoServiceGuard bridge for WPBridge.
 *
 * Exposes a single read-only diagnostic ability (`wpbridge/status`) gated by
 * `manage_options` and returning sanitized update-source configuration only.
 *
 * @package WPBridge
 * @since   1.4.0
 */

namespace WPBridge\API;

use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\\Abilities', false ) ) {

	/**
	 * Read-only WP 6.9+ Ability and canonical EcoServiceGuard helper.
	 */
	final class Abilities {

		const CATEGORY       = 'wenpai';
		const ABILITY_STATUS = 'wpbridge/status';
		const ECO_OPTION_KEY = 'wpbridge_eco_services';

		/**
		 * Canonical WenPai EcosystemCatalog service IDs consumed by WPBridge.
		 *
		 * @var array<int, string>
		 */
		const DECLARED_SERVICES = [
			'wpbridge_updates',
		];

		/**
		 * Cached EcoServiceGuard singleton.
		 *
		 * @var \WenPai\PluginCore\Ecosystem\EcoServiceGuard|null
		 */
		private static $eco_guard = null;

		/**
		 * Register WP 6.9+ Abilities API hooks when WordPress loads.
		 *
		 * @return void
		 */
		public static function register_hooks(): void {
			if ( ! function_exists( 'add_action' ) ) {
				return;
			}
			add_action( 'wp_abilities_api_categories_init', [ __CLASS__, 'register_category' ] );
			add_action( 'wp_abilities_api_init', [ __CLASS__, 'register_abilities' ], 20 );
		}

		/**
		 * Return the shared EcoServiceGuard instance for WPBridge canonical services.
		 *
		 * @param bool $fresh Force re-instantiation (for unit tests).
		 * @return \WenPai\PluginCore\Ecosystem\EcoServiceGuard|null
		 */
		public static function eco_service_guard( bool $fresh = false ): ?\WenPai\PluginCore\Ecosystem\EcoServiceGuard {
			if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) ) {
				$core_loader = dirname( __DIR__, 2 ) . '/lib/wenpai-admin-ui/core/load.php';
				if ( is_readable( $core_loader ) ) {
					require_once $core_loader;
				}
				if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) && function_exists( 'wenpai_plugin_core_boot' ) ) {
					wenpai_plugin_core_boot();
				}
			}
			if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) ) {
				return null;
			}
			if ( $fresh || null === self::$eco_guard ) {
				self::$eco_guard = new \WenPai\PluginCore\Ecosystem\EcoServiceGuard(
					'wpbridge',
					self::DECLARED_SERVICES,
					[
						'option_key' => self::ECO_OPTION_KEY,
						'env_prefix' => 'WPBRIDGE',
					]
				);
			}
			return self::$eco_guard;
		}

		/**
		 * Check whether a declared canonical ecosystem service is currently enabled.
		 *
		 * @param string $service_id Canonical EcosystemCatalog service ID.
		 * @return bool
		 */
		public static function is_eco_service_enabled( string $service_id ): bool {
			$guard = self::eco_service_guard();
			if ( null === $guard ) {
				return in_array( $service_id, self::DECLARED_SERVICES, true );
			}
			return $guard->is_service_enabled( $service_id );
		}

		/**
		 * Register `wenpai` ability category on `wp_abilities_api_categories_init`.
		 *
		 * @return void
		 */
		public static function register_category(): void {
			if ( ! function_exists( 'wp_register_ability_category' ) ) {
				return;
			}
			if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY ) ) {
				return;
			}
			wp_register_ability_category(
				self::CATEGORY,
				[
					'label'       => function_exists( '__' ) ? __( '文派生态', 'wpbridge' ) : '文派生态',
					'description' => function_exists( '__' ) ? __( '文派开源插件只读运行状态与诊断能力。', 'wpbridge' ) : '文派开源插件只读运行状态与诊断能力。',
				]
			);
		}

		/**
		 * Register read-only `wpbridge/status` ability on `wp_abilities_api_init`.
		 *
		 * @return void
		 */
		public static function register_abilities(): void {
			if ( ! function_exists( 'wp_register_ability' ) ) {
				return;
			}
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( self::ABILITY_STATUS ) ) {
				return;
			}
			wp_register_ability(
				self::ABILITY_STATUS,
				[
					'label'               => function_exists( '__' ) ? __( '文派云桥状态诊断', 'wpbridge' ) : '文派云桥状态诊断',
					'description'         => function_exists( '__' )
						? __( '返回文派云桥版本、更新注册表主机、已启用更新源列表与生态服务状态。只读，不返回任何令牌、密钥或授权凭据。', 'wpbridge' )
						: '返回文派云桥版本、更新注册表主机、已启用更新源列表与生态服务状态。只读，不返回任何令牌、密钥或授权凭据。',
					'category'            => self::CATEGORY,
					'input_schema'        => [
						'type'                 => 'object',
						'properties'           => [],
						'additionalProperties' => false,
					],
					'output_schema'       => [
						'type'                 => 'object',
						'additionalProperties' => true,
					],
					'permission_callback' => [ __CLASS__, 'check_permission' ],
					'execute_callback'    => [ __CLASS__, 'execute_status' ],
					'meta'                => [
						'public'       => true,
						'show_in_rest' => true,
						'annotations'  => [
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						],
						'mcp'          => [
							'public' => true,
						],
					],
				]
			);
		}

		/**
		 * Require `manage_options` capability for diagnostic ability access.
		 *
		 * @return bool
		 */
		public static function check_permission(): bool {
			return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
		}

		/**
		 * Execute `wpbridge/status` and return sanitized non-secret state only.
		 *
		 * @param array<string, mixed> $input Optional input payload (unused).
		 * @return array<string, mixed>
		 */
		public static function execute_status( $input = [] ): array {
			unset( $input );

			$kit_info  = function_exists( 'wenpai_admin_ui_info' ) ? wenpai_admin_ui_info() : [];
			$core_info = function_exists( 'wenpai_plugin_core_info' ) ? wenpai_plugin_core_info() : [];

			$sources    = self::collect_sources_summary();
			$eco_states = [];
			foreach ( self::DECLARED_SERVICES as $sid ) {
				$eco_states[ $sid ] = self::is_eco_service_enabled( $sid );
			}

			return [
				'plugin'                 => 'wpbridge',
				'version'                => defined( 'WPBRIDGE_VERSION' ) ? (string) WPBRIDGE_VERSION : '',
				'active'                 => true,
				'kit_version'            => isset( $kit_info['version'] ) ? (string) $kit_info['version'] : '',
				'core_version'           => isset( $core_info['version'] ) ? (string) $core_info['version'] : '',
				'registry_endpoint_host' => self::resolve_registry_host(),
				'active_update_sources'  => $sources['active'],
				'active_source_count'    => count( $sources['active'] ),
				'total_source_count'     => $sources['total'],
				'eco_services'           => $eco_states,
			];
		}

		/**
		 * Resolve configured update registry host without exposing paths or credentials.
		 *
		 * @return string
		 */
		private static function resolve_registry_host(): string {
			$default_url = class_exists( '\WPBridge_Updater', false )
				? (string) \WPBridge_Updater::API_URL
				: 'https://updates.wenpai.net/api/v1';

			$url = $default_url;
			if ( function_exists( 'apply_filters' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai updater API URL filter.
				$filtered = apply_filters( 'wenpai_updater_api_url', $default_url, 'wpbridge' );
				if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
					$url = trim( $filtered );
				}
			}

			$host = self::extract_host( $url );
			return '' !== $host ? $host : 'updates.wenpai.net';
		}

		/**
		 * Collect sanitized active update sources (zero tokens, keys, or URL credentials).
		 *
		 * @return array{active: array<int, array<string, mixed>>, total: int}
		 */
		private static function collect_sources_summary(): array {
			$raw_sources = [];
			if ( class_exists( SourceRegistry::class ) ) {
				try {
					$registry    = new SourceRegistry();
					$raw_sources = $registry->get_all();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			if ( empty( $raw_sources ) && class_exists( Settings::class ) ) {
				try {
					$settings    = new Settings();
					$raw_sources = $settings->get_sources();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			if ( empty( $raw_sources ) && function_exists( 'get_option' ) ) {
				$stored = get_option( 'wpbridge_source_registry', [] );
				if ( is_array( $stored ) && ! empty( $stored ) ) {
					$raw_sources = $stored;
				} else {
					$legacy      = get_option( 'wpbridge_sources', [] );
					$raw_sources = is_array( $legacy ) ? $legacy : [];
				}
			}

			$active = [];
			$total  = 0;

			foreach ( $raw_sources as $source ) {
				if ( ! is_array( $source ) ) {
					continue;
				}
				++$total;
				if ( empty( $source['enabled'] ) ) {
					continue;
				}
				$url_candidate = '';
				if ( isset( $source['api_url'] ) && is_string( $source['api_url'] ) ) {
					$url_candidate = $source['api_url'];
				} elseif ( isset( $source['url'] ) && is_string( $source['url'] ) ) {
					$url_candidate = $source['url'];
				}
				$active[] = [
					'source_key' => (string) ( $source['source_key'] ?? $source['id'] ?? '' ),
					'name'       => (string) ( $source['name'] ?? '' ),
					'type'       => (string) ( $source['type'] ?? '' ),
					'host'       => self::extract_host( $url_candidate ),
					'priority'   => isset( $source['priority'] ) ? (int) $source['priority'] : 10,
				];
			}

			return [
				'active' => $active,
				'total'  => $total,
			];
		}

		/**
		 * Extract lowercase host name from a URL string without userinfo, path, or query.
		 *
		 * @param string $url Candidate URL.
		 * @return string
		 */
		private static function extract_host( string $url ): string {
			$url = trim( $url );
			if ( '' === $url ) {
				return '';
			}
			$host = function_exists( 'wp_parse_url' )
				? wp_parse_url( $url, PHP_URL_HOST )
				: parse_url( $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Offline fallback when WP runtime is not loaded.
			return is_string( $host ) ? strtolower( trim( $host ) ) : '';
		}
	}
}
