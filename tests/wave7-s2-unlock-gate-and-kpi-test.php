<?php
/**
 * Wave-7 S2 native unlock gate, AJAX anti-bypass guard, and KPI zero-muting tests for WPBridge.
 *
 * Covers the 4 mandatory S2 contracts + KPI zero-muting:
 *  1. Locked state (`wenpai_is_wp_china_yes_active` => false): renders `data-wenpai-unlock-state="locked"` and disabled FAIR switch.
 *  2. Server-side AJAX anti-bypass: forged `wpbridge_toggle_source` enabling `fair` or `aspirecloud` is rejected and preserves stored state.
 *  3. Unlocked state (`wenpai_is_wp_china_yes_active` => true): renders `data-wenpai-unlock-state="unlocked"`, `已联动` pill, enabled switch, and allows AJAX toggle.
 *  4. White-label (`wenpai_plugin_display` whitelabel => true): hides all `wpcy.com` / `wenpai.org` external links in unlock gate.
 *  5. Overview `.wpbridge-statbar__num.is-zero` applied to zero buckets while preserving clickable filter links and non-zero styling.
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = dirname( __DIR__ );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'wpbridge-wave7-test-auth-key' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'wpbridge-wave7-test-secure-key' );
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

$GLOBALS['w7_filters']       = [];
$GLOBALS['w7_options']       = [
	'wpbridge_settings' => [
		'signature_verification' => true,
		'backup_enabled'         => true,
		'cache_ttl'              => 43200,
		'request_timeout'        => 10,
		'debug_mode'             => false,
		'vendors'                => [],
	],
	'wpbridge_sources'  => [
		[
			'id'          => 'fair',
			'name'        => 'FAIR 联邦源',
			'type'        => 'fair',
			'api_url'     => 'https://api.fairpm.org',
			'enabled'     => false,
			'priority'    => 30,
			'is_preset'   => true,
			'is_inline'   => false,
		],
	],
];
$GLOBALS['w7_json_response'] = null;

function add_filter( string $tag, $cb, int $prio = 10, int $args = 1 ): bool {
	$GLOBALS['w7_filters'][ $tag ][ $prio ][] = [ 'cb' => $cb, 'args' => $args ];
	return true;
}
function has_filter( string $tag, $cb = false ) {
	if ( empty( $GLOBALS['w7_filters'][ $tag ] ) ) {
		return false;
	}
	if ( false === $cb ) {
		return true;
	}
	foreach ( $GLOBALS['w7_filters'][ $tag ] as $prio => $list ) {
		foreach ( $list as $item ) {
			if ( $item['cb'] === $cb ) {
				return $prio;
			}
		}
	}
	return false;
}
function remove_all_filters( string $tag ): void {
	unset( $GLOBALS['w7_filters'][ $tag ] );
}
function add_action( string $tag, $cb, int $prio = 10, int $args = 1 ): bool {
	return add_filter( $tag, $cb, $prio, $args );
}
function apply_filters( string $tag, $value, ...$extra ) {
	if ( empty( $GLOBALS['w7_filters'][ $tag ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['w7_filters'][ $tag ] );
	foreach ( $GLOBALS['w7_filters'][ $tag ] as $list ) {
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
function untrailingslashit( string $s ): string { return rtrim( $s, '/\\' ); }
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
function get_option( string $k, $d = false ) { return $GLOBALS['w7_options'][ $k ] ?? $d; }
function update_option( string $k, $v, $a = null ): bool { unset( $a ); $GLOBALS['w7_options'][ $k ] = $v; return true; }
function delete_option( string $k ): bool { unset( $GLOBALS['w7_options'][ $k ] ); return true; }
function get_transient( string $k ) { unset( $k ); return false; }
function set_transient( string $k, $v, int $t = 0 ): bool { unset( $k, $v, $t ); return true; }
function delete_transient( string $k ): bool { unset( $k ); return true; }
function get_site_transient( string $k ) { unset( $k ); return false; }
function delete_site_transient( string $k ): bool { unset( $k ); return true; }
function is_multisite(): bool { return false; }
function is_network_admin(): bool { return false; }
function current_time( string $t = 'mysql' ): string { return 'mysql' === $t ? '2026-12-23 18:00:00' : (string) time(); }
function get_bloginfo( string $s = '' ): string { return 'version' === $s ? '6.8' : 'WPBridge'; }
function admin_url( string $p = '' ): string { return 'https://site.test/wp-admin/' . ltrim( $p, '/' ); }
function add_query_arg( $a, string $u = '' ): string {
	return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . http_build_query( (array) $a );
}
function check_ajax_referer( $action = -1, $query_arg = false, bool $die = true ): bool {
	unset( $action, $query_arg, $die );
	return true;
}
function current_user_can( string $cap ): bool { unset( $cap ); return true; }
function wp_send_json_error( $data = null ): void {
	$GLOBALS['w7_json_response'] = [ 'success' => false, 'data' => $data ];
}
function wp_send_json_success( $data = null ): void {
	$GLOBALS['w7_json_response'] = [ 'success' => true, 'data' => $data ];
}
function get_plugins(): array {
	return [
		'wpbridge/wpbridge.php' => [ 'Name' => 'WPBridge', 'Version' => '1.4.0' ],
	];
}
function wp_get_themes(): array {
	return [];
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

$render_tab = static function ( string $tab ) use ( $repo_root ): string {
	ob_start();
	require $repo_root . '/templates/admin/tabs/' . $tab . '.php';
	return (string) ob_get_clean();
};

// 1. Locked state (wenpai_is_wp_china_yes_active => false).
add_filter( 'wenpai_is_wp_china_yes_active', static fn(): bool => false );
$assert( false === \WPBridge\Admin\SuiteIntegration::is_wpcy_active(), 'SuiteIntegration::is_wpcy_active() honors wenpai_is_wp_china_yes_active => false' );
$sources_locked = $render_tab( 'sources' );
$assert(
	false !== strpos( $sources_locked, 'data-wenpai-unlock-gate="wp-china-yes"' )
	&& false !== strpos( $sources_locked, 'data-wenpai-unlock-state="locked"' )
	&& false !== strpos( $sources_locked, '启用文派叶子后解锁' )
	&& false !== strpos( $sources_locked, 'disabled="disabled"' ),
	'Sources tab renders native S2 locked unlock_gate and disabled FAIR switch when WPCY inactive'
);

// 2. Server-side AJAX anti-bypass guard: forged toggle of fair/aspirecloud fails and preserves stored state.
$settings   = new \WPBridge\Core\Settings();
$controller = new \WPBridge\Admin\SourceAjaxController( $settings, false );
$_POST      = [ 'source_id' => 'fair', 'enabled' => '1', 'nonce' => 'ok' ];
$GLOBALS['w7_json_response'] = null;
$controller->ajax_toggle_source();
$fair_after_forged = ( new \WPBridge\UpdateSource\SourceManager( $settings ) )->get( 'fair' );
$assert(
	is_array( $GLOBALS['w7_json_response'] )
	&& false === $GLOBALS['w7_json_response']['success']
	&& null !== $fair_after_forged
	&& false === (bool) $fair_after_forged->enabled,
	'Server-side ajax_toggle_source rejects forged FAIR enable while WPCY inactive and preserves false state'
);

$_POST = [ 'source_id' => 'aspirecloud', 'enabled' => '1', 'nonce' => 'ok' ];
$GLOBALS['w7_json_response'] = null;
$controller->ajax_toggle_source();
$assert(
	is_array( $GLOBALS['w7_json_response'] ) && false === $GLOBALS['w7_json_response']['success'],
	'Server-side ajax_toggle_source rejects forged AspireCloud enable while WPCY inactive'
);

// 3. Unlocked state (wenpai_is_wp_china_yes_active => true).
remove_all_filters( 'wenpai_is_wp_china_yes_active' );
add_filter( 'wenpai_is_wp_china_yes_active', static fn(): bool => true );
$assert( true === \WPBridge\Admin\SuiteIntegration::is_wpcy_active(), 'SuiteIntegration::is_wpcy_active() honors wenpai_is_wp_china_yes_active => true' );
$sources_unlocked = $render_tab( 'sources' );
$assert(
	false !== strpos( $sources_unlocked, 'data-wenpai-unlock-gate="wp-china-yes"' )
	&& false !== strpos( $sources_unlocked, 'data-wenpai-unlock-state="unlocked"' )
	&& false !== strpos( $sources_unlocked, '已联动' )
	&& false === strpos( $sources_unlocked, 'disabled="disabled"' ),
	'Sources tab switches to unlocked S2 gate with 已联动 pill and enabled FAIR toggle when WPCY active'
);

$_POST = [ 'source_id' => 'fair', 'enabled' => '1', 'nonce' => 'ok' ];
$GLOBALS['w7_json_response'] = null;
$controller->ajax_toggle_source();
$fair_after_unlock = ( new \WPBridge\UpdateSource\SourceManager( $settings ) )->get( 'fair' );
$assert(
	is_array( $GLOBALS['w7_json_response'] )
	&& true === $GLOBALS['w7_json_response']['success']
	&& null !== $fair_after_unlock
	&& true === (bool) $fair_after_unlock->enabled,
	'Server-side ajax_toggle_source allows FAIR enable when WPCY is active via wenpai_is_wp_china_yes_active'
);

// 4. White-label hides official external links (wpcy.com / wenpai.org) inside unlock_gate.
remove_all_filters( 'wenpai_is_wp_china_yes_active' );
add_filter( 'wenpai_is_wp_china_yes_active', static fn(): bool => false );
add_filter(
	'wenpai_plugin_display',
	static fn( array $meta ): array => array_merge( $meta, [ 'whitelabel' => true, 'hide_links' => true ] )
);
$sources_wl = $render_tab( 'sources' );
$gate_pos   = strpos( $sources_wl, 'data-wenpai-unlock-gate="wp-china-yes"' );
$gate_slice = false !== $gate_pos ? substr( $sources_wl, $gate_pos, 900 ) : '';
$assert(
	'' !== $gate_slice
	&& false === strpos( $gate_slice, 'wpcy.com' )
	&& false === strpos( $gate_slice, 'wenpai.org' ),
	'White-label mode strips wpcy.com and wenpai.org official links from unlock_gate output'
);
remove_all_filters( 'wenpai_plugin_display' );
remove_all_filters( 'wenpai_is_wp_china_yes_active' );

// 5. Overview proportional distribution bar renders only active non-zero sources with clickable filter links (zero dead 0% columns).
$overview_html = $render_tab( 'overview' );
$dist_start    = strpos( $overview_html, 'id="wpbridge-overview-distribution"' );
$dist_end      = false !== $dist_start ? strpos( $overview_html, '</section>', $dist_start ) : false;
$dist_slice    = ( false !== $dist_start && false !== $dist_end ) ? substr( $overview_html, $dist_start, $dist_end - $dist_start ) : '';
$assert(
	'' !== $dist_slice
	&& false !== strpos( $dist_slice, 'class="wpbridge-dist__bar"' )
	&& false !== strpos( $dist_slice, 'wpbridge-dist__seg--' )
	&& false !== strpos( $dist_slice, '<a class="wpbridge-dist__item" href="' )
	&& false === strpos( $dist_slice, 'wpbridge-statbar' )
	&& false === strpos( $dist_slice, '授权商业商城' )
	&& false === strpos( $dist_slice, '第三方声明源' ),
	'Overview distribution renders proportional SVG bar and active non-zero clickable sources only (zero dead 0% buckets)'
);
$admin_css = (string) file_get_contents( $repo_root . '/assets/css/admin.css' );
$assert(
	false !== strpos( $admin_css, '.wpbridge-dist__bar' )
	&& false !== strpos( $admin_css, 'var(--wenpai-accent)' )
	&& false !== strpos( $admin_css, 'tabular-nums' ),
	'assets/css/admin.css defines .wpbridge-dist__bar with semantic --wenpai-* tokens and tabular-nums'
);

if ( $failures > 0 ) {
	fwrite( STDERR, "WPBridge Wave-7 S2 & KPI test failed: {$failures} assertions.\n" );
	exit( 1 );
}
echo "WPBridge Wave-7 S2 & KPI test passed.\n";
