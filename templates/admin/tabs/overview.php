<?php
/**
 * 概览页模板（全站扩展来源分布 + 待升级/回退快照工作区 + 4 级路由优先级链）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\ViewData;
use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_installed      = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
$wpbridge_all_items      = $wpbridge_installed['all'];
$wpbridge_dist           = ViewData::distribution( $wpbridge_all_items );
$wpbridge_backups        = ViewData::recent_backups( $wpbridge_all_items, 8 );
$wpbridge_pipeline       = ViewData::route_pipeline( $wpbridge_settings, $wpbridge_source_manager );
$wpbridge_logs           = array_reverse( Logger::get_logs( 10 ) );

$wpbridge_pending_items = array_values(
	array_filter( $wpbridge_all_items, static fn( array $it ): bool => ! empty( $it['has_update'] ) )
);

$wpbridge_total_ext    = max( 0, (int) $wpbridge_dist['total'] );
$wpbridge_pct          = static fn( int $n ): string => $wpbridge_total_ext > 0 ? round( ( $n / $wpbridge_total_ext ) * 100 ) . '%' : '0%';
$wpbridge_protected    = (int) $wpbridge_dist['locked'] + (int) $wpbridge_dist['paused'];
$wpbridge_sig_on       = (bool) $wpbridge_settings->get( 'signature_verification', true );
$wpbridge_backup_on    = (bool) $wpbridge_settings->get( 'backup_enabled', true );

$wpbridge_buckets = [
	[
		'key'   => 'wenpai',
		'label' => __( '文派开源通道', 'wpbridge' ),
		'count' => (int) $wpbridge_dist['wenpai'],
		'tone'  => 'accent',
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'wenpai' ] ),
	],
	[
		'key'   => 'vendor',
		'label' => __( '授权商业商城', 'wpbridge' ),
		'count' => (int) $wpbridge_dist['vendor'],
		'tone'  => 'ok',
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'vendor' ] ),
	],
	[
		'key'   => 'custom',
		'label' => __( '私有与声明源', 'wpbridge' ),
		'count' => (int) $wpbridge_dist['custom'],
		'tone'  => 'accent',
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'custom' ] ),
	],
	[
		'key'   => 'wporg',
		'label' => 'WordPress.org',
		'count' => (int) $wpbridge_dist['wporg'],
		'tone'  => 'mute',
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'wporg' ] ),
	],
	[
		'key'   => 'locked',
		'label' => __( '锁定或暂停', 'wpbridge' ),
		'count' => $wpbridge_protected,
		'tone'  => $wpbridge_protected > 0 ? 'warn' : 'mute',
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'locked' ] ),
	],
];

// 视图 1：待升级扩展队列.
if ( empty( $wpbridge_pending_items ) ) {
	$wpbridge_updates_pane = \Wenpai_Admin_UI::empty_state_html(
		[
			'icon'        => 'check',
			'text'        => sprintf(
				/* translators: 1: plugins count, 2: themes count */
				__( '已扫描 %1$d 款插件与 %2$d 款主题，当前全部处于最新状态。', 'wpbridge' ),
				count( $wpbridge_installed['plugins'] ),
				count( $wpbridge_installed['themes'] )
			),
			'action_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '立即检查更新', 'wpbridge' ),
					'variant' => 'secondary',
					'size'    => 'sm',
					'attrs'   => [ 'data-wpbridge-action' => 'check-updates' ],
				]
			),
		]
	);
} else {
	$wpbridge_updates_pane = '';
	foreach ( array_slice( $wpbridge_pending_items, 0, 8 ) as $wpbridge_up ) {
		$wpbridge_updates_pane .= \Wenpai_Admin_UI::row_html(
			[
				'icon'  => 'theme' === $wpbridge_up['type'] ? 'palette' : 'plug',
				'title' => (string) $wpbridge_up['title'],
				'desc'  => sprintf(
					'%s -> %s · %s',
					(string) $wpbridge_up['version'],
					(string) $wpbridge_up['new_version'],
					(string) $wpbridge_up['source_label']
				),
				'pill'  => [ 'text' => __( '有新版本', 'wpbridge' ), 'state' => 'ok' ],
				'href'  => admin_url( 'update-core.php' ),
			]
		);
	}
}

// 视图 2：升级前自动快照（支持一键回退）.
if ( empty( $wpbridge_backups ) ) {
	$wpbridge_backups_pane = \Wenpai_Admin_UI::empty_state_html(
		[
			'icon' => 'download',
			'text' => $wpbridge_backup_on
				? __( '暂无本地回退快照。每次升级插件或主题前，云桥会自动保留最多 5 份旧版本压缩包供随时回退。', 'wpbridge' )
				: __( '升级前自动备份尚未开启，可在设置页启用以保护升级安全。', 'wpbridge' ),
		]
	);
} else {
	$wpbridge_backups_pane = '';
	foreach ( $wpbridge_backups as $wpbridge_bk ) {
		$wpbridge_size_text     = function_exists( 'size_format' ) ? (string) size_format( (int) $wpbridge_bk['size'] ) : (string) $wpbridge_bk['size'] . ' B';
		$wpbridge_backups_pane .= \Wenpai_Admin_UI::row_html(
			[
				'icon'         => 'refresh',
				'title'        => (string) $wpbridge_bk['title'] . ' · v' . (string) $wpbridge_bk['version'],
				'desc'         => trim( (string) $wpbridge_bk['created_at'] . ' · ' . $wpbridge_size_text ),
				'control_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '回退', 'wpbridge' ),
						'variant' => 'ghost',
						'size'    => 'sm',
						'attrs'   => [
							'data-wpbridge-action'    => 'rollback-backup',
							'data-wpbridge-item-key'  => (string) $wpbridge_bk['item_key'],
							'data-wpbridge-backup-id' => (string) $wpbridge_bk['backup_id'],
						],
					]
				),
			]
		);
	}
}

// 视图 3：最近运行日志.
if ( empty( $wpbridge_logs ) ) {
	$wpbridge_logs_pane = \Wenpai_Admin_UI::empty_state_html(
		[
			'icon' => 'info',
			'text' => __( '暂无运行记录，执行更新检查或连通测试后将按时间记录在此。', 'wpbridge' ),
		]
	);
} else {
	$wpbridge_feed_rows = [];
	foreach ( $wpbridge_logs as $wpbridge_entry ) {
		$wpbridge_lvl         = strtoupper( (string) ( $wpbridge_entry['level'] ?? 'INFO' ) );
		$wpbridge_feed_rows[] = [
			'tag'  => $wpbridge_lvl,
			'tone' => 'ERROR' === $wpbridge_lvl ? 'bad' : ( 'WARNING' === $wpbridge_lvl ? 'warn' : 'mute' ),
			'text' => (string) ( $wpbridge_entry['message'] ?? '' ),
			'time' => (string) ( $wpbridge_entry['time'] ?? '' ),
		];
	}
	$wpbridge_logs_pane = \Wenpai_Admin_UI::tag_feed_html( [ 'items' => $wpbridge_feed_rows ] );
}
?>
<div class="wenpai-stack">
	<?php
	$wpbridge_head_actions = '<span class="wpbridge-row-controls">'
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '清除缓存', 'wpbridge' ),
				'variant' => 'secondary',
				'attrs'   => [ 'data-wpbridge-action' => 'clear-cache' ],
			]
		)
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '检查更新', 'wpbridge' ),
				'variant' => 'primary',
				'attrs'   => [ 'data-wpbridge-action' => 'check-updates' ],
			]
		)
		. '</span>';

	\Wenpai_Admin_Shell::page_head(
		__( '更新路由总览', 'wpbridge' ),
		sprintf(
			/* translators: 1: total items, 2: pending updates, 3: backups */
			__( '已纳管 %1$d 款扩展 · %2$d 项待升级 · %3$d 份本地回退快照', 'wpbridge' ),
			$wpbridge_total_ext,
			count( $wpbridge_pending_items ),
			count( $wpbridge_backups )
		),
		$wpbridge_head_actions
	);

	// 云桥专属首屏：全站扩展更新来源分布条（点击任意分桶直达插件与主题对应筛选）.
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '全站扩展来源分布', 'wpbridge' ),
			'icon'              => 'cloud',
			'tip'               => __( '实时扫描全站插件与主题的 Update URI 声明、商业商城匹配和自定义绑定，点击任意来源可筛选对应扩展。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '按扩展管理路由', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'tab' => 'projects' ] ),
					'variant' => 'ghost',
					'size'    => 'sm',
				]
			),
		]
	);
	?>
	<div class="wpbridge-supply-strip" role="list" aria-label="<?php esc_attr_e( '扩展来源分布', 'wpbridge' ); ?>">
		<?php foreach ( $wpbridge_buckets as $wpbridge_bk_item ) : ?>
			<a class="wpbridge-supply-slot wpbridge-supply-slot--<?php echo esc_attr( $wpbridge_bk_item['tone'] ); ?>" href="<?php echo esc_url( $wpbridge_bk_item['href'] ); ?>" role="listitem">
				<span class="wpbridge-supply-slot__label"><?php echo esc_html( $wpbridge_bk_item['label'] ); ?></span>
				<span class="wpbridge-supply-slot__val">
					<span class="wpbridge-supply-slot__num"><?php echo esc_html( (string) $wpbridge_bk_item['count'] ); ?></span>
					<span class="wpbridge-supply-slot__pct"><?php echo esc_html( $wpbridge_pct( (int) $wpbridge_bk_item['count'] ) ); ?></span>
				</span>
			</a>
		<?php endforeach; ?>
	</div>
	<?php \Wenpai_Admin_UI::card_close(); ?>

	<div class="wenpai-split wenpai-split--studio">
		<div class="wenpai-stack">
			<?php
			\Wenpai_Admin_UI::card_open(
				[
					'title'             => __( '更新队列与安全快照', 'wpbridge' ),
					'icon'              => 'refresh',
					'head_control_html' => \Wenpai_Admin_UI::view_tabs_html(
						[
							'group' => 'wpbridge-overview-feed',
							'items' => [
								[ 'id' => 'updates', 'label' => sprintf( /* translators: %d: count */ __( '待升级 (%d)', 'wpbridge' ), count( $wpbridge_pending_items ) ), 'active' => true ],
								[ 'id' => 'backups', 'label' => sprintf( /* translators: %d: count */ __( '回退快照 (%d)', 'wpbridge' ), count( $wpbridge_backups ) ), 'active' => false ],
								[ 'id' => 'logs', 'label' => __( '运行记录', 'wpbridge' ), 'active' => false ],
							],
						]
					),
				]
			);

			\Wenpai_Admin_UI::view_panes(
				[
					'group' => 'wpbridge-overview-feed',
					'panes' => [
						[ 'id' => 'updates', 'active' => true, 'html' => $wpbridge_updates_pane ],
						[ 'id' => 'backups', 'active' => false, 'html' => $wpbridge_backups_pane ],
						[ 'id' => 'logs', 'active' => false, 'html' => $wpbridge_logs_pane ],
					],
				]
			);

			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => $wpbridge_sig_on
						? __( '安装包数字签名校验与升级前自动快照保护生效中', 'wpbridge' )
						: __( '当前未开启安装包签名校验，建议在安全设置中启用', 'wpbridge' ),
					'actions' => [
						[
							'label'   => __( '管理插件与主题', 'wpbridge' ),
							'href'    => AdminPage::page_url( [ 'tab' => 'projects' ] ),
							'variant' => 'ghost',
						],
					],
					'start'   => true,
				]
			);
			\Wenpai_Admin_UI::card_close();
			?>
		</div>

		<div class="wenpai-stack">
			<?php
			// 右栏：云桥核心 4 级解析路由链（按实际命中优先级呈现）.
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '解析路由优先级', 'wpbridge' ),
					'icon'  => 'shield-check',
					'tip'   => __( '检查更新时按 01 至 04 顺序命中首个可用源；若单源异常将自动熔断 30 分钟并向下回退。', 'wpbridge' ),
				]
			);

			foreach ( $wpbridge_pipeline as $wpbridge_tier ) {
				\Wenpai_Admin_UI::row(
					[
						'logo'  => (string) $wpbridge_tier['step'],
						'title' => (string) $wpbridge_tier['title'],
						'desc'  => (string) $wpbridge_tier['desc'],
						'pill'  => $wpbridge_tier['pill'],
					]
				);
			}

			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => __( '异常源自动熔断回退', 'wpbridge' ),
					'actions' => [
						[
							'label'   => __( '配置更新源', 'wpbridge' ),
							'href'    => AdminPage::page_url( [ 'tab' => 'sources' ] ),
							'variant' => 'ghost',
						],
					],
					'start'   => true,
				]
			);
			\Wenpai_Admin_UI::card_close();
			?>
		</div>
	</div>
</div>
