<?php
/**
 * AdminPage per-item source assignment and quick setup AJAX handlers.
 *
 * @package WPBridge
 */

namespace WPBridge\Admin;

use WPBridge\Core\Logger;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\Commercial\UpdateAuthorizationClient;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 项目级源配置与快速配置 AJAX 处理器 Trait
 */
trait AdminPageItemAjaxTrait {
	/**
	 * AJAX: 设置项目更新源
	 */
	public function ajax_set_item_source(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key   = sanitize_text_field( $this->post_value( 'item_key', '' ) );
		$source_key = sanitize_text_field( $this->post_value( 'source_key', '' ) );

		if ( empty( $item_key ) ) {
			wp_send_json_error( [ 'message' => __( '项目键不能为空', 'wpbridge' ) ] );
			return;
		}

		$source_registry = new \WPBridge\Core\SourceRegistry();
		$item_manager    = new \WPBridge\Core\ItemSourceManager( $source_registry );

		$result = false;

		if ( $source_key === 'default' ) {
			// 重置为默认
			$result = $item_manager->delete( $item_key );
			if ( ! $result ) {
				// 如果删除失败（可能不存在），也算成功
				$result = true;
			}
		} elseif ( $source_key === 'disabled' ) {
			// 禁用更新
			$result = $item_manager->disable_updates( $item_key );
		} else {
			// 设置自定义源
			$result = $item_manager->set_source( $item_key, $source_key );
		}

		if ( $result ) {
			wp_send_json_success( [ 'message' => __( '配置已保存', 'wpbridge' ) ] );
		} else {
			wp_send_json_error( [ 'message' => __( '保存失败', 'wpbridge' ) ] );
			return;
		}
	}

	/**
	 * AJAX: 批量设置更新源
	 */
	public function ajax_batch_set_source(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_keys  = array_map( 'sanitize_text_field', (array) $this->post_value( 'item_keys', [] ) );
		$action     = sanitize_text_field( $this->post_value( 'bulk_action', '' ) );
		$source_key = sanitize_text_field( $this->post_value( 'source_key', '' ) );

		if ( empty( $item_keys ) ) {
			wp_send_json_error( [ 'message' => __( '请选择项目', 'wpbridge' ) ] );
			return;
		}

		// 白名单验证操作类型
		$allowed_actions = [ 'set_source', 'reset_default', 'disable' ];
		if ( ! in_array( $action, $allowed_actions, true ) ) {
			wp_send_json_error( [ 'message' => __( '无效操作', 'wpbridge' ) ] );
			return;
		}

		$source_registry = new \WPBridge\Core\SourceRegistry();
		$item_manager    = new \WPBridge\Core\ItemSourceManager( $source_registry );

		$success = 0;

		foreach ( $item_keys as $item_key ) {
			$result = false;

			switch ( $action ) {
				case 'set_source':
					if ( ! empty( $source_key ) ) {
						$result = $item_manager->set_source( $item_key, $source_key );
					}
					break;

				case 'reset_default':
					$result = $item_manager->delete( $item_key );
					if ( ! $result ) {
						$result = true; // 不存在也算成功
					}
					break;

				case 'disable':
					$result = $item_manager->disable_updates( $item_key );
					break;
			}

			if ( $result ) {
				++$success;
			}
		}

		wp_send_json_success(
			[
				'message' => sprintf(
					/* translators: %d: number of items */
					__( '已更新 %d 个项目', 'wpbridge' ),
					$success
				),
				'count'   => $success,
			]
		);
	}

	/**
	 * AJAX: 保存默认规则
	 */
	public function ajax_save_defaults(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$defaults_manager = new \WPBridge\Core\DefaultsManager();

		// 全局默认 - 清理输入
		$global_sources = array_map( 'sanitize_text_field', array_keys( (array) $this->post_value( 'global_sources', [] ) ) );
		$defaults_manager->set_source_order( \WPBridge\Core\DefaultsManager::SCOPE_GLOBAL, $global_sources );

		// 插件默认
		if ( ! empty( $this->post_value( 'plugin_override' ) ) ) {
			$plugin_sources = array_map( 'sanitize_text_field', array_keys( (array) $this->post_value( 'plugin_sources', [] ) ) );
			$defaults_manager->set_source_order( \WPBridge\Core\DefaultsManager::SCOPE_PLUGIN, $plugin_sources );
		} else {
			$defaults_manager->set_source_order( \WPBridge\Core\DefaultsManager::SCOPE_PLUGIN, [] );
		}

		// 主题默认
		if ( ! empty( $this->post_value( 'theme_override' ) ) ) {
			$theme_sources = array_map( 'sanitize_text_field', array_keys( (array) $this->post_value( 'theme_sources', [] ) ) );
			$defaults_manager->set_source_order( \WPBridge\Core\DefaultsManager::SCOPE_THEME, $theme_sources );
		} else {
			$defaults_manager->set_source_order( \WPBridge\Core\DefaultsManager::SCOPE_THEME, [] );
		}

		wp_send_json_success( [ 'message' => __( '默认规则已保存', 'wpbridge' ) ] );
	}

	/**
	 * AJAX: 快速设置更新源 (P1)
	 *
	 * 允许用户直接输入 URL，自动创建内联源并关联到项目
	 */
	public function ajax_quick_setup_source(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key = sanitize_text_field( $this->post_value( 'item_key', '' ) );
		$url      = esc_url_raw( $this->post_value( 'url', '' ) );
		$type     = sanitize_text_field( $this->post_value( 'type', 'json' ) );
		$name     = sanitize_text_field( $this->post_value( 'name', '' ) );
		$token    = sanitize_text_field( $this->post_value( 'token', '' ) );

		if ( empty( $item_key ) || empty( $url ) ) {
			wp_send_json_error( [ 'message' => __( '缺少必要参数', 'wpbridge' ) ] );
			return;
		}

		// SSRF 防护：校验 URL 格式 + 禁止内网地址
		if ( ! \WPBridge\Security\Validator::is_valid_url( $url ) ) {
			wp_send_json_error( [ 'message' => __( '无效的 URL 或不允许访问内网地址', 'wpbridge' ) ] );
			return;
		}

		// "Git 仓库" 选项：根据 URL 自动识别具体平台
		if ( $type === 'git' ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( $host && strpos( $host, 'github.com' ) !== false ) {
				$type = 'github';
			} elseif ( $host && strpos( $host, 'gitlab.com' ) !== false ) {
				$type = 'gitlab';
			} elseif ( $host && strpos( $host, 'gitee.com' ) !== false ) {
				$type = 'gitee';
			} else {
				$type = 'github';
			}
		}

		// 验证源类型白名单
		$allowed_types = [ 'json', 'github', 'gitlab', 'gitee', 'wenpai_git', 'zip', 'arkpress', 'aspirecloud', 'fair', 'puc' ];
		if ( ! in_array( $type, $allowed_types, true ) ) {
			$type = 'json';
		}

		// 生成唯一的源 key（内联源使用 inline_ 前缀）
		$source_key = 'inline_' . md5( $item_key . '_' . $url );

		// 如果名称为空，从 URL 生成
		if ( empty( $name ) ) {
			$parsed_url = wp_parse_url( $url );
			$name       = $parsed_url['host'] ?? 'Custom Source';
		}

		// 创建内联源
		$source            = new SourceModel();
		$source->id        = $source_key;
		$source->name      = $name;
		$source->type      = $type;
		$source->api_url   = $url;
		$source->enabled   = true;
		$source->priority  = 10; // 首选源
		$source->is_inline = true; // 标记为内联源

		// 如果提供了 token，加密存储
		if ( ! empty( $token ) ) {
			$source->auth_token = Encryption::encrypt( $token );
		}

		// 从 item_key 推断项目类型
		if ( strpos( $item_key, 'plugin:' ) === 0 ) {
			$source->item_type = 'plugin';
			$source->slug      = str_replace( 'plugin:', '', $item_key );
		} elseif ( strpos( $item_key, 'theme:' ) === 0 ) {
			$source->item_type = 'theme';
			$source->slug      = str_replace( 'theme:', '', $item_key );
		}

		// 保存源
		$result = $this->source_manager->add( $source );

		if ( ! $result ) {
			wp_send_json_error( [ 'message' => __( '创建更新源失败', 'wpbridge' ) ] );
			return;
		}

		$this->sync_source_to_registry( $source );

		// 关联到项目
		$source_registry = new SourceRegistry();
		$item_manager    = new \WPBridge\Core\ItemSourceManager( $source_registry );
		$item_manager->set(
			$item_key,
			[
				'mode'       => \WPBridge\Core\ItemSourceManager::MODE_CUSTOM,
				'source_ids' => [ $source_key => 10 ],
			]
		);

		wp_send_json_success(
			[
				'message'    => __( '更新源已设置', 'wpbridge' ),
				'source_key' => $source_key,
			]
		);
	}

	/**
	 * AJAX: 保存项目配置 (统一接口)
	 *
	 * 支持三种模式：default, custom, disabled
	 */
	public function ajax_save_item_config(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key = sanitize_text_field( $this->post_value( 'item_key', '' ) );
		$mode     = sanitize_text_field( $this->post_value( 'mode', 'default' ) );

		if ( empty( $item_key ) ) {
			wp_send_json_error( [ 'message' => __( '缺少必要参数', 'wpbridge' ) ] );
			return;
		}

		// 验证模式白名单
		$allowed_modes = [ 'default', 'custom', 'disabled' ];
		if ( ! in_array( $mode, $allowed_modes, true ) ) {
			wp_send_json_error( [ 'message' => __( '无效的模式', 'wpbridge' ) ] );
			return;
		}

		$source_registry = new \WPBridge\Core\SourceRegistry();
		$item_manager    = new \WPBridge\Core\ItemSourceManager( $source_registry );

		$result = false;

		switch ( $mode ) {
			case 'default':
				// 重置为默认
				$result = $item_manager->delete( $item_key );
				if ( ! $result ) {
					$result = true; // 如果不存在也算成功
				}
				break;

			case 'disabled':
				// 禁用更新
				$result = $item_manager->disable_updates( $item_key );
				break;

			case 'custom':
				// 自定义源 - 需要 URL
				$url   = esc_url_raw( $this->post_value( 'url', '' ) );
				$type  = sanitize_text_field( $this->post_value( 'type', 'json' ) );
				$name  = sanitize_text_field( $this->post_value( 'name', '' ) );
				$token = sanitize_text_field( $this->post_value( 'token', '' ) );

				if ( empty( $url ) ) {
					wp_send_json_error( [ 'message' => __( '请输入更新地址', 'wpbridge' ) ] );
					return;
				}

				// SSRF 防护：校验 URL 格式 + 禁止内网地址
				if ( ! \WPBridge\Security\Validator::is_valid_url( $url ) ) {
					wp_send_json_error( [ 'message' => __( '无效的 URL 或不允许访问内网地址', 'wpbridge' ) ] );
					return;
				}

				// 验证源类型白名单
				$allowed_types = [ 'json', 'github', 'gitlab', 'gitee', 'wenpai_git', 'zip', 'arkpress', 'aspirecloud', 'fair', 'puc' ];
				if ( ! in_array( $type, $allowed_types, true ) ) {
					$type = 'json';
				}

				// 生成唯一的源 key
				$source_key = 'inline_' . md5( $item_key . '_' . $url );

				// 如果名称为空，从 URL 生成
				if ( empty( $name ) ) {
					$parsed_url = wp_parse_url( $url );
					$name       = $parsed_url['host'] ?? 'Custom Source';
				}

				// 创建内联源
				$source            = new SourceModel();
				$source->id        = $source_key;
				$source->name      = $name;
				$source->type      = $type;
				$source->api_url   = $url;
				$source->enabled   = true;
				$source->priority  = 10;
				$source->is_inline = true;

				if ( ! empty( $token ) ) {
					$source->auth_token = Encryption::encrypt( $token );
				}

				// 从 item_key 推断项目类型
				if ( strpos( $item_key, 'plugin:' ) === 0 ) {
					$source->item_type = 'plugin';
					$source->slug      = str_replace( 'plugin:', '', $item_key );
				} elseif ( strpos( $item_key, 'theme:' ) === 0 ) {
					$source->item_type = 'theme';
					$source->slug      = str_replace( 'theme:', '', $item_key );
				}

				// 保存源
				$save_result = $this->source_manager->add( $source );

				if ( ! $save_result ) {
					wp_send_json_error( [ 'message' => __( '创建更新源失败', 'wpbridge' ) ] );
					return;
				}

				$this->sync_source_to_registry( $source );

				// 关联到项目
				$result = $item_manager->set(
					$item_key,
					[
						'mode'       => \WPBridge\Core\ItemSourceManager::MODE_CUSTOM,
						'source_ids' => [ $source_key => 10 ],
					]
				);
				break;
		}

		if ( $result ) {
			wp_send_json_success( [ 'message' => __( '配置已保存', 'wpbridge' ) ] );
		} else {
			wp_send_json_error( [ 'message' => __( '保存失败', 'wpbridge' ) ] );
			return;
		}
	}
}
