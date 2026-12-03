<?php
/**
 * 插件主类
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

use WPBridge\UpdateSource\PluginUpdater;
use WPBridge\UpdateSource\ThemeUpdater;
use WPBridge\Admin\AdminPage;
use WPBridge\Admin\VendorAdmin;
use WPBridge\Commercial\CommercialManager;
use WPBridge\Commercial\AutoMatcher;
use WPBridge\API\RestController;
use WPBridge\HubSpoke\HubSpokeController;
use WPBridge\HubSpoke\InstallationIdentity;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 插件主类（单例模式）
 */
class Plugin {
	use PluginAssetsTrait;
	use PluginAjaxTrait;

	/**
	 * 单例实例
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * 设置管理器
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 源注册表（方案 B）
	 *
	 * @var SourceRegistry|null
	 */
	private ?SourceRegistry $source_registry = null;

	/**
	 * 项目配置管理器（方案 B）
	 *
	 * @var ItemSourceManager|null
	 */
	private ?ItemSourceManager $item_manager = null;

	/**
	 * 默认规则管理器（方案 B）
	 *
	 * @var DefaultsManager|null
	 */
	private ?DefaultsManager $defaults_manager = null;

	/**
	 * 插件更新器
	 *
	 * @var PluginUpdater|null
	 */
	private ?PluginUpdater $plugin_updater = null;

	/**
	 * 主题更新器
	 *
	 * @var ThemeUpdater|null
	 */
	private ?ThemeUpdater $theme_updater = null;

	/**
	 * 商业插件管理器
	 *
	 * @var CommercialManager|null
	 */
	private ?CommercialManager $commercial_manager = null;

	/**
	 * REST API 控制器
	 *
	 * @var RestController|null
	 */
	private ?RestController $rest_controller = null;

	/** Stage 3A Hub-Spoke controller (routes remain gated by deployment flag). */
	private ?HubSpokeController $hub_spoke_controller = null;

	/**
	 * 自动匹配器
	 *
	 * @var AutoMatcher|null
	 */
	private ?AutoMatcher $auto_matcher = null;

	/**
	 * 获取单例实例
	 *
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * 私有构造函数
	 */
	private function __construct() {
		$this->settings = new Settings();

		// 初始化方案 B 数据模型
		$this->source_registry  = new SourceRegistry();
		$this->defaults_manager = new DefaultsManager();
		$this->item_manager     = new ItemSourceManager( $this->source_registry );

		// 检查旧版本数据迁移（一次性）
		$this->maybe_migrate_legacy();

		$this->init_hooks();
	}

	/**
	 * 一次性迁移旧版本数据
	 */
	private function maybe_migrate_legacy(): void {
		$migrated = get_option( 'wpbridge_migration_version', '0.0.0' );

		// v0.6.0 引入新数据模型。旧选项仍保留，避免迁移失败导致用户数据丢失。
		if ( version_compare( $migrated, '0.6.0', '<' ) && false !== get_option( 'wpbridge_sources' ) ) {
			Logger::info( '检测到旧版本更新源数据，保留旧数据并启用兼容读取' );
		}

		// v1.2.0: weixiaoduo-store → weixiaoduo-mall。
		if ( version_compare( $migrated, '1.2.0', '<' ) ) {
			$this->migrate_vendor_id( 'weixiaoduo-store', 'weixiaoduo-mall' );
		}

		update_option( 'wpbridge_migration_version', WPBRIDGE_VERSION );
	}

	/**
	 * 迁移供应商 ID，并同步所有保存 source key 的选项。
	 */
	private function migrate_vendor_id( string $old_id, string $new_id ): void {
		$old_key = 'vendor_' . $old_id;
		$new_key = 'vendor_' . $new_id;

		$sources = get_option( SourceRegistry::OPTION_NAME, [] );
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

		$defaults = get_option( DefaultsManager::OPTION_NAME, [] );
		foreach ( $defaults as &$item ) {
			if ( isset( $item['source_ids'][ $old_key ] ) ) {
				$item['source_ids'][ $new_key ] = $item['source_ids'][ $old_key ];
				unset( $item['source_ids'][ $old_key ] );
			}
			if ( ! empty( $item['source_order'] ) ) {
				$item['source_order'] = array_map(
					static function ( $source_key ) use ( $old_key, $new_key ) {
						return $old_key === $source_key ? $new_key : $source_key;
					},
					$item['source_order']
				);
			}
		}
		unset( $item );
		update_option( DefaultsManager::OPTION_NAME, $defaults, false );

		$item_sources = get_option( ItemSourceManager::OPTION_NAME, [] );
		foreach ( $item_sources as &$config ) {
			if ( isset( $config['source_ids'][ $old_key ] ) ) {
				$config['source_ids'][ $new_key ] = $config['source_ids'][ $old_key ];
				unset( $config['source_ids'][ $old_key ] );
			}
		}
		unset( $config );
		update_option( ItemSourceManager::OPTION_NAME, $item_sources, false );

		$old_slug_map = get_option( 'wpbridge_slug_map_' . $old_id, false );
		if ( false !== $old_slug_map && false === get_option( 'wpbridge_slug_map_' . $new_id, false ) ) {
			update_option( 'wpbridge_slug_map_' . $new_id, $old_slug_map, false );
		}

		Logger::info( '供应商 ID 迁移完成', [ 'from' => $old_id, 'to' => $new_id ] );
	}

	/**
	 * 初始化钩子
	 */
	private function init_hooks(): void {
		// 加载文本域
		add_action( 'init', [ $this, 'load_textdomain' ] );

		// 初始化更新器
		add_action( 'init', [ $this, 'init_updaters' ] );

		// 管理界面 - 在 plugins_loaded 之后立即初始化
		if ( is_admin() ) {
			$this->init_admin();
			add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );

			// AJAX 处理
			add_action( 'wp_ajax_wpbridge_export_config', [ $this, 'ajax_export_config' ] );
			add_action( 'wp_ajax_wpbridge_import_config', [ $this, 'ajax_import_config' ] );
			add_action( 'wp_ajax_wpbridge_lock_version', [ $this, 'ajax_lock_version' ] );
			add_action( 'wp_ajax_wpbridge_unlock_version', [ $this, 'ajax_unlock_version' ] );
			add_action( 'wp_ajax_wpbridge_rollback', [ $this, 'ajax_rollback' ] );
			add_action( 'wp_ajax_wpbridge_get_backups', [ $this, 'ajax_get_backups' ] );
		}

		// 插件链接
		add_filter( 'plugin_action_links_' . WPBRIDGE_BASENAME, [ $this, 'add_action_links' ] );
	}

	/**
	 * 加载文本域
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'wpbridge',
			false,
			dirname( WPBRIDGE_BASENAME ) . '/languages'
		);
	}

	/**
	 * 初始化更新器
	 */
	public function init_updaters(): void {
		$this->plugin_updater       = new PluginUpdater( $this->settings );
		$this->theme_updater        = new ThemeUpdater( $this->settings );
		$this->commercial_manager   = new CommercialManager( $this->settings );
		$this->rest_controller      = new RestController( $this->settings );
		$this->hub_spoke_controller = new HubSpokeController( $this->settings );

		// 初始化版本锁定
		VersionLock::get_instance();

		// 初始化备份管理器
		BackupManager::get_instance();

		// 初始化 Site Health 集成
		new SiteHealth( $this->settings );

		// 初始化供应商产品自动匹配
		$this->auto_matcher = new AutoMatcher();
		$this->auto_matcher->init();
	}

	/**
	 * 初始化管理界面
	 */
	public function init_admin(): void {
		new AdminPage( $this->settings );
		new VendorAdmin( $this->settings );
	}

	/**
	 * 添加插件操作链接
	 *
	 * @param array $links 现有链接
	 * @return array
	 */
	public function add_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'admin.php?page=wpbridge' ),
			__( '设置', 'wpbridge' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * 获取设置管理器
	 *
	 * @return Settings
	 */
	public function get_settings(): Settings {
		return $this->settings;
	}

	/**
	 * 获取商业插件管理器
	 *
	 * @return CommercialManager|null
	 */
	public function get_commercial_manager(): ?CommercialManager {
		return $this->commercial_manager;
	}

	/**
	 * 获取 REST API 控制器
	 *
	 * @return RestController|null
	 */
	public function get_rest_controller(): ?RestController {
		return $this->rest_controller;
	}

	/**
	 * 插件激活
	 */
	public static function activate(): void {
		// 创建默认设置
		$settings = new Settings();
		$settings->init_defaults();
		InstallationIdentity::ensure();

		// 清除更新缓存
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );

		// 记录激活时间
		update_option( 'wpbridge_activated', time() );
	}

	/**
	 * 插件停用
	 */
	public static function deactivate(): void {
		// 清除缓存
		self::clear_all_cache();

		// 移除定时任务
		wp_clear_scheduled_hook( 'wpbridge_update_sources' );
	}

	/**
	 * 清除所有缓存
	 */
	public static function clear_all_cache(): void {
		global $wpdb;

		// 清除所有 wpbridge 相关的 transient（使用 prepare 防止 SQL 注入）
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

		// 清除对象缓存组（不使用 flush 避免影响其他插件）
		if ( wp_using_ext_object_cache() ) {
			if ( function_exists( 'wp_cache_flush_group' ) ) {
				call_user_func( 'wp_cache_flush_group', 'wpbridge' );
			} else {
				wp_cache_delete( 'wpbridge', 'wpbridge' );
			}
		}
	}
}
