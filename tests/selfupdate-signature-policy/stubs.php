<?php
/**
 * Namespace and WordPress function stubs for self-update signature policy tests.
 *
 * @package WPBridge
 */

namespace WPBridge\Security {
	class SafeHttpClient {
		public static int $calls = 0;
		public static $response = null;

		public static function request( string $url, array $args ) {
			++self::$calls;
			return self::$response;
		}
	}
}

namespace WPBridge\Core {
	class Logger {
		public static array $entries = [];
		public static array $history = [];

		public static function is_enabled( string $level ): bool {
			return true;
		}
		public static function debug( string $message, array $context = [] ): void {
			self::$entries[] = [ 'debug', $message, $context ];
			self::$history[] = [ 'debug', $message, $context ];
		}
		public static function warning( string $message, array $context = [] ): void {
			self::$entries[] = [ 'warning', $message, $context ];
			self::$history[] = [ 'warning', $message, $context ];
		}
		public static function error( string $message, array $context = [] ): void {
			self::$entries[] = [ 'error', $message, $context ];
			self::$history[] = [ 'error', $message, $context ];
		}
		public static function levels(): array {
			return array_column( self::$entries, 0 );
		}
	}

	class Settings {
	}
}

namespace {
	class WP_Error {
		private $code;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code = $code;
		}
		public function get_error_code() {
			return $this->code;
		}
	}

	$GLOBALS['wpb_site_transients'] = [];
	$GLOBALS['wpb_transients']      = [];
	$GLOBALS['wpb_download_body']   = '';

	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
	function __( $text, $domain = 'default' ) {
		return $text;
	}
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function esc_html__( $text, $domain = 'default' ) {
		return esc_html( $text );
	}
	function esc_url( $url ) {
		return (string) $url;
	}
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . $path;
	}
	function sanitize_text_field( $text ): string {
		return trim( (string) $text );
	}
	function sanitize_file_name( $name ): string {
		return trim( (string) $name );
	}
	function sanitize_title( $value ): string {
		return strtolower( preg_replace( '/[^a-z0-9-]+/i', '-', trim( (string) $value ) ) );
	}
	function esc_url_raw( $url ): string {
		return trim( (string) $url );
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
	function apply_filters( $hook, $value ) {
		if ( 'wenpai_updater_override' === $hook && isset( $GLOBALS['wpb_override'] ) ) {
			return $GLOBALS['wpb_override'];
		}
		return $value;
	}
	function get_plugins(): array {
		return [ 'wpbridge/wpbridge.php' => [ 'Name' => 'WPBridge', 'Version' => WPBRIDGE_VERSION ] ];
	}
	function get_site_url(): string {
		return 'https://example.test';
	}
	function add_filter( ...$args ): bool {
		$GLOBALS['wpb_filters'][] = $args;
		return true;
	}
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
	function wp_remote_retrieve_response_code( $response ) {
		return $response['code'] ?? 0;
	}
	function wp_remote_retrieve_body( $response ) {
		return $response['body'] ?? '';
	}
	function set_site_transient( $key, $value, $ttl = 0 ): bool {
		// Mirrors WordPress: updating an existing transient to the same value returns false.
		$unchanged                              = array_key_exists( $key, $GLOBALS['wpb_site_transients'] ) && $GLOBALS['wpb_site_transients'][ $key ] === $value;
		$GLOBALS['wpb_site_transients'][ $key ] = $value;
		return ! $unchanged;
	}
	function get_site_transient( $key ) {
		return $GLOBALS['wpb_site_transients'][ $key ] ?? false;
	}
	function delete_site_transient( $key ): bool {
		unset( $GLOBALS['wpb_site_transients'][ $key ] );
		return true;
	}
	function get_transient( $key ) {
		return $GLOBALS['wpb_transients'][ $key ] ?? false;
	}
	function set_transient( $key, $value, $ttl = 0 ): bool {
		$GLOBALS['wpb_transients'][ $key ] = $value;
		return true;
	}
	function download_url( $url, $timeout = 300 ) {
		$file = tempnam( sys_get_temp_dir(), 'wpb-sigpol-' );
		$body = $GLOBALS['wpb_download_body'];
		if ( is_callable( $body ) ) {
			$body = $body( $url );
		}
		file_put_contents( $file, $body );
		$GLOBALS['wpb_dl_files'][] = $file;
		$GLOBALS['wpb_dl_urls'][]  = $url;
		return $file;
	}
	function wp_delete_file( $file ): void {
		@unlink( $file );
	}
}
