<?php
/**
 * 帮助与支持视图（基于 Wenpai_Admin_UI::help_page()）
 *
 * @package WPBridge
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;

$display  = SuiteIntegration::display();
$snapshot = SuiteIntegration::collect_channel_snapshot();

$quick_links = [
	[
		'icon'  => 'cloud',
		'title' => __( '管理更新源', 'wpbridge' ),
		'desc'  => __( '添加私有仓库、自定义 JSON/ZIP 或供应商源', 'wpbridge' ),
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'subtab' => 'sources' ] ),
	],
];

if ( '' !== $display['docs_url'] ) {
	$quick_links[] = [
		'icon'     => 'book',
		'title'    => __( '使用文档', 'wpbridge' ),
		'desc'     => __( '更新源格式规范、Bridge API 与排障指南', 'wpbridge' ),
		'href'     => $display['docs_url'],
		'target'   => '_blank',
		'official' => true,
	];
}

if ( '' !== $display['feedback_url'] ) {
	$quick_links[] = [
		'icon'     => 'feedback',
		'title'    => __( '问题反馈', 'wpbridge' ),
		'desc'     => __( '提交使用问题或更新源适配需求', 'wpbridge' ),
		'href'     => $display['feedback_url'],
		'target'   => '_blank',
		'official' => true,
	];
}

$groups = [
	[
		'title' => __( '更新源与供应商连接', 'wpbridge' ),
		'icon'  => 'cloud',
		'open'  => true,
		'steps' => [
			[
				'title' => __( '文派云桥支持哪些类型的更新源？', 'wpbridge' ),
				'body'  => __( '支持 GitHub、GitLab、Gitee、菲码源库（feiCode）的 Release，以及标准 JSON API、直接 ZIP 包、PUC Server 与其他站点的 Bridge API。', 'wpbridge' ),
			],
			[
				'title' => __( '文派核心更新通道（updates.wenpai.net）可以关闭吗？', 'wpbridge' ),
				'body'  => __( '核心更新通道用于保障插件自身与官方生态包的安全校验与更新，属于核心内置服务，支持按需调整缓存时长或接入企业私有镜像。', 'wpbridge' ),
			],
			[
				'title' => __( '连接商业供应商后如何接管已安装插件的更新？', 'wpbridge' ),
				'body'  => __( '在「供应商」页激活对应商城后，于下方「可用插件」列表中开启目标插件的「接管更新」开关，即可优先从供应商获取正版更新包。', 'wpbridge' ),
			],
		],
	],
	[
		'title' => __( '版本锁定、回滚与多站分发', 'wpbridge' ),
		'icon'  => 'shield-check',
		'open'  => false,
		'steps' => [
			[
				'title' => __( '如何防止某个插件被意外升级？', 'wpbridge' ),
				'body'  => __( '进入「更新管理 → 插件」，展开目标插件行并选择「锁定当前版本」，锁定后 WordPress 更新列表将忽略该插件的新版本推送。', 'wpbridge' ),
			],
			[
				'title' => __( '多站点如何通过 Bridge API 共享更新？', 'wpbridge' ),
				'body'  => __( '在主站开启 Bridge API 并生成 API Key，然后在子站通过「供应商 → Bridge API」或「更新管理 → 更新源」添加主站端点与密钥即可。', 'wpbridge' ),
			],
		],
	],
	[
		'title' => __( '故障排查与安全校验', 'wpbridge' ),
		'icon'  => 'tools',
		'open'  => false,
		'steps' => [
			[
				'title' => __( '添加了更新源但后台仍看不到新版本怎么办？', 'wpbridge' ),
				'body'  => __( '点击页面右上角「清除缓存」刷新更新缓存，或前往「诊断工具」测试对应更新源连通性与响应状态。', 'wpbridge' ),
			],
			[
				'title' => __( '访问令牌和 API Key 如何存储？', 'wpbridge' ),
				'body'  => __( '所有更新源访问令牌与连接密钥均在本地加密保存，导出诊断信息或不含密钥的配置包时会自动剔除敏感凭据。', 'wpbridge' ),
			],
		],
	],
];

$wp_version    = (string) get_bloginfo( 'version' );
$product_label = $display['whitelabel'] ? $display['brand'] : $display['plugin_name'];
$sources_text  = sprintf(
	/* translators: 1: enabled source count, 2: total source count */
	__( '%1$d / %2$d 个已启用', 'wpbridge' ),
	$snapshot['enabled_sources'],
	$snapshot['total_sources']
);

$copy_lines = [
	sprintf( '%s: %s', $product_label, $snapshot['version'] ),
	sprintf( 'WordPress: %s', $wp_version ),
	sprintf( 'PHP: %s', PHP_VERSION ),
	sprintf( 'Sources: %d/%d enabled', $snapshot['enabled_sources'], $snapshot['total_sources'] ),
	sprintf( 'Vendors: %d connected', $snapshot['vendor_count'] ),
	sprintf( 'Core Channel: %s', $snapshot['core_channel'] ),
];

if ( class_exists( '\\Wenpai_Admin_UI', false ) ) {
	\Wenpai_Admin_UI::help_page(
		[
			'slug'        => 'wpbridge',
			'whitelabel'  => $display['whitelabel'],
			'quick_links' => $quick_links,
			'groups'      => $groups,
			'diagnostics' => [
				'title'     => __( '环境与支持信息', 'wpbridge' ),
				'meta'      => sprintf( '%1$s %2$s · PHP %3$s', $product_label, $snapshot['version'], PHP_VERSION ),
				'items'     => [
					[
						'label' => __( '当前版本', 'wpbridge' ),
						'value' => $snapshot['version'],
					],
					[
						'label' => __( 'WordPress / PHP', 'wpbridge' ),
						'value' => sprintf( 'WordPress %1$s · PHP %2$s', $wp_version, PHP_VERSION ),
					],
					[
						'label' => __( '更新源状态', 'wpbridge' ),
						'value' => $sources_text,
					],
					[
						'label' => __( '核心更新通道', 'wpbridge' ),
						'value' => $snapshot['core_channel'],
					],
				],
				'copy_text' => implode( "\n", $copy_lines ),
				'note'      => __( '提交支持工单时可一键复制附带，不含任何密钥或令牌。', 'wpbridge' ),
			],
		]
	);
}
