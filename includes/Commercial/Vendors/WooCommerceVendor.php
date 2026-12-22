<?php
/**
 * WooCommerce API Manager 供应商
 *
 * 支持使用 WooCommerce API Manager 的 GPL 插件商店
 * 大部分 GPL 分发商店都使用此方案
 *
 * @package WPBridge
 * @since 0.9.7
 */

declare(strict_types=1);

namespace WPBridge\Commercial\Vendors;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerceVendor 类
 *
 * 支持的 API 端点：
 * - WooCommerce API Manager v2
 * - WooCommerce Software Add-on
 * - 类似的 WC 扩展
 */
class WooCommerceVendor extends AbstractVendor {

	use WooCommerceProductSyncTrait;
	use WooCommerceUpdateTrait;
	use WooCommerceApiManagerTrait;

	/**
	 * 供应商 ID
	 *
	 * @var string
	 */
	protected string $vendor_id;

	/**
	 * 供应商名称
	 *
	 * @var string
	 */
	protected string $vendor_name;

	/**
	 * 构造函数
	 *
	 * @param string $vendor_id   供应商 ID
	 * @param string $vendor_name 供应商名称
	 * @param array  $config      配置
	 */
	public function __construct( string $vendor_id, string $vendor_name, array $config = [] ) {
		$this->vendor_id   = $vendor_id;
		$this->vendor_name = $vendor_name;
		parent::__construct( $config );
	}

	/**
	 * 获取默认配置
	 *
	 * @return array
	 */
	protected function get_default_config(): array {
		return array_merge(
			parent::get_default_config(),
			[
				'auth_mode'         => 'consumer_key', // consumer_key | wc_am
				'api_version'       => 'v2',
				'product_id'        => '',
				'instance'          => '',
				'email'             => '',
				'license_key'       => '',
				'use_rest_api'      => true,
				'products_endpoint' => '/wp-json/wc/v3/products',
				'download_endpoint' => '/wp-json/wc-am/v2/download',
			]
		);
	}

	/**
	 * 获取供应商 ID
	 *
	 * @return string
	 */
	public function get_id(): string {
		return $this->vendor_id;
	}

	/**
	 * 获取供应商信息
	 *
	 * @return array
	 */
	public function get_info(): array {
		return [
			'id'           => $this->vendor_id,
			'name'         => $this->vendor_name,
			'url'          => $this->config['api_url'],
			'api_type'     => 'wc_am',
			'api_version'  => $this->config['api_version'],
			'auth_mode'    => $this->config['auth_mode'],
			'requires_key' => true,
		];
	}

	/**
	 * 获取请求头
	 *
	 * @return array
	 */
	protected function get_request_headers(): array {
		$headers = parent::get_request_headers();

		// WC AM 模式不发 Authorization header（用 query params 认证）
		if ( $this->config['auth_mode'] === 'wc_am' ) {
			return $headers;
		}

		// Consumer Key 模式：WooCommerce REST API Basic Auth
		if ( ! empty( $this->config['api_key'] ) && ! empty( $this->config['api_secret'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode(
				$this->config['api_key'] . ':' . $this->config['api_secret']
			);
		}

		return $headers;
	}

	/**
	 * 验证供应商授权
	 *
	 * @return bool
	 */
	public function verify_credentials(): bool {
		$cache_key = 'credentials_valid';
		$cached    = $this->get_cache( $cache_key );

		if ( $cached !== null ) {
			return (bool) $cached;
		}

		if ( $this->config['auth_mode'] === 'wc_am' ) {
			$response = $this->wc_am_verify_key();
			$valid    = ! empty( $response['success'] );
		} else {
			$response = $this->api_request(
				$this->config['products_endpoint'],
				[
					'per_page' => 1,
					'status'   => 'publish',
				]
			);
			$valid    = $response !== null;
		}

		// 成功缓存 12 小时，失败只缓存 5 分钟（避免临时网络问题长期阻塞）
		$this->set_cache( $cache_key, $valid, $valid ? 43200 : 300 );

		return $valid;
	}
}
