<?php
/**
 * R1 Surgical P0/P1 Audit Remediation Regression Test Suite for WPBridge.
 *
 * Covers WPB-P0-01..05 and all R1 P1 fixes offline with zero DB/network dependencies.
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = dirname( __DIR__ );

define( 'ABSPATH', $repo_root . '/' );
define( 'WP_DEBUG', true );
define( 'WPBRIDGE_ENCRYPTION_KEY', 'wpbridge-r1-dedicated-encryption-key-0123456789' );
define( 'AUTH_KEY', 'wpbridge-r1-auth-key' );
define( 'SECURE_AUTH_KEY', 'wpbridge-r1-secure-key' );
define( 'WPBRIDGE_VERSION', '1.4.0' );
define( 'WPBRIDGE_FILE', $repo_root . '/wpbridge.php' );
define( 'WPBRIDGE_PATH', $repo_root . '/' );
define( 'WPBRIDGE_URL', 'https://site.test/wp-content/plugins/wpbridge/' );
define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );
define( 'WPBRIDGE_TESTING', true );
define( 'WENPAI_CORE_UNIT_TEST', true );

$GLOBALS['r1_filters']      = [];
$GLOBALS['r1_actions']      = [];
$GLOBALS['r1_doing_wrong']  = [];
$GLOBALS['r1_redirects']    = [];
$GLOBALS['r1_options']      = [
	'wpbridge_encryption_key' => 'legacy-db-option-key',
	'wpbridge_logs'           => [
		[ 'time' => '2026-12-26 10:00:00', 'level' => 'info', 'message' => '检查完成' ],
		[ 'time' => '2026-12-26 10:01:00', 'level' => 'warning', 'message' => '响应偏慢' ],
		[ 'time' => '2026-12-26 10:02:00', 'level' => 'error', 'message' => '连接超时' ],
	],
	'wpbridge_settings'       => [
		'signature_verification' => true,
		'backup_enabled'         => true,
		'cache_ttl'              => 43200,
		'request_timeout'        => 10,
		'debug_mode'             => false,
		'vendors'                => [
			'weixiaoduo-mall' => [
				'name'          => '薇晓朵商城',
				'type'          => 'wc_am',
				'api_url'       => 'https://mall.weixiaoduo.com',
				'email'         => 'buyer@site.test',
				'enabled'       => true,
				'product_count' => 15,
			],
			'paused-mall'     => [
				'name'          => '已停用商城',
				'type'          => 'wc_am',
				'api_url'       => 'https://paused.test',
				'enabled'       => false,
				'product_count' => 3,
			],
		],
	],
	'wpbridge_sources'        => [
		[
			'id'        => 'wenpai-open',
			'name'      => '文派开源更新源',
			'type'      => 'json',
			'api_url'   => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
			'enabled'   => true,
			'priority'  => 10,
			'is_preset' => true,
		],
		[
			'id'        => 'custom-gh-1',
			'name'      => '私有插件仓',
			'type'      => 'github',
			'api_url'   => 'https://github.com/acme/private-plugin',
			'slug'      => 'private-plugin',
			'enabled'   => true,
			'priority'  => 40,
			'is_preset' => false,
		],
	],
	'wpbridge_source_registry' => [
		[
			'source_key' => 'vendor_weixiaoduo-mall',
			'name'       => '薇晓朵商城',
			'type'       => 'vendor',
			'enabled'    => true,
		],
		[
			'source_key' => 'vendor_paused-mall',
			'name'       => '已停用商城',
			'type'       => 'vendor',
			'enabled'    => false,
		],
	],
	'wpbridge_backups'        => [
		'plugin:demo/demo.php' => [
			[
				'id'         => 'bk-1',
				'version'    => '1.0.0',
				'size'       => 2048,
				'created_at' => '2026-12-26 09:00:00',
			],
		],
	],
];

$catalog_items = [];
for ( $i = 1; $i <= 15; $i++ ) {
	$catalog_items[] = [
		'slug'    => 'pro-addon-' . $i,
		'name'    => '商业扩展 #' . $i,
		'version' => '1.0.' . $i,
	];
}
$GLOBALS['r1_transients']      = [ 'wpbridge_vendor_products_weixiaoduo-mall' => $catalog_items ];
$GLOBALS['r1_site_transients'] = [
	'update_themes' => (object) [
		'response' => [
			'twentytwentyfive' => (object) [ 'new_version' => '1.9.0' ],
		],
	],
];

function _doing_it_wrong( $fn, $msg, $ver = '' ): void {
	$GLOBALS['r1_doing_wrong'][] = "{$fn}: {$msg} ({$ver})";
}
function add_filter( string $tag, $cb, int $prio = 10, int $args = 1 ): bool {
	$GLOBALS['r1_filters'][ $tag ][ $prio ][] = [ 'cb' => $cb, 'args' => $args ];
	return true;
}
function add_action( string $tag, $cb, int $prio = 10, int $args = 1 ): bool {
	$GLOBALS['r1_actions'][ $tag ][] = $cb;
	return add_filter( $tag, $cb, $prio, $args );
}
function remove_all_filters( string $tag ): void { unset( $GLOBALS['r1_filters'][ $tag ] ); }
function has_filter( string $tag, $cb = false ) { unset( $cb ); return ! empty( $GLOBALS['r1_filters'][ $tag ] ); }
function apply_filters( string $tag, $value, ...$extra ) {
	if ( empty( $GLOBALS['r1_filters'][ $tag ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['r1_filters'][ $tag ] );
	foreach ( $GLOBALS['r1_filters'][ $tag ] as $list ) {
		foreach ( $list as $item ) {
			$value = call_user_func_array( $item['cb'], array_slice( array_merge( [ $value ], $extra ), 0, max( 1, (int) $item['args'] ) ) );
		}
	}
	return $value;
}
function __( $t, $d = '' ) { unset( $d ); return (string) $t; }
function esc_html__( $t, $d = '' ) { unset( $d ); return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $t, $d = '' ) { unset( $d ); return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( $t, $d = '' ): void { echo esc_html__( $t, $d ); }
function esc_attr_e( $t, $d = '' ): void { echo esc_attr__( $t, $d ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $u ) { return (string) $u; }
function sanitize_key( $k ) { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_html_class( $c ) { return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $c ); }
function sanitize_title( $s ) { return strtolower( trim( (string) preg_replace( '/[^a-z0-9-]+/i', '-', (string) $s ), '-' ) ); }
function wp_unslash( $v ) { return $v; }
function wp_parse_args( $a, $d = [] ) { return array_merge( (array) $d, (array) $a ); }
function wp_parse_url( string $u, int $c = -1 ) { return parse_url( $u, $c ); }
function wp_kses( $h, $a ) { unset( $a ); return (string) $h; }
function wp_kses_post( $h ) { return (string) $h; }
function wp_kses_allowed_html( $c = '' ): array { unset( $c ); return []; }
function wp_strip_all_tags( $s ): string { return trim( strip_tags( (string) $s ) ); }
function wp_json_encode( $d ) { return json_encode( $d ); }
function selected( $a, $b = true, bool $echo = true ): string { $r = (string) $a === (string) $b ? ' selected="selected"' : ''; if ( $echo ) { echo $r; } return $r; }
function checked( $a, $b = true, bool $echo = true ): string { $r = (bool) $a === (bool) $b ? ' checked="checked"' : ''; if ( $echo ) { echo $r; } return $r; }
function disabled( $a, $b = true, bool $echo = true ): string { $r = (bool) $a === (bool) $b ? ' disabled="disabled"' : ''; if ( $echo ) { echo $r; } return $r; }
function wp_nonce_field( $a = -1, $n = '_wpnonce', $r = true, $e = true ): string { unset( $a, $r ); $h = '<input type="hidden" name="' . esc_attr( (string) $n ) . '" value="n" />'; if ( $e ) { echo $h; } return $h; }
function settings_errors( $s = '' ): void { unset( $s ); }
function get_option( string $k, $d = false ) { return $GLOBALS['r1_options'][ $k ] ?? $d; }
function update_option( string $k, $v, $a = null ): bool { unset( $a ); $GLOBALS['r1_options'][ $k ] = $v; return true; }
function delete_option( string $k ): bool { unset( $GLOBALS['r1_options'][ $k ] ); return true; }
function get_site_option( string $k, $d = false ) { return $d; }
function get_transient( string $k ) { return $GLOBALS['r1_transients'][ $k ] ?? false; }
function get_site_transient( string $k ) { return $GLOBALS['r1_site_transients'][ $k ] ?? false; }
function is_admin(): bool { return true; }
function is_multisite(): bool { return false; }
function is_network_admin(): bool { return false; }
function current_user_can( string $c ): bool { unset( $c ); return true; }
function current_time( string $t = 'mysql' ): string { return 'mysql' === $t ? '2026-12-26 12:00:00' : (string) time(); }
function get_bloginfo( string $s = '' ): string { return 'version' === $s ? '6.8' : 'Site'; }
function admin_url( string $p = '' ): string { return 'https://site.test/wp-admin/' . ltrim( $p, '/' ); }
function network_admin_url( string $p = '' ): string { return 'https://site.test/wp-admin/network/' . ltrim( $p, '/' ); }
function add_query_arg( $a, string $u = '' ): string { return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . http_build_query( (array) $a ); }
function wp_safe_redirect( string $u ): bool { $GLOBALS['r1_redirects'][] = $u; return true; }
function size_format( $b ): string { return (int) $b . ' B'; }
function human_time_diff( int $a, int $b ): string { return ( $b - $a ) . 's'; }
function get_plugin_data( $f, $m = false, $t = false ): array { unset( $f, $m, $t ); return [ 'Version' => WPBRIDGE_VERSION ]; }
function get_plugins(): array {
	return [
		'demo/demo.php' => [ 'Name' => 'Demo Plugin', 'Version' => '1.0.0', 'UpdateURI' => 'https://updates.wenpai.net' ],
	];
}
function wp_get_themes(): array {
	return [
		'twentytwentyfive' => new class() {
			public function get( string $k ): string { return 'Name' === $k ? 'Twenty Twenty-Five' : ( 'Version' === $k ? '1.2.0' : '' ); }
			public function get_screenshot(): string { return ''; }
		},
	];
}

require_once $repo_root . '/includes/Core/Loader.php';
require_once $repo_root . '/lib/wenpai-admin-ui/php/load.php';
require_once $repo_root . '/lib/wenpai-admin-ui/core/load.php';
wenpai_admin_ui_boot();
wenpai_admin_ui_complete();
if ( function_exists( 'wenpai_plugin_core_boot' ) ) {
	wenpai_plugin_core_boot();
}

$failures = 0;
$assert   = static function ( bool $cond, string $msg ) use ( &$failures ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

// [WPB-P0-02] wpbridge.php top-level loads both php/load.php and core/load.php before plugins_loaded.
$main_php = (string) file_get_contents( $repo_root . '/wpbridge.php' );
$assert(
	false !== strpos( $main_php, "lib/wenpai-admin-ui/php/load.php" )
	&& false !== strpos( $main_php, "lib/wenpai-admin-ui/core/load.php" )
	&& strpos( $main_php, "lib/wenpai-admin-ui/core/load.php" ) < strpos( $main_php, "add_action( 'plugins_loaded'" ),
	'WPB-P0-02: wpbridge.php requires core/load.php at top-level before plugins_loaded'
);

// [WPB-P0-01] No stale dashicons in PresetRegistry + zero _doing_it_wrong when rendering overview (with pending theme update) & MultisiteUI.
$presets = \WPBridge\Commercial\Vendors\PresetRegistry::get_presets();
foreach ( $presets as $pid => $p ) {
	$assert( false === strpos( (string) ( $p['icon'] ?? '' ), 'dashicons-' ), "WPB-P0-01: PresetRegistry[{$pid}] has no dashicons-* key" );
}
$GLOBALS['r1_doing_wrong'] = [];
$render_tab = static function ( string $tab ) use ( $repo_root ): string {
	$_GET = [ 'tab' => $tab ];
	ob_start();
	require $repo_root . '/templates/admin/main.php';
	return (string) ob_get_clean();
};
$ov_html  = $render_tab( 'overview' );
$src_html = $render_tab( 'sources' );
$prj_html = $render_tab( 'projects' );
$_GET     = [ 'tab' => 'settings', 'section' => 'backup' ];
ob_start();
require $repo_root . '/templates/admin/main.php';
$set_bkp_html = (string) ob_get_clean();
$help_html    = $render_tab( 'help' );
ob_start();
( new \WPBridge\Admin\MultisiteUI() )->render_network_page();
$ms_html = (string) ob_get_clean();

$assert( [] === $GLOBALS['r1_doing_wrong'], 'WPB-P0-01: Zero _doing_it_wrong() icon errors across overview (with theme update), sources, projects, settings, help, and MultisiteUI (' . implode( '; ', $GLOBALS['r1_doing_wrong'] ) . ')' );

// [WPB-P0-03] Custom update sources accessible: action=add renders source-editor without redirect + sources.php shows custom source disclosure.
$admin_page               = new \WPBridge\Admin\AdminPage( new \WPBridge\Core\Settings() );
$GLOBALS['r1_redirects']  = [];
$_GET                     = [ 'page' => 'wpbridge', 'tab' => 'sources', 'action' => 'add' ];
ob_start();
$admin_page->render_page();
$add_html = (string) ob_get_clean();
$assert( [] === $GLOBALS['r1_redirects'] && false !== strpos( $add_html, '新建更新源' ), 'WPB-P0-03: action=add renders source-editor.php directly without redirecting away' );
$assert(
	false !== strpos( $src_html, 'id="wpbridge-custom-sources"' )
	&& false !== strpos( $src_html, '私有插件仓' )
	&& false !== strpos( $src_html, '添加自定义源' )
	&& false !== strpos( $src_html, 'action=add' )
	&& false !== strpos( $src_html, 'data-wpbridge-action="delete-source"' ),
	'WPB-P0-03: sources.php renders collapsible custom sources section with existing custom source actions and add entry'
);

// [WPB-P0-05] No custom requestConfirm() focusing danger button; destructive buttons use kit data-wenpai-confirm.
$admin_js = (string) file_get_contents( $repo_root . '/assets/js/admin.js' );
$assert( false === strpos( $admin_js, 'requestConfirm' ) && false === strpos( $admin_js, 'okBtn.focus' ), 'WPB-P0-05: admin.js removes dangerous requestConfirm() and okBtn.focus()' );
$assert( false !== strpos( $ov_html, 'data-wenpai-confirm=' ) && false !== strpos( $ov_html, 'data-wenpai-confirm-danger="1"' ), 'WPB-P0-05: overview rollback button uses kit data-wenpai-confirm danger dialog' );
$assert( false !== strpos( $src_html, 'data-wenpai-confirm=' ) && false !== strpos( $set_bkp_html, 'data-wenpai-confirm=' ), 'WPB-P0-05: sources and settings destructive buttons use kit data-wenpai-confirm' );

// [WPB-P1] Commercial catalog > 12 items not truncated; Unicode -> arrow; WPBee honest label; settings import copy; log badges; active counts; no duplicate empty-state check button.
$assert( false !== strpos( $src_html, '商业扩展 #15' ) && false !== strpos( $src_html, 'data-wpbridge-catalog-search' ) && false !== strpos( $src_html, 'data-wpbridge-catalog-toggle' ), 'P1: sources.php renders all 15 commercial catalog items with search & expand toggle' );
$assert( false !== strpos( $ov_html, '1.2.0 → 1.9.0' ) && false === strpos( $ov_html, '1.2.0 -> 1.9.0' ), 'P1: overview.php uses Unicode → arrow' );
$assert( false !== strpos( $prj_html, '→ 1.9.0' ) && false === strpos( $prj_html, '-> 1.9.0' ), 'P1: projects.php uses Unicode → arrow' );
$assert( false !== strpos( $prj_html, '了解文派小蜜蜂 ↗' ) && false === strpos( $prj_html, '安装文派小蜜蜂' ), 'P1: projects.php labels external WPBee link honestly with ↗' );
$assert( false !== strpos( $ov_html, '了解文派小蜜蜂 ↗' ), 'P1: overview.php includes ↗ on WPBee external link' );
$assert( false !== strpos( $set_bkp_html, '我已确认导入此文件并合并到当前设置' ) && false === strpos( $set_bkp_html, '覆盖当前设置' ), 'P1: settings.php import gate copy truthfully says 合并 instead of 覆盖' );
$assert( false !== strpos( $ov_html, '>异常<' ) && false !== strpos( $ov_html, '>提醒<' ) && false !== strpos( $ov_html, '>信息<' ), 'P1: overview.php localizes INFO/WARNING/ERROR badges to Chinese' );
$assert(
	false !== strpos( $ov_html, '<span class="wenpai-tag-feed__text"><span>检查完成</span></span>' )
	&& false !== strpos( $ov_html, '<span class="wenpai-tag-feed__text"><span>响应偏慢</span></span>' )
	&& false !== strpos( $ov_html, '<span class="wenpai-tag-feed__text"><span>连接超时</span></span>' )
	&& false !== strpos( $ov_html, '<span class="wenpai-tag-feed__side"><span>2026-12-26 10:00:00</span></span>' )
	&& false !== strpos( $ov_html, '<span class="wenpai-tag-feed__side"><span>2026-12-26 10:01:00</span></span>' )
	&& false !== strpos( $ov_html, '<span class="wenpai-tag-feed__side"><span>2026-12-26 10:02:00</span></span>' ),
	'P1: overview.php passes title/when keys to tag_feed_html() and renders non-empty log messages and timestamps'
);
$admin_css = (string) file_get_contents( $repo_root . '/assets/css/admin.css' );
$assert(
	false !== strpos( $ov_html, '<div class="wenpai-tag-feed-scroll">' )
	&& 2 === substr_count( $ov_html, '<div class="wpbridge-feed-scroll">' )
	&& false !== strpos( $admin_css, '.wpbridge-feed-scroll' )
	&& false !== strpos( $admin_css, 'padding-inline: var(--wenpai-space-3)' )
	&& false !== strpos( $admin_css, 'margin-inline: calc(var(--wenpai-space-3) * -1)' ),
	'P1: overview.php bounds left-card feed heights with wenpai-tag-feed-scroll & wpbridge-feed-scroll inset hover padding'
);
$assert( false !== strpos( $admin_js, 'syncRowBucket' ) && false !== strpos( $admin_js, 'syncProjectFilterCounts' ), 'P1: admin.js syncs data-wpbridge-buckets and filter counters after AJAX source change' );

// Empty pending updates: no duplicate 检查更新 button.
$GLOBALS['r1_site_transients'] = [];
$ov_empty                      = $render_tab( 'overview' );
$assert( 1 === substr_count( $ov_empty, 'data-wpbridge-action="check-updates"' ), 'P1: overview empty state removes duplicate check-updates button (exact count=1)' );

// Enabled-only counting for SuiteIntegration and help.php.
$snap = \WPBridge\Admin\SuiteIntegration::collect_channel_snapshot();
$assert( 1 === $snap['vendor_count'] && false !== strpos( $snap['summary'], '1 个商业商城已连接' ) && false === strpos( $snap['summary'], '供应商' ), 'P1: SuiteIntegration counts only enabled vendors (1, not 2) and uses unified 商业商城 copy' );
$assert( false !== strpos( $help_html, '活跃更新源' ) && false !== strpos( $help_html, '>3<' ) && false === strpos( $help_html, '授权商城源' ), 'P1: help.php filters enabled vendors (2 sources + 1 enabled vendor = 3) and fixes 授权商业商城 copy' );

// [WPB-P0-04] Encryption does not hook admin_notices when WPBRIDGE_ENCRYPTION_KEY is defined.
$GLOBALS['r1_actions']['admin_notices'] = [];
$cipher                                 = \WPBridge\Security\Encryption::encrypt( 'secret-val' );
$assert( 'secret-val' === \WPBridge\Security\Encryption::decrypt( $cipher ) && empty( $GLOBALS['r1_actions']['admin_notices'] ), 'WPB-P0-04: Encryption suppresses persistent admin_notices warning when WPBRIDGE_ENCRYPTION_KEY is defined' );

// [WPB-P0-04] Full white-label sweep across all views, MultisiteUI, and SiteHealth.
add_filter(
	'wenpai_plugin_display',
	static fn( array $d ): array => array_merge( $d, [ 'brand' => '星云更新', 'whitelabel' => true, 'hide_links' => true ] )
);
$GLOBALS['r1_options']['wpbridge_settings']['vendors'] = [];
$wl_views = [
	'overview'  => $render_tab( 'overview' ),
	'projects'  => $render_tab( 'projects' ),
	'settings'  => $render_tab( 'settings' ),
	'help'      => $render_tab( 'help' ),
];
ob_start();
( new \WPBridge\Admin\MultisiteUI() )->render_network_page();
$wl_views['multisite'] = (string) ob_get_clean();
$wl_leaks = [];
foreach ( $wl_views as $vname => $vhtml ) {
	foreach ( [ '文派开源', 'updates.wenpai.net', '文派叶子', '文派小蜜蜂', '文派集市', '薇晓朵商城', '文派多站点', '文派云桥' ] as $needle ) {
		if ( false !== strpos( $vhtml, $needle ) ) {
			$wl_leaks[] = "{$vname}:{$needle}";
		}
	}
}
$assert( [] === $wl_leaks, 'WPB-P0-04: Zero white-label brand leaks across overview/projects/settings/help/multisite' . ( $wl_leaks ? ' (' . implode( ', ', $wl_leaks ) . ')' : '' ) );

// sources.php under white-label (outside kit unlock_gate widget) leaks zero official mall/domain strings.
$wl_sources      = $render_tab( 'sources' );
$wl_sources_body = preg_replace( '/<div class="wenpai-unlock-gate\b.*?(?=<\/section>)/s', '', $wl_sources );
$src_leaks       = [];
foreach ( [ '文派开源', 'updates.wenpai.net', '文派叶子', '文派集市', '薇晓朵商城', 'wenpai-logo.svg', 'weixiaoduo-logo.svg' ] as $needle ) {
	if ( false !== strpos( (string) $wl_sources_body, $needle ) ) {
		$src_leaks[] = $needle;
	}
}
$assert( [] === $src_leaks && false === strpos( $wl_sources, 'wpcy.com' ) && false === strpos( $wl_sources, 'wenpai.org' ), 'WPB-P0-04: sources.php leaks zero brand/logo/domain strings under white-label' . ( $src_leaks ? ' (' . implode( ', ', $src_leaks ) . ')' : '' ) );

// SiteHealth under white-label: 2 tests, localized brand, zero WPBridge:, zero wp-china-yes, zero constant names.
$sh        = new \WPBridge\Core\SiteHealth( new \WPBridge\Core\Settings() );
$sh_tests  = $sh->add_tests( [] );
$sh_debug  = $sh->add_debug_info( [] );
$sh_config = $sh->test_config();
$sh_dump   = json_encode( [ $sh_tests, $sh_debug, $sh_config ], JSON_UNESCAPED_UNICODE );
$assert(
	2 === count( $sh_tests['direct'] ?? [] )
	&& '星云更新' === ( $sh_debug['wpbridge']['label'] ?? '' )
	&& false === strpos( (string) $sh_dump, 'WPBridge:' )
	&& false === strpos( (string) $sh_dump, 'wp-china-yes' )
	&& false === strpos( (string) $sh_dump, 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' )
	&& false === strpos( (string) $sh_dump, 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS' ),
	'WPB-P0-04: SiteHealth consolidates to 2 white-label Chinese tests and hides internal slugs/constants'
);

echo sprintf( "R1 audit remediation assertions: %d failed.\n", $failures );
exit( $failures > 0 ? 1 : 0 );
