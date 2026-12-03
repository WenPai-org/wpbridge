<?php
/**
 * Fail-closed, shared-ring, and no-ring contracts for self-update signature policy tests.
 *
 * @package WPBridge
 */

use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\Security\SafeHttpClient;
use WPBridge\Core\Logger;

if ( in_array( $mode, [ 'empty', 'string', 'badkey' ], true ) ) {
	$assert( ! $offered( $check( $signed_item ) ), 'E1 dedicated constant without a valid key: even a validly signed update is not offered (fail closed)' );
	$assert( ! $offered( $check( $base_item ) ), 'E2 dedicated constant without a valid key: unsigned update is not offered' );
	$plant( $sign_record( 'wpbridge', $secret_key ), [ 'release-2026q3' => [ 'public_key' => $public_key, 'status' => 'active' ] ] );
	$assert( is_wp_error( $download( $package, $body ) ), 'E3 dedicated constant without a valid key: install is refused even with a planted valid record' );
	$status = $health_status();
	$assert( 'recommended' === ( $status['status'] ?? '' ) && false !== strpos( (string) ( $status['description'] ?? '' ) . (string) ( $status['label'] ?? '' ), '配置错误：WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 无有效公钥，自更新已暂停' ), 'E4 Site Health reports the configuration error as recommended' );
} elseif ( 'shared' === $mode ) {
	$result = $check( $base_item );
	$assert( $offered( $result ), 'S1 unsigned response is offered when only the shared ring is set (commercial-source sites keep self-updating)' );
	$assert( in_array( 'warning', Logger::levels(), true ), 'S1 unsigned offer logs a warning' );
	$assert( false === $download( $package, $body ), 'S1 unsigned package without sha256 is left to WordPress' );

	$check( $sha_only );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), 'S2 SHA-256 mismatch is rejected at download (shared-only, unsigned)' );

	$result = $check( $signed_item );
	$assert( $offered( $result ), 'S3 valid signature is offered' );
	$assert( 'file' === $code( $download( $package, $body ) ), 'S3 present signature verifies against the shared ring' );

	$wrong                       = $bad_sig;
	$wrong['signature_required'] = false;
	$check( $wrong );
	$assert( 'wpbridge_signature_mismatch' === $code( $download( $package, $body ) ), 'S4 present wrong signature is rejected even when the server says signature_required=false' );

	$unknown                       = $signed_item;
	$unknown['signature_kid']      = 'attacker-key';
	$unknown['signature_required'] = false;
	$check( $unknown );
	$assert( 'wpbridge_signature_unknown_key' === $code( $download( $package, $body ) ), 'S5 present signature from an untrusted kid is rejected' );

	$broken                       = $signed_item;
	$broken['artifact_file']      = '';
	$broken['signature_required'] = false;
	$assert( ! $offered( $check( $broken ) ), 'S6 present signature with malformed metadata is not offered (cannot fall back to unsigned)' );

	$check( $sha_only );
	PackageIntegrityVerifier::forget( $package );
	$assert( is_wp_error( $download( $package, $body ) ), 'S7 advertised sha256 whose record was lost is refused at download' );

	$result = $check( $sha_only + [ 'signature_required' => true ] );
	$assert( ! $offered( $result ), 'S9 server signature_required=true with the signature missing is rejected in shared mode' );

	$check( $base_item + [ 'sha256' => $digest_tail_changed ] );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body ) ), 'S10 digest differing only in its second half is rejected (M5)' );

	$check( $base_item + [ 'sha256' => '', 'checksum_sha256' => $sha256 ] );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), 'S11 empty sha256 does not mask a valid checksum_sha256 (review N2)' );
	$assert( $sha_reject( $sha_only + [ 'checksum_sha256' => [ 'x' ] ] ), "S12 shared: malformed checksum_sha256 rejects even with a valid sha256 (N2')" );

	// Tester e293805: A-3/A-5/A-m5 were refused by PackageIntegrityVerifier::verify (priority 10) without any log.
	foreach ( [
		'A-5 tampered package vs advertised sha256 (signature valid)' => [ $signed_item, $evil ],
		'A-3 signature does not match the downloaded package'          => [ $signed_item, $body . 'x' ],
		'sha-only offer, tampered package'                             => [ $sha_only, $evil ],
	] as $label => [ $offer_item, $served ] ) {
		$check( $offer_item );
		$GLOBALS['wpb_download_body'] = $served;
		$h0                           = count( Logger::$history );
		[ $by ]                       = $run_chain( $package );
		$assert( 'error' === $by && 1 === $errors_since( $h0 ), "LOG shared rejection ({$label}) logs one error (got " . $errors_since( $h0 ) . ')' );
	}
	$GLOBALS['wpb_download_body'] = $body;

	$status = $health_status();
	$assert( $status['registered'] && 'good' === ( $status['status'] ?? '' ) && false !== strpos( (string) ( $status['description'] ?? '' ), 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ), 'S8 Site Health is good (not recommended) and explains WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' );
} else {
	$result = $check( $base_item );
	$assert( $offered( $result ) && false === $result->signature_required, 'N1 unsigned response is offered when no key is configured' );
	$assert( in_array( 'warning', Logger::levels(), true ), 'N1 unsigned offer logs a warning' );
	$assert( false === $download( $package, $body ), 'N1 unsigned package without sha256 is left to WordPress' );

	$check( $sha_only );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), 'N2 SHA-256 mismatch is rejected at download (no keys)' );

	$result = $check( $signed_item );
	$assert( $offered( $result ) && $warned_with( '未配置公钥，签名未校验' ), 'N3 present signature with no key configured is allowed with warning 未配置公钥，签名未校验' );
	$assert( 'file' === $code( $download( $package, $body ) ), 'N3 package with an unverifiable signature installs after its SHA-256 matches' );

	$check( $bad_sig );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), 'N4 unverifiable signature does not skip the SHA-256 check' );

	$result = $check( $sha_only + [ 'signature_required' => true ] );
	$assert( ! $offered( $result ) && in_array( 'error', Logger::levels(), true ), 'N5 server signature_required=true with the signature missing is rejected even without keys (server may only tighten)' );

	$result = $check( $signed_item );
	$assert( $offered( $result ) && $warned_with( '未配置公钥，签名未校验' ), 'N5b server signature_required=true with a signature present but no key is allowed with warning' );

	$malformed           = $base_item;
	$malformed['sha256'] = 'not-a-sha256';
	$assert( ! $offered( $check( $malformed ) ), 'N6 a malformed advertised sha256 is not offered' );

	$check( $sha_only );
	PackageIntegrityVerifier::forget( $package );
	$assert( is_wp_error( $download( $package, $body ) ), 'N7 advertised sha256 whose record was lost is refused at download' );

	$check( $base_item + [ 'sha256' => $digest_tail_changed ] );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body ) ), 'N9 digest differing only in its second half is rejected (M5)' );

	$check( $base_item + [ 'sha256' => '', 'checksum_sha256' => $sha256 ] );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), 'N10 empty sha256 does not mask a valid checksum_sha256 (review N2)' );

	[ $result, $raised ] = $no_php_warning( static fn() => $check( $base_item + [ 'signature' => [ 'y' ] ] ) );
	$assert( ! $raised && $offered( $result ), 'N11 a non-string signature is treated as absent without PHP warnings' );
	$assert( $sha_reject( $base_item + [ 'sha256' => [ $sha256 ] ] ), "N2' none: array sha256 is malformed => not offered, no PHP warning" );
	$assert( $sha_reject( $base_item + [ 'sha256' => 12345 ] ), "N2' none: numeric sha256 is malformed => not offered" );
	$assert( $sha_reject( $base_item + [ 'sha256' => (object) [ 'a' => 1 ] ] ), "N2' none: object sha256 is malformed => not offered" );
	$assert( $sha_reject( $base_item + [ 'sha256' => $sha256, 'checksum_sha256' => [ 'x' ] ] ), "N2' none: a malformed checksum_sha256 next to a valid sha256 is still rejected" );
	$assert( $sha_reject( $base_item + [ 'sha256' => $sha256, 'checksum_sha256' => hash( 'sha256', 'other' ) ] ), "N2' none: two well-formed but different digests are rejected" );
	$h0 = count( Logger::$history );
	$sha_reject( $base_item + [ 'sha256' => $sha256, 'checksum_sha256' => hash( 'sha256', 'other' ) ] );
	$assert( 1 === $errors_since( $h0, '不一致' ) && 0 === $errors_since( $h0, '格式无效' ), 'MISMATCH two different digests log their own message (not the malformed-format one)' );
	$h0 = count( Logger::$history );
	$sha_reject( $base_item + [ 'sha256' => [ $sha256 ] ] );
	$sha_reject( $base_item + [ 'sha256' => 'abc' ] );
	$assert( 2 === $errors_since( $h0, '格式无效' ) && 0 === $errors_since( $h0, '不一致' ), 'MISMATCH malformed digests keep the format-invalid message' );
	$h0 = count( Logger::$history );
	$sha_reject( $base_item + [ 'sha256' => 'abc', 'checksum_sha256' => hash( 'sha256', 'other' ) ] );
	$assert( 1 === $errors_since( $h0, '格式无效' ), 'MISMATCH one malformed plus one valid digest reports the format error' );
	$check( $sha_only );
	$GLOBALS['wpb_download_body'] = $evil;
	$h0                           = count( Logger::$history );
	[ $by ]                       = $run_chain( $package );
	$assert( 'error' === $by && 1 === $errors_since( $h0 ), 'LOG none-mode checksum mismatch at download logs one error' );
	$GLOBALS['wpb_download_body'] = $body;
	$check( $base_item + [ 'sha256' => $sha256, 'checksum_sha256' => strtoupper( $sha256 ) ] );
	$assert( 'file' === $code( $download( $package, $body ) ), "N2' none: the same digest in both fields (any case) is accepted" );
	$check( $base_item + [ 'sha256' => null, 'checksum_sha256' => $sha256 ] );
	$assert( 'wpbridge_checksum_mismatch' === $code( $download( $package, $body . 'x' ) ), "N2' none: null sha256 counts as absent and checksum_sha256 is enforced" );

	// T4 (all modes keep the checksum): rewritten URL still checks the advertised digest.
	$check( $sha_only );
	$GLOBALS['wpb_download_body'] = static fn( $u ) => $evil;
	[ $by, $c ] = $run_chain( $mirror( $package ) );
	$assert( 'error' === $by && 'wpbridge_checksum_mismatch' === $c, 'T4 none: rewritten URL still enforces the advertised sha256' );
	$GLOBALS['wpb_download_body'] = $body;

	$before = $warnings_total();
	$check( $base_item );
	$check( $base_item, false );
	$check( $base_item, false );
	$assert( 1 === $warnings_total() - $before, 'N12 the unsigned-offer warning is logged once per plugin+version+event per day (review N3)' );

	$status = $health_status();
	$assert( $status['registered'] && 'good' === ( $status['status'] ?? '' ) && false !== strpos( (string) ( $status['description'] ?? '' ), 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ), 'N8 Site Health is good (not recommended) and explains WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' );
	$assert( 0 === SafeHttpClient::$calls, 'N8 Site Health signature check makes no network calls' );
}
