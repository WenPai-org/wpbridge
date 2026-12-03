<?php
/**
 * Self-update signature policy contracts (P0: signature downgrade).
 *
 * Run once per mode, because the key rings are constants:
 *   php tests/selfupdate-signature-policy-test.php dedicated  (WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS set: strict)
 *   php tests/selfupdate-signature-policy-test.php shared     (only WPBRIDGE_ARTIFACT_PUBLIC_KEYS set)
 *   php tests/selfupdate-signature-policy-test.php none       (shipped default: no key)
 *   php tests/selfupdate-signature-policy-test.php empty|string|badkey
 *       (WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS defined but holds no valid key: strict, fail closed)
 *
 * Policy under test:
 * - Dedicated ring set => every self-update must carry a valid Ed25519
 *   signature and SHA-256; no server field can weaken this.
 * - Shared ring only => a present signature is verified against it and
 *   rejected if invalid/untrusted; a missing signature is allowed + warning.
 * - No ring => cannot verify signatures: allowed + warning.
 * - All modes: an advertised SHA-256 must match the downloaded package.
 */

$mode = $argv[1] ?? '';
if ( ! in_array( $mode, [ 'dedicated', 'shared', 'none', 'empty', 'string', 'badkey' ], true ) ) {
	fwrite( STDERR, "usage: php selfupdate-signature-policy-test.php dedicated|shared|none|empty|string|badkey\n" );
	exit( 2 );
}

$b64url = static function ( string $value ): string {
	return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
};

// Frozen fixture key (same seed as artifact-signature-test.php).
$keypair    = sodium_crypto_sign_seed_keypair( str_repeat( "\x33", SODIUM_CRYPTO_SIGN_SEEDBYTES ) );
$public_key = $b64url( sodium_crypto_sign_publickey( $keypair ) );
$secret_key = sodium_crypto_sign_secretkey( $keypair );

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/wpbridge-sigpolicy-' . getmypid() );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WPBRIDGE_VERSION', '1.3.1' );
$ring = static function ( string $key ): array {
	return [
		'release-2026q3' => [
			'public_key' => $key,
			'status'     => 'active',
			'not_before' => '2026-01-01T00:00:00Z',
		],
	];
};
define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );
if ( 'empty' === $mode ) {
	define( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS', [] );
} elseif ( 'string' === $mode ) {
	define( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS', $public_key );
} elseif ( 'badkey' === $mode ) {
	define( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS', [ 'release-2026q3' => 'not-a-key' ] );
}
if ( 'dedicated' === $mode ) {
	// One valid key plus one broken entry: Site Health must count only the valid one.
	define( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS', $ring( $public_key ) + [ 'broken' => 'not-a-key' ] );
	// Same kid, different key: proves the self-updater does not read the shared ring in strict mode.
	$other = sodium_crypto_sign_publickey( sodium_crypto_sign_seed_keypair( str_repeat( "\x44", SODIUM_CRYPTO_SIGN_SEEDBYTES ) ) );
	define( 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS', $ring( $b64url( $other ) ) );
} elseif ( 'shared' === $mode ) {
	define( 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS', $ring( $public_key ) );
}

require __DIR__ . '/selfupdate-signature-policy/stubs.php';
require __DIR__ . '/selfupdate-signature-policy/helpers.php';

if ( 'dedicated' === $mode ) {
	require __DIR__ . '/selfupdate-signature-policy/mode-dedicated.php';
} else {
	require __DIR__ . '/selfupdate-signature-policy/mode-shared-and-none.php';
}

exit( $failures > 0 ? 1 : 0 );
