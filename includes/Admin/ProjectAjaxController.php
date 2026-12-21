<?php
/**
 * 已安装插件与主题归属源路由 AJAX 控制器
 *
 * @package WPBridge
 * @since 1.4.0
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\Security\Validator;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProjectAjaxController {

	private SourceManager $source_manager;

	public function __construct( Settings $settings ) {
		$this->source_manager = new SourceManager( $settings );

		add_action( 'wp_ajax_wpbridge_set_item_source', [ $this, 'ajax_set_item_source' ] );
		add_action( 'wp_ajax_wpbridge_batch_set_source', [ $this, 'ajax_batch_set_source' ] );
		add_action( 'wp_ajax_wpbridge_save_item_config', [ $this, 'ajax_save_item_config' ] );
	}

	private function post_value( string $key, $default = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = wp_unslash( $_POST[ $key ] );
		if ( is_array( $default ) ) {
			return is_array( $value ) ? $value : $default;
		}
		return is_scalar( $value ) ? $value : $default;
	}

	private function verify_admin_ajax(): bool {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return false;
		}
		return true;
	}

	public function ajax_set_item_source(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$item_key   = sanitize_text_field( (string) $this->post_value( 'item_key', '' ) );
		$source_key = sanitize_text_field( (string) $this->post_value( 'source_key', '' ) );
		if ( '' === $item_key ) {
			wp_send_json_error( [ 'message' => __( '缺少扩展标识', 'wpbridge' ) ] );
			return;
		}

		$item_manager = new ItemSourceManager( new SourceRegistry() );
		if ( 'default' === $source_key || '' === $source_key ) {
			$item_manager->delete( $item_key );
			$result = true;
		} elseif ( 'disabled' === $source_key ) {
			$result = $item_manager->disable_updates( $item_key );
		} else {
			$result = $item_manager->set_source( $item_key, $source_key );
		}

		if ( $result ) {
			AdminPage::flush_update_transients();
			wp_send_json_success( [ 'message' => __( '扩展更新源已更新', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_error( [ 'message' => __( '所选更新源不可用', 'wpbridge' ) ] );
	}

	public function ajax_batch_set_source(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$item_keys  = array_map( 'sanitize_text_field', (array) $this->post_value( 'item_keys', [] ) );
		$action     = sanitize_key( (string) $this->post_value( 'bulk_action', '' ) );
		$source_key = sanitize_text_field( (string) $this->post_value( 'source_key', '' ) );

		if ( empty( $item_keys ) || ! in_array( $action, [ 'set_source', 'reset_default', 'disable' ], true ) ) {
			wp_send_json_error( [ 'message' => __( '批量操作参数无效', 'wpbridge' ) ] );
			return;
		}

		$item_manager = new ItemSourceManager( new SourceRegistry() );
		$success      = 0;
		foreach ( $item_keys as $item_key ) {
			$ok = false;
			if ( 'set_source' === $action && '' !== $source_key ) {
				$ok = $item_manager->set_source( $item_key, $source_key );
			} elseif ( 'reset_default' === $action ) {
				$item_manager->delete( $item_key );
				$ok = true;
			} elseif ( 'disable' === $action ) {
				$ok = $item_manager->disable_updates( $item_key );
			}
			if ( $ok ) {
				++$success;
			}
		}

		AdminPage::flush_update_transients();
		wp_send_json_success(
			[
				'message' => sprintf( /* translators: %d: updated item count */ __( '已更新 %d 项扩展的更新源配置', 'wpbridge' ), $success ),
				'count'   => $success,
			]
		);
	}

	public function ajax_save_item_config(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$item_key = sanitize_text_field( (string) $this->post_value( 'item_key', '' ) );
		$mode     = sanitize_key( (string) $this->post_value( 'mode', 'default' ) );
		if ( '' === $item_key || ! in_array( $mode, [ 'default', 'custom', 'disabled' ], true ) ) {
			wp_send_json_error( [ 'message' => __( '配置参数无效', 'wpbridge' ) ] );
			return;
		}

		$item_manager = new ItemSourceManager( new SourceRegistry() );
		if ( 'default' === $mode ) {
			$item_manager->delete( $item_key );
			AdminPage::flush_update_transients();
			wp_send_json_success( [ 'message' => __( '已恢复默认更新通道', 'wpbridge' ) ] );
			return;
		}
		if ( 'disabled' === $mode ) {
			$item_manager->disable_updates( $item_key );
			AdminPage::flush_update_transients();
			wp_send_json_success( [ 'message' => __( '已暂停该扩展自动更新检查', 'wpbridge' ) ] );
			return;
		}

		$url   = esc_url_raw( (string) $this->post_value( 'url', '' ) );
		$type  = sanitize_key( (string) $this->post_value( 'type', 'json' ) );
		$name  = sanitize_text_field( (string) $this->post_value( 'name', '' ) );
		$token = sanitize_text_field( (string) $this->post_value( 'token', '' ) );

		if ( '' === $url || ! Validator::is_valid_url( $url ) ) {
			wp_send_json_error( [ 'message' => __( '更新地址格式无效或不允许访问内网地址', 'wpbridge' ) ] );
			return;
		}

		$source_key        = 'inline_' . md5( $item_key . '_' . $url );
		$source            = new SourceModel();
		$source->id        = $source_key;
		$source->name      = '' !== $name ? $name : ( (string) wp_parse_url( $url, PHP_URL_HOST ) ?: 'Custom Source' );
		$source->type      = SourceType::is_valid( $type ) ? $type : SourceType::JSON;
		$source->api_url   = $url;
		$source->enabled   = true;
		$source->priority  = 10;
		$source->is_inline = true;
		if ( '' !== $token ) {
			$source->auth_token = Encryption::encrypt( $token );
		}
		if ( 0 === strpos( $item_key, 'theme:' ) ) {
			$source->item_type = 'theme';
			$source->slug      = substr( $item_key, 6 );
		} else {
			$source->item_type = 'plugin';
			$source->slug      = 0 === strpos( $item_key, 'plugin:' ) ? dirname( substr( $item_key, 7 ) ) : $item_key;
		}

		if ( ! $this->source_manager->add( $source ) ) {
			wp_send_json_error( [ 'message' => __( '创建专属更新源失败', 'wpbridge' ) ] );
			return;
		}

		AdminPage::sync_source_model_to_registry( $source );
		$item_manager->set(
			$item_key,
			[
				'mode'       => ItemSourceManager::MODE_CUSTOM,
				'source_ids' => [ $source_key => 10 ],
			]
		);
		AdminPage::flush_update_transients();
		wp_send_json_success( [ 'message' => __( '扩展专属更新源已保存', 'wpbridge' ), 'source_key' => $source_key ] );
	}
}
