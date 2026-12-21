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

$wpbridge_display  = SuiteIntegration::display();
$wpbridge_settings = new Settings();
$wpbridge_sources  = ( new SourceManager( $wpbridge_settings ) )->get_enabled_sorted();
$wpbridge_vendors  = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors  = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];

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
		'value' => (string) max( 1, count( $wpbridge_sources ) + count( $wpbridge_vendors ) ),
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

\Wenpai_Admin_UI::help_page(
	[
		'slug'        => 'wpbridge',
		'whitelabel'  => ! empty( $wpbridge_display['whitelabel'] ),
		'quick_links' => [
			[
				'icon'     => 'info',
				'title'    => __( '使用文档', 'wpbridge' ),
				'desc'     => __( '查看更新源协议、商城授权与命令行指南。', 'wpbridge' ),
				'href'     => $wpbridge_display['docs_url'],
				'target'   => '_blank',
				'official' => true,
			],
			[
				'icon'     => 'feedback',
				'title'    => __( '问题反馈', 'wpbridge' ),
				'desc'     => __( '提交更新链路兼容报告或功能建议。', 'wpbridge' ),
				'href'     => $wpbridge_display['feedback_url'],
				'target'   => '_blank',
				'official' => true,
			],
			[
				'icon'     => 'external',
				'title'    => __( '项目主页', 'wpbridge' ),
				'desc'     => __( '了解文派云桥更新说明与版本动态。', 'wpbridge' ),
				'href'     => $wpbridge_display['homepage_url'],
				'target'   => '_blank',
				'official' => true,
			],
		],
		'faq_title'   => __( '常见问题', 'wpbridge' ),
		'groups'      => [
			[
				'title' => __( '如何连接授权商城并获取商业扩展更新？', 'wpbridge' ),
				'icon'  => 'server',
				'open'  => true,
				'steps' => [
					[
						'title' => __( '填写购买邮箱与授权密钥', 'wpbridge' ),
						'body'  => __( '进入「更新源」页的「授权商城源」，展开对应商城并填写下单邮箱与授权密钥，验证后会自动拉取已购插件与主题目录。', 'wpbridge' ),
					],
					[
						'title' => __( '自动匹配已安装商业插件与主题', 'wpbridge' ),
						'body'  => __( '连接成功后会自动匹配站内已安装扩展并绑定更新来源；也可在「插件与主题」页点击「匹配商城产品」手动刷新。', 'wpbridge' ),
					],
				],
			],
			[
				'title' => __( '支持哪些开源镜像与自定义更新源？', 'wpbridge' ),
				'icon'  => 'cloud',
				'open'  => false,
				'steps' => [
					[
						'title' => __( '开源镜像与联邦更新源', 'wpbridge' ),
						'body'  => __( '内置文派开源更新源，并支持按需开启 FAIR、AspireCloud 与自托管 ArkPress 服务。', 'wpbridge' ),
					],
					[
						'title' => __( 'Git 仓库、标准 JSON 与 ZIP 包', 'wpbridge' ),
						'body'  => __( '支持连接 FeiCode、GitHub、GitLab、Gitee 公开或私有仓库，以及符合 WordPress 更新规范的 JSON 接口和 ZIP 地址。', 'wpbridge' ),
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
						'body'  => __( '进入「插件与主题」页，在目标扩展右侧点击「锁定版本」即可跳过升级；需要恢复更新时点击「解除锁定」。', 'wpbridge' ),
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
	]
);

if ( method_exists( '\Wenpai_Admin_UI', 'affiliated_plugins' ) ) {
	echo '<div class="wpbridge-affiliated-wrap">';
	\Wenpai_Admin_UI::affiliated_plugins(
		[
			'current_slug'    => 'wpbridge',
			'only'            => [ 'wp-china-yes', 'wpmind', 'wpsss' ],
			'synergies'       => [
				'wp-china-yes' => __( '统一管理站点加速节点、环境诊断汇总与文派通行证。', 'wpbridge' ),
				'wpmind'       => __( '统一管理站点模型通道与智能写作辅助。', 'wpbridge' ),
				'wpsss'        => __( '将媒体库附件自动同步至对象存储与加速域名。', 'wpbridge' ),
			],
			'show_all_drawer' => false,
			'show_partners'   => false,
			'whitelabel'      => ! empty( $wpbridge_display['whitelabel'] ),
		]
	);
	echo '</div>';
}
