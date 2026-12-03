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

require_once __DIR__ . '/updater/trait-wpbridge-updater-integrity.php';
require_once __DIR__ . '/updater/trait-wpbridge-updater-helpers.php';

/**
 * WPBridge 自更新器.
 *
 * 每个文派插件捆绑一份本文件，类名必须各插件唯一，
 * 不得共用同一个全局类名，否则多插件同装时会致命冲突.
 */
class WPBridge_Updater {

	use WPBridge_Updater_Integrity_Trait;
	use WPBridge_Updater_Helpers_Trait;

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
	 * 守卫这次自己用 download_url() 下载的文件路径；没下载时为空串.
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

		$data        = $response['plugins'][ $this->plugin_file ];
		$new_version = sanitize_text_field( self::string_field( $data, 'version' ) );
		$package     = esc_url_raw( self::string_field( $data, 'package' ) );
		// wpbridge-server 的 checksum 字段算法未约定，有意不读.
		[ $sha256, $sha256_malformed, $sha256_mismatch ] = self::sha256_fields( $data );
		$sha256_invalid                                  = $sha256_malformed || $sha256_mismatch;
		$sha256_valid                                    = '' !== $sha256 && ! $sha256_invalid;
		$strict                                          = $this->strict_mode();
		$self_keys                                       = $this->self_update_public_keys();
		$public_keys                                     = $strict ? $self_keys : $this->artifact_public_keys();
		$can_verify                                      = [] !== $public_keys;
		$signature_required                              = $strict || ( $can_verify && ! empty( $data['signature_required'] ) );
		$signature_scheme                                = strtolower( sanitize_text_field( self::string_field( $data, 'signature_scheme' ) ) );
		$signature_kid                                   = sanitize_text_field( self::string_field( $data, 'signature_kid' ) );
		$signature                                       = sanitize_text_field( self::string_field( $data, 'signature' ) );
		$artifact_file                                   = sanitize_file_name( self::string_field( $data, 'artifact_file' ) );
		$artifact_size                                   = is_scalar( $data['artifact_size'] ?? null ) ? max( 0, (int) $data['artifact_size'] ) : 0;
		$artifact_signed_at                              = sanitize_text_field( self::string_field( $data, 'artifact_signed_at' ) );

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

		if ( ! empty( $data['signature_required'] ) && '' === $signature ) {
			$this->log_integrity_event( 'error', 'server_required_missing', '更新服务器声明需要签名，但自更新包没有签名，已拒绝提供这次更新', $integrity_context );
			return $update;
		}

		if ( $strict && '' === $signature ) {
			$this->log_integrity_event( 'error', 'strict_unsigned', '严格模式：自更新包没有签名，已拒绝提供这次更新', $integrity_context );
			return $update;
		}

		if ( $sha256_mismatch && ! $sha256_malformed ) {
			$this->log_integrity_event( 'error', 'sha256_field_mismatch', 'sha256 与 checksum_sha256 两个摘要字段不一致，已拒绝提供这次更新', $integrity_context );
			return $update;
		}
		if ( $sha256_invalid ) {
			$this->log_integrity_event( 'error', 'sha256_malformed', '自更新包的 SHA-256 格式无效，已拒绝提供这次更新', $integrity_context );
			return $update;
		}

		if ( ! class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' ) ) {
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

	/**
	 * 插件详情弹窗数据。
	 *
	 * 当用户在 WP 后台点击"查看详情"时触发。
	 *
	 * @param false|object|array $result 当前结果.
	 * @param string             $action API 动作.
	 * @param object             $args   请求参数.
	 * @return false|object 插件信息或 false。
	 */
	public function plugin_info( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( ! isset( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}

		// 与 check_update() 相同的版本号守卫：插件文件已被替换或插件头损坏时，
		// 内存中的更新器不得再发网络请求，直接走下面的本地兜底.
		$plugin_path  = WP_PLUGIN_DIR . '/' . $this->plugin_file;
		$disk_version = $this->disk_version( $plugin_path );
		$response     = null;
		if ( '' !== $disk_version && $disk_version === $this->version ) {
			$response = $this->api_request( "plugins/{$this->slug}/info" );
		} else {
			$this->log_version_guard_skip( $disk_version, 'plugin_info' );
		}

		if ( is_array( $response ) && ! isset( $response['error'] ) && ! empty( $response['name'] ) ) {
			return $this->build_remote_plugin_info( $response );
		}

		if ( ! file_exists( $plugin_path ) ) {
			return $result;
		}

		return $this->build_local_plugin_info( $plugin_path, $disk_version );
	}

	/**
	 * 读取磁盘上插件主文件头部的版本号.
	 *
	 * @param string $plugin_path 插件主文件绝对路径.
	 * @return string 版本号；文件不存在或版本号为空时返回空字符串.
	 */
	private function disk_version( string $plugin_path ): string {
		if ( ! file_exists( $plugin_path ) ) {
			return '';
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data = get_plugin_data( $plugin_path, false, false );
		return sanitize_text_field( (string) ( $plugin_data['Version'] ?? '' ) );
	}

	/**
	 * 版本号守卫跳过网络请求时记一条 debug 日志，同一对版本号每天最多一条.
	 *
	 * @param string $disk_version 磁盘上插件头的版本号（可能为空）.
	 * @param string $context      触发位置：check_update 或 plugin_info.
	 */
	private function log_version_guard_skip( string $disk_version, string $context ): void {
		if ( ! class_exists( '\\WPBridge\\Core\\Logger', false ) || ! class_exists( '\\WPBridge\\Core\\Settings', false ) ) {
			return;
		}
		if ( ! method_exists( '\\WPBridge\\Core\\Logger', 'is_enabled' ) || ! \WPBridge\Core\Logger::is_enabled( 'debug' ) ) {
			return;
		}

		$key = 'wpbridge_updater_vguard_' . md5( $this->plugin_file . '|' . $disk_version . '|' . $this->version );
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );

		\WPBridge\Core\Logger::debug(
			'自更新器版本号不一致，已跳过云桥自身的更新请求',
			[
				'plugin'         => $this->plugin_file,
				'header_version' => '' === $disk_version ? '(empty)' : $disk_version,
				'loaded_version' => $this->version,
				'context'        => $context,
			]
		);
	}

	/**
	 * 向云桥 API 发送请求。
	 *
	 * @param string     $endpoint API 端点（不含 /api/v1/ 前缀）.
	 * @param array|null $body     POST 请求体（null 则用 GET）.
	 * @return array|\WP_Error 解码后的响应或错误。
	 */
	private function api_request( string $endpoint, ?array $body = null ) {
		if ( ! class_exists( '\\WPBridge\\Security\\SafeHttpClient' ) ) {
			return new WP_Error(
				'wpbridge_http_client_unavailable',
				'WPBridge HTTP client is unavailable during the plugin file transition.'
			);
		}

		$url = self::API_URL . '/' . ltrim( $endpoint, '/' );

		$args = [
			'timeout' => 10,
			'headers' => [
				'Accept' => 'application/json',
			],
		];

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$args['method']                  = 'POST';
			$response                        = \WPBridge\Security\SafeHttpClient::request( $url, $args );
		} else {
			$args['method'] = 'GET';
			$response       = \WPBridge\Security\SafeHttpClient::request( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'wenpai_bridge_error',
				sprintf( 'WenPai Bridge API returned %d', $code )
			);
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'wenpai_bridge_parse_error',
				'Invalid JSON response from WenPai Bridge'
			);
		}

		return $data;
	}
}
