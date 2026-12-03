<?php
/**
 * REST API 控制器
 *
 * @package WPBridge
 */

namespace WPBridge\API;

use WPBridge\Security\SafeHttpClient;

use WPBridge\Core\Settings;
use WPBridge\Core\Logger;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\Cache\CacheManager;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/RestEndpointsTrait.php';

/**
 * REST API 控制器类
 */
class RestController {
	use RestEndpointsTrait;

	/**
	 * API 命名空间
	 *
	 * @var string
	 */
	const NAMESPACE = 'bridge/v1';

	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 源管理器
	 *
	 * @var SourceManager
	 */
	private SourceManager $source_manager;

	/**
	 * 缓存管理器
	 *
	 * @var CacheManager
	 */
	private CacheManager $cache;

	/**
	 * 构造函数
	 *
	 * @param Settings $settings 设置实例
	 */
	public function __construct( Settings $settings ) {
		$this->settings       = $settings;
		$this->source_manager = new SourceManager( $settings );
		$this->cache          = new CacheManager();

		$this->init_hooks();
	}

	/**
	 * 初始化钩子
	 */
	private function init_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * 注册路由
	 */
	public function register_routes(): void {
		// 获取所有更新源
		register_rest_route(
			self::NAMESPACE,
			'/sources',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_sources' ],
				'permission_callback' => [ $this, 'check_api_permission' ],
			]
		);

		// 获取单个更新源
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

		// 检查更新源状态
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

		// 获取插件信息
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

		// 获取主题信息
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

		// 菲码源库 Releases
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
						'validate_callback' => function ( $param ) {
							// 第二段拒绝 . 和 ..，防止拼进远端 API 路径时发生路径穿越。
							return is_string( $param ) && 1 === preg_match( '/^[a-zA-Z0-9_-]+\/(?!\.{1,2}$)[a-zA-Z0-9_.-]+$/', $param );
						},
					],
				],
			]
		);

		// API 状态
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
	 * 检查 API 权限
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return bool|\WP_Error
	 */
	public function check_api_permission( \WP_REST_Request $request ) {
		$api_settings = $this->settings->get( 'api', [] );

		// 检查 API 是否启用
		if ( empty( $api_settings['enabled'] ) ) {
			return new \WP_Error(
				'api_disabled',
				__( 'API 未启用', 'wpbridge' ),
				[ 'status' => 403 ]
			);
		}

		// M3: 默认要求认证，除非显式关闭
		$require_auth = $api_settings['require_auth'] ?? true;
		if ( $require_auth ) {
			$api_key = $this->get_api_key_from_request( $request );

			if ( empty( $api_key ) ) {
				return new \WP_Error(
					'missing_api_key',
					__( '缺少 API Key', 'wpbridge' ),
					[ 'status' => 401 ]
				);
			}

			if ( ! $this->validate_api_key( $api_key ) ) {
				return new \WP_Error(
					'invalid_api_key',
					__( '无效的 API Key', 'wpbridge' ),
					[ 'status' => 401 ]
				);
			}
		}

		// 检查速率限制
		$rate_limit_result = $this->check_rate_limit( $request );
		if ( is_wp_error( $rate_limit_result ) ) {
			return $rate_limit_result;
		}

		return true;
	}

	/**
	 * 检查速率限制
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return true|\WP_Error
	 */
	private function check_rate_limit( \WP_REST_Request $request ) {
		$api_settings = $this->settings->get( 'api', [] );
		$rate_limit   = $api_settings['rate_limit'] ?? 60; // 默认每分钟 60 次

		if ( $rate_limit <= 0 ) {
			return true; // 无限制
		}

		// 获取客户端标识
		$client_id = $this->get_client_identifier( $request );
		$cache_key = 'rate_limit_' . md5( $client_id );

		$current = $this->cache->get( $cache_key );

		if ( false === $current ) {
			$this->cache->set( $cache_key, 1, 60 );
			return true;
		}

		if ( $current >= $rate_limit ) {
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

		$this->cache->set( $cache_key, $current + 1, 60 );

		return true;
	}

	/**
	 * 获取单个更新源
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_source( \WP_REST_Request $request ) {
		$id     = $request->get_param( 'id' );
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

	/**
	 * 获取插件信息
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_plugin_info( \WP_REST_Request $request ) {
		$slug      = $request->get_param( 'slug' );
		$cache_key = 'plugin_info_' . $slug;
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

		$info = $this->lookup_item_info_from_sources( 'plugin', $slug );
		if ( null === $info ) {
			return new \WP_Error(
				'plugin_not_found',
				__( '未找到插件信息', 'wpbridge' ),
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

	/**
	 * 获取主题信息
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_theme_info( \WP_REST_Request $request ) {
		$slug      = $request->get_param( 'slug' );
		$cache_key = 'theme_info_' . $slug;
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

		$info = $this->lookup_item_info_from_sources( 'theme', $slug );
		if ( null === $info ) {
			return new \WP_Error(
				'theme_not_found',
				__( '未找到主题信息', 'wpbridge' ),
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

	/**
	 * 获取菲码源库 Releases
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_wenpai_git_releases( \WP_REST_Request $request ) {
		$repo      = $request->get_param( 'repo' );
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
				'headers' => [
					'Accept' => 'application/json',
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'api_error',
				$response->get_error_message(),
				[ 'status' => 502 ]
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code !== 200 ) {
			return new \WP_Error(
				'api_error',
				sprintf( /* translators: %d: HTTP response status code */ __( '菲码源库 API 返回错误: %d', 'wpbridge' ), $status_code ),
				[ 'status' => $status_code ]
			);
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return new \WP_Error(
				'json_error',
				__( 'JSON 解析失败', 'wpbridge' ),
				[ 'status' => 500 ]
			);
		}

		$releases = $this->format_wenpai_git_releases( $data );
		$this->cache->set( $cache_key, $releases, $this->settings->get_cache_ttl() );

		return new \WP_REST_Response(
			[
				'success' => true,
				'data'    => $releases,
				'cached'  => false,
			]
		);
	}
}
