<?php
/**
 * WPBridge 主后台壳与标签页路由模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;
use WPBridge\Cache\HealthChecker;
use WPBridge\Commercial\BridgeManager;
use WPBridge\Core\Logger;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\SourceManager;

// 当前 Tab 路由（支持 overview / vendors / projects / api / settings / diagnostics / help）
$allowed_tabs = [ 'overview', 'vendors', 'projects', 'api', 'settings', 'diagnostics', 'help' ];
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只读页面标签路由
$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'overview';
$current_tab   = in_array( $requested_tab, $allowed_tabs, true ) ? $requested_tab : 'overview';

// 公共数据
$settings_obj   = new Settings();
$source_manager = new SourceManager( $settings_obj );
$sources        = $source_manager->get_all();
$stats          = $source_manager->get_stats();
$settings       = $settings_obj->get_all();
$logs           = 'settings' === $current_tab ? Logger::get_logs() : [];

// 供应商与订阅（仅在需要的标签加载）
$remote_config     = RemoteConfig::get_instance();
$bridge_manager    = new BridgeManager( $settings_obj, $remote_config );
$subscription      = $bridge_manager->get_subscription();
$is_feature_locked = static function ( string $feature ) use ( $subscription ): bool {
	return ! in_array( $feature, $subscription['features'] ?? [], true );
};

// 健康状态快照（仅读本地瞬态缓存，不发同步网络请求）
$health_checker = new HealthChecker();
$health_status  = [];
foreach ( $sources as $source ) {
	if ( $source->enabled ) {
		$cached_status = get_transient( 'wpbridge_health_' . $source->id );
		if ( $cached_status && is_array( $cached_status ) ) {
			$health_status[ $source->id ] = $cached_status;
		}
	}
}

$display = SuiteIntegration::display();

// 顶栏高亮（diagnostics 归属设置/工具语境，高亮 help 或 settings 以外保持纯净）
$shell_tab = 'diagnostics' === $current_tab ? 'help' : $current_tab;
AdminPage::render_shell_open( $shell_tab );

// 页面标题与右侧轻量动作
$page_heads = [
	'overview'    => [
		'title' => __( '概览', 'wpbridge' ),
		'lede'  => __( '查看更新源健康度、供应商连接状态与快捷入口。', 'wpbridge' ),
		'aside' => class_exists( '\\Wenpai_Admin_UI', false )
			? \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '清除缓存', 'wpbridge' ),
					'variant' => 'secondary',
					'class'   => 'wpbridge-clear-cache',
				]
			)
			: '',
	],
	'vendors'     => [
		'title' => __( '供应商', 'wpbridge' ),
		'lede'  => __( '连接已购插件商城或主站 Bridge API，统一同步更新。', 'wpbridge' ),
		'aside' => '',
	],
	'projects'    => [
		'title' => __( '更新管理', 'wpbridge' ),
		'lede'  => __( '管理自定义更新源，并为已安装插件与主题配置更新策略。', 'wpbridge' ),
		'aside' => '',
	],
	'api'         => [
		'title' => __( 'Bridge API', 'wpbridge' ),
		'lede'  => __( '向受管子站点安全分发商业与私有插件更新。', 'wpbridge' ),
		'aside' => '',
	],
	'settings'    => [
		'title' => __( '设置', 'wpbridge' ),
		'lede'  => __( '配置更新备份、缓存有效期、超时时间与导入导出。', 'wpbridge' ),
		'aside' => class_exists( '\\Wenpai_Admin_UI', false )
			? \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '诊断工具', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'tab' => 'diagnostics' ] ),
					'variant' => 'secondary',
				]
			)
			: '',
	],
	'diagnostics' => [
		'title' => __( '诊断工具', 'wpbridge' ),
		'lede'  => __( '检测更新源连通性、运行环境与配置状态。', 'wpbridge' ),
		'aside' => '',
	],
	'help'        => [
		'title' => __( '帮助与支持', 'wpbridge' ),
		'lede'  => '',
		'aside' => class_exists( '\\Wenpai_Admin_UI', false )
			? \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '诊断工具', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'tab' => 'diagnostics' ] ),
					'variant' => 'secondary',
				]
			)
			: '',
	],
];

$head = $page_heads[ $current_tab ];
if ( 'diagnostics' === $current_tab && class_exists( '\\Wenpai_Admin_Shell', false ) ) {
	\Wenpai_Admin_Shell::subpage_head(
		[
			'title'      => $head['title'],
			'back_url'   => AdminPage::page_url( [ 'tab' => 'help' ] ),
			'back_label' => __( '返回帮助与支持', 'wpbridge' ),
			'lede'       => $head['lede'],
		]
	);
} elseif ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
	\Wenpai_Admin_Shell::page_head( $head['title'], $head['lede'], $head['aside'] );
}
?>

<div class="wpbridge-wrap wpbridge-content wenpai-stack" data-current-tab="<?php echo esc_attr( $current_tab ); ?>">
	<?php settings_errors( 'wpbridge' ); ?>

	<?php
	switch ( $current_tab ) {
		case 'vendors':
			require WPBRIDGE_PATH . 'templates/admin/tabs/vendors.php';
			break;
		case 'projects':
			require WPBRIDGE_PATH . 'templates/admin/tabs/projects.php';
			break;
		case 'api':
			require WPBRIDGE_PATH . 'templates/admin/tabs/api.php';
			break;
		case 'settings':
			require WPBRIDGE_PATH . 'templates/admin/tabs/settings.php';
			if ( ! empty( $settings['debug_mode'] ) ) {
				require WPBRIDGE_PATH . 'templates/admin/tabs/logs.php';
			}
			break;
		case 'diagnostics':
			require WPBRIDGE_PATH . 'templates/admin/tabs/diagnostics.php';
			break;
		case 'help':
			require WPBRIDGE_PATH . 'templates/admin/tabs/help.php';
			break;
		case 'overview':
		default:
			require WPBRIDGE_PATH . 'templates/admin/tabs/overview.php';
			break;
	}
	?>
</div>

<?php
AdminPage::render_shell_close();
