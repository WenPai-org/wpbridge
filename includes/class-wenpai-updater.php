<?php
/**
 * WenPai 插件更新器
 *
 * 为文派系插件提供自建更新服务支持。
 * 通过文派云桥 (WenPai Bridge) 检查插件更新，
 * 利用 WordPress 5.8+ 的 Update URI 机制。
 *
 * 当 wp-china-yes 插件激活并启用集中更新时，
 * 此更新器会通过 wenpai_updater_override filter 自动让位。
 *
 * @package  WenPai
 * @version  1.0.0
 * @requires WordPress 5.8+
 * @requires PHP 7.4+
 * @link     https://feicode.com/WenPai-org
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WPBridge_Updater' ) ) {
	return;
}

require_once __DIR__ . '/Updater/SelfUpdateIntegrityTrait.php';
require_once __DIR__ . '/Updater/SelfUpdateVerificationTrait.php';
require_once __DIR__ . '/Updater/UpdaterInfoTrait.php';

/**
 * WPBridge 自更新器.
 *
 * 每个文派插件捆绑一份本文件，类名必须各插件唯一，
 * 不得共用同一个全局类名，否则多插件同装时会致命冲突.
 */
class WPBridge_Updater {

	use \WPBridge\Updater\SelfUpdateIntegrityTrait;
	use \WPBridge\Updater\SelfUpdateVerificationTrait;
	use \WPBridge\Updater\UpdaterInfoTrait;

	/**
	 * 更新器版本号。
	 *
	 * @var string
	 */
	const VERSION = '1.2.1';

	/**
	 * 云桥 API 地址。
	 *
	 * @var string
	 */
	const API_URL = 'https://updates.wenpai.net/api/v1';

	/**
	 * 插件主文件 basename（如 wpslug/wpslug.php）。
	 *
	 * @var string
	 */
	private $plugin_file;

	/**
	 * 插件 slug（如 wpslug）。
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * 当前插件版本。
	 *
	 * @var string
	 */
	private $version;

	/**
	 * 严格模式下这次自更新下载已验签的文件：path 和验签前算的 sha256.
	 *
	 * 由 enforce_self_update_record() 写入，final_self_update_check() 读取后清空.
	 *
	 * @var array{path: string, sha256: string}|null
	 */
	private $verified_download = null;

	/**
	 * 守卫这次自己通过 SafeHttpClient 下载的文件路径；没下载时为空串.
	 *
	 * 失败时只删这个路径（精确相等才删）；前面 filter 给的路径、symlink 一律不删.
	 *
	 * @var string
	 */
	private $own_download = '';

	/**
	 * 这次 upgrader_pre_download 里守卫是否已经记过下载阶段的 error（避免终检重复记）.
	 *
	 * @var bool
	 */
	private $reject_logged = false;

	/**
	 * 初始化更新器。
	 *
	 * @param string $plugin_file 插件主文件路径（plugin_basename 格式）.
	 * @param string $version     当前插件版本号.
	 */
	public function __construct( string $plugin_file, string $version ) {
		$this->plugin_file = $plugin_file;
		$this->slug        = dirname( $plugin_file );
		$this->version     = $version;

		// 检查是否被 wp-china-yes 集中更新接管.
		// 钩子名是文派插件间的共用契约，wp-china-yes 据此接管更新，
		// 加插件前缀会断掉对接，故豁免前缀规则.
		$is_overridden = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'wenpai_updater_override',
			false,
			$this->slug
		);

		if ( ! $is_overridden ) {
			$this->register_hooks();
		}
	}

	/**
	 * 注册 WordPress hooks。
	 */
	private function register_hooks(): void {
		if ( class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' ) ) {
			\WPBridge\Security\PackageIntegrityVerifier::init();
		}
		// Update URI: https://updates.wenpai.net 触发此 filter.
		add_filter(
			'update_plugins_updates.wenpai.net',
			[ $this, 'check_update' ],
			10,
			4
		);

		// 插件详情弹窗.
		add_filter( 'plugins_api', [ $this, 'plugin_info' ], 20, 3 );

		// 自更新包下载前核对完整性记录；严格模式下在这里用专用公钥重新验签.
		// 优先级 1：先于 PluginUpdater::filter_download（5）和
		// PackageIntegrityVerifier::verify（10）。要 4 个参数：用 $hook_extra['plugin']
		// 判断是不是自更新，包地址被 upgrader_package_options 改过也认得出.
		add_filter( 'upgrader_pre_download', [ $this, 'enforce_self_update_record' ], 1, 4 );
		// 严格模式的最后一道检查：交给升级器的必须是上面验过的那个文件，内容没变.
		add_filter( 'upgrader_pre_download', [ $this, 'final_self_update_check' ], PHP_INT_MAX, 4 );
	}

	/**
	 * 检查插件更新。
	 *
	 * WordPress 在检查更新时，对声明了 Update URI 的插件
	 * 触发 update_plugins_{hostname} filter。
	 *
	 * @param array|false $update      当前更新数据.
	 * @param array       $plugin_data 插件头信息.
	 * @param string      $plugin_file 插件文件路径.
	 * @param string[]    $locales     语言列表.
	 * @return object|false 更新数据或 false。
	 */
	public function check_update( $update, array $plugin_data, string $plugin_file, array $locales ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $locales 由 WordPress 的 update_plugins_{hostname} filter 签名要求，必须保留.
		if ( $plugin_file !== $this->plugin_file ) {
			return $update;
		}

		// WordPress may run the updater-complete hooks after replacing this
		// plugin's files.  The updater object still represents the version
		// loaded at request start, so it must not execute against a different
		// on-disk version during an upgrade or rollback transition.
		$disk_version = sanitize_text_field( (string) ( $plugin_data['Version'] ?? '' ) );
		if ( '' === $disk_version || $disk_version !== $this->version ) {
			$this->log_version_guard_skip( $disk_version, 'check_update' );
			return $update;
		}

		$response = $this->api_request(
			'update-check',
			[
				'plugins' => [
					$this->plugin_file => [
						'Version' => $this->version,
					],
				],
			]
		);

		if ( is_wp_error( $response ) || empty( $response['plugins'][ $this->plugin_file ] ) ) {
			return $update;
		}

		$data               = $response['plugins'][ $this->plugin_file ];
		$new_version        = sanitize_text_field( self::string_field( $data, 'version' ) );
		$package            = esc_url_raw( self::string_field( $data, 'package' ) );
		// wpbridge-server 的 checksum 字段算法未约定，有意不读.
		[ $sha256, $sha256_malformed, $sha256_mismatch ] = self::sha256_fields( $data );
		$sha256_invalid                                  = $sha256_malformed || $sha256_mismatch;
		$sha256_valid                                    = '' !== $sha256 && ! $sha256_invalid;
		// 三种模式，都只由本站 wp-config.php 决定，服务端字段只能加严、不能放宽：
		// - 定义了 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS（只看 defined）：严格模式，必须带
		// 有效签名和 SHA-256，否则拒绝（防止响应去掉签名字段把校验降级）；常量里
		// 没有一个有效公钥时属于配置错误，自更新暂停（fail closed）.
		// - 只定义了共用的 WPBRIDGE_ARTIFACT_PUBLIC_KEYS（商业源/Hub-Spoke 用）：
		// 带了签名就用它验证，无效或 kid 不受信即拒绝；没带签名照旧放行并记警告.
		// - 都没定义：无法验证签名，放行并记警告；但服务端声明需要签名却没给，拒绝.
		// 任何模式下，服务端给了 SHA-256 就必须与下载的包一致.
		$strict             = $this->strict_mode();
		$self_keys          = $this->self_update_public_keys();
		$public_keys        = $strict ? $self_keys : $this->artifact_public_keys();
		$can_verify         = [] !== $public_keys;
		$signature_required = $strict || ( $can_verify && ! empty( $data['signature_required'] ) );
		$signature_scheme   = strtolower( sanitize_text_field( self::string_field( $data, 'signature_scheme' ) ) );
		$signature_kid      = sanitize_text_field( self::string_field( $data, 'signature_kid' ) );
		$signature          = sanitize_text_field( self::string_field( $data, 'signature' ) );
		$artifact_file      = sanitize_file_name( self::string_field( $data, 'artifact_file' ) );
		$artifact_size      = is_scalar( $data['artifact_size'] ?? null ) ? max( 0, (int) $data['artifact_size'] ) : 0;
		$artifact_signed_at = sanitize_text_field( self::string_field( $data, 'artifact_signed_at' ) );

		// 失败时保留 WordPress 已有结果；拒绝降级、同版本和非 HTTPS 安装包.
		if ( ! version_compare( $new_version, $this->version, '>' ) || 'https' !== wp_parse_url( $package, PHP_URL_SCHEME ) ) {
			return $update;
		}

		if ( $strict && [] === $self_keys ) {
			$this->log_integrity_event(
				'error',
				'strict_config_invalid',
				'配置错误：WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 无有效公钥，自更新已暂停',
				[
					'plugin'  => $this->plugin_file,
					'version' => $new_version,
				]
			);
			return $update;
		}

		$has_signature     = '' !== $signature || '' !== $signature_scheme || '' !== $signature_kid;
		$verify_signature  = $signature_required || ( $can_verify && $has_signature );
		$integrity_context = [
			'plugin'          => $this->plugin_file,
			'version'         => $new_version,
			'mode'            => $strict ? 'strict' : ( $can_verify ? 'shared' : 'none' ),
			'server_required' => ! empty( $data['signature_required'] ),
			'has_sha256'      => $sha256_valid,
			'has_signature'   => $has_signature,
			'signature_kid'   => $signature_kid,
		];

		// 服务端字段只能加严：声明需要签名却没给签名，任何模式下都拒绝.
		// （签名给了但本站没有公钥时无法验证，按下面的警告分支放行.）
		if ( ! empty( $data['signature_required'] ) && '' === $signature ) {
			$this->log_integrity_event( 'error', 'server_required_missing', '更新服务器声明需要签名，但自更新包没有签名，已拒绝提供这次更新', $integrity_context );
			return $update;
		}

		// 严格模式必须带签名。在这里就拦下，不依赖 remember()：同一包地址可能还留着
		// 一条只有 SHA-256 的旧记录，会让下面的“记录已写入”判断误判为成功.
		if ( $strict && '' === $signature ) {
			$this->log_integrity_event( 'error', 'strict_unsigned', '严格模式：自更新包没有签名，已拒绝提供这次更新', $integrity_context );
			return $update;
		}

		// 服务端给了摘要但格式不对（含非字符串、两个字段不一致）：无法保证下载校验，不提供这次更新.
		if ( $sha256_mismatch && ! $sha256_malformed ) {
			$this->log_integrity_event( 'error', 'sha256_field_mismatch', 'sha256 与 checksum_sha256 两个摘要字段不一致，已拒绝提供这次更新', $integrity_context );
			return $update;
		}
		if ( $sha256_invalid ) {
			$this->log_integrity_event( 'error', 'sha256_malformed', '自更新包的 SHA-256 格式无效，已拒绝提供这次更新', $integrity_context );
			return $update;
		}

		if ( ! class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' ) ) {
			// 无法校验时，需要校验的更新一律不提供.
			if ( $verify_signature || $sha256_valid ) {
				return $update;
			}
		} else {
			$metadata = [
				'slug'    => $this->slug,
				'version' => $new_version,
			];
			if ( $verify_signature ) {
				$metadata += [
					'artifact_file'        => $artifact_file,
					'artifact_signed_at'   => $artifact_signed_at,
					'artifact_size'        => $artifact_size,
					'signature_scheme'     => $signature_scheme,
					'signature_kid'        => $signature_kid,
					'signature'            => $signature,
					'signature_required'   => $signature_required,
					'artifact_public_keys' => $public_keys,
				];
			}
			$remembered = \WPBridge\Security\PackageIntegrityVerifier::remember( $package, $sha256, DAY_IN_SECONDS, $metadata );
			if ( ( $verify_signature || $sha256_valid ) && ! $this->integrity_recorded( $remembered, $package, $sha256, $verify_signature ? $signature : '' ) ) {
				$this->log_integrity_event( 'error', 'integrity_rejected', '自更新包缺少有效的签名或 SHA-256，已拒绝提供这次更新', $integrity_context );
				return $update;
			}
		}

		if ( ! $verify_signature ) {
			$this->log_integrity_event(
				'warning',
				$has_signature ? 'signature_unverified' : 'unsigned',
				$has_signature ? '未配置公钥，签名未校验，按旧方式提供更新' : '自更新包没有签名，按旧方式提供更新',
				$integrity_context
			);
		}

		return (object) [
			'id'                 => $data['id'] ?? '',
			'slug'               => $data['slug'] ?? $this->slug,
			'plugin'             => $this->plugin_file,
			'version'            => $new_version,
			'new_version'        => $new_version,
			'url'                => $data['url'] ?? '',
			'package'            => $package,
			'icons'              => $data['icons'] ?? [],
			'banners'            => $data['banners'] ?? [],
			'requires'           => $data['requires'] ?? '',
			'tested'             => $data['tested'] ?? '',
			'requires_php'       => $data['requires_php'] ?? '',
			'sha256'             => preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ? $sha256 : '',
			'signature_scheme'   => $signature_scheme,
			'signature_kid'      => $signature_kid,
			'signature'          => $signature,
			'signature_required' => $signature_required,
			'artifact_file'      => $artifact_file,
			'artifact_signed_at' => $artifact_signed_at,
			'artifact_size'      => $artifact_size,
		];
	}
}
