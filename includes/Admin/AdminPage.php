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

/**
 * 管理页面类
 */
class AdminPage {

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
		add_action( 'admin_init', [ $this, 'redirect_legacy_admin_url' ], 1 );
		add_action( 'admin_page_access_denied', [ $this, 'redirect_legacy_admin_url' ], 1 );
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
	 * 生成 WPBridge 后台规范链接（自动适配设置子菜单或文派叶子三核分组）。
	 *
	 * @param array<string, mixed> $args 附加查询参数。
	 * @return string
	 */
	public static function page_url( array $args = [] ): string {
		if ( class_exists( '\\Wenpai_Admin_Menu', false ) ) {
			return \Wenpai_Admin_Menu::url( self::PAGE_SLUG, $args );
		}
		$query = array_merge( [ 'page' => self::PAGE_SLUG ], $args );
		return add_query_arg( $query, admin_url( 'options-general.php' ) );
	}

	/**
	 * 返回 WPBridge 单色线框品牌标 SVG（供 4.0 顶栏使用）。
	 *
	 * @return string
	 */
	public static function brand_mark_svg(): string {
		return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			. '<path d="M4 16a4 4 0 0 1 1-7.87A5.5 5.5 0 0 1 15.8 7a4 4 0 0 1 4.2 4 4 4 0 0 1-1.2 2.86"/>'
			. '<path d="M7 18h10"/>'
			. '<path d="M9.5 15.5 7 18l2.5 2.5"/>'
			. '<path d="M14.5 15.5 17 18l-2.5 2.5"/>'
			. '</svg>';
	}

	/**
	 * 构建 4.0 后台壳配置（Wenpai_Admin_Shell::open / close）。
	 *
	 * @param string $current_tab 当前激活 Tab ID。
	 * @return array<string, mixed>
	 */
	public static function shell_args( string $current_tab ): array {
		$display = SuiteIntegration::display();
		$ico     = static function ( string $name ): string {
			return class_exists( '\\Wenpai_Admin_Icons', false ) ? \Wenpai_Admin_Icons::svg( $name ) : '';
		};

		$tabs = [
			[
				'id'        => 'overview',
				'label'     => __( '概览', 'wpbridge' ),
				'url'       => self::page_url( [ 'tab' => 'overview' ] ),
				'icon_html' => $ico( 'overview' ),
			],
			[
				'id'        => 'vendors',
				'label'     => __( '供应商', 'wpbridge' ),
				'url'       => self::page_url( [ 'tab' => 'vendors' ] ),
				'icon_html' => $ico( 'globe' ),
			],
			[
				'id'        => 'projects',
				'label'     => __( '更新管理', 'wpbridge' ),
				'url'       => self::page_url( [ 'tab' => 'projects' ] ),
				'icon_html' => $ico( 'cloud' ),
			],
			[
				'id'        => 'api',
				'label'     => __( 'Bridge API', 'wpbridge' ),
				'url'       => self::page_url( [ 'tab' => 'api' ] ),
				'icon_html' => $ico( 'code' ),
			],
			[
				'id'        => 'settings',
				'label'     => __( '设置', 'wpbridge' ),
				'url'       => self::page_url( [ 'tab' => 'settings' ] ),
				'icon_html' => $ico( 'settings' ),
			],
		];

		return [
			'slug'               => 'wpbridge',
			'name'               => $display['brand'],
			'mark_html'          => self::brand_mark_svg(),
			'home_url'           => self::page_url( [ 'tab' => 'overview' ] ),
			'current'            => $current_tab,
			'tabs'               => $tabs,
			'row_icon_style'     => 'bare',
			'help_url'           => self::page_url( [ 'tab' => 'help' ] ),
			'help_label'         => __( '帮助', 'wpbridge' ),
			'help_icon_html'     => $ico( 'help' ),
			'feedback_url'       => $display['feedback_url'],
			'feedback_label'     => __( '反馈', 'wpbridge' ),
			'feedback_icon_html' => $ico( 'feedback' ),
			'whitelabel'         => $display['whitelabel'],
			'version'            => $display['plugin_name'] . ' ' . WPBRIDGE_VERSION,
			'doc_url'            => $display['docs_url'],
			'doc_label'          => __( '使用文档', 'wpbridge' ),
		];
	}

	/**
	 * 输出 4.0 后台壳顶部与主容器开头。
	 *
	 * @param string $current_tab 当前激活 Tab ID。
	 */
	public static function render_shell_open( string $current_tab ): void {
		if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
			\Wenpai_Admin_Shell::open( self::shell_args( $current_tab ) );
			return;
		}
		echo '<div class="wenpai-app" data-wenpai-product="wpbridge"><main class="wenpai-main wenpai-wrap">';
	}

	/**
	 * 输出 4.0 后台壳页脚与闭合标签。
	 */
	public static function render_shell_close(): void {
		if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
			\Wenpai_Admin_Shell::close( self::shell_args( 'overview' ) );
			return;
		}
		echo '</main></div>';
	}

	/**
	 * 添加菜单（通过 Wenpai_Admin_Menu::register 兼容文派叶子三核菜单归组）。
	 */
	public function add_menu(): void {
		$display     = SuiteIntegration::display();
		$naming_mode = function_exists( 'apply_filters' )
			? (string) apply_filters( 'wenpai_admin_menu_naming_mode', 'brand' ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 套件级侧栏命名模式契约。
			: 'brand';
		$menu_label  = 'functional' === $naming_mode
			? __( '更新', 'wpbridge' )
			: __( '云桥', 'wpbridge' );

		if ( class_exists( '\\Wenpai_Admin_Menu', false ) ) {
			\Wenpai_Admin_Menu::register(
				[
					'slug'       => self::PAGE_SLUG,
					'label'      => $menu_label,
					'title'      => $display['brand'],
					'capability' => 'manage_options',
					'render'     => [ $this, 'render_page' ],
				]
			);
			return;
		}

		add_options_page(
			$display['brand'],
			$menu_label,
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * 兼容旧版顶栏书签：当 WPBridge 挂在设置子菜单下时，将 admin.php?page=wpbridge 重定向到规范地址，避免 403。
	 */
	public function redirect_legacy_admin_url(): void {
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只读路由规范化重定向。
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( self::PAGE_SLUG !== $page ) {
			return;
		}
		if ( class_exists( '\\Wenpai_Admin_Menu', false ) && \Wenpai_Admin_Menu::is_top_level( self::PAGE_SLUG ) ) {
			return;
		}
		$script = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( '' === $script && isset( $_SERVER['SCRIPT_NAME'] ) ) {
			$script = basename( sanitize_text_field( wp_unslash( (string) $_SERVER['SCRIPT_NAME'] ) ) );
		}
		if ( 'admin' . '.php' !== $script ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$extra = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 仅保留只读导航参数。
		foreach ( $_GET as $key => $val ) {
			$clean_key = sanitize_key( (string) $key );
			if ( '' === $clean_key || 'page' === $clean_key || ! is_scalar( $val ) ) {
				continue;
			}
			$extra[ $clean_key ] = sanitize_text_field( wp_unslash( (string) $val ) );
		}

		wp_safe_redirect( self::page_url( $extra ) );
		exit;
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
				wp_safe_redirect( self::page_url( [ 'tab' => 'projects', 'subtab' => 'sources' ] ) );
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
		$posted_scheme    = sanitize_key( (string) $this->post_value( 'auth_scheme', $this->post_value( 'auth_type', '' ) ) );
		if ( '' !== $posted_scheme && in_array( $posted_scheme, SourceModel::ALLOWED_AUTH_SCHEMES, true ) ) {
			$source->metadata['auth_scheme'] = $posted_scheme;
		}
		$posted_header = sanitize_text_field( (string) $this->post_value( 'auth_header', '' ) );
		if ( '' !== $posted_header && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/', $posted_header ) ) {
			$source->metadata['auth_header'] = $posted_header;
		}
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
			wp_safe_redirect( self::page_url( [ 'tab' => 'projects', 'subtab' => 'sources' ] ) );
			exit;
		} else {
			$this->add_notice( 'error', __( '保存失败', 'wpbridge' ) );
		}
	}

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
				self::delete_source_secret( (string) $registry_source['auth_secret_ref'] );
			}

			$this->clear_update_transients();
			$this->add_notice( 'success', __( '更新源已删除', 'wpbridge' ) );
		} else {
			$this->add_notice( 'error', __( '删除失败，可能是预置源', 'wpbridge' ) );
		}

		wp_safe_redirect( self::page_url( [ 'tab' => 'projects', 'subtab' => 'sources' ] ) );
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

		wp_safe_redirect( self::page_url( [ 'tab' => 'settings' ] ) );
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

		wp_safe_redirect( self::page_url( [ 'tab' => 'api' ] ) );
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
					return;
				}
			}

			// 优先采用显式提交的合法源类型，未提交时自动识别类型
			$host        = wp_parse_url( $api_url, PHP_URL_HOST );
			$path        = wp_parse_url( $api_url, PHP_URL_PATH ) ?? '';
			$posted_type = sanitize_key( (string) $this->post_value( 'type', '' ) );
			if ( '' !== $posted_type && SourceType::is_valid( $posted_type ) ) {
				$type = $posted_type;
			} elseif ( strpos( $path, '/wp-json/bridge/v1' ) !== false ) {
				$type = SourceType::BRIDGE_SERVER;
			} elseif ( $host && strpos( $host, 'github.com' ) !== false ) {
				$type = SourceType::GITHUB;
			} elseif ( $host && strpos( $host, 'gitlab.com' ) !== false ) {
				$type = SourceType::GITLAB;
			} elseif ( $host && strpos( $host, 'gitee.com' ) !== false ) {
				$type = SourceType::GITEE;
			} elseif ( $host && strpos( $host, 'feicode.com' ) !== false ) {
				$type = 'wenpai_git';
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

			// 优先采用显式 slug，否则从非 API 版本路径自动提取 slug
			$posted_slug = sanitize_title( (string) $this->post_value( 'slug', '' ) );
			if ( '' !== $posted_slug ) {
				$source->slug = $posted_slug;
			} else {
				$trimmed_path = trim( $path, '/' );
				if ( SourceType::BRIDGE_SERVER !== $type && ! preg_match( '#^api/v\d+$#i', $trimmed_path ) && preg_match( '#([^/]+)/([^/]+?)(?:\.git)?$#', $trimmed_path, $m ) ) {
					$slug_candidate = sanitize_title( $m[2] );
					if ( ! empty( $slug_candidate ) ) {
						$source->slug = $slug_candidate;
					}
				}
			}

			// 优先采用显式名称，否则自动生成名称
			$posted_name = sanitize_text_field( (string) $this->post_value( 'name', '' ) );
			if ( '' !== $posted_name ) {
				$source->name = $posted_name;
			} elseif ( $type === SourceType::BRIDGE_SERVER ) {
				$source->name = $host ? sprintf( /* translators: %s: Bridge server host */ __( 'Bridge: %s', 'wpbridge' ), $host ) : __( 'Bridge Server', 'wpbridge' );
			} elseif ( ! empty( $source->slug ) ) {
				$source->name = ucwords( str_replace( [ '-', '_' ], ' ', $source->slug ) );
			} else {
				$source->name = $host ?: __( '自定义源', 'wpbridge' );
			}

			// 优先采用显式 item_type，否则推断
			$posted_item_type = sanitize_key( (string) $this->post_value( 'item_type', '' ) );
			if ( in_array( $posted_item_type, [ 'plugin', 'theme' ], true ) ) {
				$source->item_type = $posted_item_type;
			} else {
				$slug_lower        = strtolower( $source->slug . ' ' . $source->name );
				$source->item_type = ( strpos( $slug_lower, 'theme' ) !== false ) ? 'theme' : 'plugin';
			}

			// 加密 token 与可选鉴权方案
			if ( ! empty( $raw_token ) ) {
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

			// 验证
			$errors = $source->validate();
			if ( ! empty( $errors ) ) {
				wp_send_json_error( [ 'message' => implode( ', ', $errors ) ] );
				return;
			}

			// 保存并同步至 SourceRegistry，消除双选项分裂
			$result = $this->source_manager->add( $source );
			if ( ! $result ) {
				wp_send_json_error( [ 'message' => __( '保存失败', 'wpbridge' ) ] );
				return;
			}
			$this->sync_source_to_registry( $source );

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
	 * 同步更新源到 SourceRegistry（方案 B，无损保留 BRIDGE_SERVER/slug/metadata/auth_type）
	 *
	 * @param SourceModel $source 源模型
	 */
	private function sync_source_to_registry( SourceModel $source ): void {
		$registry = new SourceRegistry();
		$existing = $registry->get_stored( $source->id );
		$data     = SourceRegistry::model_to_registry_data( $source, $existing );

		$auth_secret_ref = (string) ( $existing['auth_secret_ref'] ?? '' );
		$token           = $this->decrypt_auth_token( $source->auth_token );

		if ( '' !== $token ) {
			if ( '' === $auth_secret_ref ) {
				$auth_secret_ref = 'secret_' . wp_generate_uuid4();
			}
			self::save_source_secret( $auth_secret_ref, Encryption::encrypt( $token ) );
			$data['auth_secret_ref'] = $auth_secret_ref;
			if ( '' === $data['auth_type'] || SourceRegistry::AUTH_NONE === $data['auth_type'] ) {
				$data['auth_type'] = SourceRegistry::AUTH_TOKEN;
			}
		} elseif ( '' === $source->auth_token ) {
			if ( '' !== $auth_secret_ref ) {
				self::delete_source_secret( $auth_secret_ref );
			}
			$data['auth_secret_ref'] = '';
			$data['auth_type']       = SourceRegistry::AUTH_NONE;
		}

		if ( $existing ) {
			$registry->update( $source->id, $data );
		} else {
			$data['source_key'] = $source->id;
			$registry->add( $data );
		}
	}

	/**
	 * 保存自定义更新源认证密钥（按单站点/多站点写入对应选项表）
	 *
	 * @param string $secret_ref 密钥引用名
	 * @param string $value      已加密密钥值
	 */
	private static function save_source_secret( string $secret_ref, string $value ): void {
		$key = 'wpbridge_secret_' . $secret_ref;
		if ( is_multisite() ) {
			update_site_option( $key, $value );
		} else {
			update_option( $key, $value, false );
		}
	}

	/**
	 * 删除自定义更新源认证密钥（多站点同时清理历史单站点残留）
	 *
	 * @param string $secret_ref 密钥引用名
	 */
	private static function delete_source_secret( string $secret_ref ): void {
		$key = 'wpbridge_secret_' . $secret_ref;
		if ( is_multisite() ) {
			delete_site_option( $key );
			delete_option( $key );
		} else {
			delete_option( $key );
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
		$allowed_types = [ 'json', 'github', 'gitlab', 'gitee', 'wenpai_git', 'zip', 'arkpress', 'aspirecloud', 'fair', 'puc', 'bridge_server' ];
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
				$allowed_types = [ 'json', 'github', 'gitlab', 'gitee', 'wenpai_git', 'zip', 'arkpress', 'aspirecloud', 'fair', 'puc', 'bridge_server' ];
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
