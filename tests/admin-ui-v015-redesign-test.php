<?php
/**
 * WPBridge v1.4.0 架构大扫除与 wenpai-admin-ui v0.15.0 全量重构验收测试（无数据库依赖）。
 *
 * 覆盖：
 * 1. Hub-Spoke / Bridge API / 会员分级（SubscriptionManager）全量清除与 <=500L 文件预算
 * 2. PresetRegistry 白标过滤器 wpbridge_preset_sources 与零 subscription_vendor / custom-bridge-api
 * 3. JsonMallVendor 标准 JSON 商城目录解析与 VendorManager 协议支持
 * 4. 4+1 标签页（overview / sources / projects / settings / help）+ source-editor + 旧标签兼容渲染
 * 5. 零 form-table、零内联 style=""、零会员升级墙/四栏定价表
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = dirname( __DIR__ );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'wpbridge-v015-redesign-test-auth-key' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'wpbridge-v015-redesign-test-secure-key' );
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

$GLOBALS['v15_filters'] = [];
$GLOBALS['v15_options'] = [
	'wpbridge_settings' => [
		'signature_verification' => true,
		'backup_enabled'         => true,
		'cache_ttl'              => 43200,
		'request_timeout'        => 10,
		'debug_mode'             => false,
		'vendors'                => [
			'weixiaoduo-mall' => [
				'name'          => '薇晓朵商城',
				'type'          => 'wc_am',
				'auth_mode'     => 'wc_am',
				'api_url'       => 'https://mall.weixiaoduo.com',
				'email'         => 'buyer@wenpai.net',
				'enabled'       => true,
				'is_preset'     => true,
				'product_count' => 6,
			],
		],
	],
];

function add_filter( string $tag, $cb, int $prio = 10, int $args = 1 ): bool {
	$GLOBALS['v15_filters'][ $tag ][ $prio ][] = [ 'cb' => $cb, 'args' => $args ];
	return true;
}
function remove_all_filters( string $tag ): void {
	unset( $GLOBALS['v15_filters'][ $tag ] );
}
function add_action( string $tag, $cb, int $prio = 10, int $args = 1 ): bool {
	return add_filter( $tag, $cb, $prio, $args );
}
function apply_filters( string $tag, $value, ...$extra ) {
	if ( empty( $GLOBALS['v15_filters'][ $tag ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['v15_filters'][ $tag ] );
	foreach ( $GLOBALS['v15_filters'][ $tag ] as $list ) {
		foreach ( $list as $item ) {
			$call  = array_slice( array_merge( [ $value ], $extra ), 0, max( 1, (int) $item['args'] ) );
			$value = call_user_func_array( $item['cb'], $call );
		}
	}
	return $value;
}
function __( $t, $d = '' ) { unset( $d ); return (string) $t; }
function wp_using_ext_object_cache() { return false; }
function esc_html__( $t, $d = '' ) { unset( $d ); return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $t, $d = '' ) { unset( $d ); return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( $t, $d = '' ): void { echo esc_html__( $t, $d ); }
function esc_attr_e( $t, $d = '' ): void { echo esc_attr__( $t, $d ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $u ) { return (string) $u; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_html_class( $c ) { return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $c ); }
function sanitize_title( $s ) { return strtolower( trim( preg_replace( '/[^a-z0-9-]+/i', '-', (string) $s ), '-' ) ); }
function wp_unslash( $v ) { return $v; }
function wp_parse_args( $a, $d = [] ) { return array_merge( (array) $d, (array) $a ); }
function wp_parse_url( string $u, int $c = -1 ) { return parse_url( $u, $c ); }
function wp_kses( $h, $a ) { unset( $a ); return (string) $h; }
function wp_kses_allowed_html( $c = '' ): array { unset( $c ); return []; }
function selected( $a, $b = true, bool $echo = true ): string {
	$r = (string) $a === (string) $b ? ' selected="selected"' : '';
	if ( $echo ) { echo $r; }
	return $r;
}
function checked( $a, $b = true, bool $echo = true ): string {
	$r = (bool) $a === (bool) $b ? ' checked="checked"' : '';
	if ( $echo ) { echo $r; }
	return $r;
}
function disabled( $a, $b = true, bool $echo = true ): string {
	$r = (bool) $a === (bool) $b ? ' disabled="disabled"' : '';
	if ( $echo ) { echo $r; }
	return $r;
}
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ): string {
	unset( $action, $referer );
	$h = '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="test_nonce" />';
	if ( $echo ) { echo $h; }
	return $h;
}
function settings_errors( $setting = '' ): void { unset( $setting ); }
function get_option( string $k, $d = false ) { return $GLOBALS['v15_options'][ $k ] ?? $d; }
function update_option( string $k, $v, $a = null ): bool { unset( $a ); $GLOBALS['v15_options'][ $k ] = $v; return true; }
function delete_option( string $k ): bool { unset( $GLOBALS['v15_options'][ $k ] ); return true; }
function get_transient( string $k ) { unset( $k ); return false; }
function set_transient( string $k, $v, int $t = 0 ): bool { unset( $k, $v, $t ); return true; }
function delete_transient( string $k ): bool { unset( $k ); return true; }
function is_multisite(): bool { return false; }
function is_network_admin(): bool { return false; }
function current_time( string $t = 'mysql' ): string { return 'mysql' === $t ? '2026-12-21 15:00:00' : (string) time(); }
function get_bloginfo( string $s = '' ): string { return 'version' === $s ? '6.8' : 'WPBridge'; }
function admin_url( string $p = '' ): string { return 'https://site.test/wp-admin/' . ltrim( $p, '/' ); }
function add_query_arg( $a, string $u = '' ): string {
	return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . http_build_query( (array) $a );
}
function get_plugins(): array {
	return [
		'wpbridge/wpbridge.php'       => [ 'Name' => 'WPBridge', 'Version' => '1.4.0' ],
		'wpmind/wpmind.php'           => [ 'Name' => 'WPMind', 'Version' => '2.1.0' ],
		'weixiaoduo-pro/pro-pack.php' => [ 'Name' => 'Weixiaoduo Commerce Pack', 'Version' => '3.2.1' ],
	];
}
function wp_get_themes(): array {
	$mk = static fn( string $n, string $v ) => new class( $n, $v ) {
		private string $n;
		private string $v;
		public function __construct( string $n, string $v ) { $this->n = $n; $this->v = $v; }
		public function get( string $k ): string { return 'Name' === $k ? $this->n : $this->v; }
	};
	return [
		'twentytwentyfive' => $mk( 'Twenty Twenty-Five', '1.2' ),
		'wenpai-docs'      => $mk( 'WenPai Docs Theme', '2.0.4' ),
	];
}

require_once $repo_root . '/includes/Core/Loader.php';
require_once $repo_root . '/lib/wenpai-admin-ui/php/load.php';
wenpai_admin_ui_boot();
wenpai_admin_ui_complete();

$failures = 0;
$assert   = static function ( bool $cond, string $msg ) use ( &$failures ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

// 1. Purged files & <= 500 line budget across includes/, templates/, assets/
$purged = [
	'includes/HubSpoke',
	'includes/UpdateSource/Handlers/HubSpokeHandler.php',
	'includes/Commercial/Vendors/BridgeApiVendor.php',
	'includes/Commercial/SubscriptionManager.php',
	'includes/API/ApiKeyManager.php',
	'templates/admin/tabs/api.php',
	'templates/admin/tabs/vendors.php',
	'assets/css/variables.css',
	'assets/css/vendors.css',
];
foreach ( $purged as $rel ) {
	$assert( ! file_exists( $repo_root . '/' . $rel ), 'Purged obsolete artifact: ' . $rel );
}

$refactored_files = [
	'wpbridge.php',
	'uninstall.php',
	'includes/Core/Settings.php',
	'includes/Core/ConfigManager.php',
	'includes/Core/SourceRegistry.php',
	'includes/Core/SiteHealth.php',
	'includes/Core/Plugin.php',
	'includes/Security/Encryption.php',
	'includes/UpdateSource/SourceType.php',
	'includes/UpdateSource/SourceManager.php',
	'includes/UpdateSource/SourceResolver.php',
	'includes/UpdateSource/SourceModel.php',
	'includes/Commercial/UpdateAuthorizationClient.php',
	'includes/Commercial/Vendors/PresetRegistry.php',
	'includes/Commercial/Vendors/JsonMallVendor.php',
	'includes/Commercial/Vendors/VendorManager.php',
	'includes/Commercial/BridgeManager.php',
	'includes/API/RestController.php',
	'includes/CLI/BridgeCommand.php',
	'includes/Admin/SuiteIntegration.php',
	'includes/Admin/AdminPage.php',
	'includes/Admin/ViewData.php',
	'includes/Admin/SourceAjaxController.php',
	'includes/Admin/ProjectAjaxController.php',
	'includes/Admin/VendorPackageInstaller.php',
	'includes/Admin/VendorAdmin.php',
	'templates/admin/main.php',
	'templates/admin/source-editor.php',
	'templates/admin/partials/source-drawers.php',
	'templates/admin/tabs/overview.php',
	'templates/admin/tabs/sources.php',
	'templates/admin/tabs/projects.php',
	'templates/admin/tabs/settings.php',
	'templates/admin/tabs/help.php',
	'assets/css/admin.css',
	'assets/js/admin.js',
];
$over_budget = [];
foreach ( $refactored_files as $rel ) {
	$fp    = $repo_root . '/' . $rel;
	$lines = is_file( $fp ) ? count( explode( "\n", rtrim( (string) file_get_contents( $fp ), "\n" ) ) ) : 9999;
	if ( $lines > 500 ) {
		$over_budget[] = $rel . ':' . $lines;
	}
}
$assert( [] === $over_budget, 'Every created and refactored file is <= 500 lines' . ( $over_budget ? ' (' . implode( ', ', $over_budget ) . ')' : '' ) );

// 2. PresetRegistry filter & subscription decoupling
$presets = \WPBridge\Commercial\Vendors\PresetRegistry::get_presets();
$assert( isset( $presets['weixiaoduo-mall'], $presets['wenpai-marketplace'] ) && ! isset( $presets['custom-bridge-api'] ), 'PresetRegistry keeps weixiaoduo-mall & wenpai-marketplace and drops custom-bridge-api' );
$assert( ! isset( $presets['weixiaoduo-mall']['subscription_vendor'] ), 'PresetRegistry drops subscription_vendor paywall flag' );

add_filter( 'wpbridge_preset_sources', static fn( array $p ): array => array_diff_key( $p, [ 'weixiaoduo-mall' => true ] ) );
$filtered_presets = \WPBridge\Commercial\Vendors\PresetRegistry::get_presets();
$assert( ! isset( $filtered_presets['weixiaoduo-mall'] ), 'wpbridge_preset_sources filter supports white-label preset hiding/replacement' );
remove_all_filters( 'wpbridge_preset_sources' );

// 3. JsonMallVendor instantiation via VendorManager
$json_vendor = new \WPBridge\Commercial\Vendors\JsonMallVendor(
	'test-json-mall',
	'Test JSON Mall',
	[ 'api_url' => 'https://updates.wenpai.net', 'api_key' => 'tok_123', 'enabled' => true ]
);
$assert( 'json_mall' === ( $json_vendor->get_info()['api_type'] ?? '' ), 'JsonMallVendor exposes json_mall vendor protocol' );

// 4. Render all 4+1 tabs, legacy diagnostics route, and source-editor
$render_main = static function ( array $get ): string {
	$_GET = $get;
	ob_start();
	include WPBRIDGE_PATH . 'templates/admin/main.php';
	return (string) ob_get_clean();
};

$pages = [
	'overview'    => $render_main( [ 'tab' => 'overview' ] ),
	'sources'     => $render_main( [ 'tab' => 'sources' ] ),
	'projects'    => $render_main( [ 'tab' => 'projects' ] ),
	'settings'    => $render_main( [ 'tab' => 'settings' ] ),
	'help'        => $render_main( [ 'tab' => 'help' ] ),
	'diagnostics' => $render_main( [ 'tab' => 'diagnostics' ] ),
];

$_GET   = [ 'action' => 'edit', 'source' => 'wenpai-open' ];
$source = ( new \WPBridge\UpdateSource\SourceManager( new \WPBridge\Core\Settings() ) )->get( 'wenpai-open' );
$types  = \WPBridge\UpdateSource\SourceType::get_labels();
ob_start();
include WPBRIDGE_PATH . 'templates/admin/source-editor.php';
$pages['editor'] = (string) ob_get_clean();

$assert( false !== strpos( $pages['overview'], '全站扩展来源分布' ) && false !== strpos( $pages['overview'], '解析路由优先级' ) && false !== strpos( $pages['overview'], '更新队列与安全快照' ) && false !== strpos( $pages['overview'], 'wpbridge-wpbee-slot' ) && false !== strpos( $pages['overview'], 'https://wpbee.com' ) && false === strpos( $pages['overview'], 'wenpai-quick-bar' ), 'Overview tab renders native supply distribution, resolution pipeline, rollback snapshots & WPBee contextual slot' );
add_filter( 'wpbridge_is_wpbee_active', static fn(): bool => true );
$overview_with_wpbee = $render_main( [ 'tab' => 'overview' ] );
$projects_with_wpbee = $render_main( [ 'tab' => 'projects' ] );
remove_all_filters( 'wpbridge_is_wpbee_active' );
$assert(
	false !== strpos( $overview_with_wpbee, '打开小蜜蜂' )
	&& false !== strpos( $overview_with_wpbee, '已联动' )
	&& false !== strpos( $projects_with_wpbee, '打开小蜜蜂' )
	&& false === strpos( $overview_with_wpbee, 'https://wpbee.com' ),
	'Overview & Projects WPBee slots switch cleanly to live linkage state when WPBee is active'
);
$assert( false === strpos( $pages['overview'], '快速开始' ) && false === strpos( $pages['overview'], '常用操作' ), 'Overview tab eliminates quick-start and common-actions clutter' );
$assert(
	false !== strpos( $pages['sources'], '授权商业商城' )
	&& false !== strpos( $pages['sources'], '开源主备路由通道' )
	&& false !== strpos( $pages['sources'], '薇晓朵商城' )
	&& false !== strpos( $pages['sources'], 'weixiaoduo-logo.svg' )
	&& false !== strpos( $pages['sources'], 'wenpai-logo.svg' )
	&& false !== strpos( $pages['sources'], 'FAIR 联邦源' )
	&& false !== strpos( $pages['sources'], 'data-wenpai-unlock-state="locked"' )
	&& false !== strpos( $pages['sources'], '启用文派叶子后解锁' )
	&& false !== strpos( $pages['sources'], 'disabled="disabled"' )
	&& false === strpos( $pages['sources'], 'ArkPress' )
	&& false === strpos( $pages['sources'], '添加其他商城' )
	&& false === strpos( $pages['sources'], '私有仓库与自定义源' )
	&& false !== strpos( $pages['sources'], '核心必选' ),
	'Sources tab renders wordmark SVGs, WPCY-gated disabled FAIR switch, no ArkPress/add-mall/custom-sources clutter'
);
add_filter( 'wpbridge_is_wpcy_active', static fn(): bool => true );
$sources_with_wpcy = $render_main( [ 'tab' => 'sources' ] );
remove_all_filters( 'wpbridge_is_wpcy_active' );
$assert(
	false === strpos( $sources_with_wpcy, 'data-wenpai-unlock-state="locked"' ) && false === strpos( $sources_with_wpcy, 'disabled="disabled"' ),
	'Sources tab unlocks FAIR toggle and hides locked gate when WPCY is active'
);
$assert(
	false !== strpos( $pages['projects'], 'data-wenpai-tabs="projects"' )
	&& false !== strpos( $pages['projects'], 'wpbridge-batch-bar' )
	&& false !== strpos( $pages['projects'], 'wpbridge-item-drawer' )
	&& false !== strpos( $pages['projects'], '锁定当前版本' )
	&& false === strpos( $pages['projects'], '专属直连源' )
	&& false === strpos( $pages['projects'], '菲码源库' )
	&& false !== strpos( $pages['projects'], 'data-wpbridge-ext-search' ),
	'Projects tab renders segmented tabs, batch routing bar, simplified 2-col drawer (lock/rollback only) & live search'
);
$assert(
	false !== strpos( $pages['settings'], '文派核心更新通道' )
	&& false === strpos( $pages['settings'], 'wpbridge_updates' )
	&& false === strpos( $pages['settings'], 'allow_custom_sources' )
	&& false !== strpos( $pages['settings'], '常规与安全' )
	&& false !== strpos( $pages['settings'], '快照与迁移' ),
	'Settings tab renders clean subnav, Tier 0 core channel & no custom-sources toggle clutter'
);
$assert( false !== strpos( $pages['diagnostics'], 'wpbridge-diagnostics-panel' ) && false !== strpos( $pages['diagnostics'], '连通性自检与调试日志' ), 'Legacy ?tab=diagnostics routes cleanly to Settings diagnostics section' );
$assert( false !== strpos( $pages['help'], 'wenpai-help-page' ) && false !== strpos( $pages['help'], '文派联属插件' ), 'Help tab renders help_page() and affiliated_plugins()' );
$site_summary = \WPBridge\Admin\SuiteIntegration::filter_site_summary( [] );
$assert( isset( $site_summary['locked_count'], $site_summary['backup_count'], $site_summary['wpcy_active'] ), 'SuiteIntegration exposes wpbridge_site_summary for WPBee fleet linkage' );
$assert( false !== strpos( $pages['editor'], 'wenpai-subhead' ) && false !== strpos( $pages['editor'], '返回更新源列表' ), 'Source editor renders Wenpai_Admin_Shell::subpage_head' );

foreach ( $pages as $pname => $html ) {
	$assert( false === strpos( $html, 'form-table' ), "Rendered {$pname} has zero legacy form-table" );
	$assert( false === strpos( $html, 'wpbridge-pro' ) && false === strpos( $html, '升级 Pro' ), "Rendered {$pname} has zero Pro paywall/upsell" );
	$assert( false === strpos( $html, 'API License Key' ) && false === strpos( $html, '前往薇晓朵商城' ), "Rendered {$pname} has zero mixed English key labels or external mall banner links" );
	$assert( 0 === preg_match( '/\bstyle\s*=/i', $html ), "Rendered {$pname} has zero inline style attributes" );
}

// Emit static HTML previews in /tmp for optional Warm-CDP visual layout audit when WPBRIDGE_DUMP_AUDIT_HTML=1.
if ( '1' === getenv( 'WPBRIDGE_DUMP_AUDIT_HTML' ) ) {
	foreach ( [ 'overview', 'sources', 'projects', 'settings', 'help', 'editor' ] as $slug ) {
		$doc = "<!doctype html><html lang=\"zh-CN\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
			. '<title>WPBridge ' . $slug . '</title>'
			. '<link rel="stylesheet" href="file://' . $repo_root . '/lib/wenpai-admin-ui/css/wenpai-tokens.css">'
			. '<link rel="stylesheet" href="file://' . $repo_root . '/lib/wenpai-admin-ui/css/wenpai-admin.css">'
			. '<link rel="stylesheet" href="file://' . $repo_root . '/assets/css/admin.css">'
			. '</head><body class="wp-admin wpbridge-admin">' . $pages[ $slug ]
			. '<script src="file://' . $repo_root . '/lib/wenpai-admin-ui/js/wenpai-admin.js"></script>'
			. '<script src="file://' . $repo_root . '/assets/js/admin.js"></script>'
			. '</body></html>';
		file_put_contents( '/tmp/wpbridge-v140-' . $slug . '.html', $doc );
	}
}

echo sprintf( "Admin UI v0.15.0 redesign assertions: %d failed.\n", $failures );
exit( $failures > 0 ? 1 : 0 );
