<?php
/**
 * 文派云桥管理页面控制器（wenpai-admin-ui v0.15.0 统一 4 主标签 + 帮助）
 *
 * @package WPBridge
 */

namespace WPBridge\Admin;

use WPBridge\Commercial\UpdateAuthorizationClient;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminPage {

	const PAGE_SLUG = 'wpbridge';

	private Settings $settings;
	private SourceManager $source_manager;

	public function __construct( Settings $settings ) {
		$this->settings       = $settings;
		$this->source_manager = new SourceManager( $settings );

		add_action( 'admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_init', [ $this, 'redirect_legacy_admin_url' ], 1 );
		add_action( 'admin_page_access_denied', [ $this, 'redirect_legacy_admin_url' ], 1 );
		add_action( 'admin_init', [ $this, 'redirect_legacy_tabs' ], 2 );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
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

	/**
	 * @param array<string, mixed> $args 附加查询参数.
	 */
	public static function page_url( array $args = [] ): string {
		if ( class_exists( '\\Wenpai_Admin_Menu', false ) ) {
			return \Wenpai_Admin_Menu::url( self::PAGE_SLUG, $args );
		}
		$query = array_merge( [ 'page' => self::PAGE_SLUG ], $args );
		return add_query_arg( $query, admin_url( 'options-general.php' ) );
	}

	/**
	 * 返回随包分发的文派云桥圆角品牌标 SVG（经套件 SVG 白名单清洗并带按请求缓存）。
	 */
	public static function brand_mark_svg(): string {
		if ( ! class_exists( __NAMESPACE__ . '\\BrandMark', false ) && is_readable( __DIR__ . '/BrandMark.php' ) ) {
			require_once __DIR__ . '/BrandMark.php';
		}
		return BrandMark::svg();
	}

	/**
	 * 按白标设置解析顶栏品牌标 HTML（支持 hide_logo / logo_url / icon_style=font）。
	 *
	 * @param array<string, mixed> $display SuiteIntegration::display() 返回数组。
	 */
	public static function resolve_mark_html( array $display ): string {
		$wl = ! empty( $display['whitelabel'] );
		if ( $wl && ! empty( $display['hide_logo'] ) ) {
			return '';
		}
		$logo_url = isset( $display['logo_url'] ) && is_string( $display['logo_url'] ) ? trim( $display['logo_url'] ) : '';
		if ( $wl && '' !== $logo_url ) {
			$brand = isset( $display['brand'] ) && is_string( $display['brand'] ) ? $display['brand'] : '';
			return '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $brand ) . '" width="22" height="22">';
		}
		if ( 'font' === (string) ( $display['icon_style'] ?? 'brand' ) ) {
			return class_exists( '\\Wenpai_Admin_Icons', false ) ? \Wenpai_Admin_Icons::svg( 'cloud' ) : '';
		}
		return self::brand_mark_svg();
	}

	/**
	 * 构建 wenpai-admin-ui v0.15.0 后台壳配置（4 主标签 + 帮助/反馈 + D-53 极简页脚）
	 *
	 * @return array<string, mixed>
	 */
	public static function shell_args( string $current_tab ): array {
		$display = SuiteIntegration::display();
		$ico     = static fn( string $name ): string => class_exists( '\\Wenpai_Admin_Icons', false ) ? \Wenpai_Admin_Icons::svg( $name ) : '';
		$wl      = ! empty( $display['whitelabel'] );

		$tabs = [
			[ 'id' => 'overview', 'label' => __( '概览', 'wpbridge' ), 'url' => self::page_url( [ 'tab' => 'overview' ] ), 'icon_html' => $ico( 'overview' ) ],
			[ 'id' => 'sources', 'label' => __( '更新源', 'wpbridge' ), 'url' => self::page_url( [ 'tab' => 'sources' ] ), 'icon_html' => $ico( 'cloud' ) ],
			[ 'id' => 'projects', 'label' => __( '插件与主题', 'wpbridge' ), 'url' => self::page_url( [ 'tab' => 'projects' ] ), 'icon_html' => $ico( 'plug' ) ],
			[ 'id' => 'settings', 'label' => __( '设置', 'wpbridge' ), 'url' => self::page_url( [ 'tab' => 'settings' ] ), 'icon_html' => $ico( 'settings' ) ],
		];

		$help_url       = '' !== $display['help_url'] ? $display['help_url'] : self::page_url( [ 'tab' => 'help' ] );
		$footer_version = ( $wl ? $display['brand'] : $display['plugin_name'] ) . ' ' . WPBRIDGE_VERSION;

		return [
			'slug'               => 'wpbridge',
			'name'               => $display['brand'],
			'mark_html'          => self::resolve_mark_html( $display ),
			'home_url'           => self::page_url( [ 'tab' => 'overview' ] ),
			'current'            => $current_tab,
			'tabs'               => $tabs,
			'row_icon_style'     => 'bare',
			'help_url'           => $help_url,
			'help_label'         => __( '帮助', 'wpbridge' ),
			'help_icon_html'     => $ico( 'help' ),
			'feedback_url'       => $display['feedback_url'],
			'feedback_label'     => __( '反馈', 'wpbridge' ),
			'feedback_icon_html' => $ico( 'feedback' ),
			'whitelabel'         => $wl,
			'version'            => $footer_version,
			'doc_url'            => $display['docs_url'],
			'doc_label'          => __( '使用文档', 'wpbridge' ),
		];
	}

	public static function render_shell_open( string $current_tab ): void {
		if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
			\Wenpai_Admin_Shell::open( self::shell_args( $current_tab ) );
			return;
		}
		echo '<div class="wenpai-app" data-wenpai-product="wpbridge"><main class="wenpai-main wenpai-wrap">';
	}

	public static function render_shell_close(): void {
		if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
			\Wenpai_Admin_Shell::close( self::shell_args( 'overview' ) );
			return;
		}
		echo '</main></div>';
	}

	public function add_menu(): void {
		if ( class_exists( '\WPBridge\Core\MultisiteStore' ) && \WPBridge\Core\MultisiteStore::should_hide_menu_for_current_site() ) {
			return;
		}
		$display     = SuiteIntegration::display();
		$naming_mode = function_exists( 'apply_filters' )
			? (string) apply_filters( 'wenpai_admin_menu_naming_mode', 'brand' ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			: 'brand';
		if ( '' !== $display['menu_label'] ) {
			$menu_label = $display['menu_label'];
		} elseif ( ! empty( $display['whitelabel'] ) || 'functional' === $naming_mode ) {
			$menu_label = __( '更新', 'wpbridge' );
		} else {
			$menu_label = __( '云桥', 'wpbridge' );
		}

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

		add_options_page( $display['brand'], $menu_label, 'manage_options', self::PAGE_SLUG, [ $this, 'render_page' ] );
	}

	public function redirect_legacy_admin_url(): void {
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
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
		if ( 'admin' . '.php' !== $script || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$extra = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		foreach ( $_GET as $key => $val ) {
			$clean_key = sanitize_key( (string) $key );
			if ( '' !== $clean_key && 'page' !== $clean_key && is_scalar( $val ) ) {
				$extra[ $clean_key ] = sanitize_text_field( wp_unslash( (string) $val ) );
			}
		}

		wp_safe_redirect( self::page_url( $extra ) );
		exit;
	}

	public function redirect_legacy_tabs(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( self::PAGE_SLUG !== $page || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subtab = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( (string) $_GET['subtab'] ) ) : '';

		if ( 'vendors' === $tab || ( 'projects' === $tab && 'sources' === $subtab ) ) {
			wp_safe_redirect( self::page_url( [ 'tab' => 'sources' ] ) );
			exit;
		}
	}

	public function render_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : 'list';
		if ( 'add' === $action ) {
			wp_safe_redirect( self::page_url( [ 'tab' => 'sources' ] ) );
			exit;
		}
		if ( 'edit' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$source_id = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['source'] ) ) : '';
			$source    = '' !== $source_id ? $this->source_manager->get( $source_id ) : null;
			$types     = SourceType::get_labels();
			include WPBRIDGE_PATH . 'templates/admin/source-editor.php';
			return;
		}
		include WPBRIDGE_PATH . 'templates/admin/main.php';
	}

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
		if ( 'save_source' === $action ) {
			$this->handle_save_source();
		} elseif ( 'delete_source' === $action ) {
			$this->handle_delete_source();
		} elseif ( 'save_settings' === $action ) {
			$this->handle_save_settings();
		}
	}

	private function handle_save_source(): void {
		$source_id = sanitize_text_field( (string) $this->post_value( 'source_id', '' ) );
		$existing  = '' !== $source_id ? $this->source_manager->get( $source_id ) : null;

		$source          = new SourceModel();
		$source->id      = $source_id;
		$source->name    = sanitize_text_field( (string) $this->post_value( 'name', '' ) );
		$source->type    = sanitize_text_field( (string) $this->post_value( 'type', SourceType::JSON ) );
		$source->api_url = esc_url_raw( (string) $this->post_value( 'api_url', '' ) );
		$source->branch  = sanitize_text_field( (string) $this->post_value( 'branch', '' ) );

		if ( 'git' === $source->type ) {
			$host = (string) wp_parse_url( $source->api_url, PHP_URL_HOST );
			if ( false !== strpos( $host, 'github.com' ) ) {
				$source->type = SourceType::GITHUB;
			} elseif ( false !== strpos( $host, 'gitlab' ) ) {
				$source->type = SourceType::GITLAB;
			} elseif ( false !== strpos( $host, 'gitee.com' ) ) {
				$source->type = SourceType::GITEE;
			} elseif ( false !== strpos( $host, 'feicode.com' ) || false !== strpos( $host, 'wenpai' ) ) {
				$source->type = SourceType::WENPAI_GIT;
			} else {
				$source->type = SourceType::GITHUB;
			}
		}

		if ( SourceType::BRIDGE_SERVER === $source->type ) {
			$host = strtolower( (string) wp_parse_url( $source->api_url, PHP_URL_HOST ) );
			$path = (string) ( wp_parse_url( $source->api_url, PHP_URL_PATH ) ?? '' );
			if ( 'updates.wenpai.net' !== $host && false === strpos( $path, '/wp-json/bridge/v1' ) ) {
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

		$source->slug      = sanitize_title( (string) $this->post_value( 'slug', '' ) );
		$source->item_type = in_array( $this->post_value( 'item_type', 'plugin' ), [ 'plugin', 'theme' ], true )
			? (string) $this->post_value( 'item_type', 'plugin' )
			: 'plugin';

		if ( '' === $source->name ) {
			$parsed_host  = (string) wp_parse_url( $source->api_url, PHP_URL_HOST );
			$source->name = '' !== $source->slug
				? ucwords( str_replace( [ '-', '_' ], ' ', $source->slug ) )
				: ( $parsed_host ?: __( '自定义源', 'wpbridge' ) );
		}

		$raw_token = sanitize_text_field( (string) $this->post_value( 'auth_token', '' ) );
		if ( '' === $raw_token ) {
			$source->auth_token = $existing ? $existing->auth_token : '';
		} else {
			$source->auth_token = Encryption::encrypt( $raw_token );
		}

		$source->enabled  = ! empty( $this->post_value( 'enabled' ) );
		$priority_level   = sanitize_key( (string) $this->post_value( 'priority_level', 'secondary' ) );
		$priority_map     = [ 'primary' => 10, 'secondary' => 50, 'fallback' => 90 ];
		$source->priority = $priority_map[ $priority_level ] ?? max( 1, min( 100, (int) $this->post_value( 'priority', 50 ) ) );

		$pairing_code = sanitize_text_field( (string) $this->post_value( 'update_pairing_code', '' ) );
		if ( SourceType::BRIDGE_SERVER === $source->type && '' !== $pairing_code ) {
			$license_url = esc_url_raw( (string) $this->post_value( 'license_server_url', 'https://license.wenpai.net' ) );
			$paired      = UpdateAuthorizationClient::pair( $license_url, $pairing_code, home_url( '/' ) );
			if ( is_wp_error( $paired ) ) {
				\WPBridge\Core\Logger::error( 'Update bridge pairing failed', [ 'error' => $paired->get_error_message() ] );
				add_settings_error( 'wpbridge', 'wpbridge_notice', __( '授权配对未完成，请检查配对码与站点网络后重试', 'wpbridge' ), 'error' );
				return;
			}
			$source->metadata                      = array_merge( $source->metadata, $paired );
			$source->metadata['update_bridge_url'] = rtrim( $source->api_url, '/' );
		}

		$errors = $source->validate();
		if ( ! empty( $errors ) ) {
			add_settings_error( 'wpbridge', 'wpbridge_notice', implode( '；', $errors ), 'error' );
			return;
		}

		$result = '' === $source_id ? $this->source_manager->add( $source ) : $this->source_manager->update( $source );
		if ( $result ) {
			self::sync_source_model_to_registry( $source );
			self::flush_update_transients();
			wp_safe_redirect( self::page_url( [ 'tab' => 'sources', 'saved' => '1' ] ) );
			exit;
		}

		add_settings_error( 'wpbridge', 'wpbridge_notice', __( '保存失败，请检查更新源参数', 'wpbridge' ), 'error' );
	}

	private function handle_delete_source(): void {
		$source_id = sanitize_text_field( (string) $this->post_value( 'source_id', '' ) );
		if ( '' !== $source_id && $this->source_manager->delete( $source_id ) ) {
			$registry        = new SourceRegistry();
			$registry_source = $registry->get( $source_id );
			$registry->delete( $source_id );
			if ( ! empty( $registry_source['auth_secret_ref'] ) ) {
				self::delete_source_secret( (string) $registry_source['auth_secret_ref'] );
			}
			self::flush_update_transients();
		}
		wp_safe_redirect( self::page_url( [ 'tab' => 'sources' ] ) );
		exit;
	}

	private function handle_save_settings(): void {
		$request_timeout = max( 5, min( 60, (int) $this->post_value( 'request_timeout', 10 ) ) );
		$valid_ttls      = [ 3600, 21600, 43200, 86400 ];
		$cache_ttl       = (int) $this->post_value( 'cache_ttl', 43200 );
		if ( ! in_array( $cache_ttl, $valid_ttls, true ) ) {
			$cache_ttl = 43200;
		}

		$updates = [
			'signature_verification' => ! empty( $this->post_value( 'signature_verification' ) ),
			'backup_enabled'         => ! empty( $this->post_value( 'backup_enabled' ) ),
			'cache_ttl'              => $cache_ttl,
			'request_timeout'        => $request_timeout,
			'debug_mode'             => in_array( (string) $this->post_value( 'debug_mode', '' ), [ '1', 'on' ], true ),
		];
		if ( class_exists( '\\WPBridge\\Core\\MultisiteStore' ) ) {
			foreach ( array_keys( $updates ) as $setting_key ) {
				if ( \WPBridge\Core\MultisiteStore::is_key_locked( $setting_key ) ) {
					unset( $updates[ $setting_key ] );
				}
			}
		}
		if ( ! empty( $updates ) ) {
			$this->settings->update( $updates );
		}

		wp_safe_redirect( self::page_url( [ 'tab' => 'settings', 'saved' => '1' ] ) );
		exit;
	}

	public static function sync_source_model_to_registry( SourceModel $source ): void {
		$registry        = new SourceRegistry();
		$existing        = $registry->get_stored( $source->id );
		$data            = SourceRegistry::model_to_registry_data( $source, $existing );
		$auth_secret_ref = (string) ( $existing['auth_secret_ref'] ?? '' );
		$token           = self::decrypt_token_value( $source->auth_token );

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

	private static function save_source_secret( string $secret_ref, string $value ): void {
		$key = 'wpbridge_secret_' . $secret_ref;
		if ( is_multisite() ) {
			update_site_option( $key, $value );
		} else {
			update_option( $key, $value, false );
		}
	}

	private static function delete_source_secret( string $secret_ref ): void {
		$key = 'wpbridge_secret_' . $secret_ref;
		if ( is_multisite() ) {
			delete_site_option( $key );
		}
		delete_option( $key );
	}

	private static function decrypt_token_value( string $token ): string {
		if ( '' === $token ) {
			return '';
		}
		$decrypted = Encryption::decrypt( $token );
		return '' !== $decrypted ? $decrypted : ( Encryption::is_encrypted( $token ) ? '' : $token );
	}

	public static function flush_update_transients(): void {
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		\WPBridge\Core\Plugin::clear_all_cache();
	}

	public function ajax_add_source(): void {
		( new SourceAjaxController( $this->settings, false ) )->ajax_add_source();
	}
}
