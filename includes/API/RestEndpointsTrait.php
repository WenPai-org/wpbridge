<?php
/**
 * REST API authentication, rate-limit, and endpoint helpers for RestController.
 *
 * @package WPBridge
 */

namespace WPBridge\API;

use WPBridge\Core\Logger;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API 辅助与端点实现 Trait
 */
trait RestEndpointsTrait {
	/**
	 * 从请求中获取 API Key
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return string
	 */
	private function get_api_key_from_request( \WP_REST_Request $request ): string {
		// 优先从 Header 获取
		$auth_header = $request->get_header( 'X-WPBridge-API-Key' );
		if ( ! empty( $auth_header ) ) {
			return sanitize_text_field( $auth_header );
		}

		// 从 Authorization Bearer 获取
		$auth_header = $request->get_header( 'Authorization' );
		if ( ! empty( $auth_header ) && strpos( $auth_header, 'Bearer ' ) === 0 ) {
			return sanitize_text_field( substr( $auth_header, 7 ) );
		}

		// 从查询参数获取（不推荐，记录警告）
		$api_key = $request->get_param( 'api_key' );
		if ( ! empty( $api_key ) ) {
			Logger::warning(
				'API Key 通过 URL 参数传递，建议使用 Header 方式',
				[
					'ip' => $this->get_client_ip( $request ),
				]
			);
			return sanitize_text_field( $api_key );
		}

		return '';
	}

	/**
	 * 验证 API Key
	 *
	 * @param string $api_key API Key
	 * @return bool
	 */
	private function validate_api_key( string $api_key ): bool {
		$api_settings = $this->settings->get( 'api', [] );
		$valid_keys   = $api_settings['keys'] ?? [];

		foreach ( $valid_keys as $key_data ) {
			// 使用 password_verify 验证哈希
			if ( isset( $key_data['key_hash'] ) && password_verify( $api_key, $key_data['key_hash'] ) ) {
				// 检查是否过期
				if ( ! empty( $key_data['expires_at'] ) ) {
					if ( strtotime( $key_data['expires_at'] ) < time() ) {
						return false;
					}
				}

				// 记录使用（使用缓存批量更新）
				$this->record_api_key_usage( $key_data['id'] );

				return true;
			}
		}

		return false;
	}

	/**
	 * 记录 API Key 使用
	 *
	 * @param string $key_id Key ID
	 */
	private function record_api_key_usage( string $key_id ): void {
		// 使用缓存记录，避免频繁写入数据库
		$cache_key = 'api_usage_' . $key_id;
		$count     = $this->cache->get( $cache_key );

		if ( false === $count ) {
			$count = 0;
		}

		++$count;
		$this->cache->set( $cache_key, $count, 300 );

		// 每 50 次批量写入数据库
		if ( $count >= 50 ) {
			$this->flush_usage_to_db( $key_id, $count );
			$this->cache->set( $cache_key, 0, 300 );
		}
	}

	/**
	 * 将使用统计写入数据库
	 *
	 * @param string $key_id Key ID
	 * @param int    $count  使用次数
	 */
	private function flush_usage_to_db( string $key_id, int $count ): void {
		$api_settings = $this->settings->get( 'api', [] );
		$keys         = $api_settings['keys'] ?? [];

		foreach ( $keys as $index => $key ) {
			if ( $key['id'] === $key_id ) {
				$keys[ $index ]['last_used']   = current_time( 'mysql' );
				$keys[ $index ]['usage_count'] = ( $key['usage_count'] ?? 0 ) + $count;
				break;
			}
		}

		$api_settings['keys'] = $keys;
		$this->settings->set( 'api', $api_settings );
	}

	/**
	 * 获取客户端标识
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return string
	 */
	private function get_client_identifier( \WP_REST_Request $request ): string {
		// 优先使用 API Key
		$api_key = $this->get_api_key_from_request( $request );
		if ( ! empty( $api_key ) ) {
			return 'key:' . md5( $api_key );
		}

		// 使用 IP 地址
		return 'ip:' . $this->get_client_ip( $request );
	}

	/**
	 * 获取客户端 IP 地址
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return string
	 */
	private function get_client_ip( \WP_REST_Request $request ): string {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		if ( false === filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			$remote_addr = 'unknown';
		}

		// 检查是否配置了可信代理
		$trusted_proxies = apply_filters( 'wpbridge_trusted_proxies', [] );

		if ( ! empty( $trusted_proxies ) ) {
			// 只有当请求来自可信代理时才信任 X-Forwarded-For
			if ( in_array( $remote_addr, $trusted_proxies, true ) ) {
				$forwarded = $request->get_header( 'X-Forwarded-For' );
				if ( ! empty( $forwarded ) ) {
					// 取第一个非代理 IP
					$ips = array_map( 'trim', explode( ',', $forwarded ) );
					$forwarded_ip = sanitize_text_field( $ips[0] );
					return false !== filter_var( $forwarded_ip, FILTER_VALIDATE_IP ) ? $forwarded_ip : $remote_addr;
				}
			}
		}

		return $remote_addr;
	}

	/**
	 * 获取所有更新源
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response
	 */
	public function get_sources( \WP_REST_Request $request ): \WP_REST_Response {
		$sources = $this->source_manager->get_enabled_sorted();

		$data = array_map(
			function ( $source ) {
				return [
					'id'        => $source->id,
					'name'      => $source->name,
					'type'      => $source->type,
					'item_type' => $source->item_type,
					'slug'      => $source->slug,
					'enabled'   => $source->enabled,
					'priority'  => $source->priority,
				];
			},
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

	/**
	 * 检查更新源状态
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function check_source( \WP_REST_Request $request ) {
		$source_id = $request->get_param( 'source_id' );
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

	/**
	 * 获取 API 状态
	 *
	 * @param \WP_REST_Request $request 请求对象
	 * @return \WP_REST_Response
	 */
	public function get_status( \WP_REST_Request $request ): \WP_REST_Response {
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

	/**
	 * 从已启用更新源中查找插件或主题信息
	 *
	 * @param string $item_type 项目类型（plugin 或 theme）
	 * @param string $slug      项目标识
	 * @return mixed
	 */
	private function lookup_item_info_from_sources( string $item_type, string $slug ) {
		$sources   = $this->source_manager->get_enabled_sorted();
		$info      = null;
		$error_msg = 'theme' === $item_type ? '获取主题信息失败' : '获取插件信息失败';

		foreach ( $sources as $source ) {
			if ( $source->item_type !== $item_type ) {
				continue;
			}

			if ( ! empty( $source->slug ) && $source->slug !== $slug ) {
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
					$error_msg,
					[
						'slug'   => $slug,
						'source' => $source->id,
						'error'  => $e->getMessage(),
					]
				);
			}
		}

		return $info;
	}

	/**
	 * 格式化菲码源库 Releases 列表
	 *
	 * @param array $data 原始 Release 数组
	 * @return array
	 */
	private function format_wenpai_git_releases( array $data ): array {
		return array_map(
			function ( $release ) {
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
						function ( $asset ) {
							return [
								'name'           => $asset['name'] ?? '',
								'size'           => $asset['size'] ?? 0,
								'download_url'   => $asset['browser_download_url'] ?? '',
								'download_count' => $asset['download_count'] ?? 0,
							];
						},
						$release['assets'] ?? []
					),
				];
			},
			$data
		);
	}
}
