<?php
/**
 * 配置导入导出管理
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

use WPBridge\Security\Encryption;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 配置管理类
 */
class ConfigManager {

	const REDACTED       = '***REDACTED***';
	const CONFIG_VERSION = '1.0';

	/**
	 * 敏感字段名集合（全部小写匹配）
	 */
	private const SENSITIVE_FIELD_NAMES = [
		'auth_token',
		'auth_secret_ref',
		'api_key',
		'api_secret',
		'consumer_key',
		'consumer_secret',
		'license_key',
		'private_key',
		'secret_key',
		'update_private_key',
		'update_pairing_code',
		'pairing_code',
		'client_secret',
		'hmac_secret',
		'webhook_secret',
		'signing_secret',
		'token',
		'access_token',
		'refresh_token',
		'bearer_token',
		'password',
		'passwd',
		'secret',
		'key_hash',
		'credential',
		'credential_ciphertext',
	];

	/**
	 * 非敏感但含 key/token 字样的公开标识字段白名单
	 */
	private const SAFE_PUBLIC_FIELD_NAMES = [
		'source_key',
		'item_key',
		'cache_key',
		'public_key',
		'artifact_public_keys',
		'requires_key',
		'key_id',
		'key_prefix',
		'signature_kid',
		'hmac_key_id',
		'hmac_key_id_header',
	];

	/**
	 * 需要导出的选项
	 *
	 * @var string[]
	 */
	private array $export_options = [
		'wpbridge_sources',
		'wpbridge_settings',
		'wpbridge_ai_settings',
		'wpbridge_source_groups',
		'wpbridge_item_sources',
		'wpbridge_defaults',
		'wpbridge_source_registry',
		'wpbridge_plugin_types',
	];

	/**
	 * 导出配置
	 *
	 * @param bool $include_secrets 是否包含敏感凭据.
	 * @return array<string, mixed>
	 */
	public function export( bool $include_secrets = false ): array {
		$config = [
			'version'  => self::CONFIG_VERSION,
			'plugin'   => WPBRIDGE_VERSION,
			'site_url' => get_site_url(),
			'exported' => current_time( 'mysql' ),
			'options'  => [],
		];

		foreach ( $this->export_options as $option_name ) {
			$value = get_option( $option_name, null );
			if ( null !== $value ) {
				if ( ! $include_secrets ) {
					$value = $this->sanitize_secrets( $option_name, $value );
				}
				$config['options'][ $option_name ] = $value;
			}
		}

		return $config;
	}

	/**
	 * 导出为 JSON 字符串
	 *
	 * @param bool $include_secrets 是否包含敏感凭据.
	 */
	public function export_json( bool $include_secrets = false ): string {
		return (string) wp_json_encode( $this->export( $include_secrets ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * 导入配置
	 *
	 * @param array<string, mixed> $config 配置数据.
	 * @param bool                 $merge  是否合并（true=合并，false=覆盖）.
	 * @return array<string, mixed>
	 */
	public function import( array $config, bool $merge = true ): array {
		$result = [
			'success'  => true,
			'imported' => [],
			'skipped'  => [],
			'errors'   => [],
		];

		$validation = $this->validate_config( $config );
		if ( ! $validation['valid'] ) {
			$result['success'] = false;
			$result['errors']  = $validation['errors'];
			return $result;
		}

		foreach ( $config['options'] as $option_name => $value ) {
			if ( ! in_array( $option_name, $this->export_options, true ) ) {
				$result['skipped'][] = $option_name;
				continue;
			}

			try {
				$previous = get_option( $option_name, [] );
				if ( $merge ) {
					$value = $this->merge_option( $option_name, $value );
				} else {
					$value = $this->strip_redacted_placeholders( $value, is_array( $previous ) ? $previous : [] );
				}

				$written = update_option( $option_name, $value, false ) || $value === get_option( $option_name, [] );
				if ( $written ) {
					$result['imported'][] = $option_name;
				}
			} catch ( \Exception $e ) {
				$result['errors'][] = sprintf(
					/* translators: 1: option name, 2: error message */
					__( '导入 %1$s 失败: %2$s', 'wpbridge' ),
					$option_name,
					$e->getMessage()
				);
			}
		}

		if ( ! empty( $result['errors'] ) ) {
			$result['success'] = false;
		}

		return $result;
	}

	/**
	 * 从 JSON 字符串导入
	 */
	public function import_json( string $json, bool $merge = true ): array {
		$config = json_decode( $json, true );
		if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $config ) ) {
			return [
				'success' => false,
				'errors'  => [ __( 'JSON 格式无效', 'wpbridge' ) ],
			];
		}

		return $this->import( $config, $merge );
	}

	/**
	 * 验证配置格式
	 *
	 * @param array<string, mixed> $config 配置数据.
	 * @return array{valid: bool, errors: string[]}
	 */
	public function validate_config( array $config ): array {
		$errors = [];

		if ( empty( $config['version'] ) ) {
			$errors[] = __( '缺少配置版本号', 'wpbridge' );
		}

		if ( empty( $config['options'] ) || ! is_array( $config['options'] ) ) {
			$errors[] = __( '缺少配置选项', 'wpbridge' );
		}

		if ( ! empty( $config['version'] ) && version_compare( (string) $config['version'], self::CONFIG_VERSION, '>' ) ) {
			$errors[] = sprintf(
				/* translators: 1: imported config version, 2: supported config version */
				__( '配置版本 %1$s 高于当前支持的版本 %2$s', 'wpbridge' ),
				(string) $config['version'],
				self::CONFIG_VERSION
			);
		}

		return [
			'valid'  => empty( $errors ),
			'errors' => $errors,
		];
	}

	/**
	 * 递归脱敏敏感凭据、Token、Secret、自定义鉴权头与加密密文
	 *
	 * @param string $option_name 选项名.
	 * @param mixed  $value       选项值.
	 * @return mixed
	 */
	private function sanitize_secrets( string $option_name, $value ) {
		unset( $option_name );
		return $this->redact_recursive( $value, '' );
	}

	/**
	 * 递归遍历并脱敏数组或字符串值
	 *
	 * @param mixed  $node       当前节点值.
	 * @param string $parent_key 父级键名.
	 * @return mixed
	 */
	private function redact_recursive( $node, string $parent_key ) {
		if ( is_array( $node ) ) {
			$lower_parent = strtolower( $parent_key );
			$out          = [];
			foreach ( $node as $key => $child ) {
				$key_str   = is_string( $key ) ? $key : '';
				$lower_key = strtolower( $key_str );

				if ( 'headers' === $lower_parent ) {
					$safe_headers = [ 'accept', 'content-type', 'user-agent', 'accept-language', 'cache-control' ];
					if ( is_scalar( $child ) && '' !== trim( (string) $child ) ) {
						$str_val     = (string) $child;
						$out[ $key ] = ( in_array( $lower_key, $safe_headers, true ) && ! $this->looks_like_secret_value( $str_val ) )
							? $child
							: self::REDACTED;
					} else {
						$out[ $key ] = $child;
					}
					continue;
				}

				if ( '' !== $lower_key && $this->is_sensitive_field_name( $lower_key ) ) {
					if ( is_array( $child ) ) {
						$out[ $key ] = empty( $child ) ? [] : $this->redact_all_non_empty( $child );
					} elseif ( is_scalar( $child ) && '' !== (string) $child ) {
						$out[ $key ] = self::REDACTED;
					} else {
						$out[ $key ] = $child;
					}
					continue;
				}

				$out[ $key ] = $this->redact_recursive( $child, $key_str );
			}
			return $out;
		}

		if ( is_string( $node ) && '' !== $node ) {
			if ( $this->looks_like_secret_value( $node ) ) {
				return self::REDACTED;
			}
			if ( 0 === stripos( $node, 'http://' ) || 0 === stripos( $node, 'https://' ) ) {
				return $this->redact_url_credentials( $node );
			}
		}

		return $node;
	}

	private function is_sensitive_field_name( string $lower_key ): bool {
		if ( in_array( $lower_key, self::SAFE_PUBLIC_FIELD_NAMES, true ) ) {
			return false;
		}
		if ( in_array( $lower_key, self::SENSITIVE_FIELD_NAMES, true ) ) {
			return true;
		}
		return 1 === preg_match( '/(?:^|_)(?:token|secret|password|passwd|private_key|api_key|key_hash|credential|pairing_code)$/', $lower_key );
	}

	private function looks_like_secret_value( string $value ): bool {
		if ( 0 === strpos( $value, Encryption::PREFIX ) ) {
			return true;
		}
		return 1 === preg_match( '/^(?:WPBL1-|WPBI1-|WPB1-|wpb_[a-f0-9]{32,})/', $value );
	}

	private function redact_all_non_empty( array $items ): array {
		$out = [];
		foreach ( $items as $k => $v ) {
			if ( is_array( $v ) ) {
				$out[ $k ] = $this->redact_all_non_empty( $v );
			} elseif ( is_scalar( $v ) && '' !== (string) $v ) {
				$out[ $k ] = self::REDACTED;
			} else {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	private function redact_url_credentials( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $url;
		}

		$changed   = isset( $parts['user'] ) || isset( $parts['pass'] );
		$query_str = '';
		if ( ! empty( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $params );
			if ( is_array( $params ) ) {
				foreach ( $params as $qk => $qv ) {
					if ( is_string( $qk ) && $this->is_sensitive_field_name( strtolower( $qk ) ) && '' !== (string) $qv ) {
						$params[ $qk ] = self::REDACTED;
						$changed       = true;
					}
				}
				if ( $changed ) {
					$query_str = http_build_query( $params );
				}
			}
		}

		if ( ! $changed ) {
			return $url;
		}

		$rebuilt = $parts['scheme'] . '://' . $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$rebuilt .= ':' . (int) $parts['port'];
		}
		$rebuilt .= $parts['path'] ?? '';
		if ( '' !== $query_str ) {
			$rebuilt .= '?' . $query_str;
		} elseif ( ! empty( $parts['query'] ) ) {
			$rebuilt .= '?' . $parts['query'];
		}
		if ( ! empty( $parts['fragment'] ) ) {
			$rebuilt .= '#' . $parts['fragment'];
		}
		return $rebuilt;
	}

	private function merge_option( string $option_name, $new_value ) {
		$current = get_option( $option_name, [] );
		if ( empty( $current ) ) {
			return $this->strip_redacted_placeholders( $new_value, [] );
		}
		if ( ! is_array( $current ) || ! is_array( $new_value ) ) {
			return self::REDACTED === $new_value ? $current : $new_value;
		}

		$key_map = [
			'wpbridge_sources'         => 'id',
			'wpbridge_source_registry' => 'source_key',
			'wpbridge_item_sources'    => 'item_key',
			'wpbridge_source_groups'   => 'id',
		];
		if ( isset( $key_map[ $option_name ] ) ) {
			return $this->merge_by_key_preserving_secrets( $current, $new_value, $key_map[ $option_name ] );
		}

		$sanitized_new = $this->preserve_or_clear_redacted( $current, $new_value );
		return array_replace_recursive( $current, $sanitized_new );
	}

	private function merge_by_key_preserving_secrets( array $current, array $new, string $id_field ): array {
		$merged = $current;
		$ids    = array_column( $current, $id_field );

		foreach ( $new as $item ) {
			if ( ! is_array( $item ) || empty( $item[ $id_field ] ) ) {
				continue;
			}
			$index = array_search( $item[ $id_field ], $ids, true );
			if ( false !== $index && isset( $merged[ $index ] ) && is_array( $merged[ $index ] ) ) {
				$clean_item       = $this->preserve_or_clear_redacted( $merged[ $index ], $item );
				$merged[ $index ] = array_replace_recursive( $merged[ $index ], $clean_item );
			} else {
				$merged[] = $this->strip_redacted_placeholders( $item, [] );
			}
		}

		return $merged;
	}

	private function preserve_or_clear_redacted( array $existing, array $imported ): array {
		$out = [];
		foreach ( $imported as $k => $v ) {
			if ( is_array( $v ) ) {
				$prev_sub  = isset( $existing[ $k ] ) && is_array( $existing[ $k ] ) ? $existing[ $k ] : [];
				$out[ $k ] = $this->preserve_or_clear_redacted( $prev_sub, $v );
			} elseif ( self::REDACTED === $v ) {
				$out[ $k ] = array_key_exists( $k, $existing ) && self::REDACTED !== $existing[ $k ]
					? $existing[ $k ]
					: '';
			} else {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	private function strip_redacted_placeholders( $imported, array $previous ) {
		if ( is_array( $imported ) ) {
			return $this->preserve_or_clear_redacted( $previous, $imported );
		}
		return self::REDACTED === $imported ? '' : $imported;
	}

	public function create_backup(): array {
		return $this->export( true );
	}

	public function restore_backup( array $backup ): array {
		return $this->import( $backup, false );
	}

	public function reset_to_defaults(): bool {
		foreach ( $this->export_options as $option_name ) {
			delete_option( $option_name );
		}
		$settings = new Settings();
		$settings->init_defaults();
		return true;
	}
}
