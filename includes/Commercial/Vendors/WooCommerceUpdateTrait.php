<?php
/**
 * WooCommerce 供应商更新检查与下载解析 Trait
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

trait WooCommerceUpdateTrait {

	/**
	 * 检查插件更新
	 *
	 * @param string $slug            插件 slug
	 * @param string $current_version 当前版本
	 * @return array|null
	 */
	public function check_update( string $slug, string $current_version ): ?array {
		// WC AM 模式：通过 update action 检查
		if ( $this->config['auth_mode'] === 'wc_am' ) {
			return $this->check_update_via_wc_am( $slug, $current_version );
		}

		$plugin = $this->get_plugin( $slug );

		if ( $plugin === null ) {
			return null;
		}

		$latest_version = $plugin['version'] ?? '';

		if ( empty( $latest_version ) ) {
			return null;
		}

		if ( version_compare( $latest_version, $current_version, '<=' ) ) {
			return null; // 无更新
		}

		return [
			'version'      => $latest_version,
			'download_url' => $this->get_download_url( $slug, $latest_version ),
			'changelog'    => $this->get_changelog( $slug ),
			'tested'       => $plugin['tested'] ?? '',
			'requires'     => $plugin['requires'] ?? '',
			'requires_php' => $plugin['requires_php'] ?? '',
		];
	}

	/**
	 * 通过 WC AM 检查更新
	 *
	 * @param string $slug            插件 slug
	 * @param string $current_version 当前版本
	 * @return array|null
	 */
	protected function check_update_via_wc_am( string $slug, string $current_version ): ?array {
		$product_id = $this->resolve_product_id( $slug );

		if ( $product_id <= 0 ) {
			return null;
		}

		$plugin_name = $slug . '/' . $slug . '.php';

		$response = $this->wc_am_update( $product_id, $slug, $plugin_name, $current_version );

		if ( empty( $response['success'] ) || empty( $response['data']['package'] ) ) {
			return null;
		}

		$package = $response['data']['package'];

		return [
			'version'      => $package['new_version'] ?? '',
			'download_url' => $package['package'] ?? '',
			'changelog'    => $package['upgrade_notice'] ?? '',
			'tested'       => $package['tested'] ?? '',
			'requires'     => $package['requires'] ?? '',
			'requires_php' => $package['requires_php'] ?? '',
		];
	}

	/**
	 * 从缓存的产品列表中查找 slug 对应的 product_id
	 *
	 * 查找策略（按优先级）：
	 * 1. 精确匹配：缓存产品列表的 slug
	 * 2. 本地激活记录：wp_options 中 wpbridge_slug_map_{vendor_id} 的手动绑定
	 * 3. 模糊匹配：slug 是否包含在产品标题中（英文部分）
	 *
	 * @param string $slug 插件 slug
	 * @return int
	 */
	protected function resolve_product_id( string $slug ): int {
		// 1. 精确匹配缓存列表
		$plugin = $this->get_plugin( $slug );
		if ( $plugin !== null && ! empty( $plugin['product_id'] ) ) {
			return (int) $plugin['product_id'];
		}

		// 2. 查本地 slug→product_id 映射表
		$slug_map = get_option( 'wpbridge_slug_map_' . $this->vendor_id, [] );
		if ( ! empty( $slug_map[ $slug ] ) ) {
			return (int) $slug_map[ $slug ];
		}

		// 3. 模糊匹配：遍历产品列表，看 slug 是否出现在标题英文部分
		$all_plugins = $this->get_plugins( 1, 1000 );
		foreach ( $all_plugins['plugins'] as $p ) {
			$title = strtolower( $p['name'] ?? '' );
			// 提取 | 前的英文部分
			if ( strpos( $title, '|' ) !== false ) {
				$title = trim( explode( '|', $title, 2 )[0] );
			}
			// slug 完整出现在标题中（如 "avada" 在 "avada" 或 "dokan pro" 含 "dokan-pro"）
			$title_slug = sanitize_title( $title );
			if ( $title_slug === $slug || strpos( $title_slug, $slug ) === 0 ) {
				$pid = (int) ( $p['product_id'] ?? 0 );
				if ( $pid > 0 ) {
					// 存入映射表加速下次查找
					$slug_map[ $slug ] = $pid;
					update_option( 'wpbridge_slug_map_' . $this->vendor_id, $slug_map, false );
					return $pid;
				}
			}
		}

		return 0;
	}

	/**
	 * 获取下载链接
	 *
	 * @param string $slug    插件 slug
	 * @param string $version 版本号
	 * @return string|null
	 */
	public function get_download_url( string $slug, string $version = '' ): ?string {
		$plugin = $this->get_plugin( $slug );

		if ( $plugin === null ) {
			return null;
		}

		$product_id = $plugin['product_id'] ?? 0;

		if ( empty( $product_id ) ) {
			return null;
		}

		// WC AM 模式：通过 update action 获取 package URL
		if ( $this->config['auth_mode'] === 'wc_am' ) {
			$plugin_name = $slug . '/' . $slug . '.php';
			$response    = $this->wc_am_update(
				$product_id,
				$slug,
				$plugin_name,
				$version ?: '0.0.0'
			);

			// 从响应中提取 package URL（Kestrel 可能返回多种结构）
			$package = $this->extract_package_url( $response );

			if ( $package !== null ) {
				return $package;
			}

			// 首次失败，记录响应，尝试自动激活后重试
			Logger::error(
				'WC AM download: first attempt failed',
				[
					'slug'       => $slug,
					'product_id' => $product_id,
					'response'   => $response,
				]
			);

			$this->wc_am_activate( $product_id, $version ?: '0.0.0' );

			$response = $this->wc_am_update(
				$product_id,
				$slug,
				$plugin_name,
				$version ?: '0.0.0'
			);

			$package = $this->extract_package_url( $response );

			if ( $package !== null ) {
				return $package;
			}

			Logger::error(
				'WC AM download: retry after activate also failed',
				[
					'slug'       => $slug,
					'product_id' => $product_id,
					'response'   => $response,
				]
			);

			return null;
		}

		// Consumer Key 模式
		$instance = $this->config['instance'] ?: $this->generate_instance_id();
		$params   = [
			'product_id' => $product_id,
			'api_key'    => $this->config['api_key'],
			'instance'   => $instance,
		];

		if ( ! empty( $version ) ) {
			$params['version'] = $version;
		}

		return add_query_arg(
			$params,
			trailingslashit( $this->config['api_url'] ) . ltrim( $this->config['download_endpoint'], '/' )
		);
	}

	/**
	 * 从 WC AM update 响应中提取 package URL
	 *
	 * Kestrel API Manager 和标准 WC AM 返回结构不同：
	 * - 标准: data.package.package (string)
	 * - Kestrel: data.package (string) 或 package (string)
	 *
	 * @param array|null $response API 响应
	 * @return string|null
	 */
	protected function extract_package_url( ?array $response ): ?string {
		if ( empty( $response ) ) {
			return null;
		}

		// 路径 1: data.package.package（标准 WC AM v2）
		$url = $response['data']['package']['package'] ?? null;
		if ( is_string( $url ) && ! empty( $url ) ) {
			return $url;
		}

		// 路径 2: data.package（Kestrel 简化结构）
		$url = $response['data']['package'] ?? null;
		if ( is_string( $url ) && ! empty( $url ) ) {
			return $url;
		}

		// 路径 3: package（顶层）
		$url = $response['package'] ?? null;
		if ( is_string( $url ) && ! empty( $url ) ) {
			return $url;
		}

		return null;
	}

	/**
	 * 获取更新日志
	 *
	 * @param string $slug 插件 slug
	 * @return string
	 */
	protected function get_changelog( string $slug ): string {
		$plugin = $this->get_plugin( $slug );

		if ( $plugin === null ) {
			return '';
		}

		// 尝试从产品描述中提取 changelog
		$description = $plugin['description'] ?? '';

		if ( preg_match( '/changelog[:\s]*(.+?)(?=<h|$)/is', $description, $matches ) ) {
			return wp_strip_all_tags( $matches[1] );
		}

		return '';
	}

}
