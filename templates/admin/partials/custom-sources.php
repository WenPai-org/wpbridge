<?php
/**
 * 自定义更新源折叠分区模板（支持 GitHub / GitLab / Gitee / JSON / BridgeServer 增删改测）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\ViewData;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var SourceModel[] $wpbridge_custom_sources */
/** @var bool $wpbridge_wl */

$wpbridge_custom_panel_html = '';
if ( empty( $wpbridge_custom_sources ) ) {
	$wpbridge_custom_panel_html = \Wenpai_Admin_UI::empty_state_html(
		[
			'icon' => 'link',
			'text' => __( '当前尚未配置自定义更新源，可按需添加 GitHub、GitLab、Gitee、JSON 或 BridgeServer 更新源。', 'wpbridge' ),
		]
	);
} else {
	foreach ( $wpbridge_custom_sources as $wpbridge_cs ) {
		$wpbridge_cs_id   = (string) $wpbridge_cs->id;
		$wpbridge_cs_host = (string) wp_parse_url( (string) $wpbridge_cs->api_url, PHP_URL_HOST );
		$wpbridge_cs_type = $wpbridge_wl && SourceType::WENPAI_GIT === $wpbridge_cs->type
			? __( '私有 Git 仓库', 'wpbridge' )
			: SourceType::get_label( (string) $wpbridge_cs->type );
		$wpbridge_cs_meta = ViewData::source_health_label( $wpbridge_cs_id, '' !== $wpbridge_cs_host ? $wpbridge_cs_host : (string) $wpbridge_cs->api_url );
		$wpbridge_cs_sw   = str_replace(
			'class="wenpai-switch__input"',
			'class="wenpai-switch__input" data-wpbridge-action="toggle-source" data-wpbridge-source-id="' . esc_attr( $wpbridge_cs_id ) . '"',
			\Wenpai_Admin_Settings::switch_html(
				[
					'id'      => 'wpbridge-src-sw-' . sanitize_html_class( $wpbridge_cs_id ),
					'checked' => ! empty( $wpbridge_cs->enabled ),
					'label'   => (string) $wpbridge_cs->name,
				]
			)
		);
		$wpbridge_cs_tip  = trim( $wpbridge_cs_type . ( '' !== $wpbridge_cs->slug ? ' · ' . (string) $wpbridge_cs->slug : '' ) );
		$wpbridge_cs_ctl  = '<span class="wenpai-row wenpai-row--tight">'
			. '<span class="wpbridge-row-meta">' . esc_html( $wpbridge_cs_meta ) . '</span>'
			. \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '测试连接', 'wpbridge' ),
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-action'    => 'test-source',
						'data-wpbridge-source-id' => $wpbridge_cs_id,
					],
				]
			)
			. \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '编辑', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'tab' => 'sources', 'action' => 'edit', 'source' => $wpbridge_cs_id ] ),
					'variant' => 'ghost',
					'size'    => 'sm',
				]
			)
			. \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '删除', 'wpbridge' ),
					'variant' => 'danger',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-action'       => 'delete-source',
						'data-wpbridge-source-id'    => $wpbridge_cs_id,
						'data-wenpai-confirm'        => __( '确定删除该自定义更新源吗？', 'wpbridge' ),
						'data-wenpai-confirm-title'  => __( '删除自定义更新源', 'wpbridge' ),
						'data-wenpai-confirm-ok'     => __( '确认删除', 'wpbridge' ),
						'data-wenpai-confirm-danger' => '1',
					],
				]
			)
			. $wpbridge_cs_sw . '</span>';

		$wpbridge_custom_panel_html .= \Wenpai_Admin_UI::row_html(
			[
				'icon'         => 'link',
				'title'        => (string) $wpbridge_cs->name,
				'tip'          => $wpbridge_cs_tip,
				'control_html' => $wpbridge_cs_ctl,
			]
		);
	}
}

$wpbridge_custom_count = count( $wpbridge_custom_sources );
\Wenpai_Admin_UI::disclosure(
	[
		'title'        => __( '自定义更新源', 'wpbridge' ),
		'desc'         => __( '支持接入 GitHub、GitLab、Gitee、JSON 与 BridgeServer 更新源。', 'wpbridge' ),
		'meta'         => $wpbridge_custom_count > 0
			? sprintf( /* translators: %d: custom source count */ __( '已配置 %d 个', 'wpbridge' ), $wpbridge_custom_count )
			: __( '按需展开', 'wpbridge' ),
		'icon'         => 'link',
		'open'         => $wpbridge_custom_count > 0,
		'panel_html'   => $wpbridge_custom_panel_html,
		'control_html' => \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '添加自定义源', 'wpbridge' ),
				'href'    => AdminPage::page_url( [ 'tab' => 'sources', 'action' => 'add' ] ),
				'variant' => 'secondary',
				'size'    => 'sm',
			]
		),
		'attrs'        => [ 'id' => 'wpbridge-custom-sources' ],
	]
);
