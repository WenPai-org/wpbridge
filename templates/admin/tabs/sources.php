<?php
/**
 * 更新源页模板（快速粘贴协议识别接入 + 商业商城与已购安装库 + 主备开源通道 + 私有自定义源）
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

$wpbridge_installed_slugs = [];
$wpbridge_installed_data  = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
foreach ( $wpbridge_installed_data['all'] as $wpbridge_it ) {
	$wpbridge_installed_slugs[ (string) $wpbridge_it['slug'] ] = true;
}
$wpbridge_vendor_catalog = ViewData::cached_vendor_products( $wpbridge_settings, $wpbridge_installed_slugs );

$wpbridge_preset_map                = [];
$wpbridge_preset_map['wenpai-open'] = SourceModel::from_array( PresetSources::WENPAI_OPEN );
foreach ( PresetSources::get_templates() as $wpbridge_tid => $wpbridge_ttpl ) {
	if ( ! isset( $wpbridge_preset_map[ $wpbridge_tid ] ) ) {
		$wpbridge_preset_map[ $wpbridge_tid ] = SourceModel::from_array( $wpbridge_ttpl );
	}
}
$wpbridge_custom_sources = [];
foreach ( $wpbridge_stored_sources as $wpbridge_s ) {
	if ( $wpbridge_s->is_inline ) {
		continue;
	}
	if ( PresetSources::is_preset_id( $wpbridge_s->id ) ) {
		$wpbridge_preset_map[ $wpbridge_s->id ] = $wpbridge_s;
	} else {
		$wpbridge_custom_sources[] = $wpbridge_s;
	}
}

$wpbridge_mall_panels = [];
?>
<div class="wenpai-stack">
	<?php
	$wpbridge_src_actions = '<span class="wpbridge-row-controls">'
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '添加商城', 'wpbridge' ),
				'variant' => 'secondary',
				'attrs'   => [
					'data-wpbridge-toggle-panel' => 'wpbridge-add-mall-panel',
					'aria-controls'              => 'wpbridge-add-mall-panel',
					'aria-expanded'              => 'false',
				],
			]
		)
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '添加更新源', 'wpbridge' ),
				'variant' => 'primary',
				'attrs'   => [
					'data-wpbridge-toggle-panel' => 'wpbridge-add-source-panel',
					'aria-controls'              => 'wpbridge-add-source-panel',
					'aria-expanded'              => 'false',
				],
			]
		)
		. '</span>';

	\Wenpai_Admin_Shell::page_head(
		__( '更新源', 'wpbridge' ),
		__( '统一接入商业授权商城、开源主备镜像与团队私有仓库', 'wpbridge' ),
		$wpbridge_src_actions
	);

	// 云桥专属入口：粘贴任意仓库 / 清单 / 商城地址，自动识别协议并预填接入表单.
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '快速接入更新源', 'wpbridge' ),
			'icon'  => 'plug',
			'tip'   => __( '支持粘贴菲码、GitHub、GitLab、Gitee 仓库，JSON 清单、ZIP 直链或商业商城网址，系统自动识别协议类型。', 'wpbridge' ),
		]
	);
	?>
	<form class="wpbridge-quick-connect" data-wpbridge-quick-connect>
		<div class="wpbridge-quick-connect__field">
			<label class="screen-reader-text" for="wpbridge-quick-url"><?php esc_html_e( '粘贴仓库、清单或商城地址', 'wpbridge' ); ?></label>
			<input
				type="url"
				id="wpbridge-quick-url"
				class="wpbridge-search-input"
				placeholder="<?php esc_attr_e( '粘贴 https://feicode.com/team/plugin、GitHub 仓库、JSON 清单或商城地址', 'wpbridge' ); ?>"
				data-wpbridge-quick-url
			/>
			<span class="wpbridge-kind-tag" data-wpbridge-kind-tag hidden></span>
		</div>
		<button type="submit" class="btn btn-primary btn-sm"><?php esc_html_e( '识别并接入', 'wpbridge' ); ?></button>
	</form>
	<?php
	\Wenpai_Admin_UI::card_close();

	// 分区 1：授权商城与已购扩展目录.
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '授权商业商城', 'wpbridge' ),
			'icon'              => 'server',
			'tip'               => __( '连接已购买插件或主题的授权商城后，可直接同步授权目录、一键安全安装并推送正版更新。', 'wpbridge' ),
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

		if ( $wpbridge_is_coming ) {
			$wpbridge_pill = [ 'text' => __( '即将上线', 'wpbridge' ), 'state' => 'mute' ];
			$wpbridge_ctl  = \Wenpai_Admin_UI::pill_html( $wpbridge_pill );
		} else {
			$wpbridge_mall_panels[] = [
				'id'        => $wpbridge_panel_id,
				'pid'       => (string) $wpbridge_pid,
				'name'      => (string) ( $wpbridge_preset['name'] ?? $wpbridge_pid ),
				'email'     => (string) ( $wpbridge_vcfg['email'] ?? '' ),
				'connected' => $wpbridge_connected,
			];
			$wpbridge_pill          = $wpbridge_connected
				? [ 'text' => sprintf( /* translators: %d: count */ __( '已授权 · %d 款', 'wpbridge' ), $wpbridge_pcount ), 'state' => 'ok' ]
				: [ 'text' => __( '未连接', 'wpbridge' ), 'state' => 'mute' ];

			$wpbridge_ctl = '<span class="wpbridge-row-controls">' . \Wenpai_Admin_UI::pill_html( $wpbridge_pill );
			if ( $wpbridge_connected ) {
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

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'server',
				'title'        => (string) ( $wpbridge_preset['name'] ?? $wpbridge_pid ),
				'desc'         => trim( ( '' !== $wpbridge_mhost ? $wpbridge_mhost . ' · ' : '' ) . (string) ( $wpbridge_preset['description'] ?? '' ) ),
				'control_html' => $wpbridge_ctl,
			]
		);
	}

	foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
		if ( ! is_array( $wpbridge_vcfg ) || isset( $wpbridge_mall_presets[ $wpbridge_vid ] ) ) {
			continue;
		}
		$wpbridge_venabled = ! empty( $wpbridge_vcfg['enabled'] );
		$wpbridge_pcount   = max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) );
		$wpbridge_vpanel   = 'wpbridge-vendor-panel-' . sanitize_html_class( (string) $wpbridge_vid );
		$wpbridge_vhost    = (string) wp_parse_url( (string) ( $wpbridge_vcfg['api_url'] ?? '' ), PHP_URL_HOST );
		$wpbridge_vpill    = $wpbridge_venabled
			? [ 'text' => sprintf( /* translators: %d: count */ __( '已连接 · %d 款', 'wpbridge' ), $wpbridge_pcount ), 'state' => 'ok' ]
			: [ 'text' => __( '已暂停', 'wpbridge' ), 'state' => 'mute' ];

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'server',
				'title'        => (string) ( $wpbridge_vcfg['name'] ?? $wpbridge_vid ),
				'desc'         => '' !== $wpbridge_vhost ? $wpbridge_vhost : (string) ( $wpbridge_vcfg['api_url'] ?? '' ),
				'control_html' => '<span class="wpbridge-row-controls">'
					. \Wenpai_Admin_UI::pill_html( $wpbridge_vpill )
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

	// 商城授权与添加商城表单就近展开在商城卡片正下方.
	$wpbridge_drawer_scope = 'malls';
	include WPBRIDGE_PATH . 'templates/admin/partials/source-drawers.php';

	// 若已同步授权产品目录，直接展示已购扩展清单并支持安全一键安装.
	if ( ! empty( $wpbridge_vendor_catalog ) ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title'             => sprintf( /* translators: %d: count */ __( '已授权商城扩展 (%d)', 'wpbridge' ), count( $wpbridge_vendor_catalog ) ),
				'icon'              => 'plug',
				'tip'               => __( '未安装的已购扩展可经由安装包完整性校验后直接安装到本站。', 'wpbridge' ),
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
					'desc'         => trim( (string) $wpbridge_vp['vendor_name'] . ( '' !== $wpbridge_vp['version'] ? ' · v' . (string) $wpbridge_vp['version'] : '' ) ),
					'control_html' => $wpbridge_vp_ctl,
				]
			);
		}
		\Wenpai_Admin_UI::card_close();
	}

	// 分区 2：开源主备路由通道（主通道置顶，联邦备用源次级排布）.
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '开源主备路由通道', 'wpbridge' ),
			'icon'  => 'cloud',
			'tip'   => __( '文派开源更新源为主通道，下方的联邦备用源按需开启，主源波动时自动降级回退。', 'wpbridge' ),
			'attrs' => [ 'id' => 'wpbridge-open-sources' ],
		]
	);

	$wpbridge_core_src  = $wpbridge_preset_map['wenpai-open'];
	$wpbridge_core_meta = ViewData::source_health_label( 'wenpai-open', 'updates.wenpai.net' );
	\Wenpai_Admin_UI::row(
		[
			'icon'         => 'wpcy',
			'title'        => (string) $wpbridge_core_src->name,
			'desc'         => sprintf( /* translators: %s: host and latency */ __( '主通道 · %s', 'wpbridge' ), $wpbridge_core_meta ),
			'control_html' => '<span class="wpbridge-row-controls">'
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

	$wpbridge_fed_descs = [
		'fair'        => __( '去中心化 FAIR 联邦包管理器源', 'wpbridge' ),
		'aspirecloud' => __( 'AspirePress 公共开源镜像备用源', 'wpbridge' ),
		'arkpress'    => __( '自托管 ArkPress 私有更新服务', 'wpbridge' ),
	];
	foreach ( $wpbridge_preset_map as $wpbridge_sid => $wpbridge_src ) {
		if ( 'wenpai-open' === $wpbridge_sid ) {
			continue;
		}
		$wpbridge_enabled = ! empty( $wpbridge_src->enabled );
		$wpbridge_host    = (string) wp_parse_url( (string) $wpbridge_src->api_url, PHP_URL_HOST );
		$wpbridge_health  = ViewData::source_health_label( (string) $wpbridge_sid, $wpbridge_host );
		$wpbridge_sw      = str_replace(
			'class="wenpai-switch__input"',
			'class="wenpai-switch__input" data-wpbridge-action="toggle-source" data-wpbridge-source-id="' . esc_attr( (string) $wpbridge_sid ) . '"',
			\Wenpai_Admin_Settings::switch_html(
				[
					'id'      => 'wpbridge-src-sw-' . sanitize_html_class( (string) $wpbridge_sid ),
					'checked' => $wpbridge_enabled,
					'label'   => (string) $wpbridge_src->name,
				]
			)
		);
		$wpbridge_ctl = '<span class="wpbridge-row-controls">';
		if ( '' !== (string) $wpbridge_src->api_url ) {
			$wpbridge_ctl .= \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '测试连接', 'wpbridge' ),
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-action'    => 'test-source',
						'data-wpbridge-source-id' => (string) $wpbridge_sid,
					],
				]
			);
		}
		$wpbridge_ctl .= \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '配置', 'wpbridge' ),
				'href'    => AdminPage::page_url( [ 'action' => 'edit', 'source' => (string) $wpbridge_sid ] ),
				'variant' => 'ghost',
				'size'    => 'sm',
			]
		) . $wpbridge_sw . '</span>';

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'cloud',
				'title'        => (string) $wpbridge_src->name,
				'desc'         => ( $wpbridge_fed_descs[ $wpbridge_sid ] ?? '' ) . ' · ' . $wpbridge_health,
				'control_html' => $wpbridge_ctl,
			]
		);
	}
	\Wenpai_Admin_UI::card_close();

	// 分区 3：私有仓库与自定义更新源.
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '私有仓库与自定义源', 'wpbridge' ),
			'icon'              => 'code',
			'tip'               => __( '管理团队自建 Git 仓库、JSON 清单或直链安装包，可在「插件与主题」中指定给对应扩展。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '添加更新源', 'wpbridge' ),
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-toggle-panel' => 'wpbridge-add-source-panel',
						'aria-controls'              => 'wpbridge-add-source-panel',
						'aria-expanded'              => 'false',
					],
				]
			),
		]
	);

	if ( empty( $wpbridge_custom_sources ) ) {
		\Wenpai_Admin_UI::empty_state(
			[
				'icon' => 'code',
				'text' => __( '还没有私有或自定义更新源。可直接在顶部输入框粘贴仓库或清单地址快速接入。', 'wpbridge' ),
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
			$wpbridge_cctl  = '<span class="wpbridge-row-controls">'
				. \Wenpai_Admin_UI::pill_html( [ 'text' => $wpbridge_tname, 'state' => 'mute' ] )
				. \Wenpai_Admin_UI::button_html( [ 'label' => __( '测试连接', 'wpbridge' ), 'variant' => 'ghost', 'size' => 'sm', 'attrs' => [ 'data-wpbridge-action' => 'test-source', 'data-wpbridge-source-id' => $wpbridge_cid ] ] )
				. \Wenpai_Admin_UI::button_html( [ 'label' => __( '编辑', 'wpbridge' ), 'href' => AdminPage::page_url( [ 'action' => 'edit', 'source' => $wpbridge_cid ] ), 'variant' => 'ghost', 'size' => 'sm' ] )
				. \Wenpai_Admin_UI::button_html( [ 'label' => __( '删除', 'wpbridge' ), 'variant' => 'ghost', 'size' => 'sm', 'attrs' => [ 'data-wpbridge-action' => 'delete-source', 'data-wpbridge-source-id' => $wpbridge_cid ] ] )
				. $wpbridge_csw . '</span>';

			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'code',
					'title'        => (string) $wpbridge_csrc->name,
					'desc'         => '' !== $wpbridge_chost ? $wpbridge_chost : (string) $wpbridge_csrc->api_url,
					'control_html' => $wpbridge_cctl,
				]
			);
		}
	}

	\Wenpai_Admin_UI::card_close();

	$wpbridge_drawer_scope = 'sources';
	include WPBRIDGE_PATH . 'templates/admin/partials/source-drawers.php';
	?>
</div>
