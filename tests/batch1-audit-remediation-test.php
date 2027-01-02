<?php
/**
 * Batch 1 comprehensive backend, link, security, and performance audit remediation tests.
 *
 * Covers:
 * - [CRIT-1] SourceModel auth_scheme (bearer, basic, hmac, api_key) & legacy compatibility
 * - [CRIT-2 + HIGH-5 + HIGH-10] Generalized PluginUpdater & ThemeUpdater authenticated download,
 *   JIT presigned URL exchange, PackageIntegrityVerifier parity, and BridgeClient safe 302 redirects
 * - [CRIT-3] Dual-option split fix (AdminPage sync, lossless BRIDGE_SERVER/slug/metadata/auth_type,
 *   unified SourceManager/SourceRegistry reads, explicit autoload=false)
 * - [CRIT-4 + HIGH-8] Circuit breaker cooldown, RemoteConfig 5-min negative cache,
 *   async AutoMatcher admin_init non-blocking cron, and HubSpokeController flag-off cron guard
 * - [HIGH-6 + HIGH-9] Zero bare download_url() in includes/, Zip Slip / symlink / size cap checks,
 *   and ConfigManager::export(false) recursive secret redaction + import() autoload=false
 *
 * Usage:
 *   php -dauto_prepend_file="$PWD/tests/sodium-polyfill.php" tests/batch1-audit-remediation-test.php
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
	define( 'WPBRIDGE_VERSION', '1.3.0' );
}
if ( ! defined( 'WPBRIDGE_BASENAME' ) ) {
	define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'wpbridge-batch1-test-auth-key-0123456789abcdef0123456789abcdef' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'wpbridge-batch1-test-secure-key-0123456789abcdef0123456789abcdef' );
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

// ---------------------------------------------------------------------------
// Minimal WordPress runtime harness for offline integration testing
// ---------------------------------------------------------------------------

class WP_Error {
	/** @var string */
	private $code;
	/** @var string */
	private $message;
	/** @var mixed */
	private $data;

	/**
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param mixed  $data    Optional error data.
	 */
	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	/** @return mixed */
	public function get_error_data() {
		return $this->data;
	}
}

class WP_Theme {
	/** @var array<string, string> */
	private $headers;

	/** @param array<string, string> $headers */
	public function __construct( array $headers ) {
		$this->headers = $headers;
	}

	/** @return string */
	public function get( string $key ) {
		return $this->headers[ $key ] ?? '';
	}
}

class Batch1Wpdb {
	/** @var string */
	public $options = 'wp_options';
	/** @var string */
	public $sitemeta = 'wp_sitemeta';

	public function esc_like( string $text ): string {
		return $text;
	}

	public function prepare( string $query, ...$args ): string {
		unset( $args );
		return $query;
	}

	public function get_var( string $query ): string {
		unset( $query );
		return '1';
	}

	public function get_col( string $query ): array {
		unset( $query );
		return [];
	}

	public function query( string $query ): int {
		if ( false !== strpos( $query, 'DELETE FROM' ) && false !== strpos( $query, '_transient_' ) ) {
			$GLOBALS['b1_transients'] = [];
		}
		return 0;
	}
}
$GLOBALS['wpdb'] = new Batch1Wpdb();

function wp_using_ext_object_cache(): bool {
	return false;
}
function untrailingslashit( string $value ): string {
	return rtrim( $value, '/\\' );
}
function trailingslashit( string $value ): string {
	return untrailingslashit( $value ) . '/';
}

$GLOBALS['b1_options']          = [];
$GLOBALS['b1_site_options']     = [];
$GLOBALS['b1_option_autoloads'] = [];
$GLOBALS['b1_transients']       = [];
$GLOBALS['b1_transient_ttls']   = [];
$GLOBALS['b1_site_transients']  = [];
$GLOBALS['b1_filters']          = [];
$GLOBALS['b1_actions']          = [];
$GLOBALS['b1_cron_events']      = [];
$GLOBALS['b1_http_handler']     = null;
$GLOBALS['b1_http_log']         = [];
$GLOBALS['b1_host_ips']         = [];
$GLOBALS['b1_plugins']          = [];
$GLOBALS['b1_themes']           = [];
$GLOBALS['b1_is_multisite']     = false;
$GLOBALS['b1_json_response']    = null;

function b1_reset_state(): void {
	$GLOBALS['b1_options']          = [];
	$GLOBALS['b1_site_options']     = [];
	$GLOBALS['b1_option_autoloads'] = [];
	$GLOBALS['b1_transients']       = [];
	$GLOBALS['b1_transient_ttls']   = [];
	$GLOBALS['b1_site_transients']  = [];
	$GLOBALS['b1_filters']          = [];
	$GLOBALS['b1_actions']          = [];
	$GLOBALS['b1_cron_events']      = [];
	$GLOBALS['b1_http_handler']     = null;
	$GLOBALS['b1_http_log']         = [];
	$GLOBALS['b1_plugins']          = [];
	$GLOBALS['b1_themes']           = [];
	$GLOBALS['b1_is_multisite']     = false;
	$GLOBALS['b1_json_response']    = null;
	$GLOBALS['b1_host_ips']         = [
		'artifacts.partner.example' => [ '93.184.216.34' ],
		'api.partner.example'       => [ '93.184.216.34' ],
		'cdn.partner-oss.example'   => [ '93.184.216.35' ],
		'bridge.vendor.example'     => [ '93.184.216.36' ],
		'edge.bridge-cdn.example'   => [ '93.184.216.37' ],
		'oss-bucket.cdn.example'    => [ '93.184.216.38' ],
		'primary.updates.example'   => [ '93.184.216.39' ],
		'secondary.updates.example' => [ '93.184.216.40' ],
		'mirror.updates.example'    => [ '93.184.216.41' ],
		'wpcy.com'                  => [ '93.184.216.42' ],
		'updates.wenpai.net'        => [ '93.184.216.43' ],
		'gitlab.partner.example'    => [ '93.184.216.44' ],
		'api.github.com'            => [ '93.184.216.45' ],
		'internal-ssrf.example'     => [ '127.0.0.1' ],
		'metadata-ssrf.example'     => [ '169.254.169.254' ],
	];

	add_filter(
		'wpbridge_pre_resolve_host',
		static function ( $pre, string $host ) {
			unset( $pre );
			$lower = strtolower( $host );
			if ( isset( $GLOBALS['b1_host_ips'][ $lower ] ) ) {
				return $GLOBALS['b1_host_ips'][ $lower ];
			}
			if ( filter_var( $lower, FILTER_VALIDATE_IP ) ) {
				return [ $lower ];
			}
			return [ '93.184.216.50' ];
		},
		10,
		2
	);
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}
function is_multisite(): bool {
	return (bool) $GLOBALS['b1_is_multisite'];
}
function __( $text, $domain = 'default' ): string {
	unset( $domain );
	return (string) $text;
}
function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html__( $text, $domain = 'default' ): string {
	unset( $domain );
	return esc_html( $text );
}
function esc_attr( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ): string {
	return trim( (string) $url );
}
function esc_url_raw( $url ): string {
	return trim( (string) $url );
}
function sanitize_text_field( $str ): string {
	return trim( strip_tags( (string) $str ) );
}
function sanitize_key( $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_title( $title ): string {
	return strtolower( trim( preg_replace( '/[^a-zA-Z0-9._-]+/', '-', (string) $title ), '-' ) );
}
function sanitize_file_name( $filename ): string {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $filename ) );
}
function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_parse_url( $url, int $component = -1 ) {
	return parse_url( (string) $url, $component );
}
function wp_parse_args( $args, array $defaults = [] ): array {
	if ( is_object( $args ) ) {
		$args = get_object_vars( $args );
	}
	if ( ! is_array( $args ) ) {
		parse_str( (string) $args, $args );
	}
	return array_merge( $defaults, $args );
}
function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}
function wp_salt( string $scheme = 'auth' ): string {
	return 'wpbridge-batch1-salt-' . $scheme . '-0123456789abcdef';
}
function wp_generate_uuid4(): string {
	$bytes    = random_bytes( 16 );
	$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
	$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
}
function wp_generate_password( int $length = 12, bool $special_chars = true ): string {
	unset( $special_chars );
	return substr( bin2hex( random_bytes( max( 8, $length ) ) ), 0, $length );
}
function current_time( string $type, bool $gmt = false ) {
	unset( $gmt );
	if ( 'timestamp' === $type || 'U' === $type ) {
		return time();
	}
	return gmdate( 'Y-m-d H:i:s' );
}
function home_url( string $path = '' ): string {
	return 'https://site.example' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
}
function get_site_url(): string {
	return 'https://site.example';
}
function admin_url( string $path = '' ): string {
	return 'https://site.example/wp-admin/' . ltrim( $path, '/' );
}
function get_bloginfo( string $show = '' ): string {
	return 'version' === $show ? '6.7.1' : 'WPBridge Test Site';
}
function current_user_can( string $capability ): bool {
	unset( $capability );
	return true;
}
function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ): int {
	unset( $action, $query_arg, $stop );
	return 1;
}
function wp_send_json_success( $data = null ): void {
	$GLOBALS['b1_json_response'] = [ 'success' => true, 'data' => $data ];
}
function wp_send_json_error( $data = null ): void {
	$GLOBALS['b1_json_response'] = [ 'success' => false, 'data' => $data ];
}
function wp_tempnam( string $filename = '' ): string {
	unset( $filename );
	$tmp = tempnam( sys_get_temp_dir(), 'wpb-b1-' );
	return is_string( $tmp ) ? $tmp : ( sys_get_temp_dir() . '/wpb-b1-' . uniqid( '', true ) );
}
function wp_delete_file( string $file ): void {
	if ( '' !== $file && ! is_link( $file ) && file_exists( $file ) ) {
		@unlink( $file );
	}
}
function size_format( $bytes, int $decimals = 0 ): string {
	return number_format( (float) $bytes, $decimals ) . ' B';
}
function wp_mkdir_p( string $target ): bool {
	return is_dir( $target ) || @mkdir( $target, 0755, true );
}

function get_option( string $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['b1_options'] ) ? $GLOBALS['b1_options'][ $option ] : $default;
}
function update_option( string $option, $value, $autoload = null ): bool {
	$GLOBALS['b1_option_autoloads'][] = [ $option, $autoload ];
	$GLOBALS['b1_options'][ $option ] = $value;
	return true;
}
function add_option( string $option, $value = '', string $deprecated = '', $autoload = 'yes' ): bool {
	unset( $deprecated );
	if ( array_key_exists( $option, $GLOBALS['b1_options'] ) ) {
		return false;
	}
	$GLOBALS['b1_option_autoloads'][] = [ $option, $autoload ];
	$GLOBALS['b1_options'][ $option ] = $value;
	return true;
}
function delete_option( string $option ): bool {
	unset( $GLOBALS['b1_options'][ $option ] );
	return true;
}
function get_site_option( string $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['b1_site_options'] ) ? $GLOBALS['b1_site_options'][ $option ] : $default;
}
function update_site_option( string $option, $value ): bool {
	$GLOBALS['b1_site_options'][ $option ] = $value;
	return true;
}
function delete_site_option( string $option ): bool {
	unset( $GLOBALS['b1_site_options'][ $option ] );
	return true;
}

function get_transient( string $transient ) {
	return $GLOBALS['b1_transients'][ $transient ] ?? false;
}
function set_transient( string $transient, $value, int $expiration = 0 ): bool {
	$GLOBALS['b1_transients'][ $transient ]     = $value;
	$GLOBALS['b1_transient_ttls'][ $transient ] = $expiration;
	return true;
}
function delete_transient( string $transient ): bool {
	unset( $GLOBALS['b1_transients'][ $transient ], $GLOBALS['b1_transient_ttls'][ $transient ] );
	return true;
}
function get_site_transient( string $transient ) {
	return $GLOBALS['b1_site_transients'][ $transient ] ?? false;
}
function set_site_transient( string $transient, $value, int $expiration = 0 ): bool {
	unset( $expiration );
	$GLOBALS['b1_site_transients'][ $transient ] = $value;
	return true;
}
function delete_site_transient( string $transient ): bool {
	unset( $GLOBALS['b1_site_transients'][ $transient ] );
	return true;
}

function add_filter( string $hook_name, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['b1_filters'][ $hook_name ][] = [
		'cb'       => $callback,
		'priority' => $priority,
		'args'     => $accepted_args,
	];
	return true;
}
function remove_filter( string $hook_name, $callback, int $priority = 10 ): bool {
	if ( empty( $GLOBALS['b1_filters'][ $hook_name ] ) ) {
		return true;
	}
	foreach ( $GLOBALS['b1_filters'][ $hook_name ] as $idx => $entry ) {
		if ( $entry['cb'] === $callback && $entry['priority'] === $priority ) {
			unset( $GLOBALS['b1_filters'][ $hook_name ][ $idx ] );
		}
	}
	return true;
}
function apply_filters( string $hook_name, $value, ...$extra ) {
	if ( empty( $GLOBALS['b1_filters'][ $hook_name ] ) ) {
		return $value;
	}
	$callbacks = $GLOBALS['b1_filters'][ $hook_name ];
	usort(
		$callbacks,
		static function ( array $a, array $b ): int {
			return $a['priority'] <=> $b['priority'];
		}
	);
	$all_args = array_merge( [ $value ], $extra );
	foreach ( $callbacks as $entry ) {
		$all_args[0] = $value;
		$slice       = array_slice( $all_args, 0, max( 1, (int) $entry['args'] ) );
		$value       = call_user_func_array( $entry['cb'], $slice );
	}
	return $value;
}
function add_action( string $hook_name, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['b1_actions'][ $hook_name ][] = [
		'cb'       => $callback,
		'priority' => $priority,
		'args'     => $accepted_args,
	];
	return add_filter( $hook_name, $callback, $priority, $accepted_args );
}
function remove_action( string $hook_name, $callback, int $priority = 10 ): bool {
	return remove_filter( $hook_name, $callback, $priority );
}
function do_action( string $hook_name, ...$args ): void {
	if ( empty( $GLOBALS['b1_actions'][ $hook_name ] ) ) {
		return;
	}
	foreach ( $GLOBALS['b1_actions'][ $hook_name ] as $entry ) {
		call_user_func_array( $entry['cb'], array_slice( $args, 0, max( 0, (int) $entry['args'] ) ) );
	}
}

function wp_next_scheduled( string $hook, array $args = [] ) {
	unset( $args );
	return $GLOBALS['b1_cron_events'][ $hook ]['timestamp'] ?? false;
}
function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
	$GLOBALS['b1_cron_events'][ $hook ] = [
		'type'      => 'single',
		'timestamp' => $timestamp,
		'args'      => $args,
	];
	return true;
}
function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = [] ): bool {
	$GLOBALS['b1_cron_events'][ $hook ] = [
		'type'       => 'recurring',
		'recurrence' => $recurrence,
		'timestamp'  => $timestamp,
		'args'       => $args,
	];
	return true;
}
function wp_unschedule_event( int $timestamp, string $hook, array $args = [] ): bool {
	unset( $timestamp, $args );
	unset( $GLOBALS['b1_cron_events'][ $hook ] );
	return true;
}
function wp_clear_scheduled_hook( string $hook, array $args = [] ): int {
	unset( $args );
	$had = isset( $GLOBALS['b1_cron_events'][ $hook ] ) ? 1 : 0;
	unset( $GLOBALS['b1_cron_events'][ $hook ] );
	return $had;
}

function get_plugins(): array {
	return $GLOBALS['b1_plugins'];
}
function wp_get_themes(): array {
	return $GLOBALS['b1_themes'];
}

function wp_remote_request( string $url, array $args = [] ) {
	$GLOBALS['b1_http_log'][] = [
		'url'  => $url,
		'args' => $args,
	];

	$handler  = $GLOBALS['b1_http_handler'];
	$response = is_callable( $handler )
		? call_user_func( $handler, $url, $args )
		: new WP_Error( 'http_request_failed', 'No mock HTTP handler configured for ' . $url );

	// Trigger pre_http_request so SafeHttpClient marks preempted transport cleanly without opening sockets.
	$preempt = apply_filters( 'pre_http_request', $response, $args, $url );
	if ( ! is_wp_error( $preempt ) && ! empty( $args['stream'] ) && ! empty( $args['filename'] ) && is_string( $args['filename'] ) ) {
		$body  = isset( $preempt['body'] ) ? (string) $preempt['body'] : '';
		$limit = isset( $args['limit_response_size'] ) && (int) $args['limit_response_size'] > 0
			? (int) $args['limit_response_size']
			: 0;
		if ( $limit > 0 && strlen( $body ) > $limit ) {
			$body = substr( $body, 0, $limit );
		}
		$status = (int) ( $preempt['response']['code'] ?? 0 );
		if ( ! in_array( $status, [ 301, 302, 303, 307, 308 ], true ) ) {
			file_put_contents( $args['filename'], $body );
		}
	}
	return $preempt;
}
function wp_remote_get( string $url, array $args = [] ) {
	$args['method'] = 'GET';
	return wp_remote_request( $url, $args );
}
function wp_remote_post( string $url, array $args = [] ) {
	$args['method'] = 'POST';
	return wp_remote_request( $url, $args );
}
function wp_remote_retrieve_response_code( $response ): int {
	if ( is_wp_error( $response ) || ! is_array( $response ) ) {
		return 0;
	}
	return (int) ( $response['response']['code'] ?? $response['code'] ?? 0 );
}
function wp_remote_retrieve_body( $response ): string {
	if ( is_wp_error( $response ) || ! is_array( $response ) ) {
		return '';
	}
	return (string) ( $response['body'] ?? '' );
}
function wp_remote_retrieve_header( $response, string $header ) {
	if ( is_wp_error( $response ) || ! is_array( $response ) ) {
		return '';
	}
	$headers = $response['headers'] ?? [];
	if ( ! is_array( $headers ) ) {
		return '';
	}
	$needle = strtolower( $header );
	foreach ( $headers as $k => $v ) {
		if ( strtolower( (string) $k ) === $needle ) {
			return $v;
		}
	}
	return '';
}

// Register PSR-4 autoloader for WPBridge\ -> includes/
spl_autoload_register(
	static function ( string $class ) use ( $repo_root ): void {
		$prefix = 'WPBridge\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$rel  = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) );
		$path = $repo_root . '/includes/' . $rel . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

use WPBridge\Admin\AdminPage;
use WPBridge\Cache\CacheManager;
use WPBridge\Cache\FallbackStrategy;
use WPBridge\Cache\HealthChecker;
use WPBridge\Commercial\AutoMatcher;
use WPBridge\Commercial\BridgeClient;
use WPBridge\Commercial\Vendors\VendorManager;
use WPBridge\Core\ConfigManager;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Core\VersionLock;
use WPBridge\Security\Encryption;
use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\UpdateSource\PluginUpdater;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceResolver;
use WPBridge\UpdateSource\SourceType;
use WPBridge\UpdateSource\ThemeUpdater;

// ---------------------------------------------------------------------------
// Assertion & ZIP fixture helpers
// ---------------------------------------------------------------------------

$failures   = 0;
$assertions = 0;
$temp_files = [];

$assert = static function ( bool $cond, string $message ) use ( &$failures, &$assertions ): void {
	++$assertions;
	if ( $cond ) {
		echo "[PASS] {$message}\n";
		return;
	}
	echo "[FAIL] {$message}\n";
	++$failures;
};

/**
 * Create a temporary ZIP archive from entry map [name => content] and optional external attributes.
 *
 * @param array<string, string> $entries
 * @param array<string, array{opsys:int, attr:int}> $ext_attrs
 * @return string Path to created ZIP file.
 */
$build_zip_file = static function ( array $entries, array $ext_attrs = [] ) use ( &$temp_files ): string {
	$path = wp_tempnam( 'fixture.zip' );
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Unable to create test ZIP fixture: ' . $path );
	}
	foreach ( $entries as $name => $content ) {
		$zip->addFromString( $name, $content );
		if ( isset( $ext_attrs[ $name ] ) ) {
			$zip->setExternalAttributesName(
				$name,
				$ext_attrs[ $name ]['opsys'],
				$ext_attrs[ $name ]['attr']
			);
		}
	}
	$zip->close();
	$temp_files[] = $path;
	return $path;
};

$b64url = static function ( string $raw ): string {
	return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
};

$sign_artifact = static function ( string $slug, string $version, string $file_name, string $zip_bytes, string $secret_key, string $kid = 'batch1-2026' ) use ( $b64url ): array {
	$sha256    = hash( 'sha256', $zip_bytes );
	$signed_at = '2026-12-09T00:00:00Z';
	$canonical = "WENPAI-RELEASE-SIGNATURE-V1\nslug:{$slug}\nversion:{$version}\nfile:{$file_name}\nsize:" . strlen( $zip_bytes ) . "\nsha256:{$sha256}\nsigned_at:{$signed_at}\n";
	$sig       = $b64url( sodium_crypto_sign_detached( $canonical, $secret_key ) );
	return [
		'sha256'             => $sha256,
		'signature_scheme'   => 'ed25519',
		'signature_kid'      => $kid,
		'signature'          => $sig,
		'signature_required' => true,
		'artifact_file'      => $file_name,
		'artifact_size'      => strlen( $zip_bytes ),
		'artifact_signed_at' => $signed_at,
	];
};

$keypair    = sodium_crypto_sign_seed_keypair( str_repeat( "\x55", SODIUM_CRYPTO_SIGN_SEEDBYTES ) );
$public_key = $b64url( sodium_crypto_sign_publickey( $keypair ) );
$secret_key = sodium_crypto_sign_secretkey( $keypair );
$keyring    = [
	'batch1-2026' => [
		'public_key' => $public_key,
		'status'     => 'active',
		'not_before' => '2026-01-01T00:00:00Z',
	],
];

// ===========================================================================
// 1. [CRIT-1] SourceModel Custom Auth Scheme Extension
// ===========================================================================
echo "=== [CRIT-1] SourceModel Custom Auth Schemes ===\n";
b1_reset_state();

// 1a. Bearer scheme
$bearer_src = SourceModel::from_array(
	[
		'id'         => 'src-bearer',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/updates',
		'auth_token' => Encryption::encrypt( 'jwt-secret-' . 'token-123' ),
		'metadata'   => [ 'auth_scheme' => 'bearer' ],
	]
);
$bearer_headers = $bearer_src->get_headers();
$assert(
	( $bearer_headers['Authorization'] ?? '' ) === 'Bearer ' . 'jwt-secret-' . 'token-123' && ! isset( $bearer_headers['X-API-Key'] ),
	'CRIT-1 bearer scheme emits Authorization: Bearer without hardcoded X-API-Key'
);

// 1b. Basic scheme (user:pass, auth_user metadata, pre-encoded base64)
$basic_colon = SourceModel::from_array(
	[
		'id'         => 'src-basic-1',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/updates',
		'auth_token' => Encryption::encrypt( 'deploy_user:' . 's3cr3t' . 'Pass!' ),
		'metadata'   => [ 'auth_scheme' => 'basic' ],
	]
);
$assert(
	( $basic_colon->get_headers()['Authorization'] ?? '' ) === 'Basic ' . base64_encode( 'deploy_user:' . 's3cr3t' . 'Pass!' ),
	'CRIT-1 basic scheme encodes user:pass credentials cleanly'
);

$basic_meta_user = SourceModel::from_array(
	[
		'id'         => 'src-basic-2',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/updates',
		'auth_token' => Encryption::encrypt( 'app-pw-' . 'xyz' ),
		'metadata'   => [
			'auth_scheme' => 'basic',
			'auth_user'   => 'org_bot',
		],
	]
);
$assert(
	( $basic_meta_user->get_headers()['Authorization'] ?? '' ) === 'Basic ' . base64_encode( 'org_bot:' . 'app-pw-' . 'xyz' ),
	'CRIT-1 basic scheme combines metadata[auth_user] with secret password'
);

$pre_b64   = base64_encode( 'already:encoded-pair' );
$basic_pre = SourceModel::from_array(
	[
		'id'         => 'src-basic-3',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/updates',
		'auth_token' => Encryption::encrypt( $pre_b64 ),
		'metadata'   => [ 'auth_scheme' => 'basic' ],
	]
);
$assert(
	( $basic_pre->get_headers()['Authorization'] ?? '' ) === 'Basic ' . $pre_b64,
	'CRIT-1 basic scheme preserves pre-encoded base64 user:pass credentials without double-encoding'
);

// 1c. HMAC scheme + canonical verification + AbstractHandler request binding
$hmac_secret = 'hmac-signing-' . 'secret-key-998877';
$hmac_src    = SourceModel::from_array(
	[
		'id'         => 'src-hmac',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/plugins/{slug}',
		'auth_token' => Encryption::encrypt( $hmac_secret ),
		'metadata'   => [
			'auth_scheme' => 'hmac',
			'hmac_algo'   => 'sha256',
			'hmac_key_id' => 'partner-key-01',
		],
	]
);
$target_url   = 'https://api.partner.example/v1/plugins/acme-pro';
$hmac_headers = $hmac_src->get_headers( $target_url, 'GET', '' );
$ts           = $hmac_headers['X-WPBridge-Timestamp'] ?? '';
$nonce        = $hmac_headers['X-WPBridge-Nonce'] ?? '';
$expected_sig = 'sha256=' . hash_hmac( 'sha256', "{$ts}\n{$nonce}\nGET\n{$target_url}\n" . hash( 'sha256', '' ), $hmac_secret );
$assert(
	'' !== $ts && '' !== $nonce
	&& ( $hmac_headers['X-WPBridge-Signature'] ?? '' ) === $expected_sig
	&& ( $hmac_headers['X-WPBridge-Key-Id'] ?? '' ) === 'partner-key-01'
	&& ! isset( $hmac_headers['X-API-Key'] ),
	'CRIT-1 hmac scheme signs canonical {timestamp}\\n{nonce}\\n{METHOD}\\n{url}\\n{body_sha256} payload and sets key-id'
);

$captured_hmac_req = null;
$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( &$captured_hmac_req ): array {
	$captured_hmac_req = [ 'url' => $url, 'args' => $args ];
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode( [ 'version' => '2.0.0', 'download_url' => 'https://api.partner.example/dl/acme-pro.zip' ] ),
	];
};
$hmac_info  = $hmac_src->get_handler()->get_info( 'acme-pro', 'plugin' );
$sent_hdrs  = $captured_hmac_req['args']['headers'] ?? [];
$recomputed = 'sha256=' . hash_hmac(
	'sha256',
	( $sent_hdrs['X-WPBridge-Timestamp'] ?? '' ) . "\n" . ( $sent_hdrs['X-WPBridge-Nonce'] ?? '' ) . "\nGET\nhttps://api.partner.example/v1/plugins/acme-pro\n" . hash( 'sha256', '' ),
	$hmac_secret
);
$assert(
	is_array( $hmac_info ) && '2.0.0' === ( $hmac_info['version'] ?? '' ) && ( $sent_hdrs['X-WPBridge-Signature'] ?? '' ) === $recomputed,
	'CRIT-1 AbstractHandler::request binds exact resolved URL & HTTP method into HMAC request signature'
);

// 1d. api_key scheme (default X-API-Key, custom header name, CRLF/injection protection)
$custom_key_src = SourceModel::from_array(
	[
		'id'         => 'src-apikey-custom',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/updates',
		'auth_token' => Encryption::encrypt( "tok_live_abc\r\nInjected-Header: evil" ),
		'metadata'   => [
			'auth_scheme' => 'api_key',
			'auth_header' => 'X-Partner-Token',
		],
	]
);
$ck_headers = $custom_key_src->get_headers();
$assert(
	( $ck_headers['X-Partner-Token'] ?? '' ) === 'tok_live_abcInjected-Header: evil'
	&& false === strpos( $ck_headers['X-Partner-Token'] ?? '', "\r" )
	&& false === strpos( $ck_headers['X-Partner-Token'] ?? '', "\n" )
	&& ! isset( $ck_headers['X-API-Key'] ),
	'CRIT-1 api_key scheme supports custom auth_header and strips CRLF header injection characters'
);

// 1e. Legacy default compatibility (JSON -> X-API-Key, GitHub -> token, GitLab -> PRIVATE-TOKEN vs explicit bearer)
$legacy_json = SourceModel::from_array(
	[
		'id'         => 'src-legacy-json',
		'type'       => SourceType::JSON,
		'api_url'    => 'https://api.partner.example/v1/updates',
		'auth_token' => Encryption::encrypt( 'legacy-key-001' ),
	]
);
$legacy_gh = SourceModel::from_array(
	[
		'id'         => 'src-legacy-gh',
		'type'       => SourceType::GITHUB,
		'api_url'    => 'https://api.github.com/repos/org/repo',
		'auth_token' => Encryption::encrypt( 'ghp_' . 'legacy123' ),
	]
);
$legacy_gl = SourceModel::from_array(
	[
		'id'         => 'src-legacy-gl',
		'type'       => SourceType::GITLAB,
		'api_url'    => 'https://gitlab.partner.example/api/v4/projects/12',
		'auth_token' => Encryption::encrypt( 'glpat-' . 'legacy' ),
	]
);
$bearer_gl = SourceModel::from_array(
	[
		'id'         => 'src-bearer-gl',
		'type'       => SourceType::GITLAB,
		'api_url'    => 'https://gitlab.partner.example/api/v4/projects/12',
		'auth_token' => Encryption::encrypt( 'gl-oauth-' . 'bearer' ),
		'metadata'   => [ 'auth_scheme' => 'bearer' ],
	]
);

$captured_gl_default = null;
$captured_gl_bearer  = null;
$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( &$captured_gl_default ): array {
	unset( $url );
	$captured_gl_default = $args['headers'] ?? [];
	return [ 'response' => [ 'code' => 200 ], 'body' => '[]', 'headers' => [] ];
};
$legacy_gl->get_handler()->get_info( 'demo', 'plugin' );

$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( &$captured_gl_bearer ): array {
	unset( $url );
	$captured_gl_bearer = $args['headers'] ?? [];
	return [ 'response' => [ 'code' => 200 ], 'body' => '[]', 'headers' => [] ];
};
$bearer_gl->get_handler()->get_info( 'demo', 'plugin' );

$assert(
	( $legacy_json->get_headers()['X-API-Key'] ?? '' ) === 'legacy-key-001'
	&& ( $legacy_gh->get_headers()['Authorization'] ?? '' ) === 'token ' . 'ghp_' . 'legacy123'
	&& ( $captured_gl_default['PRIVATE-TOKEN'] ?? '' ) === 'glpat-' . 'legacy'
	&& ( $captured_gl_bearer['Authorization'] ?? '' ) === 'Bearer gl-oauth-bearer'
	&& ! isset( $captured_gl_bearer['PRIVATE-TOKEN'] ),
	'CRIT-1 legacy default headers preserved while GitLab honors explicit auth_scheme override'
);

// ===========================================================================
// 2. [CRIT-2 + HIGH-5 + HIGH-10] Generalized Download, Theme Parity & 302 Redirects
// ===========================================================================
echo "=== [CRIT-2 + HIGH-5 + HIGH-10] Generalized Download, Theme Parity & Safe Redirects ===\n";
b1_reset_state();

$plugin_zip_file  = $build_zip_file( [ 'acme-pro/acme-pro.php' => "<?php\n// Acme Pro 2.1.0\n" ] );
$plugin_zip_bytes = (string) file_get_contents( $plugin_zip_file );
$plugin_sig_meta  = $sign_artifact( 'acme-pro', '2.1.0', 'acme-pro-2.1.0.zip', $plugin_zip_bytes, $secret_key );

$settings = new Settings();
$registry = new SourceRegistry();
$item_mgr = new ItemSourceManager( $registry );

// Register custom bearer-authenticated source on arbitrary non-/api/v1/download/ URL
update_option( 'wpbridge_secret_ref_partner', Encryption::encrypt( 'partner-bearer-secret-777' ), false );
$registry->add(
	[
		'source_key'           => 'partner-artifacts',
		'name'                 => 'Partner Artifacts',
		'type'                 => SourceRegistry::TYPE_JSON,
		'base_url'             => 'https://artifacts.partner.example',
		'api_url'              => 'https://artifacts.partner.example/catalog/plugins/{slug}.json',
		'enabled'              => true,
		'auth_type'            => SourceRegistry::AUTH_BEARER,
		'auth_secret_ref'      => 'ref_partner',
		'artifact_public_keys' => $keyring,
		'signature_required'   => true,
		'metadata'             => [
			'source_type' => SourceType::JSON,
			'auth_scheme' => 'bearer',
		],
	]
);
$item_mgr->set_source( 'plugin:acme-pro/acme-pro.php', 'partner-artifacts', 10 );

$GLOBALS['b1_plugins'] = [
	'acme-pro/acme-pro.php' => [
		'Name'    => 'Acme Pro',
		'Version' => '2.0.0',
	],
];

$custom_pkg_url = 'https://artifacts.partner.example/releases/private/acme-pro-2.1.0.zip';
PackageIntegrityVerifier::remember(
	$custom_pkg_url,
	$plugin_sig_meta['sha256'],
	DAY_IN_SECONDS,
	$plugin_sig_meta + [
		'slug'                 => 'acme-pro',
		'version'              => '2.1.0',
		'artifact_public_keys' => $keyring,
	]
);
set_site_transient(
	'update_plugins',
	(object) [
		'response' => [
			'acme-pro/acme-pro.php' => (object) [
				'slug'        => 'acme-pro',
				'plugin'      => 'acme-pro/acme-pro.php',
				'new_version' => '2.1.0',
				'package'     => $custom_pkg_url,
			],
		],
	]
);

$cache_mgr      = new CacheManager();
$plugin_updater = new PluginUpdater( $settings );

// 2a. Generalized domain/offer match + same-origin auth passthrough + cross-origin redirect auth stripping
$download_hops = [];
$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( $custom_pkg_url, $plugin_zip_bytes, &$download_hops ): array {
	$download_hops[] = [
		'url'     => $url,
		'headers' => $args['headers'] ?? [],
	];
	if ( $url === $custom_pkg_url ) {
		return [
			'response' => [ 'code' => 302 ],
			'headers'  => [ 'location' => 'https://cdn.partner-oss.example/presigned/acme-pro-2.1.0.zip?sig=oss123' ],
			'body'     => '',
		];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/zip' ],
		'body'     => $plugin_zip_bytes,
	];
};

$dl_path      = $plugin_updater->filter_download( false, $custom_pkg_url, null, [ 'plugin' => 'acme-pro/acme-pro.php' ] );
$temp_files[] = is_string( $dl_path ) ? $dl_path : '';
$assert(
	is_string( $dl_path ) && is_file( $dl_path )
	&& hash_file( 'sha256', $dl_path ) === $plugin_sig_meta['sha256']
	&& 2 === count( $download_hops )
	&& ( $download_hops[0]['headers']['Authorization'] ?? '' ) === 'Bearer partner-bearer-secret-777'
	&& ! isset( $download_hops[1]['headers']['Authorization'] ),
	'CRIT-2 PluginUpdater matches non-/api/v1/download/ URL, sends Bearer auth to source, strips auth on cross-origin OSS redirect, and verifies Ed25519+SHA256+ZIP'
);

// 2b. Inline JSON JIT short-lived presigned URL exchange
PackageIntegrityVerifier::remember(
	$custom_pkg_url,
	$plugin_sig_meta['sha256'],
	DAY_IN_SECONDS,
	$plugin_sig_meta + [
		'slug'                 => 'acme-pro',
		'version'              => '2.1.0',
		'artifact_public_keys' => $keyring,
	]
);
$jit_hops = [];
$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( $custom_pkg_url, $plugin_zip_bytes, &$jit_hops ): array {
	$jit_hops[] = [
		'url'     => $url,
		'headers' => $args['headers'] ?? [],
	];
	if ( $url === $custom_pkg_url ) {
		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json; charset=utf-8' ],
			'body'     => wp_json_encode(
				[
					'presigned_url' => 'https://cdn.partner-oss.example/jit/acme-pro-2.1.0.zip?token=short-lived',
					'expires_in'    => 60,
				]
			),
		];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/zip' ],
		'body'     => $plugin_zip_bytes,
	];
};
$jit_dl       = $plugin_updater->filter_download( false, $custom_pkg_url, null, [ 'plugin' => 'acme-pro/acme-pro.php' ] );
$temp_files[] = is_string( $jit_dl ) ? $jit_dl : '';
$assert(
	is_string( $jit_dl ) && is_file( $jit_dl )
	&& 2 === count( $jit_hops )
	&& ( $jit_hops[0]['headers']['Authorization'] ?? '' ) === 'Bearer partner-bearer-secret-777'
	&& ! isset( $jit_hops[1]['headers']['Authorization'] ),
	'CRIT-2 PluginUpdater performs inline JSON JIT presigned URL exchange without leaking credentials to CDN'
);

// 2c. ThemeUpdater full parity (check_updates integrity recording + explicit jit_exchange_url + signature & Zip Slip verification)
$theme_zip_file  = $build_zip_file( [ 'aurora-pro/style.css' => "/*\nTheme Name: Aurora Pro\nVersion: 3.2.0\n*/\n" ] );
$theme_zip_bytes = (string) file_get_contents( $theme_zip_file );
$theme_sig_meta  = $sign_artifact( 'aurora-pro', '3.2.0', 'aurora-pro-3.2.0.zip', $theme_zip_bytes, $secret_key );
$theme_pkg_url   = 'https://artifacts.partner.example/themes/aurora-pro/release-3.2.0.zip';

$registry->add(
	[
		'source_key'           => 'partner-theme-source',
		'name'                 => 'Partner Theme Source',
		'type'                 => SourceRegistry::TYPE_JSON,
		'base_url'             => 'https://artifacts.partner.example',
		'api_url'              => 'https://artifacts.partner.example/catalog/themes/{slug}.json',
		'item_type'            => 'theme',
		'enabled'              => true,
		'auth_type'            => SourceRegistry::AUTH_API_KEY,
		'auth_secret_ref'      => 'ref_partner',
		'artifact_public_keys' => $keyring,
		'signature_required'   => true,
		'metadata'             => [
			'source_type'      => SourceType::JSON,
			'auth_scheme'      => 'api_key',
			'auth_header'      => 'X-Theme-Key',
			'jit_exchange_url' => 'https://api.partner.example/v2/themes/{slug}/presign',
		],
	]
);
$item_mgr->set_source( 'theme:aurora-pro', 'partner-theme-source', 5 );

$GLOBALS['b1_themes'] = [
	'aurora-pro' => new WP_Theme(
		[
			'Name'    => 'Aurora Pro',
			'Version' => '3.1.0',
		]
	),
];

$theme_updater = new ThemeUpdater( $settings );

$has_theme_pre_download = false;
foreach ( $GLOBALS['b1_filters']['upgrader_pre_download'] ?? [] as $hook_entry ) {
	if ( is_array( $hook_entry['cb'] ) && $hook_entry['cb'][0] === $theme_updater && 'filter_download' === $hook_entry['cb'][1] ) {
		$has_theme_pre_download = ( 6 === $hook_entry['priority'] && 4 === $hook_entry['args'] );
	}
}
$assert( $has_theme_pre_download, 'HIGH-5 ThemeUpdater::init_hooks registers upgrader_pre_download at priority 6 with 4 args' );

// Theme check_updates records integrity and rejects unsigned response when signature_required=true
$GLOBALS['b1_http_handler'] = static function ( string $url ) use ( $theme_pkg_url, $theme_sig_meta ): array {
	unset( $url );
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode(
			[
				'version'      => '3.2.0',
				'download_url' => $theme_pkg_url,
				'details_url'  => 'https://artifacts.partner.example/themes/aurora-pro',
				'sha256'       => $theme_sig_meta['sha256'],
			]
		),
	];
};
$unsigned_theme_transient = $theme_updater->check_updates( (object) [ 'checked' => [ 'aurora-pro' => '3.1.0' ], 'response' => [] ] );
$assert(
	empty( $unsigned_theme_transient->response['aurora-pro'] ),
	'HIGH-5 ThemeUpdater::check_updates fails closed when source requires Ed25519 signature but offer is unsigned'
);

$cache_mgr->flush();
$GLOBALS['b1_http_handler'] = static function ( string $url ) use ( $theme_pkg_url, $theme_sig_meta ): array {
	unset( $url );
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode(
			array_merge(
				[
					'version'      => '3.2.0',
					'download_url' => $theme_pkg_url,
					'details_url'  => 'https://artifacts.partner.example/themes/aurora-pro',
				],
				$theme_sig_meta
			)
		),
	];
};
$signed_theme_transient = $theme_updater->check_updates( (object) [ 'checked' => [ 'aurora-pro' => '3.1.0' ], 'response' => [] ] );
set_site_transient( 'update_themes', $signed_theme_transient );
$assert(
	isset( $signed_theme_transient->response['aurora-pro'] )
	&& $theme_sig_meta['sha256'] === PackageIntegrityVerifier::expected( $theme_pkg_url ),
	'HIGH-5 ThemeUpdater::check_updates offers validly signed theme update and records integrity metadata'
);

// Theme filter_download executes explicit jit_exchange_url + verifies Ed25519 + SHA-256 + ZIP structure
$theme_dl_calls = [];
$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( $theme_zip_bytes, &$theme_dl_calls ): array {
	$theme_dl_calls[] = [
		'url'     => $url,
		'headers' => $args['headers'] ?? [],
	];
	if ( 0 === strpos( $url, 'https://api.partner.example/v2/themes/aurora-pro/presign' ) ) {
		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => wp_json_encode( [ 'url' => 'https://cdn.partner-oss.example/themes/aurora-pro-3.2.0.zip?exp=120' ] ),
		];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/zip' ],
		'body'     => $theme_zip_bytes,
	];
};
$theme_dl_file = $theme_updater->filter_download( false, $theme_pkg_url, null, [ 'theme' => 'aurora-pro' ] );
$temp_files[]  = is_string( $theme_dl_file ) ? $theme_dl_file : '';
$assert(
	is_string( $theme_dl_file ) && is_file( $theme_dl_file )
	&& hash_file( 'sha256', $theme_dl_file ) === $theme_sig_meta['sha256']
	&& 2 === count( $theme_dl_calls )
	&& ( $theme_dl_calls[0]['headers']['X-Theme-Key'] ?? '' ) === 'partner-bearer-secret-777'
	&& ! isset( $theme_dl_calls[1]['headers']['X-Theme-Key'] ),
	'HIGH-5 ThemeUpdater::filter_download exchanges explicit jit_exchange_url, strips auth to CDN, and verifies theme Ed25519+SHA256+ZIP'
);

// Tampered theme bytes rejected by ThemeUpdater::filter_download
PackageIntegrityVerifier::remember(
	$theme_pkg_url,
	$theme_sig_meta['sha256'],
	DAY_IN_SECONDS,
	$theme_sig_meta + [
		'slug'                 => 'aurora-pro',
		'version'              => '3.2.0',
		'artifact_public_keys' => $keyring,
	]
);
$GLOBALS['b1_http_handler'] = static function ( string $url ) use ( $theme_zip_bytes ): array {
	if ( 0 === strpos( $url, 'https://api.partner.example/v2/themes/aurora-pro/presign' ) ) {
		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => wp_json_encode( [ 'url' => 'https://cdn.partner-oss.example/themes/aurora-pro-3.2.0.zip?exp=120' ] ),
		];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/zip' ],
		'body'     => $theme_zip_bytes . 'tampered',
	];
};
$tampered_theme_res = $theme_updater->filter_download( false, $theme_pkg_url, null, [ 'theme' => 'aurora-pro' ] );
$assert(
	is_wp_error( $tampered_theme_res ) && 'wpbridge_checksum_mismatch' === $tampered_theme_res->get_error_code(),
	'HIGH-5 ThemeUpdater::filter_download rejects tampered theme package with wpbridge_checksum_mismatch'
);

// 2d. [HIGH-10] BridgeClient::download_package() controlled 3-hop 302 redirects
$bridge_client = new BridgeClient( 'https://bridge.vendor.example', 'bridge-api-key-123' );
$bridge_hops   = [];
$GLOBALS['b1_http_handler'] = static function ( string $url, array $args ) use ( $plugin_zip_bytes, &$bridge_hops ): array {
	$bridge_hops[] = [
		'url'     => $url,
		'headers' => $args['headers'] ?? [],
	];
	if ( 'https://bridge.vendor.example/api/v1/capabilities' === $url ) {
		return [ 'response' => [ 'code' => 404 ], 'headers' => [], 'body' => '' ];
	}
	if ( 'https://bridge.vendor.example/api/v1/download/acme-pro' === $url ) {
		return [
			'response' => [ 'code' => 302 ],
			'headers'  => [ 'location' => '/api/v1/download/acme-pro/hop1' ],
			'body'     => '',
		];
	}
	if ( 'https://bridge.vendor.example/api/v1/download/acme-pro/hop1' === $url ) {
		return [
			'response' => [ 'code' => 302 ],
			'headers'  => [ 'location' => 'https://edge.bridge-cdn.example/router/acme-pro' ],
			'body'     => '',
		];
	}
	if ( 'https://edge.bridge-cdn.example/router/acme-pro' === $url ) {
		return [
			'response' => [ 'code' => 302 ],
			'headers'  => [ 'location' => 'https://oss-bucket.cdn.example/packages/acme-pro-2.1.0.zip?X-Amz-Signature=ok' ],
			'body'     => '',
		];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/zip' ],
		'body'     => $plugin_zip_bytes,
	];
};
$bridge_integrity = $plugin_sig_meta + [
	'slug'                 => 'acme-pro',
	'version'              => '2.1.0',
	'artifact_public_keys' => $keyring,
];
$bridge_dl    = $bridge_client->download_package( 'acme-pro', 'short-lived-grant-jwt', $bridge_integrity );
$temp_files[] = is_string( $bridge_dl ) ? $bridge_dl : '';
$pkg_hops     = array_values(
	array_filter(
		$bridge_hops,
		static function ( array $h ): bool {
			return false === strpos( $h['url'], '/capabilities' );
		}
	)
);
$assert(
	is_string( $bridge_dl ) && is_file( $bridge_dl )
	&& 4 === count( $pkg_hops )
	&& ( $pkg_hops[0]['headers']['Authorization'] ?? '' ) === 'Bearer short-lived-grant-jwt'
	&& ( $pkg_hops[1]['headers']['Authorization'] ?? '' ) === 'Bearer short-lived-grant-jwt'
	&& ! isset( $pkg_hops[2]['headers']['Authorization'] )
	&& ! isset( $pkg_hops[3]['headers']['Authorization'] ),
	'HIGH-10 BridgeClient::download_package follows 3 controlled HTTPS redirect hops to OSS presigned ZIP and strips Authorization cross-origin'
);

// > 3 redirect hops rejected
$GLOBALS['b1_http_handler'] = static function ( string $url ): array {
	return [
		'response' => [ 'code' => 302 ],
		'headers'  => [ 'location' => $url . '/next' ],
		'body'     => '',
	];
};
$too_many_res = $bridge_client->download_package( 'acme-pro', 'grant', $bridge_integrity );
$assert(
	is_wp_error( $too_many_res ) && 'wpbridge_package_too_many_redirects' === $too_many_res->get_error_code(),
	'HIGH-10 BridgeClient::download_package blocks >3 redirect hops with wpbridge_package_too_many_redirects'
);

// HTTPS -> HTTP downgrade redirect rejected
$GLOBALS['b1_http_handler'] = static function (): array {
	return [
		'response' => [ 'code' => 302 ],
		'headers'  => [ 'location' => 'http://oss-bucket.cdn.example/insecure.zip' ],
		'body'     => '',
	];
};
$downgrade_res = $bridge_client->download_package( 'acme-pro', 'grant', $bridge_integrity );
$assert(
	is_wp_error( $downgrade_res ) && 'wpbridge_safe_http_downgrade' === $downgrade_res->get_error_code(),
	'HIGH-10 BridgeClient::download_package blocks HTTPS->HTTP redirect downgrade'
);

// SSRF redirect to private/loopback host rejected
$GLOBALS['b1_http_handler'] = static function (): array {
	return [
		'response' => [ 'code' => 302 ],
		'headers'  => [ 'location' => 'https://metadata-ssrf.example/latest/meta-data/' ],
		'body'     => '',
	];
};
$ssrf_redirect_res = $bridge_client->download_package( 'acme-pro', 'grant', $bridge_integrity );
$assert(
	is_wp_error( $ssrf_redirect_res ) && 'wpbridge_private_address' === $ssrf_redirect_res->get_error_code(),
	'HIGH-10 BridgeClient::download_package blocks SSRF 302 redirect to metadata/private IP'
);

// ===========================================================================
// 3. [CRIT-3] Dual-Option Split Fix & Explicit autoload=false
// ===========================================================================
echo "=== [CRIT-3] Dual-Option Sync, Lossless Mapping & autoload=false ===\n";
b1_reset_state();

$settings       = new Settings();
$admin_page     = new AdminPage( $settings );

// 3a. AdminPage::ajax_add_source syncs directly to wpbridge_source_registry and preserves BRIDGE_SERVER + slug + metadata + auth_type
$_POST = [
	'nonce'       => 'ok',
	'name'        => 'Enterprise Bridge Server',
	'type'        => SourceType::BRIDGE_SERVER,
	'api_url'     => 'https://bridge.vendor.example/api/v1',
	'slug'        => 'enterprise-suite',
	'auth_token'  => 'hmac-shared-secret-key',
	'auth_scheme' => 'hmac',
	'auth_header' => 'X-Enterprise-Sig',
	'priority'    => '15',
	'enabled'     => '1',
];
$admin_page->ajax_add_source();
$_POST = [];

$added_id     = (string) ( $GLOBALS['b1_json_response']['data']['source']['id'] ?? '' );
$fresh_reg    = new SourceRegistry();
$reg_entry    = $fresh_reg->get_stored( $added_id );
$resolver     = new SourceResolver();
$resolve_conv = new ReflectionMethod( SourceResolver::class, 'convert_source' );
$resolve_conv->setAccessible( true );
$roundtrip_mdl = is_array( $reg_entry ) ? $resolve_conv->invoke( $resolver, $reg_entry, 'plugin', 'enterprise-suite', false ) : null;

$assert(
	true === ( $GLOBALS['b1_json_response']['success'] ?? false )
	&& '' !== $added_id
	&& is_array( $reg_entry )
	&& SourceRegistry::TYPE_BRIDGE_SERVER === ( $reg_entry['type'] ?? '' )
	&& 'enterprise-suite' === ( $reg_entry['slug'] ?? '' )
	&& SourceRegistry::AUTH_HMAC === ( $reg_entry['auth_type'] ?? '' )
	&& 'X-Enterprise-Sig' === ( $reg_entry['metadata']['auth_header'] ?? '' )
	&& $roundtrip_mdl instanceof SourceModel
	&& SourceType::BRIDGE_SERVER === $roundtrip_mdl->type
	&& 'enterprise-suite' === $roundtrip_mdl->slug
	&& 'hmac' === $roundtrip_mdl->get_auth_scheme()
	&& 'hmac-shared-secret-key' === Encryption::decrypt( $roundtrip_mdl->auth_token ),
	'CRIT-3 AdminPage::ajax_add_source syncs to wpbridge_source_registry preserving BRIDGE_SERVER, slug, metadata, auth_type, and secret round-trip'
);

// 3b. Unified reading across wpbridge_sources and wpbridge_source_registry
$settings->add_source(
	[
		'id'         => 'legacy-only-src',
		'name'       => 'Legacy Only Mirror',
		'type'       => SourceType::PUC,
		'api_url'    => 'https://api.partner.example/puc/meta.json',
		'slug'       => 'legacy-plugin',
		'item_type'  => 'plugin',
		'enabled'    => true,
		'priority'   => 25,
		'auth_token' => Encryption::encrypt( 'legacy-bearer-tok' ),
		'metadata'   => [ 'auth_scheme' => 'bearer' ],
	]
);
update_option( 'wpbridge_secret_reg_only', Encryption::encrypt( 'reg-only-key' ), false );
$reg2 = new SourceRegistry();
$reg2->add(
	[
		'source_key'      => 'registry-only-src',
		'name'            => 'Registry Only Source',
		'type'            => SourceRegistry::TYPE_JSON,
		'api_url'         => 'https://api.partner.example/v2/catalog',
		'slug'            => 'reg-plugin',
		'enabled'         => true,
		'auth_type'       => SourceRegistry::AUTH_API_KEY,
		'auth_secret_ref' => 'reg_only',
		'metadata'        => [
			'source_type' => SourceType::JSON,
			'auth_scheme' => 'api_key',
			'auth_header' => 'X-Reg-Key',
		],
	]
);
$reg2->add(
	[
		'source_key' => 'vendor-ignored-in-custom',
		'name'       => 'Vendor Row',
		'type'       => SourceRegistry::TYPE_VENDOR,
		'api_url'    => 'https://bridge.vendor.example',
		'enabled'    => true,
	]
);

$unified_reg_legacy = ( new SourceRegistry() )->get( 'legacy-only-src' );
$legacy_converted   = is_array( $unified_reg_legacy ) ? $resolve_conv->invoke( $resolver, $unified_reg_legacy, 'plugin', 'legacy-plugin', false ) : null;
$unified_mgr        = new SourceManager( new Settings() );
$mgr_reg_only       = $unified_mgr->get( 'registry-only-src' );
$mgr_all            = $unified_mgr->get_all();

$assert(
	is_array( $unified_reg_legacy )
	&& $legacy_converted instanceof SourceModel
	&& SourceType::PUC === $legacy_converted->type
	&& ( $legacy_converted->get_headers()['Authorization'] ?? '' ) === 'Bearer legacy-bearer-tok'
	&& $mgr_reg_only instanceof SourceModel
	&& ( $mgr_reg_only->get_headers()['X-Reg-Key'] ?? '' ) === 'reg-only-key'
	&& isset( $mgr_all['registry-only-src'], $mgr_all['legacy-only-src'] )
	&& ! isset( $mgr_all['wporg'], $mgr_all['vendor-ignored-in-custom'] ),
	'CRIT-3 SourceRegistry and SourceManager unify reads across wpbridge_sources and wpbridge_source_registry without duplicating presets/vendors'
);

// 3c. Explicit autoload=false across option writers while keeping option names intact
$GLOBALS['b1_option_autoloads'] = [];
$settings->update( [ 'cache_ttl' => 1800 ] );
$settings->add_source(
	[
		'id'      => 'autoload-legacy-src',
		'name'    => 'Autoload Legacy',
		'type'    => SourceType::JSON,
		'api_url' => 'https://api.partner.example/v1/legacy',
	]
);
( new SourceRegistry() )->add(
	[
		'source_key' => 'autoload-check-src',
		'name'       => 'Autoload Check',
		'type'       => SourceRegistry::TYPE_JSON,
		'api_url'    => 'https://api.partner.example/v1',
	]
);
Encryption::store_secure( 'vendor_test_secret', 'super-secret' );
$version_lock = VersionLock::get_instance();
$version_lock->lock( 'acme-pro/acme-pro.php', VersionLock::LOCK_CURRENT, '2.0.0' );

$non_false_autoloads = array_filter(
	$GLOBALS['b1_option_autoloads'],
	static function ( array $entry ): bool {
		return false !== $entry[1];
	}
);
$assert(
	[] === $non_false_autoloads && count( $GLOBALS['b1_option_autoloads'] ) >= 5,
	'CRIT-3 Settings, SourceRegistry, Encryption::store_secure, and VersionLock pass explicit autoload=false on every update_option call'
);

// ===========================================================================
// 4. [CRIT-4 + HIGH-8] Circuit Breaker, Negative Cache, Async AutoMatcher & Flag-Off Cron
// ===========================================================================
echo "=== [CRIT-4 + HIGH-8] Circuit Breaker, Negative Cache, Async AutoMatcher & Flag-Off Cron ===\n";
b1_reset_state();

$cb_settings = new Settings();
$cb_settings->update( [ 'fallback_enabled' => true ] );
$cb_cache    = new CacheManager();
$cb_health   = new HealthChecker();
$cb_fallback = new FallbackStrategy( $cb_settings );

$primary_src = SourceModel::from_array(
	[
		'id'       => 'primary-flaky',
		'name'     => 'Primary Flaky Source',
		'type'     => SourceType::JSON,
		'api_url'  => 'https://primary.updates.example/v1/plugins/{slug}',
		'priority' => 10,
		'enabled'  => true,
	]
);
$secondary_src = SourceModel::from_array(
	[
		'id'       => 'secondary-healthy',
		'name'     => 'Secondary Healthy Source',
		'type'     => SourceType::JSON,
		'api_url'  => 'https://secondary.updates.example/v1/plugins/{slug}',
		'priority' => 20,
		'enabled'  => true,
	]
);

// 4a. Timeout triggers MAX_RETRIES=2 attempts, puts primary into cooldown, and falls back to secondary
$primary_hits   = 0;
$secondary_hits = 0;
$GLOBALS['b1_http_handler'] = static function ( string $url ) use ( &$primary_hits, &$secondary_hits ) {
	if ( 0 === strpos( $url, 'https://primary.updates.example/' ) ) {
		++$primary_hits;
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15000 milliseconds' );
	}
	++$secondary_hits;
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
$run_fallback_lookup = static function ( string $slug, array $sources ) use ( $cb_fallback ) {
	return $cb_fallback->execute_with_fallback(
		$sources,
		static function ( SourceModel $src ) use ( $slug ) {
			$handler = $src->get_handler();
			if ( null === $handler ) {
				return null;
			}
			$info = $handler->get_info( $slug, 'plugin' );
			if ( is_array( $info ) ) {
				$info['_source_id'] = $src->id;
			}
			return $info;
		},
		'plugin_info_' . $slug
	);
};
$fb_result = $run_fallback_lookup( 'demo-plugin', [ $primary_src, $secondary_src ] );

// Subsequent lookup for another plugin must skip primary immediately (0 additional hits to primary!)
$prev_primary_hits = $primary_hits;
$run_fallback_lookup( 'second-plugin', [ $primary_src, $secondary_src ] );

$assert(
	is_array( $fb_result )
	&& '1.9.0' === ( $fb_result['version'] ?? '' )
	&& 'secondary-healthy' === ( $fb_result['_source_id'] ?? '' )
	&& FallbackStrategy::MAX_RETRIES === $primary_hits
	&& $cb_health->is_in_cooldown( 'primary-flaky' )
	&& $primary_hits === $prev_primary_hits,
	'CRIT-4 FallbackStrategy + AbstractHandler triggers HealthChecker::set_cooldown on HTTP timeout, falls back to secondary, and skips cooled-down source'
);

// HTTP 503 also trips cooldown
$http503_src = SourceModel::from_array(
	[
		'id'       => 'src-503',
		'name'     => '503 Source',
		'type'     => SourceType::JSON,
		'api_url'  => 'https://primary.updates.example/v2/plugins/{slug}',
		'priority' => 10,
		'enabled'  => true,
	]
);
$GLOBALS['b1_http_handler'] = static function ( string $url ): array {
	if ( false !== strpos( $url, '/v2/plugins/' ) ) {
		return [ 'response' => [ 'code' => 503 ], 'headers' => [], 'body' => 'Service Unavailable' ];
	}
	return [
		'response' => [ 'code' => 200 ],
		'headers'  => [ 'content-type' => 'application/json' ],
		'body'     => wp_json_encode( [ 'version' => '1.0.1', 'download_url' => 'https://secondary.updates.example/a.zip' ] ),
	];
};
$run_fallback_lookup( 'plugin-503', [ $http503_src, $secondary_src ] );
$assert(
	$cb_health->is_in_cooldown( 'src-503' ),
	'CRIT-4 HTTP 503 upstream failure triggers HealthChecker cooldown'
);

// Multi-plugin mirror returning 404 for an unknown plugin must NOT put the entire mirror into cooldown
$mirror_src = SourceModel::from_array(
	[
		'id'       => 'multi-mirror',
		'name'     => 'Multi Plugin Mirror',
		'type'     => SourceType::JSON,
		'api_url'  => 'https://mirror.updates.example/plugins/{slug}.json',
		'slug'     => '',
		'priority' => 10,
		'enabled'  => true,
	]
);
$GLOBALS['b1_http_handler'] = static function (): array {
	return [ 'response' => [ 'code' => 404 ], 'headers' => [], 'body' => '{"error":"not_found"}' ];
};
$run_fallback_lookup( 'unlisted-plugin', [ $mirror_src ] );
$assert(
	! $cb_health->is_in_cooldown( 'multi-mirror' ),
	'CRIT-4 Normal 404 for an unlisted plugin on a multi-plugin mirror does NOT put the mirror into circuit-breaker cooldown'
);

// 4b. RemoteConfig 5-minute negative cache on failure
b1_reset_state();
$rc_ref = new ReflectionProperty( RemoteConfig::class, 'instance' );
$rc_ref->setAccessible( true );
$rc_ref->setValue( null, null );

$rc_http_calls = 0;
$GLOBALS['b1_http_handler'] = static function () use ( &$rc_http_calls ): WP_Error {
	++$rc_http_calls;
	return new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 10000 milliseconds' );
};
$rc          = RemoteConfig::get_instance();
$rc_cfg_prop = new ReflectionProperty( RemoteConfig::class, 'config' );
$rc_cfg_prop->setAccessible( true );
$d1 = $rc_cfg_prop->getValue( $rc );
// Reset singleton to simulate subsequent admin page load in a new PHP request
$rc_ref->setValue( null, null );
$rc2 = RemoteConfig::get_instance();
$d2  = $rc_cfg_prop->getValue( $rc2 );

$assert(
	1 === $rc_http_calls
	&& is_array( $d1 ) && is_array( $d2 )
	&& ! empty( $GLOBALS['b1_transients'][ RemoteConfig::FAILURE_CACHE_KEY ] )
	&& 300 === ( $GLOBALS['b1_transient_ttls'][ RemoteConfig::FAILURE_CACHE_KEY ] ?? 0 ),
	'HIGH-8 RemoteConfig caches upstream fetch failure for 300s (5 min) and eliminates repeated 10s synchronous HTTP blocking'
);

// 4c. AutoMatcher non-blocking admin_init
b1_reset_state();
$am_settings = new Settings();
$automatcher = new AutoMatcher();
$automatcher->init();

$am_http_calls = 0;
$GLOBALS['b1_http_handler'] = static function () use ( &$am_http_calls ): array {
	++$am_http_calls;
	return [ 'response' => [ 'code' => 200 ], 'headers' => [], 'body' => '[]' ];
};

// No enabled vendor -> zero HTTP calls AND zero unnecessary cron jobs
$automatcher->maybe_scan();
$no_vendor_cron = wp_next_scheduled( AutoMatcher::CRON_HOOK );

// Configure an enabled vendor -> maybe_scan() schedules async cron with ZERO synchronous HTTP calls
$am_settings->update(
	[
		'vendors' => [
			'weixiaoduo' => [
				'type'    => 'weixiaoduo',
				'enabled' => true,
				'api_url' => 'https://bridge.vendor.example',
			],
		],
	]
);
delete_transient( AutoMatcher::CACHE_KEY );
$automatcher->maybe_scan();
$scheduled_ts = wp_next_scheduled( AutoMatcher::CRON_HOOK );

$assert(
	false === $no_vendor_cron
	&& 0 === $am_http_calls
	&& is_int( $scheduled_ts ) && $scheduled_ts > 0,
	'HIGH-8 AutoMatcher::maybe_scan performs 0 synchronous HTTP calls on admin_init and schedules async wpbridge_automatch_scan cron only when an enabled vendor exists'
);

// ===========================================================================
// 5. [HIGH-6 + HIGH-9] Security Hardening: Zero Bare download_url, Zip Slip & Export Redaction
// ===========================================================================
echo "=== [HIGH-6 + HIGH-9] Package Hardening, Zip Slip & Export Redaction ===\n";
b1_reset_state();

// 5a. Static verification: zero bare download_url( calls anywhere in includes/
$bare_download_hits = [];
$inc_iter           = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $repo_root . '/includes', FilesystemIterator::SKIP_DOTS ) );
foreach ( $inc_iter as $inc_file ) {
	if ( 'php' !== $inc_file->getExtension() ) {
		continue;
	}
	$src    = (string) file_get_contents( $inc_file->getPathname() );
	$tokens = token_get_all( $src );
	$clean  = '';
	foreach ( $tokens as $tok ) {
		if ( is_array( $tok ) && in_array( $tok[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) {
			continue;
		}
		$clean .= is_array( $tok ) ? $tok[1] : $tok;
	}
	if ( preg_match( '/(?<![A-Za-z0-9_\\\\:>])download_url\s*\(/', $clean ) ) {
		$bare_download_hits[] = substr( $inc_file->getPathname(), strlen( $repo_root ) + 1 );
	}
}
$assert(
	[] === $bare_download_hits,
	'HIGH-6 Zero bare download_url() calls remain anywhere in includes/ (' . implode( ', ', $bare_download_hits ) . ')'
);

// 5b. PackageIntegrityVerifier::verify_zip_archive() Zip Slip, symlink, non-ZIP, and byte-limit tests
$valid_zip = $build_zip_file( [ 'good-plugin/good-plugin.php' => "<?php\n// ok\n" ] );
$assert(
	true === PackageIntegrityVerifier::verify_zip_archive( $valid_zip ),
	'HIGH-6 verify_zip_archive accepts clean plugin ZIP archive'
);

$slip_dotdot = $build_zip_file( [ '../wp-config.php' => '<?php evil();' ] );
$res_dotdot  = PackageIntegrityVerifier::verify_zip_archive( $slip_dotdot );
$assert(
	is_wp_error( $res_dotdot ) && 'wpbridge_zip_slip_detected' === $res_dotdot->get_error_code(),
	'HIGH-6 verify_zip_archive blocks ../ relative path traversal (Zip Slip)'
);

$slip_nested = $build_zip_file( [ 'plugin/sub/../../../shell.php' => '<?php evil();' ] );
$res_nested  = PackageIntegrityVerifier::verify_zip_archive( $slip_nested );
$assert(
	is_wp_error( $res_nested ) && 'wpbridge_zip_slip_detected' === $res_nested->get_error_code(),
	'HIGH-6 verify_zip_archive blocks nested plugin/sub/../../../ traversal'
);

$slip_backslash = $build_zip_file( [ 'plugin\\..\\..\\evil.php' => '<?php evil();' ] );
$res_backslash  = PackageIntegrityVerifier::verify_zip_archive( $slip_backslash );
$assert(
	is_wp_error( $res_backslash ) && 'wpbridge_zip_slip_detected' === $res_backslash->get_error_code(),
	'HIGH-6 verify_zip_archive blocks Windows backslash ..\\ traversal'
);

$slip_abs = $build_zip_file( [ '/etc/cron.d/pwn' => '* * * * * root id' ] );
$res_abs  = PackageIntegrityVerifier::verify_zip_archive( $slip_abs );
$assert(
	is_wp_error( $res_abs ) && 'wpbridge_zip_slip_detected' === $res_abs->get_error_code(),
	'HIGH-6 verify_zip_archive blocks leading-slash absolute path entry'
);

$slip_win = $build_zip_file( [ 'C:/inetpub/wwwroot/pwn.php' => '<?php evil();' ] );
$res_win  = PackageIntegrityVerifier::verify_zip_archive( $slip_win );
$assert(
	is_wp_error( $res_win ) && 'wpbridge_zip_slip_detected' === $res_win->get_error_code(),
	'HIGH-6 verify_zip_archive blocks Windows drive-letter absolute path entry'
);

$symlink_zip = $build_zip_file(
	[ 'good-plugin/config-link' => '/etc/passwd' ],
	[
		'good-plugin/config-link' => [
			'opsys' => 3, // ZipArchive::OPSYS_UNIX
			'attr'  => ( 0120777 << 16 ),
		],
	]
);
$res_symlink = PackageIntegrityVerifier::verify_zip_archive( $symlink_zip );
$assert(
	is_wp_error( $res_symlink ) && 'wpbridge_zip_symlink_forbidden' === $res_symlink->get_error_code(),
	'HIGH-6 verify_zip_archive blocks Unix symlink entries inside ZIP archives'
);

$res_comp_cap = PackageIntegrityVerifier::verify_zip_archive( $valid_zip, 10, 1048576 );
$assert(
	is_wp_error( $res_comp_cap ) && 'wpbridge_package_too_large' === $res_comp_cap->get_error_code(),
	'HIGH-6 verify_zip_archive enforces compressed ZIP byte limit'
);

$bomb_zip   = $build_zip_file( [ 'good-plugin/big.txt' => str_repeat( 'A', 4096 ) ] );
$res_uncomp = PackageIntegrityVerifier::verify_zip_archive( $bomb_zip, 1048576, 1024 );
$assert(
	is_wp_error( $res_uncomp ) && 'wpbridge_package_too_large' === $res_uncomp->get_error_code(),
	'HIGH-6 verify_zip_archive enforces uncompressed byte cap against ZIP bombs'
);

$not_zip_path = wp_tempnam( 'garbage.zip' );
file_put_contents( $not_zip_path, 'not-a-valid-zip-archive-payload' );
$temp_files[] = $not_zip_path;
$res_not_zip  = PackageIntegrityVerifier::verify_zip_archive( $not_zip_path );
$assert(
	is_wp_error( $res_not_zip ) && 'wpbridge_invalid_zip' === $res_not_zip->get_error_code(),
	'HIGH-6 verify_zip_archive rejects non-ZIP file payloads'
);

// 5c. [HIGH-9] ConfigManager::export(false) recursive secret redaction & import() autoload=false
b1_reset_state();

$enc_blob = Encryption::encrypt( 'ultra-sensitive-ai-secret' );
update_option(
	'wpbridge_settings',
	[
		'cache_ttl'     => 3600,
		'rest_api_keys' => [
			[
				'id'         => 'k1',
				'key_prefix' => 'wpb_abcd',
				'key_hash'   => hash( 'sha256', 'wpb_abcd_secret_material' ),
			],
		],
		'vendors'       => [
			'weixiaoduo' => [
				'type'          => 'weixiaoduo',
				'api_key'       => 'vendor-raw-api-key-999',
				'license_key'   => 'LIC-SECRET-888',
				'access_token'  => 'oauth-access-token-777',
				'client_secret' => 'oauth-client-secret-666',
			],
		],
	],
	false
);
update_option(
	'wpbridge_sources',
	[
		[
			'id'         => 'priv-src',
			'name'       => 'Private Source',
			'type'       => 'bridge_server',
			'api_url'    => 'https://builduser:buildpass@artifacts.partner.example/api?access_token=url_secret_123&channel=stable',
			'auth_token' => Encryption::encrypt( 'source-secret-token' ),
			'metadata'   => [
				'auth_scheme'          => 'hmac',
				'auth_header'          => 'X-Partner-Sig',
				'update_private_key'   => 'ed25519-private-seed-secret',
				'hmac_secret'          => 'inline-hmac-secret',
				'artifact_public_keys' => $keyring,
				'signature_kid'        => 'batch1-2026',
			],
		],
	],
	false
);
update_option(
	'wpbridge_ai_settings',
	[
		'provider'   => 'openai',
		'model'      => 'gpt-4o',
		'api_key'    => $enc_blob,
		'extra_blob' => $enc_blob,
	],
	false
);
update_option(
	'wpbridge_source_registry',
	[
		[
			'source_key'           => 'reg-sec-src',
			'name'                 => 'Registry Secret Source',
			'type'                 => 'bridge_server',
			'api_url'              => 'https://bridge.vendor.example/api',
			'public_key'           => $public_key,
			'artifact_public_keys' => $keyring,
			'auth_type'            => 'bearer',
			'auth_secret_ref'      => 'secret_ref_uuid_12345',
			'headers'              => [
				'Authorization' => 'Bearer raw-header-secret',
				'X-API-Key'     => 'raw-header-apikey',
				'Accept'        => 'application/json',
			],
			'metadata'             => [
				'link_token' => 'WPBL1-SUPERSECRETCREDENTIALTOKEN',
			],
		],
	],
	false
);
update_option( 'wpbridge_items', [ 'plugin:acme-pro/acme-pro.php' => [ 'item_key' => 'plugin:acme-pro/acme-pro.php', 'mode' => 'custom' ] ], false );

$cfg_mgr     = new ConfigManager();
$exported    = $cfg_mgr->export( false );
$export_json = (string) wp_json_encode( $exported );

$secret_needles = [
	'vendor-raw-api-key-999',
	'LIC-SECRET-888',
	'oauth-access-token-777',
	'oauth-client-secret-666',
	hash( 'sha256', 'wpb_abcd_secret_material' ),
	'buildpass',
	'url_secret_123',
	'source-secret-token',
	'ed25519-private-seed-secret',
	'inline-hmac-secret',
	'ultra-sensitive-ai-secret',
	'$wpb$2$',
	'secret_ref_uuid_12345',
	'raw-header-secret',
	'raw-header-apikey',
	'WPBL1-SUPERSECRETCREDENTIALTOKEN',
];
$leaked = [];
foreach ( $secret_needles as $needle ) {
	if ( false !== strpos( $export_json, $needle ) ) {
		$leaked[] = $needle;
	}
}

$reg_exported = $exported['options']['wpbridge_source_registry'][0] ?? [];
$src_exported = $exported['options']['wpbridge_sources'][0] ?? [];

$assert(
	[] === $leaked
	&& $public_key === ( $reg_exported['public_key'] ?? '' )
	&& $public_key === ( $reg_exported['artifact_public_keys']['batch1-2026']['public_key'] ?? '' )
	&& 'reg-sec-src' === ( $reg_exported['source_key'] ?? '' )
	&& 'application/json' === ( $reg_exported['headers']['Accept'] ?? '' )
	&& '***REDACTED***' === ( $reg_exported['headers']['Authorization'] ?? '' )
	&& 'batch1-2026' === ( $src_exported['metadata']['signature_kid'] ?? '' )
	&& false !== strpos( (string) ( $src_exported['api_url'] ?? '' ), 'channel=stable' ),
	'HIGH-9 ConfigManager::export(false) redacts all credentials, tokens, hashes, URL secrets, and $wpb$2$ ciphertexts while keeping public keys & safe identifiers (' . implode( ', ', $leaked ) . ')'
);

// Import with merge=true preserves existing live secrets (does not overwrite with ***REDACTED***) and passes autoload=false
$GLOBALS['b1_option_autoloads'] = [];
$exported['options']['wpbridge_settings']['cache_ttl'] = 7200;
$import_res = $cfg_mgr->import( $exported, true );

$imported_settings = get_option( 'wpbridge_settings', [] );
$imported_ai       = get_option( 'wpbridge_ai_settings', [] );
$imported_reg      = get_option( 'wpbridge_source_registry', [] );
$import_bad_auto   = array_filter(
	$GLOBALS['b1_option_autoloads'],
	static function ( array $entry ): bool {
		return false !== $entry[1];
	}
);

$assert(
	true === ( $import_res['success'] ?? false )
	&& 7200 === ( $imported_settings['cache_ttl'] ?? 0 )
	&& 'vendor-raw-api-key-999' === ( $imported_settings['vendors']['weixiaoduo']['api_key'] ?? '' )
	&& $enc_blob === ( $imported_ai['api_key'] ?? '' )
	&& 'secret_ref_uuid_12345' === ( $imported_reg[0]['auth_secret_ref'] ?? '' )
	&& [] === $import_bad_auto,
	'HIGH-9 ConfigManager::import(merge=true) preserves existing secrets across ***REDACTED*** placeholders and writes all options with autoload=false'
);

// Release Audit P0/P1 regressions: stale stat cache + signature_verification runtime enforcement
b1_reset_state();
$stat_tmp     = wp_tempnam( 'stat-cache.zip' );
$temp_files[] = $stat_tmp;
file_put_contents( $stat_tmp, '' );
// Prime PHP stat cache with 0-byte size, then write bytes through a raw stream (does not flush stat cache).
$cached_zero = filesize( $stat_tmp );
$fh          = fopen( $stat_tmp, 'wb' );
fwrite( $fh, $plugin_zip_bytes );
fclose( $fh );
$stat_verify = PackageIntegrityVerifier::verify_downloaded_file( $stat_tmp, $bridge_integrity );
$assert(
	0 === $cached_zero && true === $stat_verify,
	'P0-WPB-1 PackageIntegrityVerifier::verify_downloaded_file clears stale filesize stat cache before artifact_size check'
);

// P1-WPB-2: signature_verification setting controls runtime enforcement on keyed sources without explicit signature_required
$keyed_source = \WPBridge\UpdateSource\SourceModel::from_array(
	[
		'id'                   => 'keyed-partner',
		'name'                 => 'Keyed Partner',
		'type'                 => 'json',
		'api_url'              => 'https://api.partner.example/v2/plugins/{slug}.json',
		'enabled'              => true,
		'artifact_public_keys' => $keyring,
		'metadata'             => [
			'artifact_public_keys' => $keyring,
		],
	]
);
update_option( Settings::OPTION_SETTINGS, [ 'signature_verification' => true ], false );
$info_sig_on = \WPBridge\UpdateSource\UpdateCheckContext::enrich_update_info_for_source(
	\WPBridge\UpdateSource\Handlers\UpdateInfo::from_array(
		[
			'slug'         => 'acme-pro',
			'version'      => '2.2.0',
			'download_url' => 'https://cdn.partner-oss.example/acme-pro-2.2.0.zip',
		]
	),
	$keyed_source
);
update_option( Settings::OPTION_SETTINGS, [ 'signature_verification' => false ], false );
$info_sig_off = \WPBridge\UpdateSource\UpdateCheckContext::enrich_update_info_for_source(
	\WPBridge\UpdateSource\Handlers\UpdateInfo::from_array(
		[
			'slug'         => 'acme-pro',
			'version'      => '2.2.0',
			'download_url' => 'https://cdn.partner-oss.example/acme-pro-2.2.0.zip',
		]
	),
	$keyed_source
);
$assert(
	$info_sig_on instanceof \WPBridge\UpdateSource\Handlers\UpdateInfo
	&& true === $info_sig_on->signature_required
	&& $info_sig_off instanceof \WPBridge\UpdateSource\Handlers\UpdateInfo
	&& false === $info_sig_off->signature_required,
	'P1-WPB-2 signature_verification setting enforces or relaxes signature_required on keyed sources at runtime'
);

// Cleanup temp files
foreach ( $temp_files as $f ) {
	if ( is_string( $f ) && '' !== $f && file_exists( $f ) ) {
		@unlink( $f );
	}
}

echo "\nBatch 1 audit remediation assertions: {$assertions} run, {$failures} failed.\n";
exit( $failures > 0 ? 1 : 0 );
