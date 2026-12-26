<?php
/**
 * 文派云桥后台视图数据聚合器（只读本地状态与缓存，禁止阻塞 TTFB 发起外部请求）
 *
 * @package WPBridge
 * @since 1.4.0
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Cache\HealthChecker;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Core\BackupManager;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Core\VersionLock;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ViewData {

	/**
	 * 汇总全站已安装插件与主题的真实路由归属、锁定态、待更新与快照数量。
	 *
	 * @return array{plugins: array<int, array<string, mixed>>, themes: array<int, array<string, mixed>>, all: array<int, array<string, mixed>>}
	 */
	public static function installed_items( Settings $settings, SourceManager $source_manager ): array {
		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$registry     = new SourceRegistry();
		$item_manager = new ItemSourceManager( $registry );
		$version_lock = VersionLock::get_instance();
		$backup_mgr   = BackupManager::get_instance();
		$all_backups  = $backup_mgr->get_all();
		$source_names = self::source_name_map( $settings, $registry, $source_manager );

		$plugin_updates = self::pending_version_map( 'update_plugins' );
		$theme_updates  = self::pending_version_map( 'update_themes' );

		$plugins = [];
		$raw_p   = function_exists( 'get_plugins' ) ? get_plugins() : [];
		if ( is_array( $raw_p ) ) {
			foreach ( $raw_p as $pfile => $pdata ) {
				$key   = 'plugin:' . (string) $pfile;
				$slug  = dirname( (string) $pfile );
				$slug  = '.' === $slug ? basename( (string) $pfile, '.php' ) : $slug;
				$title = (string) ( $pdata['Name'] ?? $pfile );
				$ver   = (string) ( $pdata['Version'] ?? '0.0.0' );
				$uri   = trim( (string) ( $pdata['UpdateURI'] ?? '' ) );
				$new_v = (string) ( $plugin_updates[ (string) $pfile ] ?? '' );

				$plugins[] = self::build_item_record(
					$key, 'plugin', $title, $slug, $ver, $uri, $new_v,
					$item_manager, $version_lock, $all_backups, $source_names
				);
			}
		}

		$themes = [];
		$raw_t  = function_exists( 'wp_get_themes' ) ? wp_get_themes() : [];
		if ( is_array( $raw_t ) ) {
			foreach ( $raw_t as $tslug => $tobj ) {
				$key   = 'theme:' . (string) $tslug;
				$title = is_object( $tobj ) && method_exists( $tobj, 'get' ) ? (string) $tobj->get( 'Name' ) : (string) $tslug;
				$ver   = is_object( $tobj ) && method_exists( $tobj, 'get' ) ? (string) $tobj->get( 'Version' ) : '0.0.0';
				$uri   = is_object( $tobj ) && method_exists( $tobj, 'get' ) ? trim( (string) $tobj->get( 'UpdateURI' ) ) : '';
				$thumb = is_object( $tobj ) && method_exists( $tobj, 'get_screenshot' ) ? (string) $tobj->get_screenshot() : '';
				$new_v = (string) ( $theme_updates[ (string) $tslug ] ?? '' );

				$rec          = self::build_item_record(
					$key, 'theme', '' !== $title ? $title : (string) $tslug, (string) $tslug, $ver, $uri, $new_v,
					$item_manager, $version_lock, $all_backups, $source_names
				);
				$rec['thumb'] = $thumb;
				$themes[]     = $rec;
			}
		}

		return [
			'plugins' => $plugins,
			'themes'  => $themes,
			'all'     => array_merge( $plugins, $themes ),
		];
	}

	/**
	 * 计算来源分布统计，用于概览页「全站扩展来源分布条」。
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<string, int>
	 */
	public static function distribution( array $items ): array {
		$dist = array_fill_keys( [ 'total', 'wenpai', 'vendor', 'custom', 'wporg', 'locked', 'paused', 'has_update', 'has_backup' ], 0 );
		$dist['total'] = count( $items );
		foreach ( $items as $item ) {
			$bucket = (string) ( $item['bucket'] ?? 'wporg' );
			++$dist[ isset( $dist[ $bucket ] ) ? $bucket : 'wporg' ];
			$dist['locked']     += ! empty( $item['locked'] ) ? 1 : 0;
			$dist['has_update'] += ! empty( $item['has_update'] ) ? 1 : 0;
			$dist['has_backup'] += ( (int) ( $item['backup_count'] ?? 0 ) > 0 ) ? 1 : 0;
		}
		return $dist;
	}

	/**
	 * 返回按时间倒序排列的最近本地升级快照（用于概览与设置页一键回退）。
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent_backups( array $items, int $limit = 10 ): array {
		$titles = [];
		foreach ( $items as $it ) {
			$titles[ (string) $it['item_key'] ] = (string) $it['title'];
		}

		$all  = BackupManager::get_instance()->get_all();
		$flat = [];
		foreach ( $all as $item_key => $list ) {
			if ( ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $bk ) {
				if ( ! is_array( $bk ) || empty( $bk['id'] ) ) {
					continue;
				}
				$flat[] = [
					'item_key'   => (string) $item_key,
					'title'      => $titles[ (string) $item_key ] ?? (string) $item_key,
					'backup_id'  => (string) $bk['id'],
					'version'    => (string) ( $bk['version'] ?? '' ),
					'size'       => (int) ( $bk['size'] ?? 0 ),
					'created_at' => (string) ( $bk['created_at'] ?? '' ),
				];
			}
		}

		usort(
			$flat,
			static fn( array $a, array $b ): int => strcmp( (string) $b['created_at'], (string) $a['created_at'] )
		);

		return array_slice( $flat, 0, max( 1, $limit ) );
	}

	/**
	 * 构建云桥 4 级解析路由链与 HealthChecker 缓存状态。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function route_pipeline( Settings $settings, SourceManager $source_manager ): array {
		$health  = new HealthChecker();
		$sources = $source_manager->get_all();
		$vendors = $settings->get( 'vendors', [] );
		$vendors = is_array( $vendors ) ? $vendors : [];

		$custom_active = 0;
		$fed_active    = 0;
		foreach ( $sources as $src ) {
			if ( $src->is_inline || empty( $src->enabled ) || 'wenpai-open' === $src->id ) {
				continue;
			}
			if ( PresetSources::is_preset_id( $src->id ) ) {
				++$fed_active;
			} else {
				++$custom_active;
			}
		}

		$mall_active = 0;
		$mall_prods  = 0;
		foreach ( $vendors as $vcfg ) {
			if ( is_array( $vcfg ) && ! empty( $vcfg['enabled'] ) ) {
				++$mall_active;
				$mall_prods += max( 0, (int) ( $vcfg['product_count'] ?? 0 ) );
			}
		}

		$display = SuiteIntegration::display();
		$wl      = ! empty( $display['whitelabel'] );

		$core_health   = null;
		$core_cooldown = false;
		if ( function_exists( 'wp_using_ext_object_cache' ) ) {
			$core_health   = $health->get_status( 'wenpai-open' );
			$core_cooldown = $health->is_in_cooldown( 'wenpai-open' );
		}
		$core_host = $wl ? __( '核心主更新节点', 'wpbridge' ) : 'updates.wenpai.net';
		if ( $core_cooldown ) {
			$core_pill = [ 'text' => __( '冷却熔断中', 'wpbridge' ), 'state' => 'bad' ];
			$core_meta = __( '30 分钟后自动重试', 'wpbridge' );
		} elseif ( null !== $core_health && $core_health->is_healthy() ) {
			$ms        = (int) round( (float) $core_health->response_time * 1000 );
			$core_pill = [ 'text' => __( '正常', 'wpbridge' ), 'state' => 'ok' ];
			$core_meta = $ms > 0 ? sprintf( '%s · %d ms', $core_host, $ms ) : $core_host;
		} else {
			$core_pill = [ 'text' => __( '核心必选', 'wpbridge' ), 'state' => 'ok' ];
			$core_meta = $core_host;
		}

		$wpcy_active = SuiteIntegration::is_wpcy_active();
		$fair_active = $wpcy_active && $fed_active > 0;

		return [
			[
				'step'  => '01',
				'title' => __( '商业商城', 'wpbridge' ),
				'desc'  => $mall_active > 0
					? sprintf( /* translators: 1: malls, 2: products */ __( '已连 %1$d 个商业商城，同步 %2$d 款授权产品', 'wpbridge' ), $mall_active, $mall_prods )
					: ( $wl
						? __( '连接已授权商业商城后自动匹配已购插件与主题更新', 'wpbridge' )
						: __( '连接薇晓朵商城或文派集市后自动匹配已购扩展更新', 'wpbridge' ) ),
				'pill'  => $mall_active > 0
					? [ 'text' => sprintf( /* translators: %d: count */ __( '%d 个已连', 'wpbridge' ), $mall_active ), 'state' => 'ok' ]
					: [ 'text' => __( '未连接', 'wpbridge' ), 'state' => 'mute' ],
			],
			[
				'step'  => '02',
				'title' => $wl ? __( '核心更新源', 'wpbridge' ) : __( '文派开源更新源', 'wpbridge' ),
				'desc'  => $core_meta,
				'pill'  => $core_pill,
			],
			[
				'step'  => '03',
				'title' => __( '联邦备用与官方回退', 'wpbridge' ),
				'desc'  => $fair_active
					? ( $wl
						? __( '已启用 FAIR 联邦备用源，异常自动回退 WordPress.org', 'wpbridge' )
						: __( '已联动文派叶子启用 FAIR 联邦源，异常自动回退 WordPress.org', 'wpbridge' ) )
					: ( $wpcy_active
						? __( '默认直连 WordPress.org，可在更新源页按需开启 FAIR 联邦源', 'wpbridge' )
						: ( $wl
							? __( '默认直连 WordPress.org 作为官方备用回退通道', 'wpbridge' )
							: __( '默认直连 WordPress.org，启用文派叶子后可开启 FAIR 联邦备用源', 'wpbridge' ) ) ),
				'pill'  => $fair_active
					? [ 'text' => __( 'FAIR 已启用', 'wpbridge' ), 'state' => 'ok' ]
					: [ 'text' => __( '官方回退', 'wpbridge' ), 'state' => 'mute' ],
			],
		];
	}

	/**
	 * 返回本地缓存中已同步的商业商城产品清单（不触发远程 HTTP）。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function cached_vendor_products( Settings $settings, array $installed_slugs ): array {
		if ( ! function_exists( 'get_transient' ) ) {
			return [];
		}
		$vendors = $settings->get( 'vendors', [] );
		$vendors = is_array( $vendors ) ? $vendors : [];
		$presets = PresetRegistry::get_presets();
		$wl      = ! empty( SuiteIntegration::display()['whitelabel'] );
		$catalog = [];

		foreach ( $vendors as $vid => $vcfg ) {
			if ( ! is_array( $vcfg ) || empty( $vcfg['enabled'] ) ) {
				continue;
			}
			$cached = get_transient( 'wpbridge_vendor_products_' . sanitize_key( (string) $vid ) );
			if ( ! is_array( $cached ) ) {
				continue;
			}
			$vname = ( $wl && isset( $presets[ $vid ] ) ) ? __( '已连接商业商城', 'wpbridge' ) : (string) ( $vcfg['name'] ?? ( $presets[ $vid ]['name'] ?? $vid ) );
			foreach ( $cached as $prod ) {
				$slug = is_array( $prod ) ? (string) ( $prod['slug'] ?? '' ) : '';
				if ( '' === $slug ) {
					continue;
				}
				$catalog[] = [
					'slug'        => $slug,
					'name'        => (string) ( $prod['name'] ?? $slug ),
					'version'     => (string) ( $prod['version'] ?? '' ),
					'vendor_id'   => (string) $vid,
					'vendor_name' => $vname,
					'installed'   => isset( $installed_slugs[ $slug ] ),
				];
			}
		}

		return $catalog;
	}

	/**
	 * 返回扩展列表的 28x28 应用图标 HTML（主题缩略图 / 文派品牌标 / 第三方首字母标）。
	 *
	 * @param array<string, mixed> $item 扩展记录.
	 */
	public static function item_icon_html( array $item ): string {
		$thumb = (string) ( $item['thumb'] ?? '' );
		if ( '' !== $thumb ) {
			return '<span class="wpbridge-app-ico wpbridge-app-ico--thumb"><img src="' . esc_url( $thumb ) . '" alt="" loading="lazy" /></span>';
		}

		$slug = strtolower( (string) ( $item['slug'] ?? '' ) );
		$wl   = ! empty( SuiteIntegration::display()['whitelabel'] );
		if ( ! $wl && 'wpbridge' === $slug ) {
			return '<span class="wpbridge-app-ico wpbridge-app-ico--brand">' . AdminPage::brand_mark_svg() . '</span>';
		}

		$icon_map = [
			'wp-china-yes' => $wl ? 'cloud' : 'wpcy', 'bisheng' => $wl ? 'layout' : 'bisheng', 'bisheng-dev-audit' => $wl ? 'layout' : 'bisheng',
			'wpmind' => $wl ? 'sparkle' : 'wpmind', 'wpbee' => 'server', 'wpsss' => 'cloud', 'wpfonts' => 'feather',
			'wpphoto' => 'image', 'wpicp' => 'shield-check', 'wpslug' => 'link',
			'wp-chinese-converter' => 'refresh', 'wpavatar' => 'user', 'wpcomments' => 'feedback',
			'wpdate' => 'overview', 'wpmaps' => 'map', 'wpdocs' => 'layout', 'wpcaptcha' => 'shield-check',
		];

		if ( isset( $icon_map[ $slug ] ) && class_exists( '\\Wenpai_Admin_Icons', false ) && \Wenpai_Admin_Icons::has( $icon_map[ $slug ] ) ) {
			$svg = \Wenpai_Admin_Icons::svg( $icon_map[ $slug ] );
			if ( '' !== $svg ) {
				return '<span class="wpbridge-app-ico">' . $svg . '</span>';
			}
		}

		$title   = trim( (string) ( $item['title'] ?? $slug ) );
		$initial = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 1, 'UTF-8' ) : substr( $title, 0, 1 );
		return '<span class="wpbridge-app-ico wpbridge-app-ico--mono" aria-hidden="true">' . esc_html( strtoupper( $initial ) ) . '</span>';
	}

	/**
	 * 返回可供下拉绑定的全部活跃更新源选项映射。
	 *
	 * @return array<string, string>
	 */
	public static function source_choices( Settings $settings, SourceRegistry $registry, SourceManager $source_manager ): array {
		return [ 'default' => __( '按默认路由解析', 'wpbridge' ) ]
			+ self::source_name_map( $settings, $registry, $source_manager )
			+ [ 'disabled' => __( '暂停更新检查', 'wpbridge' ) ];
	}

	/**
	 * 读取源健康缓存并格式化成简短状态文案（ms / 熔断 / 未测）。
	 */
	public static function source_health_label( string $source_id, string $fallback_host ): string {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
			return '' !== $fallback_host ? $fallback_host : __( '待配置地址', 'wpbridge' );
		}
		$health = new HealthChecker();
		if ( $health->is_in_cooldown( $source_id ) ) {
			return __( '熔断冷却中（30 分钟）', 'wpbridge' );
		}
		$status = $health->get_status( $source_id );
		if ( null !== $status && $status->is_healthy() ) {
			$ms = (int) round( (float) $status->response_time * 1000 );
			if ( $ms > 0 && '' !== $fallback_host ) {
				return sprintf( '%s · %d ms', $fallback_host, $ms );
			}
		}
		return '' !== $fallback_host ? $fallback_host : __( '待配置地址', 'wpbridge' );
	}

	/** @return array<string, string> */
	private static function source_name_map( Settings $settings, SourceRegistry $registry, SourceManager $source_manager ): array {
		$wl          = ! empty( SuiteIntegration::display()['whitelabel'] );
		$preset_vids = array_keys( PresetRegistry::get_presets() );
		$label       = static fn( string $k, string $n ): string => ! $wl
			? $n
			: ( in_array( $k, [ 'wenpai-open', 'wenpai-mirror' ], true )
				? __( '核心更新源', 'wpbridge' )
				: ( 0 === strpos( $k, 'vendor_' ) && in_array( substr( $k, 7 ), $preset_vids, true ) ? __( '已连接商业商城', 'wpbridge' ) : $n ) );

		$map = [];
		foreach ( $registry->get_enabled() as $reg ) {
			$k = (string) ( $reg['source_key'] ?? '' );
			if ( '' !== $k ) {
				$map[ $k ] = $label( $k, (string) ( $reg['name'] ?? $k ) );
			}
		}
		foreach ( $source_manager->get_enabled_sorted() as $src ) {
			$map[ $src->id ] = $map[ $src->id ] ?? $label( $src->id, $src->name );
		}
		$vendors = $settings->get( 'vendors', [] );
		foreach ( is_array( $vendors ) ? $vendors : [] as $vid => $vcfg ) {
			if ( is_array( $vcfg ) && ! empty( $vcfg['enabled'] ) ) {
				$vk         = 'vendor_' . (string) $vid;
				$map[ $vk ] = $map[ $vk ] ?? $label( $vk, (string) ( $vcfg['name'] ?? $vid ) );
			}
		}
		return $map;
	}

	/**
	 * @return array<string, string>
	 */
	private static function pending_version_map( string $transient ): array {
		if ( ! function_exists( 'get_site_transient' ) ) {
			return [];
		}
		$data = get_site_transient( $transient );
		if ( ! is_object( $data ) || empty( $data->response ) || ! is_array( $data->response ) ) {
			return [];
		}
		$out = [];
		foreach ( $data->response as $key => $entry ) {
			$ver = is_object( $entry )
				? (string) ( $entry->new_version ?? '' )
				: ( is_array( $entry ) ? (string) ( $entry['new_version'] ?? '' ) : '' );
			if ( '' !== $ver ) {
				$out[ (string) $key ] = $ver;
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed>  $all_backups
	 * @param array<string, string> $source_names
	 * @return array<string, mixed>
	 */
	private static function build_item_record(
		string $item_key, string $type, string $title, string $slug, string $version, string $update_uri,
		string $new_version, ItemSourceManager $item_manager, VersionLock $version_lock, array $all_backups, array $source_names
	): array {
		$cfg     = $item_manager->get( $item_key );
		$mode    = (string) ( $cfg['mode'] ?? ItemSourceManager::MODE_DEFAULT );
		$current = 'default';
		if ( ItemSourceManager::MODE_DISABLED === $mode ) {
			$current = 'disabled';
		} elseif ( ItemSourceManager::MODE_CUSTOM === $mode && ! empty( $cfg['source_ids'] ) && is_array( $cfg['source_ids'] ) ) {
			$keys    = array_keys( $cfg['source_ids'] );
			$current = (string) reset( $keys );
		}

		$lock_info = $version_lock->get( $item_key );
		$locked    = is_array( $lock_info ) && ! empty( $lock_info );
		$backups   = isset( $all_backups[ $item_key ] ) && is_array( $all_backups[ $item_key ] ) ? $all_backups[ $item_key ] : [];

		// 解析真实更新来源标签与归属桶.
		$wl             = ! empty( SuiteIntegration::display()['whitelabel'] );
		$uri_host       = '' !== $update_uri ? strtolower( (string) wp_parse_url( $update_uri, PHP_URL_HOST ) ) : '';
		$is_wenpai_uri  = '' !== $uri_host && ( false !== strpos( $uri_host, 'wenpai.net' ) || false !== strpos( $uri_host, 'wenpai.org' ) || false !== strpos( $uri_host, 'wpcy.com' ) );
		$default_bucket = $is_wenpai_uri ? 'wenpai' : ( '' !== $uri_host && false === strpos( $uri_host, 'wordpress.org' ) ? 'custom' : 'wporg' );
		if ( 'disabled' === $current ) {
			$bucket = 'paused';
			$label  = __( '已暂停检查', 'wpbridge' );
		} elseif ( 0 === strpos( $current, 'vendor_' ) ) {
			$bucket = 'vendor';
			$label  = $source_names[ $current ] ?? __( '商业商城', 'wpbridge' );
		} elseif ( 'default' !== $current ) {
			$bucket = in_array( $current, [ 'wenpai-open', 'wenpai-mirror' ], true ) ? 'wenpai' : 'custom';
			$label  = $source_names[ $current ] ?? $current;
		} elseif ( $is_wenpai_uri ) {
			$bucket = 'wenpai';
			$label  = $wl ? __( '核心更新源（声明源）', 'wpbridge' ) : __( '文派开源更新源（声明源）', 'wpbridge' );
		} elseif ( '' !== $uri_host && false === strpos( $uri_host, 'wordpress.org' ) ) {
			$bucket = 'custom';
			$label  = sprintf( /* translators: %s: host */ __( '%s（声明源）', 'wpbridge' ), $uri_host );
		} else {
			$bucket = 'wporg';
			$label  = 'WordPress.org';
		}

		return [
			'item_key'       => $item_key,
			'type'           => $type,
			'title'          => $title,
			'slug'           => $slug,
			'version'        => $version,
			'update_uri'     => $update_uri,
			'mode'           => $mode,
			'current'        => $current,
			'bucket'         => $bucket,
			'default_bucket' => $default_bucket,
			'source_label'   => $label,
			'locked'         => $locked,
			'lock_info'      => $lock_info,
			'backup_count'   => count( $backups ),
			'new_version'    => $new_version,
			'has_update'     => '' !== $new_version,
		];
	}
}
