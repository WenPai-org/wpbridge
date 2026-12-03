<?php
/**
 * 插件管理界面 AJAX 处理 Trait
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 负责配置导入导出、版本锁定和备份回滚的 AJAX 端点
 */
trait PluginAjaxTrait {

	/**
	 * AJAX: 导出配置
	 */
	public function ajax_export_config(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足', 'wpbridge' ) ) );
			return;
		}

		$include_secrets = isset( $_POST['include_secrets'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['include_secrets'] ) );

		$config_manager = new ConfigManager();
		$config         = $config_manager->export( $include_secrets );

		wp_send_json_success(
			array(
				'config'   => $config,
				'filename' => 'wpbridge-config-' . gmdate( 'Y-m-d' ) . '.json',
			)
		);
	}

	/**
	 * AJAX: 导入配置
	 */
	public function ajax_import_config(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足', 'wpbridge' ) ) );
			return;
		}

		if ( ! isset( $_POST['config'] ) || ! is_string( $_POST['config'] ) ) {
			wp_send_json_error( array( 'message' => __( '配置数据为空', 'wpbridge' ) ) );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON must remain structurally intact; decoded keys and values are sanitized below.
		$raw_config = wp_unslash( $_POST['config'] );
		if ( '' === $raw_config ) {
			wp_send_json_error( array( 'message' => __( '配置数据为空', 'wpbridge' ) ) );
			return;
		}
		$config = json_decode( $raw_config, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			wp_send_json_error( array( 'message' => __( 'JSON 格式无效', 'wpbridge' ) ) );
			return;
		}

		$merge = isset( $_POST['merge'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['merge'] ) );

		$config_manager = new ConfigManager();
		$result         = $config_manager->import( $config, $merge );

		if ( $result['success'] ) {
			// 清除设置缓存
			$this->settings->clear_cache();

			wp_send_json_success(
				array(
					'message'  => sprintf(
						/* translators: %d: number of imported configuration entries */
						__( '成功导入 %d 项配置', 'wpbridge' ),
						count( $result['imported'] )
					),
					'imported' => $result['imported'],
					'skipped'  => $result['skipped'],
				)
			);
		} else {
			wp_send_json_error(
				array(
					'message' => implode( ', ', $result['errors'] ),
					'errors'  => $result['errors'],
				)
			);
		}
	}

	/**
	 * AJAX: 锁定版本
	 */
	public function ajax_lock_version(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足', 'wpbridge' ) ) );
			return;
		}

		$item_key  = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';
		$lock_type = isset( $_POST['lock_type'] ) ? sanitize_text_field( wp_unslash( $_POST['lock_type'] ) ) : '';
		$version   = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		if ( empty( $item_key ) || empty( $lock_type ) ) {
			wp_send_json_error( array( 'message' => __( '参数不完整', 'wpbridge' ) ) );
			return;
		}

		$version_lock = VersionLock::get_instance();

		if ( $version_lock->lock( $item_key, $lock_type, $version ) ) {
			// 清除更新缓存
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );

			wp_send_json_success(
				array(
					'message' => __( '版本已锁定', 'wpbridge' ),
					'lock'    => $version_lock->get( $item_key ),
				)
			);
		} else {
			wp_send_json_error( array( 'message' => __( '锁定失败', 'wpbridge' ) ) );
			return;
		}
	}

	/**
	 * AJAX: 解锁版本
	 */
	public function ajax_unlock_version(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足', 'wpbridge' ) ) );
			return;
		}

		$item_key = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';

		if ( empty( $item_key ) ) {
			wp_send_json_error( array( 'message' => __( '参数不完整', 'wpbridge' ) ) );
			return;
		}

		$version_lock = VersionLock::get_instance();

		if ( $version_lock->unlock( $item_key ) ) {
			// 清除更新缓存
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );

			wp_send_json_success(
				array(
					'message' => __( '版本已解锁', 'wpbridge' ),
				)
			);
		} else {
			wp_send_json_error( array( 'message' => __( '解锁失败', 'wpbridge' ) ) );
			return;
		}
	}

	/**
	 * AJAX: 回滚到备份
	 */
	public function ajax_rollback(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足', 'wpbridge' ) ) );
			return;
		}

		$item_key  = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( empty( $item_key ) || empty( $backup_id ) ) {
			wp_send_json_error( array( 'message' => __( '参数不完整', 'wpbridge' ) ) );
			return;
		}

		$backup_manager = BackupManager::get_instance();
		$result         = $backup_manager->rollback( $item_key, $backup_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			return;
		}

		wp_send_json_success(
			array(
				'message' => __( '回滚成功', 'wpbridge' ),
			)
		);
	}

	/**
	 * AJAX: 获取备份列表
	 */
	public function ajax_get_backups(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( '权限不足', 'wpbridge' ) ) );
			return;
		}

		$item_key = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';

		if ( empty( $item_key ) ) {
			wp_send_json_error( array( 'message' => __( '参数不完整', 'wpbridge' ) ) );
			return;
		}

		$backup_manager = BackupManager::get_instance();
		$backups        = $backup_manager->get_item_backups( $item_key );

		wp_send_json_success(
			array(
				'backups' => $backups,
			)
		);
	}
}
