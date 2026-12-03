<?php
/**
 * 管理页面
 *
 * @package WPBridge
 */

namespace WPBridge\Admin;

use WPBridge\Core\Settings;
use WPBridge\Core\Logger;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\Commercial\UpdateAuthorizationClient;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;
use WPBridge\Cache\HealthChecker;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/AdminPageSourceAjaxTrait.php';
require_once __DIR__ . '/AdminPageItemAjaxTrait.php';

/**
 * 管理页面类
 */
class AdminPage {
	use AdminPageSourceAjaxTrait;
	use AdminPageItemAjaxTrait;

	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 源管理器
	 *
	 * @var SourceManager
	 */
	private SourceManager $source_manager;

	/**
	 * 页面 slug
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'wpbridge';

	/**
	 * 构造函数
	 *
	 * @param Settings $settings 设置实例
	 */
	public function __construct( Settings $settings ) {
		$this->settings       = $settings;
		$this->source_manager = new SourceManager( $settings );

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
	 */
	private function init_hooks(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
		add_action( 'wp_ajax_wpbridge_toggle_source', [ $this, 'ajax_toggle_source' ] );
		add_action( 'wp_ajax_wpbridge_test_source', [ $this, 'ajax_test_source' ] );
		add_action( 'wp_ajax_wpbridge_clear_cache', [ $this, 'ajax_clear_cache' ] );
		add_action( 'wp_ajax_wpbridge_clear_logs', [ $this, 'ajax_clear_logs' ] );
		add_action( 'wp_ajax_wpbridge_generate_api_key', [ $this, 'ajax_generate_api_key' ] );
		add_action( 'wp_ajax_wpbridge_revoke_api_key', [ $this, 'ajax_revoke_api_key' ] );
		// 方案 B: 项目配置 AJAX
		add_action( 'wp_ajax_wpbridge_set_item_source', [ $this, 'ajax_set_item_source' ] );
		add_action( 'wp_ajax_wpbridge_batch_set_source', [ $this, 'ajax_batch_set_source' ] );
		add_action( 'wp_ajax_wpbridge_save_defaults', [ $this, 'ajax_save_defaults' ] );
		add_action( 'wp_ajax_wpbridge_quick_setup_source', [ $this, 'ajax_quick_setup_source' ] );
		add_action( 'wp_ajax_wpbridge_save_item_config', [ $this, 'ajax_save_item_config' ] );
		add_action( 'wp_ajax_wpbridge_add_source', [ $this, 'ajax_add_source' ] );
	}

	/**
	 * 添加菜单
	 */
	public function add_menu(): void {
		add_menu_page(
			__( '云桥', 'wpbridge' ),
			__( '云桥', 'wpbridge' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ],
			'dashicons-networking',
			80
		);
	}

	/**
	 * 渲染主页面
	 */
	public function render_page(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 仅用于页面路由
		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : 'list';

		// 白名单验证
		$allowed_actions = [ 'list', 'add', 'edit' ];
		if ( ! in_array( $action, $allowed_actions, true ) ) {
			$action = 'list';
		}

		switch ( $action ) {
			case 'add':
				// 添加功能已改为内联表单，重定向到更新源 subtab
				wp_safe_redirect( admin_url( 'admin.php?page=wpbridge#projects' ) );
				exit;
			case 'edit':
				$this->render_editor_page();
				break;
			default:
				$this->render_main_page();
				break;
		}
	}

	/**
	 * 渲染主页面（新版 Tab 布局）
	 */
	private function render_main_page(): void {
		include WPBRIDGE_PATH . 'templates/admin/main.php';
	}

	/**
	 * 渲染列表页面（旧版，保留兼容）
	 */
	private function render_list_page(): void {
		$sources = $this->source_manager->get_all();
		$stats   = $this->source_manager->get_stats();

		include WPBRIDGE_PATH . 'templates/admin/source-list.php';
	}

	/**
	 * 渲染编辑页面
	 */
	private function render_editor_page(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 仅用于获取源 ID
		$source_id = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';
		$source    = null;

		if ( ! empty( $source_id ) ) {
			$source = $this->source_manager->get( $source_id );
		}

		$types = SourceType::get_labels();

		include WPBRIDGE_PATH . 'templates/admin/source-editor.php';
	}

	/**
	 * 渲染设置页面
	 */
	public function render_settings_page(): void {
		$settings = $this->settings->get_all();
		$logs     = Logger::get_logs();

		include WPBRIDGE_PATH . 'templates/admin/settings.php';
	}

	/**
	 * 处理表单提交
	 */
	public function handle_actions(): void {
		if ( null === $this->post_value( 'wpbridge_action' ) ) {
			return;
		}

		$nonce = sanitize_text_field( (string) $this->post_value( 'wpbridge_nonce', '' ) );
		if ( ! wp_verify_nonce( $nonce, 'wpbridge_action' ) ) {
			wp_die( esc_html__( '安全检查失败', 'wpbridge' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '权限不足', 'wpbridge' ) );
		}

		$action = sanitize_key( (string) $this->post_value( 'wpbridge_action', '' ) );

		switch ( $action ) {
			case 'save_source':
				$this->handle_save_source();
				break;
			case 'delete_source':
				$this->handle_delete_source();
				break;
			case 'save_settings':
				$this->handle_save_settings();
				break;
			case 'save_api_settings':
				$this->handle_save_api_settings();
				break;
		}
	}

	/**
	 * 处理保存源
	 */
	private function handle_save_source(): void {
		$source_id = sanitize_text_field( $this->post_value( 'source_id', '' ) );
		$existing  = $this->source_manager->get( $source_id );

		$source          = new SourceModel();
		$source->id      = $source_id;
		$source->name    = sanitize_text_field( $this->post_value( 'name', '' ) );
		$source->type    = sanitize_text_field( $this->post_value( 'type', SourceType::JSON ) );
		$source->api_url = esc_url_raw( $this->post_value( 'api_url', '' ) );

		// "Git 仓库" 选项：根据 URL 自动识别具体平台
		if ( $source->type === 'git' ) {
			$host = wp_parse_url( $source->api_url, PHP_URL_HOST );
			if ( $host && strpos( $host, 'github.com' ) !== false ) {
				$source->type = SourceType::GITHUB;
			} elseif ( $host && strpos( $host, 'gitlab.com' ) !== false ) {
				$source->type = SourceType::GITLAB;
			} elseif ( $host && strpos( $host, 'gitee.com' ) !== false ) {
				$source->type = SourceType::GITEE;
			} else {
				$source->type = SourceType::GITHUB; // 默认按 GitHub API 处理
			}
		}

		// Bridge Server 类型自动补全 URL
		if ( $source->type === SourceType::BRIDGE_SERVER ) {
			$host = strtolower( (string) wp_parse_url( $source->api_url, PHP_URL_HOST ) );
			$path = wp_parse_url( $source->api_url, PHP_URL_PATH ) ?? '';
			if ( 'updates.wenpai.net' !== $host && strpos( $path, '/wp-json/bridge/v1' ) === false ) {
				$source->api_url = trailingslashit( $source->api_url ) . 'wp-json/bridge/v1/';
			}
		}
		$source->metadata = $existing ? (array) $existing->metadata : [];
		if ( SourceType::BRIDGE_SERVER !== $source->type ) {
			foreach ( [ 'license_server_url', 'update_device_id', 'update_private_key', 'update_site_url', 'update_product_slug', 'update_bridge_url' ] as $metadata_key ) {
				unset( $source->metadata[ $metadata_key ] );
			}
		}
		$source->slug      = sanitize_text_field( $this->post_value( 'slug', '' ) );
		$source->item_type = sanitize_text_field( $this->post_value( 'item_type', 'plugin' ) );

		// 匹配模式
		$match_mode = sanitize_text_field( $this->post_value( 'match_mode', 'auto' ) );
		if ( $match_mode === 'auto' ) {
			// 清零，完全由 URL 推断
			$source->slug      = '';
			$source->item_type = 'plugin';

			$path = trim( wp_parse_url( $source->api_url, PHP_URL_PATH ) ?? '', '/' );
			// Git 仓库格式: user/repo → slug = repo
			if ( preg_match( '#([^/]+)/([^/]+?)(?:\.git)?$#', $path, $m ) ) {
				$slug_candidate = sanitize_title( $m[2] );
				if ( ! empty( $slug_candidate ) ) {
					$source->slug = $slug_candidate;
				}
			}
			// 从 slug 推断是否为主题（含 theme 关键词）
			$slug_lower        = strtolower( $source->slug . ' ' . ( $this->post_value( 'name', '' ) ) );
			$source->item_type = ( strpos( $slug_lower, 'theme' ) !== false ) ? 'theme' : 'plugin';
		}

		// 名称为空时从 URL 自动生成
		if ( empty( $source->name ) ) {
			if ( ! empty( $source->slug ) ) {
				$source->name = ucwords( str_replace( [ '-', '_' ], ' ', $source->slug ) );
			} else {
				$parsed_host  = wp_parse_url( $source->api_url, PHP_URL_HOST );
				$source->name = $parsed_host ?: __( '自定义源', 'wpbridge' );
			}
		}

		// 加密存储 auth_token
		$raw_token = sanitize_text_field( $this->post_value( 'auth_token', '' ) );
		// 如果是占位符或空值，保留原有 token
		if ( $raw_token === '********' || empty( $raw_token ) ) {
			$source->auth_token = $existing ? $existing->auth_token : '';
		} else {
			$source->auth_token = Encryption::encrypt( $raw_token );
		}

		$source->enabled = ! empty( $this->post_value( 'enabled' ) );

		// 处理语义化优先级选项
		$priority_level   = sanitize_text_field( $this->post_value( 'priority_level', 'secondary' ) );
		$priority_map     = [
			'primary'   => 10,  // 首选源
			'secondary' => 50,  // 备选源
			'fallback'  => 90,  // 最后选择
		];
		$source->priority = $priority_map[ $priority_level ] ?? 50;

		$pairing_code = sanitize_text_field( $this->post_value( 'update_pairing_code', '' ) );
		if ( SourceType::BRIDGE_SERVER === $source->type && '' !== $pairing_code ) {
			$license_url = esc_url_raw( $this->post_value( 'license_server_url', 'https://license.wenpai.net' ) );
			$paired      = UpdateAuthorizationClient::pair( $license_url, $pairing_code, home_url( '/' ) );
			if ( is_wp_error( $paired ) ) {
				$this->add_notice( 'error', $paired->get_error_message() );
				return;
			}
			$source->metadata = array_merge( $source->metadata, $paired );
			$source->metadata['update_bridge_url'] = rtrim( $source->api_url, '/' );
		}

		// 验证
		$errors = $source->validate();

		if ( ! empty( $errors ) ) {
			$this->add_notice( 'error', implode( '<br>', $errors ) );
			return;
		}

		// 保存
		if ( empty( $source_id ) ) {
			$result  = $this->source_manager->add( $source );
			$message = __( '更新源已添加', 'wpbridge' );
		} else {
			$result  = $this->source_manager->update( $source );
			$message = __( '更新源已更新', 'wpbridge' );
		}

		if ( $result ) {
			$this->sync_source_to_registry( $source );
			$this->add_notice( 'success', $message );
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
			exit;
		} else {
			$this->add_notice( 'error', __( '保存失败', 'wpbridge' ) );
		}
	}

	/**
	 * 添加通知
	 *
	 * @param string $type    类型
	 * @param string $message 消息
	 */
	private function add_notice( string $type, string $message ): void {
		add_settings_error( 'wpbridge', 'wpbridge_notice', $message, $type );
	}

	/**
	 * 同步更新源到 SourceRegistry（方案 B）
	 *
	 * @param SourceModel $source 源模型
	 */
	private function sync_source_to_registry( SourceModel $source ): void {
		$registry = new SourceRegistry();
		$existing = $registry->get( $source->id );

		$type_map = [
			SourceType::JSON        => SourceRegistry::TYPE_JSON,
			SourceType::GITHUB      => SourceRegistry::TYPE_GIT,
			SourceType::GITLAB      => SourceRegistry::TYPE_GIT,
			SourceType::GITEE       => SourceRegistry::TYPE_GIT,
			SourceType::WENPAI_GIT  => SourceRegistry::TYPE_GIT,
			SourceType::ZIP         => SourceRegistry::TYPE_CUSTOM,
			SourceType::ARKPRESS    => SourceRegistry::TYPE_ARKPRESS,
			SourceType::ASPIRECLOUD => SourceRegistry::TYPE_CUSTOM,
			SourceType::FAIR        => SourceRegistry::TYPE_FAIR,
			SourceType::PUC         => SourceRegistry::TYPE_CUSTOM,
		];

		$base_url = '';
		$parsed   = wp_parse_url( $source->api_url );
		if ( ! empty( $parsed['scheme'] ) && ! empty( $parsed['host'] ) ) {
			$base_url = $parsed['scheme'] . '://' . $parsed['host'];
			if ( ! empty( $parsed['port'] ) ) {
				$base_url .= ':' . $parsed['port'];
			}
		}

		$auth_type       = $existing['auth_type'] ?? SourceRegistry::AUTH_NONE;
		$auth_secret_ref = $existing['auth_secret_ref'] ?? '';

		$token = $this->decrypt_auth_token( $source->auth_token );
		if ( '' !== $token ) {
			if ( empty( $auth_secret_ref ) ) {
				$auth_secret_ref = 'secret_' . wp_generate_uuid4();
			}
			update_option( 'wpbridge_secret_' . $auth_secret_ref, Encryption::encrypt( $token ), false );
			$auth_type = SourceRegistry::AUTH_TOKEN;
		}

		$data = [
			'name'             => $source->name,
			'type'             => $type_map[ $source->type ] ?? SourceRegistry::TYPE_CUSTOM,
			'base_url'         => $base_url,
			'api_url'          => $source->api_url,
			'enabled'          => $source->enabled,
			'default_priority' => $source->priority,
			'auth_type'        => $auth_type,
			'auth_secret_ref'  => $auth_secret_ref,
			'headers'          => [],
			'is_preset'        => false,
		];

		if ( $existing ) {
			$registry->update( $source->id, $data );
		} else {
			$data['source_key'] = $source->id;
			$registry->add( $data );
		}
	}

	/**
	 * 解密认证令牌
	 *
	 * @param string $token 加密令牌
	 * @return string
	 */
	private function decrypt_auth_token( string $token ): string {
		if ( empty( $token ) ) {
			return '';
		}

		$decrypted = Encryption::decrypt( $token );
		if ( ! empty( $decrypted ) ) {
			return $decrypted;
		}

		if ( ! Encryption::is_encrypted( $token ) ) {
			return $token;
		}

		return '';
	}
}
