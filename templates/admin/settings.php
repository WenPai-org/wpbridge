<?php
/**
 * 独立设置页面兼容模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $settings 设置
 * @var array $logs     日志
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;

AdminPage::render_shell_open( 'settings' );
if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
	\Wenpai_Admin_Shell::page_head(
		__( '设置', 'wpbridge' ),
		__( '配置更新备份、缓存有效期、超时时间与调试日志。', 'wpbridge' )
	);
}
?>

<div class="wpbridge-wrap wpbridge-content wenpai-stack">
	<?php settings_errors( 'wpbridge' ); ?>
	<?php require WPBRIDGE_PATH . 'templates/admin/tabs/settings.php'; ?>
	<?php if ( ! empty( $settings['debug_mode'] ) ) : ?>
		<?php require WPBRIDGE_PATH . 'templates/admin/tabs/logs.php'; ?>
	<?php endif; ?>
</div>

<?php
AdminPage::render_shell_close();
