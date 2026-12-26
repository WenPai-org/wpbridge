<?php
/**
 * 帮助页模板（快捷入口 + 常见问题 + 环境信息汇总 + 文派联属插件）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\SuiteIntegration;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_display         = SuiteIntegration::display();
$wpbridge_settings        = new Settings();
$wpbridge_sources         = ( new SourceManager( $wpbridge_settings ) )->get_enabled_sorted();
$wpbridge_vendors         = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors         = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];
$wpbridge_enabled_vendors = array_filter(
	$wpbridge_vendors,
	static fn( $vendor ): bool => is_array( $vendor ) && ! empty( $vendor['enabled'] )
);

$wpbridge_diag_items = [
	[
		'label' => __( '当前版本', 'wpbridge' ),
		'value' => WPBRIDGE_VERSION,
	],
	[
		'label' => __( 'WordPress / PHP', 'wpbridge' ),
		'value' => 'WP ' . get_bloginfo( 'version' ) . ' / PHP ' . PHP_VERSION,
	],
	[
		'label' => __( '活跃更新源', 'wpbridge' ),
		'value' => (string) max( 1, count( $wpbridge_sources ) + count( $wpbridge_enabled_vendors ) ),
	],
	[
		'label' => __( '签名校验', 'wpbridge' ),
		'value' => $wpbridge_settings->get( 'signature_verification', true ) ? __( '已开启', 'wpbridge' ) : __( '未开启', 'wpbridge' ),
	],
];

$wpbridge_copy_lines = [];
foreach ( $wpbridge_diag_items as $wpbridge_ditem ) {
	$wpbridge_copy_lines[] = $wpbridge_ditem['label'] . ': ' . $wpbridge_ditem['value'];
}

\Wenpai_Admin_Shell::page_head( __( '帮助与支持', 'wpbridge' ) );

$wpbridge_wl          = ! empty( $wpbridge_display['whitelabel'] );
$wpbridge_quick_links = [];
if ( '' !== $wpbridge_display['docs_url'] ) {
	$wpbridge_quick_links[] = [
		'icon'     => 'info',
		'title'    => __( '使用文档', 'wpbridge' ),
		'desc'     => __( '查看更新源协议、商城授权与命令行指南。', 'wpbridge' ),
		'href'     => $wpbridge_display['docs_url'],
		'target'   => '_blank',
		'official' => ! $wpbridge_wl,
	];
}
if ( '' !== $wpbridge_display['feedback_url'] ) {
	$wpbridge_quick_links[] = [
		'icon'     => 'feedback',
		'title'    => __( '问题反馈', 'wpbridge' ),
		'desc'     => __( '提交更新链路兼容报告或功能建议。', 'wpbridge' ),
		'href'     => $wpbridge_display['feedback_url'],
		'target'   => '_blank',
		'official' => ! $wpbridge_wl,
	];
}
if ( '' !== $wpbridge_display['homepage_url'] ) {
	$wpbridge_quick_links[] = [
		'icon'     => 'external',
		'title'    => __( '项目主页', 'wpbridge' ),
		'desc'     => $wpbridge_wl
			? __( '了解当前插件更新说明与版本动态。', 'wpbridge' )
			: __( '了解文派云桥更新说明与版本动态。', 'wpbridge' ), // wenpai-lint-disable-line copy-hard-bans
		'href'     => $wpbridge_display['homepage_url'],
		'target'   => '_blank',
		'official' => ! $wpbridge_wl,
	];
}

\Wenpai_Admin_UI::help_page(
	[
		'slug'        => 'wpbridge',
		'whitelabel'  => $wpbridge_wl,
		'quick_links' => $wpbridge_quick_links,
		'faq_title'   => __( '常见问题', 'wpbridge' ),
		'groups'      => [
			[
				'title' => __( '如何连接商业商城并获取商业扩展更新？', 'wpbridge' ),
				'icon'  => 'server',
				'open'  => true,
				'steps' => [
					[
						'title' => __( '填写购买邮箱与授权密钥', 'wpbridge' ),
						'body'  => __( '进入「更新源」页的「授权商业商城」，展开对应商城并填写下单邮箱与授权密钥，验证后会自动拉取已购插件与主题目录。', 'wpbridge' ),
					],
					[
						'title' => __( '自动匹配已安装商业插件与主题', 'wpbridge' ),
						'body'  => __( '连接成功后会自动匹配站内已安装扩展并绑定更新来源；也可在「插件与主题」页点击「匹配商城产品」手动刷新。', 'wpbridge' ),
					],
				],
			],
			[
				'title' => __( '开源更新源与 FAIR 联邦源有什么关系？', 'wpbridge' ),
				'icon'  => 'cloud',
				'open'  => false,
				'steps' => [
					[
						'title' => $wpbridge_wl
							? __( '核心更新源为主通道', 'wpbridge' )
							: __( '文派开源更新源为核心主通道', 'wpbridge' ),
						'body'  => $wpbridge_wl
							? __( '安装后默认接入核心更新通道，自动为已支持插件提供稳定更新与数字签名校验。', 'wpbridge' )
							: __( '安装后默认接入 updates.wenpai.net，自动为文派生态插件提供国内加速更新与数字签名校验。', 'wpbridge' ),
					],
					[
						'title' => $wpbridge_wl
							? __( '按需启用 FAIR 联邦源', 'wpbridge' )
							: __( '启用文派叶子后解锁 FAIR 联邦源', 'wpbridge' ),
						'body'  => $wpbridge_wl
							? __( 'FAIR 联邦源（含 AspireCloud）接管官方库备用路由，可在满足前置网络加速环境后按需开启。', 'wpbridge' )
							: __( 'FAIR 联邦源（含 AspireCloud）接管官方库备用路由，为避免未配置国内镜像的站点直连海外节点造成冲突，需安装并启用文派叶子后方可开启。', 'wpbridge' ),
					],
				],
			],
			[
				'title' => __( '如何固定某个插件或主题的版本？', 'wpbridge' ),
				'icon'  => 'shield-check',
				'open'  => false,
				'steps' => [
					[
						'title' => __( '在扩展列表中锁定当前版本', 'wpbridge' ),
						'body'  => __( '进入「插件与主题」页，点击目标扩展右侧的「管理」即可锁定当前版本跳过升级，或随时回退升级前自动快照。', 'wpbridge' ),
					],
				],
			],
		],
		'diagnostics' => [
			'title'     => __( '环境与支持信息', 'wpbridge' ),
			'meta'      => __( '提交支持工单时可复制附带，不含密钥。', 'wpbridge' ),
			'icon'      => 'info',
			'items'     => $wpbridge_diag_items,
			'copy_text' => implode( "\n", $wpbridge_copy_lines ),
		],
		'telemetry_opt_in' => class_exists( '\WPBridge\Core\Telemetry' ) ? \WPBridge\Core\Telemetry::help_page_config( $wpbridge_display ) : null,
	]
);

if ( ! $wpbridge_wl && method_exists( '\Wenpai_Admin_UI', 'affiliated_plugins' ) ) {
	echo '<div class="wpbridge-affiliated-wrap" id="wpbridge-affiliated-synergy">';
	\Wenpai_Admin_UI::affiliated_plugins(
		[
			'current_slug'    => 'wpbridge',
			'only'            => [ 'wp-china-yes', 'wpbee' ],
			'synergies'       => [
				'wp-china-yes' => __( '共享文派生态中枢、菜单收纳、白标配置，并解锁 FAIR 联邦备用源。', 'wpbridge' ),
				'wpbee'        => __( '多站点远程巡检时同步读取云桥的版本锁定状态、更新源健康度与回退快照。', 'wpbridge' ),
			],
			'show_all_drawer' => false,
			'show_partners'   => false,
			'whitelabel'      => ! empty( $wpbridge_display['whitelabel'] ),
		]
	);
	echo '</div>';
}
