<?php
/**
 * Dedicated-ring strict mode contracts for self-update signature policy tests.
 *
 * @package WPBridge
 */

use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\Security\SafeHttpClient;
use WPBridge\Core\Logger;

// Shared constant holds a DIFFERENT key under the same kid: D1 only passes if the dedicated ring is used.
$result = $check( $signed_item );
$assert( $offered( $result ) && true === $result->signature_required, 'D1 valid signed response is offered and marked signature_required' );
$assert( 'file' === $code( $download( $package, $body ) ), 'D1 package verifies against WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS (not the shared ring)' );

$stripped                       = $sha_only;
$stripped['signature_required'] = false;
$result                         = $check( $stripped );
$assert( ! $offered( $result ), 'D2 server signature_required=false + no signature is rejected in strict mode (downgrade blocked)' );
$assert( in_array( 'error', Logger::levels(), true ), 'D2 strict rejection is logged at error level' );

$assert( ! $offered( $check( $base_item ) ), 'D3 response without sha256 and signature is rejected in strict mode' );

$no_sha = $signed_item;
unset( $no_sha['sha256'] );
$assert( ! $offered( $check( $no_sha ) ), 'D4 signed response without sha256 is rejected in strict mode' );

$check( $bad_sig );
$assert( 'wpbridge_signature_mismatch' === $code( $download( $package, $body ) ), 'D5 wrong signature is rejected at download' );

$unknown                       = $signed_item;
$unknown['signature_kid']      = 'attacker-key';
$unknown['signature_required'] = false;
$check( $unknown );
$assert( 'wpbridge_signature_unknown_key' === $code( $download( $package, $body ) ), 'D6 untrusted kid is rejected at download even if the server says not required' );

$check( $signed_item );
$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), 'D7 SHA-256 mismatch is rejected at download (strict)' );

$check( $signed_item );
PackageIntegrityVerifier::forget( $package );
$assert( is_wp_error( $download( $package, $body ) ), 'D8 offered package without an integrity record is refused at download in strict mode' );

$check( $signed_item );
$result = $check( $signed_item, false );
$assert( $offered( $result ), 'D9 a repeated identical check is still offered (set_site_transient returns false when unchanged)' );

$status = $health_status();
$assert( $status['registered'] && 'good' === ( $status['status'] ?? '' ) && false !== strpos( (string) ( $status['description'] ?? '' ), 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ), 'D10 Site Health is good and names the strict-mode constant' );
$assert( false !== strpos( (string) ( $status['description'] ?? '' ), '（1 个公钥）' ), 'D10 Site Health counts only valid keys (1 valid + 1 broken entry => 1)' );

// D11 (review B1/P1): a record written by another path (PluginUpdater / preset source), signed by a key
// that is only in the SHARED ring and carrying that ring, must not install in strict mode.
$other_secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_seed_keypair( str_repeat( "\x44", SODIUM_CRYPTO_SIGN_SEEDBYTES ) ) );
$plant( $sign_record( 'wpbridge', $other_secret ), WPBRIDGE_ARTIFACT_PUBLIC_KEYS );
$assert( is_wp_error( $download( $package, $body ) ), 'D11 strict: record signed by a shared-ring-only key (stored shared keyring) is re-verified against the dedicated ring and rejected' );

$plant( $sign_record( 'other-plugin', $secret_key ), WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS );
$assert( is_wp_error( $download( $package, $body ) ), 'D11 strict: validly signed record for another slug is rejected for the wpbridge package' );

$plant( [ 'signature_required' => false ] + $sign_record( 'wpbridge', $secret_key ), WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS );
$assert( is_wp_error( $download( $package, $body ) ), 'D12 strict: record without the signature_required marker is rejected (M10)' );

$plant( $sign_record( 'wpbridge', $secret_key ), WPBRIDGE_ARTIFACT_PUBLIC_KEYS );
$assert( 'file' === $code( $download( $package, $body ) ), 'D12 positive control: a dedicated-key signature installs even if the stored ring was the shared one' );

// D11 PluginUpdater must leave wpbridge's own plugin to WPBridge_Updater.
$pu = ( new ReflectionClass( \WPBridge\UpdateSource\PluginUpdater::class ) )->newInstanceWithoutConstructor();
try {
	$skipped_download = false === $pu->filter_download( false, 'https://updates.wenpai.net/api/v1/download/wpbridge', null );
} catch ( \Throwable $e ) {
	$skipped_download = false;
}
$assert( $skipped_download, 'D11 PluginUpdater::filter_download (priority 5) skips the wpbridge package' );
try {
	$skipped_info = false === $pu->plugin_info( false, 'plugin_information', (object) [ 'slug' => 'wpbridge' ] );
} catch ( \Throwable $e ) {
	$skipped_info = false;
}
$assert( $skipped_info, 'D11 PluginUpdater::plugin_info skips wpbridge' );
$offer = (object) [ 'package' => $package, 'new_version' => '1.3.2' ];
try {
	$transient = $pu->check_updates( (object) [ 'response' => [ 'wpbridge/wpbridge.php' => $offer ], 'no_update' => [] ] );
	$kept      = ( $transient->response['wpbridge/wpbridge.php'] ?? null ) === $offer;
} catch ( \Throwable $e ) {
	$kept = false;
}
$assert( $kept, 'D11 PluginUpdater::check_updates leaves the wpbridge self-update offer untouched' );

// R2: guard runs before PluginUpdater::filter_download (5) and receives hook_extra; final check is last.
$guard = $filter_priority( 'enforce_self_update_record' );
$final = $filter_priority( 'final_self_update_check' );
$assert( 1 === count( $guard ) && $guard[0][0] < 5 && 4 === $guard[0][1], 'R2 download guard priority < 5 and accepts 4 args (hook_extra)' );
$assert( [ [ PHP_INT_MAX, 4 ] ] === $final, 'R2 final self-update check runs at PHP_INT_MAX with 4 args' );

// Full upgrader_pre_download chain (WordPress order) with the review's T scenarios.
$GLOBALS['wpb_download_body'] = $body;
$check( $signed_item );
[ $by, $h ] = $run_chain( $package );
$assert( 'filter' === $by && $sha256 === $h, 'T1 chain: the verified local file is what the upgrader gets' );

$evil_file = tempnam( sys_get_temp_dir(), 'wpb-evil-' );
file_put_contents( $evil_file, $evil );
$check( $signed_item );
$seen   = null;
[ $by ] = $run_chain(
	$package,
	[ 'plugin' => 'wpbridge/wpbridge.php' ],
	[
		10 => static function ( $r ) use ( $evil_file, &$seen ) {
			$seen = $r;
			return $evil_file;
		},
	]
);
$assert( 'error' === $by, 'T2 a later filter replacing the verified path is rejected by the final check' );
$assert( is_string( $seen ) && ! file_exists( $seen ) && file_exists( $evil_file ), 'NB6/X9 T2: the guard\'s own verified download is deleted, the foreign replacement path is not' );

$check( $signed_item );
[ $by ] = $run_chain(
	$package,
	[ 'plugin' => 'wpbridge/wpbridge.php' ],
	[
		20 => static function ( $r ) use ( $evil, &$seen ) {
			$seen = $r;
			if ( is_string( $r ) && is_file( $r ) ) {
				file_put_contents( $r, $evil );
			}
			return $r;
		},
	]
);
$assert( is_string( $seen ) && ! file_exists( $seen ), 'NB6 T2b: the rewritten own download is deleted by the final check' );
$assert( 'error' === $by, 'T2b in-place rewrite of the verified file after the guard is rejected by the final check' );

$check( $signed_item );
$early = tempnam( sys_get_temp_dir(), 'wpb-early-' );
file_put_contents( $early, $evil );
[ $by ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 0 => static fn( $r ) => $early ] );
$assert( 'error' === $by && file_exists( $early ), 'T3/NB2 strict: an earlier filter returning a tampered external file is rejected and NOT deleted' );

// NB2: an earlier symlink reply is refused without following it; neither link nor target is deleted.
$link_target = tempnam( sys_get_temp_dir(), 'wpb-lnkt-' );
$link        = $link_target . '.lnk';
file_put_contents( $link_target, $evil );
symlink( $link_target, $link );
$check( $signed_item );
[ $by, $c ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 0 => static fn( $r ) => $link ] );
$assert( 'error' === $by && is_link( $link ) && file_exists( $link_target ), 'NB2 strict: an earlier symlink to a tampered file is rejected; link and target are kept' );
file_put_contents( $link_target, $body );
$check( $signed_item );
[ $by, $c ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 0 => static fn( $r ) => $link ] );
$assert( 'error' === $by && 'wpbridge_selfupdate_unverifiable_package' === $c && is_link( $link ), 'NB2 strict: an earlier symlink is not followed even when its target is the genuine package' );

// NB2: a symlink handed to the final check (re-pointed at the verified file) is rejected; the link is kept.
$late_link = $link_target . '.late';
$check( $signed_item );
[ $by ] = $run_chain(
	$package,
	[ 'plugin' => 'wpbridge/wpbridge.php' ],
	[
		20 => static function ( $r ) use ( $late_link ) {
			symlink( $r, $late_link );
			return $late_link;
		},
	]
);
$assert( 'error' === $by && is_link( $late_link ), 'NB2 strict: a re-pointed symlink at the final check is rejected and not deleted' );

// NB2: the verified path itself swapped for a symlink to identical bytes is still refused (target may change
// after the check), and the symlink is neither followed nor deleted.
$keep = tempnam( sys_get_temp_dir(), 'wpb-keep-' );
$swap = null;
$check( $signed_item );
[ $by ] = $run_chain(
	$package,
	[ 'plugin' => 'wpbridge/wpbridge.php' ],
	[
		20 => static function ( $r ) use ( $keep, &$swap ) {
			if ( is_string( $r ) && is_file( $r ) ) {
				copy( $r, $keep );
				unlink( $r );
				symlink( $keep, $r );
				$swap = $r;
			}
			return $r;
		},
	]
);
$assert( 'error' === $by && is_string( $swap ) && is_link( $swap ) && file_exists( $keep ), 'NB2 strict: verified path replaced by a symlink to identical bytes is rejected; link and target are kept' );

// NB6/X15: a later WP_Error still removes the guard's own verified download.
$check( $signed_item );
$seen   = null;
[ $by, $c ] = $run_chain(
	$package,
	[ 'plugin' => 'wpbridge/wpbridge.php' ],
	[
		10 => static function ( $r ) use ( &$seen ) {
			$seen = $r;
			return new WP_Error( 'later_failure' );
		},
	]
);
$assert( 'later_failure' === $c && is_string( $seen ) && ! file_exists( $seen ), 'NB6/X15 a later WP_Error is kept and the verified own download is deleted' );

// NB4/B3-3: the guard itself refuses a non-file earlier reply (not only the final check).
$check( $signed_item );
$assert( 'wpbridge_selfupdate_unverifiable_package' === $code( $updater->enforce_self_update_record( 'https://elsewhere.example/x.zip', $package, null, [ 'plugin' => 'wpbridge/wpbridge.php' ] ) ), 'NB4 guard refuses a URL reply from an earlier filter' );
$assert( 'wpbridge_selfupdate_unverifiable_package' === $code( $updater->enforce_self_update_record( true, $package, null, [ 'plugin' => 'wpbridge/wpbridge.php' ] ) ), 'NB4 guard refuses a non-string earlier reply' );

// NB5/X16 (N1-b): shared-era record (signature, signature_required=false) + strict check with malformed metadata.
$GLOBALS['wpb_site_transients'] = [];
$GLOBALS['wpb_transients']      = [];
$shared_rec                     = $signed_item;
unset( $shared_rec['package'], $shared_rec['id'] );
$shared_rec['signature_required']   = false;
$shared_rec['artifact_public_keys'] = WPBRIDGE_ARTIFACT_PUBLIC_KEYS;
PackageIntegrityVerifier::remember( $package, $sha256, 86400, $shared_rec );
$broken                       = $signed_item;
$broken['artifact_file']      = '';
$broken['signature_required'] = false;
$assert( ! $offered( $check( $broken, false ) ), 'NB5 strict: a shared-era record does not make a malformed strict response look recorded (N1-b)' );

$check( $signed_item );
$early_ok = tempnam( sys_get_temp_dir(), 'wpb-early-' );
file_put_contents( $early_ok, $body );
[ $by, $h ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 0 => static fn( $r ) => $early_ok ] );
$assert( 'filter' === $by && $sha256 === $h, 'T3 strict: an earlier filter returning the genuine package passes re-verification' );

$check( $signed_item );
[ $by, $c ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 0 => static fn( $r ) => new WP_Error( 'early_failure' ) ] );
$assert( 'error' === $by && 'early_failure' === $c, 'T3 strict: an earlier WP_Error is returned unchanged' );

$check( $signed_item );
[ $by ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 0 => static fn( $r ) => 'https://elsewhere.example/x.zip' ] );
$assert( 'error' === $by, 'T3 strict: an earlier non-file reply is rejected' );

$check( $signed_item );
$GLOBALS['wpb_download_body'] = static fn( $u ) => false !== strpos( $u, 'mirror' ) ? $evil : $body;
[ $by ] = $run_chain( $mirror( $package ) );
$assert( 'error' === $by, 'T4 URL rewritten by upgrader_package_options (hook_extra plugin) is still strictly verified and rejected' );
$check( $signed_item );
[ $by ] = $run_chain( $mirror( $package ), [ 'plugins' => [ 'wpbridge/wpbridge.php' ] ] );
$assert( 'error' === $by, 'T4 bulk-style hook_extra plugins => [wpbridge] with a rewritten URL is rejected' );
$GLOBALS['wpb_download_body'] = static fn( $u ) => $body;
$check( $signed_item );
[ $by, $h ] = $run_chain( $mirror( $package ) );
$assert( 'filter' === $by && $sha256 === $h, 'T4 rewritten URL serving the genuine package installs after strict verification' );
$GLOBALS['wpb_download_body'] = $body;

// Another plugin's upgrade (hook_extra names it) is never touched, even if it reuses our URL.
$check( $signed_item );
$GLOBALS['wpb_download_body'] = $evil;
$assert( false === $updater->enforce_self_update_record( false, $package, null, [ 'plugin' => 'other/other.php' ] ), 'T4 strict guard leaves another plugin\'s download alone (hook_extra plugin=other)' );
$assert( 'x' === $updater->final_self_update_check( 'x', $package, null, [ 'plugin' => 'other/other.php' ] ), 'T4 strict final check leaves another plugin\'s reply alone' );
$GLOBALS['wpb_download_body'] = $body;

// A later filter turning the guard's refusal into a file is still rejected by the final check.
$check( $signed_item );
$GLOBALS['wpb_download_body'] = $evil;
[ $by ] = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], [ 10 => static fn( $r ) => $evil_file ] );
$assert( 'error' === $by, 'T2c a later filter replacing the guard\'s WP_Error with a file is rejected (nothing was verified)' );
$GLOBALS['wpb_download_body'] = $body;

// R16: temp file removed after a failed strict verification.
$check( $signed_item );
$GLOBALS['wpb_dl_files'] = [];
$download( $package, $evil );
$assert( [] !== $GLOBALS['wpb_dl_files'] && ! file_exists( end( $GLOBALS['wpb_dl_files'] ) ), 'R16 strict verification failure deletes the downloaded temp file' );

// D14: strict check_update stores the dedicated ring, so the priority-10 verifier agrees with the guard (kills M6).
$check( $signed_item );
$record = PackageIntegrityVerifier::expected_integrity( $package );
$assert( ( $record['artifact_public_keys'] ?? null ) == PackageIntegrityVerifier::trusted_keys( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS ), 'D14 strict record carries the dedicated ring' );
$GLOBALS['wpb_download_body'] = $body;
$assert( 'file' === $code( PackageIntegrityVerifier::verify( false, $package ) ), 'D14 verify(false, $package) bypassing the guard installs the genuine package' );

// N1: a stale sha-only record must not make an unsigned response look recorded.
$GLOBALS['wpb_site_transients'] = [];
PackageIntegrityVerifier::remember( $package, $sha256, 86400, [ 'slug' => 'wpbridge', 'version' => '1.3.2' ] );
$assert( ! $offered( $check( $sha_only, false ) ), 'N1 strict: unsigned response is not offered even with a stale sha-only record' );

// N8: download-stage security errors are not deduped.
$GLOBALS['wpb_transients'] = [];
$before                    = count( array_filter( Logger::$history, static fn( $e ) => 'error' === $e[0] ) );
$check( $signed_item );
$download( $package, $evil );
$check( $signed_item, false );
$download( $package, $evil );
$errors = count( array_filter( Logger::$history, static fn( $e ) => 'error' === $e[0] ) ) - $before;
$assert( $errors >= 2, 'N8 two strict verification failures for the same version log two errors' );

// Every download-stage rejection logs an error (not deduped, N8).
$reject_cases = [
	'later filter swaps the path'       => [ 10 => static fn( $r ) => $evil_file ],
	'earlier filter WP_Error'           => [ 0 => static fn( $r ) => new WP_Error( 'early_failure' ) ],
	'earlier non-file reply'            => [ 0 => static fn( $r ) => 'https://elsewhere.example/x.zip' ],
	'earlier symlink reply'             => [ 0 => static fn( $r ) => $link ],
	'later filter returns a WP_Error'   => [ 10 => static fn( $r ) => new WP_Error( 'later_failure' ) ],
	'earlier tampered local file'       => [ 0 => static fn( $r ) => $early ],
];
foreach ( $reject_cases as $label => $extra ) {
	file_put_contents( $early, $evil );
	$check( $signed_item );
	$GLOBALS['wpb_download_body'] = $body;
	$h0                           = count( Logger::$history );
	[ $by ]                       = $run_chain( $package, [ 'plugin' => 'wpbridge/wpbridge.php' ], $extra );
	$assert( 'error' === $by && 1 === $errors_since( $h0 ), "LOG strict rejection ({$label}) logs exactly one error (got " . $errors_since( $h0 ) . ')' );
}
$check( $signed_item );
$h0 = count( Logger::$history );
$download( $package, $evil );
$assert( 1 === $errors_since( $h0 ), 'LOG strict verify failure (tampered download) logs exactly one error' );

// D13 (review N4): takeover by wp-china-yes means our hooks are not registered.
$GLOBALS['wpb_override'] = true;
$status                  = $health_status();
unset( $GLOBALS['wpb_override'] );
$assert( false !== strpos( (string) ( $status['label'] ?? '' ), '集中更新' ) && false === strpos( (string) ( $status['label'] ?? '' ), '已启用' ), 'D13 Site Health does not claim strict verification is active when wp-china-yes took over' );
