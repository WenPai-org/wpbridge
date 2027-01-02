<?php
/**
 * Verifies update package digests and detached Ed25519 signatures.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PackageIntegrityVerifier {
	const TRANSIENT_PREFIX = 'wpbridge_package_sha256_';
	const SIGNATURE_SCHEME = 'ed25519'; // wenpai-lint-disable-line copy-hard-bans
	const CANONICAL_HEADER = 'WENPAI-RELEASE-SIGNATURE-V1';
	const DEFAULT_MAX_ZIP_BYTES = 268435456;
	const DEFAULT_MAX_UNCOMPRESSED_BYTES = 536870912;
	const MAX_ZIP_ENTRIES = 20000;

	/** @var bool */
	private static $initialized = false;

	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;
		add_filter( 'upgrader_pre_download', [ __CLASS__, 'verify' ], 10, 2 );
	}

	/**
	 * Remember integrity metadata from an update response.
	 *
	 * Trust roots are supplied only by local source configuration. A public key
	 * returned by the remote Bridge is deliberately not accepted here.
	 */
	public static function remember( string $package, string $sha256, int $ttl = DAY_IN_SECONDS, array $signature = [] ): bool {
		$sha256 = strtolower( trim( $sha256 ) );
		if ( 'https' !== wp_parse_url( $package, PHP_URL_SCHEME ) || ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
			return false;
		}

		$record = self::normalize_record( array_merge( $signature, [ 'sha256' => $sha256 ] ) );
		if ( is_wp_error( $record ) ) {
			return false;
		}
		return set_site_transient( self::key( $package ), $record, max( 300, $ttl ) );
	}

	/**
	 * @param mixed  $reply Existing pre-download result.
	 * @param string $package Package URL.
	 * @return mixed
	 */
	public static function verify( $reply, $package ) {
		if ( false !== $reply || ! is_string( $package ) ) {
			return $reply;
		}

		$record = self::stored_record( $package );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( null === $record ) {
			return $reply; // Legacy source: no advertised digest or signature policy.
		}

		$file = SafeHttpClient::download( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$result = self::verify_file( $file, $record );
		if ( is_wp_error( $result ) ) {
			wp_delete_file( $file );
			return $result;
		}

		$zip_result = self::verify_zip_archive( $file );
		if ( is_wp_error( $zip_result ) ) {
			wp_delete_file( $file );
			return $zip_result;
		}

		delete_site_transient( self::key( $package ) );
		return $file;
	}

	/** Verify a file already downloaded through a protected Bridge grant. */
	public static function verify_downloaded_file( string $file, array $record ) {
		$record = self::normalize_record( $record );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		return self::verify_file( $file, $record );
	}

	/** Return the full locally remembered record for an authorized downloader. */
	public static function expected_integrity( string $package ): array {
		$record = self::stored_record( $package );
		return is_array( $record ) ? $record : [];
	}

	/** Return a previously advertised digest for backward-compatible callers. */
	public static function expected( string $package ): string {
		$record = self::stored_record( $package );
		return is_array( $record ) ? $record['sha256'] : '';
	}

	public static function forget( string $package ): void {
		delete_site_transient( self::key( $package ) );
	}

	/**
	 * Apply a deployment-owned allowlist to source-local trust roots.
	 *
	 * When a deployment keyring exists, source metadata may only repeat an
	 * approved kid with the exact same public key. It cannot rotate, replace, or
	 * append trust roots. An invalid source overlay poisons the effective ring so
	 * a required signature subsequently fails closed as an unknown kid.
	 */
	public static function restrict_to_deployment_keyring( array $deployment, array $source ): array {
		$approved = self::normalize_keyring( $deployment );
		foreach ( $source as $kid => $entry ) {
			$source_key = is_array( $entry ) ? ( $entry['public_key'] ?? '' ) : $entry;
			$candidate = self::normalize_keyring( [ $kid => $source_key ] );
			if ( 1 !== count( $candidate ) || ! isset( $approved[ $kid ] ) || ! hash_equals( $approved[ $kid ]['public_key'], $candidate[ $kid ]['public_key'] ) ) {
				return [];
			}
		}
		return $approved;
	}

	/**
	 * Validate ZIP archive structure, Zip Slip traversal/absolute paths, symlinks,
	 * entry count, and compressed/uncompressed byte limits before installation.
	 *
	 * @param string $file                   Local package file path.
	 * @param int    $max_compressed_bytes   Optional compressed byte cap override.
	 * @param int    $max_uncompressed_bytes Optional uncompressed byte cap override.
	 * @return true|\WP_Error
	 */
	public static function verify_zip_archive( string $file, int $max_compressed_bytes = 0, int $max_uncompressed_bytes = 0 ) {
		if ( '' === $file || is_link( $file ) || ! is_file( $file ) ) {
			return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包文件不存在或类型无效。', 'wpbridge' ) );
		}

		$compressed_cap = $max_compressed_bytes > 0 ? $max_compressed_bytes : self::max_zip_bytes();
		$uncompressed_cap = $max_uncompressed_bytes > 0 ? $max_uncompressed_bytes : self::max_uncompressed_bytes();

		clearstatcache( true, $file );
		$compressed_size = filesize( $file );
		if ( ! is_int( $compressed_size ) || $compressed_size < 1 ) {
			return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包文件为空。', 'wpbridge' ) );
		}
		if ( $compressed_size > $compressed_cap ) {
			return new \WP_Error( 'wpbridge_package_too_large', __( '更新包体积超出安全上限，已中止安装。', 'wpbridge' ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'wpbridge_zip_unavailable', __( '当前 PHP 环境缺少 ZipArchive 扩展，无法安全校验更新包。', 'wpbridge' ) );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包不是有效的 ZIP 归档文件。', 'wpbridge' ) );
		}

		if ( $zip->numFiles < 1 || $zip->numFiles > self::MAX_ZIP_ENTRIES ) {
			$zip->close();
			return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包 ZIP 条目数量异常，已中止安装。', 'wpbridge' ) );
		}

		$total_uncompressed = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = $zip->getNameIndex( $i );
			if ( ! is_string( $entry ) || '' === $entry || false !== strpos( $entry, "\0" ) ) {
				$zip->close();
				return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包包含无效文件名条目。', 'wpbridge' ) );
			}

			$normalized = str_replace( '\\', '/', $entry );
			$segments   = explode( '/', trim( $normalized, '/' ) );
			if (
				0 === strpos( $normalized, '/' )
				|| 1 === preg_match( '/^[A-Za-z]:/', $normalized )
				|| in_array( '..', $segments, true )
			) {
				$zip->close();
				return new \WP_Error(
					'wpbridge_zip_slip_detected',
					__( '更新包包含非法路径穿越或绝对路径条目，已中止安装。', 'wpbridge' ),
					[ 'entry' => $entry ]
				);
			}

			$opsys      = 0;
			$attributes = 0;
			if ( $zip->getExternalAttributesIndex( $i, $opsys, $attributes ) && 3 === $opsys ) {
				if ( ( ( $attributes >> 16 ) & 0170000 ) === 0120000 ) {
					$zip->close();
					return new \WP_Error(
						'wpbridge_zip_symlink_forbidden',
						__( '更新包包含符号链接条目，已中止安装。', 'wpbridge' ),
						[ 'entry' => $entry ]
					);
				}
			}

			$stat       = $zip->statIndex( $i );
			$entry_size = is_array( $stat ) && isset( $stat['size'] ) ? (int) $stat['size'] : 0;
			if ( $entry_size < 0 ) {
				$zip->close();
				return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包条目大小异常。', 'wpbridge' ) );
			}

			$total_uncompressed += $entry_size;
			if ( $total_uncompressed > $uncompressed_cap ) {
				$zip->close();
				return new \WP_Error( 'wpbridge_package_too_large', __( '更新包解压后体积超出安全上限，已中止安装。', 'wpbridge' ) );
			}
		}

		$zip->close();
		return true;
	}

	private static function max_zip_bytes(): int {
		$limit = defined( 'WPBRIDGE_MAX_PACKAGE_BYTES' ) ? (int) WPBRIDGE_MAX_PACKAGE_BYTES : self::DEFAULT_MAX_ZIP_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			$limit = (int) apply_filters( 'wpbridge_max_package_bytes', $limit );
		}
		return $limit > 0 ? $limit : self::DEFAULT_MAX_ZIP_BYTES;
	}

	private static function max_uncompressed_bytes(): int {
		$limit = defined( 'WPBRIDGE_MAX_UNCOMPRESSED_BYTES' ) ? (int) WPBRIDGE_MAX_UNCOMPRESSED_BYTES : self::DEFAULT_MAX_UNCOMPRESSED_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			$limit = (int) apply_filters( 'wpbridge_max_uncompressed_bytes', $limit );
		}
		return $limit > 0 ? $limit : self::DEFAULT_MAX_UNCOMPRESSED_BYTES;
	}

	/** @return true|\WP_Error */
	private static function verify_file( string $file, array $record ) {
		clearstatcache( true, $file );
		if ( '' === $file || is_link( $file ) || ! is_file( $file ) ) {
			return new \WP_Error( 'wpbridge_invalid_zip', __( '更新包文件不存在或类型无效。', 'wpbridge' ) );
		}
		$file_size = filesize( $file );
		if ( ! is_int( $file_size ) || $file_size > self::max_zip_bytes() ) {
			return new \WP_Error( 'wpbridge_package_too_large', __( '更新包体积超出安全上限，已中止安装。', 'wpbridge' ) );
		}
		$actual = hash_file( 'sha256', $file );
		if ( ! is_string( $actual ) || ! hash_equals( $record['sha256'], strtolower( $actual ) ) ) {
			return new \WP_Error(
				'wpbridge_checksum_mismatch',
				__( '更新包 SHA-256 校验失败，已中止安装。', 'wpbridge' ),
				[ 'expected' => $record['sha256'], 'actual' => (string) $actual ]
			);
		}

		if ( $record['signature_required'] || '' !== $record['signature'] ) {
			clearstatcache( true, $file );
			$actual_size = filesize( $file );
			if ( ! is_int( $actual_size ) || $actual_size !== $record['artifact_size'] ) {
				return new \WP_Error( 'wpbridge_artifact_size_mismatch', __( '更新包大小与签名元数据不一致，已中止安装。', 'wpbridge' ) );
			}
		}

		if ( ! $record['signature_required'] && '' === $record['signature'] ) {
			return self::verify_zip_if_archive( $file );
		}

		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) || ! defined( 'SODIUM_CRYPTO_SIGN_BYTES' ) ) {
			return new \WP_Error( 'wpbridge_signature_unsupported', __( '当前 PHP 环境无法验证更新包数字签名。', 'wpbridge' ) );
		}
		$key = $record['artifact_public_keys'][ $record['signature_kid'] ] ?? '';
		if ( ! is_array( $key ) ) {
			return new \WP_Error( 'wpbridge_signature_unknown_key', __( '更新包签名使用了未受信任的密钥。', 'wpbridge' ) );
		}
		$signed_at = strtotime( $record['artifact_signed_at'] );
		$not_before = '' === $key['not_before'] ? false : strtotime( $key['not_before'] );
		$not_after  = '' === $key['not_after'] ? false : strtotime( $key['not_after'] );
		if ( false === $signed_at || ( false !== $not_before && $signed_at < $not_before ) || ( false !== $not_after && $signed_at > $not_after ) ) {
			return new \WP_Error( 'wpbridge_signature_key_window', __( '更新包签名时间不在受信密钥的验证窗口内。', 'wpbridge' ) );
		}

		$public_key = self::base64url_decode( $key['public_key'] );
		$signature  = self::base64url_decode( $record['signature'] );
		if ( ! is_string( $public_key ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) || ! is_string( $signature ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
			return new \WP_Error( 'wpbridge_signature_invalid', __( '更新包签名格式无效，已中止安装。', 'wpbridge' ) );
		}

		$canonical = self::canonical( $record );
		if ( ! SodiumSafe::verify_detached( $signature, $canonical, $public_key ) ) {
			return new \WP_Error( 'wpbridge_signature_mismatch', __( '更新包数字签名校验失败，已中止安装。', 'wpbridge' ) );
		}
		return self::verify_zip_if_archive( $file );
	}

	/**
	 * Enforce ZIP structure / Zip Slip safety whenever the verified payload carries ZIP magic bytes.
	 *
	 * @param string $file Verified local file path.
	 * @return true|\WP_Error
	 */
	private static function verify_zip_if_archive( string $file ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads 2 local magic bytes from verified temporary package file.
		$magic = @file_get_contents( $file, false, null, 0, 2 );
		if ( 'PK' === $magic ) {
			return self::verify_zip_archive( $file );
		}
		return true;
	}

	/** @return array|\WP_Error */
	private static function normalize_record( array $record ) {
		$normalized = [
			'sha256'              => strtolower( trim( (string) ( $record['sha256'] ?? '' ) ) ),
			'slug'                => sanitize_title( (string) ( $record['slug'] ?? '' ) ),
			'version'             => trim( (string) ( $record['version'] ?? '' ) ),
			'artifact_file'       => trim( (string) ( $record['artifact_file'] ?? '' ) ),
			'artifact_signed_at'  => trim( (string) ( $record['artifact_signed_at'] ?? '' ) ),
			'artifact_size'       => max( 0, (int) ( $record['artifact_size'] ?? 0 ) ),
			'signature_scheme'    => strtolower( trim( (string) ( $record['signature_scheme'] ?? '' ) ) ),
			'signature_kid'       => trim( (string) ( $record['signature_kid'] ?? '' ) ),
			'signature'           => trim( (string) ( $record['signature'] ?? '' ) ),
			'signature_required'  => ! empty( $record['signature_required'] ),
			'artifact_public_keys' => self::normalize_keyring( $record['artifact_public_keys'] ?? [] ),
		];

		if ( ! preg_match( '/^[a-f0-9]{64}$/', $normalized['sha256'] ) ) {
			return new \WP_Error( 'wpbridge_checksum_missing', __( '更新包缺少有效 SHA-256 摘要。', 'wpbridge' ) );
		}
		$has_signature = '' !== $normalized['signature'] || '' !== $normalized['signature_scheme'] || '' !== $normalized['signature_kid'];
		if ( ! $normalized['signature_required'] && ! $has_signature ) {
			return $normalized;
		}
		if ( self::SIGNATURE_SCHEME !== $normalized['signature_scheme'] || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $normalized['signature_kid'] ) || ! preg_match( '/^[A-Za-z0-9_-]{86}$/', $normalized['signature'] ) ) {
			return new \WP_Error( 'wpbridge_signature_metadata_invalid', __( '更新包签名元数据不完整或格式无效。', 'wpbridge' ) );
		}
		$expected_file = $normalized['slug'] . '-' . $normalized['version'] . '.zip';
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,99}$/', $normalized['slug'] ) || ! preg_match( '/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,63}$/', $normalized['version'] ) || ! hash_equals( $expected_file, $normalized['artifact_file'] ) || basename( $normalized['artifact_file'] ) !== $normalized['artifact_file'] || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._+-]{0,199}\.zip$/', $normalized['artifact_file'] ) || $normalized['artifact_size'] < 1 || ! self::is_rfc3339_utc( $normalized['artifact_signed_at'] ) ) {
			return new \WP_Error( 'wpbridge_signature_metadata_invalid', __( '更新包签名元数据不完整或格式无效。', 'wpbridge' ) );
		}
		return $normalized;
	}

	/**
	 * Return only the well-formed active / verify-only keys of a keyring.
	 *
	 * @param mixed $keyring Deployment keyring.
	 */
	public static function trusted_keys( $keyring ): array {
		return self::normalize_keyring( $keyring );
	}

	/** Accept active and verify-only public keys, indexed by kid. */
	private static function normalize_keyring( $keyring ): array {
		if ( ! is_array( $keyring ) ) {
			return [];
		}
		$keys = [];
		foreach ( $keyring as $kid => $entry ) {
			$status     = 'active';
			$key        = $entry;
			$not_before = '';
			$not_after  = '';
			if ( is_array( $entry ) ) {
				$status     = strtolower( trim( (string) ( $entry['status'] ?? '' ) ) );
				$key        = $entry['public_key'] ?? '';
				$not_before = trim( (string) ( $entry['not_before'] ?? '' ) );
				$not_after  = trim( (string) ( $entry['not_after'] ?? '' ) );
			}
			if ( ! is_string( $kid ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $kid ) || ! in_array( $status, [ 'active', 'verify-only' ], true ) || ! is_string( $key ) || ( '' !== $not_before && ! self::is_rfc3339_utc( $not_before ) ) || ( '' !== $not_after && ! self::is_rfc3339_utc( $not_after ) ) || ( 'verify-only' === $status && '' === $not_after ) || ( '' !== $not_before && '' !== $not_after && strtotime( $not_before ) > strtotime( $not_after ) ) ) {
				continue;
			}
			$decoded = self::base64url_decode( $key );
			if ( is_string( $decoded ) && 32 === strlen( $decoded ) ) {
				$keys[ $kid ] = [
					'public_key' => $key,
					'status'     => $status,
					'not_before' => $not_before,
					'not_after'  => $not_after,
				];
			}
		}
		return $keys;
	}

	private static function canonical( array $record ): string {
		return self::CANONICAL_HEADER . "\n"
			. 'slug:' . $record['slug'] . "\n"
			. 'version:' . $record['version'] . "\n"
			. 'file:' . $record['artifact_file'] . "\n"
			. 'size:' . $record['artifact_size'] . "\n"
			. 'sha256:' . $record['sha256'] . "\n"
			. 'signed_at:' . $record['artifact_signed_at'] . "\n";
	}

	private static function is_rfc3339_utc( string $value ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value ) ) {
			return false;
		}
		try {
			$parsed = new \DateTimeImmutable( $value );
			return $parsed->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ) === $value;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/** @return string|false */
	private static function base64url_decode( string $value ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) {
			return false;
		}
		$padding = strlen( $value ) % 4;
		if ( 0 !== $padding ) {
			$value .= str_repeat( '=', 4 - $padding );
		}
		return base64_decode( strtr( $value, '-_', '+/' ), true );
	}

	/** @return array|\WP_Error|null */
	private static function stored_record( string $package ) {
		$stored = get_site_transient( self::key( $package ) );
		if ( is_string( $stored ) && preg_match( '/^[a-f0-9]{64}$/', $stored ) ) {
			return [
				'sha256' => $stored,
				'slug' => '', 'version' => '', 'artifact_file' => '', 'artifact_size' => 0, 'artifact_signed_at' => '',
				'signature_scheme' => '', 'signature_kid' => '', 'signature' => '',
				'signature_required' => false, 'artifact_public_keys' => [],
			];
		}
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$record = self::normalize_record( $stored );
		if ( is_wp_error( $record ) ) {
			return new \WP_Error( 'wpbridge_integrity_record_invalid', __( '更新包完整性记录无效，已中止安装。', 'wpbridge' ) );
		}
		return $record;
	}

	private static function key( string $package ): string {
		return self::TRANSIENT_PREFIX . hash( 'sha256', $package );
	}
}
