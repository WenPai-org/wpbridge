<?php
/**
 * 商业商城已授权安装包安全下载与安装器
 *
 * @package WPBridge
 * @since 1.4.0
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Commercial\BridgeManager;
use WPBridge\Core\Logger;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Settings;
use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\Security\SafeHttpClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VendorPackageInstaller {

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		add_action( 'wp_ajax_wpbridge_install_plugin', [ $this, 'ajax_install_plugin' ] );
	}

	private function post_value( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = wp_unslash( $_POST[ $key ] );
		return is_scalar( $value ) ? (string) $value : $default;
	}

	public function ajax_install_plugin(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		set_time_limit( 600 );
		$plugin_slug = sanitize_key( $this->post_value( 'plugin_slug' ) );
		$vendor_id   = sanitize_key( $this->post_value( 'vendor_id' ) );
		if ( '' === $plugin_slug ) {
			wp_send_json_error( [ 'message' => __( '缺少扩展标识', 'wpbridge' ) ] );
			return;
		}

		$bridge_manager = new BridgeManager( $this->settings, RemoteConfig::get_instance() );
		$download_url   = $bridge_manager->get_vendor_manager()->get_download_url( $plugin_slug, $vendor_id );
		if ( empty( $download_url ) ) {
			wp_send_json_error( [ 'message' => __( '无法获取下载地址，请检查商城授权是否有效', 'wpbridge' ) ] );
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/theme-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$tmpfile = SafeHttpClient::download( $download_url, 600 );
		if ( is_wp_error( $tmpfile ) ) {
			Logger::error( 'Vendor package download failed', [ 'slug' => $plugin_slug, 'vendor_id' => $vendor_id, 'error' => $tmpfile->get_error_message() ] );
			wp_send_json_error( [ 'message' => __( '下载更新包失败，请检查网络连接后重试', 'wpbridge' ) ] );
			return;
		}

		$zip_verified = PackageIntegrityVerifier::verify_zip_archive( $tmpfile );
		if ( is_wp_error( $zip_verified ) ) {
			wp_delete_file( $tmpfile );
			Logger::error( 'Vendor package integrity check failed', [ 'slug' => $plugin_slug, 'vendor_id' => $vendor_id, 'error' => $zip_verified->get_error_message() ] );
			wp_send_json_error( [ 'message' => __( '安装包安全校验未通过，请确认更新源可信后重试', 'wpbridge' ) ] );
			return;
		}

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

		$use_local = static fn() => $tmpfile;
		add_filter( 'upgrader_pre_download', $use_local );
		$result = $upgrader->install( $download_url );
		remove_filter( 'upgrader_pre_download', $use_local );

		if ( is_wp_error( $result ) || false === $result ) {
			$errors = is_wp_error( $result ) ? $result : $skin->get_errors();
			if ( is_wp_error( $errors ) ) {
				Logger::error( 'Vendor package install failed', [ 'slug' => $plugin_slug, 'vendor_id' => $vendor_id, 'error' => $errors->get_error_message() ] );
			}
			wp_send_json_error( [ 'message' => __( '扩展安装未完成，请检查站点目录写入权限后重试', 'wpbridge' ) ] );
			return;
		}

		$installed_file = $is_theme ? $upgrader->theme_info() : $upgrader->plugin_info();
		$type_label     = $is_theme ? __( '主题', 'wpbridge' ) : __( '插件', 'wpbridge' );
		Logger::info( 'Package installed via vendor', [ 'slug' => $plugin_slug, 'vendor_id' => $vendor_id, 'file' => $installed_file ] );

		wp_send_json_success(
			[
				'message'     => sprintf( /* translators: 1: type label, 2: slug */ __( '%1$s %2$s 安装完成', 'wpbridge' ), $type_label, $plugin_slug ),
				'plugin_file' => $installed_file,
				'type'        => $is_theme ? 'theme' : 'plugin',
			]
		);
	}

	private function detect_package_is_theme( string $zip_path ): bool {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return false;
		}
		$is_theme = false;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( is_string( $name ) && preg_match( '#^[^/]+/style\.css$#', $name ) ) {
				$content = $zip->getFromIndex( $i );
				if ( false !== $content && preg_match( '/Theme Name\s*:/i', $content ) ) {
					$is_theme = true;
					break;
				}
			}
		}
		$zip->close();
		return $is_theme;
	}
}
