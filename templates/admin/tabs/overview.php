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
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_all_sources    = $wpbridge_source_manager->get_all();
$wpbridge_enabled_list   = $wpbridge_source_manager->get_enabled_sorted();
$wpbridge_vendors        = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors        = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];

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
		'label'   => __( '立即检查更新', 'wpbridge' ),
		'variant' => 'primary',
		'attrs'   => [ 'data-wpbridge-action' => 'check-updates' ],
	]
);

\Wenpai_Admin_Shell::page_head(
	__( '概览', 'wpbridge' ),
	__( '集中查看当前站点的更新通道运行状态、授权商业产品与本地安全校验策略。', 'wpbridge' ),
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
						__( '%1$d 个开源与自定义源 · %2$d 个授权商城', 'wpbridge' ),
						count( $wpbridge_enabled_list ),
						$wpbridge_active_vendor_count
					),
				],
				[
					'label' => __( '已授权商业产品', 'wpbridge' ),
					'value' => (string) $wpbridge_authorized_products,
					'desc'  => $wpbridge_active_vendor_count > 0
						? __( '来自已连接商业商城授权目录', 'wpbridge' )
						: __( '前往更新源页连接授权商城', 'wpbridge' ),
				],
				[
					'label' => __( '受管插件与主题', 'wpbridge' ),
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
					'value' => $wpbridge_active_sources_total > 0 ? __( '运行正常', 'wpbridge' ) : __( '待配置', 'wpbridge' ),
					'desc'  => $wpbridge_sig_on ? __( '安装包签名校验已启用', 'wpbridge' ) : __( '建议开启安装包签名校验', 'wpbridge' ),
				],
			],
		]
	);
	\Wenpai_Admin_UI::card_close();

	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '已连接更新源状态', 'wpbridge' ),
			'icon'              => 'cloud',
			'sub'               => __( '展示当前参与更新分发路由的开源镜像、自定义仓库与授权商城连接。', 'wpbridge' ),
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
		\Wenpai_Admin_UI::row(
			[
				'icon'        => $wpbridge_is_core ? 'shield-check' : 'cloud',
				'title'       => $wpbridge_src->name,
				'desc'        => $wpbridge_tlabel . ( '' !== $wpbridge_src->api_url ? ' · ' . $wpbridge_src->api_url : '' ),
				'desc_is_url' => true,
				'pill'        => [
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
		$wpbridge_vurl     = (string) ( $wpbridge_vcfg['api_url'] ?? '' );
		$wpbridge_venabled = ! empty( $wpbridge_vcfg['enabled'] );
		$wpbridge_pcount   = max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) );
		\Wenpai_Admin_UI::row(
			[
				'icon'        => 'server',
				'title'       => $wpbridge_vname,
				'desc'        => sprintf(
					/* translators: 1: product count, 2: mall URL */
					__( '已授权 %1$d 款产品 · %2$s', 'wpbridge' ),
					$wpbridge_pcount,
					$wpbridge_vurl
				),
				'desc_is_url' => true,
				'pill'        => [
					'text'  => $wpbridge_venabled ? __( '授权已连接', 'wpbridge' ) : __( '已暂停', 'wpbridge' ),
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
			'sub'               => __( '文派核心更新通道、数字签名校验与更新前本地快照备份状态。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '安全策略设置', 'wpbridge' ),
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
			'title' => __( '文派核心更新通道（wpbridge_updates）', 'wpbridge' ),
			'desc'  => __( '基础生态必选通道，提供插件自身及文派开源套件安全更新元数据（https://updates.wenpai.net）。', 'wpbridge' ),
			'pill'  => [
				'text'  => __( '核心常驻', 'wpbridge' ),
				'state' => 'ok',
			],
		]
	);

	\Wenpai_Admin_UI::row(
		[
			'icon'  => 'shield-check',
			'title' => __( '安装包完整性与数字签名校验', 'wpbridge' ),
			'desc'  => __( '下载更新包后自动核验 SHA-256 摘要与发布签名，阻断未签名或摘要不匹配的安装包。', 'wpbridge' ),
			'pill'  => [
				'text'  => $wpbridge_sig_on ? __( '已开启', 'wpbridge' ) : __( '已关闭', 'wpbridge' ),
				'state' => $wpbridge_sig_on ? 'ok' : 'warn',
			],
		]
	);

	\Wenpai_Admin_UI::row(
		[
			'icon'  => 'download',
			'title' => __( '升级前本地自动备份与版本锁定', 'wpbridge' ),
			'desc'  => sprintf(
				/* translators: %d: number of version-locked plugins or themes */
				__( '更新升级前自动归档旧版本目录，当前共有 %d 项扩展处于版本锁定保护状态。', 'wpbridge' ),
				$wpbridge_lock_count
			),
			'pill'  => [
				'text'  => $wpbridge_backup_on ? __( '自动备份开启', 'wpbridge' ) : __( '自动备份关闭', 'wpbridge' ),
				'state' => $wpbridge_backup_on ? 'ok' : 'mute',
			],
		]
	);

	\Wenpai_Admin_UI::card_close();
	?>
</div>
