<?php
/**
 * WooCommerce API Manager 许可与实例通信 Trait
 *
 * @package WPBridge
 * @since 0.9.7
 */

declare(strict_types=1);

namespace WPBridge\Commercial\Vendors;

use WPBridge\Core\Logger;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WooCommerceApiManagerTrait {

	/**
	 * WC AM: 激活授权
	 *
	 * @param int    $product_id       产品 ID
	 * @param string $software_version 当前版本（可选）
	 * @return array|null
	 */
	public function wc_am_activate( int $product_id, string $software_version = '' ): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		$params = [
			'product_id' => $product_id,
			'instance'   => $this->get_or_create_instance(),
			'object'     => $this->get_object(),
		];

		if ( ! empty( $software_version ) ) {
			$params['software_version'] = $software_version;
		}

		return $this->wc_am_request( 'activate', $params );
	}

	/**
	 * WC AM: 查询授权状态
	 *
	 * @param int $product_id 产品 ID（可选）
	 * @return array|null
	 */
	public function wc_am_status( int $product_id = 0 ): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		$params = [
			'instance' => $this->get_or_create_instance(),
			'object'   => $this->get_object(),
		];

		if ( $product_id > 0 ) {
			$params['product_id'] = $product_id;
		}

		return $this->wc_am_request( 'status', $params );
	}

	/**
	 * 获取站点域名（不含 scheme）
	 *
	 * @return string
	 */
	protected function get_object(): string {
		return str_ireplace( [ 'http://', 'https://' ], '', home_url() );
	}

	/**
	 * 获取或创建站点实例 ID
	 *
	 * @return string
	 */
	protected function get_or_create_instance(): string {
		if ( ! empty( $this->config['instance'] ) && is_string( $this->config['instance'] ) ) {
			return $this->config['instance'];
		}

		$option_key = 'wpbridge_instance_' . $this->vendor_id;
		$instance   = get_option( $option_key );

		if ( empty( $instance ) ) {
			$instance = wp_generate_uuid4();
			update_option( $option_key, $instance, false );
		}

		return $instance;
	}

	/**
	 * 生成实例 ID
	 *
	 * @return string
	 */
	protected function generate_instance_id(): string {
		return $this->get_or_create_instance();
	}

	/**
	 * WC AM 统一请求方法
	 *
	 * @param string $action WC AM action
	 * @param array  $params 额外参数
	 * @return array|null
	 */
	protected function wc_am_request( string $action, array $params = [] ): ?array {
		$base_params = [
			'wc-api'       => 'wc-am-api',
			'wc_am_action' => $action,
			'api_key'      => $this->config['license_key'],
		];

		$url = add_query_arg(
			array_merge( $base_params, $params ),
			trailingslashit( $this->config['api_url'] )
		);

		$response = $this->http_request(
			$url,
			[
				'method'    => 'GET',
				'timeout'   => $this->config['timeout'],
				'sslverify' => true,
				'headers'   => [ 'Accept' => 'application/json' ],
			]
		);

		if ( is_wp_error( $response ) ) {
			Logger::error(
				"WC AM {$action} failed",
				[
					'vendor' => $this->get_id(),
					'error'  => $response->get_error_message(),
				]
			);
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			Logger::warning(
				"WC AM {$action} non-200",
				[
					'vendor' => $this->get_id(),
					'code'   => $code,
				]
			);
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			Logger::error(
				"WC AM {$action} invalid JSON",
				[
					'vendor' => $this->get_id(),
				]
			);
			return null;
		}

		return $data;
	}

	/**
	 * WC AM: 解除产品激活
	 *
	 * @param int $product_id 产品 ID
	 * @return array|null
	 */
	public function wc_am_deactivate( int $product_id ): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		return $this->wc_am_request(
			'deactivate',
			[
				'product_id' => $product_id,
				'instance'   => $this->get_or_create_instance(),
				'object'     => $this->get_object(),
			]
		);
	}

	/**
	 * WC AM: 验证 Key 有效性
	 *
	 * @return array|null
	 */
	public function wc_am_verify_key(): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		return $this->wc_am_request(
			'verify_api_key_is_active',
			[
				'instance' => $this->get_or_create_instance(),
				'object'   => $this->get_object(),
			]
		);
	}

	/**
	 * WC AM: 获取已购产品列表
	 *
	 * @return array|null
	 */
	public function wc_am_product_list(): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		return $this->wc_am_request(
			'product_list',
			[
				'instance' => $this->get_or_create_instance(),
				'object'   => $this->get_object(),
			]
		);
	}

	/**
	 * WC AM: 检查产品更新
	 *
	 * @param int    $product_id  产品 ID
	 * @param string $slug        插件 slug
	 * @param string $plugin_name 插件 basename
	 * @param string $version     当前版本
	 * @return array|null
	 */
	public function wc_am_update( int $product_id, string $slug, string $plugin_name, string $version ): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		return $this->wc_am_request(
			'update',
			[
				'product_id'  => $product_id,
				'slug'        => $slug,
				'plugin_name' => $plugin_name,
				'version'     => $version,
				'instance'    => $this->get_or_create_instance(),
				'object'      => $this->get_object(),
			]
		);
	}

	/**
	 * WC AM: 获取插件详情
	 *
	 * @param int    $product_id 产品 ID
	 * @param string $slug       插件 slug
	 * @return array|null
	 */
	public function wc_am_information( int $product_id, string $slug ): ?array {
		if ( $this->config['auth_mode'] !== 'wc_am' ) {
			return null;
		}

		return $this->wc_am_request(
			'information',
			[
				'product_id'  => $product_id,
				'slug'        => $slug,
				'plugin_name' => $slug . '/' . $slug . '.php',
				'instance'    => $this->get_or_create_instance(),
				'object'      => $this->get_object(),
			]
		);
	}
}
