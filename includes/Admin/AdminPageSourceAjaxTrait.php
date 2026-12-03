<?php
/**
 * AdminPage source, settings, and API key AJAX/action handlers.
 *
 * @package WPBridge
 */

namespace WPBridge\Admin;

use WPBridge\Core\Logger;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;
use WPBridge\Cache\HealthChecker;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 源管理、设置保存与 API 密钥 AJAX 处理器 Trait
 */
trait AdminPageSourceAjaxTrait {
	/**
	 * 处理删除源
	 */
	private function handle_delete_source(): void {
		$source_id = sanitize_text_field( $this->post_value( 'source_id', '' ) );

		if ( empty( $source_id ) ) {
			$this->add_notice( 'error', __( '无效的源 ID', 'wpbridge' ) );
			return;
		}

		if ( $this->source_manager->delete( $source_id ) ) {
			$registry        = new SourceRegistry();
			$registry_source = $registry->get( $source_id );
			$registry->delete( $source_id );

			if ( ! empty( $registry_source['auth_secret_ref'] ) ) {
				delete_option( 'wpbridge_secret_' . $registry_source['auth_secret_ref'] );
			}

			$this->clear_update_transients();
			$this->add_notice( 'success', __( '更新源已删除', 'wpbridge' ) );
		} else {
			$this->add_notice( 'error', __( '删除失败，可能是预置源', 'wpbridge' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * 处理保存设置
	 */
	private function handle_save_settings(): void {
		// 验证并限制请求超时范围
		$request_timeout = (int) ( $this->post_value( 'request_timeout', 10 ) );
		$request_timeout = max( 5, min( 60, $request_timeout ) );

		// 验证缓存 TTL
		$valid_ttls = [ 3600, 21600, 43200, 86400 ];
		$cache_ttl  = (int) ( $this->post_value( 'cache_ttl', 43200 ) );
		if ( ! in_array( $cache_ttl, $valid_ttls, true ) ) {
			$cache_ttl = 43200;
		}

		// 保留现有的 api 设置
		$current  = $this->settings->get_all();
		$settings = [
			'debug_mode'      => ( $this->post_value( 'debug_mode', '' ) ) === '1' || ( $this->post_value( 'debug_mode', '' ) ) === 'on',
			'cache_ttl'       => $cache_ttl,
			'request_timeout' => $request_timeout,
			'backup_enabled'  => ! empty( $this->post_value( 'backup_enabled' ) ),
			'api'             => $current['api'] ?? [],
		];

		if ( $this->settings->update( $settings ) ) {
			$this->add_notice( 'success', __( '设置已保存', 'wpbridge' ) );
		} else {
			$this->add_notice( 'error', __( '保存失败', 'wpbridge' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#settings' ) );
		exit;
	}

	/**
	 * 处理保存 API 设置
	 */
	private function handle_save_api_settings(): void {
		// 验证速率限制范围
		$rate_limit = (int) ( $this->post_value( 'rate_limit', 100 ) );
		$rate_limit = max( 10, min( 10000, $rate_limit ) );

		// 获取当前设置
		$current      = $this->settings->get_all();
		$api_settings = $current['api'] ?? [];

		// 更新 API 设置
		$api_settings['enabled']      = ! empty( $this->post_value( 'api_enabled' ) );
		$api_settings['require_auth'] = ! empty( $this->post_value( 'require_auth' ) );
		$api_settings['rate_limit']   = $rate_limit;

		// 保留现有的 keys
		if ( ! isset( $api_settings['keys'] ) ) {
			$api_settings['keys'] = [];
		}

		$current['api'] = $api_settings;

		if ( $this->settings->update( $current ) ) {
			$this->add_notice( 'success', __( 'API 设置已保存', 'wpbridge' ) );
		} else {
			$this->add_notice( 'error', __( '保存失败', 'wpbridge' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '#api' ) );
		exit;
	}

	/**
	 * AJAX: 切换源状态
	 */
	public function ajax_toggle_source(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$source_id = sanitize_text_field( $this->post_value( 'source_id', '' ) );
		$enabled   = ! empty( $this->post_value( 'enabled' ) );

		$legacy_source   = $this->source_manager->get( $source_id );
		$registry       = new SourceRegistry();
		$registry_source = $registry->get( $source_id );

		if ( null === $legacy_source && null === $registry_source ) {
			wp_send_json_error( [ 'message' => __( '更新源不存在', 'wpbridge' ) ] );
			return;
		}

		$legacy_ok = null === $legacy_source
			|| $legacy_source->enabled === $enabled
			|| $this->source_manager->toggle( $source_id, $enabled );
		$registry_ok = null === $registry_source
			|| (bool) $registry_source['enabled'] === $enabled
			|| $registry->toggle( $source_id, $enabled );

		if ( $legacy_ok && $registry_ok ) {
			$this->clear_update_transients();
			wp_send_json_success( [ 'message' => __( '状态已更新', 'wpbridge' ) ] );
		} else {
			wp_send_json_error( [ 'message' => __( '更新失败', 'wpbridge' ) ] );
			return;
		}
	}

	/**
	 * 清除源状态变更后可能过期的更新结果。
	 */
	private function clear_update_transients(): void {
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		\WPBridge\Core\Plugin::clear_all_cache();
	}

	/**
	 * AJAX: 测试源连通性
	 */
	public function ajax_test_source(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$source_id = sanitize_text_field( $this->post_value( 'source_id', '' ) );
		$source    = $this->source_manager->get( $source_id );

		if ( null === $source ) {
			wp_send_json_error( [ 'message' => __( '源不存在', 'wpbridge' ) ] );
			return;
		}

		$checker = new HealthChecker();
		$status  = $checker->check( $source, true );

		wp_send_json_success(
			[
				'status'        => $status->status,
				'response_time' => $status->response_time,
				'error'         => $status->error,
			]
		);
	}

	/**
	 * AJAX: 清除缓存
	 */
	public function ajax_clear_cache(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		\WPBridge\Core\Plugin::clear_all_cache();

		wp_send_json_success( [ 'message' => __( '缓存已清除', 'wpbridge' ) ] );
	}

	/**
	 * AJAX: 添加更新源（简化版，仅 URL + token）
	 */
	public function ajax_add_source(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		try {
			$api_url   = esc_url_raw( $this->post_value( 'api_url', '' ) );
			$raw_token = sanitize_text_field( $this->post_value( 'auth_token', '' ) );

			if ( empty( $api_url ) ) {
				wp_send_json_error( [ 'message' => __( '请输入更新源地址', 'wpbridge' ) ] );
				return;
			}

			// 重复源检测
			$existing = $this->source_manager->get_all();
			foreach ( $existing as $src ) {
				if ( isset( $src->api_url ) && untrailingslashit( $src->api_url ) === untrailingslashit( $api_url ) ) {
					wp_send_json_error(
						[
							'message' => sprintf(
							/* translators: %s: existing source name */
								__( '该地址已存在更新源「%s」，请勿重复添加', 'wpbridge' ),
								$src->name
							),
						]
					);
				}
			}

			// 自动识别类型
			$host = wp_parse_url( $api_url, PHP_URL_HOST );
			$path = wp_parse_url( $api_url, PHP_URL_PATH ) ?? '';
			if ( strpos( $path, '/wp-json/bridge/v1' ) !== false ) {
				$type = SourceType::BRIDGE_SERVER;
			} elseif ( $host && strpos( $host, 'github.com' ) !== false ) {
				$type = SourceType::GITHUB;
			} elseif ( $host && strpos( $host, 'gitlab.com' ) !== false ) {
				$type = SourceType::GITLAB;
			} elseif ( $host && strpos( $host, 'gitee.com' ) !== false ) {
				$type = SourceType::GITEE;
			} elseif ( $host && strpos( $host, 'feicode.com' ) !== false ) {
				$type = 'wenpai_git';
			} elseif ( preg_match( '/\.zip$/i', wp_parse_url( $api_url, PHP_URL_PATH ) ?? '' ) ) {
				$type = SourceType::ZIP;
			} else {
				$type = SourceType::JSON;
			}

			$source           = new SourceModel();
			$source->type     = $type;
			$source->api_url  = $api_url;
			$source->enabled  = true;
			$source->priority = 50;

			// 自动提取 slug
			$path = trim( wp_parse_url( $api_url, PHP_URL_PATH ) ?? '', '/' );
			if ( preg_match( '#([^/]+)/([^/]+?)(?:\.git)?$#', $path, $m ) ) {
				$slug_candidate = sanitize_title( $m[2] );
				if ( ! empty( $slug_candidate ) ) {
					$source->slug = $slug_candidate;
				}
			}

			// 自动生成名称
			if ( $type === SourceType::BRIDGE_SERVER ) {
				$source->name = $host ? sprintf( /* translators: %s: Bridge server host */ __( 'Bridge: %s', 'wpbridge' ), $host ) : __( 'Bridge Server', 'wpbridge' );
			} elseif ( ! empty( $source->slug ) ) {
				$source->name = ucwords( str_replace( [ '-', '_' ], ' ', $source->slug ) );
			} else {
				$source->name = $host ?: __( '自定义源', 'wpbridge' );
			}

			// 推断 item_type
			$slug_lower        = strtolower( $source->slug . ' ' . $source->name );
			$source->item_type = ( strpos( $slug_lower, 'theme' ) !== false ) ? 'theme' : 'plugin';

			// 加密 token
			if ( ! empty( $raw_token ) ) {
				$source->auth_token = Encryption::encrypt( $raw_token );
			}

			// 验证
			$errors = $source->validate();
			if ( ! empty( $errors ) ) {
				wp_send_json_error( [ 'message' => implode( ', ', $errors ) ] );
				return;
			}

			// 保存
			$result = $this->source_manager->add( $source );
			if ( ! $result ) {
				wp_send_json_error( [ 'message' => __( '保存失败', 'wpbridge' ) ] );
				return;
			}

			wp_send_json_success(
				[
					'message' => sprintf(
					/* translators: %s: source name */
						__( '已添加更新源：%s', 'wpbridge' ),
						$source->name
					),
					'source'  => [
						'id'   => $source->id,
						'name' => $source->name,
						'type' => $source->type,
					],
				]
			);
		} catch ( \Exception $e ) {
			Logger::error( 'ajax_add_source 异常', [ 'error' => $e->getMessage() ] );
			wp_send_json_error(
				[
					'message' => __( '操作失败，请稍后重试', 'wpbridge' ),
					'code'    => 'internal_error',
				]
			);
		}
	}

	/**
	 * AJAX: 清除日志
	 */
	public function ajax_clear_logs(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		Logger::clear();

		wp_send_json_success( [ 'message' => __( '日志已清除', 'wpbridge' ) ] );
	}

	/**
	 * AJAX: 生成 API Key
	 */
	public function ajax_generate_api_key(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$key_name = sanitize_text_field( $this->post_value( 'key_name', '' ) );
		if ( empty( $key_name ) ) {
			$key_name = __( '未命名', 'wpbridge' );
		}

		try {
			// 生成随机 API Key
			$api_key = 'wpb_' . bin2hex( random_bytes( 24 ) );
		} catch ( \Exception $e ) {
			wp_send_json_error( [ 'message' => __( '生成随机数失败', 'wpbridge' ) ] );
			return;
		}

		// 生成唯一 ID
		$key_id = 'key_' . wp_generate_uuid4();

		// 获取当前 API 设置
		$settings     = $this->settings->get_all();
		$api_settings = $settings['api'] ?? [];
		$keys         = $api_settings['keys'] ?? [];

		// 添加新 Key（使用与 ApiKeyManager 一致的字段名）
		$keys[] = [
			'id'         => $key_id,
			'name'       => $key_name,
			'key_hash'   => password_hash( $api_key, PASSWORD_DEFAULT ),
			'key_prefix' => substr( $api_key, 0, 4 ) . '...' . substr( $api_key, -4 ),
			'created_at' => current_time( 'mysql' ),
			'last_used'  => null,
		];

		$api_settings['keys'] = $keys;
		$settings['api']      = $api_settings;

		if ( $this->settings->update( $settings ) ) {
			wp_send_json_success(
				[
					'message' => __( 'API Key 已生成', 'wpbridge' ),
					'api_key' => $api_key,
					'key_id'  => $key_id,
				]
			);
		} else {
			wp_send_json_error( [ 'message' => __( '生成失败', 'wpbridge' ) ] );
			return;
		}
	}

	/**
	 * AJAX: 撤销 API Key
	 */
	public function ajax_revoke_api_key(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$key_id = sanitize_text_field( $this->post_value( 'key_id', '' ) );

		if ( empty( $key_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Key ID 不能为空', 'wpbridge' ) ] );
			return;
		}

		// 获取当前 API 设置
		$settings     = $this->settings->get_all();
		$api_settings = $settings['api'] ?? [];
		$keys         = $api_settings['keys'] ?? [];

		// 通过 ID 查找并移除 Key
		$found = false;
		foreach ( $keys as $index => $key ) {
			if ( isset( $key['id'] ) && $key['id'] === $key_id ) {
				array_splice( $keys, $index, 1 );
				$found = true;
				break;
			}
		}

		if ( ! $found ) {
			wp_send_json_error( [ 'message' => __( 'Key 不存在', 'wpbridge' ) ] );
			return;
		}

		$api_settings['keys'] = $keys;
		$settings['api']      = $api_settings;

		if ( $this->settings->update( $settings ) ) {
			wp_send_json_success( [ 'message' => __( 'API Key 已撤销', 'wpbridge' ) ] );
		} else {
			wp_send_json_error( [ 'message' => __( '撤销失败', 'wpbridge' ) ] );
			return;
		}
	}
}
