<?php
/**
 * 更新源数据模型
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Security\Encryption;
use WPBridge\Security\Validator;
use WPBridge\Core\Logger;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新源模型类
 */
class SourceModel {

	const AUTH_NONE    = 'none';
	const AUTH_TOKEN   = 'token';
	const AUTH_API_KEY = 'api_key';
	const AUTH_BEARER  = 'bearer';
	const AUTH_BASIC   = 'basic';
	const AUTH_HMAC    = 'hmac';

	const ALLOWED_AUTH_SCHEMES = [
		'',
		self::AUTH_NONE,
		self::AUTH_TOKEN,
		self::AUTH_API_KEY,
		self::AUTH_BEARER,
		self::AUTH_BASIC,
		self::AUTH_HMAC,
	];

	/**
	 * 唯一标识
	 *
	 * @var string
	 */
	public string $id = '';

	/**
	 * 源名称
	 *
	 * @var string
	 */
	public string $name = '';

	/**
	 * 源类型（见 SourceType 枚举）
	 *
	 * @var string
	 */
	public string $type = '';

	/**
	 * API URL
	 *
	 * @var string
	 */
	public string $api_url = '';

	/**
	 * 插件/主题 slug
	 *
	 * @var string
	 */
	public string $slug = '';

	/**
	 * 项目类型：plugin 或 theme
	 *
	 * @var string
	 */
	public string $item_type = 'plugin';

	/**
	 * 认证令牌
	 *
	 * @var string
	 */
	public string $auth_token = '';

	/**
	 * Git 分支（可选）
	 *
	 * @var string
	 */
	public string $branch = '';

	/**
	 * 是否启用
	 *
	 * @var bool
	 */
	public bool $enabled = true;

	/**
	 * 优先级（数字越小优先级越高）
	 *
	 * @var int
	 */
	public int $priority = 50;

	/**
	 * 是否是预置源
	 *
	 * @var bool
	 */
	public bool $is_preset = false;

	/**
	 * 是否是内联源（项目专属，通过快速设置创建）
	 *
	 * @var bool
	 */
	public bool $is_inline = false;

	/**
	 * 额外元数据
	 *
	 * @var array
	 */
	public array $metadata = [];

	/**
	 * 最近一次请求错误（运行期临时状态，不保存）
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * 最近一次请求错误是否可重试
	 *
	 * @var bool
	 */
	private bool $last_error_retryable = false;

	/**
	 * 从数组创建实例
	 *
	 * @param array $data 数据数组
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$model = new self();

		$model->id         = $data['id'] ?? '';
		$model->name       = $data['name'] ?? '';
		$model->type       = $data['type'] ?? SourceType::JSON;
		$model->api_url    = $data['api_url'] ?? '';
		$model->slug       = $data['slug'] ?? '';
		$model->item_type  = $data['item_type'] ?? 'plugin';
		$model->auth_token = $data['auth_token'] ?? '';
		$model->branch     = $data['branch'] ?? '';
		$model->enabled    = (bool) ( $data['enabled'] ?? true );
		$model->priority   = (int) ( $data['priority'] ?? 50 );
		$model->is_preset  = (bool) ( $data['is_preset'] ?? false );
		$model->is_inline  = (bool) ( $data['is_inline'] ?? false );
		$model->metadata   = is_array( $data['metadata'] ?? null ) ? $data['metadata'] : [];

		$top_scheme = $data['auth_scheme'] ?? $data['auth_type'] ?? '';
		if ( is_string( $top_scheme ) && '' !== trim( $top_scheme ) && empty( $model->metadata['auth_scheme'] ) ) {
			$model->metadata['auth_scheme'] = strtolower( trim( $top_scheme ) );
		}

		return $model;
	}

	/**
	 * 从 SourceRegistry 记录构建统一 SourceModel 实例.
	 *
	 * @param array  $source        注册表记录.
	 * @param string $item_type     覆盖项目类型（为空则读取记录自身 item_type）.
	 * @param string $slug_override 覆盖 slug.
	 * @param bool   $force_slug    是否强制使用 slug_override.
	 * @return self|null
	 */
	public static function from_registry_entry( array $source, string $item_type = '', string $slug_override = '', bool $force_slug = false ): ?self {
		$id = (string) ( $source['source_key'] ?? $source['id'] ?? '' );
		if ( '' === $id ) {
			return null;
		}

		$mapped_type = self::map_registry_type( $source );
		if ( null === $mapped_type ) {
			return null;
		}

		$api_url = (string) ( $source['api_url'] ?? '' );
		if ( '' === $api_url && SourceType::VENDOR !== $mapped_type ) {
			Logger::warning( '源缺少 API URL', [ 'source' => $id ] );
			return null;
		}

		$raw_meta    = is_array( $source['metadata'] ?? null ) ? $source['metadata'] : [];
		$auth_scheme = strtolower( trim( (string) ( $raw_meta['auth_scheme'] ?? $source['auth_type'] ?? '' ) ) );

		$model            = new self();
		$model->id        = $id;
		$model->name      = (string) ( $source['name'] ?? $id );
		$model->type      = $mapped_type;
		$model->api_url   = $api_url;
		$model->item_type = '' !== $item_type ? $item_type : (string) ( $source['item_type'] ?? $raw_meta['item_type'] ?? 'plugin' );
		if ( ! in_array( $model->item_type, [ 'plugin', 'theme' ], true ) ) {
			$model->item_type = 'plugin';
		}
		$model->slug      = $force_slug ? $slug_override : (string) ( $source['slug'] ?? $raw_meta['slug'] ?? '' );
		$model->branch    = (string) ( $source['branch'] ?? $raw_meta['branch'] ?? '' );
		$model->enabled   = ! empty( $source['enabled'] );
		$model->priority  = (int) ( $source['priority'] ?? $source['default_priority'] ?? 50 );
		$model->is_preset = ! empty( $source['is_preset'] );
		$model->is_inline = ! empty( $source['is_inline'] ) || ! empty( $raw_meta['is_inline'] );
		$model->metadata  = array_merge(
			$raw_meta,
			[
				'auth_scheme'          => $auth_scheme,
				'signature_required'   => ! empty( $source['signature_required'] ) || ! empty( $raw_meta['signature_required'] ),
				'artifact_public_keys' => is_array( $source['artifact_public_keys'] ?? null ) && ! empty( $source['artifact_public_keys'] )
					? $source['artifact_public_keys']
					: ( is_array( $raw_meta['artifact_public_keys'] ?? null ) ? $raw_meta['artifact_public_keys'] : [] ),
				'vendor_id'            => (string) ( $raw_meta['vendor_id'] ?? $source['vendor_id'] ?? '' ),
				'spoke_link_id'        => (string) ( $raw_meta['spoke_link_id'] ?? '' ),
			]
		);

		if ( ! empty( $source['headers'] ) && is_array( $source['headers'] ) && empty( $model->metadata['headers'] ) ) {
			$model->metadata['headers'] = $source['headers'];
		}

		$secret_ref = (string) ( $source['auth_secret_ref'] ?? '' );
		if ( '' !== $secret_ref ) {
			$secret = self::read_secret_option( $secret_ref );
			if ( '' !== $secret ) {
				$model->auth_token = Encryption::is_encrypted( $secret ) ? $secret : Encryption::encrypt( $secret );
			}
		} elseif ( ! empty( $source['auth_token'] ) && is_string( $source['auth_token'] ) ) {
			$model->auth_token = $source['auth_token'];
		}

		return $model;
	}

	/**
	 * 读取注册表关联密钥（兼容单站点与多站点回退）.
	 *
	 * @param string $secret_ref 密钥引用名.
	 * @return string
	 */
	public static function read_secret_option( string $secret_ref ): string {
		if ( '' === $secret_ref ) {
			return '';
		}
		$secret_key = 'wpbridge_secret_' . $secret_ref;
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$secret = (string) get_site_option( $secret_key, '' );
			if ( '' === $secret && function_exists( 'get_option' ) ) {
				$secret = (string) get_option( $secret_key, '' );
			}
			return $secret;
		}
		return function_exists( 'get_option' ) ? (string) get_option( $secret_key, '' ) : '';
	}

	/**
	 * 将注册表源类型映射为运行时 SourceType.
	 *
	 * @param array $source 注册表记录.
	 * @return string|null
	 */
	public static function map_registry_type( array $source ): ?string {
		$raw_meta      = is_array( $source['metadata'] ?? null ) ? $source['metadata'] : [];
		$explicit_type = (string) ( $raw_meta['source_type'] ?? '' );
		if ( '' !== $explicit_type && SourceType::is_valid( $explicit_type ) ) {
			return $explicit_type;
		}

		$type = (string) ( $source['type'] ?? '' );
		if ( 'wporg' === $type ) {
			return null;
		}
		if ( SourceType::is_valid( $type ) ) {
			return $type;
		}
		if ( 'mirror' === $type ) {
			return SourceType::ARKPRESS;
		}
		if ( 'git' === $type ) {
			$url  = (string) ( $source['api_url'] ?? '' );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( false !== strpos( $host, 'github.com' ) ) {
				return SourceType::GITHUB;
			}
			if ( false !== strpos( $host, 'gitlab' ) ) {
				return SourceType::GITLAB;
			}
			if ( false !== strpos( $host, 'gitee.com' ) ) {
				return SourceType::GITEE;
			}
			return SourceType::WENPAI_GIT;
		}
		if ( 'custom' === $type ) {
			$url = (string) ( $source['api_url'] ?? '' );
			return preg_match( '/\.zip(?:\?.*)?$/i', $url ) ? SourceType::ZIP : SourceType::JSON;
		}

		return null;
	}

	/**
	 * 转换为数组
	 *
	 * @return array
	 */
	public function to_array(): array {
		return [
			'id'         => $this->id,
			'name'       => $this->name,
			'type'       => $this->type,
			'api_url'    => $this->api_url,
			'slug'       => $this->slug,
			'item_type'  => $this->item_type,
			'auth_token' => $this->auth_token,
			'branch'     => $this->branch,
			'enabled'    => $this->enabled,
			'priority'   => $this->priority,
			'is_preset'  => $this->is_preset,
			'is_inline'  => $this->is_inline,
			'metadata'   => $this->metadata,
		];
	}

	/**
	 * 验证模型
	 *
	 * @return array 错误数组，空数组表示验证通过
	 */
	public function validate(): array {
		$errors = [];

		// 验证类型
		if ( ! SourceType::is_valid( $this->type ) ) {
			$errors['type'] = __( '无效的源类型', 'wpbridge' );
		}

		// 验证 API URL（含 SSRF 防护）
		if ( empty( $this->api_url ) ) {
			$errors['api_url'] = __( 'API URL 不能为空', 'wpbridge' );
		} elseif ( ! Validator::is_valid_url( $this->api_url ) ) {
			$errors['api_url'] = __( '无效的 URL 格式或不允许的地址', 'wpbridge' );
		}
		if ( SourceType::HUB_SPOKE === $this->type ) {
			$parts = wp_parse_url( $this->api_url );
			if ( '' !== $this->auth_token || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) ( $this->metadata['spoke_link_id'] ?? '' ) ) || ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ( ! empty( $parts['path'] ) && '/' !== $parts['path'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || 443 !== (int) ( $parts['port'] ?? 443 ) ) {
				$errors['hub_spoke'] = __( 'Hub-Spoke source 只能引用 active link，不能保存源凭据。', 'wpbridge' );
			}
		}

		// 验证项目类型
		if ( ! in_array( $this->item_type, [ 'plugin', 'theme' ], true ) ) {
			$errors['item_type'] = __( '项目类型必须是 plugin 或 theme', 'wpbridge' );
		}

		// 验证优先级
		if ( $this->priority < 0 || $this->priority > 100 ) {
			$errors['priority'] = __( '优先级必须在 0-100 之间', 'wpbridge' );
		}

		// 验证鉴权方案（如果显式提供）
		$scheme = $this->get_auth_scheme();
		if ( ! in_array( $scheme, self::ALLOWED_AUTH_SCHEMES, true ) ) {
			$errors['auth_scheme'] = __( '不支持的认证方案', 'wpbridge' );
		}

		return $errors;
	}

	/**
	 * 获取配置的鉴权方案.
	 *
	 * @return string
	 */
	public function get_auth_scheme(): string {
		$scheme = $this->metadata['auth_scheme'] ?? $this->metadata['auth_type'] ?? '';
		return is_string( $scheme ) ? strtolower( trim( $scheme ) ) : '';
	}

	/**
	 * 清除最近一次请求错误记录.
	 */
	public function clear_last_error(): void {
		$this->last_error           = '';
		$this->last_error_retryable = false;
	}

	/**
	 * 记录最近一次请求错误.
	 *
	 * @param string $error     错误信息.
	 * @param bool   $retryable 是否可重试.
	 */
	public function set_last_error( string $error, bool $retryable = true ): void {
		$this->last_error           = $error;
		$this->last_error_retryable = $retryable;
	}

	/**
	 * 获取最近一次请求错误.
	 *
	 * @return string
	 */
	public function get_last_error(): string {
		return $this->last_error;
	}

	/**
	 * 最近一次请求错误是否可重试.
	 *
	 * @return bool
	 */
	public function is_last_error_retryable(): bool {
		return $this->last_error_retryable;
	}

	/**
	 * 是否有效
	 *
	 * @return bool
	 */
	public function is_valid(): bool {
		return empty( $this->validate() );
	}

	/**
	 * 获取处理器实例
	 *
	 * @return Handlers\HandlerInterface|null
	 */
	public function get_handler(): ?Handlers\HandlerInterface {
		$handler_class = SourceType::get_handler_class( $this->type );

		if ( null === $handler_class || ! class_exists( $handler_class ) ) {
			return null;
		}

		return new $handler_class( $this );
	}

	/**
	 * 获取检查 URL
	 *
	 * @return string
	 */
	public function get_check_url(): string {
		$handler = $this->get_handler();
		if ( null === $handler ) {
			return $this->api_url;
		}
		return $handler->get_check_url();
	}

	/**
	 * 获取请求头（完整支持 bearer、basic、hmac、api_key 鉴权扩展及传统默认兼容）
	 *
	 * @param string $request_url 请求目标 URL（用于 HMAC 规范串签名，为空时取 api_url）.
	 * @param string $method      HTTP 方法（默认 GET）.
	 * @param string $body        HTTP 请求体（默认空串）.
	 * @return array
	 */
	public function get_headers( string $request_url = '', string $method = 'GET', string $body = '' ): array {
		$headers = [];

		if ( ! empty( $this->metadata['headers'] ) && is_array( $this->metadata['headers'] ) ) {
			foreach ( $this->metadata['headers'] as $custom_name => $custom_val ) {
				if ( is_string( $custom_name ) && is_scalar( $custom_val ) ) {
					$safe_name = $this->sanitize_header_name( $custom_name, '' );
					$safe_val  = preg_replace( '/[\r\n]+/', '', (string) $custom_val );
					if ( '' !== $safe_name && '' !== $safe_val ) {
						$headers[ $safe_name ] = $safe_val;
					}
				}
			}
		}

		if ( ! empty( $this->auth_token ) ) {
			// 解密 auth_token
			$decrypted_token = Encryption::decrypt( $this->auth_token );

			// 如果解密失败且数据看起来是加密的，记录错误并返回空（fail closed）
			if ( empty( $decrypted_token ) ) {
				if ( Encryption::is_encrypted( $this->auth_token ) ) {
					Logger::error( 'Token 解密失败', [ 'source' => $this->id ] );
					return [];
				}
				// 可能是未加密的旧数据，直接使用
				$decrypted_token = $this->auth_token;
			}

			$decrypted_token = preg_replace( '/[\r\n]+/', '', (string) $decrypted_token );
			if ( '' === $decrypted_token ) {
				return $headers;
			}

			$scheme = $this->get_auth_scheme();

			switch ( $scheme ) {
				case self::AUTH_BEARER:
					$raw_bearer               = preg_match( '/^Bearer\s+(.+)$/i', $decrypted_token, $matches )
						? trim( $matches[1] )
						: $decrypted_token;
					$headers['Authorization'] = 'Bearer ' . $raw_bearer;
					break;

				case self::AUTH_BASIC:
					$headers['Authorization'] = 'Basic ' . $this->encode_basic_credentials( $decrypted_token );
					break;

				case self::AUTH_HMAC:
					$headers = array_merge(
						$headers,
						$this->build_hmac_headers(
							$decrypted_token,
							'' !== $request_url ? $request_url : $this->api_url,
							'' !== $method ? $method : 'GET',
							$body
						)
					);
					break;

				case self::AUTH_API_KEY:
					$header_name             = $this->sanitize_header_name(
						(string) ( $this->metadata['auth_header'] ?? '' ),
						'X-API-Key'
					);
					$headers[ $header_name ] = $decrypted_token;
					break;

				case self::AUTH_NONE:
				case self::AUTH_TOKEN:
				case '':
				default:
					// 兼容既有默认行为：Git 类型发 Authorization: token，其余发自定义 auth_header 或 X-API-Key
					if ( SourceType::is_git_type( $this->type ) ) {
						$headers['Authorization'] = 'token ' . $decrypted_token;
					} else {
						$header_name             = $this->sanitize_header_name(
							(string) ( $this->metadata['auth_header'] ?? '' ),
							'X-API-Key'
						);
						$headers[ $header_name ] = $decrypted_token;
					}
					break;
			}
		}

		return $headers;
	}

	/**
	 * 编码 Basic 鉴权凭据（支持 user:pass、metadata 用户名 + 密码、预编码 Base64 或单 Token）.
	 *
	 * @param string $secret 解密后的凭据.
	 * @return string Base64 编码后的凭据部分（不含 "Basic " 前缀）.
	 */
	private function encode_basic_credentials( string $secret ): string {
		if ( preg_match( '/^Basic\s+(.+)$/i', $secret, $matches ) ) {
			return trim( $matches[1] );
		}

		$user = (string) ( $this->metadata['auth_user'] ?? $this->metadata['username'] ?? '' );
		if ( '' !== $user ) {
			return base64_encode( $user . ':' . $secret );
		}

		if ( false !== strpos( $secret, ':' ) ) {
			return base64_encode( $secret );
		}

		$decoded = base64_decode( $secret, true );
		if ( is_string( $decoded ) && false !== strpos( $decoded, ':' ) && base64_encode( $decoded ) === $secret ) {
			return $secret;
		}

		return base64_encode( $secret . ':' );
	}

	/**
	 * 构建 HMAC 请求签名头.
	 *
	 * Canonical string: "{timestamp}\n{nonce}\n{UPPER_METHOD}\n{url}\n{sha256(body)}"
	 *
	 * @param string $secret      HMAC 密钥.
	 * @param string $request_url 请求 URL.
	 * @param string $method      HTTP 方法.
	 * @param string $body        HTTP 请求体.
	 * @return array<string, string>
	 */
	private function build_hmac_headers( string $secret, string $request_url, string $method, string $body ): array {
		$algo = strtolower( trim( (string) ( $this->metadata['hmac_algo'] ?? 'sha256' ) ) );
		if ( ! in_array( $algo, [ 'sha256', 'sha384', 'sha512' ], true ) ) {
			$algo = 'sha256';
		}

		$timestamp = isset( $this->metadata['hmac_timestamp'] ) && '' !== (string) $this->metadata['hmac_timestamp']
			? preg_replace( '/[^0-9]/', '', (string) $this->metadata['hmac_timestamp'] )
			: (string) time();
		if ( '' === $timestamp ) {
			$timestamp = (string) time();
		}

		$nonce = isset( $this->metadata['hmac_nonce'] ) && '' !== (string) $this->metadata['hmac_nonce']
			? preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $this->metadata['hmac_nonce'] )
			: bin2hex( random_bytes( 16 ) );
		if ( '' === $nonce ) {
			$nonce = bin2hex( random_bytes( 16 ) );
		}

		$upper_method = strtoupper( trim( $method ) ?: 'GET' );
		$body_hash    = hash( 'sha256', $body );
		$canonical    = implode( "\n", [ $timestamp, $nonce, $upper_method, $request_url, $body_hash ] );
		$signature    = hash_hmac( $algo, $canonical, $secret );

		$sig_header   = $this->sanitize_header_name( (string) ( $this->metadata['hmac_header'] ?? '' ), 'X-WPBridge-Signature' );
		$ts_header    = $this->sanitize_header_name( (string) ( $this->metadata['hmac_timestamp_header'] ?? '' ), 'X-WPBridge-Timestamp' );
		$nonce_header = $this->sanitize_header_name( (string) ( $this->metadata['hmac_nonce_header'] ?? '' ), 'X-WPBridge-Nonce' );

		$hmac_headers = [
			$ts_header    => $timestamp,
			$nonce_header => $nonce,
			$sig_header   => $algo . '=' . $signature,
		];

		if ( ! empty( $this->metadata['hmac_key_id'] ) ) {
			$kid_header                  = $this->sanitize_header_name(
				(string) ( $this->metadata['hmac_key_id_header'] ?? '' ),
				'X-WPBridge-Key-Id'
			);
			$hmac_headers[ $kid_header ] = preg_replace( '/[\r\n]+/', '', (string) $this->metadata['hmac_key_id'] );
		}

		return $hmac_headers;
	}

	/**
	 * 清洗 HTTP Header 名称，防止 CRLF/非法字符注入.
	 *
	 * @param string $name     待校验 Header 名.
	 * @param string $fallback 默认回退名.
	 * @return string
	 */
	private function sanitize_header_name( string $name, string $fallback ): string {
		$trimmed = trim( $name );
		if ( '' !== $trimmed && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/', $trimmed ) ) {
			return $trimmed;
		}
		return $fallback;
	}
}
