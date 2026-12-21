<?php
/**
 * 概览页模板（4 核心指标 + 已连接更新源状态 + 核心更新与安全摘要）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Core\Settings;
use WPBridge\Core\VersionLock;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_enabled_list   = $wpbridge_source_manager->get_enabled_sorted();
$wpbridge_vendors        = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors        = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];

// 核心必选的文派开源更新源始终参与更新通道.
$wpbridge_has_core = false;
foreach ( $wpbridge_enabled_list as $wpbridge_item ) {
	if ( 'wenpai-open' === $wpbridge_item->id ) {
		$wpbridge_has_core = true;
		break;
	}
}
if ( ! $wpbridge_has_core ) {
	array_unshift( $wpbridge_enabled_list, SourceModel::from_array( PresetSources::WENPAI_OPEN ) );
}

$wpbridge_active_vendor_count = 0;
$wpbridge_authorized_products = 0;
foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
	if ( ! is_array( $wpbridge_vcfg ) || empty( $wpbridge_vcfg['enabled'] ) ) {
		continue;
	}
	++$wpbridge_active_vendor_count;
	$wpbridge_authorized_products += max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) );
}

if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$wpbridge_plugin_count = count( get_plugins() );
$wpbridge_theme_count  = count( wp_get_themes() );
$wpbridge_total_items  = $wpbridge_plugin_count + $wpbridge_theme_count;

$wpbridge_active_sources_total = count( $wpbridge_enabled_list ) + $wpbridge_active_vendor_count;
$wpbridge_sig_on               = (bool) $wpbridge_settings->get( 'signature_verification', true );
$wpbridge_backup_on            = (bool) $wpbridge_settings->get( 'backup_enabled', true );
$wpbridge_lock_count           = count( VersionLock::get_instance()->get_all() );

$wpbridge_head_actions = \Wenpai_Admin_UI::button_html(
	[
		'label'   => __( '清除缓存', 'wpbridge' ),
		'variant' => 'secondary',
		'attrs'   => [ 'data-wpbridge-action' => 'clear-cache' ],
	]
) . \Wenpai_Admin_UI::button_html(
	[
		'label'   => __( '检查更新', 'wpbridge' ),
		'variant' => 'primary',
		'attrs'   => [ 'data-wpbridge-action' => 'check-updates' ],
	]
);

$wpbridge_lede = sprintf(
	/* translators: 1: active source count, 2: managed plugin and theme count */
	__( '已启用 %1$d 个更新源 · 共 %2$d 款扩展', 'wpbridge' ),
	$wpbridge_active_sources_total,
	$wpbridge_total_items
);

\Wenpai_Admin_Shell::page_head(
	__( '概览', 'wpbridge' ),
	$wpbridge_lede,
	$wpbridge_head_actions
);
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_UI::card_open( [ 'tight' => true ] );
	\Wenpai_Admin_UI::statbar(
		[
			'items' => [
				[
					'label' => __( '活跃更新源', 'wpbridge' ),
					'value' => (string) $wpbridge_active_sources_total,
					'desc'  => sprintf(
						/* translators: 1: open/custom source count, 2: connected mall count */
						__( '%1$d 个开源与自定义 · %2$d 个商城', 'wpbridge' ),
						count( $wpbridge_enabled_list ),
						$wpbridge_active_vendor_count
					),
				],
				[
					'label' => __( '已授权产品', 'wpbridge' ),
					'value' => (string) $wpbridge_authorized_products,
					'desc'  => $wpbridge_active_vendor_count > 0
						? __( '来自已连接授权商城', 'wpbridge' )
						: __( '可在更新源页连接商城', 'wpbridge' ),
				],
				[
					'label' => __( '插件与主题', 'wpbridge' ),
					'value' => (string) $wpbridge_total_items,
					'desc'  => sprintf(
						/* translators: 1: plugin count, 2: theme count */
						__( '%1$d 款插件 · %2$d 款主题', 'wpbridge' ),
						$wpbridge_plugin_count,
						$wpbridge_theme_count
					),
				],
				[
					'label' => __( '通道状态', 'wpbridge' ),
					'value' => __( '正常', 'wpbridge' ),
					'desc'  => $wpbridge_sig_on ? __( '签名校验已开启', 'wpbridge' ) : __( '签名校验未开启', 'wpbridge' ),
				],
			],
		]
	);
	\Wenpai_Admin_UI::card_close();

	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '已连接更新源状态', 'wpbridge' ),
			'icon'              => 'cloud',
			'tip'               => __( '已启用的更新源会按优先级参与对应插件与主题的版本检测和安装包下载。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '管理更新源', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'tab' => 'sources' ] ),
					'variant' => 'ghost',
					'size'    => 'sm',
				]
			),
		]
	);

	$wpbridge_type_labels = SourceType::get_labels();
	foreach ( $wpbridge_enabled_list as $wpbridge_src ) {
		$wpbridge_is_core = 'wenpai-open' === $wpbridge_src->id;
		$wpbridge_tlabel  = $wpbridge_type_labels[ $wpbridge_src->type ] ?? $wpbridge_src->type;
		$wpbridge_host    = (string) wp_parse_url( (string) $wpbridge_src->api_url, PHP_URL_HOST );
		$wpbridge_desc    = $wpbridge_is_core
			? 'updates.wenpai.net'
			: ( '' !== $wpbridge_host ? $wpbridge_host : $wpbridge_tlabel );
		\Wenpai_Admin_UI::row(
			[
				'icon' => $wpbridge_is_core ? 'shield-check' : 'cloud',
				'title' => $wpbridge_src->name,
				'tip'  => $wpbridge_is_core
					? __( '文派开源生态官方更新通道，为文派系列插件提供安全版本推送。', 'wpbridge' )
					: sprintf( /* translators: %s: source type label */ __( '协议类型：%s', 'wpbridge' ), $wpbridge_tlabel ),
				'meta' => $wpbridge_desc,
				'pill' => [
					'text'  => $wpbridge_is_core ? __( '核心必选', 'wpbridge' ) : __( '已启用', 'wpbridge' ),
					'state' => 'ok',
				],
			]
		);
	}

	$wpbridge_presets = PresetRegistry::get_presets();
	foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
		if ( ! is_array( $wpbridge_vcfg ) ) {
			continue;
		}
		$wpbridge_vname    = (string) ( $wpbridge_vcfg['name'] ?? ( $wpbridge_presets[ $wpbridge_vid ]['name'] ?? $wpbridge_vid ) );
		$wpbridge_venabled = ! empty( $wpbridge_vcfg['enabled'] );
		$wpbridge_pcount   = max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) );
		\Wenpai_Admin_UI::row(
			[
				'icon' => 'server',
				'title' => $wpbridge_vname,
				'meta' => sprintf( /* translators: %d: authorized product count */ __( '已授权 %d 款', 'wpbridge' ), $wpbridge_pcount ),
				'pill' => [
					'text'  => $wpbridge_venabled ? __( '已连接', 'wpbridge' ) : __( '已暂停', 'wpbridge' ),
					'state' => $wpbridge_venabled ? 'ok' : 'mute',
				],
			]
		);
	}

	\Wenpai_Admin_UI::card_close();

	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '核心更新与安全摘要', 'wpbridge' ),
			'icon'              => 'shield-check',
			'head_control_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '调整设置', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'tab' => 'settings' ] ),
					'variant' => 'ghost',
					'size'    => 'sm',
				]
			),
		]
	);

	\Wenpai_Admin_UI::row(
		[
			'icon'  => 'wpcy',
			'title' => __( '文派核心更新通道', 'wpbridge' ),
			'tip'   => __( '文派开源生态必选通道（updates.wenpai.net），保障插件自身与核心组件持续获得安全修复。', 'wpbridge' ),
			'pill'  => [
				'text'  => __( '核心必选', 'wpbridge' ),
				'state' => 'ok',
			],
		]
	);

	\Wenpai_Admin_UI::row(
		[
			'icon'  => 'shield-check',
			'title' => __( '安装包签名校验', 'wpbridge' ),
			'tip'   => __( '下载更新包后自动核验摘要与发布签名，拦截未签名或被篡改的安装包。', 'wpbridge' ),
			'pill'  => [
				'text'  => $wpbridge_sig_on ? __( '已开启', 'wpbridge' ) : __( '未开启', 'wpbridge' ),
				'state' => $wpbridge_sig_on ? 'ok' : 'warn',
			],
		]
	);

	\Wenpai_Admin_UI::row(
		[
			'icon'  => 'download',
			'title' => __( '升级前自动备份', 'wpbridge' ),
			'tip'   => __( '执行插件或主题升级前自动归档旧版本目录，便于出现兼容问题时回退。', 'wpbridge' ),
			'meta'  => $wpbridge_lock_count > 0
				? sprintf( /* translators: %d: locked item count */ __( '%d 项已锁定', 'wpbridge' ), $wpbridge_lock_count )
				: '',
			'pill'  => [
				'text'  => $wpbridge_backup_on ? __( '已开启', 'wpbridge' ) : __( '未开启', 'wpbridge' ),
				'state' => $wpbridge_backup_on ? 'ok' : 'mute',
			],
		]
	);

	\Wenpai_Admin_UI::card_close();
	?>
</div>
