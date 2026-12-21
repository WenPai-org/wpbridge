<?php
/**
 * 抽象处理器基类
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource\Handlers;

use WPBridge\UpdateSource\SourceModel;
use WPBridge\Core\Logger;
use WPBridge\Security\Encryption;
use WPBridge\Security\SafeHttpClient;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 抽象处理器基类
 */
abstract class AbstractHandler implements HandlerInterface {

	/**
	 * 源模型
	 *
	 * @var SourceModel
	 */
	protected SourceModel $source;

	/**
	 * 请求超时时间（秒）
	 *
	 * @var int
	 */
	protected int $timeout = 10;

	/**
	 * 构造函数
	 *
	 * @param SourceModel $source 源模型
	 */
	public function __construct( SourceModel $source ) {
		$this->source = $source;
	}

	/**
	 * 获取能力列表
	 *
	 * @return array
	 */
	public function get_capabilities(): array {
		return [
			'auth'     => 'none',
			'version'  => 'json',
			'download' => 'direct',
		];
	}

	/**
	 * 获取检查 URL
	 *
	 * @return string
	 */
	public function get_check_url(): string {
		return $this->source->api_url;
	}

	/**
	 * 获取请求头
	 *
	 * @return array
	 */
	public function get_headers(): array {
		return $this->source->get_headers();
	}

	/**
	 * 验证认证信息
	 *
	 * @return bool
	 */
	public function validate_auth(): bool {
		// 默认不需要认证
		return true;
	}

	/**
	 * 获取绑定具体请求上下文的请求头（支持 HMAC URL/Method/Body 签名绑定）
	 *
	 * @param string $url    请求 URL
	 * @param string $method HTTP 方法
	 * @param string $body   请求体
	 * @return array
	 */
	protected function get_headers_for_request( string $url, string $method = 'GET', string $body = '' ): array {
		$headers = $this->get_headers();
		if ( SourceModel::AUTH_HMAC === $this->source->get_auth_scheme() ) {
			$headers = array_merge( $headers, $this->source->get_headers( $url, $method, $body ) );
		}
		return $headers;
	}

	/**
	 * 测试连通性
	 *
	 * @return HealthStatus
	 */
	public function test_connection(): HealthStatus {
		$start     = microtime( true );
		$check_url = $this->get_check_url();

		$response = $this->http_request(
			$check_url,
			[
				'method'  => 'GET',
				'timeout' => $this->timeout,
				'headers' => $this->get_headers_for_request( $check_url, 'GET' ),
			]
		);

		$elapsed = (int) ( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return HealthStatus::failed( $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( $code >= 200 && $code < 300 ) {
			return HealthStatus::healthy( $elapsed );
		}

		if ( $code >= 500 ) {
			return HealthStatus::failed( sprintf( 'HTTP %d', $code ) );
		}

		return HealthStatus::degraded( $elapsed, sprintf( 'HTTP %d', $code ) );
	}

	/**
	 * 发起 HTTP 请求
	 *
	 * @param string $url     URL
	 * @param array  $args    请求参数
	 * @return array|null
	 */
	protected function request( string $url, array $args = [] ): ?array {
		$this->source->clear_last_error();

		$method   = isset( $args['method'] ) ? strtoupper( (string) $args['method'] ) : 'GET';
		$req_body = isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '';
		$defaults = [
			'timeout' => $this->timeout,
			'headers' => $this->get_headers_for_request( $url, $method, $req_body ),
		];

		$args           = wp_parse_args( $args, $defaults );
		$args['method'] = 'GET';
		$response       = $this->http_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$err_code      = (string) $response->get_error_code();
			$err_msg       = $response->get_error_message() ?: $err_code;
			$non_retryable = in_array(
				$err_code,
				[
					'wpbridge_invalid_url',
					'wpbridge_private_address',
					'wpbridge_safe_http_downgrade',
					'http_request_not_executed',
					'fleet_bed_blocked',
				],
				true
			);
			$this->source->set_last_error( $err_msg, ! $non_retryable );
			Logger::error(
				'请求失败',
				[
					'url'   => $this->redact_url( $url ),
					'error' => $err_msg,
				]
			);
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			if ( $code >= 500 || 429 === $code || 408 === $code ) {
				$this->source->set_last_error( sprintf( 'HTTP %d', $code ), true );
			} elseif ( in_array( $code, [ 401, 403 ], true ) || ( 404 === $code && '' !== $this->source->slug ) ) {
				$this->source->set_last_error( sprintf( 'HTTP %d', $code ), false );
			}
			Logger::warning(
				'请求返回非 2xx 状态码',
				[
					'url'  => $this->redact_url( $url ),
					'code' => $code,
				]
			);
			return null;
		}

		$data = json_decode( $body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$this->source->set_last_error( 'JSON 解析失败: ' . json_last_error_msg(), false );
			Logger::error(
				'JSON 解析失败',
				[
					'url'   => $this->redact_url( $url ),
					'error' => json_last_error_msg(),
				]
			);
			return null;
		}

		return $data;
	}

	/**
	 * Send a request through the DNS-pinned client.
	 *
	 * @param string $url  URL.
	 * @param array  $args Request arguments.
	 * @return array|\WP_Error
	 */
	protected function http_request( string $url, array $args = [] ) {
		return SafeHttpClient::request( $url, $args );
	}

	/**
	 * 比较版本号
	 *
	 * @param string $current 当前版本
	 * @param string $remote  远程版本
	 * @return bool 远程版本是否更新
	 */
	protected function is_newer_version( string $current, string $remote ): bool {
		return version_compare( $remote, $current, '>' );
	}

	/**
	 * 获取解密后的认证令牌
	 *
	 * @return string
	 */
	protected function get_auth_token(): string {
		if ( empty( $this->source->auth_token ) ) {
			return '';
		}

		$token = Encryption::decrypt( $this->source->auth_token );

		if ( empty( $token ) ) {
			if ( Encryption::is_encrypted( $this->source->auth_token ) ) {
				Logger::error( 'Token 解密失败', [ 'source' => $this->source->id ] );
				return '';
			}

			return $this->source->auth_token;
		}

		return $token;
	}

	/**
	 * 脱敏 URL 中的敏感参数
	 *
	 * @param string $url 原始 URL
	 * @return string
	 */
	protected function redact_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts ) || empty( $parts['query'] ) ) {
			return $url;
		}

		parse_str( $parts['query'], $query );
		if ( empty( $query ) ) {
			return $url;
		}

		$sensitive_keys = [ 'access_token', 'api_key', 'token', 'key', 'auth', 'authorization' ];
		foreach ( $query as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), $sensitive_keys, true ) ) {
				$query[ $key ] = '***';
			}
		}

		$scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$user     = $parts['user'] ?? '';
		$pass     = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
		$auth     = $user ? $user . $pass . '@' : '';
		$host     = $parts['host'] ?? '';
		$port     = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path     = $parts['path'] ?? '';
		$querystr = http_build_query( $query );
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		return $scheme . $auth . $host . $port . $path . ( $querystr ? '?' . $querystr : '' ) . $fragment;
	}
}
