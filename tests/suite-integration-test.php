<?php
/**
 * 文派后台 4.0 壳与生态联动合约测试（离线运行，无数据库依赖）。
 *
 * 覆盖：
 * - lib/wenpai-admin-ui v0.15.0 顶层加载与核心类（Wenpai_Admin_Shell / Menu / UI / Icons）
 * - Wenpai_Admin_Menu::register 兼容 wenpai_admin_ui_suite_parent_slug（独立设置子菜单 & 文派叶子三核归组）
 * - AdminPage::shell_args() 含 row_icon_style => 'bare'、白标隐藏官方链与页脚 D-53 规范
 * - wenpai_site_diagnostics / wenpai_admin_ui_site_diagnostics 上报版本与通道状态且零密钥泄露
 * - wpcy_service_status（键名 wporg）上报实时状态与直达后台页 action_url
 * - templates/admin/tabs/help.php 走 Wenpai_Admin_UI::help_page() 正常渲染
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = dirname( __DIR__ );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_VERSION' ) ) {
	define( 'WPBRIDGE_VERSION', '1.4.0' );
}
if ( ! defined( 'WPBRIDGE_FILE' ) ) {
	define( 'WPBRIDGE_FILE', $repo_root . '/wpbridge.php' );
}
if ( ! defined( 'WPBRIDGE_PATH' ) ) {
	define( 'WPBRIDGE_PATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_URL' ) ) {
	define( 'WPBRIDGE_URL', 'https://site.test/wp-content/plugins/wpbridge/' );
}
if ( ! defined( 'WPBRIDGE_BASENAME' ) ) {
	define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );
}

$GLOBALS['wpbridge_suite_filters']    = [];
$GLOBALS['wpbridge_suite_options']    = [];
$GLOBALS['wpbridge_suite_transients'] = [];
$GLOBALS['wpbridge_suite_menus']      = [];

function add_filter( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['wpbridge_suite_filters'][ $tag ][ $priority ][] = [
		'cb'   => $callback,
		'args' => $accepted_args,
	];
	return true;
}

function add_action( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function do_action( string $tag, ...$args ): void {
	unset( $tag, $args );
}

function apply_filters( string $tag, $value, ...$args ) {
	if ( empty( $GLOBALS['wpbridge_suite_filters'][ $tag ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['wpbridge_suite_filters'][ $tag ] );
	foreach ( $GLOBALS['wpbridge_suite_filters'][ $tag ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$call_args = array_slice( array_merge( [ $value ], $args ), 0, max( 1, (int) $entry['args'] ) );
			$value     = call_user_func_array( $entry['cb'], $call_args );
		}
	}
	return $value;
}

function __( $text, $domain = 'default' ) {
	unset( $domain );
	return (string) $text;
}
function esc_html__( $text, $domain = 'default' ) {
	unset( $domain );
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr__( $text, $domain = 'default' ) {
	unset( $domain );
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}
function esc_url_raw( $url ) {
	return (string) $url;
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_text_field( $str ) {
	return trim( strip_tags( (string) $str ) );
}
function sanitize_html_class( $cls ) {
	return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $cls );
}
function wp_unslash( $value ) {
	return $value;
}
function wp_kses( $html, $allowed ) {
	unset( $allowed );
	return (string) $html;
}
function wp_kses_allowed_html( $context = '' ): array {
	unset( $context );
	return [];
}
function current_time( string $type = 'mysql' ): string {
	return 'mysql' === $type ? '2026-12-21 12:00:00' : (string) time();
}
function wp_parse_args( $args, $defaults = [] ) {
	return array_merge( (array) $defaults, (array) $args );
}
function get_option( string $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['wpbridge_suite_options'] )
		? $GLOBALS['wpbridge_suite_options'][ $name ]
		: $default;
}
function update_option( string $name, $value, $autoload = null ): bool {
	unset( $autoload );
	$GLOBALS['wpbridge_suite_options'][ $name ] = $value;
	return true;
}
function get_transient( string $name ) {
	return $GLOBALS['wpbridge_suite_transients'][ $name ] ?? false;
}
function get_bloginfo( string $show = '' ): string {
	return 'version' === $show ? '6.8' : 'WPBridge Test';
}
function is_multisite(): bool {
	return false;
}
function is_network_admin(): bool {
	return false;
}
function admin_url( string $path = '' ): string {
	return 'https://site.test/wp-admin/' . ltrim( $path, '/' );
}
function add_query_arg( $args, string $url = '' ): string {
	$sep = false === strpos( $url, '?' ) ? '?' : '&';
	return $url . $sep . http_build_query( (array) $args );
}
function add_options_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '' ): string {
	$GLOBALS['wpbridge_suite_menus'][] = [
		'parent' => 'options-general.php',
		'slug'   => $menu_slug,
		'title'  => $page_title,
		'label'  => $menu_title,
		'cap'    => $capability,
		'cb'     => $callback,
	];
	return 'settings_page_' . $menu_slug;
}
function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '' ): string {
	$GLOBALS['wpbridge_suite_menus'][] = [
		'parent' => $parent_slug,
		'slug'   => $menu_slug,
		'title'  => $page_title,
		'label'  => $menu_title,
		'cap'    => $capability,
		'cb'     => $callback,
	];
	return $parent_slug . '_page_' . $menu_slug;
}

require_once $repo_root . '/includes/Core/Loader.php';
require_once $repo_root . '/lib/wenpai-admin-ui/php/load.php';
wenpai_admin_ui_boot();
wenpai_admin_ui_complete();

$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . $message . "\n";
	if ( ! $condition ) {
		++$failures;
	}
};

$info = wenpai_admin_ui_info();
$assert( version_compare( (string) $info['version'], '0.15.0', '>=' ), 'Vendored wenpai-admin-ui boots at v0.15.0 (' . $info['version'] . ')' );
$assert( class_exists( 'Wenpai_Admin_Shell', false ) && class_exists( 'Wenpai_Admin_Menu', false ) && class_exists( 'Wenpai_Admin_UI', false ), 'Core kit classes are available after boot' );

// 1. Standalone menu registration -> options-general.php?page=wpbridge
$settings = new \WPBridge\Core\Settings();
$admin    = new \WPBridge\Admin\AdminPage( $settings );
\Wenpai_Admin_Menu::reset_for_tests();
$GLOBALS['wpbridge_suite_menus'] = [];
$admin->add_menu();
$assert( 1 === count( $GLOBALS['wpbridge_suite_menus'] ) && 'options-general.php' === $GLOBALS['wpbridge_suite_menus'][0]['parent'], 'Standalone menu registers under Settings (options-general.php)' );
$assert( false !== strpos( \WPBridge\Admin\AdminPage::page_url( [ 'tab' => 'projects' ] ), 'options-general.php?page=wpbridge&tab=projects' ), 'Standalone page_url resolves options-general.php canonical URL' );

// 2. WenPai Leaf three-core menu grouping via wenpai_admin_ui_suite_parent_slug
\Wenpai_Admin_Menu::reset_for_tests();
$GLOBALS['wpbridge_suite_menus'] = [];
add_filter(
	'wenpai_admin_ui_suite_parent_slug',
	static function ( $parent, $slug ) {
		return 'wpbridge' === $slug ? 'wpcy' : $parent;
	},
	10,
	2
);
$admin->add_menu();
$assert( 1 === count( $GLOBALS['wpbridge_suite_menus'] ) && 'wpcy' === $GLOBALS['wpbridge_suite_menus'][0]['parent'], 'Suite grouping attaches WPBridge submenu under wpcy parent' );
$assert( \Wenpai_Admin_Menu::is_top_level( 'wpbridge' ), 'Grouped WPBridge menu is marked top-level for admin.php canonical routing' );
$assert( false !== strpos( \WPBridge\Admin\AdminPage::page_url( [ 'tab' => 'projects' ] ), 'admin.php?page=wpbridge&tab=projects' ), 'Grouped page_url resolves admin.php?page=wpbridge' );

// 3. Shell args contract (row_icon_style => bare, D-53 version + single doc link)
$shell_args = \WPBridge\Admin\AdminPage::shell_args( 'overview' );
$assert( 'bare' === ( $shell_args['row_icon_style'] ?? '' ), 'Shell args enforce row_icon_style => bare' );
$assert( 'wpbridge' === ( $shell_args['slug'] ?? '' ), 'Shell args expose data-wenpai-product slug wpbridge' );
$assert( 4 === count( $shell_args['tabs'] ?? [] ), 'Shell args define 4 primary tabs (overview, sources, projects, settings)' );
$assert( 'WPBridge ' . WPBRIDGE_VERSION === ( $shell_args['version'] ?? '' ), 'Shell footer version follows D-53 technical name + version' );

// 4. Ecosystem hooks: wenpai_site_diagnostics, wenpai_admin_ui_site_diagnostics, wpcy_service_status
$GLOBALS['wpbridge_suite_options'][ \WPBridge\Core\Settings::OPTION_SOURCES ] = [
	[
		'id'         => 'wenpai-open',
		'name'       => '文派开源更新源',
		'type'       => 'json',
		'api_url'    => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
		'auth_token' => 'secret_token_should_never_leak_999',
		'enabled'    => true,
		'priority'   => 10,
		'is_preset'  => true,
	],
];
$GLOBALS['wpbridge_suite_options'][ \WPBridge\Core\SourceRegistry::OPTION_NAME ] = [];

\WPBridge\Admin\SuiteIntegration::reset_for_tests();
\WPBridge\Admin\SuiteIntegration::init();

$diag_collected = \Wenpai_Admin_UI::site_diagnostics_collect();
$diag_wpbridge  = null;
foreach ( $diag_collected as $entry ) {
	if ( 'wpbridge' === ( $entry['slug'] ?? '' ) ) {
		$diag_wpbridge = $entry;
		break;
	}
}
$assert( is_array( $diag_wpbridge ) && WPBRIDGE_VERSION === ( $diag_wpbridge['version'] ?? '' ), 'wenpai_site_diagnostics reports WPBridge version via Wenpai_Admin_UI::site_diagnostics_collect()' );
$assert( false === strpos( json_encode( $diag_wpbridge ), 'secret_token_should_never_leak_999' ), 'Site diagnostics never exposes auth tokens or secrets' );

$diag_v2 = apply_filters( 'wenpai_admin_ui_site_diagnostics', [] );
$assert( isset( $diag_v2['wpbridge'] ) && WPBRIDGE_VERSION === ( $diag_v2['wpbridge']['version'] ?? '' ), 'wenpai_admin_ui_site_diagnostics filter also reports WPBridge version and channel status' );

$svc = apply_filters( 'wpcy_service_status', [], [] );
$assert( isset( $svc['wporg'] ) && 'ok' === ( $svc['wporg']['state'] ?? '' ), 'wpcy_service_status populates wporg with live ok state' );
$assert( false !== strpos( (string) ( $svc['wporg']['action_url'] ?? '' ), 'page=wpbridge' ), 'wpcy_service_status action_url links directly to WPBridge admin page' );

// Degraded/failed health check reflects in wpcy_service_status
$GLOBALS['wpbridge_suite_transients']['wpbridge_health_wenpai-open'] = [ 'status' => 'failed' ];
$svc_bad = apply_filters( 'wpcy_service_status', [], [] );
$assert( 'bad' === ( $svc_bad['wporg']['state'] ?? '' ) && false !== strpos( (string) ( $svc_bad['wporg']['action_url'] ?? '' ), 'section=diagnostics' ), 'wpcy_service_status switches wporg to bad state with diagnostics link when sources fail' );
unset( $GLOBALS['wpbridge_suite_transients']['wpbridge_health_wenpai-open'] );

// 5. Help page renders cleanly via Wenpai_Admin_UI::help_page()
ob_start();
require $repo_root . '/templates/admin/tabs/help.php';
$help_html = (string) ob_get_clean();
$assert( false !== strpos( $help_html, 'wenpai-help-page' ) && false !== strpos( $help_html, '文派联属插件' ), 'Help tab renders Wenpai_Admin_UI::help_page() and affiliated_plugins()' );
$assert( false === strpos( $help_html, 'secret_token_should_never_leak_999' ), 'Help page diagnostics never leaks secrets' );

// 6. Track 1 White-Label alignment: DB WL flags, brand override, footer version, menu_label, icon_style, help_url.
$GLOBALS['wpbridge_suite_filters']['wenpai_plugin_display'][20][] = [
	'cb'   => static function ( array $defaults, string $slug ): array {
		if ( 'wpbridge' !== $slug ) {
			return $defaults;
		}
		$defaults['brand']        = '星云更新';
		$defaults['menu_label']   = '';
		$defaults['whitelabel']   = true;
		$defaults['hide_links']   = true;
		$defaults['help_url']     = 'https://agency.example.com/help';
		$defaults['icon_style']   = 'font';
		$defaults['logo_url']     = 'https://agency.example.com/logo.png';
		$defaults['hide_logo']    = false;
		return $defaults;
	},
	'args' => 2,
];

$wl_display = \WPBridge\Admin\SuiteIntegration::display();
$assert( true === $wl_display['whitelabel'] && true === $wl_display['hide_links'], 'White-label propagates whitelabel and hide_links flags' );
$assert( '' === $wl_display['homepage_url'] && '' === $wl_display['docs_url'] && '' === $wl_display['feedback_url'], 'White-label with hide_links=true clears default wpcy.com URLs' );
$assert( 'https://agency.example.com/help' === $wl_display['help_url'] && 'font' === $wl_display['icon_style'], 'White-label propagates custom help_url and icon_style' );

$wl_shell = \WPBridge\Admin\AdminPage::shell_args( 'overview' );
$assert( '星云更新 ' . WPBRIDGE_VERSION === ( $wl_shell['version'] ?? '' ), 'Footer version uses white-label brand instead of hardcoded WPBridge' );
$assert( 'https://agency.example.com/help' === ( $wl_shell['help_url'] ?? '' ), 'Topbar help_url honors custom agency help_url' );
$assert( false !== strpos( (string) ( $wl_shell['mark_html'] ?? '' ), 'https://agency.example.com/logo.png' ), 'Topbar mark_html renders custom white-label logo_url' );

\Wenpai_Admin_Menu::reset_for_tests();
$GLOBALS['wpbridge_suite_menus'] = [];
$admin->add_menu();
$assert( '更新' === ( $GLOBALS['wpbridge_suite_menus'][0]['label'] ?? '' ), 'White-label menu falls back to functional label 更新 instead of 云桥' );

$GLOBALS['wpbridge_suite_filters']['wenpai_plugin_display'] = [];
$GLOBALS['wpbridge_suite_filters']['wenpai_plugin_display'][20][] = [
	'cb'   => static function ( array $defaults, string $slug ): array {
		if ( 'wpbridge' !== $slug ) {
			return $defaults;
		}
		$defaults['whitelabel'] = true;
		$defaults['hide_links'] = false;
		$defaults['menu_label'] = '自定义更新';
		$defaults['hide_logo']  = true;
		return $defaults;
	},
	'args' => 2,
];
$wl_nolink = \WPBridge\Admin\SuiteIntegration::display();
$assert( true === $wl_nolink['whitelabel'] && false === $wl_nolink['hide_links'], 'Explicit hide_links=false is honored under white-label' );
$assert( '' === \WPBridge\Admin\AdminPage::resolve_mark_html( $wl_nolink ), 'hide_logo=true clears topbar mark_html' );

$default_mark = \WPBridge\Admin\AdminPage::resolve_mark_html( [ 'icon_style' => 'brand' ] );
$assert( false !== strpos( $default_mark, 'wpbridge-brand-mark-svg' ), 'default topbar resolve_mark_html renders bundled wpbridge-rounded.svg with brand class' );
$assert( false !== strpos( $default_mark, 'aria-hidden="true"' ) && false !== strpos( $default_mark, 'focusable="false"' ), 'default topbar brand mark SVG includes a11y attributes' );
$assert( false !== strpos( $default_mark, '#00A8E8' ) && false !== strpos( $default_mark, 'viewBox="0 0 64 64"' ), 'default topbar brand mark SVG contains WPBridge rounded vector artwork' );
$font_mark = \WPBridge\Admin\AdminPage::resolve_mark_html( [ 'icon_style' => 'font' ] );
$assert( \Wenpai_Admin_Icons::svg( 'cloud' ) === $font_mark && false === strpos( $font_mark, 'wpbridge-brand-mark-svg' ), 'icon_style=font keeps monochrome kit cloud icon' );
$logo_mark = \WPBridge\Admin\AdminPage::resolve_mark_html( [ 'whitelabel' => true, 'logo_url' => 'https://agency.example.com/logo.svg', 'brand' => '代理商云桥' ] );
$assert( false !== strpos( $logo_mark, 'https://agency.example.com/logo.svg' ), 'white-label logo_url renders custom img tag' );

\Wenpai_Admin_Menu::reset_for_tests();
$GLOBALS['wpbridge_suite_menus'] = [];
$admin->add_menu();
$assert( '自定义更新' === ( $GLOBALS['wpbridge_suite_menus'][0]['label'] ?? '' ), 'Custom menu_label is honored in add_menu()' );
$GLOBALS['wpbridge_suite_filters']['wenpai_plugin_display'] = [];

// 7. Track 2: wenpai-marketplace preset availability + wpcy_provider_credentials read-only fallback.
$market_preset = \WPBridge\Commercial\Vendors\PresetRegistry::get_preset( 'wenpai-marketplace' );
$assert(
	is_array( $market_preset )
	&& 'available' === ( $market_preset['status'] ?? '' )
	&& 'https://wenpai.net' === ( $market_preset['api_url'] ?? '' ),
	'PresetRegistry exposes wenpai-marketplace as available at https://wenpai.net'
);

$GLOBALS['wpbridge_suite_options'][ 'wpbridge_settings' ] = [ 'vendors' => [] ];
$GLOBALS['wpbridge_suite_filters']['wpcy_provider_credentials'][10][] = [
	'cb'   => static function ( $creds, string $id ) {
		if ( 'weixiaoduo-mall' !== $id ) {
			return $creds;
		}
		return [
			'source'       => 'wp-china-yes',
			'id'           => 'weixiaoduo-mall',
			'api_url'      => 'https://mall.weixiaoduo.com',
			'email_masked' => 'u***@example.com',
			'license_key'  => 'wc_am_inherited_key_123',
			'instance'     => 'inst-uuid-from-wpcy',
		];
	},
	'args' => 2,
];
$vm_inherited    = new \WPBridge\Commercial\Vendors\VendorManager( new \WPBridge\Core\Settings() );
$inherited_wxd   = $vm_inherited->get_vendor( 'weixiaoduo-mall' );
$assert( null !== $inherited_wxd && 'https://mall.weixiaoduo.com' === ( $inherited_wxd->get_info()['url'] ?? '' ), 'VendorManager inherits wpcy_provider_credentials read-only when local vendor is unset' );
$assert( empty( ( new \WPBridge\Core\Settings() )->get( 'vendors', [] ) ), 'Inherited vendor credentials are read-only and never persisted into wpbridge_settings' );
$GLOBALS['wpbridge_suite_filters']['wpcy_provider_credentials'] = [];

echo sprintf( "Suite integration assertions: %d failed.\n", $failures );
exit( $failures > 0 ? 1 : 0 );
