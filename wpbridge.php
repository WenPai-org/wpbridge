<?php
/**
 * Plugin Name: 文派云桥
 * Plugin URI: https://wpcy.com/bridge
 * Description: 文派云桥（WPBridge）：统一管理 WordPress 开源更新源与商业商城授权更新，支持按扩展分流与升级前快照回退。
 * Version: 1.4.0
 * Author: 文派开源
 * Author URI: https://wpcy.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wpbridge
 * Domain Path: /languages
 * Requires at least: 6.2
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Update URI: https://updates.wenpai.net
 *
 * @package WPBridge
 */

namespace WPBridge;

// 防止直接访问.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 插件常量.
define( 'WPBRIDGE_VERSION', '1.4.0' );
define( 'WPBRIDGE_FILE', __FILE__ );
define( 'WPBRIDGE_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPBRIDGE_URL', plugin_dir_url( __FILE__ ) );
define( 'WPBRIDGE_BASENAME', plugin_basename( __FILE__ ) );

// 加载自动加载器.
require_once WPBRIDGE_PATH . 'includes/Core/Loader.php';

// 顶层注册文派后台 UI 套件与共享内核（必须在 plugins_loaded 优先级 1 之前加载）.
if ( is_readable( WPBRIDGE_PATH . 'lib/wenpai-admin-ui/php/load.php' ) ) {
	require_once WPBRIDGE_PATH . 'lib/wenpai-admin-ui/php/load.php';
}
if ( is_readable( WPBRIDGE_PATH . 'lib/wenpai-admin-ui/core/load.php' ) ) {
	require_once WPBRIDGE_PATH . 'lib/wenpai-admin-ui/core/load.php';
}

/**
 * 初始化插件.
 *
 * @return Core\Plugin 插件单例.
 */
function wpbridge_init() {
	return Core\Plugin::get_instance();
}

/**
 * 激活当前站点的 WPBridge 数据与任务.
 */
function wpbridge_activate_site(): void {
	Core\Plugin::activate();

	$settings = new Core\Settings();
	$updater  = new Performance\BackgroundUpdater( $settings );
	$updater->schedule_update();
}

/**
 * 激活插件，网络激活时初始化每个既有站点.
 *
 * @param bool $network_wide 是否网络激活.
 */
function wpbridge_activate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				wpbridge_activate_site();
			} finally {
				restore_current_blog();
			}
		}
		return;
	}

	wpbridge_activate_site();
}

/**
 * 停用插件，网络停用时清理每个站点的运行期状态.
 *
 * @param bool $network_wide 是否网络停用.
 */
function wpbridge_deactivate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				Core\Plugin::deactivate();
			} finally {
				restore_current_blog();
			}
		}
		return;
	}

	Core\Plugin::deactivate();
}

/**
 * Whether WPBridge is active for the network.
 */
function wpbridge_is_network_active(): bool {
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	return is_plugin_active_for_network( WPBRIDGE_BASENAME );
}

/**
 * Initialize a site created after network activation.
 *
 * Priority 200 runs after WordPress creates and populates the site's tables.
 *
 * @param \WP_Site $new_site New site.
 * @param array    $args     Site initialization arguments.
 */
function wpbridge_initialize_new_site( \WP_Site $new_site, array $args ): void {
	if ( ! is_multisite() || ! wpbridge_is_network_active() ) {
		return;
	}

	switch_to_blog( (int) $new_site->blog_id );
	try {
		wpbridge_activate_site();
	} finally {
		restore_current_blog();
	}
}

/**
 * Clear per-site runtime state before WordPress drops a deleted site's tables.
 *
 * @param \WP_Site $old_site Site being removed.
 */
function wpbridge_uninitialize_site( \WP_Site $old_site ): void {
	if ( ! is_multisite() || ! wpbridge_is_network_active() ) {
		return;
	}

	switch_to_blog( (int) $old_site->blog_id );
	try {
		Core\Plugin::deactivate();
	} finally {
		restore_current_blog();
	}
}

// 激活与停用钩子.
register_activation_hook( __FILE__, __NAMESPACE__ . '\\wpbridge_activate' );

register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\wpbridge_deactivate' );

add_action( 'wp_initialize_site', __NAMESPACE__ . '\\wpbridge_initialize_new_site', 200, 2 );
add_action( 'wp_uninitialize_site', __NAMESPACE__ . '\\wpbridge_uninitialize_site', 0, 1 );

// WenPai 自更新检查器.
require_once WPBRIDGE_PATH . 'includes/class-wenpai-updater.php';
new \WPBridge_Updater( WPBRIDGE_BASENAME, WPBRIDGE_VERSION );

// 启动插件.
add_action( 'plugins_loaded', static function (): void {
	Core\MultisiteStore::init();
	( new Admin\MultisiteUI() )->init();
	Core\Telemetry::init();
	Core\Telemetry::register_suite();
	wpbridge_init();
} );

// 注册 WP-CLI 命令.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'bridge', CLI\BridgeCommand::class );
	\WP_CLI::add_command( 'wpbridge demo', Demo\DemoCliCommand::class );
	\WP_CLI::add_command( 'bridge demo', Demo\DemoCliCommand::class );
}

// Bisheng Open Plugin Editable Contract v1.0 (zero lock-in; lazy path registration only).
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'bisheng_plugin_manifests', static function ( $manifests ) {
		if ( is_array( $manifests ) ) {
			$manifests['wpbridge'] = __DIR__ . '/bisheng.json';
		}
		return $manifests;
	} );
}
