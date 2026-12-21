<?php
/**
 * Offline unit tests for Multisite custom update-source auth option consistency
 * and WordPress 7.2 header alignment.
 *
 * Usage: php tests/unit-multisite-source-options.php
 *
 * @package WPBridge
 */

declare(strict_types=1);

$repo_root = realpath( __DIR__ . '/..' );
if ( false === $repo_root ) {
	fwrite( STDERR, "FAIL: unable to resolve repo root\n" );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_PATH' ) ) {
	define( 'WPBRIDGE_PATH', $repo_root . '/' );
}
if ( ! defined( 'WPBRIDGE_VERSION' ) ) {
	define( 'WPBRIDGE_VERSION', '1.3.0' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'wpbridge-test-auth-key-0123456789abcdef0123456789abcdef' );
}
if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
	define( 'SECURE_AUTH_KEY', 'wpbridge-test-secure-key-0123456789abcdef0123456789abcdef' );
}

// ---------------------------------------------------------------------------
// Minimal WordPress option / site_option / multisite stubs
// ---------------------------------------------------------------------------

$GLOBALS['wpb_is_multisite'] = false;
$GLOBALS['wpb_options']      = [];
$GLOBALS['wpb_site_options'] = [];
$GLOBALS['wpb_calls']        = [];

function is_multisite(): bool {
	return (bool) $GLOBALS['wpb_is_multisite'];
}

function get_option( string $key, $default = false ) {
	$GLOBALS['wpb_calls'][] = [ 'get_option', $key ];
	return array_key_exists( $key, $GLOBALS['wpb_options'] ) ? $GLOBALS['wpb_options'][ $key ] : $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
	$GLOBALS['wpb_calls'][]        = [ 'update_option', $key, $autoload ];
	$GLOBALS['wpb_options'][ $key ] = $value;
	return true;
}

function delete_option( string $key ): bool {
	$GLOBALS['wpb_calls'][] = [ 'delete_option', $key ];
	unset( $GLOBALS['wpb_options'][ $key ] );
	return true;
}

function get_site_option( string $key, $default = false ) {
	$GLOBALS['wpb_calls'][] = [ 'get_site_option', $key ];
	return array_key_exists( $key, $GLOBALS['wpb_site_options'] ) ? $GLOBALS['wpb_site_options'][ $key ] : $default;
}

function update_site_option( string $key, $value ): bool {
	$GLOBALS['wpb_calls'][]             = [ 'update_site_option', $key ];
	$GLOBALS['wpb_site_options'][ $key ] = $value;
	return true;
}

function delete_site_option( string $key ): bool {
	$GLOBALS['wpb_calls'][] = [ 'delete_site_option', $key ];
	unset( $GLOBALS['wpb_site_options'][ $key ] );
	return true;
}

function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_salt( string $scheme = 'auth' ): string {
	return 'wpbridge-test-salt-' . $scheme . '-0123456789abcdef';
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function reset_option_stubs( bool $multisite ): void {
	$GLOBALS['wpb_is_multisite'] = $multisite;
	$GLOBALS['wpb_options']      = [];
	$GLOBALS['wpb_site_options'] = [];
	$GLOBALS['wpb_calls']        = [];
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

$failures = 0;

function assert_true( bool $cond, string $label ): void {
	global $failures;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		$failures++;
	} else {
		echo "PASS: {$label}\n";
	}
}

$save_method   = new ReflectionMethod( \WPBridge\Admin\AdminPage::class, 'save_source_secret' );
$delete_method = new ReflectionMethod( \WPBridge\Admin\AdminPage::class, 'delete_source_secret' );
$resolve_ref   = new ReflectionClass( \WPBridge\UpdateSource\SourceResolver::class );
$resolver      = $resolve_ref->newInstanceWithoutConstructor();
$to_model      = $resolve_ref->getMethod( 'convert_source' );

$save_method->setAccessible( true );
$delete_method->setAccessible( true );
$to_model->setAccessible( true );

$sample_source = [
	'source_key'      => 'custom-src',
	'name'            => 'Custom Source',
	'type'            => \WPBridge\Core\SourceRegistry::TYPE_CUSTOM,
	'api_url'         => 'https://updates.example.test/api/v1',
	'enabled'         => true,
	'auth_type'       => \WPBridge\Core\SourceRegistry::AUTH_TOKEN,
	'auth_secret_ref' => 'ref_abc123',
];
$secret_key = 'wpbridge_secret_ref_abc123';

// 1. Single-site: save/read/delete uses update_option / get_option / delete_option
reset_option_stubs( false );
$enc_single = \WPBridge\Security\Encryption::encrypt( 'single-site-token' );
$save_method->invoke( null, 'ref_abc123', $enc_single );

assert_true(
	isset( $GLOBALS['wpb_options'][ $secret_key ] ) && ! isset( $GLOBALS['wpb_site_options'][ $secret_key ] ),
	'Single-site save writes to wp_options only'
);
assert_true(
	in_array( [ 'update_option', $secret_key, false ], $GLOBALS['wpb_calls'], true ),
	'Single-site save passes autoload=false to update_option'
);

$model_single = $to_model->invoke( $resolver, $sample_source, 'plugin', 'demo-plugin', false );
assert_true(
	null !== $model_single && \WPBridge\Security\Encryption::decrypt( $model_single->auth_token ) === 'single-site-token',
	'Single-site SourceResolver reads token from wp_options'
);

$delete_method->invoke( null, 'ref_abc123' );
assert_true(
	! isset( $GLOBALS['wpb_options'][ $secret_key ] ),
	'Single-site delete removes token from wp_options'
);

// 2. Multisite: save/read/delete uses update_site_option / get_site_option / delete_site_option
reset_option_stubs( true );
$enc_multi = \WPBridge\Security\Encryption::encrypt( 'multisite-token' );
$save_method->invoke( null, 'ref_abc123', $enc_multi );

assert_true(
	isset( $GLOBALS['wpb_site_options'][ $secret_key ] ) && ! isset( $GLOBALS['wpb_options'][ $secret_key ] ),
	'Multisite save writes to wp_sitemeta (update_site_option) only'
);

$model_multi = $to_model->invoke( $resolver, $sample_source, 'plugin', 'demo-plugin', false );
assert_true(
	null !== $model_multi && \WPBridge\Security\Encryption::decrypt( $model_multi->auth_token ) === 'multisite-token',
	'Multisite SourceResolver reads token from wp_sitemeta (get_site_option)'
);

// Seed a legacy wp_options remnant too and verify multisite delete cleans both
$GLOBALS['wpb_options'][ $secret_key ] = $enc_single;
$delete_method->invoke( null, 'ref_abc123' );
assert_true(
	! isset( $GLOBALS['wpb_site_options'][ $secret_key ] ) && ! isset( $GLOBALS['wpb_options'][ $secret_key ] ),
	'Multisite delete removes both site_option and legacy option remnant'
);

// 3. Multisite legacy fallback: empty site_option falls back cleanly to legacy wp_options value
reset_option_stubs( true );
$enc_legacy                            = \WPBridge\Security\Encryption::encrypt( 'legacy-pre-fix-token' );
$GLOBALS['wpb_options'][ $secret_key ] = $enc_legacy;

$model_fallback = $to_model->invoke( $resolver, $sample_source, 'plugin', 'demo-plugin', false );
assert_true(
	null !== $model_fallback && \WPBridge\Security\Encryption::decrypt( $model_fallback->auth_token ) === 'legacy-pre-fix-token',
	'Multisite SourceResolver falls back to legacy get_option when site_option is empty'
);

// 4. Header alignment check (wpbridge.php + readme.txt)
$plugin_header = (string) file_get_contents( $repo_root . '/wpbridge.php' );
$readme_text   = (string) file_get_contents( $repo_root . '/readme.txt' );

assert_true( false !== strpos( $plugin_header, 'Plugin Name: 文派云桥' ), 'wpbridge.php aligns Plugin Name to 文派云桥' );
assert_true( false !== strpos( $plugin_header, 'Update URI: https://updates.wenpai.net' ), 'wpbridge.php preserves Update URI' );
assert_true( false !== strpos( $plugin_header, 'Text Domain: wpbridge' ), 'wpbridge.php preserves Text Domain' );
assert_true( false !== strpos( $plugin_header, 'Tested up to: 7.2' ), 'wpbridge.php declares Tested up to: 7.2' );
assert_true( false !== strpos( $plugin_header, 'Requires at least: 5.9' ), 'wpbridge.php declares Requires at least: 5.9' );
assert_true( false !== strpos( $plugin_header, 'Requires PHP: 7.4' ), 'wpbridge.php declares Requires PHP: 7.4' );

assert_true( false !== strpos( $readme_text, 'Tested up to: 7.2' ), 'readme.txt declares Tested up to: 7.2' );
assert_true( false !== strpos( $readme_text, 'Requires at least: 5.9' ), 'readme.txt declares Requires at least: 5.9' );
assert_true( false !== strpos( $readme_text, 'Requires PHP: 7.4' ), 'readme.txt declares Requires PHP: 7.4' );

if ( $failures > 0 ) {
	fwrite( STDERR, "\nFAILED: {$failures} assertion(s) failed.\n" );
	exit( 1 );
}
echo "\nALL PASSED.\n";
exit( 0 );
