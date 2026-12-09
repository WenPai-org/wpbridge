<?php
/**
 * 配置导入导出管理
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

use WPBridge\HubSpoke\CredentialBoundary;
use WPBridge\Security\Encryption;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 配置管理类
 */
class ConfigManager {

	/**
	 * 脱敏占位符常量
	 */
	const REDACTED = '***REDACTED***';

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
		'link_credential',
		'invitation_token',
	];

	/**
	 * 非敏感但含 key/token 字样的公开标识字段白名单（不误脱敏）
	 */
	private const SAFE_PUBLIC_FIELD_NAMES = [
		'source_key',
		'item_key',
		'cache_key',
		'public_key',
		'spoke_public_key',
		'artifact_public_keys',
		'requires_key',
		'key_id',
		'key_prefix',
		'signature_kid',
		'hmac_key_id',
		'hmac_key_id_header',
	];
	/**
	 * 配置版本
	 */
	const CONFIG_VERSION = '1.0';

	/**
	 * 需要导出的选项
	 *
	 * @var array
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
	 * @param bool $include_secrets 是否包含敏感信息（API Key 等）
	 * @return array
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
				// 处理敏感信息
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
	 * @param bool $include_secrets 是否包含敏感信息
	 * @return string
	 */
	public function export_json( bool $include_secrets = false ): string {
		return wp_json_encode( $this->export( $include_secrets ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * 导入配置
	 *
	 * @param array $config 配置数据
	 * @param bool  $merge  是否合并（true=合并，false=覆盖）
	 * @return array 导入结果
	 */
	public function import( array $config, bool $merge = true ): array {
		$result = [
			'success'  => true,
			'imported' => [],
			'skipped'  => [],
			'errors'   => [],
		];

		// 验证配置格式
		$validation = $this->validate_config( $config );
		if ( ! $validation['valid'] ) {
			$result['success'] = false;
			$result['errors']  = $validation['errors'];
			return $result;
		}
		// 导入选项
		foreach ( $config['options'] as $option_name => $value ) {
			// 只导入允许的选项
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

				$written = CredentialBoundary::guarded_write(
					[ $option_name => $value ],
					[ $option_name => $previous ],
					static function () use ( $option_name, $value ): bool {
						return update_option( $option_name, $value, false ) || $value === get_option( $option_name, [] );
					}
				);
				if ( $written ) {
					$result['imported'][] = $option_name;
				} else {
					$result['success'] = false;
					$result['errors'][] = __( 'Active Spoke 不能导入上游凭据。', 'wpbridge' );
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

		return $result;
	}

	/**
	 * 从 JSON 字符串导入
	 *
	 * @param string $json  JSON 字符串
	 * @param bool   $merge 是否合并
	 * @return array 导入结果
	 */
	public function import_json( string $json, bool $merge = true ): array {
		$config = json_decode( $json, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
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
	 * @param array $config 配置数据
	 * @return array
	 */
	public function validate_config( array $config ): array {
		$errors = [];

		if ( empty( $config['version'] ) ) {
			$errors[] = __( '缺少配置版本号', 'wpbridge' );
		}

		if ( empty( $config['options'] ) || ! is_array( $config['options'] ) ) {
			$errors[] = __( '缺少配置选项', 'wpbridge' );
		}

		// 检查版本兼容性
		if ( ! empty( $config['version'] ) && version_compare( $config['version'], self::CONFIG_VERSION, '>' ) ) {
			$errors[] = sprintf(
				/* translators: 1: imported config version, 2: supported config version */
				__( '配置版本 %1$s 高于当前支持的版本 %2$s', 'wpbridge' ),
				$config['version'],
				self::CONFIG_VERSION
			);
		}

		return [
			'valid'  => empty( $errors ),
			'errors' => $errors,
		];
	}

	/**
	 * 递归脱敏所有敏感凭据、Token、Secret、哈希、自定义鉴权头与加密密文
	 *
	 * @param string $option_name 选项名
	 * @param mixed  $value       选项值
	 * @return mixed
	 */
	private function sanitize_secrets( string $option_name, $value ) {
		unset( $option_name );
		return $this->redact_recursive( $value, '' );
	}

	/**
	 * 递归遍历并脱敏数组或字符串值
	 *
	 * @param mixed  $node       当前节点值
	 * @param string $parent_key 父级键名
	 * @return mixed
	 */
	private function redact_recursive( $node, string $parent_key ) {
		if ( is_array( $node ) ) {
			$lower_parent = strtolower( $parent_key );
			$out          = [];
			foreach ( $node as $key => $child ) {
				$key_str   = is_string( $key ) ? $key : '';
				$lower_key = strtolower( $key_str );

				// headers 映射表：除标准非敏感协商头外，其余所有自定义/鉴权 Header 值一律脱敏
				if ( 'headers' === $lower_parent ) {
					$safe_negotiation_headers = [ 'accept', 'content-type', 'user-agent', 'accept-language', 'cache-control' ];
					if ( is_scalar( $child ) && '' !== trim( (string) $child ) ) {
						$str_val     = (string) $child;
						$out[ $key ] = ( in_array( $lower_key, $safe_negotiation_headers, true ) && ! $this->looks_like_secret_value( $str_val ) )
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

	/**
	 * 判断字段名是否属于敏感凭据
	 *
	 * @param string $lower_key 小写字段名
	 * @return bool
	 */
	private function is_sensitive_field_name( string $lower_key ): bool {
		if ( in_array( $lower_key, self::SAFE_PUBLIC_FIELD_NAMES, true ) ) {
			return false;
		}
		if ( in_array( $lower_key, self::SENSITIVE_FIELD_NAMES, true ) ) {
			return true;
		}
		return 1 === preg_match( '/(?:^|_)(?:token|secret|password|passwd|private_key|api_key|key_hash|credential|pairing_code)$/', $lower_key );
	}

	/**
	 * 判断字符串值本身是否为加密密文或不透明凭据前缀
	 *
	 * @param string $value 字符串值
	 * @return bool
	 */
	private function looks_like_secret_value( string $value ): bool {
		if ( 0 === strpos( $value, Encryption::PREFIX ) ) {
			return true;
		}
		return 1 === preg_match( '/^(?:WPBL1-|WPBI1-|WPB1-|wpb_[a-f0-9]{32,})/', $value );
	}

	/**
	 * 递归将结构中的所有非空标量替换为脱敏标记
	 *
	 * @param array $items 数组
	 * @return array
	 */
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

	/**
	 * 脱敏 URL 中内嵌的 user:pass 或敏感 query 参数
	 *
	 * @param string $url URL 字符串
	 * @return string
	 */
	private function redact_url_credentials( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $url;
		}

		$changed = false;
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			$changed = true;
		}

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
		} elseif ( ! empty( $parts['query'] ) && '' === $query_str ) {
			$rebuilt .= '?' . $parts['query'];
		}
		if ( ! empty( $parts['fragment'] ) ) {
			$rebuilt .= '#' . $parts['fragment'];
		}
		return $rebuilt;
	}

	/**
	 * 合并选项值
	 *
	 * @param string $option_name 选项名
	 * @param mixed  $new_value   新值
	 * @return mixed
	 */
	private function merge_option( string $option_name, $new_value ) {
		$current = get_option( $option_name, [] );

		// 如果当前值为空，清理脱敏占位符后使用新值
		if ( empty( $current ) ) {
			return $this->strip_redacted_placeholders( $new_value, [] );
		}

		// 如果不是数组，直接覆盖（若为占位符则保留原值）
		if ( ! is_array( $current ) || ! is_array( $new_value ) ) {
			return self::REDACTED === $new_value ? $current : $new_value;
		}

		// 更新源：按 ID 合并
		if ( 'wpbridge_sources' === $option_name ) {
			return $this->merge_by_key_preserving_secrets( $current, $new_value, 'id' );
		}

		// 源注册表：按 source_key 合并
		if ( 'wpbridge_source_registry' === $option_name ) {
			return $this->merge_by_key_preserving_secrets( $current, $new_value, 'source_key' );
		}

		// 项目源绑定：按 item_key 合并
		if ( 'wpbridge_item_sources' === $option_name ) {
			return $this->merge_by_key_preserving_secrets( $current, $new_value, 'item_key' );
		}

		// 源分组：按 ID 合并
		if ( 'wpbridge_source_groups' === $option_name ) {
			return $this->merge_by_key_preserving_secrets( $current, $new_value, 'id' );
		}

		// 其他数组（如 wpbridge_settings、wpbridge_ai_settings）：深度合并并保留既有凭据
		$sanitized_new = $this->preserve_or_clear_redacted( $current, $new_value );
		return array_replace_recursive( $current, $sanitized_new );
	}

	/**
	 * 按指定唯一键合并列表，并在新记录含 ***REDACTED*** 时保留既有敏感值
	 *
	 * @param array  $current  当前记录列表
	 * @param array  $new      导入记录列表
	 * @param string $id_field 唯一键字段名
	 * @return array
	 */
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

	/**
	 * 当导入字段值为 ***REDACTED*** 时，回填既有真实凭据或置空
	 *
	 * @param array $existing 既有结构
	 * @param array $imported 导入结构
	 * @return array
	 */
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

	/**
	 * 覆盖导入模式下清理 ***REDACTED*** 占位符（若旧配置同路径有真实值则保留或清理为空串，绝不将占位符写入运行态）
	 *
	 * @param mixed $imported 导入结构
	 * @param array $previous 旧结构
	 * @return mixed
	 */
	private function strip_redacted_placeholders( $imported, array $previous ) {
		if ( is_array( $imported ) ) {
			return $this->preserve_or_clear_redacted( $previous, $imported );
		}
		if ( self::REDACTED === $imported ) {
			return '';
		}
		return $imported;
	}

	/**
	 * 创建备份
	 *
	 * @return array 备份数据
	 */
	public function create_backup(): array {
		return $this->export( true );
	}

	/**
	 * 恢复备份
	 *
	 * @param array $backup 备份数据
	 * @return array 恢复结果
	 */
	public function restore_backup( array $backup ): array {
		return $this->import( $backup, false );
	}

	/**
	 * 重置为默认配置
	 *
	 * @return bool
	 */
	public function reset_to_defaults(): bool {
		foreach ( $this->export_options as $option_name ) {
			delete_option( $option_name );
		}

		// 重新初始化默认设置
		$settings = new Settings();
		$settings->init_defaults();

		return true;
	}
}
