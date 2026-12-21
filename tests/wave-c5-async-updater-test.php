<?php
/**
 * Wave C5: Routine admin_init zero-sync-HTTP, async WP-Cron refresh, and non-Cron zero-retry tests.
 *
 * Verifies:
 * 1. Routine admin_init (Dashboard / plugins.php / All-in-One regression bed under WP-CLI + set_current_screen)
 *    performs 0 synchronous external HTTP calls on cache miss and schedules wp_schedule_single_event.
 * 2. Local fresh cache and _stale snapshot hydration during routine admin_init (with version-upgrade guard).
 * 3. Explicit manual force-check=1 / update-core.php / wp_ajax_update-plugin / wp_ajax_wpbridge_check_updates
 *    still execute synchronous update checks, with non-Cron FallbackStrategy capped at 1 attempt (0 sync retries),
 *    immediate circuit-breaker cooldown, and multi-source failover.
 * 4. Scheduled WP-Cron execution (wpbridge_async_check_updates / wp_doing_cron) preserves MAX_RETRIES=2
 *    transient retry, multi-source failover, circuit-breaker protection, and site_transient persistence.
 * 5. Administrative HTTP block codes (fleet_bed_blocked / http_request_not_executed) never retry even in Cron.
 * 6. Plugin::deactivate() clears async update scheduled hooks.
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = dirname( __DIR__ );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_PATH' ) ) {
	define( 'WPBRIDGE_PATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_URL' ) ) {
	define( 'WPBRIDGE_URL', 'https://site.example/wp-content/plugins/wpbridge/' );
}
if ( ! defined( 'WPBRIDGE_VERSION' ) ) {
	define( 'WPBRIDGE_VERSION', '1.4.0' );
}
if ( ! defined( 'WPBRIDGE_BASENAME' ) ) {
	define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'wpbridge-wave-c5-auth-key-0123456789abcdef0123456789abcdef' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'wpbridge-wave-c5-secure-key-0123456789abcdef0123456789abcdef' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
// Simulate regression bed running inside `wp eval` where WP_CLI is defined alongside set_current_screen + admin_init.
if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_Error {
	private string $code;
	private string $message;
	/** @var mixed */
	private $data;

	/** @param mixed $data */
	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	/** @return mixed */
	public function get_error_data() { return $this->data; }
}

class WP_Theme {
	/** @var array<string, string> */
	private array $headers;
	/** @param array<string, string> $headers */
	public function __construct( array $headers ) { $this->headers = $headers; }
	public function get( string $key ): string { return $this->headers[ $key ] ?? ''; }
}

class WaveC5Wpdb {
	public string $options  = 'wp_options';
	public string $sitemeta = 'wp_sitemeta';
	public function esc_like( string $text ): string { return $text; }
	public function prepare( string $query, ...$args ): string { unset( $args ); return $query; }
	public function query( string $query ): int {
		if ( false !== strpos( $query, 'DELETE FROM' ) && false !== strpos( $query, '_transient_' ) ) {
			$GLOBALS['c5_transients'] = [];
		}
		return 0;
	}
}
$GLOBALS['wpdb'] = new WaveC5Wpdb();

function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function wp_using_ext_object_cache(): bool { return false; }
function is_multisite(): bool { return false; }
function is_admin(): bool { return (bool) ( $GLOBALS['c5_is_admin'] ?? false ); }
function wp_doing_cron(): bool { return (bool) ( $GLOBALS['c5_doing_cron'] ?? false ); }
function wp_doing_ajax(): bool { return (bool) ( $GLOBALS['c5_doing_ajax'] ?? false ); }
function get_current_screen() { return $GLOBALS['c5_screen'] ?? null; }
function current_filter(): string {
	$stack = $GLOBALS['wp_current_filter'] ?? [];
	return is_array( $stack ) && ! empty( $stack ) ? (string) end( $stack ) : '';
}
function doing_filter( ?string $hook = null ): bool {
	$stack = $GLOBALS['wp_current_filter'] ?? [];
	if ( null === $hook ) {
		return ! empty( $stack );
	}
	return is_array( $stack ) && in_array( $hook, $stack, true );
}
function doing_action( ?string $hook = null ): bool { return doing_filter( $hook ); }

function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; }
function esc_html( string $text ): string { return $text; }
function esc_url_raw( string $url ): string { return trim( $url ); }
function sanitize_text_field( $str ): string { return is_scalar( $str ) ? trim( strip_tags( (string) $str ) ) : ''; }
function sanitize_key( $key ): string { return is_scalar( $key ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) : ''; }
function wp_unslash( $value ) { return $value; }
function untrailingslashit( string $v ): string { return rtrim( $v, '/\\' ); }
function trailingslashit( string $v ): string { return untrailingslashit( $v ) . '/'; }
function wp_parse_args( $args, array $defaults = [] ): array { return array_merge( $defaults, is_array( $args ) ? $args : [] ); }
function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
function wp_json_encode( $data, int $options = 0 ): string { return (string) json_encode( $data, $options ); }
function get_site_url(): string { return 'https://site.test'; }
function home_url( string $path = '' ): string { return 'https://site.test/' . ltrim( $path, '/' ); }
function current_time( string $type ): string { return 'mysql' === $type ? '2026-12-22 01:00:00' : gmdate( 'c' ); }

function get_option( string $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['c5_options'] ) ? $GLOBALS['c5_options'][ $option ] : $default;
}
function update_option( string $option, $value, $autoload = null ): bool {
	unset( $autoload );
	$GLOBALS['c5_options'][ $option ] = $value;
	return true;
}
function delete_option( string $option ): bool {
	unset( $GLOBALS['c5_options'][ $option ] );
	return true;
}
function get_transient( string $transient ) {
	return array_key_exists( $transient, $GLOBALS['c5_transients'] ) ? $GLOBALS['c5_transients'][ $transient ] : false;
}
function set_transient( string $transient, $value, int $expiration = 0 ): bool {
	$GLOBALS['c5_transients'][ $transient ]     = $value;
	$GLOBALS['c5_transient_ttls'][ $transient ] = $expiration;
	return true;
}
function delete_transient( string $transient ): bool {
	unset( $GLOBALS['c5_transients'][ $transient ], $GLOBALS['c5_transient_ttls'][ $transient ] );
	return true;
}
function get_site_transient( string $transient ) {
	return $GLOBALS['c5_site_transients'][ $transient ] ?? false;
}
function set_site_transient( string $transient, $value, int $expiration = 0 ): bool {
	unset( $expiration );
	$filtered                                    = apply_filters( 'pre_set_site_transient_' . $transient, $value, $transient );
	$GLOBALS['c5_site_transients'][ $transient ] = $filtered;
	return true;
}
function delete_site_transient( string $transient ): bool {
	unset( $GLOBALS['c5_site_transients'][ $transient ] );
	return true;
}

function add_filter( string $hook_name, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['c5_filters'][ $hook_name ][] = [
		'cb'       => $callback,
		'priority' => $priority,
		'args'     => $accepted_args,
	];
	return true;
}
function remove_filter( string $hook_name, $callback, int $priority = 10 ): bool {
	if ( empty( $GLOBALS['c5_filters'][ $hook_name ] ) ) {
		return true;
	}
	foreach ( $GLOBALS['c5_filters'][ $hook_name ] as $idx => $entry ) {
		if ( $entry['cb'] === $callback && $entry['priority'] === $priority ) {
			unset( $GLOBALS['c5_filters'][ $hook_name ][ $idx ] );
		}
	}
	return true;
}
function remove_action( string $hook_name, $callback, int $priority = 10 ): bool {
	return remove_filter( $hook_name, $callback, $priority );
}
function apply_filters( string $hook_name, $value, ...$extra ) {
	if ( empty( $GLOBALS['c5_filters'][ $hook_name ] ) ) {
		return $value;
	}
	$GLOBALS['wp_current_filter'][] = $hook_name;
	try {
		$callbacks = $GLOBALS['c5_filters'][ $hook_name ];
		usort( $callbacks, static fn( array $a, array $b ): int => $a['priority'] <=> $b['priority'] );
		$all_args = array_merge( [ $value ], $extra );
		foreach ( $callbacks as $entry ) {
			$all_args[0] = $value;
			$slice       = array_slice( $all_args, 0, max( 1, (int) $entry['args'] ) );
			$value       = call_user_func_array( $entry['cb'], $slice );
		}
		return $value;
	} finally {
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}
function add_action( string $hook_name, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['c5_actions'][ $hook_name ][] = [
		'cb'       => $callback,
		'priority' => $priority,
		'args'     => $accepted_args,
	];
	return add_filter( $hook_name, $callback, $priority, $accepted_args );
}
function do_action( string $hook_name, ...$args ): void {
	if ( empty( $GLOBALS['c5_actions'][ $hook_name ] ) ) {
		return;
	}
	$GLOBALS['wp_current_filter'][] = $hook_name;
	try {
		foreach ( $GLOBALS['c5_actions'][ $hook_name ] as $entry ) {
			call_user_func_array( $entry['cb'], array_slice( $args, 0, max( 0, (int) $entry['args'] ) ) );
		}
	} finally {
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}

function wp_next_scheduled( string $hook, array $args = [] ) {
	unset( $args );
	return $GLOBALS['c5_cron_events'][ $hook ]['timestamp'] ?? false;
}
function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
	$GLOBALS['c5_cron_schedule_count'][ $hook ] = ( $GLOBALS['c5_cron_schedule_count'][ $hook ] ?? 0 ) + 1;
	$GLOBALS['c5_cron_events'][ $hook ]         = [
		'timestamp' => $timestamp,
		'args'      => $args,
	];
	return true;
}
function wp_clear_scheduled_hook( string $hook, array $args = [] ): int {
	unset( $args );
	$had = isset( $GLOBALS['c5_cron_events'][ $hook ] ) ? 1 : 0;
	unset( $GLOBALS['c5_cron_events'][ $hook ] );
	return $had;
}

function get_plugins(): array { return $GLOBALS['c5_plugins'] ?? []; }
function wp_get_themes(): array { return $GLOBALS['c5_themes'] ?? []; }

function wp_remote_request( string $url, array $args = [] ) {
	$GLOBALS['c5_http_log'][] = [
		'url'  => $url,
		'args' => $args,
	];
	$handler  = $GLOBALS['c5_http_handler'] ?? null;
	$response = is_callable( $handler )
		? call_user_func( $handler, $url, $args )
		: new WP_Error( 'fleet_bed_blocked', 'Blocked sync HTTP in regression bed' );
	return apply_filters( 'pre_http_request', $response, $args, $url );
}
function wp_remote_get( string $url, array $args = [] ) {
	$args['method'] = 'GET';
	return wp_remote_request( $url, $args );
}
function wp_remote_retrieve_response_code( $response ): int {
	if ( is_wp_error( $response ) || ! is_array( $response ) ) {
		return 0;
	}
	return (int) ( $response['response']['code'] ?? 0 );
}
function wp_remote_retrieve_body( $response ): string {
	return ( ! is_wp_error( $response ) && is_array( $response ) ) ? (string) ( $response['body'] ?? '' ) : '';
}
function wp_remote_retrieve_header( $response, string $header ) {
	if ( is_wp_error( $response ) || ! is_array( $response ) || ! is_array( $response['headers'] ?? null ) ) {
		return '';
	}
	$needle = strtolower( $header );
	foreach ( $response['headers'] as $k => $v ) {
		if ( strtolower( (string) $k ) === $needle ) {
			return $v;
		}
	}
	return '';
}

require_once $repo_root . '/includes/Core/Loader.php';

use WPBridge\Cache\CacheManager;
use WPBridge\Cache\FallbackStrategy;
use WPBridge\Cache\HealthChecker;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\Plugin;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\UpdateSource\Handlers\UpdateInfo;
use WPBridge\UpdateSource\PluginUpdater;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;
use WPBridge\UpdateSource\ThemeUpdater;

function c5_reset(): void {
	global $pagenow;
	$pagenow                           = 'index.php';
	$_GET                              = [];
	$_POST                             = [];
	$_SERVER['SCRIPT_NAME']            = '/wp-admin/index.php';
	$GLOBALS['wp_current_filter']      = [];
	$GLOBALS['c5_options']             = [];
	$GLOBALS['c5_transients']          = [];
	$GLOBALS['c5_transient_ttls']      = [];
	$GLOBALS['c5_site_transients']     = [];
	$GLOBALS['c5_filters']             = [];
	$GLOBALS['c5_actions']             = [];
	$GLOBALS['c5_cron_events']         = [];
	$GLOBALS['c5_cron_schedule_count'] = [];
	$GLOBALS['c5_http_log']            = [];
	$GLOBALS['c5_http_handler']        = null;
	$GLOBALS['c5_is_admin']            = false;
	$GLOBALS['c5_doing_cron']          = false;
	$GLOBALS['c5_doing_ajax']          = false;
	$GLOBALS['c5_screen']              = null;
	$GLOBALS['c5_plugins']             = [
		'cyberforums-connect/cyberforums-connect.php' => [
			'Name'    => 'CyberForums Connect',
			'Version' => '1.0.0',
		],
		'wpmaps/wpmaps.php'                           => [
			'Name'    => 'WPMaps',
			'Version' => '1.5.0',
		],
		'wpbridge/wpbridge.php'                       => [
			'Name'    => 'WPBridge',
			'Version' => '1.4.0',
		],
	];
	$GLOBALS['c5_themes']              = [
		'aurora-pro' => new WP_Theme( [ 'Name' => 'Aurora Pro', 'Version' => '1.0.0' ] ),
	];

	add_filter(
		'wpbridge_pre_resolve_host',
		static fn( $pre, string $host ): array => [ '93.184.216.43' ],
		10,
		2
	);
}

$failures = 0;
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	if ( ! $condition ) {
		++$failures;
	}
};

// ===========================================================================
// 1. Routine admin_init (regression bed & normal wp-admin) -> 0 sync HTTP + async single event
// ===========================================================================
echo "=== [Wave C5-1] Routine admin_init Zero Sync HTTP & Async Cron Scheduling ===\n";
c5_reset();

$settings = new Settings();
$settings->init_defaults();

$registry = new SourceRegistry();
$registry->add(
	[
		'source_key' => 'partner-theme-source',
		'name'       => 'Partner Theme Source',
		'type'       => SourceRegistry::TYPE_JSON,
		'base_url'   => 'https://artifacts.partner.example',
		'api_url'    => 'https://artifacts.partner.example/catalog/themes/{slug}.json',
		'item_type'  => 'theme',
		'enabled'    => true,
		'metadata'   => [ 'source_type' => SourceType::JSON ],
	]
);
$item_mgr = new ItemSourceManager( $registry );
$item_mgr->set_source( 'theme:aurora-pro', 'partner-theme-source', 10 );

$plugin_updater = new PluginUpdater( $settings );
$theme_updater  = new ThemeUpdater( $settings );

// Simulate wenpai-fleet-bed-smoke.sh: WP_CLI=true + dashboard screen + admin_init firing _maybe_update_plugins/_themes.
$GLOBALS['c5_is_admin'] = true;
$GLOBALS['c5_screen']   = (object) [ 'id' => 'dashboard' ];
add_action(
	'admin_init',
	static function (): void {
		set_site_transient( 'update_plugins', (object) [ 'last_checked' => time(), 'response' => [], 'no_update' => [] ] );
		set_site_transient( 'update_themes', (object) [ 'last_checked' => time(), 'response' => [], 'no_update' => [] ] );
	}
);

do_action( 'admin_init' );
// Second admin_init before Cron executes must neither emit HTTP nor schedule duplicate events.
do_action( 'admin_init' );

$assert(
	0 === count( $GLOBALS['c5_http_log'] ),
	'C5-1a Routine admin_init emits 0 synchronous external HTTP requests for both PluginUpdater and ThemeUpdater'
);
$assert(
	false !== wp_next_scheduled( PluginUpdater::ASYNC_CRON_HOOK )
	&& 1 === ( $GLOBALS['c5_cron_schedule_count'][ PluginUpdater::ASYNC_CRON_HOOK ] ?? 0 ),
	'C5-1b PluginUpdater schedules deduplicated single event wpbridge_async_check_updates on routine admin_init cache miss'
);
$assert(
	false !== wp_next_scheduled( ThemeUpdater::ASYNC_CRON_HOOK )
	&& 1 === ( $GLOBALS['c5_cron_schedule_count'][ ThemeUpdater::ASYNC_CRON_HOOK ] ?? 0 ),
	'C5-1c ThemeUpdater schedules deduplicated single event wpbridge_async_check_theme_updates on routine admin_init cache miss'
);

// ===========================================================================
// 2. Local _stale snapshot hydration during routine admin_init (with version-upgrade guard)
// ===========================================================================
echo "=== [Wave C5-2] Local Cache & Stale Snapshot Hydration on Routine admin_init ===\n";
$cache_mgr = new CacheManager();
$cache_mgr->set(
	'update_info_plugin_' . md5( 'cyberforums-connect' . get_site_url() ) . '_stale',
	UpdateInfo::from_array(
		[
			'slug'         => 'cyberforums-connect',
			'version'      => '1.2.0',
			'download_url' => 'https://secondary.updates.example/dl/demo-1.9.0.zip',
		]
	),
	604800
);
// wpmaps is already at 1.5.0, so a stale 1.5.0 snapshot must NOT appear as an available update.
$cache_mgr->set(
	'update_info_plugin_' . md5( 'wpmaps' . get_site_url() ) . '_stale',
	UpdateInfo::from_array(
		[
			'slug'         => 'wpmaps',
			'version'      => '1.5.0',
			'download_url' => 'https://secondary.updates.example/a.zip',
		]
	),
	604800
);

do_action( 'admin_init' );
$saved_plugins_transient = get_site_transient( 'update_plugins' );
$assert(
	0 === count( $GLOBALS['c5_http_log'] )
	&& isset( $saved_plugins_transient->response['cyberforums-connect/cyberforums-connect.php'] )
	&& '1.2.0' === $saved_plugins_transient->response['cyberforums-connect/cyberforums-connect.php']->new_version
	&& ! isset( $saved_plugins_transient->response['wpmaps/wpmaps.php'] ),
	'C5-2 Routine admin_init hydrates newer _stale update snapshot locally with 0 HTTP calls and skips already-installed versions'
);

// ===========================================================================
// 3. Async WP-Cron execution performs upstream checks, retries transient failure, and populates cache
// ===========================================================================
echo "=== [Wave C5-3] Async WP-Cron Refresh & Cron MAX_RETRIES=2 Protection ===\n";
$cron_attempts = [];
$GLOBALS['c5_http_handler'] = static function ( string $url ) use ( &$cron_attempts ) {
	$cron_attempts[ $url ] = ( $cron_attempts[ $url ] ?? 0 ) + 1;
	// First attempt on cyberforums-connect fails with transient network timeout; 2nd attempt in Cron succeeds!
	if ( false !== strpos( $url, '/plugins/cyberforums-connect/' ) && 1 === $cron_attempts[ $url ] ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out' );
	}
	if ( false !== strpos( $url, '/plugins/cyberforums-connect/' ) ) {
		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => wp_json_encode(
				[
					'version'      => '1.3.0',
					'download_url' => 'https://secondary.updates.example/dl/demo-1.9.0.zip',
				]
			),
		];
	}
	if ( false !== strpos( $url, '/themes/aurora-pro' ) ) {
		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => wp_json_encode(
				[
					'version'      => '1.1.0',
					'download_url' => 'https://artifacts.partner.example/themes/aurora-pro/release-3.2.0.zip',
				]
			),
		];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode( [ 'version' => '1.5.0' ] ),
	];
};

$GLOBALS['c5_is_admin']   = false;
$GLOBALS['c5_doing_cron'] = true;
unset( $GLOBALS['c5_cron_events'][ PluginUpdater::ASYNC_CRON_HOOK ], $GLOBALS['c5_cron_events'][ ThemeUpdater::ASYNC_CRON_HOOK ] );
do_action( PluginUpdater::ASYNC_CRON_HOOK );
do_action( ThemeUpdater::ASYNC_CRON_HOOK );

$cf_url                  = 'https://updates.wenpai.net/api/v1/plugins/cyberforums-connect/info';
$after_cron_plugins      = get_site_transient( 'update_plugins' );
$after_cron_themes       = get_site_transient( 'update_themes' );
$GLOBALS['c5_doing_cron'] = false;

$assert(
	2 === ( $cron_attempts[ $cf_url ] ?? 0 )
	&& isset( $after_cron_plugins->response['cyberforums-connect/cyberforums-connect.php'] )
	&& '1.3.0' === $after_cron_plugins->response['cyberforums-connect/cyberforums-connect.php']->new_version
	&& isset( $after_cron_themes->response['aurora-pro'] )
	&& '1.1.0' === ( $after_cron_themes->response['aurora-pro']['new_version'] ?? '' ),
	'C5-3a Scheduled async WP-Cron refresh retries transient failure (2 attempts), fetches updates, and persists site transients'
);

// Subsequent routine admin_init hits warm cache: 0 new HTTP calls AND 0 new cron events scheduled!
$http_before_warm       = count( $GLOBALS['c5_http_log'] );
$GLOBALS['c5_is_admin'] = true;
do_action( 'admin_init' );
$assert(
	$http_before_warm === count( $GLOBALS['c5_http_log'] )
	&& false === wp_next_scheduled( PluginUpdater::ASYNC_CRON_HOOK ),
	'C5-3b Routine admin_init with warm cache emits 0 HTTP calls and schedules 0 redundant async Cron events'
);

// ===========================================================================
// 4. Manual force-check=1 & Non-Cron FallbackStrategy: 0 sync retries + multi-source failover + cooldown
// ===========================================================================
echo "=== [Wave C5-4] Manual force-check=1 & Non-Cron Zero Sync Retry + Failover ===\n";
c5_reset();

$fb_settings = new Settings();
$fb_settings->init_defaults();
$fb_registry = new SourceRegistry();
$fb_registry->add(
	[
		'source_key' => 'primary-flaky',
		'name'       => 'Primary Flaky Source',
		'type'       => SourceRegistry::TYPE_JSON,
		'base_url'   => 'https://primary.updates.example',
		'api_url'    => 'https://primary.updates.example/v1/plugins/{slug}',
		'priority'   => 5,
		'enabled'    => true,
		'metadata'   => [ 'source_type' => SourceType::JSON ],
	]
);
$fb_registry->add(
	[
		'source_key' => 'secondary-healthy',
		'name'       => 'Secondary Healthy Source',
		'type'       => SourceRegistry::TYPE_JSON,
		'base_url'   => 'https://secondary.updates.example',
		'api_url'    => 'https://secondary.updates.example/v1/plugins/{slug}',
		'priority'   => 15,
		'enabled'    => true,
		'metadata'   => [ 'source_type' => SourceType::JSON ],
	]
);
$fb_item_mgr = new ItemSourceManager( $fb_registry );
$fb_item_mgr->set_source( 'plugin:cyberforums-connect/cyberforums-connect.php', 'primary-flaky', 100 );
$fb_item_mgr->set_source( 'plugin:cyberforums-connect/cyberforums-connect.php', 'secondary-healthy', 50 );
$fb_item_mgr->set_source( 'plugin:wpmaps/wpmaps.php', 'primary-flaky', 100 );
$fb_item_mgr->set_source( 'plugin:wpmaps/wpmaps.php', 'secondary-healthy', 50 );

$manual_updater = new PluginUpdater( $fb_settings );
$health_checker = new HealthChecker();

$primary_admin_hits   = 0;
$secondary_admin_hits = 0;
$GLOBALS['c5_http_handler'] = static function ( string $url ) use ( &$primary_admin_hits, &$secondary_admin_hits ) {
	if ( 0 === strpos( $url, 'https://primary.updates.example/' ) ) {
		++$primary_admin_hits;
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10000 ms' );
	}
	++$secondary_admin_hits;
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode(
			[
				'version'      => '1.9.0',
				'download_url' => 'https://secondary.updates.example/dl/demo-1.9.0.zip',
			]
		),
	];
};

// Simulate interactive admin manual check: wp-admin/update-core.php?force-check=1 (non-Cron!)
global $pagenow;
$pagenow                = 'update-core.php';
$_SERVER['SCRIPT_NAME'] = '/wp-admin/update-core.php';
$_GET['force-check']    = '1';
$GLOBALS['c5_is_admin'] = true;

// Simulate WordPress wp_update_plugins() saving update_plugins twice within the same force-check=1 request.
set_site_transient( 'update_plugins', (object) [ 'last_checked' => time(), 'response' => [] ] );
set_site_transient( 'update_plugins', get_site_transient( 'update_plugins' ) );
$manual_transient = get_site_transient( 'update_plugins' );

$assert(
	FallbackStrategy::NON_CRON_MAX_ATTEMPTS === $primary_admin_hits
	&& $health_checker->is_in_cooldown( 'primary-flaky' )
	&& 2 === $secondary_admin_hits
	&& isset( $manual_transient->response['cyberforums-connect/cyberforums-connect.php'] )
	&& '1.9.0' === $manual_transient->response['cyberforums-connect/cyberforums-connect.php']->new_version,
	'C5-4a Manual force-check=1 performs 0 consecutive retries on dead primary (1 hit total), trips cooldown, fails over to secondary, and deduplicates double save in same request'
);

// Explicit AJAX wp_ajax_update-plugin also runs synchronously without deferring.
c5_reset();
$ajax_settings = new Settings();
$ajax_settings->init_defaults();
$ajax_updater               = new PluginUpdater( $ajax_settings );
$GLOBALS['c5_is_admin']     = true;
$GLOBALS['c5_doing_ajax']   = true;
$pagenow                    = 'admin-ajax.php';
$_SERVER['SCRIPT_NAME']     = '/wp-admin/admin-ajax.php';
$_POST['action']            = 'update-plugin';
$ajax_hits                  = 0;
$GLOBALS['c5_http_handler'] = static function () use ( &$ajax_hits ): array {
	++$ajax_hits;
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode( [ 'version' => '1.0.0' ] ),
	];
};
set_site_transient( 'update_plugins', (object) [ 'response' => [] ] );
$assert(
	2 === $ajax_hits && false === wp_next_scheduled( PluginUpdater::ASYNC_CRON_HOOK ),
	'C5-4b Explicit wp_ajax_update-plugin executes synchronous update lookup without scheduling background deferral'
);

// ===========================================================================
// 5. Administrative HTTP blocks (fleet_bed_blocked / http_request_not_executed) never retry even in Cron
// ===========================================================================
echo "=== [Wave C5-5] Non-Retryable Administrative HTTP Blocks & Deactivation Cleanup ===\n";
c5_reset();
$GLOBALS['c5_doing_cron'] = true;
$blocked_src              = SourceModel::from_array(
	[
		'id'      => 'blocked-cron-src',
		'name'    => 'Blocked Cron Source',
		'type'    => SourceType::JSON,
		'api_url' => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
		'enabled' => true,
	]
);
$blocked_hits = 0;
$GLOBALS['c5_http_handler'] = static function () use ( &$blocked_hits ): WP_Error {
	++$blocked_hits;
	return new WP_Error( 'http_request_not_executed', 'User has blocked requests through HTTP.' );
};
$cron_fb = new FallbackStrategy( new Settings() );
$cron_fb->execute_with_fallback(
	[ $blocked_src ],
	static fn( SourceModel $s ) => $s->get_handler()->check_update( 'wpmaps', '1.5.0' ),
	'blocked_test'
);
$assert(
	1 === $blocked_hits && ( new HealthChecker() )->is_in_cooldown( 'blocked-cron-src' ),
	'C5-5a WP_HTTP_BLOCK_EXTERNAL (http_request_not_executed) does not retry even during Cron and enters cooldown immediately'
);

// Deactivation clears scheduled async plugin and theme check hooks.
wp_schedule_single_event( time(), PluginUpdater::ASYNC_CRON_HOOK );
wp_schedule_single_event( time(), ThemeUpdater::ASYNC_CRON_HOOK );
Plugin::deactivate();
$assert(
	false === wp_next_scheduled( PluginUpdater::ASYNC_CRON_HOOK )
	&& false === wp_next_scheduled( ThemeUpdater::ASYNC_CRON_HOOK ),
	'C5-5b Plugin::deactivate() clears both wpbridge_async_check_updates and wpbridge_async_check_theme_updates hooks'
);

if ( $failures > 0 ) {
	echo "Wave C5 unit tests failed: {$failures}\n";
	exit( 1 );
}
echo "All Wave C5 assertions passed.\n";
