<?php
/**
 * Offline unit test suite for WPBridge Golden Template rollout (Wave S3-B Lane 2):
 * - Multisite M1 (MultisiteOptionStore, lock tamper guard, hide-subsite-menu, wp_delete_site cleanup)
 * - SuiteRegistrar + D-54 Opt-In Telemetry (UsageBeacon default OFF, zero secrets/PII, white-label suppression)
 * - Standard Demo-Data Fixture Pack (DEMO-STD-2026-21: empty/demo/error/multisite, prod guard, idempotent backup, zero-residue reset)
 * - Declarative .tushuo/wpbridge.json (real DOM selectors + credential masks) & <=500L/320L line budgets.
 *
 * @package WPBridge
 */

declare(strict_types=1);

$php_issues = [];
set_error_handler(
	static function ( int $errno, string $errstr, string $errfile, int $errline ) use ( &$php_issues ): bool {
		$php_issues[] = sprintf( '[%d] %s (%s:%d)', $errno, $errstr, basename( $errfile ), $errline );
		return true;
	}
);

$root     = dirname( __DIR__ );
$tmp_base = sys_get_temp_dir() . '/wpbridge-golden-tests-' . getmypid();
$content  = $tmp_base . '/wp-content';
if ( ! is_dir( $content ) ) {
	mkdir( $content, 0777, true );
}

define( 'ABSPATH', $tmp_base . '/' );
define( 'WP_CONTENT_DIR', $content );
define( 'WP_PLUGIN_DIR', dirname( $root ) );
define( 'AUTH_KEY', 'wpbridge-gt-auth-key-0123456789abcdef' );
define( 'SECURE_AUTH_KEY', 'wpbridge-gt-secure-key-0123456789abcdef' );
define( 'WPBRIDGE_TESTING', true );
define( 'WENPAI_CORE_UNIT_TEST', true );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		/** @var mixed */
		private $data;
		public function __construct( string $code = '', string $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}

$GLOBALS['wpb_gt'] = [
	'blog_options'  => [ 1 => [], 2 => [] ],
	'site_options'  => [],
	'transients'    => [],
	'filters'       => [],
	'actions'       => [],
	'crons'         => [],
	'options_pages' => [],
	'submenus'      => [],
	'is_multisite'  => false,
	'is_network'    => false,
	'current_blog'  => 1,
	'blog_stack'    => [],
	'env_type'      => 'local',
	'caps'          => [
		'manage_options'         => true,
		'manage_network_options' => true,
	],
	'sites'         => [
		1 => (object) [ 'blog_id' => 1, 'domain' => 'main.invalid', 'path' => '/' ],
		2 => (object) [ 'blog_id' => 2, 'domain' => 'sub.invalid', 'path' => '/' ],
	],
];

function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function is_admin(): bool { return true; }
function wp_doing_cron(): bool { return false; }
function wp_using_ext_object_cache(): bool { return false; }
function wp_get_environment_type(): string { return (string) $GLOBALS['wpb_gt']['env_type']; }
function is_multisite(): bool { return (bool) $GLOBALS['wpb_gt']['is_multisite']; }
function is_network_admin(): bool { return (bool) $GLOBALS['wpb_gt']['is_network']; }
function get_current_blog_id(): int { return (int) $GLOBALS['wpb_gt']['current_blog']; }
function get_current_user_id(): int { return 1; }
function get_site( $blog_id ) { return $GLOBALS['wpb_gt']['sites'][ (int) $blog_id ] ?? null; }
function get_sites( array $args = [] ): array { unset( $args ); return array_values( $GLOBALS['wpb_gt']['sites'] ); }
function switch_to_blog( int $blog_id ): bool {
	$GLOBALS['wpb_gt']['blog_stack'][] = $GLOBALS['wpb_gt']['current_blog'];
	$GLOBALS['wpb_gt']['current_blog'] = $blog_id;
	if ( ! isset( $GLOBALS['wpb_gt']['blog_options'][ $blog_id ] ) ) {
		$GLOBALS['wpb_gt']['blog_options'][ $blog_id ] = [];
	}
	return true;
}
function restore_current_blog(): bool {
	$prev = array_pop( $GLOBALS['wpb_gt']['blog_stack'] );
	if ( null !== $prev ) {
		$GLOBALS['wpb_gt']['current_blog'] = (int) $prev;
	}
	return true;
}
function get_option( string $name, $default = false ) {
	$bid = get_current_blog_id();
	return array_key_exists( $name, $GLOBALS['wpb_gt']['blog_options'][ $bid ] )
		? $GLOBALS['wpb_gt']['blog_options'][ $bid ][ $name ]
		: $default;
}
function update_option( string $name, $value, $autoload = null ): bool {
	unset( $autoload );
	$bid   = get_current_blog_id();
	$old   = $GLOBALS['wpb_gt']['blog_options'][ $bid ][ $name ] ?? false;
	$value = apply_filters( 'pre_update_option_' . $name, $value, $old, $name );
	$GLOBALS['wpb_gt']['blog_options'][ $bid ][ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	$bid = get_current_blog_id();
	unset( $GLOBALS['wpb_gt']['blog_options'][ $bid ][ $name ] );
	return true;
}
function delete_blog_option( int $blog_id, string $name ): bool {
	unset( $GLOBALS['wpb_gt']['blog_options'][ $blog_id ][ $name ] );
	return true;
}
function get_site_option( string $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['wpb_gt']['site_options'] )
		? $GLOBALS['wpb_gt']['site_options'][ $name ]
		: $default;
}
function update_site_option( string $name, $value ): bool {
	$GLOBALS['wpb_gt']['site_options'][ $name ] = $value;
	return true;
}
function delete_site_option( string $name ): bool {
	unset( $GLOBALS['wpb_gt']['site_options'][ $name ] );
	return true;
}
function get_transient( string $k ) { return $GLOBALS['wpb_gt']['transients'][ $k ] ?? false; }
function set_transient( string $k, $v, int $ttl = 0 ): bool { unset( $ttl ); $GLOBALS['wpb_gt']['transients'][ $k ] = $v; return true; }
function delete_transient( string $k ): bool { unset( $GLOBALS['wpb_gt']['transients'][ $k ] ); return true; }
function get_site_transient( string $k ) { return $GLOBALS['wpb_gt']['transients'][ 'site_' . $k ] ?? false; }
function set_site_transient( string $k, $v, int $ttl = 0 ): bool { unset( $ttl ); $GLOBALS['wpb_gt']['transients'][ 'site_' . $k ] = $v; return true; }
function delete_site_transient( string $k ): bool { unset( $GLOBALS['wpb_gt']['transients'][ 'site_' . $k ] ); return true; }
function current_user_can( string $cap ): bool { return ! empty( $GLOBALS['wpb_gt']['caps'][ $cap ] ); }
function is_super_admin(): bool { return ! empty( $GLOBALS['wpb_gt']['caps']['manage_network_options'] ); }
function add_filter( string $tag, $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['wpb_gt']['filters'][ $tag ][ $priority ][] = [ $cb, $accepted_args ];
	return true;
}
function apply_filters( string $tag, $value, ...$args ) {
	if ( empty( $GLOBALS['wpb_gt']['filters'][ $tag ] ) ) {
		return $value;
	}
	$buckets = $GLOBALS['wpb_gt']['filters'][ $tag ];
	ksort( $buckets );
	foreach ( $buckets as $callbacks ) {
		foreach ( $callbacks as $item ) {
			$call_args = array_merge( [ $value ], $args );
			$value     = call_user_func_array( $item[0], array_slice( $call_args, 0, max( 1, (int) $item[1] ) ) );
		}
	}
	return $value;
}
function add_action( string $tag, $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['wpb_gt']['actions'][ $tag ][ $priority ][] = [ $cb, $accepted_args ];
	return add_filter( $tag, $cb, $priority, $accepted_args );
}
function do_action( string $tag, ...$args ): void {
	if ( empty( $GLOBALS['wpb_gt']['actions'][ $tag ] ) ) {
		return;
	}
	$buckets = $GLOBALS['wpb_gt']['actions'][ $tag ];
	ksort( $buckets );
	foreach ( $buckets as $callbacks ) {
		foreach ( $callbacks as $item ) {
			call_user_func_array( $item[0], array_slice( $args, 0, max( 0, (int) $item[1] ) ) );
		}
	}
}
function register_activation_hook( string $f, $cb ): void { unset( $f, $cb ); }
function register_deactivation_hook( string $f, $cb ): void { unset( $f, $cb ); }
function wp_next_scheduled( string $hook ) { return $GLOBALS['wpb_gt']['crons'][ $hook ] ?? false; }
function wp_schedule_event( int $ts, string $recurrence, string $hook ): bool { $GLOBALS['wpb_gt']['crons'][ $hook ] = compact( 'ts', 'recurrence' ); return true; }
function wp_clear_scheduled_hook( string $hook ): int { unset( $GLOBALS['wpb_gt']['crons'][ $hook ] ); return 1; }
function home_url( string $path = '' ): string { return 'http://cn-demo.invalid/' . ltrim( $path, '/' ); }
function admin_url( string $p = '' ): string { return 'http://cn-demo.invalid/wp-admin/' . ltrim( $p, '/' ); }
function network_admin_url( string $p = '' ): string { return 'http://cn-demo.invalid/wp-admin/network/' . ltrim( $p, '/' ); }
function plugins_url( string $p = '', string $plugin = '' ): string { unset( $plugin ); return 'http://cn-demo.invalid/wp-content/plugins/wpbridge/' . ltrim( $p, '/' ); }
function plugin_dir_path( string $f ): string { return rtrim( dirname( $f ), '/\\' ) . '/'; }
function plugin_dir_url( string $f ): string { unset( $f ); return 'http://cn-demo.invalid/wp-content/plugins/wpbridge/'; }
function plugin_basename( string $f ): string { unset( $f ); return 'wpbridge/wpbridge.php'; }
function wp_upload_dir(): array { return [ 'basedir' => $GLOBALS['wpb_gt']['content'] ?? sys_get_temp_dir(), 'baseurl' => 'http://cn-demo.invalid/wp-content/uploads', 'error' => false ]; }
function get_plugins(): array { return []; }
function wp_get_themes(): array { return []; }
function wp_salt( string $scheme = 'auth' ): string { return 'wpbridge-unit-salt-' . $scheme; }
function get_locale(): string { return 'zh_CN'; }
function current_time( string $type = 'mysql' ): string { return 'mysql' === $type ? '2026-12-22 12:00:00' : (string) time(); }
function get_bloginfo( string $show = '' ): string { return 'version' === $show ? '6.8' : '示例站点'; }
function __( $text, $domain = null ): string { unset( $domain ); return (string) $text; }
function esc_html__( $text, $domain = null ): string { unset( $domain ); return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $text, $domain = null ): string { unset( $domain ); return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( $text, $domain = null ): void { echo esc_html__( $text, $domain ); }
function esc_attr_e( $text, $domain = null ): void { echo esc_attr__( $text, $domain ); }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ): string { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $url ): string { return (string) $url; }
function sanitize_key( $v ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ): string { return trim( strip_tags( (string) $v ) ); }
function sanitize_html_class( $v ): string { return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $v ); }
function sanitize_title( $v ): string { return strtolower( trim( (string) preg_replace( '/[^a-z0-9-]+/i', '-', (string) $v ), '-' ) ); }
function absint( $v ): int { return abs( (int) $v ); }
function rest_sanitize_boolean( $v ): bool { return filter_var( $v, FILTER_VALIDATE_BOOLEAN ); }
function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); }
function trailingslashit( string $p ): string { return rtrim( $p, '/\\' ) . '/'; }
function untrailingslashit( string $p ): string { return rtrim( $p, '/\\' ); }
function wp_unslash( $v ) { return $v; }
function checked( $c, $cur = true, bool $echo = true ): string { $r = (bool) $c === (bool) $cur ? ' checked="checked"' : ''; if ( $echo ) { echo $r; } return $r; }
function selected( $s, $cur = true, bool $echo = true ): string { $r = (string) $s === (string) $cur ? ' selected="selected"' : ''; if ( $echo ) { echo $r; } return $r; }
function disabled( $d, $cur = true, bool $echo = true ): string { $r = (bool) $d === (bool) $cur ? ' disabled="disabled"' : ''; if ( $echo ) { echo $r; } return $r; }
function add_query_arg( $args, string $url = '' ): string { if ( ! is_array( $args ) ) { return $url; } $sep = false === strpos( $url, '?' ) ? '?' : '&'; return $url . $sep . http_build_query( $args ); }
function add_options_page( string $t, string $l, string $c, string $s, $cb ): string { unset( $cb ); $GLOBALS['wpb_gt']['options_pages'][ $s ] = compact( 't', 'l', 'c', 's' ); return 'settings_page_' . $s; }
function add_submenu_page( string $p, string $t, string $l, string $c, string $s, $cb = null ): string { unset( $cb ); $GLOBALS['wpb_gt']['submenus'][ $s ] = compact( 'p', 't', 'l', 'c', 's' ); return $p . '_page_' . $s; }
function wp_create_nonce( $action = -1 ): string { return 'nonce_' . sanitize_key( (string) $action ); }
function wp_nonce_field( $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
	unset( $referer );
	$o = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
	if ( $display ) { echo $o; }
	return $o;
}
function check_admin_referer( $action = -1 ): bool { unset( $action ); return true; }
function settings_errors( string $setting = '' ): void { unset( $setting ); }
function size_format( $bytes, int $decimals = 0 ): string { unset( $decimals ); return (int) $bytes . ' B'; }
function wp_safe_redirect( string $url ): bool { $GLOBALS['wpb_gt']['last_redirect'] = $url; return true; }
function wp_json_encode( $data, int $options = 0 ) { return json_encode( $data, $options ); }
function wp_parse_args( $a, $d = [] ): array { return array_merge( (array) $d, (array) $a ); }
function wp_kses( $s, $a = [] ): string { unset( $a ); return (string) $s; }
function wp_kses_post( $d ): string { return (string) $d; }
function wp_kses_allowed_html( $c = '' ): array { unset( $c ); return []; }

require_once $root . '/wpbridge.php';
do_action( 'plugins_loaded' );

$passed = 0;
$failed = 0;
$assert = static function ( bool $cond, string $label ) use ( &$passed, &$failed ): void {
	if ( $cond ) {
		++$passed;
		return;
	}
	++$failed;
	echo "[FAIL] {$label}\n";
};

// === 1. SuiteRegistrar + D-54 Opt-In Telemetry ===
$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon( 'wpbridge' );
$assert( null !== $beacon, 'GT1.1 SuiteRegistrar attaches UsageBeacon for wpbridge' );
$assert( false === \WPBridge\Core\Telemetry::is_opted_in(), 'GT1.2 telemetry_opt_in defaults strictly to false' );
$assert( false === $beacon->can_send(), 'GT1.3 UsageBeacon::can_send() is false when default OFF' );
$assert( false === wp_next_scheduled( 'wenpai_core_usage_beacon_wpbridge' ), 'GT1.4 Weekly cron unscheduled when default OFF' );

$diag = apply_filters( 'wenpai_site_diagnostics', [] );
$assert( isset( $diag['wpbridge']['multisite']['profile'] ) && 'M1' === $diag['wpbridge']['multisite']['profile'], 'GT1.5 Diagnostics includes multisite profile M1' );
$svc = apply_filters( 'wpcy_service_status', [], [] );
$assert( isset( $svc['wporg'] ) && isset( $svc['wpbridge'] ), 'GT1.6 wpcy_service_status preserves legacy wporg key alongside wpbridge' );

\WPBridge\Core\Telemetry::set_opt_in( true );
$assert( true === \WPBridge\Core\Telemetry::is_opted_in(), 'GT1.7 set_opt_in(true) persists opt-in' );
$assert( false !== wp_next_scheduled( 'wenpai_core_usage_beacon_wpbridge' ), 'GT1.8 Weekly cron scheduled after opt-in' );
$payload_json = (string) json_encode( $beacon->build_payload() );
$assert( false === strpos( $payload_json, 'cn-demo.invalid' ) && false === strpos( $payload_json, 'token' ), 'GT1.9 UsageBeacon payload leaks zero domain or tokens' );

\WPBridge\Core\Telemetry::set_opt_in( false );
$assert( false === wp_next_scheduled( 'wenpai_core_usage_beacon_wpbridge' ), 'GT1.10 Opting out clears scheduled cron' );

// === 2. Multisite M1 Governance, Tamper Guard, Menu Hide & Cleanup ===
$GLOBALS['wpb_gt']['is_multisite'] = true;
$GLOBALS['wpb_gt']['is_network']   = true;
\WPBridge\Core\MultisiteStore::save_network_values(
	[
		'signature_verification' => true,
		'backup_enabled'         => true,
		'request_timeout'        => 15,
		'debug_mode'             => false,
	],
	true
);
\WPBridge\Core\MultisiteStore::set_locked_keys( [ 'signature_verification', 'backup_enabled' ] );

$GLOBALS['wpb_gt']['is_network']   = false;
$GLOBALS['wpb_gt']['current_blog'] = 2;
$sub_settings                      = new \WPBridge\Core\Settings();
$sub_settings->update(
	[
		'signature_verification' => false,
		'backup_enabled'         => false,
		'request_timeout'        => 25,
	]
);
$sub_settings->clear_cache();
$eff = $sub_settings->get_all();
$assert( true === (bool) $eff['signature_verification'] && true === (bool) $eff['backup_enabled'], 'GT2.1 Server-side lock blocks subsite overwrite of signature_verification & backup_enabled' );
$assert( 25 === (int) $eff['request_timeout'], 'GT2.2 Unlocked request_timeout permits subsite override' );
$assert( 'network_locked' === \WPBridge\Admin\MultisiteUI::field_provenance( 'signature_verification' ), 'GT2.3 Locked key provenance is network_locked' );
$assert( 'site_override' === \WPBridge\Admin\MultisiteUI::field_provenance( 'request_timeout' ), 'GT2.4 Overridden key provenance is site_override' );

$GLOBALS['wpb_gt']['is_network'] = true;
$ms_ui = new \WPBridge\Admin\MultisiteUI();
ob_start();
$ms_ui->render_network_page();
$net_html = (string) ob_get_clean();
$assert( false !== strpos( $net_html, 'data-wenpai-ms-scope="network"' ), 'GT2.5 Network page renders multisite_scope_banner (network)' );
$assert( false !== strpos( $net_html, 'data-wenpai-ms-hide-menu="1"' ), 'GT2.6 Network page renders network_hide_subsite_menu_row' );
$assert( false !== strpos( $net_html, 'data-wenpai-ms-lock-key="signature_verification"' ), 'GT2.7 Network page renders inline network_lock_toggle' );
$assert( false !== strpos( $net_html, '文派多站点' ) && false === strpos( $net_html, '文派' . '站群' ), 'GT2.8 Network page uses canonical WenPai Multisite brand term' );

\WPBridge\Core\MultisiteStore::set_subsite_menu_hidden( true );
$GLOBALS['wpb_gt']['is_network']                     = false;
$GLOBALS['wpb_gt']['caps']['manage_network_options'] = false;
$assert( true === \WPBridge\Core\MultisiteStore::should_hide_menu_for_current_site(), 'GT2.9 should_hide_menu_for_current_site() is true for subsite admin' );
$GLOBALS['wpb_gt']['options_pages'] = [];
$admin_page = new \WPBridge\Admin\AdminPage( $sub_settings );
$admin_page->add_menu();
$assert( empty( $GLOBALS['wpb_gt']['options_pages'] ), 'GT2.10 Subsite menu hidden when hide-subsite-menu policy is ON' );
$GLOBALS['wpb_gt']['caps']['manage_network_options'] = true;
$assert( false === \WPBridge\Core\MultisiteStore::should_hide_menu_for_current_site(), 'GT2.11 Super Admin retains menu visibility' );
\WPBridge\Core\MultisiteStore::set_subsite_menu_hidden( false );

do_action( 'wp_delete_site', (object) [ 'blog_id' => 2 ] );
$assert( ! isset( $GLOBALS['wpb_gt']['blog_options'][2]['wpbridge_settings'] ), 'GT2.12 wp_delete_site cleans deleted subsite options' );

// === 3. DemoFixtures (DEMO-STD-2026-21) ===
$GLOBALS['wpb_gt']['is_multisite'] = false;
$GLOBALS['wpb_gt']['current_blog'] = 1;
$GLOBALS['wpb_gt']['blog_options'] = [
	1 => [
		'wpbridge_settings' => array_merge(
			\WPBridge\Core\MultisiteStore::defaults(),
			[
				'request_timeout' => 33,
				'cache_ttl'       => 86400,
			]
		),
	],
	2 => [],
];
$GLOBALS['wpb_gt']['site_options'] = [];

$GLOBALS['wpb_gt']['env_type'] = 'production';
$prod_err                      = \WPBridge\Demo\DemoFixtures::seed( 'demo', false );
$assert( empty( $prod_err['ok'] ) && 'production_refused' === ( $prod_err['code'] ?? '' ), 'GT3.1 DemoFixtures::seed refuses production without --allow-prod' );
$prod_ok = \WPBridge\Demo\DemoFixtures::seed( 'demo', true );
$assert( ! empty( $prod_ok['ok'] ) && 'demo' === $prod_ok['state'], 'GT3.2 DemoFixtures::seed allows production with --allow-prod' );
$GLOBALS['wpb_gt']['env_type'] = 'local';

$err_res = \WPBridge\Demo\DemoFixtures::seed( 'error' );
$assert( ! empty( $err_res['ok'] ) && 'error' === $err_res['state'], 'GT3.3 DemoFixtures::seed(error) activates error state' );
$h_err = get_transient( 'wpbridge_health_wenpai-open' );
$assert( is_array( $h_err ) && 'failed' === ( $h_err['status'] ?? '' ), 'GT3.4 Error state marks wenpai-open health failed offline' );
$bkp = get_option( \WPBridge\Demo\DemoFixtures::BACKUP_OPTION );
$assert( 33 === (int) ( $bkp['site']['wpbridge_settings']['value']['request_timeout'] ?? 0 ), 'GT3.5 Second seed preserves initial backup snapshot idempotently' );

$GLOBALS['wpb_gt']['is_multisite'] = true;
$ms_res                            = \WPBridge\Demo\DemoFixtures::seed( 'multisite' );
$assert( ! empty( $ms_res['ok'] ) && 'multisite' === $ms_res['state'], 'GT3.6 DemoFixtures::seed(multisite) seeds network defaults & locks' );
$assert( in_array( 'signature_verification', \WPBridge\Core\MultisiteStore::get_locked_keys(), true ), 'GT3.7 Multisite fixture locks signature_verification' );

$rst = \WPBridge\Demo\DemoFixtures::reset();
$st  = \WPBridge\Demo\DemoFixtures::status();
$assert( ! empty( $rst['ok'] ) && false === $st['active'] && false === $st['has_backup'], 'GT3.8 DemoFixtures::reset clears active status and backup' );
$GLOBALS['wpb_gt']['is_multisite'] = false;
$restored                          = get_option( 'wpbridge_settings' );
$assert( 33 === (int) ( $restored['request_timeout'] ?? 0 ) && 86400 === (int) ( $restored['cache_ttl'] ?? 0 ), 'GT3.9 DemoFixtures::reset restores exact pre-demo settings' );
$leftovers = array_filter(
	array_keys( $GLOBALS['wpb_gt']['blog_options'][1] ),
	static fn( $k ): bool => 0 === strpos( (string) $k, '_wpbridge_demo_' )
);
$assert( empty( $leftovers ), 'GT3.10 Zero _wpbridge_demo_* keys remain after reset' );

// === 4. Declarative .tushuo/wpbridge.json, Selectors & Line Budgets ===
$recipe_file = $root . '/.tushuo/wpbridge.json';
$assert( is_file( $recipe_file ), 'GT4.1 .tushuo/wpbridge.json exists' );
$recipe = json_decode( (string) file_get_contents( $recipe_file ), true );
$assert( is_array( $recipe ) && 'tutorial' === ( $recipe['preset'] ?? '' ) && 4 === count( $recipe['shots'] ?? [] ), 'GT4.2 .tushuo/wpbridge.json defines 4 tutorial shots' );

\WPBridge\Demo\DemoFixtures::seed( 'demo' );
$render_tab = static function ( string $tab ) use ( $admin_page ): string {
	$_GET['tab'] = $tab;
	ob_start();
	$admin_page->render_page();
	return (string) ob_get_clean();
};
$ov_html   = $render_tab( 'overview' );
$src_html  = $render_tab( 'sources' );
$prj_html  = $render_tab( 'projects' );
$help_html = $render_tab( 'help' );
\WPBridge\Demo\DemoFixtures::reset();

$assert( false !== strpos( $ov_html, 'id="wpbridge-overview-distribution"' ), 'GT4.3 Overview tab matches tushuo selector #wpbridge-overview-distribution' );
$assert( false !== strpos( $src_html, 'id="wpbridge-commercial-malls"' ) && false !== strpos( $src_html, 'id="wpbridge-open-sources"' ) && false !== strpos( $src_html, 'id="wpbridge-src-sw-fair"' ), 'GT4.4 Sources tab matches tushuo selectors' );
$assert( false !== strpos( $prj_html, 'id="wpbridge-ext-filter-sel"' ) && false !== strpos( $prj_html, 'id="wpbridge-ext-search"' ), 'GT4.5 Projects tab matches tushuo selectors' );
$assert( false !== strpos( $help_html, 'data-wenpai-telemetry-card="1"' ) && false !== strpos( $help_html, 'id="wpbridge-affiliated-synergy"' ), 'GT4.6 Help tab renders D-54 telemetry card and synergy selector' );

$masks = array_column( $recipe['shots'][1]['masks'] ?? [], 'sel' );
$assert( in_array( '#wpbridge-source-auth-token', $masks, true ) && in_array( 'input[type="password"]', $masks, true ), 'GT4.7 .tushuo/wpbridge.json masks auth tokens and password fields' );
$assert( false !== strpos( (string) file_get_contents( $root . '/.distignore' ), '.tushuo' ), 'GT4.8 .distignore excludes .tushuo' );

foreach (
	[
		'wpbridge.php'                        => 500,
		'uninstall.php'                       => 500,
		'includes/Core/Plugin.php'            => 500,
		'includes/Core/Settings.php'          => 500,
		'includes/Core/MultisiteStore.php'    => 500,
		'includes/Core/Telemetry.php'         => 500,
		'includes/Admin/AdminPage.php'        => 500,
		'includes/Admin/MultisiteUI.php'      => 500,
		'includes/Admin/SuiteIntegration.php' => 500,
		'includes/Demo/DemoCatalog.php'       => 320,
		'includes/Demo/DemoFixtures.php'      => 320,
		'includes/Demo/DemoCliCommand.php'    => 320,
		'templates/admin/tabs/overview.php'   => 500,
		'templates/admin/tabs/settings.php'   => 500,
		'templates/admin/tabs/help.php'       => 500,
	] as $rel => $cap
) {
	$n = count( file( $root . '/' . $rel ) ?: [] );
	$assert( $n <= $cap, "GT4.9 {$rel} <= {$cap}L (actual {$n}L)" );
}
$assert( empty( $php_issues ), 'GT4.10 Zero PHP warnings/notices: ' . implode( '; ', $php_issues ) );

@rmdir( $content );
@rmdir( $tmp_base );

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
