<?php
/**
 * 更新管理 Tab 内容（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Core\DefaultsManager;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\SourceRegistry;

// 获取管理器实例
$source_registry  = new SourceRegistry();
$item_manager     = new ItemSourceManager( $source_registry );
$defaults_manager = new DefaultsManager();

// 获取所有可用源
$all_sources = $source_registry->get_enabled();

// 获取已安装的插件
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$installed_plugins = get_plugins();

// 获取已安装的主题
$installed_themes = wp_get_themes();

// 当前子 Tab - 白名单验证
$allowed_subtabs = [ 'sources', 'plugins', 'themes' ];
$current_subtab  = 'sources';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 仅用于 UI 显示
$requested_subtab = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( (string) $_GET['subtab'] ) ) : '';
if ( in_array( $requested_subtab, $allowed_subtabs, true ) ) {
	$current_subtab = $requested_subtab;
}
?>

<!-- 子 Tab 导航（保留 .wpbridge-subtab 供 admin.js 切换） -->
<div class="wpbridge-subtabs wenpai-subnav" role="tablist">
	<a href="#subtab-sources" class="wpbridge-subtab <?php echo 'sources' === $current_subtab ? 'wpbridge-subtab-active is-active' : ''; ?>" data-subtab="sources">
		<?php esc_html_e( '更新源', 'wpbridge' ); ?>
	</a>
	<a href="#subtab-plugins" class="wpbridge-subtab <?php echo 'plugins' === $current_subtab ? 'wpbridge-subtab-active is-active' : ''; ?>" data-subtab="plugins">
		<?php esc_html_e( '插件', 'wpbridge' ); ?>
		<span class="wpbridge-subtab-count"><?php echo esc_html( (string) count( $installed_plugins ) ); ?></span>
	</a>
	<a href="#subtab-themes" class="wpbridge-subtab <?php echo 'themes' === $current_subtab ? 'wpbridge-subtab-active is-active' : ''; ?>" data-subtab="themes">
		<?php esc_html_e( '主题', 'wpbridge' ); ?>
		<span class="wpbridge-subtab-count"><?php echo esc_html( (string) count( $installed_themes ) ); ?></span>
	</a>
</div>

<!-- 更新源 -->
<div id="subtab-sources" class="wpbridge-subtab-pane <?php echo 'sources' === $current_subtab ? 'wpbridge-subtab-pane-active' : ''; ?>">
	<?php require WPBRIDGE_PATH . 'templates/admin/partials/sources-list.php'; ?>
</div>

<!-- 插件列表 -->
<div id="subtab-plugins" class="wpbridge-subtab-pane <?php echo 'plugins' === $current_subtab ? 'wpbridge-subtab-pane-active' : ''; ?>">
	<?php require WPBRIDGE_PATH . 'templates/admin/partials/project-list-plugins.php'; ?>
</div>

<!-- 主题列表 -->
<div id="subtab-themes" class="wpbridge-subtab-pane <?php echo 'themes' === $current_subtab ? 'wpbridge-subtab-pane-active' : ''; ?>">
	<?php require WPBRIDGE_PATH . 'templates/admin/partials/project-list-themes.php'; ?>
</div>
