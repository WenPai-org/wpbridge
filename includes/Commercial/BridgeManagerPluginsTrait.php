<?php
/**
 * BridgeManager plugin availability, bridge toggle, and subscription helpers.
 *
 * @package WPBridge
 */

namespace WPBridge\Commercial;

use WPBridge\Core\Settings;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Logger;
use WPBridge\Commercial\Vendors\VendorManager;
use WPBridge\Security\Encryption;
use WPBridge\HubSpoke\CredentialBoundary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait BridgeManagerPluginsTrait {
	/**
	 * 获取可桥接的商业插件列表（从服务端）
	 *
	 * 优先从 Bridge Server 获取，回退到 RemoteConfig
	 *
	 * @return array
	 */
	public function get_available_plugins(): array {
		// 优先使用 Bridge Server
		if ( $this->bridge_client && $this->bridge_client->is_configured() ) {
			$plugins = $this->bridge_client->list_plugins();
			if ( ! empty( $plugins ) ) {
				// 转换为 slug => info 格式
				$result = [];
				foreach ( $plugins as $plugin ) {
					$result[ $plugin['slug'] ] = $plugin;
				}
				return $result;
			}
		}

		// 回退到 RemoteConfig（返回 slug 列表，需标准化为 slug => info）
		$commercial = $this->remote_config->get_commercial_plugins();
		$result     = [];
		foreach ( $commercial as $key => $value ) {
			if ( is_string( $value ) ) {
				$result[ $value ] = [
					'slug' => $value,
					'name' => $value,
				];
			} elseif ( is_array( $value ) && isset( $value['slug'] ) ) {
				$result[ $value['slug'] ] = $value;
			}
		}
		return $result;
	}

	/**
	 * 获取插件下载 URL
	 *
	 * @param string $slug 插件 slug
	 * @return string|null
	 */
	public function get_plugin_download_url( string $slug ): ?string {
		if ( $this->bridge_client && $this->bridge_client->is_configured() ) {
			return $this->bridge_client->get_download_url( $slug );
		}

		return null;
	}

	/**
	 * 获取所有可用插件（混合模式）
	 *
	 * 合并三个来源：
	 * 1. 官方优化列表（服务端）
	 * 2. 供应商渠道插件
	 * 3. 用户自定义插件
	 *
	 * @return array
	 */
	public function get_all_available_plugins(): array {
		$plugins = [];

		// 1. 供应商渠道插件
		$vendor_plugins = $this->vendor_manager->get_all_plugins();

		foreach ( $vendor_plugins as $slug => $info ) {
			$plugins[ $slug ] = $info;
		}

		// 2. 用户自定义插件
		$custom = $this->settings->get( 'custom_plugins', [] );
		foreach ( $custom as $slug => $info ) {
			if ( ! isset( $plugins[ $slug ] ) ) {
				$plugins[ $slug ] = array_merge(
					$info,
					[
						'source' => 'custom',
						'vendor' => null,
					]
				);
			}
		}

		return $plugins;
	}

	/**
	 * 获取供应商管理器
	 *
	 * @return VendorManager
	 */
	public function get_vendor_manager(): VendorManager {
		return $this->vendor_manager;
	}

	/**
	 * 获取订阅管理器
	 *
	 * @return SubscriptionManager|null
	 */
	public function get_subscription_manager(): ?SubscriptionManager {
		return $this->subscription_manager;
	}

	/**
	 * 获取已启用桥接的插件
	 *
	 * @return array
	 */
	public function get_bridged_plugins(): array {
		return $this->settings->get( 'bridged_plugins', [] );
	}

	/**
	 * 启用插件桥接
	 *
	 * @param string $plugin_slug 插件 slug
	 * @param string $plugin_file 插件文件路径（可选，用于 GPL 验证）
	 * @return array 包含 success 和 message 的结果
	 */
	public function enable_bridge( string $plugin_slug, string $plugin_file = '' ): array {
		// 1. 检查是否在可桥接列表（混合模式）
		$all_available = $this->get_all_available_plugins();
		if ( ! isset( $all_available[ $plugin_slug ] ) ) {
			return [
				'success' => false,
				'message' => __( '该插件不在可桥接列表中', 'wpbridge' ),
				'code'    => 'not_available',
			];
		}

		$plugin_info = $all_available[ $plugin_slug ];

		// 2. 检查订阅限制
		$limit_check = $this->check_subscription_limit();
		if ( ! $limit_check['allowed'] ) {
			return [
				'success' => false,
				'message' => $limit_check['message'],
				'code'    => 'limit_exceeded',
			];
		}

		// 4. 添加到桥接列表
		$bridged = $this->get_bridged_plugins();
		if ( ! in_array( $plugin_slug, $bridged, true ) ) {
			$bridged[] = $plugin_slug;
			$this->settings->set( 'bridged_plugins', $bridged );

			Logger::info(
				'Plugin bridge enabled',
				[
					'plugin' => $plugin_slug,
				]
			);
		}

		return [
			'success' => true,
			'message' => __( '桥接已启用', 'wpbridge' ),
			'code'    => 'enabled',
			'source'  => $plugin_info['source'] ?? 'official',
			'vendor'  => $plugin_info['vendor'] ?? null,
		];
	}

	/**
	 * 禁用插件桥接
	 *
	 * @param string $plugin_slug 插件 slug
	 * @return array
	 */
	public function disable_bridge( string $plugin_slug ): array {
		$bridged = $this->get_bridged_plugins();
		$bridged = array_diff( $bridged, [ $plugin_slug ] );
		$result  = $this->settings->set( 'bridged_plugins', array_values( $bridged ) );

		if ( $result ) {
			Logger::info( 'Plugin bridge disabled', [ 'plugin' => $plugin_slug ] );
			return [
				'success' => true,
				'message' => __( '桥接已禁用', 'wpbridge' ),
			];
		}

		return [
			'success' => false,
			'message' => __( '禁用失败', 'wpbridge' ),
		];
	}

	/**
	 * 检查插件是否已桥接
	 *
	 * @param string $plugin_slug 插件 slug
	 * @return bool
	 */
	public function is_bridged( string $plugin_slug ): bool {
		return in_array( $plugin_slug, $this->get_bridged_plugins(), true );
	}

	/**
	 * 检查订阅限制
	 *
	 * @return array
	 */
	private function check_subscription_limit(): array {
		$subscription = $this->get_subscription();

		$plugins_limit = $subscription['plugins_limit'] ?? 0;

		// 无限制
		if ( $plugins_limit === PHP_INT_MAX ) {
			return [ 'allowed' => true ];
		}

		$current_count = count( $this->get_bridged_plugins() );

		if ( $current_count >= $plugins_limit ) {
			$plan_label = $subscription['label'] ?? $subscription['plan'] ?? 'free';
			return [
				'allowed' => false,
				'message' => sprintf(
					/* translators: 1: current plan label, 2: plugin limit */
					__( '当前 %1$s 计划最多桥接 %2$d 个插件，请升级订阅', 'wpbridge' ),
					$plan_label,
					$plugins_limit
				),
			];
		}

		return [ 'allowed' => true ];
	}

	/**
	 * 获取订阅信息
	 *
	 * 委托给 SubscriptionManager，从商城 WC AM API 获取真实订阅状态
	 *
	 * @param bool $force_refresh 强制刷新缓存
	 * @return array
	 */
	public function get_subscription( bool $force_refresh = false ): array {
		if ( null === $this->subscription_manager ) {
			return [
				'plan'            => 'free',
				'label'           => '免费版',
				'plugins_limit'   => 0,
				'daily_downloads' => 0,
				'features'        => [],
				'status'          => 'active',
			];
		}

		return $this->subscription_manager->get_subscription( $force_refresh );
	}

	/**
	 * 获取桥接状态统计
	 *
	 * @return array
	 */
	public function get_stats(): array {
		$subscription = $this->get_subscription();
		$bridged      = $this->get_bridged_plugins();
		$available    = $this->get_available_plugins();

		$plugins_limit = $subscription['plugins_limit'] ?? 0;

		return [
			'bridged_count'   => count( $bridged ),
			'available_count' => count( $available ),
			'plan'            => $subscription['plan'] ?? 'free',
			'plan_label'      => $subscription['label'] ?? 'Free',
			'plugins_limit'   => $plugins_limit,
			'plugins_used'    => count( $bridged ),
			'can_add_more'    => $plugins_limit === PHP_INT_MAX || count( $bridged ) < $plugins_limit,
			'features'        => $subscription['features'] ?? [],
			'is_paid'         => ( $subscription['plan'] ?? 'free' ) !== 'free',
		];
	}

	/**
	 * 获取已安装的可桥接插件
	 *
	 * @return array
	 */
	public function get_installed_bridgeable_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all_plugins = get_plugins();
		$available   = $this->get_available_plugins();
		$bridged     = $this->get_bridged_plugins();
		$result      = [];

		foreach ( $all_plugins as $file => $data ) {
			$slug = dirname( $file );
			if ( $slug === '.' ) {
				$slug = basename( $file, '.php' );
			}

			if ( isset( $available[ $slug ] ) ) {
				$result[ $slug ] = [
					'file'       => $file,
					'name'       => $data['Name'],
					'version'    => $data['Version'],
					'is_bridged' => in_array( $slug, $bridged, true ),
					'available'  => $available[ $slug ],
				];
			}
		}

		return $result;
	}

	/**
	 * 同步可桥接插件列表
	 *
	 * @return bool
	 */
	public function sync_available_plugins(): bool {
		return $this->remote_config->refresh();
	}
}
