<?php
/**
 * 文派云桥管理后台主入口模板（4 主标签 + 帮助）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$wpbridge_raw_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'overview';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$wpbridge_section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( (string) $_GET['section'] ) ) : '';

$wpbridge_open_diagnostics = in_array( $wpbridge_raw_tab, [ 'diagnostics', 'logs' ], true ) || 'diagnostics' === $wpbridge_section;

$wpbridge_valid_tabs = [ 'overview', 'sources', 'projects', 'settings', 'help' ];
if ( in_array( $wpbridge_raw_tab, [ 'diagnostics', 'logs' ], true ) ) {
	$wpbridge_current_tab = 'settings';
} elseif ( 'vendors' === $wpbridge_raw_tab ) {
	$wpbridge_current_tab = 'sources';
} elseif ( in_array( $wpbridge_raw_tab, $wpbridge_valid_tabs, true ) ) {
	$wpbridge_current_tab = $wpbridge_raw_tab;
} else {
	$wpbridge_current_tab = 'overview';
}

AdminPage::render_shell_open( $wpbridge_current_tab );

echo '<div id="wpbridge-toast-slot" class="wpbridge-toast-slot" aria-live="polite"></div>';

// phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( isset( $_GET['saved'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_GET['saved'] ) ) && class_exists( '\Wenpai_Admin_UI', false ) ) {
	\Wenpai_Admin_UI::notice(
		[
			'level' => 'ok',
			'text'  => __( '配置已保存并立即生效。', 'wpbridge' ),
			'fade'  => true,
		]
	);
}

settings_errors( 'wpbridge' );

$wpbridge_tab_template = WPBRIDGE_PATH . 'templates/admin/tabs/' . $wpbridge_current_tab . '.php';
if ( file_exists( $wpbridge_tab_template ) ) {
	include $wpbridge_tab_template;
}

AdminPage::render_shell_close();
