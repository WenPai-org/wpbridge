<?php
/**
 * 插件主类
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\ProjectAjaxController;
use WPBridge\Admin\SourceAjaxController;
use WPBridge\Admin\SuiteIntegration;
use WPBridge\Admin\VendorAdmin;
use WPBridge\Admin\VendorPackageInstaller;
use WPBridge\API\Abilities;
use WPBridge\API\RestController;
use WPBridge\Commercial\AutoMatcher;
use WPBridge\Commercial\CommercialManager;
use WPBridge\UpdateSource\PluginUpdater;
use WPBridge\UpdateSource\ThemeUpdater;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 插件主类（单例模式）
 */
class Plugin {

	private static ?Plugin $instance = null;
	private Settings $settings;
	private ?SourceRegistry $source_registry = null;
	private ?ItemSourceManager $item_manager = null;
	private ?DefaultsManager $defaults_manager = null;
	private ?PluginUpdater $plugin_updater = null;
	private ?ThemeUpdater $theme_updater = null;
	private ?CommercialManager $commercial_manager = null;
	private ?RestController $rest_controller = null;
	private ?AutoMatcher $auto_matcher = null;

	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings         = new Settings();
		$this->source_registry  = new SourceRegistry();
		$this->defaults_manager = new DefaultsManager();
		$this->item_manager     = new ItemSourceManager( $this->source_registry );

		$this->maybe_migrate_legacy();
		$this->init_hooks();
	}

	/**
	 * 一次性迁移旧版本数据
	 */
	private function maybe_migrate_legacy(): void {
		$migrated = get_option( 'wpbridge_migration_version', '0.0.0' );

		if ( version_compare( $migrated, '0.6.0', '<' ) && false !== get_option( 'wpbridge_sources' ) ) {
			Logger::info( '检测到旧版本更新源数据，保留旧数据并启用兼容读取' );
		}

		if ( version_compare( $migrated, '1.2.0', '<' ) ) {
			$this->migrate_vendor_id( 'weixiaoduo-store', 'weixiaoduo-mall' );
		}

		update_option( 'wpbridge_migration_version', WPBRIDGE_VERSION, false );
	}

	/**
	 * 迁移供应商 ID，并同步所有保存 source key 的选项
	 */
	private function migrate_vendor_id( string $old_id, string $new_id ): void {
		$old_key = 'vendor_' . $old_id;
		$new_key = 'vendor_' . $new_id;

		$sources = get_option( SourceRegistry::OPTION_NAME, [] );
		if ( is_array( $sources ) ) {
			foreach ( $sources as &$source ) {
				if ( ( $source['source_key'] ?? '' ) === $old_key ) {
					$source['source_key'] = $new_key;
				}
				if ( ( $source['vendor_id'] ?? '' ) === $old_id ) {
					$source['vendor_id'] = $new_id;
				}
			}
			unset( $source );
			update_option( SourceRegistry::OPTION_NAME, $sources, false );
		}

		$defaults = get_option( DefaultsManager::OPTION_NAME, [] );
		if ( is_array( $defaults ) ) {
			foreach ( $defaults as &$item ) {
				if ( isset( $item['source_ids'][ $old_key ] ) ) {
					$item['source_ids'][ $new_key ] = $item['source_ids'][ $old_key ];
					unset( $item['source_ids'][ $old_key ] );
				}
				if ( ! empty( $item['source_order'] ) && is_array( $item['source_order'] ) ) {
					$item['source_order'] = array_map(
						static fn( $source_key ) => $old_key === $source_key ? $new_key : $source_key,
						$item['source_order']
					);
				}
			}
			unset( $item );
			update_option( DefaultsManager::OPTION_NAME, $defaults, false );
		}

		$item_sources = get_option( ItemSourceManager::OPTION_NAME, [] );
		if ( is_array( $item_sources ) ) {
			foreach ( $item_sources as &$config ) {
				if ( isset( $config['source_ids'][ $old_key ] ) ) {
					$config['source_ids'][ $new_key ] = $config['source_ids'][ $old_key ];
					unset( $config['source_ids'][ $old_key ] );
				}
			}
			unset( $config );
			update_option( ItemSourceManager::OPTION_NAME, $item_sources, false );
		}

		$old_slug_map = get_option( 'wpbridge_slug_map_' . $old_id, false );
		if ( false !== $old_slug_map && false === get_option( 'wpbridge_slug_map_' . $new_id, false ) ) {
			update_option( 'wpbridge_slug_map_' . $new_id, $old_slug_map, false );
		}

		Logger::info( '供应商 ID 迁移完成', [ 'from' => $old_id, 'to' => $new_id ] );
	}

	private function init_hooks(): void {
		add_action( 'init', [ $this, 'load_textdomain' ] );
		add_action( 'init', [ $this, 'init_updaters' ] );

		SuiteIntegration::init();
		Abilities::register_hooks();

		if ( is_admin() ) {
			$this->init_admin();
			add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
			add_action( 'admin_init', [ $this, 'register_plugin_links' ], 10 );

			add_action( 'wp_ajax_wpbridge_export_config', [ $this, 'ajax_export_config' ] );
			add_action( 'wp_ajax_wpbridge_import_config', [ $this, 'ajax_import_config' ] );
			add_action( 'wp_ajax_wpbridge_lock_version', [ $this, 'ajax_lock_version' ] );
			add_action( 'wp_ajax_wpbridge_unlock_version', [ $this, 'ajax_unlock_version' ] );
			add_action( 'wp_ajax_wpbridge_rollback', [ $this, 'ajax_rollback' ] );
			add_action( 'wp_ajax_wpbridge_get_backups', [ $this, 'ajax_get_backups' ] );
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'wpbridge', false, dirname( WPBRIDGE_BASENAME ) . '/languages' );
	}

	public function init_updaters(): void {
		$this->plugin_updater     = new PluginUpdater( $this->settings );
		$this->theme_updater      = new ThemeUpdater( $this->settings );
		$this->commercial_manager = new CommercialManager( $this->settings );
		$this->rest_controller    = new RestController( $this->settings );

		VersionLock::get_instance();
		BackupManager::get_instance();
		new SiteHealth( $this->settings );

		$this->auto_matcher = new AutoMatcher();
		$this->auto_matcher->init();
	}

	public function init_admin(): void {
		new AdminPage( $this->settings );
		new SourceAjaxController( $this->settings );
		new ProjectAjaxController( $this->settings );
		new VendorAdmin( $this->settings );
		new VendorPackageInstaller( $this->settings );
	}

	public function enqueue_admin_assets( string $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		$is_page = false !== strpos( $hook, 'wpbridge' )
			|| ( '' !== $page && class_exists( '\\Wenpai_Admin_Menu', false ) && \Wenpai_Admin_Menu::owns_page( $page ) && 0 === strpos( $page, 'wpbridge' ) );

		if ( ! $is_page ) {
			return;
		}

		$style_deps  = [];
		$script_deps = [];
		if ( class_exists( '\\Wenpai_Admin_Loader', false ) ) {
			\Wenpai_Admin_Loader::enqueue( [ 'body' => 'wpbridge-admin' ] );
			$style_deps[]  = \Wenpai_Admin_Loader::STYLE_HANDLE;
			$script_deps[] = \Wenpai_Admin_Loader::SCRIPT_HANDLE;
		}

		wp_enqueue_style(
			'wpbridge-admin',
			WPBRIDGE_URL . 'assets/css/admin.css',
			$style_deps,
			WPBRIDGE_VERSION
		);

		wp_enqueue_script(
			'wpbridge-admin',
			WPBRIDGE_URL . 'assets/js/admin.js',
			$script_deps,
			WPBRIDGE_VERSION,
			true
		);

		wp_localize_script(
			'wpbridge-admin',
			'wpbridge',
			[
				'ajax_url'    => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'wpbridge_nonce' ),
				'sources_url' => AdminPage::page_url( [ 'tab' => 'sources' ] ),
				'i18n'        => [
					'working'                   => __( '处理中…', 'wpbridge' ),
					'testing'                   => __( '测试中…', 'wpbridge' ),
					'success'                   => __( '操作已生效', 'wpbridge' ),
					'failed'                    => __( '操作未完成，请稍后重试', 'wpbridge' ),
					'network_error'             => __( '网络连接异常，请检查站点网络后重试', 'wpbridge' ),
					'confirm_delete_source'     => __( '确定删除该自定义更新源吗？', 'wpbridge' ),
					'confirm_remove_vendor'     => __( '确定移除该自定义商城连接吗？', 'wpbridge' ),
					'confirm_deactivate_preset' => __( '确定断开该商城授权连接吗？已保存的授权凭据将被清除。', 'wpbridge' ),
					'confirm_clear_logs'        => __( '确定清空当前调试日志吗？', 'wpbridge' ),
					'confirm_import'            => __( '确定导入所选配置文件并合并到当前站点吗？', 'wpbridge' ),
					'invalid_file'              => __( '配置文件格式无效，请选择有效的 JSON 文件', 'wpbridge' ),
					'fill_required'             => __( '请先填写完整的必填项', 'wpbridge' ),
					'cache_cleared'             => __( '更新缓存已清除', 'wpbridge' ),
					'updates_checked'           => __( '已完成全站更新检查', 'wpbridge' ),
					'rematched'                 => __( '商城产品重新匹配完成', 'wpbridge' ),
					'version_locked'            => __( '已锁定当前版本', 'wpbridge' ),
					'version_unlocked'          => __( '已解除版本锁定', 'wpbridge' ),
					'confirm_rollback'          => __( '确定回退到该历史快照吗？当前目录文件将被旧版本覆盖。', 'wpbridge' ),
					'rollback_done'             => __( '已回退到所选快照版本', 'wpbridge' ),
					'no_backups'                => __( '暂无本地升级快照，开启自动备份后每次升级前自动保留。', 'wpbridge' ),
				],
			]
		);
	}

	public function register_plugin_links(): void {
		if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
			$display = SuiteIntegration::display();
			\Wenpai_Admin_Shell::register_plugin_links(
				WPBRIDGE_FILE,
				[
					'slug'         => 'wpbridge',
					'menu_slug'    => AdminPage::PAGE_SLUG,
					'homepage_url' => $display['homepage_url'],
					'docs_url'     => $display['docs_url'],
					'support_url'  => $display['feedback_url'],
				]
			);
			return;
		}

		add_filter( 'plugin_action_links_' . WPBRIDGE_BASENAME, [ $this, 'add_action_links' ] );
	}

	public function add_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( AdminPage::page_url() ),
			esc_html__( '设置', 'wpbridge' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function get_settings(): Settings {
		return $this->settings;
	}

	public function get_commercial_manager(): ?CommercialManager {
		return $this->commercial_manager;
	}

	public function get_rest_controller(): ?RestController {
		return $this->rest_controller;
	}

	public function ajax_export_config(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$include_secrets = isset( $_POST['include_secrets'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['include_secrets'] ) );
		$config_manager  = new ConfigManager();

		wp_send_json_success(
			[
				'config'   => $config_manager->export( $include_secrets ),
				'filename' => 'wpbridge-config-' . gmdate( 'Y-m-d' ) . '.json',
			]
		);
	}

	public function ajax_import_config(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		if ( ! isset( $_POST['config'] ) || ! is_string( $_POST['config'] ) ) {
			wp_send_json_error( [ 'message' => __( '配置数据为空', 'wpbridge' ) ] );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_config = wp_unslash( $_POST['config'] );
		$config     = json_decode( $raw_config, true );
		if ( '' === $raw_config || json_last_error() !== JSON_ERROR_NONE || ! is_array( $config ) ) {
			wp_send_json_error( [ 'message' => __( 'JSON 格式无效', 'wpbridge' ) ] );
			return;
		}

		$merge          = ! isset( $_POST['merge'] ) || 'false' !== sanitize_text_field( wp_unslash( $_POST['merge'] ) );
		$config_manager = new ConfigManager();
		$result         = $config_manager->import( $config, $merge );

		if ( $result['success'] ) {
			$this->settings->clear_cache();
			wp_send_json_success(
				[
					'message'  => sprintf(
						/* translators: %d: number of imported configuration entries */
						__( '成功导入 %d 项配置', 'wpbridge' ),
						count( $result['imported'] )
					),
					'imported' => $result['imported'],
					'skipped'  => $result['skipped'],
				]
			);
			return;
		}

		wp_send_json_error(
			[
				'message' => implode( ', ', $result['errors'] ),
				'errors'  => $result['errors'],
			]
		);
	}

	public function ajax_lock_version(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key  = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';
		$lock_type = isset( $_POST['lock_type'] ) ? sanitize_text_field( wp_unslash( $_POST['lock_type'] ) ) : VersionLock::LOCK_CURRENT;
		$version   = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		if ( '' === $item_key || '' === $lock_type ) {
			wp_send_json_error( [ 'message' => __( '参数不完整', 'wpbridge' ) ] );
			return;
		}

		$version_lock = VersionLock::get_instance();
		if ( $version_lock->lock( $item_key, $lock_type, $version ) ) {
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );
			wp_send_json_success(
				[
					'message' => __( '版本已锁定', 'wpbridge' ),
					'lock'    => $version_lock->get( $item_key ),
				]
			);
			return;
		}

		wp_send_json_error( [ 'message' => __( '锁定失败', 'wpbridge' ) ] );
	}

	public function ajax_unlock_version(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';
		if ( '' === $item_key ) {
			wp_send_json_error( [ 'message' => __( '参数不完整', 'wpbridge' ) ] );
			return;
		}

		$version_lock = VersionLock::get_instance();
		if ( $version_lock->unlock( $item_key ) ) {
			delete_site_transient( 'update_plugins' );
			delete_site_transient( 'update_themes' );
			wp_send_json_success( [ 'message' => __( '版本已解锁', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_error( [ 'message' => __( '解锁失败', 'wpbridge' ) ] );
	}

	public function ajax_rollback(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key  = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		if ( '' === $item_key || '' === $backup_id ) {
			wp_send_json_error( [ 'message' => __( '参数不完整', 'wpbridge' ) ] );
			return;
		}

		$result = BackupManager::get_instance()->rollback( $item_key, $backup_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
			return;
		}

		wp_send_json_success( [ 'message' => __( '回滚成功', 'wpbridge' ) ] );
	}

	public function ajax_get_backups(): void {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return;
		}

		$item_key = isset( $_POST['item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['item_key'] ) ) : '';
		if ( '' === $item_key ) {
			wp_send_json_error( [ 'message' => __( '参数不完整', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_success(
			[
				'backups' => BackupManager::get_instance()->get_item_backups( $item_key ),
			]
		);
	}

	public static function activate(): void {
		$settings = new Settings();
		$settings->init_defaults();

		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );

		update_option( 'wpbridge_activated', time(), false );
	}

	public static function deactivate(): void {
		self::clear_all_cache();
		foreach ( [ 'wpbridge_update_sources', 'wpbridge_automatch_scan', 'wpbridge_async_check_updates', 'wpbridge_async_check_theme_updates', 'wenpai_core_usage_beacon_wpbridge' ] as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	public static function clear_all_cache(): void {
		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_wpbridge_' ) . '%'
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_timeout_wpbridge_' ) . '%'
				)
			);
		}

		if ( wp_using_ext_object_cache() ) {
			if ( function_exists( 'wp_cache_flush_group' ) ) {
				call_user_func( 'wp_cache_flush_group', 'wpbridge' );
			} else {
				wp_cache_delete( 'wpbridge', 'wpbridge' );
			}
		}
	}
}
