<?php
/**
 * VendorAdmin Bridge API, subscription, and plugin installation AJAX handlers.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Admin;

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

/**
 * Bridge API、订阅刷新与插件安装 AJAX 处理器 Trait
 */
trait VendorAdminBridgeTrait {
	/**
	 * AJAX: 添加 Bridge API 连接
	 *
	 * @return void
	 */
	public function ajax_add_bridge_vendor(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$name    = sanitize_text_field( $this->post_value( 'name', '' ) );
		$api_url = esc_url_raw( $this->post_value( 'api_url', '' ) );
		$api_key = sanitize_text_field( $this->post_value( 'api_key', '' ) );

		if ( empty( $api_url ) ) {
			wp_send_json_error( [ 'message' => __( 'API 地址不能为空', 'wpbridge' ) ] );
			return;
		}

		if ( empty( $api_key ) ) {
			wp_send_json_error( [ 'message' => __( 'API Key 不能为空', 'wpbridge' ) ] );
			return;
		}

		// 验证 URL 协议
		$scheme = wp_parse_url( $api_url, PHP_URL_SCHEME );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'API 地址必须使用 http 或 https 协议', 'wpbridge' ) ] );
			return;
		}

		// 自动生成 vendor_id
		$host      = wp_parse_url( $api_url, PHP_URL_HOST );
		$vendor_id = 'bridge-' . sanitize_key( str_replace( '.', '-', $host ?? '' ) ) . '-' . substr( md5( $api_url ), 0, 6 );

		if ( empty( $name ) ) {
			$name = $host ?: $api_url;
		}

		$result = $this->get_bridge_manager()->add_vendor_v2(
			$vendor_id,
			[
				'name'    => $name,
				'type'    => 'bridge_api',
				'api_url' => $api_url,
				'api_key' => $api_key,
			]
		);

		if ( $result['success'] ) {
			$result['vendor_id'] = $vendor_id;

			// 注册为更新源
			$this->register_vendor_source( $vendor_id, $name, $api_url );

			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}

	/**
	 * AJAX: 添加自定义插件
	 *
	 * @return void
	 */
	public function ajax_add_custom_plugin(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$plugin_slug = sanitize_key( $this->post_value( 'plugin_slug', '' ) );
		$name        = sanitize_text_field( $this->post_value( 'name', '' ) );
		$update_url  = esc_url_raw( $this->post_value( 'update_url', '' ) );

		if ( empty( $plugin_slug ) ) {
			wp_send_json_error( [ 'message' => __( '插件 slug 不能为空', 'wpbridge' ) ] );
			return;
		}

		$info = [
			'name'       => $name ?: $plugin_slug,
			'update_url' => $update_url,
		];

		$result = $this->get_bridge_manager()->add_custom_plugin( $plugin_slug, $info );

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}

	/**
	 * AJAX: 移除自定义插件
	 *
	 * @return void
	 */
	public function ajax_remove_custom_plugin(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$plugin_slug = sanitize_key( $this->post_value( 'plugin_slug', '' ) );

		if ( empty( $plugin_slug ) ) {
			wp_send_json_error( [ 'message' => __( '插件 slug 不能为空', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->remove_custom_plugin( $plugin_slug );

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
			return;
		}
	}

	/**
	 * AJAX: 获取订阅状态
	 *
	 * @return void
	 */
	public function ajax_get_subscription(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$sub_manager = $this->get_bridge_manager()->get_subscription_manager();

		if ( ! $sub_manager ) {
			wp_send_json_error( [ 'message' => __( '订阅管理器未初始化', 'wpbridge' ) ] );
			return;
		}

		$subscription = $sub_manager->get_subscription();

		wp_send_json_success(
			[
				'subscription' => $subscription,
				'is_paid'      => $sub_manager->is_paid(),
			]
		);
	}

	/**
	 * AJAX: 刷新订阅状态
	 *
	 * @return void
	 */
	public function ajax_refresh_subscription(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$sub_manager = $this->get_bridge_manager()->get_subscription_manager();

		if ( ! $sub_manager ) {
			wp_send_json_error( [ 'message' => __( '订阅管理器未初始化', 'wpbridge' ) ] );
			return;
		}

		$sub_manager->clear_cache();
		$subscription = $sub_manager->get_subscription( true );

		wp_send_json_success(
			[
				'subscription' => $subscription,
				'is_paid'      => $sub_manager->is_paid(),
				'message'      => sprintf(
					/* translators: %s: plan label */
					__( '订阅状态已刷新：%s', 'wpbridge' ),
					$subscription['label'] ?? '免费版'
				),
			]
		);
	}

	/**
	 * AJAX: 测试 Bridge Server 连接
	 *
	 * @return void
	 */
	public function ajax_test_bridge_server(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$bridge_client = $this->get_bridge_manager()->get_bridge_client();

		if ( ! $bridge_client ) {
			wp_send_json_error( [ 'message' => __( 'Bridge Server 未配置', 'wpbridge' ) ] );
			return;
		}

		if ( $bridge_client->health_check() ) {
			wp_send_json_success( [ 'message' => __( '连接成功', 'wpbridge' ) ] );
		} else {
			wp_send_json_error( [ 'message' => __( '连接失败', 'wpbridge' ) ] );
			return;
		}
	}

	/**
	 * AJAX: 安装供应商插件
	 *
	 * @return void
	 */
	public function ajax_install_plugin(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		// 商业包体较大，延长执行时间
		set_time_limit( 600 );

		$plugin_slug = sanitize_key( $this->post_value( 'plugin_slug', '' ) );
		$vendor_id   = sanitize_key( $this->post_value( 'vendor_id', '' ) );

		if ( empty( $plugin_slug ) ) {
			wp_send_json_error( [ 'message' => __( '插件 slug 不能为空', 'wpbridge' ) ] );
			return;
		}

		$vendor_manager = $this->get_bridge_manager()->get_vendor_manager();
		$download_url   = $vendor_manager->get_download_url( $plugin_slug, $vendor_id );

		if ( empty( $download_url ) ) {
			wp_send_json_error( [ 'message' => __( '无法获取下载地址，请检查授权是否有效', 'wpbridge' ) ] );
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/theme-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		// 先下载到本地临时文件
		$tmpfile = download_url( $download_url, 600 );
		if ( is_wp_error( $tmpfile ) ) {
			wp_send_json_error( [ 'message' => __( '下载失败：', 'wpbridge' ) . $tmpfile->get_error_message() ] );
			return;
		}

		// 检查 zip 内容判断是插件还是主题
		$is_theme = $this->detect_package_is_theme( $tmpfile );
		$skin     = new \WP_Ajax_Upgrader_Skin();

		if ( $is_theme ) {
			if ( ! current_user_can( 'install_themes' ) ) {
				wp_delete_file( $tmpfile );
				wp_send_json_error( [ 'message' => __( '没有安装主题的权限', 'wpbridge' ) ] );
				return;
			}
			$upgrader = new \Theme_Upgrader( $skin );
		} else {
			$upgrader = new \Plugin_Upgrader( $skin );
		}

		// 用 upgrader_pre_download 钩子让 Upgrader 直接使用已下载的本地文件
		$use_local = function () use ( $tmpfile ) {
			return $tmpfile;
		};
		add_filter( 'upgrader_pre_download', $use_local );
		$result = $upgrader->install( $download_url );
		remove_filter( 'upgrader_pre_download', $use_local );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
			return;
		}

		if ( $result === false ) {
			$errors = $skin->get_errors();
			$msg    = is_wp_error( $errors ) ? $errors->get_error_message() : __( '安装失败', 'wpbridge' );
			wp_send_json_error( [ 'message' => $msg ] );
			return;
		}

		$installed_file = $is_theme ? $upgrader->theme_info() : $upgrader->plugin_info();
		$type_label     = $is_theme ? __( '主题', 'wpbridge' ) : __( '插件', 'wpbridge' );

		Logger::info(
			'Package installed via vendor',
			[
				'slug'      => $plugin_slug,
				'vendor_id' => $vendor_id,
				'type'      => $is_theme ? 'theme' : 'plugin',
				'file'      => $installed_file,
			]
		);

		wp_send_json_success(
			[
				'message'     => sprintf(
					/* translators: 1: type label, 2: slug */
					__( '%1$s %2$s 安装成功', 'wpbridge' ),
					$type_label,
					$plugin_slug
				),
				'plugin_file' => $installed_file,
				'type'        => $is_theme ? 'theme' : 'plugin',
			]
		);
	}

	/**
	 * 检测 zip 包是主题还是插件
	 *
	 * 主题包含 style.css（带 Theme Name 头），插件包含 .php 文件（带 Plugin Name 头）
	 *
	 * @param string $zip_path zip 文件路径
	 * @return bool true = 主题，false = 插件
	 */
	private function detect_package_is_theme( string $zip_path ): bool {
		$zip = new \ZipArchive();
		if ( $zip->open( $zip_path ) !== true ) {
			return false;
		}

		$is_theme = false;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			// 只检查顶层目录下的 style.css
			if ( preg_match( '#^[^/]+/style\.css$#', $name ) ) {
				$content = $zip->getFromIndex( $i );
				if ( $content !== false && preg_match( '/Theme Name\s*:/i', $content ) ) {
					$is_theme = true;
					break;
				}
			}
		}

		$zip->close();
		return $is_theme;
	}
}
