<?php
/**
 * Shared fixtures and test helpers for self-update signature policy tests.
 *
 * @package WPBridge
 */

use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\Security\SafeHttpClient;
use WPBridge\Core\Logger;

require_once dirname( __DIR__, 2 ) . '/includes/Security/SodiumSafe.php';
require_once dirname( __DIR__, 2 ) . '/includes/Security/PackageIntegrityVerifier.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-wenpai-updater.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/SiteHealth.php';
require_once dirname( __DIR__, 2 ) . '/includes/UpdateSource/PluginUpdater.php';


$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures, $mode ): void {
	echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . "[{$mode}] " . $message . "\n";
	if ( ! $condition ) {
		++$failures;
	}
};

// Signed release fixture for wpbridge 1.3.2.
$body      = 'wpbridge-1.3.2-release-fixture';
$sha256    = hash( 'sha256', $body );
$file_name = 'wpbridge-1.3.2.zip';
$signed_at = '2026-10-19T00:00:00Z';
$package   = 'https://updates.wenpai.net/downloads/wpbridge-1.3.2.zip';
$canonical = "WENPAI-RELEASE-SIGNATURE-V1\nslug:wpbridge\nversion:1.3.2\nfile:{$file_name}\nsize:" . strlen( $body ) . "\nsha256:{$sha256}\nsigned_at:{$signed_at}\n";
$signature = $b64url( sodium_crypto_sign_detached( $canonical, $secret_key ) );

$base_item   = [
	'id'      => 'wpbridge',
	'slug'    => 'wpbridge',
	'version' => '1.3.2',
	'package' => $package,
];
$signed_item = $base_item + [
	'sha256'             => $sha256,
	'signature_scheme'   => 'ed25519',
	'signature_kid'      => 'release-2026q3',
	'signature'          => $signature,
	'signature_required' => true,
	'artifact_file'      => $file_name,
	'artifact_size'      => strlen( $body ),
	'artifact_signed_at' => $signed_at,
];

$previous = (object) [ 'marker' => 'previous' ];
$updater  = new WPBridge_Updater( 'wpbridge/wpbridge.php', WPBRIDGE_VERSION );

// Run one update check against a canned server item, then (optionally) the download.
$check = static function ( array $item, bool $fresh = true ) use ( $updater, $previous ) {
	SafeHttpClient::$calls          = 0;
	SafeHttpClient::$response       = [
		'code' => 200,
		'body' => json_encode( [ 'plugins' => [ 'wpbridge/wpbridge.php' => $item ] ] ),
	];
	Logger::$entries                = [];
	if ( $fresh ) {
		$GLOBALS['wpb_site_transients'] = [];
		$GLOBALS['wpb_transients']      = [];
	}
	$result                         = $updater->check_update( $previous, [ 'Version' => WPBRIDGE_VERSION ], 'wpbridge/wpbridge.php', [] );
	if ( is_object( $result ) && isset( $result->package ) ) {
		// Mirror WordPress: the offer is cached in update_plugins until download.
		$GLOBALS['wpb_site_transients']['update_plugins'] = (object) [ 'response' => [ 'wpbridge/wpbridge.php' => $result ] ];
	}
	return $result;
};
$download = static function ( string $package_url, string $file_body ) use ( $updater ) {
	$GLOBALS['wpb_download_body'] = $file_body;
	$reply                        = false;
	if ( method_exists( $updater, 'enforce_self_update_record' ) ) {
		$reply = $updater->enforce_self_update_record( $reply, $package_url );
	}
	return PackageIntegrityVerifier::verify( $reply, $package_url );
};
$offered = static function ( $result ) use ( $previous ): bool {
	return $result !== $previous && is_object( $result ) && isset( $result->new_version );
};
$code = static function ( $value ): string {
	return is_wp_error( $value ) ? (string) $value->get_error_code() : ( is_string( $value ) && is_file( $value ) ? 'file' : var_export( $value, true ) );
};

// A present-but-wrong signature, and a tampered body, are shared fixtures.
$bad_sig              = $signed_item;
$bad_sig['signature'] = str_repeat( 'A', 86 );
$sha_only             = $base_item + [ 'sha256' => $sha256 ];
$health_status        = static function (): array {
	SafeHttpClient::$calls = 0;
	$health                = ( new ReflectionClass( \WPBridge\Core\SiteHealth::class ) )->newInstanceWithoutConstructor();
	$tests                 = $health->add_tests( [] );
	$status                = method_exists( $health, 'test_selfupdate_signature' ) ? $health->test_selfupdate_signature() : [];
	$status['registered']  = isset( $tests['direct']['wpbridge_selfupdate_signature'] );
	return $status;
};
$warned_with = static function ( string $needle ): bool {
	foreach ( Logger::$entries as $entry ) {
		if ( 'warning' === $entry[0] && false !== strpos( $entry[1], $needle ) ) {
			return true;
		}
	}
	return false;
};

// Signs an arbitrary record with a given secret key (fixtures for other code paths).
$sign_record = static function ( string $slug, string $secret ) use ( $body, $sha256, $signed_at, $b64url ): array {
	$file      = $slug . '-1.3.2.zip';
	$canonical = "WENPAI-RELEASE-SIGNATURE-V1\nslug:{$slug}\nversion:1.3.2\nfile:{$file}\nsize:" . strlen( $body ) . "\nsha256:{$sha256}\nsigned_at:{$signed_at}\n";
	return [
		'slug'               => $slug,
		'version'            => '1.3.2',
		'artifact_file'      => $file,
		'artifact_size'      => strlen( $body ),
		'artifact_signed_at' => $signed_at,
		'signature_scheme'   => 'ed25519',
		'signature_kid'      => 'release-2026q3',
		'signature'          => $b64url( sodium_crypto_sign_detached( $canonical, $secret ) ),
		'signature_required' => true,
	];
};
// Caches an offer for the wpbridge package and a record written by some other code path.
$plant = static function ( array $record, array $keyring ) use ( $package, $sha256 ): void {
	$GLOBALS['wpb_site_transients']                   = [];
	$GLOBALS['wpb_site_transients']['update_plugins'] = (object) [ 'response' => [ 'wpbridge/wpbridge.php' => (object) [ 'package' => $package, 'new_version' => '1.3.2', 'sha256' => $sha256, 'signature' => $record['signature'] ] ] ];
	PackageIntegrityVerifier::remember( $package, $sha256, 86400, $record + [ 'artifact_public_keys' => $keyring ] );
};
$digest_tail_changed = substr( $sha256, 0, 32 ) . strrev( substr( $sha256, 32 ) );
if ( $digest_tail_changed === $sha256 ) {
	$digest_tail_changed = substr( $sha256, 0, 63 ) . ( 'f' === $sha256[63] ? 'e' : 'f' );
}
$warnings_total = static function (): int {
	return count( array_filter( Logger::$history, static fn( $e ) => 'warning' === $e[0] ) );
};
$no_php_warning = static function ( callable $fn ) {
	$raised = false;
	set_error_handler(
		static function () use ( &$raised ) {
			$raised = true;
			return true;
		}
	);
	$result = $fn();
	restore_error_handler();
	return [ $result, $raised ];
};

// Mimics WP_Upgrader::download_package(): runs every registered upgrader_pre_download
// callback (plus test-only extras) in priority order with WordPress' argument list,
// then falls back to core's own download_url() when the chain returns false.
$run_chain = static function ( string $package_url, array $hook_extra = [ 'plugin' => 'wpbridge/wpbridge.php' ], array $extra = [] ) {
	$chain = [];
	$seq   = 0;
	foreach ( $GLOBALS['wpb_filters'] as $f ) {
		if ( 'upgrader_pre_download' === $f[0] ) {
			$chain[] = [ $f[2] ?? 10, $seq++, $f[1], $f[3] ?? 1 ];
		}
	}
	foreach ( $extra as $prio => $cb ) {
		$chain[] = [ $prio, $seq++, $cb, 2 ];
	}
	usort( $chain, static fn( $a, $b ) => [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ] );
	$reply = false;
	foreach ( $chain as $link ) {
		$reply = call_user_func_array( $link[2], array_slice( [ $reply, $package_url, null, $hook_extra ], 0, $link[3] ) );
	}
	if ( is_wp_error( $reply ) ) {
		return [ 'error', (string) $reply->get_error_code() ];
	}
	$by = 'filter';
	if ( false === $reply ) {
		$reply = download_url( $package_url );
		$by    = 'core';
	}
	return [ $by, is_string( $reply ) && is_file( $reply ) ? hash_file( 'sha256', $reply ) : var_export( $reply, true ) ];
};
$filter_priority = static function ( string $method ): array {
	$found = [];
	foreach ( $GLOBALS['wpb_filters'] as $f ) {
		if ( 'upgrader_pre_download' === $f[0] && is_array( $f[1] ) && ( $f[1][1] ?? '' ) === $method ) {
			$found[] = [ $f[2] ?? 10, $f[3] ?? 1 ];
		}
	}
	return $found;
};
$evil       = 'wpbridge-1.3.2-EVIL';
$mirror     = static fn( string $u ): string => str_replace( 'updates.wenpai.net', 'mirror.example', $u );
$sha_reject = static function ( array $item ) use ( $check, $offered, $no_php_warning ): bool {
	[ $result, $raised ] = $no_php_warning( static fn() => $check( $item ) );
	return ! $raised && ! $offered( $result );
};

// Errors logged since $from (index into Logger::$history), optionally filtered by message needle.
$errors_since = static function ( int $from, string $needle = '' ): int {
	$n = 0;
	foreach ( array_slice( Logger::$history, $from ) as $entry ) {
		if ( 'error' === $entry[0] && ( '' === $needle || false !== strpos( $entry[1], $needle ) ) ) {
			++$n;
		}
	}
	return $n;
};
