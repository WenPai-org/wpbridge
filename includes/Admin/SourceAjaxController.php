<?php
/**
 * 更新源、缓存与诊断日志 AJAX 控制器
 *
 * @package WPBridge
 * @since 1.4.0
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Cache\HealthChecker;
use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SourceAjaxController {

	private SourceManager $source_manager;

	public function __construct( Settings $settings, bool $register_hooks = true ) {
		$this->source_manager = new SourceManager( $settings );

		if ( $register_hooks ) {
			add_action( 'wp_ajax_wpbridge_toggle_source', [ $this, 'ajax_toggle_source' ] );
			add_action( 'wp_ajax_wpbridge_test_source', [ $this, 'ajax_test_source' ] );
			add_action( 'wp_ajax_wpbridge_add_source', [ $this, 'ajax_add_source' ] );
			add_action( 'wp_ajax_wpbridge_delete_source', [ $this, 'ajax_delete_source' ] );
			add_action( 'wp_ajax_wpbridge_clear_cache', [ $this, 'ajax_clear_cache' ] );
			add_action( 'wp_ajax_wpbridge_check_updates', [ $this, 'ajax_check_updates' ] );
			add_action( 'wp_ajax_wpbridge_run_diagnostics', [ $this, 'ajax_run_diagnostics' ] );
			add_action( 'wp_ajax_wpbridge_clear_logs', [ $this, 'ajax_clear_logs' ] );
		}
	}

	private function post_value( string $key, $default = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = wp_unslash( $_POST[ $key ] );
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

	public function ajax_toggle_source(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$source_id = sanitize_text_field( (string) $this->post_value( 'source_id', '' ) );
		$enabled   = ! empty( $this->post_value( 'enabled' ) );

		if ( 'wenpai-open' === $source_id && ! $enabled ) {
			wp_send_json_error( [ 'message' => __( '文派开源更新源为核心必选通道，不可关闭', 'wpbridge' ) ] );
			return;
		}

		if ( in_array( $source_id, [ 'fair', 'aspirecloud' ], true ) && $enabled && ! SuiteIntegration::is_wpcy_active() ) {
			wp_send_json_error( [ 'message' => __( '需先安装并启用文派叶子后，才能开启 FAIR 联邦源', 'wpbridge' ) ] );
			return;
		}

		$legacy_source   = $this->source_manager->get( $source_id );
		$registry        = new SourceRegistry();
		$registry_source = $registry->get( $source_id );

		if ( null === $legacy_source && null === $registry_source && PresetSources::is_preset_id( $source_id ) ) {
			$preset_tpl = PresetSources::get_by_id( $source_id );
			if ( is_array( $preset_tpl ) ) {
				if ( '' === (string) ( $preset_tpl['api_url'] ?? '' ) ) {
					wp_send_json_error( [ 'message' => __( '该预置源需先填写自托管服务地址后再启用', 'wpbridge' ) ] );
					return;
				}
				$preset_tpl['enabled'] = $enabled;
				$model                 = SourceModel::from_array( $preset_tpl );
				if ( $this->source_manager->add( $model ) ) {
					AdminPage::sync_source_model_to_registry( $model );
					AdminPage::flush_update_transients();
					wp_send_json_success( [ 'message' => __( '更新源已启用', 'wpbridge' ) ] );
					return;
				}
			}
		}

		if ( null === $legacy_source && null === $registry_source ) {
			wp_send_json_error( [ 'message' => __( '更新源不存在', 'wpbridge' ) ] );
			return;
		}

		$legacy_ok   = null === $legacy_source || $legacy_source->enabled === $enabled || $this->source_manager->toggle( $source_id, $enabled );
		$registry_ok = null === $registry_source || (bool) $registry_source['enabled'] === $enabled || $registry->toggle( $source_id, $enabled );

		if ( $legacy_ok && $registry_ok ) {
			AdminPage::flush_update_transients();
			wp_send_json_success( [ 'message' => $enabled ? __( '更新源已启用', 'wpbridge' ) : __( '更新源已停用', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_error( [ 'message' => __( '状态更新未完成', 'wpbridge' ) ] );
	}

	public function ajax_test_source(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$source_id = sanitize_text_field( (string) $this->post_value( 'source_id', '' ) );
		$source    = $this->source_manager->get( $source_id );
		if ( null === $source && PresetSources::is_preset_id( $source_id ) ) {
			$tpl = PresetSources::get_by_id( $source_id );
			if ( is_array( $tpl ) && '' !== (string) ( $tpl['api_url'] ?? '' ) ) {
				$source = SourceModel::from_array( $tpl );
			}
		}

		if ( null === $source ) {
			wp_send_json_error( [ 'message' => __( '更新源不存在', 'wpbridge' ) ] );
			return;
		}

		$status   = ( new HealthChecker() )->check( $source, true );
		$is_ok    = 'healthy' === $status->status;
		$safe_err = $is_ok ? '' : $this->sanitize_health_error( (string) $status->error, (string) $source->id );
		wp_send_json_success(
			[
				'status'        => $status->status,
				'ok'            => $is_ok,
				'response_time' => (int) $status->response_time,
				'ms'            => (int) $status->response_time,
				'error'         => $safe_err,
				'message'       => $is_ok
					? sprintf( /* translators: %d: response latency in ms */ __( '连通正常（%d ms）', 'wpbridge' ), (int) $status->response_time )
					: $safe_err,
			]
		);
	}

	public function ajax_add_source(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		try {
			$api_url   = esc_url_raw( (string) $this->post_value( 'api_url', '' ) );
			$raw_token = sanitize_text_field( (string) $this->post_value( 'auth_token', '' ) );

			if ( '' === $api_url ) {
				wp_send_json_error( [ 'message' => __( '请输入更新源地址', 'wpbridge' ) ] );
				return;
			}

			foreach ( $this->source_manager->get_all() as $src ) {
				if ( isset( $src->api_url ) && untrailingslashit( $src->api_url ) === untrailingslashit( $api_url ) ) {
					wp_send_json_error(
						[
							'message' => sprintf( /* translators: %s: existing source name */ __( '该地址已存在更新源「%s」，请勿重复添加', 'wpbridge' ), $src->name ),
						]
					);
					return;
				}
			}

			$host        = (string) wp_parse_url( $api_url, PHP_URL_HOST );
			$path        = (string) ( wp_parse_url( $api_url, PHP_URL_PATH ) ?? '' );
			$posted_type = sanitize_key( (string) $this->post_value( 'type', '' ) );
			if ( 'git' === $posted_type ) {
				$posted_type = '';
			}

			if ( '' !== $posted_type && SourceType::is_valid( $posted_type ) ) {
				$type = $posted_type;
			} elseif ( false !== strpos( $path, '/wp-json/bridge/v1' ) ) {
				$type = SourceType::BRIDGE_SERVER;
			} elseif ( '' !== $host && false !== strpos( $host, 'github.com' ) ) {
				$type = SourceType::GITHUB;
			} elseif ( '' !== $host && false !== strpos( $host, 'gitlab' ) ) {
				$type = SourceType::GITLAB;
			} elseif ( '' !== $host && false !== strpos( $host, 'gitee.com' ) ) {
				$type = SourceType::GITEE;
			} elseif ( '' !== $host && ( false !== strpos( $host, 'feicode.com' ) || false !== strpos( $host, 'wenpai' ) ) ) {
				$type = SourceType::WENPAI_GIT;
			} elseif ( preg_match( '/\.zip$/i', $path ) ) {
				$type = SourceType::ZIP;
			} else {
				$type = SourceType::JSON;
			}

			$posted_priority  = $this->post_value( 'priority', '' );
			$posted_enabled   = $this->post_value( 'enabled', null );
			$source           = new SourceModel();
			$source->type     = $type;
			$source->api_url  = $api_url;
			$source->enabled  = null === $posted_enabled ? true : ! empty( $posted_enabled );
			$source->priority = '' !== (string) $posted_priority ? max( 1, min( 100, (int) $posted_priority ) ) : 50;

			$posted_slug = sanitize_title( (string) $this->post_value( 'slug', '' ) );
			if ( '' !== $posted_slug ) {
				$source->slug = $posted_slug;
			} else {
				$trimmed_path = trim( $path, '/' );
				if ( SourceType::BRIDGE_SERVER !== $type && ! preg_match( '#^api/v\d+$#i', $trimmed_path ) && preg_match( '#([^/]+)/([^/]+?)(?:\.git)?$#', $trimmed_path, $m ) ) {
					$source->slug = sanitize_title( $m[2] );
				}
			}

			$posted_name = sanitize_text_field( (string) $this->post_value( 'name', '' ) );
			if ( '' !== $posted_name ) {
				$source->name = $posted_name;
			} elseif ( SourceType::BRIDGE_SERVER === $type ) {
				$source->name = '' !== $host ? 'Bridge: ' . $host : 'Bridge Server';
			} elseif ( '' !== $source->slug ) {
				$source->name = ucwords( str_replace( [ '-', '_' ], ' ', $source->slug ) );
			} else {
				$source->name = '' !== $host ? $host : __( '自定义源', 'wpbridge' );
			}

			$posted_item_type = sanitize_key( (string) $this->post_value( 'item_type', '' ) );
			if ( in_array( $posted_item_type, [ 'plugin', 'theme' ], true ) ) {
				$source->item_type = $posted_item_type;
			} else {
				$source->item_type = false !== strpos( strtolower( $source->slug . ' ' . $source->name ), 'theme' ) ? 'theme' : 'plugin';
			}

			if ( '' !== $raw_token ) {
				$source->auth_token = Encryption::encrypt( $raw_token );
			}
			$posted_scheme = sanitize_key( (string) $this->post_value( 'auth_scheme', $this->post_value( 'auth_type', '' ) ) );
			if ( '' !== $posted_scheme && in_array( $posted_scheme, SourceModel::ALLOWED_AUTH_SCHEMES, true ) ) {
				$source->metadata['auth_scheme'] = $posted_scheme;
			}
			$posted_header = sanitize_text_field( (string) $this->post_value( 'auth_header', '' ) );
			if ( '' !== $posted_header && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/', $posted_header ) ) {
				$source->metadata['auth_header'] = $posted_header;
			}

			$errors = $source->validate();
			if ( ! empty( $errors ) ) {
				wp_send_json_error( [ 'message' => implode( '；', $errors ) ] );
				return;
			}

			if ( ! $this->source_manager->add( $source ) ) {
				wp_send_json_error( [ 'message' => __( '保存更新源失败', 'wpbridge' ) ] );
				return;
			}
			AdminPage::sync_source_model_to_registry( $source );

			wp_send_json_success(
				[
					'message' => sprintf( /* translators: %s: source name */ __( '已添加更新源：%s', 'wpbridge' ), $source->name ),
					'source'  => [ 'id' => $source->id, 'name' => $source->name, 'type' => $source->type ],
				]
			);
		} catch ( \Exception $e ) {
			Logger::error( 'ajax_add_source 异常', [ 'error' => $e->getMessage() ] );
			wp_send_json_error( [ 'message' => __( '操作未完成，请稍后重试', 'wpbridge' ) ] );
		}
	}

	public function ajax_delete_source(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$source_id = sanitize_text_field( (string) $this->post_value( 'source_id', '' ) );
		if ( '' === $source_id || PresetSources::is_preset_id( $source_id ) ) {
			wp_send_json_error( [ 'message' => __( '预置更新源不可删除', 'wpbridge' ) ] );
			return;
		}

		if ( $this->source_manager->delete( $source_id ) ) {
			$registry        = new SourceRegistry();
			$registry_source = $registry->get( $source_id );
			$registry->delete( $source_id );
			if ( ! empty( $registry_source['auth_secret_ref'] ) ) {
				$ref_key = 'wpbridge_secret_' . (string) $registry_source['auth_secret_ref'];
				if ( is_multisite() ) {
					delete_site_option( $ref_key );
				}
				delete_option( $ref_key );
			}
			AdminPage::flush_update_transients();
			wp_send_json_success( [ 'message' => __( '自定义更新源已删除', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_error( [ 'message' => __( '删除失败，更新源不存在或为预置源', 'wpbridge' ) ] );
	}

	public function ajax_clear_cache(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}
		AdminPage::flush_update_transients();
		wp_send_json_success( [ 'message' => __( '更新缓存已清除', 'wpbridge' ) ] );
	}

	public function ajax_check_updates(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}
		AdminPage::flush_update_transients();
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		if ( function_exists( 'wp_update_themes' ) ) {
			wp_update_themes();
		}
		wp_send_json_success( [ 'message' => __( '已完成全站插件与主题更新检查', 'wpbridge' ) ] );
	}

	public function ajax_run_diagnostics(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$checker = new HealthChecker();
		$rows    = [];
		foreach ( $this->source_manager->get_enabled_sorted() as $source ) {
			$res      = $checker->check( $source, true );
			$is_ok    = 'healthy' === $res->status;
			$safe_err = $is_ok ? '' : $this->sanitize_health_error( (string) $res->error, (string) $source->id );
			$rows[]   = [
				'id'            => $source->id,
				'name'          => $source->name,
				'status'        => $res->status,
				'ok'            => $is_ok,
				'response_time' => (int) $res->response_time,
				'ms'            => (int) $res->response_time,
				'error'         => $safe_err,
				'message'       => $is_ok ? __( '连通正常', 'wpbridge' ) : $safe_err,
			];
		}

		wp_send_json_success(
			[
				'message' => sprintf( /* translators: %d: checked source count */ __( '已完成 %d 个活跃更新源连通性测试', 'wpbridge' ), count( $rows ) ),
				'results' => $rows,
			]
		);
	}

	private function sanitize_health_error( string $raw, string $source_id = '' ): string {
		$trimmed = trim( $raw );
		if ( '' !== $trimmed ) {
			Logger::error(
				'Source connectivity check failed',
				[
					'source_id' => $source_id,
					'error'     => $trimmed,
				]
			);
		}
		$lower = strtolower( $trimmed );
		if ( '' === $lower ) {
			return __( '连接异常，请稍后重试', 'wpbridge' );
		}
		if ( false !== strpos( $lower, 'timed out' ) || false !== strpos( $lower, 'timeout' ) || false !== strpos( $lower, 'curl error 28' ) ) {
			return __( '连接超时，请检查站点网络或代理设置', 'wpbridge' );
		}
		if ( false !== strpos( $lower, 'ssl' ) || false !== strpos( $lower, 'certificate' ) || false !== strpos( $lower, 'tls' ) ) {
			return __( '安全证书校验失败，请检查站点根证书配置', 'wpbridge' );
		}
		if ( false !== strpos( $lower, 'could not resolve' ) || false !== strpos( $lower, 'name or service not known' ) || false !== strpos( $lower, 'dns' ) ) {
			return __( '无法解析更新源域名，请检查站点 DNS 配置', 'wpbridge' );
		}
		if ( false !== strpos( $lower, '401' ) || false !== strpos( $lower, '403' ) || false !== strpos( $lower, 'unauthor' ) || false !== strpos( $lower, 'forbid' ) ) {
			return __( '鉴权未通过，请检查访问令牌或授权信息', 'wpbridge' );
		}
		if ( false !== strpos( $lower, '404' ) ) {
			return __( '更新源地址不可用，请确认配置路径', 'wpbridge' );
		}
		if ( preg_match( '/\b50[0-9]\b/', $lower ) ) {
			return __( '远端更新服务暂时不可用，请稍后重试', 'wpbridge' );
		}
		return __( '连接异常，请检查网络或查看调试日志', 'wpbridge' );
	}

	public function ajax_clear_logs(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}
		Logger::clear();
		wp_send_json_success( [ 'message' => __( '调试日志已清空', 'wpbridge' ) ] );
	}
}
