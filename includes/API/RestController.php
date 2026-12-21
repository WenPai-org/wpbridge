<?php
/**
 * 站点本地 REST API 控制器
 *
 * 提供站内管理员认证的更新源查询与连通检查接口（不含跨站发包与 Bridge API Key 分发）。
 *
 * @package WPBridge
 */

namespace WPBridge\API;

use WPBridge\Cache\CacheManager;
use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\Security\SafeHttpClient;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestController {

	const NAMESPACE = 'bridge/v1';

	private Settings $settings;
	private SourceManager $source_manager;
	private CacheManager $cache;

	public function __construct( Settings $settings ) {
		$this->settings       = $settings;
		$this->source_manager = new SourceManager( $settings );
		$this->cache          = new CacheManager();

		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/sources',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_sources' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/sources/(?P<id>[a-zA-Z0-9_-]+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_source' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
				'args'                => [
					'id' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/check/(?P<source_id>[a-zA-Z0-9_-]+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'check_source' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
				'args'                => [
					'source_id' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/plugins/(?P<slug>[a-z0-9-]+)/info',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_plugin_info' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
				'args'                => [
					'slug' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_title',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/themes/(?P<slug>[a-z0-9-]+)/info',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_theme_info' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
				'args'                => [
					'slug' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_title',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/wenpai-git/(?P<repo>[a-zA-Z0-9_-]+/(?!\.{1,2}/)[a-zA-Z0-9_.-]+)/releases',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_wenpai_git_releases' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
				'args'                => [
					'repo' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $param ): bool {
							return is_string( $param ) && 1 === preg_match( '/^[a-zA-Z0-9_-]+\/(?!\.{1,2}$)[a-zA-Z0-9_.-]+$/', $param );
						},
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/status',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_status' ],
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * 校验站内管理员权限与速率限制
	 *
	 * @return bool|\WP_Error
	 */
	public function check_api_permission( \WP_REST_Request $request ) {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			$logged_in = function_exists( 'is_user_logged_in' ) && is_user_logged_in();
			return new \WP_Error(
				'wpbridge_rest_forbidden',
				__( '仅站点管理员可访问更新源管理接口', 'wpbridge' ),
				[ 'status' => $logged_in ? 403 : 401 ]
			);
		}

		$rate_limit_result = $this->check_rate_limit( $request );
		if ( is_wp_error( $rate_limit_result ) ) {
			return $rate_limit_result;
		}

		return true;
	}

	/**
	 * @return true|\WP_Error
	 */
	private function check_rate_limit( \WP_REST_Request $request ) {
		$api_settings = $this->settings->get( 'api', [] );
		$rate_limit   = isset( $api_settings['rate_limit'] ) ? (int) $api_settings['rate_limit'] : 60;
		if ( $rate_limit <= 0 ) {
			return true;
		}

		$user_id   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$client_id = $user_id > 0 ? 'uid:' . $user_id : 'ip:' . $this->get_client_ip( $request );
		$cache_key = 'rate_limit_' . md5( $client_id );
		$current   = $this->cache->get( $cache_key );

		if ( false === $current ) {
			$this->cache->set( $cache_key, 1, 60 );
			return true;
		}

		if ( (int) $current >= $rate_limit ) {
			return new \WP_Error(
				'rate_limit_exceeded',
				__( '请求过于频繁，请稍后再试', 'wpbridge' ),
				[
					'status'                => 429,
					'retry_after'           => 60,
					'x-ratelimit-limit'     => $rate_limit,
					'x-ratelimit-remaining' => 0,
				]
			);
		}

		$this->cache->set( $cache_key, (int) $current + 1, 60 );
		return true;
	}

	private function get_client_ip( \WP_REST_Request $request ): string {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		if ( false === filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			$remote_addr = 'unknown';
		}

		$trusted_proxies = apply_filters( 'wpbridge_trusted_proxies', [] );
		if ( ! empty( $trusted_proxies ) && in_array( $remote_addr, $trusted_proxies, true ) ) {
			$forwarded = $request->get_header( 'X-Forwarded-For' );
			if ( ! empty( $forwarded ) ) {
				$ips          = array_map( 'trim', explode( ',', $forwarded ) );
				$forwarded_ip = sanitize_text_field( $ips[0] );
				return false !== filter_var( $forwarded_ip, FILTER_VALIDATE_IP ) ? $forwarded_ip : $remote_addr;
			}
		}

		return $remote_addr;
	}

	public function get_sources( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		$sources = $this->source_manager->get_enabled_sorted();
		$data    = array_map(
			static fn( $source ): array => [
				'id'        => $source->id,
				'name'      => $source->name,
				'type'      => $source->type,
				'item_type' => $source->item_type,
				'slug'      => $source->slug,
				'enabled'   => $source->enabled,
				'priority'  => $source->priority,
			],
			$sources
		);

		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => array_values( $data ),
				'total'   => count( $data ),
			]
		);
	}

	public function get_source( \WP_REST_Request $request ) {
		$id     = (string) $request->get_param( 'id' );
		$source = $this->source_manager->get( $id );

		if ( null === $source ) {
			return new \WP_Error(
				'source_not_found',
				__( '更新源不存在', 'wpbridge' ),
				[ 'status' => 404 ]
			);
		}

		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'id'        => $source->id,
					'name'      => $source->name,
					'type'      => $source->type,
					'api_url'   => $source->api_url,
					'item_type' => $source->item_type,
					'slug'      => $source->slug,
					'enabled'   => $source->enabled,
					'priority'  => $source->priority,
				],
			]
		);
	}

	public function check_source( \WP_REST_Request $request ) {
		$source_id = (string) $request->get_param( 'source_id' );
		$source    = $this->source_manager->get( $source_id );

		if ( null === $source ) {
			return new \WP_Error(
				'source_not_found',
				__( '更新源不存在', 'wpbridge' ),
				[ 'status' => 404 ]
			);
		}

		$checker = new \WPBridge\Cache\HealthChecker();
		$status  = $checker->check( $source, true );

		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'source_id'     => $source_id,
					'status'        => $status->status,
					'response_time' => $status->response_time,
					'error'         => $status->error,
					'checked_at'    => current_time( 'c' ),
				],
			]
		);
	}

	public function get_plugin_info( \WP_REST_Request $request ) {
		return $this->resolve_item_info( (string) $request->get_param( 'slug' ), 'plugin' );
	}

	public function get_theme_info( \WP_REST_Request $request ) {
		return $this->resolve_item_info( (string) $request->get_param( 'slug' ), 'theme' );
	}

	private function resolve_item_info( string $slug, string $item_type ) {
		$cache_key = $item_type . '_info_' . $slug;
		$cached    = $this->cache->get( $cache_key );
		if ( false !== $cached ) {
			return new \WP_REST_Response(
				[
					'success' => true,
					'data'    => $cached,
					'cached'  => true,
				]
			);
		}

		$info = null;
		foreach ( $this->source_manager->get_enabled_sorted() as $source ) {
			if ( $source->item_type !== $item_type || ( '' !== $source->slug && $source->slug !== $slug ) ) {
				continue;
			}
			$handler = $source->get_handler();
			if ( null === $handler ) {
				continue;
			}
			try {
				$info = $handler->get_info( $slug );
				if ( null !== $info ) {
					break;
				}
			} catch ( \Exception $e ) {
				Logger::debug(
					'获取项目信息失败',
					[
						'type'   => $item_type,
						'slug'   => $slug,
						'source' => $source->id,
						'error'  => $e->getMessage(),
					]
				);
			}
		}

		if ( null === $info ) {
			return new \WP_Error(
				$item_type . '_not_found',
				'theme' === $item_type ? __( '未找到主题信息', 'wpbridge' ) : __( '未找到插件信息', 'wpbridge' ),
				[ 'status' => 404 ]
			);
		}

		$this->cache->set( $cache_key, $info, $this->settings->get_cache_ttl() );

		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => $info,
				'cached'  => false,
			]
		);
	}

	public function get_wenpai_git_releases( \WP_REST_Request $request ) {
		$repo      = (string) $request->get_param( 'repo' );
		$cache_key = 'wenpai_git_' . md5( $repo );
		$cached    = $this->cache->get( $cache_key );

		if ( false !== $cached ) {
			return new \WP_REST_Response(
				[
					'success' => true,
					'data'    => $cached,
					'cached'  => true,
				]
			);
		}

		$api_url  = 'https://git.wenpai.org/api/v1/repos/' . $repo . '/releases';
		$response = SafeHttpClient::request(
			$api_url,
			[
				'method'  => 'GET',
				'timeout' => $this->settings->get_request_timeout(),
				'headers' => [ 'Accept' => 'application/json' ],
			]
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'api_error', $response->get_error_message(), [ 'status' => 502 ] );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return new \WP_Error(
				'api_error',
				sprintf( /* translators: %d: HTTP response status code */ __( '菲码源库 API 返回错误: %d', 'wpbridge' ), $status_code ),
				[ 'status' => $status_code ]
			);
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $data ) ) {
			return new \WP_Error( 'json_error', __( 'JSON 解析失败', 'wpbridge' ), [ 'status' => 500 ] );
		}

		$releases = array_map(
			static function ( $release ): array {
				return [
					'id'           => $release['id'] ?? 0,
					'tag_name'     => $release['tag_name'] ?? '',
					'name'         => $release['name'] ?? '',
					'body'         => wp_kses_post( $release['body'] ?? '' ),
					'draft'        => $release['draft'] ?? false,
					'prerelease'   => $release['prerelease'] ?? false,
					'created_at'   => $release['created_at'] ?? '',
					'published_at' => $release['published_at'] ?? '',
					'assets'       => array_map(
						static fn( $asset ): array => [
							'name'           => $asset['name'] ?? '',
							'size'           => $asset['size'] ?? 0,
							'download_url'   => $asset['browser_download_url'] ?? '',
							'download_count' => $asset['download_count'] ?? 0,
						],
						$release['assets'] ?? []
					),
				];
			},
			$data
		);

		$this->cache->set( $cache_key, $releases, $this->settings->get_cache_ttl() );

		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => $releases,
				'cached'  => false,
			]
		);
	}

	public function get_status( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'version'     => WPBRIDGE_VERSION,
					'api_version' => 'v1',
					'endpoints'   => [
						'sources'    => rest_url( self::NAMESPACE . '/sources' ),
						'check'      => rest_url( self::NAMESPACE . '/check/{source_id}' ),
						'plugins'    => rest_url( self::NAMESPACE . '/plugins/{slug}/info' ),
						'themes'     => rest_url( self::NAMESPACE . '/themes/{slug}/info' ),
						'wenpai_git' => rest_url( self::NAMESPACE . '/wenpai-git/{repo}/releases' ),
					],
					'timestamp'   => current_time( 'c' ),
				],
			]
		);
	}
}
