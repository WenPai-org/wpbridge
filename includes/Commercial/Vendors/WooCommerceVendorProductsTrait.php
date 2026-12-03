<?php
/**
 * WooCommerce vendor product discovery and normalization helpers.
 *
 * @package WPBridge
 */

namespace WPBridge\Commercial\Vendors;

use WPBridge\Core\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WooCommerceVendorProductsTrait {
	/**
	 * 获取可用插件列表
	 *
	 * @param int $page  页码
	 * @param int $limit 每页数量
	 * @return array
	 */
	public function get_plugins( int $page = 1, int $limit = 100 ): array {
		$cache_key = "plugins_page_{$page}_limit_{$limit}";
		$cached    = $this->get_cache( $cache_key );

		if ( $cached !== null ) {
			return $cached;
		}

		// WC AM 模式：通过 product_list + information 获取
		if ( $this->config['auth_mode'] === 'wc_am' ) {
			$result = $this->get_plugins_via_wc_am();
			// 空结果短缓存 5 分钟，正常结果用默认 TTL
			$this->set_cache( $cache_key, $result, empty( $result['plugins'] ) ? 300 : 0 );
			return $result;
		}

		$response = $this->api_request(
			$this->config['products_endpoint'],
			[
				'page'     => $page,
				'per_page' => $limit,
				'status'   => 'publish',
				'type'     => 'simple', // 或 'variable' 取决于商店配置
				'category' => $this->config['category'] ?? '', // 可选：按分类过滤
			]
		);

		if ( $response === null ) {
			return [
				'plugins' => [],
				'total'   => 0,
				'pages'   => 0,
			];
		}

		$plugins = [];
		foreach ( $response as $product ) {
			$plugin = $this->normalize_wc_product( $product );
			if ( $plugin !== null ) {
				$plugins[] = $plugin;
			}
		}

		$result = [
			'plugins' => $plugins,
			'total'   => count( $plugins ), // WC API 返回 X-WP-Total header
			'pages'   => 1, // WC API 返回 X-WP-TotalPages header
		];

		// 空结果短缓存 5 分钟
		$this->set_cache( $cache_key, $result, empty( $plugins ) ? 300 : 0 );

		return $result;
	}

	/**
	 * 通过 WC AM API 获取插件列表
	 *
	 * @return array
	 */
	protected function get_plugins_via_wc_am(): array {
		$list_response = $this->wc_am_product_list();

		if ( empty( $list_response['success'] ) || empty( $list_response['data']['product_list'] ) ) {
			return [
				'plugins' => [],
				'total'   => 0,
				'pages'   => 0,
			];
		}

		$product_list = $list_response['data']['product_list'];

		// Kestrel 返回 non_wc_subs_resources 嵌套结构
		if ( isset( $product_list['non_wc_subs_resources'] ) ) {
			$products = $product_list['non_wc_subs_resources'];
		} elseif ( isset( $product_list[0] ) ) {
			// 标准索引数组格式
			$products = $product_list;
		} else {
			$products = [];
		}
		$plugins = [];

		foreach ( $products as $product ) {
			$product_id    = (int) ( $product['product_id'] ?? 0 );
			$product_title = $product['product_title'] ?? '';

			if ( $product_id <= 0 ) {
				continue;
			}

			// 从产品标题提取 slug（标题格式: "English Name | 中文描述"）
			$slug = $this->extract_slug_from_title( $product_title );

			// 纯中文标题无法提取英文 slug，用 product_id 占位
			if ( empty( $slug ) ) {
				$slug = 'product-' . $product_id;
			}

			// 尝试获取详情（带 transient 缓存）
			$info_cache_key = 'wc_am_info_' . $product_id;
			$info           = $this->get_cache( $info_cache_key );

			if ( $info === null ) {
				$info_response = $this->wc_am_information( $product_id, $slug );
				if ( ! empty( $info_response['success'] ) && ! empty( $info_response['data']['info'] ) ) {
					$info = $info_response['data']['info'];
					$this->set_cache( $info_cache_key, $info, 86400 );
				}
			}

			$plugin_data = [
				'slug'         => $info['slug'] ?? $slug,
				'name'         => $product_title,
				'version'      => $info['version'] ?? '',
				'author'       => $info['author'] ?? $this->vendor_name,
				'description'  => '',
				'homepage'     => $info['homepage'] ?? '',
				'download_url' => '',
				'tested'       => $info['tested'] ?? '',
				'requires'     => $info['requires'] ?? '',
				'requires_php' => $info['requires_php'] ?? '',
				'last_updated' => $info['last_updated'] ?? '',
				'product_id'   => $product_id,
				'vendor'       => $this->get_id(),
			];

			$plugins[] = $plugin_data;
		}

		return [
			'plugins' => $plugins,
			'total'   => count( $plugins ),
			'pages'   => 1,
		];
	}

	/**
	 * 从产品标题提取 slug
	 *
	 * 薇晓朵商城标题格式: "Blocksy | 企业 博客 商店 可定制轻量级 WordPress 主题"
	 * 提取 "|" 前的英文部分，避免 sanitize_title 被 WPSlug 转成拼音
	 *
	 * @param string $title 产品标题
	 * @return string
	 */
	protected function extract_slug_from_title( string $title ): string {
		// 按 | 分割，取第一部分
		if ( strpos( $title, '|' ) !== false ) {
			$parts = explode( '|', $title, 2 );
			$name  = trim( $parts[0] );
		} else {
			$name = $title;
		}

		// 只保留 ASCII 字符生成 slug，避免 WPSlug 拼音转换
		$ascii_only = preg_replace( '/[^\x20-\x7E]/', '', $name );
		$ascii_only = trim( $ascii_only );

		if ( ! empty( $ascii_only ) ) {
			return sanitize_title( $ascii_only );
		}

		// 全中文标题：返回空，由调用处用 product_id 兜底
		return '';
	}

	/**
	 * 标准化 WooCommerce 产品数据
	 *
	 * @param array $product WC 产品数据
	 * @return array|null
	 */
	protected function normalize_wc_product( array $product ): ?array {
		// 跳过非插件产品
		if ( ! $this->is_plugin_product( $product ) ) {
			return null;
		}

		// 从产品数据中提取插件信息
		$slug = $this->extract_plugin_slug( $product );
		if ( empty( $slug ) ) {
			return null;
		}

		return [
			'slug'         => $slug,
			'name'         => $product['name'] ?? '',
			'version'      => $this->extract_version( $product ),
			'author'       => $this->extract_author( $product ),
			'description'  => wp_strip_all_tags( $product['short_description'] ?? $product['description'] ?? '' ),
			'homepage'     => $product['permalink'] ?? '',
			'download_url' => '', // 需要单独获取
			'tested'       => $this->extract_meta( $product, '_tested_wp_version' ),
			'requires'     => $this->extract_meta( $product, '_requires_wp_version' ),
			'requires_php' => $this->extract_meta( $product, '_requires_php_version' ),
			'last_updated' => $product['date_modified'] ?? '',
			'price'        => $product['price'] ?? '0',
			'product_id'   => $product['id'] ?? 0,
			'vendor'       => $this->get_id(),
		];
	}

	/**
	 * 检查产品是否是插件
	 *
	 * @param array $product 产品数据
	 * @return bool
	 */
	protected function is_plugin_product( array $product ): bool {
		// 检查分类
		$categories = $product['categories'] ?? [];
		foreach ( $categories as $cat ) {
			$cat_slug = strtolower( $cat['slug'] ?? '' );
			if ( in_array( $cat_slug, [ 'plugins', 'wordpress-plugins', 'wp-plugins' ], true ) ) {
				return true;
			}
		}

		// 检查标签
		$tags = $product['tags'] ?? [];
		foreach ( $tags as $tag ) {
			$tag_slug = strtolower( $tag['slug'] ?? '' );
			if ( strpos( $tag_slug, 'plugin' ) !== false ) {
				return true;
			}
		}

		// 检查是否有下载文件
		$downloads = $product['downloads'] ?? [];
		foreach ( $downloads as $download ) {
			$file = strtolower( $download['file'] ?? '' );
			if ( strpos( $file, '.zip' ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 从产品中提取插件 slug
	 *
	 * @param array $product 产品数据
	 * @return string
	 */
	protected function extract_plugin_slug( array $product ): string {
		// 1. 从 meta 中获取
		$slug = $this->extract_meta( $product, '_plugin_slug' );
		if ( ! empty( $slug ) ) {
			return $slug;
		}

		// 2. 从 SKU 获取
		$sku = $product['sku'] ?? '';
		if ( ! empty( $sku ) ) {
			return sanitize_title( $sku );
		}

		// 3. 从产品 slug 获取
		$product_slug = $product['slug'] ?? '';
		if ( ! empty( $product_slug ) ) {
			// 移除常见后缀
			$product_slug = preg_replace( '/-(pro|premium|plus|addon)$/', '', $product_slug );
			return $product_slug;
		}

		// 4. 从名称生成
		return sanitize_title( $product['name'] ?? '' );
	}

	/**
	 * 从产品中提取版本号
	 *
	 * @param array $product 产品数据
	 * @return string
	 */
	protected function extract_version( array $product ): string {
		// 从 meta 获取
		$version = $this->extract_meta( $product, '_version' );
		if ( ! empty( $version ) ) {
			return $version;
		}

		$version = $this->extract_meta( $product, '_plugin_version' );
		if ( ! empty( $version ) ) {
			return $version;
		}

		// 从下载文件名提取
		$downloads = $product['downloads'] ?? [];
		foreach ( $downloads as $download ) {
			$file = $download['file'] ?? '';
			if ( preg_match( '/[\-_]v?(\d+\.\d+(?:\.\d+)?)/i', $file, $matches ) ) {
				return $matches[1];
			}
		}

		return '';
	}

	/**
	 * 从产品中提取作者
	 *
	 * @param array $product 产品数据
	 * @return string
	 */
	protected function extract_author( array $product ): string {
		$author = $this->extract_meta( $product, '_plugin_author' );
		if ( ! empty( $author ) ) {
			return $author;
		}

		// 使用商店名称作为默认作者
		return $this->vendor_name;
	}

	/**
	 * 从产品 meta 中提取值
	 *
	 * @param array  $product  产品数据
	 * @param string $meta_key Meta 键
	 * @return string
	 */
	protected function extract_meta( array $product, string $meta_key ): string {
		$meta_data = $product['meta_data'] ?? [];
		foreach ( $meta_data as $meta ) {
			if ( ( $meta['key'] ?? '' ) === $meta_key ) {
				return (string) ( $meta['value'] ?? '' );
			}
		}
		return '';
	}
}
