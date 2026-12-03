<?php
/**
 * VendorAdmin vendor CRUD and preset activation AJAX handlers.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Core\Logger;
use WPBridge\Core\SourceRegistry;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Security\Encryption;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 供应商管理与预设激活 AJAX 处理器 Trait
 */
trait VendorAdminAjaxTrait {
	/**
	 * AJAX: 添加供应商
	 *
	 * @return void
	 */
	public function ajax_add_vendor(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$vendor_id       = sanitize_key( $this->post_value( 'vendor_id', '' ) );
		$name            = sanitize_text_field( $this->post_value( 'name', '' ) );
		$type            = sanitize_text_field( $this->post_value( 'type', 'woocommerce' ) );
		$api_url         = esc_url_raw( $this->post_value( 'api_url', '' ) );
		$consumer_key    = sanitize_text_field( $this->post_value( 'consumer_key', '' ) );
		$consumer_secret = sanitize_text_field( $this->post_value( 'consumer_secret', '' ) );

		// 验证必填字段
		if ( empty( $vendor_id ) ) {
			wp_send_json_error( [ 'message' => __( '供应商 ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		if ( empty( $name ) ) {
			wp_send_json_error( [ 'message' => __( '供应商名称不能为空', 'wpbridge' ) ] );
			return;
		}

		if ( empty( $api_url ) ) {
			wp_send_json_error( [ 'message' => __( 'API 地址不能为空', 'wpbridge' ) ] );
			return;
		}

		// SSRF 防护：校验 URL 格式 + 禁止内网地址
		if ( ! \WPBridge\Security\Validator::is_valid_url( $api_url ) ) {
			wp_send_json_error( [ 'message' => __( '无效的 API 地址或不允许访问内网地址', 'wpbridge' ) ] );
			return;
		}

		// 验证供应商类型
		$allowed_types = [ 'woocommerce', 'wc_am', 'bridge_api' ];
		if ( ! in_array( $type, $allowed_types, true ) ) {
			wp_send_json_error( [ 'message' => __( '不支持的供应商类型', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->add_vendor(
			$vendor_id,
			$name,
			$type,
			$api_url,
			$consumer_key,
			$consumer_secret
		);

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}

	/**
	 * AJAX: 移除供应商
	 *
	 * @return void
	 */
	public function ajax_remove_vendor(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$vendor_id = sanitize_key( $this->post_value( 'vendor_id', '' ) );

		if ( empty( $vendor_id ) ) {
			wp_send_json_error( [ 'message' => __( '供应商 ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->remove_vendor( $vendor_id );

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}

	/**
	 * AJAX: 测试供应商连接
	 *
	 * @return void
	 */
	public function ajax_test_vendor(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$vendor_id = sanitize_key( $this->post_value( 'vendor_id', '' ) );

		if ( empty( $vendor_id ) ) {
			wp_send_json_error( [ 'message' => __( '供应商 ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->test_vendor_connection( $vendor_id );

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}

	/**
	 * AJAX: 切换供应商状态
	 *
	 * @return void
	 */
	public function ajax_toggle_vendor(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$vendor_id = sanitize_key( $this->post_value( 'vendor_id', '' ) );
		$enabled   = (int) ( $this->post_value( 'enabled', 0 ) ) === 1;

		if ( empty( $vendor_id ) ) {
			wp_send_json_error( [ 'message' => __( '供应商 ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		$vendors = $this->settings->get( 'vendors', [] );

		if ( ! isset( $vendors[ $vendor_id ] ) ) {
			wp_send_json_error( [ 'message' => __( '供应商不存在', 'wpbridge' ) ] );
			return;
		}

		$vendors[ $vendor_id ]['enabled'] = $enabled;
		$this->settings->set( 'vendors', $vendors );

		Logger::info(
			'Vendor toggled',
			[
				'vendor_id' => $vendor_id,
				'enabled'   => $enabled,
			]
		);

		wp_send_json_success(
			[
				'message' => $enabled
					? __( '供应商已启用', 'wpbridge' )
					: __( '供应商已禁用', 'wpbridge' ),
			]
		);
	}

	/**
	 * AJAX: 同步供应商插件列表
	 *
	 * @return void
	 */
	public function ajax_sync_vendor_plugins(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$vendor_id = sanitize_key( $this->post_value( 'vendor_id', '' ) );

		$vendor_manager = $this->get_bridge_manager()->get_vendor_manager();

		if ( ! empty( $vendor_id ) ) {
			// 同步单个供应商
			$vendor = $vendor_manager->get_vendor( $vendor_id );
			if ( ! $vendor ) {
				wp_send_json_error( [ 'message' => __( '供应商不存在', 'wpbridge' ) ] );
				return;
			}

			// 清除缓存后重新拉取
			$vendor->clear_all_cache();
			$result = $vendor->get_plugins();
			$count  = $result['total'] ?? count( $result['plugins'] ?? [] );
			wp_send_json_success(
				[
					'message' => sprintf(
						/* translators: %d: plugin count */
						__( '已同步 %d 个插件', 'wpbridge' ),
						$count
					),
					'count'   => $count,
				]
			);
		} else {
			// 同步所有供应商：先清缓存
			foreach ( $vendor_manager->get_vendors() as $v ) {
				$v->clear_all_cache();
			}
			$all_plugins = $vendor_manager->get_all_plugins();
			wp_send_json_success(
				[
					'message' => sprintf(
						/* translators: %d: plugin count */
						__( '已同步 %d 个插件', 'wpbridge' ),
						count( $all_plugins )
					),
					'count'   => count( $all_plugins ),
				]
			);
		}
	}

	/**
	 * AJAX: 激活预设供应商
	 *
	 * @return void
	 */
	public function ajax_activate_preset(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$preset_id = sanitize_key( $this->post_value( 'preset_id', '' ) );
		$email     = sanitize_email( $this->post_value( 'email', '' ) );
		$license   = sanitize_text_field( $this->post_value( 'license_key', '' ) );

		if ( empty( $preset_id ) ) {
			wp_send_json_error( [ 'message' => __( '预设 ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		$preset = PresetRegistry::get_preset( $preset_id );
		if ( $preset === null ) {
			wp_send_json_error( [ 'message' => __( '无效的预设供应商', 'wpbridge' ) ] );
			return;
		}

		if ( ( $preset['status'] ?? '' ) === 'coming_soon' ) {
			wp_send_json_error( [ 'message' => __( '该供应商即将上线，暂不可用', 'wpbridge' ) ] );
			return;
		}

		if ( empty( $email ) || empty( $license ) ) {
			wp_send_json_error( [ 'message' => __( '请填写邮箱和授权密钥', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->add_vendor_v2(
			$preset_id,
			[
				'name'        => $preset['name'],
				'type'        => $preset['type'],
				'auth_mode'   => $preset['auth_mode'] ?? 'wc_am',
				'api_url'     => $preset['api_url'],
				'email'       => $email,
				'license_key' => $license,
				'is_preset'   => true,
			]
		);

		if ( ! $result['success'] ) {
			wp_send_json_error( $result );
			return;
		}

		// 验证凭证
		$vendor_manager = $this->get_bridge_manager()->get_vendor_manager();
		$vendor         = $vendor_manager->get_vendor( $preset_id );

		if ( $vendor && ! $vendor->verify_credentials() ) {
			$this->get_bridge_manager()->remove_vendor( $preset_id );
			wp_send_json_error( [ 'message' => __( 'API Key 验证失败，请检查邮箱和授权密钥是否正确', 'wpbridge' ) ] );
			return;
		}

		// WC AM 模式：获取产品数量
		$product_count = 0;
		if ( $vendor && method_exists( $vendor, 'wc_am_product_list' ) ) {
			$list_response = $vendor->wc_am_product_list();
			if ( ! empty( $list_response['success'] ) && ! empty( $list_response['data']['product_list'] ) ) {
				$pl = $list_response['data']['product_list'];
				if ( isset( $pl['non_wc_subs_resources'] ) ) {
					$product_count = count( $pl['non_wc_subs_resources'] );
				} elseif ( isset( $pl[0] ) ) {
					$product_count = count( $pl );
				}
			}
		}

		// 如果是订阅供应商，刷新订阅状态
		if ( ! empty( $preset['subscription_vendor'] ) ) {
			$sub_manager = $this->get_bridge_manager()->get_subscription_manager();
			if ( $sub_manager ) {
				$sub_manager->clear_cache();
				$subscription           = $sub_manager->get_subscription( true );
				$result['subscription'] = [
					'plan'  => $subscription['plan'] ?? 'free',
					'label' => $subscription['label'] ?? '免费版',
				];
			}
		}

		$result['product_count'] = $product_count;
		if ( $product_count > 0 ) {
			$result['message'] = sprintf(
				/* translators: %d: product count */
				__( '连接成功，已发现 %d 个已购产品', 'wpbridge' ),
				$product_count
			);
		}

		// 注册为更新源
		$this->register_vendor_source( $preset_id, $preset['name'], $preset['api_url'] ?? '' );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: 停用预设供应商
	 *
	 * @return void
	 */
	public function ajax_deactivate_preset(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$preset_id = sanitize_key( $this->post_value( 'preset_id', '' ) );

		if ( empty( $preset_id ) ) {
			wp_send_json_error( [ 'message' => __( '预设 ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		$preset = PresetRegistry::get_preset( $preset_id );
		if ( $preset === null ) {
			wp_send_json_error( [ 'message' => __( '无效的预设供应商', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->remove_vendor( $preset_id );

		// 如果是订阅供应商，清除订阅缓存
		if ( ! empty( $preset['subscription_vendor'] ) ) {
			$sub_manager = $this->get_bridge_manager()->get_subscription_manager();
			if ( $sub_manager ) {
				$sub_manager->clear_cache();
			}
		}

		// 清理加密存储的敏感数据
		Encryption::delete_secure( "vendor_{$preset_id}_license_key" );
		Encryption::delete_secure( "vendor_{$preset_id}_api_key" );

		// 删除对应的更新源
		$this->unregister_vendor_source( $preset_id );

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}
}
