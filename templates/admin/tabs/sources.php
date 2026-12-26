<?php
/**
 * 更新源页模板（授权商业商城 + 开源主备路由通道 + 可折叠自定义更新源）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\SuiteIntegration;
use WPBridge\Admin\ViewData;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_stored_sources = $wpbridge_source_manager->get_all();
$wpbridge_vendors        = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors        = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];
$wpbridge_mall_presets   = PresetRegistry::get_presets();
$wpbridge_wpcy_active    = SuiteIntegration::is_wpcy_active();
$wpbridge_display        = SuiteIntegration::display();
$wpbridge_wl             = ! empty( $wpbridge_display['whitelabel'] );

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

$wpbridge_mall_logos = $wpbridge_wl ? [] : [
	'wenpai-marketplace' => '<img class="wpbridge-mall-logo wpbridge-mall-logo--wenpai" src="' . esc_url( WPBRIDGE_URL . 'assets/images/wenpai-logo.svg' ) . '" alt="' . esc_attr__( '文派', 'wpbridge' ) . '" />',
	'weixiaoduo-mall'    => '<img class="wpbridge-mall-logo wpbridge-mall-logo--wxd" src="' . esc_url( WPBRIDGE_URL . 'assets/images/weixiaoduo-logo.svg' ) . '" alt="' . esc_attr__( '薇晓朵', 'wpbridge' ) . '" />',
];

$wpbridge_mall_panels   = [];
$wpbridge_malls_visible = 0;
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_Shell::page_head( __( '更新源', 'wpbridge' ) );

	// 分区 1：授权商业商城（白标模式隐藏未连接的官方预设商城与官方文字标）.
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '授权商业商城', 'wpbridge' ),
			'icon'  => 'server',
			'tip'   => __( '连接已购买插件或主题的商业商城后，自动同步已购扩展并接收正版更新。', 'wpbridge' ),
			'attrs' => [ 'id' => 'wpbridge-commercial-malls' ],
		]
	);

	foreach ( $wpbridge_mall_presets as $wpbridge_pid => $wpbridge_preset ) {
		if ( ! is_array( $wpbridge_preset ) ) {
			continue;
		}
		$wpbridge_vcfg      = isset( $wpbridge_vendors[ $wpbridge_pid ] ) && is_array( $wpbridge_vendors[ $wpbridge_pid ] ) ? $wpbridge_vendors[ $wpbridge_pid ] : null;
		$wpbridge_connected = null !== $wpbridge_vcfg && ! empty( $wpbridge_vcfg['enabled'] );
		if ( $wpbridge_wl && ! $wpbridge_connected ) {
			continue;
		}
		++$wpbridge_malls_visible;

		$wpbridge_is_coming = 'coming_soon' === ( $wpbridge_preset['status'] ?? '' );
		$wpbridge_pcount    = $wpbridge_connected ? max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) ) : 0;
		$wpbridge_panel_id  = 'wpbridge-preset-panel-' . sanitize_html_class( (string) $wpbridge_pid );
		$wpbridge_mhost     = (string) wp_parse_url( (string) ( $wpbridge_preset['api_url'] ?? '' ), PHP_URL_HOST );
		$wpbridge_mname     = $wpbridge_wl ? __( '已连接商业商城', 'wpbridge' ) : (string) ( $wpbridge_preset['name'] ?? $wpbridge_pid );
		$wpbridge_mtip      = $wpbridge_wl
			? __( '已连接的授权商业商城，自动同步已购扩展更新。', 'wpbridge' )
			: trim( ( '' !== $wpbridge_mhost ? $wpbridge_mhost . ' · ' : '' ) . (string) ( $wpbridge_preset['description'] ?? '' ) );

		if ( $wpbridge_is_coming ) {
			$wpbridge_ctl = \Wenpai_Admin_UI::pill_html( [ 'text' => __( '即将上线', 'wpbridge' ), 'state' => 'mute' ] );
		} else {
			$wpbridge_mall_panels[] = [
				'id'        => $wpbridge_panel_id,
				'pid'       => (string) $wpbridge_pid,
				'name'      => $wpbridge_mname,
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
			} elseif ( '' !== $wpbridge_mhost && ! $wpbridge_wl ) {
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
			'title'        => $wpbridge_mname,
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

	// 兼容已配置过的历史第三方商业商城（仅展示与管理）.
	foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
		if ( ! is_array( $wpbridge_vcfg ) || isset( $wpbridge_mall_presets[ $wpbridge_vid ] ) ) {
			continue;
		}
		++$wpbridge_malls_visible;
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

	if ( 0 === $wpbridge_malls_visible ) {
		\Wenpai_Admin_UI::empty_state(
			[
				'icon' => 'server',
				'text' => __( '当前尚未连接商业商城。', 'wpbridge' ),
			]
		);
	}

	\Wenpai_Admin_UI::card_close();

	include WPBRIDGE_PATH . 'templates/admin/partials/source-drawers.php';

	// 若已同步授权产品目录，全量展示已购扩展（超 12 款时提供轻搜索与展开切换，零静默截断）.
	if ( ! empty( $wpbridge_vendor_catalog ) ) {
		$wpbridge_catalog_total = count( $wpbridge_vendor_catalog );
		$wpbridge_catalog_fold  = 12;
		$wpbridge_catalog_extra = max( 0, $wpbridge_catalog_total - $wpbridge_catalog_fold );

		\Wenpai_Admin_UI::card_open(
			[
				'title'             => sprintf( /* translators: %d: count */ __( '已授权商城扩展 (%d)', 'wpbridge' ), $wpbridge_catalog_total ),
				'icon'              => 'plug',
				'tip'               => __( '未安装的已购扩展可经安装包完整性校验后直接安装到本站。', 'wpbridge' ),
				'attrs'             => [ 'id' => 'wpbridge-vendor-catalog' ],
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
		if ( $wpbridge_catalog_extra > 0 ) :
			?>
			<div class="wpbridge-toolbar">
				<div class="wpbridge-toolbar__search">
					<label class="screen-reader-text" for="wpbridge-catalog-search"><?php esc_html_e( '搜索已购扩展或商业商城', 'wpbridge' ); ?></label>
					<input type="search" id="wpbridge-catalog-search" placeholder="<?php esc_attr_e( '搜索已购扩展或商业商城', 'wpbridge' ); ?>" data-wpbridge-catalog-search />
				</div>
			</div>
			<?php
		endif;
		foreach ( $wpbridge_vendor_catalog as $wpbridge_vp_idx => $wpbridge_vp ) {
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
			$wpbridge_vp_hay = strtolower( (string) $wpbridge_vp['name'] . ' ' . (string) $wpbridge_vp['slug'] . ' ' . (string) $wpbridge_vp['vendor_name'] );
			$wpbridge_is_ex  = $wpbridge_vp_idx >= $wpbridge_catalog_fold;
			echo '<div data-wpbridge-catalog-item data-wpbridge-catalog-hay="' . esc_attr( $wpbridge_vp_hay ) . '"' . ( $wpbridge_is_ex ? ' data-wpbridge-catalog-extra hidden' : '' ) . '>';
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'plug',
					'title'        => (string) $wpbridge_vp['name'],
					'tip'          => trim( (string) $wpbridge_vp['vendor_name'] . ( '' !== $wpbridge_vp['version'] ? ' · v' . (string) $wpbridge_vp['version'] : '' ) ),
					'control_html' => $wpbridge_vp_ctl,
				]
			);
			echo '</div>';
		}
		if ( $wpbridge_catalog_extra > 0 ) {
			echo '<p class="wpbridge-filter-none" id="wpbridge-catalog-empty-hint" hidden>' . esc_html__( '没有匹配的已购扩展。', 'wpbridge' ) . '</p>';
			$wpbridge_expand_lbl = sprintf( /* translators: %d: hidden count */ __( '展开其余 %d 款', 'wpbridge' ), $wpbridge_catalog_extra );
			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => sprintf( /* translators: %d: total count */ __( '共 %d 款已购扩展', 'wpbridge' ), $wpbridge_catalog_total ),
					'actions' => [
						[
							'label'   => $wpbridge_expand_lbl,
							'type'    => 'button',
							'variant' => 'ghost',
							'size'    => 'sm',
							'attrs'   => [
								'data-wpbridge-catalog-toggle'   => '1',
								'data-wpbridge-expand-label'     => $wpbridge_expand_lbl,
								'data-wpbridge-collapse-label'   => __( '收起列表', 'wpbridge' ),
								'aria-expanded'                  => 'false',
							],
						],
					],
					'start'   => true,
				]
			);
		}
		\Wenpai_Admin_UI::card_close();
	}

	// 分区 2：开源主备路由通道（文派开源更新源 + 需检测到文派叶子才解锁的 FAIR 联邦源）.
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '开源主备路由通道', 'wpbridge' ),
			'icon'  => 'cloud',
			'tip'   => $wpbridge_wl
				? __( '核心更新源为主通道，提供稳定更新与数字签名校验；FAIR 联邦源可按前置环境要求启用。', 'wpbridge' )
				: __( '文派开源更新源为核心主通道；FAIR 联邦源（含 AspireCloud）需检测到文派叶子启用后才可开启，避免未配置国内镜像的站点直连海外节点引发路由冲突。', 'wpbridge' ),
			'attrs' => [ 'id' => 'wpbridge-open-sources' ],
		]
	);

	$wpbridge_core_meta = ViewData::source_health_label(
		'wenpai-open',
		$wpbridge_wl ? __( '核心主更新节点', 'wpbridge' ) : 'updates.wenpai.net'
	);
	\Wenpai_Admin_UI::row(
		[
			'icon'         => $wpbridge_wl ? 'cloud' : 'wpcy',
			'title'        => $wpbridge_wl ? __( '核心更新源', 'wpbridge' ) : __( '文派开源更新源', 'wpbridge' ),
			'tip'          => $wpbridge_wl
				? __( '系统核心更新主通道，提供稳定更新与数字签名校验。', 'wpbridge' )
				: __( '文派开源生态官方主通道，提供稳定更新与数字签名校验。', 'wpbridge' ),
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
	$wpbridge_fair_on   = $wpbridge_wpcy_active && ! empty( $wpbridge_fair_src->enabled );
	$wpbridge_fair_meta = $wpbridge_fair_on
		? ViewData::source_health_label( $wpbridge_fair_id, '' !== $wpbridge_fair_host ? $wpbridge_fair_host : 'api.fairpm.org' )
		: ( '' !== $wpbridge_fair_host ? $wpbridge_fair_host : 'api.fairpm.org' );
	$wpbridge_fair_attr = $wpbridge_wpcy_active
		? 'class="wenpai-switch__input" data-wpbridge-action="toggle-source" data-wpbridge-source-id="' . esc_attr( $wpbridge_fair_id ) . '"'
		: 'class="wenpai-switch__input" disabled="disabled" aria-disabled="true"';
	$wpbridge_fair_sw   = str_replace(
		'class="wenpai-switch__input"',
		$wpbridge_fair_attr,
		\Wenpai_Admin_Settings::switch_html(
			[
				'id'      => 'wpbridge-src-sw-fair',
				'checked' => $wpbridge_wpcy_active && ! empty( $wpbridge_fair_src->enabled ),
				'label'   => __( 'FAIR 联邦源', 'wpbridge' ),
			]
		)
	);

	if ( $wpbridge_wpcy_active ) {
		$wpbridge_fair_ctl = '<span class="wenpai-row wenpai-row--tight">'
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
			. $wpbridge_fair_sw . '</span>';
	} else {
		$wpbridge_fair_ctl = '<span class="wenpai-row wenpai-row--tight">' . $wpbridge_fair_sw . '</span>';
	}

	\Wenpai_Admin_UI::row(
		[
			'icon'         => 'cloud',
			'title'        => __( 'FAIR 联邦源（含 AspireCloud）', 'wpbridge' ),
			'tip'          => $wpbridge_wl
				? __( '开源社区联邦包管理网络（含 FAIR 与 AspireCloud 镜像），需在满足前置环境条件后开启。', 'wpbridge' )
				: __( '开源社区联邦包管理网络（含 FAIR 与 AspireCloud 镜像）。为避免未配置国内镜像的站点直连海外联邦源与官方路由冲突，需安装并启用文派叶子后方可开启。', 'wpbridge' ),
			'control_html' => $wpbridge_fair_ctl,
		]
	);

	\Wenpai_Admin_UI::unlock_gate(
		[
			'requires_plugin'  => 'wp-china-yes',
			'caller_slug'      => 'wpbridge',
			'active'           => $wpbridge_wpcy_active,
			'hide_when_active' => true,
			'whitelabel'       => $wpbridge_wl,
			'feature_title'    => __( 'FAIR 联邦源生态协同', 'wpbridge' ),
			'feature_desc'     => $wpbridge_wl
				? __( '启用配套核心组件后解锁 FAIR 等联邦更新源。', 'wpbridge' )
				: __( '启用文派叶子后解锁 FAIR 等联邦更新源。', 'wpbridge' ),
			'manage_label'     => __( '打开设置', 'wpbridge' ),
		]
	);

	\Wenpai_Admin_UI::card_close();

	// 分区 3：自定义更新源（可折叠披露，支持 GitHub / GitLab / Gitee / JSON / BridgeServer 管理）.
	include WPBRIDGE_PATH . 'templates/admin/partials/custom-sources.php';
	?>
</div>
