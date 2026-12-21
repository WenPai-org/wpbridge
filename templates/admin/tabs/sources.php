<?php
/**
 * 更新源页模板（官方品牌标商业商城 + 合并 FAIR 联邦源 + 有条件开放的自定义源）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\ViewData;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_stored_sources = $wpbridge_source_manager->get_all();
$wpbridge_vendors        = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors        = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];
$wpbridge_mall_presets   = PresetRegistry::get_presets();
$wpbridge_type_labels    = SourceType::get_labels();
$wpbridge_custom_open    = AdminPage::can_manage_custom_sources( $wpbridge_settings );

$wpbridge_installed_slugs = [];
$wpbridge_installed_data  = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
foreach ( $wpbridge_installed_data['all'] as $wpbridge_it ) {
	$wpbridge_installed_slugs[ (string) $wpbridge_it['slug'] ] = true;
}
$wpbridge_vendor_catalog = ViewData::cached_vendor_products( $wpbridge_settings, $wpbridge_installed_slugs );

$wpbridge_core_src       = SourceModel::from_array( PresetSources::WENPAI_OPEN );
$wpbridge_fair_src       = SourceModel::from_array( PresetSources::FAIR );
$wpbridge_custom_sources = [];
foreach ( $wpbridge_stored_sources as $wpbridge_s ) {
	if ( $wpbridge_s->is_inline ) {
		continue;
	}
	if ( 'wenpai-open' === $wpbridge_s->id ) {
		$wpbridge_core_src = $wpbridge_s;
	} elseif ( 'fair' === $wpbridge_s->id ) {
		$wpbridge_fair_src = $wpbridge_s;
	} elseif ( 'aspirecloud' === $wpbridge_s->id && ! empty( $wpbridge_s->enabled ) && empty( $wpbridge_fair_src->enabled ) ) {
		$wpbridge_fair_src = $wpbridge_s;
	} elseif ( ! PresetSources::is_preset_id( $wpbridge_s->id ) ) {
		$wpbridge_custom_sources[] = $wpbridge_s;
	}
}

$wpbridge_mall_logos = [
	'wenpai-marketplace' => '<img class="wpbridge-mall-logo wpbridge-mall-logo--wide" src="' . esc_url( WPBRIDGE_URL . 'assets/images/wenpai-logo.svg' ) . '" alt="' . esc_attr__( '文派', 'wpbridge' ) . '" />',
	'weixiaoduo-mall'    => '<img class="wpbridge-mall-logo" src="' . esc_url( WPBRIDGE_URL . 'assets/images/weixiaoduo-logo.svg' ) . '" alt="' . esc_attr__( '薇晓朵', 'wpbridge' ) . '" />',
];

$wpbridge_mall_panels = [];
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_Shell::page_head( __( '更新源', 'wpbridge' ) );

	// 分区 1：授权商业商城（展示官方文派 / 薇晓朵 SVG 品牌标）.
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '授权商业商城', 'wpbridge' ),
			'icon'              => 'server',
			'tip'               => __( '连接已购买插件或主题的授权商城后，可直接同步授权目录、安全安装并接收正版更新。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '添加其他商城', 'wpbridge' ),
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-toggle-panel' => 'wpbridge-add-mall-panel',
						'aria-controls'              => 'wpbridge-add-mall-panel',
						'aria-expanded'              => 'false',
					],
				]
			),
			'attrs'             => [ 'id' => 'wpbridge-commercial-malls' ],
		]
	);

	foreach ( $wpbridge_mall_presets as $wpbridge_pid => $wpbridge_preset ) {
		if ( ! is_array( $wpbridge_preset ) ) {
			continue;
		}
		$wpbridge_vcfg      = isset( $wpbridge_vendors[ $wpbridge_pid ] ) && is_array( $wpbridge_vendors[ $wpbridge_pid ] ) ? $wpbridge_vendors[ $wpbridge_pid ] : null;
		$wpbridge_connected = null !== $wpbridge_vcfg && ! empty( $wpbridge_vcfg['enabled'] );
		$wpbridge_is_coming = 'coming_soon' === ( $wpbridge_preset['status'] ?? '' );
		$wpbridge_pcount    = $wpbridge_connected ? max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) ) : 0;
		$wpbridge_panel_id  = 'wpbridge-preset-panel-' . sanitize_html_class( (string) $wpbridge_pid );
		$wpbridge_mhost     = (string) wp_parse_url( (string) ( $wpbridge_preset['api_url'] ?? '' ), PHP_URL_HOST );
		$wpbridge_mtip      = trim( ( '' !== $wpbridge_mhost ? $wpbridge_mhost . ' · ' : '' ) . (string) ( $wpbridge_preset['description'] ?? '' ) );

		if ( $wpbridge_is_coming ) {
			$wpbridge_ctl = \Wenpai_Admin_UI::pill_html( [ 'text' => __( '即将上线', 'wpbridge' ), 'state' => 'mute' ] );
		} else {
			$wpbridge_mall_panels[] = [
				'id'        => $wpbridge_panel_id,
				'pid'       => (string) $wpbridge_pid,
				'name'      => (string) ( $wpbridge_preset['name'] ?? $wpbridge_pid ),
				'email'     => (string) ( $wpbridge_vcfg['email'] ?? '' ),
				'connected' => $wpbridge_connected,
			];
			$wpbridge_ctl           = '<span class="wenpai-row wenpai-row--tight">';
			if ( $wpbridge_connected ) {
				$wpbridge_ctl .= \Wenpai_Admin_UI::pill_html(
					[
						'text'  => sprintf( /* translators: %d: count */ __( '已授权 %d 款', 'wpbridge' ), $wpbridge_pcount ),
						'state' => 'ok',
					]
				);
				$wpbridge_ctl .= \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '同步目录', 'wpbridge' ),
						'variant' => 'ghost',
						'size'    => 'sm',
						'attrs'   => [
							'data-wpbridge-action'    => 'sync-vendor',
							'data-wpbridge-vendor-id' => (string) $wpbridge_pid,
						],
					]
				);
			} elseif ( '' !== $wpbridge_mhost ) {
				$wpbridge_ctl .= '<span class="wpbridge-row-meta">' . esc_html( $wpbridge_mhost ) . '</span>';
			}
			$wpbridge_ctl .= \Wenpai_Admin_UI::button_html(
				[
					'label'   => $wpbridge_connected ? __( '管理授权', 'wpbridge' ) : __( '连接授权', 'wpbridge' ),
					'variant' => $wpbridge_connected ? 'ghost' : 'secondary',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-toggle-panel' => $wpbridge_panel_id,
						'aria-controls'              => $wpbridge_panel_id,
						'aria-expanded'              => 'false',
					],
				]
			) . '</span>';
		}

		$wpbridge_row_args = [
			'title'        => (string) ( $wpbridge_preset['name'] ?? $wpbridge_pid ),
			'tip'          => $wpbridge_mtip,
			'control_html' => $wpbridge_ctl,
		];
		if ( isset( $wpbridge_mall_logos[ $wpbridge_pid ] ) ) {
			$wpbridge_row_args['logo_html'] = $wpbridge_mall_logos[ $wpbridge_pid ];
		} else {
			$wpbridge_row_args['icon'] = 'server';
		}
		\Wenpai_Admin_UI::row( $wpbridge_row_args );
	}

	foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
		if ( ! is_array( $wpbridge_vcfg ) || isset( $wpbridge_mall_presets[ $wpbridge_vid ] ) ) {
			continue;
		}
		$wpbridge_venabled = ! empty( $wpbridge_vcfg['enabled'] );
		$wpbridge_pcount   = max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) );
		$wpbridge_vpanel   = 'wpbridge-vendor-panel-' . sanitize_html_class( (string) $wpbridge_vid );
		$wpbridge_vhost    = (string) wp_parse_url( (string) ( $wpbridge_vcfg['api_url'] ?? '' ), PHP_URL_HOST );

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'server',
				'title'        => (string) ( $wpbridge_vcfg['name'] ?? $wpbridge_vid ),
				'tip'          => '' !== $wpbridge_vhost ? $wpbridge_vhost : (string) ( $wpbridge_vcfg['api_url'] ?? '' ),
				'control_html' => '<span class="wenpai-row wenpai-row--tight">'
					. \Wenpai_Admin_UI::pill_html(
						$wpbridge_venabled
							? [ 'text' => sprintf( /* translators: %d: count */ __( '已连接 %d 款', 'wpbridge' ), $wpbridge_pcount ), 'state' => 'ok' ]
							: [ 'text' => __( '已暂停', 'wpbridge' ), 'state' => 'mute' ]
					)
					. \Wenpai_Admin_UI::button_html(
						[
							'label'   => __( '管理', 'wpbridge' ),
							'variant' => 'ghost',
							'size'    => 'sm',
							'attrs'   => [
								'data-wpbridge-toggle-panel' => $wpbridge_vpanel,
								'aria-controls'              => $wpbridge_vpanel,
								'aria-expanded'              => 'false',
							],
						]
					) . '</span>',
			]
		);
	}

	\Wenpai_Admin_UI::card_close();

	$wpbridge_drawer_scope = 'malls';
	include WPBRIDGE_PATH . 'templates/admin/partials/source-drawers.php';

	// 若已同步授权产品目录，展示已购扩展清单并支持安全安装.
	if ( ! empty( $wpbridge_vendor_catalog ) ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title'             => sprintf( /* translators: %d: count */ __( '已授权商城扩展 (%d)', 'wpbridge' ), count( $wpbridge_vendor_catalog ) ),
				'icon'              => 'plug',
				'tip'               => __( '未安装的已购扩展可经安装包完整性校验后直接安装到本站。', 'wpbridge' ),
				'head_control_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '重新匹配本地扩展', 'wpbridge' ),
						'variant' => 'ghost',
						'size'    => 'sm',
						'attrs'   => [ 'data-wpbridge-action' => 'rematch-products' ],
					]
				),
			]
		);
		foreach ( array_slice( $wpbridge_vendor_catalog, 0, 12 ) as $wpbridge_vp ) {
			$wpbridge_vp_ctl = ! empty( $wpbridge_vp['installed'] )
				? \Wenpai_Admin_UI::pill_html( [ 'text' => __( '已安装', 'wpbridge' ), 'state' => 'ok' ] )
				: \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '安全安装', 'wpbridge' ),
						'variant' => 'secondary',
						'size'    => 'sm',
						'attrs'   => [
							'data-wpbridge-action'      => 'install-vendor-pkg',
							'data-wpbridge-plugin-slug' => (string) $wpbridge_vp['slug'],
							'data-wpbridge-vendor-id'   => (string) $wpbridge_vp['vendor_id'],
						],
					]
				);
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'plug',
					'title'        => (string) $wpbridge_vp['name'],
					'tip'          => trim( (string) $wpbridge_vp['vendor_name'] . ( '' !== $wpbridge_vp['version'] ? ' · v' . (string) $wpbridge_vp['version'] : '' ) ),
					'control_html' => $wpbridge_vp_ctl,
				]
			);
		}
		\Wenpai_Admin_UI::card_close();
	}

	// 分区 2：开源主备路由通道（仅保留文派开源主通道 + 合并后的 FAIR 联邦源，移除 ArkPress）.
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '开源主备路由通道', 'wpbridge' ),
			'icon'  => 'cloud',
			'tip'   => __( '文派开源更新源为主通道，FAIR 联邦源（含 AspireCloud 节点）按需开启作为社区备用回退。', 'wpbridge' ),
			'attrs' => [ 'id' => 'wpbridge-open-sources' ],
		]
	);

	$wpbridge_core_meta = ViewData::source_health_label( 'wenpai-open', 'updates.wenpai.net' );
	\Wenpai_Admin_UI::row(
		[
			'icon'         => 'wpcy',
			'title'        => (string) $wpbridge_core_src->name,
			'tip'          => __( '文派开源生态官方主通道，提供稳定更新与数字签名校验。', 'wpbridge' ),
			'control_html' => '<span class="wenpai-row wenpai-row--tight">'
				. '<span class="wpbridge-row-meta">' . esc_html( $wpbridge_core_meta ) . '</span>'
				. \Wenpai_Admin_UI::pill_html( [ 'text' => __( '核心必选', 'wpbridge' ), 'state' => 'ok' ] )
				. \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '测试连接', 'wpbridge' ),
						'variant' => 'ghost',
						'size'    => 'sm',
						'attrs'   => [
							'data-wpbridge-action'    => 'test-source',
							'data-wpbridge-source-id' => 'wenpai-open',
						],
					]
				) . '</span>',
		]
	);

	$wpbridge_fair_id   = (string) $wpbridge_fair_src->id;
	$wpbridge_fair_host = (string) wp_parse_url( (string) $wpbridge_fair_src->api_url, PHP_URL_HOST );
	$wpbridge_fair_meta = ViewData::source_health_label( $wpbridge_fair_id, '' !== $wpbridge_fair_host ? $wpbridge_fair_host : 'api.fairpm.org' );
	$wpbridge_fair_sw   = str_replace(
		'class="wenpai-switch__input"',
		'class="wenpai-switch__input" data-wpbridge-action="toggle-source" data-wpbridge-source-id="' . esc_attr( $wpbridge_fair_id ) . '"',
		\Wenpai_Admin_Settings::switch_html(
			[
				'id'      => 'wpbridge-src-sw-fair',
				'checked' => ! empty( $wpbridge_fair_src->enabled ),
				'label'   => __( 'FAIR 联邦源', 'wpbridge' ),
			]
		)
	);
	\Wenpai_Admin_UI::row(
		[
			'icon'         => 'cloud',
			'title'        => __( 'FAIR 联邦源（含 AspireCloud）', 'wpbridge' ),
			'tip'          => __( '开源社区联邦包管理网络，涵盖 FAIR（api.fairpm.org）与 AspireCloud（api.aspirepress.org）镜像源，可在配置页切换节点地址。', 'wpbridge' ),
			'control_html' => '<span class="wenpai-row wenpai-row--tight">'
				. '<span class="wpbridge-row-meta">' . esc_html( $wpbridge_fair_meta ) . '</span>'
				. \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '测试连接', 'wpbridge' ),
						'variant' => 'ghost',
						'size'    => 'sm',
						'attrs'   => [
							'data-wpbridge-action'    => 'test-source',
							'data-wpbridge-source-id' => $wpbridge_fair_id,
						],
					]
				)
				. \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '配置', 'wpbridge' ),
						'href'    => AdminPage::page_url( [ 'action' => 'edit', 'source' => $wpbridge_fair_id ] ),
						'variant' => 'ghost',
						'size'    => 'sm',
					]
				)
				. $wpbridge_fair_sw . '</span>',
		]
	);
	\Wenpai_Admin_UI::card_close();

	// 分区 3：私有仓库与自定义源（有条件开放：仅开发者显式开启开关且具备超管/装包权限后开放任意 URL 接入）.
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '私有仓库与自定义源', 'wpbridge' ),
			'icon'              => 'plug',
			'tip'               => __( '供开发与运维团队接入私有 Git 仓库、自建 JSON 清单或直链安装包；非受信任地址存在代码安全风险，默认处于关闭状态。', 'wpbridge' ),
			'head_control_html' => $wpbridge_custom_open
				? \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '手动添加', 'wpbridge' ),
						'variant' => 'ghost',
						'size'    => 'sm',
						'attrs'   => [
							'data-wpbridge-toggle-panel' => 'wpbridge-add-source-panel',
							'aria-controls'              => 'wpbridge-add-source-panel',
							'aria-expanded'              => 'false',
						],
					]
				)
				: \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '前往设置开启', 'wpbridge' ),
						'href'    => AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'general' ] ) . '#wpbridge-custom-sources-row',
						'variant' => 'ghost',
						'size'    => 'sm',
					]
				),
		]
	);

	if ( ! $wpbridge_custom_open ) {
		\Wenpai_Admin_UI::row(
			[
				'icon'  => 'shield-check',
				'title' => __( '自定义外部地址接入已保护关闭', 'wpbridge' ),
				'desc'  => __( '普通站点仅需上方授权商城与开源通道即可；如需接入团队私有仓库，请由站点管理员在「设置 -> 常规与安全」中显式开启。', 'wpbridge' ),
				'pill'  => [ 'text' => __( '未开启', 'wpbridge' ), 'state' => 'mute' ],
			]
		);
	} else {
		?>
		<form class="wpbridge-quick-connect" data-wpbridge-quick-connect>
			<div class="wpbridge-quick-connect__field">
				<label class="screen-reader-text" for="wpbridge-quick-url"><?php esc_html_e( '粘贴仓库、清单或直链地址', 'wpbridge' ); ?></label>
				<input
					type="url"
					id="wpbridge-quick-url"
					placeholder="<?php esc_attr_e( '粘贴 https://feicode.com/team/plugin、GitHub 仓库、JSON 清单或 ZIP 地址', 'wpbridge' ); ?>"
					data-wpbridge-quick-url
				/>
				<span class="wpbridge-kind-tag" data-wpbridge-kind-tag hidden></span>
			</div>
			<button type="submit" class="btn btn-primary"><?php esc_html_e( '识别并接入', 'wpbridge' ); ?></button>
		</form>
		<?php
		if ( empty( $wpbridge_custom_sources ) ) {
			\Wenpai_Admin_UI::empty_state(
				[
					'icon' => 'plug',
					'text' => __( '还没有私有或自定义更新源。可在上方输入框粘贴仓库或清单地址快速接入。', 'wpbridge' ),
				]
			);
		} else {
			foreach ( $wpbridge_custom_sources as $wpbridge_csrc ) {
				$wpbridge_cid   = (string) $wpbridge_csrc->id;
				$wpbridge_chost = (string) wp_parse_url( (string) $wpbridge_csrc->api_url, PHP_URL_HOST );
				$wpbridge_tname = SourceType::get_label( (string) $wpbridge_csrc->type );
				$wpbridge_csw   = str_replace(
					'class="wenpai-switch__input"',
					'class="wenpai-switch__input" data-wpbridge-action="toggle-source" data-wpbridge-source-id="' . esc_attr( $wpbridge_cid ) . '"',
					\Wenpai_Admin_Settings::switch_html(
						[
							'id'      => 'wpbridge-src-sw-' . sanitize_html_class( $wpbridge_cid ),
							'checked' => ! empty( $wpbridge_csrc->enabled ),
							'label'   => (string) $wpbridge_csrc->name,
						]
					)
				);
				$wpbridge_cctl  = '<span class="wenpai-row wenpai-row--tight">'
					. \Wenpai_Admin_UI::pill_html( [ 'text' => $wpbridge_tname, 'state' => 'mute' ] )
					. \Wenpai_Admin_UI::button_html( [ 'label' => __( '测试连接', 'wpbridge' ), 'variant' => 'ghost', 'size' => 'sm', 'attrs' => [ 'data-wpbridge-action' => 'test-source', 'data-wpbridge-source-id' => $wpbridge_cid ] ] )
					. \Wenpai_Admin_UI::button_html( [ 'label' => __( '编辑', 'wpbridge' ), 'href' => AdminPage::page_url( [ 'action' => 'edit', 'source' => $wpbridge_cid ] ), 'variant' => 'ghost', 'size' => 'sm' ] )
					. \Wenpai_Admin_UI::button_html( [ 'label' => __( '删除', 'wpbridge' ), 'variant' => 'ghost', 'size' => 'sm', 'attrs' => [ 'data-wpbridge-action' => 'delete-source', 'data-wpbridge-source-id' => $wpbridge_cid ] ] )
					. $wpbridge_csw . '</span>';

				\Wenpai_Admin_UI::row(
					[
						'icon'         => 'plug',
						'title'        => (string) $wpbridge_csrc->name,
						'tip'          => '' !== $wpbridge_chost ? $wpbridge_chost : (string) $wpbridge_csrc->api_url,
						'control_html' => $wpbridge_cctl,
					]
				);
			}
		}
	}

	\Wenpai_Admin_UI::card_close();

	if ( $wpbridge_custom_open ) {
		$wpbridge_drawer_scope = 'sources';
		include WPBRIDGE_PATH . 'templates/admin/partials/source-drawers.php';
	}
	?>
</div>
