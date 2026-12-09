<?php
/**
 * 通用更新源鉴权下载与短时效预签名换取器
 *
 * 统一服务 PluginUpdater 与 ThemeUpdater 的 upgrader_pre_download 链路：
 * - 按已注册更新源域名/slug/缓存 offer 泛化匹配（不再局限于写死路径）
 * - 支持 ProtectedPackageHandlerInterface（Bridge Grant / Hub-Spoke）
 * - 支持自定义源同源鉴权头（bearer / basic / hmac / api_key / token）安全透传与跨源剥离
 * - 支持 JIT 换取短时效预签名 HTTPS 下载 URL（显式 jit_exchange_url 或内联 JSON 响应）
 * - 强制执行 PackageIntegrityVerifier 摘要/签名校验及 ZIP 结构 / Zip Slip / 体积上限拦截
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\Settings;
use WPBridge\Security\PackageIntegrityVerifier;
use WPBridge\Security\SafeHttpClient;
use WPBridge\Security\Validator;
use WPBridge\UpdateSource\Handlers\HandlerInterface;
use WPBridge\UpdateSource\Handlers\ProtectedPackageHandlerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 通用更新源下载执行器
 */
final class SourcePackageDownloader {

	/**
	 * WordPress.org 官方下载主机（默认不拦截，交由核心流程处理）
	 */
	private const WPORG_HOSTS = [
		'wordpress.org',
		'downloads.wordpress.org',
		'api.wordpress.org',
	];

	/**
	 * 处理 upgrader_pre_download 过滤请求.
	 *
	 * @param mixed          $reply               当前过滤结果.
	 * @param mixed          $package             下载包 URL.
	 * @param string         $item_type           项目类型：'plugin' 或 'theme'.
	 * @param SourceResolver $resolver            源解析器.
	 * @param Settings       $settings            设置实例.
	 * @param array          $hook_extra          升级上下文.
	 * @param callable|null  $skip_item_predicate 判断是否跳过的回调（如 WPBridge 自身插件）.
	 * @param callable|null  $item_key_resolver   从 slug 反查 item_key 的回调.
	 * @return mixed
	 */
	public static function filter_download(
		$reply,
		$package,
		string $item_type,
		SourceResolver $resolver,
		Settings $settings,
		array $hook_extra = [],
		?callable $skip_item_predicate = null,
		?callable $item_key_resolver = null
	) {
		if ( false !== $reply || ! is_string( $package ) || 'https' !== strtolower( (string) wp_parse_url( $package, PHP_URL_SCHEME ) ) ) {
			return $reply;
		}

		// 跨类型隔离：明确标记为另一种项目类型的升级请求直接放行
		if ( 'plugin' === $item_type && ! empty( $hook_extra['theme'] ) && empty( $hook_extra['plugin'] ) ) {
			return $reply;
		}
		if ( 'theme' === $item_type && ! empty( $hook_extra['plugin'] ) && empty( $hook_extra['theme'] ) ) {
			return $reply;
		}

		list( $slug, $item_key ) = self::identify_target( $package, $item_type, $hook_extra, $settings, $item_key_resolver );

		if ( null !== $skip_item_predicate ) {
			if ( ( '' !== $slug && call_user_func( $skip_item_predicate, $slug ) )
				|| ( '' !== $item_key && call_user_func( $skip_item_predicate, (string) preg_replace( '/^plugin:/', '', $item_key ) ) )
			) {
				return $reply;
			}
		}

		list( $mode, $candidates ) = self::collect_candidate_sources( $slug, $item_key, $item_type, $resolver, $settings );
		if ( empty( $candidates ) ) {
			return $reply;
		}

		// 1. 优先匹配实现 ProtectedPackageHandlerInterface 的受保护源（Bridge Grant / Hub-Spoke）
		foreach ( $candidates as $source ) {
			if ( ! $source instanceof SourceModel ) {
				continue;
			}
			$effective_slug = '' !== $slug ? $slug : $source->slug;
			if ( '' === $effective_slug ) {
				continue;
			}
			$handler = $source->get_handler();
			if ( ! $handler instanceof ProtectedPackageHandlerInterface || ! $handler->can_handle_download( $package, $effective_slug ) ) {
				continue;
			}

			$integrity = PackageIntegrityVerifier::expected_integrity( $package );
			if ( empty( $integrity ) ) {
				return new \WP_Error( 'wpbridge_protected_package_unverified', __( '受保护更新缺少可验证的包摘要。', 'wpbridge' ) );
			}

			$file = $handler->download_package( $effective_slug, $integrity );
			if ( is_wp_error( $file ) ) {
				return $file;
			}

			$zip_ok = PackageIntegrityVerifier::verify_zip_archive( $file );
			if ( is_wp_error( $zip_ok ) ) {
				self::delete_file( $file );
				return $zip_ok;
			}

			PackageIntegrityVerifier::forget( $package );
			return $file;
		}

		// 2. 泛化匹配已注册的自定义/认证更新源
		foreach ( $candidates as $source ) {
			if ( ! $source instanceof SourceModel ) {
				continue;
			}
			$effective_slug = '' !== $slug ? $slug : $source->slug;
			if ( null !== $skip_item_predicate && '' !== $effective_slug && call_user_func( $skip_item_predicate, $effective_slug ) ) {
				continue;
			}
			if ( ! self::source_owns_package( $source, $package, $effective_slug, $item_type, $mode ) ) {
				continue;
			}

			$handler = $source->get_handler();
			return self::download_from_source( $source, $handler, $package, $effective_slug );
		}

		return $reply;
	}

	/**
	 * 从 hook_extra、站点更新 transient、完整性记录或 URL/源注册表识别目标 slug 与 item_key.
	 *
	 * @param string        $package           下载 URL.
	 * @param string        $item_type         'plugin' 或 'theme'.
	 * @param array         $hook_extra        升级上下文.
	 * @param Settings      $settings          设置实例.
	 * @param callable|null $item_key_resolver item_key 解析器.
	 * @return array{0: string, 1: string} [slug, item_key]
	 */
	private static function identify_target(
		string $package,
		string $item_type,
		array $hook_extra,
		Settings $settings,
		?callable $item_key_resolver
	): array {
		$slug     = '';
		$item_key = '';

		if ( 'plugin' === $item_type && ! empty( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			$plugin_file = $hook_extra['plugin'];
			$slug        = false !== strpos( $plugin_file, '/' ) ? dirname( $plugin_file ) : str_replace( '.php', '', $plugin_file );
			$item_key    = 'plugin:' . $plugin_file;
			return [ $slug, $item_key ];
		}

		if ( 'theme' === $item_type && ! empty( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			$slug     = $hook_extra['theme'];
			$item_key = 'theme:' . $slug;
			return [ $slug, $item_key ];
		}

		// 检查 WordPress 缓存的 update_plugins / update_themes offer
		if ( function_exists( 'get_site_transient' ) ) {
			$transient_name = 'theme' === $item_type ? 'update_themes' : 'update_plugins';
			$updates        = get_site_transient( $transient_name );
			if ( is_object( $updates ) && ! empty( $updates->response ) && is_array( $updates->response ) ) {
				foreach ( $updates->response as $key => $offer ) {
					$offer_pkg = is_object( $offer ) ? (string) ( $offer->package ?? '' ) : ( is_array( $offer ) ? (string) ( $offer['package'] ?? '' ) : '' );
					if ( '' !== $offer_pkg && $offer_pkg === $package ) {
						if ( 'theme' === $item_type ) {
							$slug     = (string) $key;
							$item_key = 'theme:' . $slug;
						} else {
							$plugin_file = (string) $key;
							$slug        = is_object( $offer ) && ! empty( $offer->slug )
								? (string) $offer->slug
								: ( false !== strpos( $plugin_file, '/' ) ? dirname( $plugin_file ) : str_replace( '.php', '', $plugin_file ) );
							$item_key    = 'plugin:' . $plugin_file;
						}
						return [ $slug, $item_key ];
					}
				}
			}
		}

		// 检查本地完整性记录中的 slug
		$integrity = PackageIntegrityVerifier::expected_integrity( $package );
		if ( ! empty( $integrity['slug'] ) && is_string( $integrity['slug'] ) ) {
			$slug = $integrity['slug'];
		}

		// 从常见 API 路径或 ZIP 文件名提取 slug
		if ( '' === $slug ) {
			$path = (string) wp_parse_url( $package, PHP_URL_PATH );
			if ( preg_match( '#/(?:api/v1/download|wp-json/wpbridge/v2/hub-proxy/(?:plugins|themes)|wp-json/bridge/v1/(?:plugins|themes))/([a-z0-9][a-z0-9._-]{0,99})(?:/(?:package|download))?/?$#i', $path, $m ) ) {
				$slug = strtolower( $m[1] );
			} elseif ( preg_match( '#/([a-z0-9][a-z0-9_-]{0,99}?)(?:-v?\d+\.\d+(?:\.\d+)?(?:[-+][A-Za-z0-9._-]+)?)?\.zip$#i', $path, $m ) ) {
				$slug = strtolower( $m[1] );
			}
		}

		// 若 URL 未携带 slug，按已启用更新源的主机名匹配单项目源的 slug
		if ( '' === $slug && class_exists( SourceManager::class ) ) {
			$manager = new SourceManager( $settings );
			foreach ( $manager->get_enabled_sorted() as $src ) {
				if ( $src->item_type === $item_type && '' !== $src->slug && self::hosts_related( $package, $src->api_url, $src->type ) ) {
					$slug = $src->slug;
					break;
				}
			}
		}

		if ( '' !== $slug ) {
			if ( null !== $item_key_resolver ) {
				$item_key = (string) call_user_func( $item_key_resolver, $slug );
			} else {
				$item_key = $item_type . ':' . $slug;
			}
		}

		return [ $slug, $item_key ];
	}

	/**
	 * 汇总候选更新源（兼顾方案 B SourceResolver 与已启用源表）.
	 *
	 * @param string         $slug      目标 slug.
	 * @param string         $item_key  目标项目键.
	 * @param string         $item_type 项目类型.
	 * @param SourceResolver $resolver  源解析器.
	 * @param Settings       $settings  设置实例.
	 * @return array{0: string, 1: SourceModel[]}
	 */
	private static function collect_candidate_sources(
		string $slug,
		string $item_key,
		string $item_type,
		SourceResolver $resolver,
		Settings $settings
	): array {
		$mode       = ItemSourceManager::MODE_DEFAULT;
		$candidates = [];
		$seen_ids   = [];

		if ( '' !== $slug && '' !== $item_key ) {
			$resolved = $resolver->resolve( $item_key, $slug, $item_type );
			$mode     = (string) ( $resolved['mode'] ?? ItemSourceManager::MODE_DEFAULT );
			if ( ItemSourceManager::MODE_DISABLED === $mode ) {
				return [ $mode, [] ];
			}
			foreach ( (array) ( $resolved['sources'] ?? [] ) as $src ) {
				if ( $src instanceof SourceModel ) {
					$candidates[]          = $src;
					$seen_ids[ $src->id ] = true;
				}
			}
		}

		if ( class_exists( SourceManager::class ) ) {
			$manager = new SourceManager( $settings );
			foreach ( $manager->get_enabled_sorted() as $src ) {
				if ( isset( $seen_ids[ $src->id ] ) || $src->item_type !== $item_type ) {
					continue;
				}
				if ( '' !== $src->slug && '' !== $slug && $src->slug !== $slug ) {
					continue;
				}
				$candidates[]          = $src;
				$seen_ids[ $src->id ] = true;
			}
		}

		return [ $mode, $candidates ];
	}

	/**
	 * 判断某个注册更新源是否拥有并应接管该下载 URL.
	 *
	 * @param SourceModel $source    更新源模型.
	 * @param string      $package   下载 URL.
	 * @param string      $slug      目标 slug.
	 * @param string      $item_type 项目类型.
	 * @param string      $mode      解析模式.
	 * @return bool
	 */
	private static function source_owns_package(
		SourceModel $source,
		string $package,
		string $slug,
		string $item_type,
		string $mode
	): bool {
		$pkg_host = strtolower( (string) wp_parse_url( $package, PHP_URL_HOST ) );
		if ( '' === $pkg_host ) {
			return false;
		}

		$src_host = strtolower( (string) wp_parse_url( $source->api_url, PHP_URL_HOST ) );
		if ( in_array( $pkg_host, self::WPORG_HOSTS, true ) && $src_host !== $pkg_host ) {
			return false;
		}

		$has_auth_or_jit = '' !== $source->auth_token
			|| ! empty( $source->metadata['headers'] )
			|| ! empty( $source->metadata['jit_exchange_url'] );

		$host_matched = self::hosts_related( $package, $source->api_url, $source->type, (array) ( $source->metadata['download_hosts'] ?? [] ) );

		if ( $host_matched ) {
			// 需要携带鉴权头、配置了 JIT 换取、显式自定义绑定或非预置专属源时，接管安全鉴权下载
			if ( $has_auth_or_jit || ! $source->is_preset || ItemSourceManager::MODE_CUSTOM === $mode || ( '' !== $source->slug && $source->slug === $slug ) ) {
				return true;
			}
		}

		// 若下载 URL 为缓存中该项目的更新包地址（如源返回了独立 CDN 下载域名），且处于自定义接管模式或有 JIT/完整性策略时接管
		if ( '' !== $slug && function_exists( 'get_transient' ) && function_exists( 'get_site_url' ) ) {
			$prefix    = 'theme' === $item_type ? ThemeUpdater::CACHE_PREFIX : PluginUpdater::CACHE_PREFIX;
			$cache_key = $prefix . md5( $slug . get_site_url() );
			$cached    = get_transient( $cache_key );
			$cached_pkg = is_array( $cached ) && ! empty( $cached['update'] )
				? (string) ( ( (array) $cached['update'] )['package'] ?? '' )
				: '';
			if ( '' !== $cached_pkg && $cached_pkg === $package && ( ItemSourceManager::MODE_CUSTOM === $mode || ! $source->is_preset || $has_auth_or_jit ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 执行源鉴权透传、可选 JIT 短时效预签名 URL 换取、安全下载与完整性/Zip Slip 校验.
	 *
	 * @param SourceModel           $source  源模型.
	 * @param HandlerInterface|null $handler 源处理器.
	 * @param string                $package 原始包 URL.
	 * @param string                $slug    项目 slug.
	 * @return string|\WP_Error 校验通过的临时文件路径或错误.
	 */
	private static function download_from_source(
		SourceModel $source,
		?HandlerInterface $handler,
		string $package,
		string $slug
	) {
		$target_url = $package;

		// 1. 显式 JIT 预签名下载链接换取（当源配置了 metadata.jit_exchange_url 时）
		if ( ! empty( $source->metadata['jit_exchange_url'] ) && is_string( $source->metadata['jit_exchange_url'] ) ) {
			$exchange_url = str_replace( '{slug}', rawurlencode( $slug ), $source->metadata['jit_exchange_url'] );
			$presigned    = self::exchange_jit_download_url( $source, $handler, $exchange_url );
			if ( is_wp_error( $presigned ) ) {
				return $presigned;
			}
			$target_url = $presigned;
		}

		// 2. 仅在同源（或受信平台 API 主机 / 显式允许列表）时透传源鉴权头，防止向第三方 CDN 泄露源凭据
		$dl_headers = self::can_send_auth_headers( $source, $target_url )
			? self::build_auth_headers( $source, $handler, $target_url )
			: [];

		$download_headers = array_merge(
			[ 'Accept' => 'application/zip, application/octet-stream, application/json;q=0.9, */*;q=0.8' ],
			$dl_headers
		);

		$file = SafeHttpClient::download(
			$target_url,
			300,
			[
				'headers'                     => $download_headers,
				'redirection'                 => 3,
				'_wpbridge_sensitive_headers' => array_keys( $dl_headers ),
			]
		);
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		// 3. 内联 JIT 换取支持：若下载端点返回的是短时效预签名 JSON 描述符而非二进制 ZIP，自动二次换取下载
		$jit_url = self::detect_inline_jit_url( $file );
		if ( is_wp_error( $jit_url ) ) {
			self::delete_file( $file );
			return $jit_url;
		}
		if ( is_string( $jit_url ) && '' !== $jit_url ) {
			self::delete_file( $file );
			$jit_auth_headers = self::can_send_auth_headers( $source, $jit_url )
				? self::build_auth_headers( $source, $handler, $jit_url )
				: [];
			$file             = SafeHttpClient::download(
				$jit_url,
				300,
				[
					'headers'                     => array_merge( [ 'Accept' => 'application/zip, application/octet-stream' ], $jit_auth_headers ),
					'redirection'                 => 3,
					'_wpbridge_sensitive_headers' => array_keys( $jit_auth_headers ),
				]
			);
			if ( is_wp_error( $file ) ) {
				return $file;
			}
		}

		// 4. 先验 SHA-256 / Ed25519 完整性（如有声明），再验 ZIP 结构 / Zip Slip / 体积上限
		$integrity = PackageIntegrityVerifier::expected_integrity( $package );
		if ( ! empty( $integrity ) ) {
			$verified = PackageIntegrityVerifier::verify_downloaded_file( $file, $integrity );
			if ( is_wp_error( $verified ) ) {
				self::delete_file( $file );
				return $verified;
			}
		}

		$zip_verified = PackageIntegrityVerifier::verify_zip_archive( $file );
		if ( is_wp_error( $zip_verified ) ) {
			self::delete_file( $file );
			return $zip_verified;
		}

		if ( ! empty( $integrity ) ) {
			PackageIntegrityVerifier::forget( $package );
		}

		return $file;
	}

	/**
	 * 请求显式 JIT 端点换取短时效预签名下载 URL.
	 *
	 * @param SourceModel           $source       更新源.
	 * @param HandlerInterface|null $handler      处理器.
	 * @param string                $exchange_url JIT 端点 URL.
	 * @return string|\WP_Error
	 */
	private static function exchange_jit_download_url( SourceModel $source, ?HandlerInterface $handler, string $exchange_url ) {
		if ( 'https' !== strtolower( (string) wp_parse_url( $exchange_url, PHP_URL_SCHEME ) ) || ! Validator::is_valid_url( $exchange_url ) ) {
			return new \WP_Error( 'wpbridge_jit_url_invalid', __( 'JIT 预签名换取地址无效。', 'wpbridge' ) );
		}

		$auth_headers = self::can_send_auth_headers( $source, $exchange_url )
			? self::build_auth_headers( $source, $handler, $exchange_url )
			: [];

		$response = SafeHttpClient::request(
			$exchange_url,
			[
				'method'                      => 'GET',
				'timeout'                     => 30,
				'redirection'                 => 3,
				'headers'                     => array_merge( [ 'Accept' => 'application/json' ], $auth_headers ),
				'_wpbridge_sensitive_headers' => array_keys( $auth_headers ),
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new \WP_Error( 'wpbridge_jit_exchange_failed', __( '获取短时效预签名下载地址失败。', 'wpbridge' ), [ 'status' => $code ] );
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$url  = is_array( $data ) ? self::extract_url_from_jit_payload( $data ) : '';
		if ( '' === $url || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! Validator::is_valid_url( $url ) ) {
			return new \WP_Error( 'wpbridge_jit_url_invalid', __( '服务端返回的预签名下载地址无效或不安全。', 'wpbridge' ) );
		}

		return $url;
	}

	/**
	 * 检测下载到的临时文件是否为内联 JIT JSON 预签名描述符.
	 *
	 * @param string $file 本地临时文件路径.
	 * @return string|\WP_Error|null 预签名 URL、错误或 null（当文件已是二进制归档时）.
	 */
	private static function detect_inline_jit_url( string $file ) {
		if ( ! is_file( $file ) || is_link( $file ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads 2 local magic bytes from temporary file.
		$magic = @file_get_contents( $file, false, null, 0, 2 );
		if ( 'PK' === $magic ) {
			return null;
		}

		$size = filesize( $file );
		if ( ! is_int( $size ) || $size < 2 || $size > 65536 ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded <=64KB local JSON inspection.
		$raw = (string) @file_get_contents( $file );
		$trimmed = ltrim( $raw );
		if ( '' === $trimmed || '{' !== $trimmed[0] ) {
			return null;
		}

		$decoded = json_decode( $trimmed, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$candidate = self::extract_url_from_jit_payload( $decoded );
		if ( '' === $candidate ) {
			return null;
		}

		if ( 'https' !== strtolower( (string) wp_parse_url( $candidate, PHP_URL_SCHEME ) ) || ! Validator::is_valid_url( $candidate ) ) {
			return new \WP_Error( 'wpbridge_jit_url_invalid', __( '服务端返回的短时效预签名下载地址不安全或协议无效。', 'wpbridge' ) );
		}

		return $candidate;
	}

	/**
	 * 从 JIT JSON 响应结构中提取下载 URL.
	 *
	 * @param array $payload JSON 数据.
	 * @return string
	 */
	private static function extract_url_from_jit_payload( array $payload ): string {
		foreach ( [ 'download_url', 'presigned_url', 'signed_url', 'package', 'download_link', 'url' ] as $field ) {
			if ( ! empty( $payload[ $field ] ) && is_string( $payload[ $field ] ) ) {
				return trim( $payload[ $field ] );
			}
		}
		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			foreach ( [ 'download_url', 'presigned_url', 'signed_url', 'package', 'download_link', 'url' ] as $field ) {
				if ( ! empty( $payload['data'][ $field ] ) && is_string( $payload['data'][ $field ] ) ) {
					return trim( $payload['data'][ $field ] );
				}
			}
		}
		return '';
	}

	/**
	 * 为目标下载 URL 构建源鉴权请求头（含 HMAC URL 绑定与 GitHub 资产下载 Accept 适配）.
	 *
	 * @param SourceModel           $source  源模型.
	 * @param HandlerInterface|null $handler 处理器.
	 * @param string                $url     请求目标 URL.
	 * @return array
	 */
	private static function build_auth_headers( SourceModel $source, ?HandlerInterface $handler, string $url ): array {
		$headers = null !== $handler ? $handler->get_headers() : $source->get_headers( $url, 'GET', '' );
		if ( SourceModel::AUTH_HMAC === $source->get_auth_scheme() ) {
			$headers = array_merge( $headers, $source->get_headers( $url, 'GET', '' ) );
		}

		// GitHub Releases API 资产端点下载需使用 application/octet-stream，覆盖 API 元数据 JSON Accept
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 'api.github.com' === $host && false !== strpos( $path, '/releases/assets/' ) ) {
			$headers['Accept'] = 'application/octet-stream';
		} elseif ( isset( $headers['Accept'] ) && 'application/vnd.github.v3+json' === $headers['Accept'] && 'api.github.com' !== $host ) {
			unset( $headers['Accept'] );
		}

		return $headers;
	}

	/**
	 * 判断是否允许向目标 URL 发送源鉴权凭据（同源、同平台官方 API 主机或显式白名单主机）.
	 *
	 * @param SourceModel $source 源模型.
	 * @param string      $url    目标 URL.
	 * @return bool
	 */
	private static function can_send_auth_headers( SourceModel $source, string $url ): bool {
		if ( '' === $source->auth_token && empty( $source->metadata['headers'] ) ) {
			return false;
		}

		$target_parts = wp_parse_url( $url );
		if ( ! is_array( $target_parts ) || empty( $target_parts['host'] ) || 'https' !== strtolower( (string) ( $target_parts['scheme'] ?? '' ) ) ) {
			return false;
		}

		$target_host  = strtolower( (string) $target_parts['host'] );
		$target_port  = (int) ( $target_parts['port'] ?? 443 );
		$trusted_urls = [ $source->api_url ];
		if ( ! empty( $source->metadata['jit_exchange_url'] ) && is_string( $source->metadata['jit_exchange_url'] ) ) {
			$trusted_urls[] = $source->metadata['jit_exchange_url'];
		}

		foreach ( $trusted_urls as $trusted_url ) {
			$source_parts = wp_parse_url( $trusted_url );
			if ( is_array( $source_parts ) && ! empty( $source_parts['host'] ) ) {
				$source_host   = strtolower( (string) $source_parts['host'] );
				$source_scheme = strtolower( (string) ( $source_parts['scheme'] ?? 'https' ) );
				$source_port   = (int) ( $source_parts['port'] ?? ( 'https' === $source_scheme ? 443 : 80 ) );

				if ( $target_host === $source_host && $target_port === $source_port ) {
					return true;
				}
			}
		}

		// Git 平台仓库地址与官方 API 主机映射（例如 github.com <-> api.github.com / codeload.github.com）
		if ( SourceType::GITHUB === $source->type && in_array( $target_host, [ 'github.com', 'api.github.com', 'codeload.github.com' ], true ) ) {
			return true;
		}
		if ( SourceType::GITLAB === $source->type && 'gitlab.com' === $target_host ) {
			return true;
		}
		if ( SourceType::GITEE === $source->type && 'gitee.com' === $target_host ) {
			return true;
		}

		$allowed_hosts = isset( $source->metadata['auth_allow_hosts'] ) && is_array( $source->metadata['auth_allow_hosts'] )
			? array_map( 'strtolower', array_map( 'strval', $source->metadata['auth_allow_hosts'] ) )
			: [];
		return in_array( $target_host, $allowed_hosts, true );
	}

	/**
	 * 判断下载包 URL 主机是否与源主机属于同一服务或平台下载域.
	 *
	 * @param string $package_url  下载 URL.
	 * @param string $source_url   源 API URL.
	 * @param string $source_type  源类型.
	 * @param array  $extra_hosts  源额外声明的下载域名.
	 * @return bool
	 */
	private static function hosts_related( string $package_url, string $source_url, string $source_type, array $extra_hosts = [] ): bool {
		$pkg_host = strtolower( (string) wp_parse_url( $package_url, PHP_URL_HOST ) );
		$src_host = strtolower( (string) wp_parse_url( $source_url, PHP_URL_HOST ) );
		if ( '' === $pkg_host ) {
			return false;
		}

		if ( '' !== $src_host ) {
			if ( $pkg_host === $src_host ) {
				return true;
			}
			// 支持子域名下载节点（如 dl.updates.example.com 对应 updates.example.com）
			$suffix = '.' . $src_host;
			if ( strlen( $pkg_host ) > strlen( $suffix ) && substr( $pkg_host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		if ( SourceType::GITHUB === $source_type && in_array( $pkg_host, [ 'github.com', 'api.github.com', 'codeload.github.com', 'objects.githubusercontent.com' ], true ) ) {
			return true;
		}
		if ( SourceType::GITLAB === $source_type && 'gitlab.com' === $pkg_host ) {
			return true;
		}
		if ( SourceType::GITEE === $source_type && 'gitee.com' === $pkg_host ) {
			return true;
		}

		foreach ( $extra_hosts as $extra ) {
			if ( is_string( $extra ) && strtolower( trim( $extra ) ) === $pkg_host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 安全清理本地临时文件.
	 *
	 * @param string $file 文件路径.
	 */
	private static function delete_file( string $file ): void {
		if ( '' === $file || is_link( $file ) || ! is_file( $file ) ) {
			return;
		}
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $file );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Fallback when WordPress file helpers are unloaded.
		@unlink( $file );
	}
}
