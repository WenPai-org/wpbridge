<?php
/**
 * DNS-pinned WordPress HTTP client.
 *
 * @package WPBridge
 */

namespace WPBridge\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates and pins every outbound request hop to a public IP address.
 */
final class SafeHttpClient {

	/** Maximum redirect count. */
	private const MAX_REDIRECTS = 5;

	/** Default maximum downloaded package size (256 MB). */
	public const MAX_PACKAGE_BYTES = 268435456;

	/**
	 * Return effective maximum package download size in bytes.
	 *
	 * @return int
	 */
	public static function max_package_bytes(): int {
		$limit = defined( 'WPBRIDGE_MAX_PACKAGE_BYTES' ) ? (int) WPBRIDGE_MAX_PACKAGE_BYTES : self::MAX_PACKAGE_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			$limit = (int) apply_filters( 'wpbridge_max_package_bytes', $limit );
		}
		return $limit > 0 ? $limit : self::MAX_PACKAGE_BYTES;
	}

	/**
	 * Download a remote package safely to a local temporary file with DNS pinning,
	 * SSRF validation on every redirect hop, HTTPS downgrade protection, and size cap.
	 *
	 * @param string $url     Package URL.
	 * @param int    $timeout Request timeout in seconds.
	 * @param array  $args    Optional request overrides (headers, redirection, max_bytes, allow_http).
	 * @return string|\WP_Error Temporary file path on success.
	 */
	public static function download( string $url, int $timeout = 300, array $args = [] ) {
		$scheme     = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$allow_http = ! empty( $args['allow_http'] );
		if ( '' === $url || ( 'https' !== $scheme && ( ! $allow_http || 'http' !== $scheme ) ) ) {
			return new \WP_Error( 'wpbridge_invalid_url', __( '更新包下载地址必须使用安全的 HTTPS 协议。', 'wpbridge' ) );
		}

		$max_bytes = isset( $args['max_bytes'] ) && (int) $args['max_bytes'] > 0
			? (int) $args['max_bytes']
			: self::max_package_bytes();

		if ( ! function_exists( 'wp_tempnam' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmpfile = function_exists( 'wp_tempnam' )
			? wp_tempnam( $url )
			: tempnam( sys_get_temp_dir(), 'wpbridge-pkg-' );

		if ( ! is_string( $tmpfile ) || '' === $tmpfile ) {
			return new \WP_Error( 'wpbridge_package_temp_failed', __( '无法创建更新包临时文件。', 'wpbridge' ) );
		}

		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : [];
		if ( ! isset( $headers['Accept'] ) ) {
			$headers['Accept'] = 'application/zip, application/octet-stream, */*;q=0.8';
		}

		$request_args = [
			'method'                      => 'GET',
			'timeout'                     => max( 5, $timeout ),
			'redirection'                 => isset( $args['redirection'] ) ? max( 0, (int) $args['redirection'] ) : 3,
			'stream'                      => true,
			'filename'                    => $tmpfile,
			'limit_response_size'         => $max_bytes + 1,
			'headers'                     => $headers,
			'_wpbridge_sensitive_headers' => isset( $args['_wpbridge_sensitive_headers'] ) && is_array( $args['_wpbridge_sensitive_headers'] )
				? $args['_wpbridge_sensitive_headers']
				: array_keys( $headers ),
		];

		$response = self::request( $url, $request_args );
		if ( is_wp_error( $response ) ) {
			self::cleanup_temp_file( $tmpfile );
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			self::cleanup_temp_file( $tmpfile );
			return new \WP_Error(
				'wpbridge_package_download_failed',
				sprintf(
					/* translators: %d: HTTP status code */
					__( '更新包下载失败（HTTP %d）。', 'wpbridge' ),
					$status
				),
				[ 'status' => $status ]
			);
		}

		$content_length = wp_remote_retrieve_header( $response, 'content-length' );
		if ( is_scalar( $content_length ) && '' !== (string) $content_length && (int) $content_length > $max_bytes ) {
			self::cleanup_temp_file( $tmpfile );
			return new \WP_Error( 'wpbridge_package_too_large', __( '更新包体积超出安全上限。', 'wpbridge' ) );
		}

		clearstatcache( true, $tmpfile );
		$actual_size = is_file( $tmpfile ) ? filesize( $tmpfile ) : false;
		if ( ! is_int( $actual_size ) || $actual_size < 1 ) {
			self::cleanup_temp_file( $tmpfile );
			return new \WP_Error( 'wpbridge_package_empty', __( '下载的更新包为空文件。', 'wpbridge' ) );
		}
		if ( $actual_size > $max_bytes ) {
			self::cleanup_temp_file( $tmpfile );
			return new \WP_Error( 'wpbridge_package_too_large', __( '更新包体积超出安全上限。', 'wpbridge' ) );
		}

		return $tmpfile;
	}

	/**
	 * Safely delete a temporary file without throwing if wp_delete_file is absent.
	 *
	 * @param string $file Temporary file path.
	 */
	private static function cleanup_temp_file( string $file ): void {
		if ( '' === $file || is_link( $file ) || ! is_file( $file ) ) {
			return;
		}
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $file );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Fallback only when WordPress file helpers are not loaded.
		@unlink( $file );
	}

	/**
	 * Perform an HTTP request with request-time DNS validation and pinning.
	 *
	 * @param string $url  Request URL.
	 * @param array  $args WordPress HTTP API arguments.
	 * @return array|\WP_Error
	 */
	public static function request( string $url, array $args = [] ) {
		$return_redirects           = ! empty( $args['_wpbridge_return_redirects'] );
		$remaining                  = min( self::MAX_REDIRECTS, max( 0, (int) ( $args['redirection'] ?? self::MAX_REDIRECTS ) ) );
		$args['redirection']        = 0;
		$args['reject_unsafe_urls'] = true;
		$args['sslverify']          = true;
		unset( $args['_wpbridge_return_redirects'] );

		while ( true ) {
			$target = Validator::resolve_public_url( $url );
			if ( is_wp_error( $target ) ) {
				return $target;
			}

			$ip                            = $target['ips'][0];
			$port                          = $target['port'];
			$args['_wpbridge_resolved_ip'] = $ip;

			if ( ! function_exists( 'curl_init' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
				return new \WP_Error( 'wpbridge_safe_http_no_curl', __( '安全 HTTP 请求需要 cURL DNS 固定支持。', 'wpbridge' ) );
			}

			$pin_applied      = false;
			$peer_ip          = '';
			$was_preempted    = false;
			$pin_callback     = static function ( $handle, $parsed_args, $request_url ) use ( $url, $target, $ip, $port, &$pin_applied, &$peer_ip ): void {
				if ( $request_url !== $url || ( $parsed_args['_wpbridge_resolved_ip'] ?? '' ) !== $ip ) {
					return;
				}

				$pinned_ip = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress exposes this handle specifically for transport options; DNS pinning has no HTTP API argument.
				curl_setopt( $handle, CURLOPT_RESOLVE, [ $target['host'] . ':' . $port . ':' . $pinned_ip ] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- disables ambient proxy bypass of DNS pinning.
				curl_setopt( $handle, CURLOPT_PROXY, '' );
				if ( defined( 'CURLOPT_NOPROXY' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- disables ambient proxy bypass of DNS pinning.
					curl_setopt( $handle, CURLOPT_NOPROXY, '*' );
				}
				if ( defined( 'CURLOPT_XFERINFOFUNCTION' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- peer observation requires transport handle callback.
					curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- peer observation requires transport handle callback.
					curl_setopt(
						$handle,
						CURLOPT_XFERINFOFUNCTION,
						static function ( $curl ) use ( &$peer_ip ): int {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- validates the connected peer after pinning.
							$current = curl_getinfo( $curl, CURLINFO_PRIMARY_IP );
							if ( is_string( $current ) && '' !== $current ) {
								$peer_ip = $current;
							}
							return 0;
						}
					);
				}
				$pin_applied = true;
			};
			$preempt_callback = static function ( $preempt ) use ( &$was_preempted ) {
				if ( false !== $preempt ) {
					$was_preempted = true;
				}
				return $preempt;
			};

			add_action( 'http_api_curl', $pin_callback, PHP_INT_MAX, 3 );
			add_filter( 'pre_http_request', $preempt_callback, PHP_INT_MAX, 1 );
			try {
				$response = wp_remote_request( $url, $args );
			} finally {
				remove_action( 'http_api_curl', $pin_callback, PHP_INT_MAX );
				remove_filter( 'pre_http_request', $preempt_callback, PHP_INT_MAX );
			}

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			// A short-circuited request never opens a socket, so no cURL pin is required.
			if ( ! $pin_applied && ! $was_preempted ) {
				return new \WP_Error( 'wpbridge_safe_http_unpinned', __( '安全 HTTP 请求无法固定解析地址。', 'wpbridge' ) );
			}
			if ( ! $was_preempted && ( '' === $peer_ip || ! in_array( $peer_ip, $target['ips'], true ) ) ) {
				return new \WP_Error( 'wpbridge_safe_http_peer_mismatch', __( '安全 HTTP 响应对端地址与已验证解析不一致。', 'wpbridge' ) );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( ! in_array( $status, [ 301, 302, 303, 307, 308 ], true ) || $return_redirects ) {
				return $response;
			}

			if ( $remaining <= 0 ) {
				return new \WP_Error( 'http_request_failed', __( '重定向次数过多。', 'wpbridge' ) );
			}

			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( ! is_string( $location ) || '' === trim( $location ) ) {
				return new \WP_Error( 'wpbridge_safe_http_redirect', __( '远程服务器返回了无效重定向。', 'wpbridge' ) );
			}

			$next_url = self::absolute_url( trim( $location ), $url );
			if ( is_wp_error( $next_url ) ) {
				return $next_url;
			}

			if ( 0 === stripos( $url, 'https://' ) && 0 !== stripos( $next_url, 'https://' ) ) {
				return new \WP_Error( 'wpbridge_safe_http_downgrade', __( '禁止从 HTTPS 重定向降级到非 HTTPS 地址。', 'wpbridge' ) );
			}

			if ( self::origin( $next_url ) !== self::origin( $url ) ) {
				$extra_sensitive = isset( $args['_wpbridge_sensitive_headers'] ) && is_array( $args['_wpbridge_sensitive_headers'] )
					? $args['_wpbridge_sensitive_headers']
					: [];
				$args['headers'] = self::strip_sensitive_headers( (array) ( $args['headers'] ?? [] ), $extra_sensitive );
			}

			if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) && is_string( $args['filename'] ) && is_file( $args['filename'] ) && ! is_link( $args['filename'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Resets temporary stream target between redirect hops.
				@file_put_contents( $args['filename'], '' );
			}

			if ( 303 === $status || ( in_array( $status, [ 301, 302 ], true ) && 'POST' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) ) {
				$args['method'] = 'GET';
				unset( $args['body'] );
			}

			$url = $next_url;
			--$remaining;
		}
	}

	/**
	 * Resolve a relative Location header.
	 *
	 * @param string $location Redirect location.
	 * @param string $base     Current request URL.
	 * @return string|\WP_Error
	 */
	private static function absolute_url( string $location, string $base ) {
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}

		$base_parts = wp_parse_url( $base );
		if ( ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
			return new \WP_Error( 'wpbridge_safe_http_redirect', __( '无法解析重定向来源。', 'wpbridge' ) );
		}

		if ( 0 === strpos( $location, '//' ) ) {
			return $base_parts['scheme'] . ':' . $location;
		}

		$authority = $base_parts['scheme'] . '://' . $base_parts['host'];
		if ( isset( $base_parts['port'] ) ) {
			$authority .= ':' . (int) $base_parts['port'];
		}

		if ( 0 === strpos( $location, '/' ) ) {
			return $authority . $location;
		}

		$path = $base_parts['path'] ?? '/';
		return $authority . trailingslashit( dirname( $path ) ) . $location;
	}

	/**
	 * Build a normalized origin string.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port   = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		return $scheme . '://' . $host . ':' . $port;
	}

	/**
	 * Do not forward credentials to a different redirect origin.
	 *
	 * @param array $headers         Headers.
	 * @param array $extra_sensitive Additional caller-designated sensitive header names.
	 * @return array
	 */
	public static function strip_sensitive_headers( array $headers, array $extra_sensitive = [] ): array {
		$blocked = [
			'authorization',
			'proxy-authorization',
			'x-api-key',
			'api-key',
			'private-token',
			'x-wpbridge-api-key',
			'x-wpbridge-signature',
			'x-wpbridge-timestamp',
			'x-wpbridge-nonce',
			'x-wpbridge-key-id',
			'x-signature',
			'cookie',
		];
		foreach ( $extra_sensitive as $extra ) {
			$lower = strtolower( (string) $extra );
			if ( ! in_array( $lower, [ 'accept', 'user-agent', 'content-type' ], true ) ) {
				$blocked[] = $lower;
			}
		}
		foreach ( $headers as $name => $value ) {
			unset( $value );
			$lower_name = strtolower( (string) $name );
			if ( in_array( $lower_name, $blocked, true ) ) {
				unset( $headers[ $name ] );
			}
		}
		return $headers;
	}
}
