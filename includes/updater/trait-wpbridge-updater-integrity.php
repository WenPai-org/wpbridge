<?php
/**
 * WPBridge 自更新器下载完整性与严格模式验签 Trait
 *
 * @package WPBridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( trait_exists( 'WPBridge_Updater_Integrity_Trait' ) ) {
	return;
}

/**
 * WPBridge 自更新器下载前与终检完整性守卫方法集。
 */
trait WPBridge_Updater_Integrity_Trait {

	/**
	 * 判断完整性记录是否已写入且与这次响应一致.
	 *
	 * set_site_transient() 在值没变时返回 false，所以 remember() 返回 false
	 * 不一定是失败：同一包地址已有内容相同的记录时也算写入成功.
	 *
	 * @param bool   $remembered remember() 的返回值.
	 * @param string $package    安装包地址.
	 * @param string $sha256     响应里的 SHA-256.
	 * @param string $signature  需要验签时的签名，否则为空.
	 * @return bool
	 */
	private function integrity_recorded( bool $remembered, string $package, string $sha256, string $signature ): bool {
		if ( $remembered ) {
			return true;
		}
		$record = \WPBridge\Security\PackageIntegrityVerifier::expected_integrity( $package );
		if ( $this->strict_mode() && empty( $record['signature_required'] ) ) {
			return false;
		}
		return isset( $record['sha256'], $record['signature'] )
			&& hash_equals( (string) $record['sha256'], $sha256 )
			&& hash_equals( (string) $record['signature'], $signature );
	}

	/**
	 * 本插件更新包需要校验时，拒绝没有完整性记录的下载.
	 *
	 * 记录过期或被对象缓存淘汰时，PackageIntegrityVerifier::verify() 会按旧
	 * 来源放行，这里把这个缺口堵上。需要记录的情况：严格模式；WordPress 缓存的
	 * 更新带 SHA-256；或带签名且本站有可用公钥.
	 *
	 * 是否自更新先看 $hook_extra（plugin，或只含本插件的 plugins），没有时才按
	 * WordPress 缓存的更新包地址匹配；完整性记录始终按缓存的更新包地址查，所以
	 * upgrader_package_options 改写下载地址后照样校验。手动上传、WP-CLI 传 URL
	 * 等管理员主动发起的安装不在范围内.
	 *
	 * 严格模式下不信任记录里存的公钥环（记录可能由别的代码路径写入）：要求
	 * slug 是本插件、带 signature_required 标记和签名，然后用
	 * WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 重新验签。前面的 filter 已给出结果时：
	 * WP_Error 原样返回；本地文件重新验签，失败删除；其它值一律拒绝.
	 *
	 * @param mixed $reply      之前的 upgrader_pre_download 结果.
	 * @param mixed $package    安装包地址.
	 * @param mixed $upgrader   WP_Upgrader 实例（不使用）.
	 * @param mixed $hook_extra 升级上下文.
	 * @return mixed
	 */
	public function enforce_self_update_record( $reply, $package, $upgrader = null, $hook_extra = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- upgrader_pre_download 的参数顺序由 WordPress 决定.
		$this->verified_download = null;
		$this->own_download      = '';
		$this->reject_logged     = false;
		if ( ! is_string( $package ) ) {
			return $reply;
		}
		$self = $this->self_update_download( $package, $hook_extra );
		if ( null === $self ) {
			return $reply;
		}
		[ $record_key, $version ] = $self;

		if ( $this->strict_mode() ) {
			if ( is_wp_error( $reply ) ) {
				return $reply;
			}
			if ( false === $reply ) {
				return $this->verify_strict_download( $record_key, $package, $version, '' );
			}
			// 先拒绝 symlink（不跟随），再看是不是普通文件.
			if ( is_string( $reply ) && '' !== $reply && ! is_link( $reply ) && is_file( $reply ) ) {
				return $this->verify_strict_download( $record_key, $package, $version, $reply );
			}
			$this->log_integrity_event(
				'error',
				'strict_unexpected_reply',
				'严格模式：其它代码提前给出了无法校验的下载结果，已中止安装',
				[
					'plugin'  => $this->plugin_file,
					'version' => $version,
				],
				false
			);
			return new WP_Error(
				'wpbridge_selfupdate_unverifiable_package',
				__( 'WPBridge 更新包无法校验，已中止安装。', 'wpbridge' )
			);
		}

		if ( false !== $reply ) {
			return $reply;
		}
		$updates    = get_site_transient( 'update_plugins' );
		$offer      = is_object( $updates ) && isset( $updates->response[ $this->plugin_file ] ) && is_object( $updates->response[ $this->plugin_file ] ) ? $updates->response[ $this->plugin_file ] : null;
		$can_verify = [] !== $this->artifact_public_keys();
		$needs_sig  = null !== $offer && $can_verify && '' !== (string) ( $offer->signature ?? '' );
		$needs_sha  = null !== $offer && '' !== (string) ( $offer->sha256 ?? '' );
		if ( ! $needs_sig && ! $needs_sha ) {
			return $reply;
		}

		$record = class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' )
			? \WPBridge\Security\PackageIntegrityVerifier::expected_integrity( $record_key )
			: [];
		if ( [] === $record || ( $needs_sig && '' === (string) ( $record['signature'] ?? '' ) ) ) {
			$this->log_integrity_event(
				'error',
				'record_missing',
				'自更新包没有完整性记录，已中止安装',
				[
					'plugin'  => $this->plugin_file,
					'version' => $version,
				],
				false
			);
			return new WP_Error(
				'wpbridge_selfupdate_signature_record_missing',
				__( 'WPBridge 更新包缺少完整性校验记录，已中止安装。请重新检查更新后再试。', 'wpbridge' )
			);
		}

		// 下载地址被改写过：把记录复制到实际下载地址，让 PackageIntegrityVerifier::verify()（10）照样校验.
		if ( $record_key !== $package && ! \WPBridge\Security\PackageIntegrityVerifier::remember( $package, (string) $record['sha256'], DAY_IN_SECONDS, $record ) ) {
			$copied = \WPBridge\Security\PackageIntegrityVerifier::expected_integrity( $package );
			if ( ( $copied['sha256'] ?? '' ) !== $record['sha256'] ) {
				return new WP_Error(
					'wpbridge_selfupdate_signature_record_missing',
					__( 'WPBridge 更新包缺少完整性校验记录，已中止安装。请重新检查更新后再试。', 'wpbridge' )
				);
			}
		}

		return $reply;
	}

	/**
	 * 严格模式的最后一道检查（PHP_INT_MAX）：交给升级器的必须是守卫验过的文件.
	 *
	 * 防止后面的 filter 换掉路径或改写文件内容。不是自更新、或不在严格模式时不处理.
	 *
	 * @param mixed $reply      之前的 upgrader_pre_download 结果.
	 * @param mixed $package    安装包地址.
	 * @param mixed $upgrader   WP_Upgrader 实例（不使用）.
	 * @param mixed $hook_extra 升级上下文.
	 * @return mixed
	 */
	public function final_self_update_check( $reply, $package, $upgrader = null, $hook_extra = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- upgrader_pre_download 的参数顺序由 WordPress 决定.
		$verified                = $this->verified_download;
		$own                     = $this->own_download;
		$already_logged          = $this->reject_logged;
		$this->verified_download = null;
		$this->own_download      = '';
		$this->reject_logged     = false;
		if ( ! is_string( $package ) ) {
			return $reply;
		}
		$self = $this->self_update_download( $package, $hook_extra );
		if ( null === $self ) {
			return $reply;
		}
		// 任何模式：自更新下载以错误结束、而守卫自己没记过 error（例如共用/无密钥模式下
		// PackageIntegrityVerifier::verify 拒绝了摘要或签名），在这里补记，下载阶段不去重.
		if ( is_wp_error( $reply ) && ! $already_logged ) {
			$this->log_integrity_event(
				'error',
				'download_rejected',
				'自更新包下载或校验失败，已中止安装：' . $reply->get_error_code(),
				[
					'plugin'     => $this->plugin_file,
					'version'    => $self[1],
					'error_code' => $reply->get_error_code(),
				],
				false
			);
		}
		if ( ! $this->strict_mode() ) {
			return $reply;
		}
		if ( is_wp_error( $reply ) ) {
			if ( null !== $verified ) {
				self::delete_own_download( $verified['path'], $own );
			}
			return $reply;
		}
		if ( null !== $verified && is_string( $reply ) && $reply === $verified['path'] && ! is_link( $reply ) && is_file( $reply ) && hash_equals( $verified['sha256'], (string) hash_file( 'sha256', $reply ) ) ) {
			return $reply;
		}

		if ( null !== $verified ) {
			self::delete_own_download( $verified['path'], $own );
		}
		$this->log_integrity_event(
			'error',
			'strict_package_changed',
			'严格模式：验签后的自更新包被替换或改动，已中止安装',
			[
				'plugin'  => $this->plugin_file,
				'version' => $self[1],
			],
			false
		);
		return new WP_Error(
			'wpbridge_selfupdate_package_changed',
			__( 'WPBridge 更新包在校验后被替换或改动，已中止安装。', 'wpbridge' )
		);
	}

	/**
	 * 判断这次下载是不是本插件的自更新.
	 *
	 * @param string $package    实际下载地址.
	 * @param mixed  $hook_extra 升级上下文.
	 * @return array{0: string, 1: string}|null [完整性记录的键（缓存的更新包地址）, 版本号]；不是自更新时为 null.
	 */
	private function self_update_download( string $package, $hook_extra ): ?array {
		$updates       = get_site_transient( 'update_plugins' );
		$offer         = is_object( $updates ) && isset( $updates->response[ $this->plugin_file ] ) && is_object( $updates->response[ $this->plugin_file ] ) ? $updates->response[ $this->plugin_file ] : null;
		$offer_package = null !== $offer && isset( $offer->package ) && is_string( $offer->package ) ? $offer->package : '';
		$version       = null !== $offer && isset( $offer->new_version ) && is_scalar( $offer->new_version ) ? (string) $offer->new_version : '';

		$target = null;
		if ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			$target = $hook_extra['plugin'] === $this->plugin_file;
		} elseif ( is_array( $hook_extra ) && isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) && [] !== $hook_extra['plugins'] ) {
			$target = [ $this->plugin_file ] === array_values( $hook_extra['plugins'] );
		}

		if ( false === $target ) {
			return null;
		}
		if ( null === $target && ( '' === $offer_package || $offer_package !== $package ) ) {
			return null;
		}
		return [ '' !== $offer_package ? $offer_package : $package, $version ];
	}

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
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$file = download_url( $package, 300 );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$this->own_download = $file;
		}

		// 先算摘要再验签：验签后文件再被改动，最后一道检查能发现.
		$digest   = (string) hash_file( 'sha256', $file );
		$verified = \WPBridge\Security\PackageIntegrityVerifier::verify_downloaded_file( $file, $record );
		if ( is_wp_error( $verified ) ) {
			// 只删守卫自己下载的文件；前面 filter 给的本地文件只拒绝、不删.
			self::delete_own_download( $file, $this->own_download );
			$this->own_download = '';
			$this->log_integrity_event( 'error', 'strict_verify_failed', '严格模式：自更新包签名校验失败，已中止安装', $context, false );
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
	 * 删除守卫自己下载的临时文件：路径必须与记下的 download_url() 返回值完全一致，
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
}
