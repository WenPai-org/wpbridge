<?php
/**
 * WPBridge 自更新严格验签与日志辅助 Trait.
 *
 * @package WPBridge\Updater
 */

namespace WPBridge\Updater;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 自更新严格下载校验、SHA-256 字段解析、公钥环与完整性日志.
 */
trait SelfUpdateVerificationTrait {

	/**
	 * 严格模式的下载校验：只认专用公钥环.
	 *
	 * @param string $record_key 完整性记录的键（WordPress 缓存的更新包地址）.
	 * @param string $package    实际下载地址.
	 * @param string $version    WordPress 缓存的更新版本号（只用于日志）.
	 * @param string $local      前面的 filter 已给出的本地文件；为空时自己下载.
	 * @return string|WP_Error 校验通过的临时文件路径，或错误.
	 */
	private function verify_strict_download( string $record_key, string $package, string $version, string $local ) {
		$ring    = $this->self_update_public_keys();
		$record  = class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' )
			? \WPBridge\Security\PackageIntegrityVerifier::expected_integrity( $record_key )
			: [];
		$context = [
			'plugin'  => $this->plugin_file,
			'version' => $version,
		];

		if ( [] === $ring || [] === $record || $this->slug !== ( $record['slug'] ?? '' ) || empty( $record['signature_required'] ) || '' === (string) ( $record['signature'] ?? '' ) ) {
			$this->log_integrity_event( 'error', 'strict_record_invalid', '严格模式：自更新包没有可信的签名完整性记录，已中止安装', $context, false );
			return new WP_Error(
				'wpbridge_selfupdate_signature_record_missing',
				__( 'WPBridge 更新包缺少签名校验记录，已中止安装。请重新检查更新后再试。', 'wpbridge' )
			);
		}

		// 不信任记录里存的公钥环，只用专用常量.
		$record['artifact_public_keys'] = $ring;

		$file = $local;
		if ( '' === $file ) {
			if ( ! class_exists( '\\WPBridge\\Security\\SafeHttpClient' ) ) {
				return new WP_Error(
					'wpbridge_http_client_unavailable',
					__( 'WPBridge 安全下载组件不可用，已中止自更新安装。', 'wpbridge' )
				);
			}
			$file = \WPBridge\Security\SafeHttpClient::download( $package, 300 );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$this->own_download = $file;
		}

		// 先算摘要再验签：验签后文件再被改动，最后一道检查能发现.
		$digest   = (string) hash_file( 'sha256', $file );
		$verified = \WPBridge\Security\PackageIntegrityVerifier::verify_downloaded_file( $file, $record );
		if ( ! is_wp_error( $verified ) ) {
			$verified = \WPBridge\Security\PackageIntegrityVerifier::verify_zip_archive( $file );
		}
		if ( is_wp_error( $verified ) ) {
			// 只删守卫自己下载的文件；前面 filter 给的本地文件只拒绝、不删.
			self::delete_own_download( $file, $this->own_download );
			$this->own_download = '';
			$this->log_integrity_event( 'error', 'strict_verify_failed', '严格模式：自更新包签名或归档安全校验失败，已中止安装', $context, false );
			return $verified;
		}

		\WPBridge\Security\PackageIntegrityVerifier::forget( $record_key );
		$this->verified_download = [
			'path'   => $file,
			'sha256' => $digest,
		];
		return $file;
	}

	/**
	 * 删除守卫自己下载的临时文件：路径必须与记下的安全下载返回值完全一致，
	 * 且不是 symlink（被换成 symlink 时只拒绝、不删）.
	 *
	 * @param string $path 要删的路径.
	 * @param string $own  守卫记下的自己下载的路径；为空表示这次没有自己下载.
	 */
	private static function delete_own_download( string $path, string $own ): void {
		if ( '' !== $own && $path === $own && ! is_link( $own ) ) {
			wp_delete_file( $own );
		}
	}

	/**
	 * 读取 sha256 / checksum_sha256.
	 *
	 * 缺失、null 或空串按没给处理；给了但不是字符串（数组、数字、对象）、格式不对，
	 * 或两个字段都有效但不一致，都算格式错误。无效字段不会被另一个有效字段盖掉.
	 *
	 * @param array $data 响应数据.
	 * @return array{0: string, 1: bool, 2: bool} [有效的小写摘要或空串, 是否有格式错误, 两个有效摘要是否不一致].
	 */
	private static function sha256_fields( array $data ): array {
		$sha256   = '';
		$invalid  = false;
		$mismatch = false;
		foreach ( [ 'sha256', 'checksum_sha256' ] as $field ) {
			if ( ! isset( $data[ $field ] ) ) {
				continue;
			}
			if ( ! is_string( $data[ $field ] ) ) {
				$invalid = true;
				continue;
			}
			$value = strtolower( trim( sanitize_text_field( $data[ $field ] ) ) );
			if ( '' === $value ) {
				continue;
			}
			if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $value ) ) {
				$invalid = true;
				continue;
			}
			if ( '' !== $sha256 && $sha256 !== $value ) {
				$mismatch = true;
				continue;
			}
			$sha256 = $value;
		}
		return [ $sha256, $invalid, $mismatch ];
	}

	/**
	 * 读取响应里的字符串字段；不是字符串（数组、数字、null）时按没给处理.
	 *
	 * @param array  $data 响应数据.
	 * @param string $key  字段名.
	 * @return string
	 */
	private static function string_field( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	/**
	 * 记录完整性相关日志.
	 *
	 * 检查更新阶段的日志和警告按插件、版本、事件每天最多一条；下载、安装阶段的
	 * 校验错误传 $dedupe = false，每次都记.
	 *
	 * WP-CLI 和 cron 进程里 Logger 往往还没被加载（后台页面会先加载）。磁盘上的插件
	 * 文件就是当前运行的版本时，这里主动自动加载 Logger 和 Settings；文件切换中途
	 * 不自动加载，避免混入另一个版本的类。仍然拿不到 Logger 时写 error_log 兜底，
	 * 不静默丢弃。Logger 可用但该级别不落库（warning 只在调试模式下记）时不写
	 * 去重 transient，与版本号守卫的日志一致.
	 *
	 * @param string $level   error 或 warning.
	 * @param string $event   事件标识，参与去重.
	 * @param string $message 日志内容.
	 * @param array  $context 上下文，version 参与去重.
	 * @param bool   $dedupe  是否每天去重.
	 */
	private function log_integrity_event( string $level, string $event, string $message, array $context, bool $dedupe = true ): void {
		if ( ! $dedupe && 'error' === $level ) {
			$this->reject_logged = true;
		}
		$ready = $this->integrity_logger_ready();
		if ( $ready && ! \WPBridge\Core\Logger::is_enabled( $level ) ) {
			return;
		}
		if ( $dedupe ) {
			$key = 'wpbridge_updater_integ_' . md5( $this->plugin_file . '|' . (string) ( $context['version'] ?? '' ) . '|' . $event );
			if ( false !== get_transient( $key ) ) {
				return;
			}
			set_transient( $key, 1, DAY_IN_SECONDS );
		}
		if ( ! $ready ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logger 不可用时的兜底，安全相关事件不能静默丢弃.
			error_log( sprintf( '[WPBridge] %s %s: %s %s', $level, $event, $message, (string) wp_json_encode( $context ) ) );
			return;
		}
		if ( 'error' === $level ) {
			\WPBridge\Core\Logger::error( $message, $context );
			return;
		}
		\WPBridge\Core\Logger::warning( $message, $context );
	}

	/**
	 * Logger 和 Settings 是否可用；必要时按上面的条件自动加载.
	 *
	 * @return bool
	 */
	private function integrity_logger_ready(): bool {
		$loaded = class_exists( '\\WPBridge\\Core\\Logger', false ) && class_exists( '\\WPBridge\\Core\\Settings', false );
		if ( ! $loaded ) {
			$plugin_dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '';
			if ( '' === $plugin_dir || $this->version !== $this->disk_version( $plugin_dir . '/' . $this->plugin_file ) ) {
				return false;
			}
			$loaded = class_exists( '\\WPBridge\\Core\\Logger' ) && class_exists( '\\WPBridge\\Core\\Settings' );
		}
		return $loaded && method_exists( '\\WPBridge\\Core\\Logger', 'is_enabled' );
	}

	/**
	 * 是否处于严格模式：只要定义了 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 就是.
	 *
	 * @return bool
	 */
	private function strict_mode(): bool {
		return defined( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' );
	}

	/**
	 * 自更新专用公钥（严格模式），来自 wp-config.php 的 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS.
	 *
	 * 插件不自带默认公钥。只返回格式有效的公钥；常量不是数组、为空或没有一个
	 * 有效公钥时返回空数组，严格模式下这会让自更新 fail closed.
	 *
	 * @return array
	 */
	private function self_update_public_keys(): array {
		if ( ! defined( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ) || ! is_array( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS ) || ! class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' ) ) {
			return [];
		}
		return \WPBridge\Security\PackageIntegrityVerifier::trusted_keys( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS );
	}

	/**
	 * Shared artifact trust roots configured by deployment, indexed by key id.
	 *
	 * 来自 wp-config.php 的 WPBRIDGE_ARTIFACT_PUBLIC_KEYS，主要给商业源和
	 * Hub-Spoke 用。自更新只在响应带签名时用它验证，不据此强制要求签名.
	 *
	 * @return array
	 */
	private function artifact_public_keys(): array {
		if ( ! defined( 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS' ) || ! is_array( WPBRIDGE_ARTIFACT_PUBLIC_KEYS ) ) {
			return [];
		}
		return WPBRIDGE_ARTIFACT_PUBLIC_KEYS;
	}
}
