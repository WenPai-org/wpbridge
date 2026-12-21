<?php
/**
 * 帮助页模板（快捷入口 + 常见问题 + 环境信息汇总 + 文派套件关联插件）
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
		'label' => __( '插件版本', 'wpbridge' ),
		'value' => WPBRIDGE_VERSION,
	],
	[
		'label' => __( 'WordPress 版本', 'wpbridge' ),
		'value' => get_bloginfo( 'version' ),
	],
	[
		'label' => __( 'PHP 版本', 'wpbridge' ),
		'value' => PHP_VERSION,
	],
	[
		'label' => __( '活跃更新源', 'wpbridge' ),
		'value' => (string) ( count( $wpbridge_sources ) + count( $wpbridge_vendors ) ),
	],
	[
		'label' => __( '签名校验', 'wpbridge' ),
		'value' => $wpbridge_settings->get( 'signature_verification', true ) ? __( '已启用', 'wpbridge' ) : __( '已停用', 'wpbridge' ),
	],
];

$wpbridge_copy_lines = [];
foreach ( $wpbridge_diag_items as $wpbridge_ditem ) {
	$wpbridge_copy_lines[] = $wpbridge_ditem['label'] . ': ' . $wpbridge_ditem['value'];
}

\Wenpai_Admin_Shell::page_head(
	__( '帮助与支持', 'wpbridge' ),
	__( '了解更新源连接协议、商业商城授权激活流程与常见问题排查指南。', 'wpbridge' )
);

\Wenpai_Admin_UI::help_page(
	[
		'slug'        => 'wpbridge',
		'whitelabel'  => ! empty( $wpbridge_display['whitelabel'] ),
		'quick_links' => [
			[
				'icon'     => 'info',
				'title'    => __( '使用文档', 'wpbridge' ),
				'desc'     => __( '查看更新源协议说明、商城连接与命令行管理指南。', 'wpbridge' ),
				'href'     => $wpbridge_display['docs_url'],
				'target'   => '_blank',
				'official' => true,
			],
			[
				'icon'     => 'feedback',
				'title'    => __( '问题反馈', 'wpbridge' ),
				'desc'     => __( '提交连接兼容性报告、功能建议与错误日志反馈。', 'wpbridge' ),
				'href'     => $wpbridge_display['feedback_url'],
				'target'   => '_blank',
				'official' => true,
			],
			[
				'icon'     => 'external',
				'title'    => __( '项目主页', 'wpbridge' ),
				'desc'     => __( '访问文派云桥发布说明与开源生态动态。', 'wpbridge' ),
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
						'body'  => __( '前往「更新源」标签页的「授权商城源」区域，展开对应商城并填写下单邮箱与 API License Key，保存后会自动拉取已购插件与主题目录。', 'wpbridge' ),
					],
					[
						'title' => __( '自动匹配已安装商业插件与主题', 'wpbridge' ),
						'body'  => __( '连接成功后系统会扫描站点已安装扩展并自动绑定归属源；也可在「插件与主题」页点击「重新匹配商城产品」手动刷新。', 'wpbridge' ),
					],
				],
			],
			[
				'title' => __( '支持哪些开源镜像与自托管自定义更新源协议？', 'wpbridge' ),
				'icon'  => 'cloud',
				'open'  => false,
				'steps' => [
					[
						'title' => __( '开源镜像与联邦包管理源', 'wpbridge' ),
						'body'  => __( '内置文派开源更新源（核心常驻），并支持按需开启 FAIR Package Manager、AspireCloud 与自托管 ArkPress 服务。', 'wpbridge' ),
					],
					[
						'title' => __( 'Git 仓库、JSON 元数据与直链 ZIP', 'wpbridge' ),
						'body'  => __( '支持连接 FeiCode、GitHub、GitLab、Gitee 公开或私有仓库，以及遵循 WordPress 更新元数据规范的标准 JSON 接口和 ZIP 发布包地址。', 'wpbridge' ),
					],
				],
			],
			[
				'title' => __( '如何固定某个插件或主题的版本，避免误升级？', 'wpbridge' ),
				'icon'  => 'shield-check',
				'open'  => false,
				'steps' => [
					[
						'title' => __( '在插件与主题列表中一键锁定版本', 'wpbridge' ),
						'body'  => __( '进入「插件与主题」页面，在目标扩展操作列点击「锁定版本」，即可冻结当前已安装版本；需要升级时随时点击「解除锁定」即可恢复更新检查。', 'wpbridge' ),
					],
				],
			],
		],
		'diagnostics' => [
			'title'     => __( '环境与支持信息', 'wpbridge' ),
			'meta'      => __( '提交反馈时可一键复制', 'wpbridge' ),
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
				'wp-china-yes' => __( '文派生态枢纽，统一管理站点加速节点、环境诊断与通行证连接。', 'wpbridge' ),
				'wpmind'       => __( '多模型智能写作、多语翻译与站点内容辅助工具。', 'wpbridge' ),
				'wpsss'        => __( '将媒体库静态附件自动同步分发至云端存储与加速节点。', 'wpbridge' ),
			],
			'show_all_drawer' => false,
			'show_partners'   => false,
			'whitelabel'      => ! empty( $wpbridge_display['whitelabel'] ),
		]
	);
	echo '</div>';
}
