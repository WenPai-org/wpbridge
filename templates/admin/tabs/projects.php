<?php
/**
 * 插件与主题页模板（已安装扩展更新归属切换与版本锁定）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Core\VersionLock;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

$wpbridge_settings       = new Settings();
$wpbridge_registry       = new SourceRegistry();
$wpbridge_item_manager   = new ItemSourceManager( $wpbridge_registry );
$wpbridge_version_lock   = VersionLock::get_instance();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );

$wpbridge_source_choices = [
	'default' => __( '默认通道', 'wpbridge' ),
];
foreach ( $wpbridge_registry->get_enabled() as $wpbridge_reg_src ) {
	$wpbridge_skey = (string) ( $wpbridge_reg_src['source_key'] ?? '' );
	if ( '' !== $wpbridge_skey ) {
		$wpbridge_source_choices[ $wpbridge_skey ] = (string) ( $wpbridge_reg_src['name'] ?? $wpbridge_skey );
	}
}
foreach ( $wpbridge_source_manager->get_enabled_sorted() as $wpbridge_m_src ) {
	if ( ! isset( $wpbridge_source_choices[ $wpbridge_m_src->id ] ) ) {
		$wpbridge_source_choices[ $wpbridge_m_src->id ] = $wpbridge_m_src->name;
	}
}
$wpbridge_vendors = $wpbridge_settings->get( 'vendors', [] );
if ( is_array( $wpbridge_vendors ) ) {
	foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
		if ( is_array( $wpbridge_vcfg ) && ! empty( $wpbridge_vcfg['enabled'] ) ) {
			$wpbridge_vkey = 'vendor_' . $wpbridge_vid;
			if ( ! isset( $wpbridge_source_choices[ $wpbridge_vkey ] ) ) {
				$wpbridge_source_choices[ $wpbridge_vkey ] = (string) ( $wpbridge_vcfg['name'] ?? $wpbridge_vid );
			}
		}
	}
}
$wpbridge_source_choices['disabled'] = __( '暂停更新', 'wpbridge' );

$wpbridge_build_row = static function (
	string $item_key,
	string $title,
	string $slug,
	string $version
) use (
	$wpbridge_item_manager,
	$wpbridge_version_lock,
	$wpbridge_source_choices
): array {
	$cfg     = $wpbridge_item_manager->get( $item_key );
	$mode    = (string) ( $cfg['mode'] ?? ItemSourceManager::MODE_DEFAULT );
	$current = 'default';
	if ( ItemSourceManager::MODE_DISABLED === $mode ) {
		$current = 'disabled';
	} elseif ( ItemSourceManager::MODE_CUSTOM === $mode && ! empty( $cfg['source_ids'] ) && is_array( $cfg['source_ids'] ) ) {
		$keys    = array_keys( $cfg['source_ids'] );
		$current = (string) reset( $keys );
	}

	$choices = $wpbridge_source_choices;
	if ( ! isset( $choices[ $current ] ) ) {
		$choices[ $current ] = $current;
	}

	$locked = $wpbridge_version_lock->is_locked( $item_key );
	if ( $locked ) {
		$state_html = \Wenpai_Admin_UI::pill_html( [ 'text' => __( '已锁定', 'wpbridge' ), 'state' => 'warn' ] );
	} elseif ( 'disabled' === $current ) {
		$state_html = \Wenpai_Admin_UI::pill_html( [ 'text' => __( '已暂停', 'wpbridge' ), 'state' => 'mute' ] );
	} elseif ( 'default' !== $current ) {
		$state_html = \Wenpai_Admin_UI::pill_html( [ 'text' => __( '专属源', 'wpbridge' ), 'state' => 'ok' ] );
	} else {
		$state_html = '<span class="wpbridge-state-muted">' . esc_html__( '正常', 'wpbridge' ) . '</span>';
	}

	$select_label = sprintf(
		/* translators: %s: plugin or theme display name */
		__( '选择 %s 的更新源', 'wpbridge' ),
		$title
	);
	$select_html = '<select class="wpbridge-source-select" data-wpbridge-action="set-item-source" data-wpbridge-item-key="' . esc_attr( $item_key ) . '" aria-label="' . esc_attr( $select_label ) . '">';
	foreach ( $choices as $ckey => $clabel ) {
		$select_html .= '<option value="' . esc_attr( (string) $ckey ) . '"' . selected( $current, (string) $ckey, false ) . '>' . esc_html( (string) $clabel ) . '</option>';
	}
	$select_html .= '</select>';

	$lock_btn = \Wenpai_Admin_UI::button_html(
		[
			'label'   => $locked ? __( '解除锁定', 'wpbridge' ) : __( '锁定版本', 'wpbridge' ),
			'variant' => $locked ? 'secondary' : 'ghost',
			'size'    => 'sm',
			'attrs'   => [
				'data-wpbridge-action'   => 'toggle-lock',
				'data-wpbridge-item-key' => $item_key,
				'data-wpbridge-version'  => $version,
				'data-wpbridge-locked'   => $locked ? '1' : '0',
			],
		]
	);

	return [
		'name'    => [
			'html' => '<span class="wpbridge-item-title">' . esc_html( $title ) . '</span> <span class="wpbridge-slug-chip">' . esc_html( $slug ) . '</span>',
		],
		'version' => $version,
		'source'  => [ 'html' => $select_html ],
		'state'   => [ 'html' => $state_html ],
		'actions' => [ 'html' => $lock_btn ],
	];
};

$wpbridge_plugin_rows = [];
foreach ( get_plugins() as $wpbridge_pfile => $wpbridge_pdata ) {
	$wpbridge_pslug         = dirname( (string) $wpbridge_pfile );
	$wpbridge_pslug         = '.' === $wpbridge_pslug ? basename( (string) $wpbridge_pfile, '.php' ) : $wpbridge_pslug;
	$wpbridge_plugin_rows[] = $wpbridge_build_row(
		'plugin:' . $wpbridge_pfile,
		(string) ( $wpbridge_pdata['Name'] ?? $wpbridge_pslug ),
		$wpbridge_pslug,
		(string) ( $wpbridge_pdata['Version'] ?? '' )
	);
}

$wpbridge_theme_rows = [];
foreach ( wp_get_themes() as $wpbridge_tslug => $wpbridge_tobj ) {
	$wpbridge_theme_rows[] = $wpbridge_build_row(
		'theme:' . $wpbridge_tslug,
		(string) ( $wpbridge_tobj->get( 'Name' ) ?: $wpbridge_tslug ),
		(string) $wpbridge_tslug,
		(string) $wpbridge_tobj->get( 'Version' )
	);
}

$wpbridge_columns = [
	'name'    => __( '名称', 'wpbridge' ),
	'version' => __( '版本', 'wpbridge' ),
	'source'  => __( '更新源', 'wpbridge' ),
	'state'   => __( '状态', 'wpbridge' ),
	'actions' => __( '操作', 'wpbridge' ),
];

$wpbridge_plugins_table = \Wenpai_Admin_UI::table_html(
	[
		'columns' => $wpbridge_columns,
		'rows'    => $wpbridge_plugin_rows,
		'empty'   => [
			'text' => __( '当前站点还没有可管理的插件', 'wpbridge' ),
			'icon' => 'plug',
		],
	]
);

$wpbridge_themes_table = \Wenpai_Admin_UI::table_html(
	[
		'columns' => $wpbridge_columns,
		'rows'    => $wpbridge_theme_rows,
		'empty'   => [
			'text' => __( '当前站点还没有可管理的主题', 'wpbridge' ),
			'icon' => 'layout',
		],
	]
);

$wpbridge_rematch_btn = \Wenpai_Admin_UI::button_html(
	[
		'label'   => __( '匹配商城产品', 'wpbridge' ),
		'variant' => 'secondary',
		'attrs'   => [ 'data-wpbridge-action' => 'rematch-products' ],
	]
);

\Wenpai_Admin_Shell::page_head(
	__( '插件与主题', 'wpbridge' ),
	'',
	$wpbridge_rematch_btn
);
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '扩展列表', 'wpbridge' ),
			'icon'              => 'plug',
			'tip'               => __( '已连接授权商城的商业扩展会自动匹配到对应商城，其余默认按启用源优先级检测更新。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::view_tabs_html(
				[
					'group'      => 'projects',
					'aria_label' => __( '切换插件与主题视图', 'wpbridge' ),
					'items'      => [
						[
							'id'     => 'plugins',
							'label'  => sprintf( /* translators: %d: plugin count */ __( '插件（%d）', 'wpbridge' ), count( $wpbridge_plugin_rows ) ),
							'active' => true,
						],
						[
							'id'     => 'themes',
							'label'  => sprintf( /* translators: %d: theme count */ __( '主题（%d）', 'wpbridge' ), count( $wpbridge_theme_rows ) ),
							'active' => false,
						],
					],
				]
			),
		]
	);

	\Wenpai_Admin_UI::view_panes(
		[
			'group' => 'projects',
			'panes' => [
				[
					'id'     => 'plugins',
					'active' => true,
					'html'   => $wpbridge_plugins_table,
				],
				[
					'id'     => 'themes',
					'active' => false,
					'html'   => $wpbridge_themes_table,
				],
			],
		]
	);

	\Wenpai_Admin_UI::card_close();
	?>
</div>
