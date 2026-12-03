<?php
/**
 * 供应商管理后台
 *
 * @package WPBridge
 * @since 0.9.8
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Core\Settings;
use WPBridge\Core\Logger;
use WPBridge\Core\SourceRegistry;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Commercial\BridgeManager;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Security\Encryption;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/VendorAdminAjaxTrait.php';
require_once __DIR__ . '/VendorAdminBridgeTrait.php';

/**
 * VendorAdmin 类
 */
class VendorAdmin {
	use VendorAdminAjaxTrait;
	use VendorAdminBridgeTrait;

	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 桥接管理器
	 *
	 * @var BridgeManager|null
	 */
	private ?BridgeManager $bridge_manager = null;

	/**
	 * 构造函数
	 *
	 * @param Settings $settings 设置实例
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->init_hooks();
	}

	/**
	 * Return one unslashed POST value. Callers apply context-specific sanitization.
	 *
	 * @param string $key     Field name.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	private function post_value( string $key, $default = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Central reader; every form handler verifies its nonce before using the returned value.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Unslash boundary; callers sanitize for the field context.
		$value = wp_unslash( $_POST[ $key ] );
		if ( is_array( $default ) ) {
			return is_array( $value ) ? $value : $default;
		}
		return is_scalar( $value ) ? $value : $default;
	}

	/**
	 * 初始化钩子
	 *
	 * @return void
	 */
	private function init_hooks(): void {
		// 供应商 AJAX 处理
		add_action( 'wp_ajax_wpbridge_add_vendor', [ $this, 'ajax_add_vendor' ] );
		add_action( 'wp_ajax_wpbridge_remove_vendor', [ $this, 'ajax_remove_vendor' ] );
		add_action( 'wp_ajax_wpbridge_test_vendor', [ $this, 'ajax_test_vendor' ] );
		add_action( 'wp_ajax_wpbridge_toggle_vendor', [ $this, 'ajax_toggle_vendor' ] );
		add_action( 'wp_ajax_wpbridge_sync_vendor_plugins', [ $this, 'ajax_sync_vendor_plugins' ] );

		// 预设供应商 AJAX 处理
		add_action( 'wp_ajax_wpbridge_activate_preset', [ $this, 'ajax_activate_preset' ] );
		add_action( 'wp_ajax_wpbridge_deactivate_preset', [ $this, 'ajax_deactivate_preset' ] );
		add_action( 'wp_ajax_wpbridge_add_bridge_vendor', [ $this, 'ajax_add_bridge_vendor' ] );

		// 自定义插件 AJAX 处理
		add_action( 'wp_ajax_wpbridge_add_custom_plugin', [ $this, 'ajax_add_custom_plugin' ] );
		add_action( 'wp_ajax_wpbridge_remove_custom_plugin', [ $this, 'ajax_remove_custom_plugin' ] );

		// 订阅管理 AJAX 处理
		add_action( 'wp_ajax_wpbridge_get_subscription', [ $this, 'ajax_get_subscription' ] );
		add_action( 'wp_ajax_wpbridge_refresh_subscription', [ $this, 'ajax_refresh_subscription' ] );

		// 插件安装 AJAX 处理
		add_action( 'wp_ajax_wpbridge_install_plugin', [ $this, 'ajax_install_plugin' ] );

		// Bridge Server AJAX 处理
		add_action( 'wp_ajax_wpbridge_test_bridge_server', [ $this, 'ajax_test_bridge_server' ] );

		// 供应商更新绑定 AJAX 处理
		add_action( 'wp_ajax_wpbridge_bind_vendor_update', [ $this, 'ajax_bind_vendor_update' ] );
	}

	/**
	 * 获取桥接管理器
	 *
	 * @return BridgeManager
	 */
	private function get_bridge_manager(): BridgeManager {
		if ( null === $this->bridge_manager ) {
			$remote_config        = \WPBridge\Core\RemoteConfig::get_instance();
			$this->bridge_manager = new BridgeManager( $this->settings, $remote_config );
		}
		return $this->bridge_manager;
	}

	/**
	 * 渲染供应商设置页面
	 *
	 * @return void
	 */
	public function render_vendor_settings(): void {
		$bridge_manager    = $this->get_bridge_manager();
		$subscription      = $bridge_manager->get_subscription();
		$is_feature_locked = static function ( string $feature ) use ( $subscription ): bool {
			return ! in_array( $feature, $subscription['features'] ?? [], true );
		};

		include WPBRIDGE_PATH . 'templates/admin/tabs/vendors.php';
	}

	/**
	 * 获取供应商数据（用于模板）
	 *
	 * @return array
	 */
	public function get_vendor_data(): array {
		$vendors = $this->get_bridge_manager()->get_vendors();
		$presets = PresetRegistry::get_presets();

		// 标记已激活的预设
		foreach ( $presets as $preset_id => &$preset ) {
			$preset['activated'] = isset( $vendors[ $preset_id ] ) && ! empty( $vendors[ $preset_id ]['enabled'] );
		}
		unset( $preset );

		// 统计 Bridge API 连接数
		$bridge_count = 0;
		foreach ( $vendors as $vid => $vc ) {
			if ( ( $vc['type'] ?? '' ) === 'bridge_api' ) {
				++$bridge_count;
			}
		}

		$sub_manager  = $this->get_bridge_manager()->get_subscription_manager();
		$subscription = $sub_manager ? $sub_manager->get_subscription() : null;

		return [
			'vendors'            => $vendors,
			'presets'            => $presets,
			'bridge_count'       => $bridge_count,
			'custom'             => $this->settings->get( 'custom_plugins', [] ),
			'all_plugins'        => $this->get_bridge_manager()->get_all_available_plugins(),
			'stats'              => $this->get_bridge_manager()->get_stats(),
			'subscription'       => $subscription,
			'vendor_types'       => [
				'woocommerce' => __( 'WooCommerce 商店', 'wpbridge' ),
				'wc_am'       => __( 'WC API Manager', 'wpbridge' ),
				'bridge_api'  => __( 'Bridge API', 'wpbridge' ),
			],
			'field_labels'       => PresetRegistry::get_auth_field_labels(),
			'field_placeholders' => PresetRegistry::get_auth_field_placeholders(),
			'status_labels'      => PresetRegistry::get_status_labels(),
		];
	}

	/**
	 * AJAX: 绑定/解绑供应商更新
	 *
	 * @return void
	 */
	public function ajax_bind_vendor_update(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$slug      = sanitize_text_field( $this->post_value( 'plugin_slug', '' ) );
		$vendor_id = sanitize_key( $this->post_value( 'vendor_id', '' ) );
		$item_type = sanitize_key( $this->post_value( 'item_type', 'plugin' ) );
		$enabled   = (int) ( $this->post_value( 'enabled', 0 ) ) === 1;

		if ( empty( $slug ) || empty( $vendor_id ) ) {
			wp_send_json_error( [ 'message' => __( '参数不完整', 'wpbridge' ) ] );
			return;
		}

		// 根据类型构建 item_key
		if ( $item_type === 'theme' ) {
			// 主题：大小写不敏感查找实际目录名
			$theme = wp_get_theme( $slug );
			if ( ! $theme->exists() ) {
				// 遍历已安装主题做大小写不敏感匹配
				$found_slug = '';
				foreach ( wp_get_themes() as $ts => $to ) {
					if ( strtolower( $ts ) === strtolower( $slug ) ) {
						$found_slug = $ts;
						break;
					}
				}
				if ( empty( $found_slug ) ) {
					wp_send_json_error( [ 'message' => __( '未找到已安装的主题', 'wpbridge' ) ] );
					return;
				}
				$slug = $found_slug;
			}
			$item_key = 'theme:' . $slug;
		} else {
			// 插件：解析 plugin_file
			$plugin_file = $this->resolve_plugin_file( $slug );
			if ( empty( $plugin_file ) ) {
				wp_send_json_error( [ 'message' => __( '未找到已安装的插件', 'wpbridge' ) ] );
				return;
			}
			$item_key = 'plugin:' . $plugin_file;
		}

		$source_key = 'vendor_' . $vendor_id;

		$source_registry = new SourceRegistry();
		$item_manager    = new ItemSourceManager( $source_registry );

		if ( $enabled ) {
			// 确保源存在
			if ( ! $source_registry->get( $source_key ) ) {
				wp_send_json_error( [ 'message' => __( '供应商更新源不存在，请先激活供应商', 'wpbridge' ) ] );
				return;
			}
			$result = $item_manager->set_source( $item_key, $source_key, 50 );
		} else {
			$result = $item_manager->delete( $item_key );
		}

		if ( $result ) {
			wp_send_json_success(
				[
					'message' => $enabled
						? __( '已启用供应商更新', 'wpbridge' )
						: __( '已恢复默认更新源', 'wpbridge' ),
				]
			);
		} else {
			wp_send_json_error( [ 'message' => __( '操作失败', 'wpbridge' ) ] );
			return;
		}
	}

	/**
	 * 注册供应商为更新源
	 *
	 * @param string $vendor_id   供应商 ID
	 * @param string $vendor_name 供应商名称
	 * @param string $api_url     API 地址
	 * @return void
	 */
	private function register_vendor_source( string $vendor_id, string $vendor_name, string $api_url ): void {
		$source_key      = 'vendor_' . $vendor_id;
		$source_registry = new SourceRegistry();

		// 如果已存在，跳过
		if ( $source_registry->get( $source_key ) ) {
			return;
		}

		$source_registry->add(
			[
				'source_key'       => $source_key,
				'name'             => $vendor_name . __( ' (供应商)', 'wpbridge' ),
				'type'             => SourceRegistry::TYPE_VENDOR,
				'api_url'          => $api_url ?: 'vendor://' . $vendor_id,
				'enabled'          => true,
				'is_preset'        => false,
				'default_priority' => 50,
				'metadata'         => [ 'vendor_id' => $vendor_id ],
			]
		);

		Logger::info(
			'供应商已注册为更新源',
			[
				'vendor_id'  => $vendor_id,
				'source_key' => $source_key,
			]
		);
	}

	/**
	 * 删除供应商对应的更新源
	 *
	 * @param string $vendor_id 供应商 ID
	 * @return void
	 */
	private function unregister_vendor_source( string $vendor_id ): void {
		$source_key      = 'vendor_' . $vendor_id;
		$source_registry = new SourceRegistry();

		if ( $source_registry->get( $source_key ) ) {
			$source_registry->delete( $source_key );

			Logger::info(
				'供应商更新源已删除',
				[
					'vendor_id'  => $vendor_id,
					'source_key' => $source_key,
				]
			);
		}
	}

	/**
	 * 根据 slug 解析 plugin_file
	 *
	 * @param string $slug 插件 slug
	 * @return string 插件文件路径（plugin_basename 格式），未找到返回空字符串
	 */
	private function resolve_plugin_file( string $slug ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed  = get_plugins();
		$slug_lower = strtolower( $slug );

		foreach ( $installed as $file => $data ) {
			$dir_slug = dirname( $file );
			if ( strtolower( $dir_slug ) === $slug_lower || strtolower( basename( $file, '.php' ) ) === $slug_lower ) {
				return $file;
			}
		}

		// 回退：用 sanitize_title( Name ) 做模糊匹配
		foreach ( $installed as $file => $data ) {
			$name_slug = sanitize_title( $data['Name'] ?? '' );
			if ( $name_slug === $slug_lower ) {
				return $file;
			}
		}

		return '';
	}
}
