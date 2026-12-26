<?php
/**
 * 概览页模板（全站扩展来源分布 + 等高双栏：更新队列/回退快照 + 4 级解析路由链）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;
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

$wpbridge_total_ext = max( 0, (int) $wpbridge_dist['total'] );
$wpbridge_pct       = static fn( int $n ): string => $wpbridge_total_ext > 0 ? round( ( $n / $wpbridge_total_ext ) * 100 ) . '%' : '0%';
$wpbridge_protected = (int) $wpbridge_dist['locked'] + (int) $wpbridge_dist['paused'];
$wpbridge_sig_on       = (bool) $wpbridge_settings->get( 'signature_verification', true );
$wpbridge_backup_on    = (bool) $wpbridge_settings->get( 'backup_enabled', true );
$wpbridge_display      = SuiteIntegration::display();
$wpbridge_wpbee_active = SuiteIntegration::is_wpbee_active();
$wpbridge_wpbee_url    = SuiteIntegration::wpbee_settings_url();

$wpbridge_source_buckets = [
	[
		'key'   => 'wenpai',
		'tone'  => 'accent',
		'label' => __( '文派开源通道', 'wpbridge' ),
		'count' => (int) $wpbridge_dist['wenpai'],
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'wenpai' ] ),
	],
	[
		'key'   => 'vendor',
		'tone'  => 'ok',
		'label' => __( '授权商业商城', 'wpbridge' ),
		'count' => (int) $wpbridge_dist['vendor'],
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'vendor' ] ),
	],
	[
		'key'   => 'custom',
		'tone'  => 'warn',
		'label' => __( '第三方声明源', 'wpbridge' ),
		'count' => (int) $wpbridge_dist['custom'],
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'custom' ] ),
	],
	[
		'key'   => 'wporg',
		'tone'  => 'mute',
		'label' => 'WordPress.org',
		'count' => (int) $wpbridge_dist['wporg'],
		'href'  => AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'wporg' ] ),
	],
];

$wpbridge_active_buckets = array_values(
	array_filter( $wpbridge_source_buckets, static fn( array $bk ): bool => (int) $bk['count'] > 0 )
);
$wpbridge_bar_segments   = [];
if ( $wpbridge_total_ext > 0 && ! empty( $wpbridge_active_buckets ) ) {
	$wpbridge_seg_count = count( $wpbridge_active_buckets );
	$wpbridge_seg_gap   = 4;
	$wpbridge_usable    = max( 1, 1000 - ( ( $wpbridge_seg_count - 1 ) * $wpbridge_seg_gap ) );
	$wpbridge_cursor    = 0;
	foreach ( $wpbridge_active_buckets as $wpbridge_idx => $wpbridge_bk ) {
		$wpbridge_is_last = ( $wpbridge_idx === $wpbridge_seg_count - 1 );
		$wpbridge_seg_w   = $wpbridge_is_last
			? max( 1, 1000 - $wpbridge_cursor )
			: max( 8, (int) round( ( (int) $wpbridge_bk['count'] / $wpbridge_total_ext ) * $wpbridge_usable ) );
		$wpbridge_bar_segments[] = [
			'tone'  => (string) $wpbridge_bk['tone'],
			'x'     => $wpbridge_cursor,
			'width' => $wpbridge_seg_w,
		];
		$wpbridge_cursor += $wpbridge_seg_w + $wpbridge_seg_gap;
	}
}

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
					'label'   => __( '检查更新', 'wpbridge' ),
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
				? __( '暂无本地回退快照。每次升级插件或主题前，会自动保留最多 5 份旧版本快照。', 'wpbridge' )
				: __( '升级前自动备份尚未开启，可在设置页启用。', 'wpbridge' ),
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

// 视图 3：最近运行记录.
if ( empty( $wpbridge_logs ) ) {
	$wpbridge_logs_pane = \Wenpai_Admin_UI::empty_state_html(
		[
			'icon' => 'info',
			'text' => __( '暂无运行记录，执行更新检查或连通测试后将记录在此。', 'wpbridge' ),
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

$wpbridge_tier_icons = [
	'01' => 'server',
	'02' => 'wpcy',
	'03' => 'cloud',
];
?>
<div class="wenpai-stack">
	<?php
	$wpbridge_head_actions = '<span class="wenpai-row wenpai-row--tight">'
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
		__( '概览', 'wpbridge' ),
		sprintf(
			/* translators: 1: total items, 2: pending updates, 3: backups */
			__( '%1$d 款扩展 · %2$d 项待升级 · %3$d 份本地快照', 'wpbridge' ),
			$wpbridge_total_ext,
			count( $wpbridge_pending_items ),
			count( $wpbridge_backups )
		),
		$wpbridge_head_actions
	);

	// 全站扩展来源分布（比例分段条 + 仅展示非零活跃来源，零死格与零卡套卡）.
	$wpbridge_dist_head = '<span class="wenpai-row wenpai-row--tight">'
		. '<span class="wpbridge-dist__total">'
		. esc_html(
			sprintf(
				/* translators: %d: total installed extensions */
				__( '共 %d 款', 'wpbridge' ),
				$wpbridge_total_ext
			)
		)
		. '</span>'
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '按扩展管理路由', 'wpbridge' ),
				'href'    => AdminPage::page_url( [ 'tab' => 'projects' ] ),
				'variant' => 'ghost',
				'size'    => 'sm',
			]
		)
		. '</span>';

	\Wenpai_Admin_UI::card_open(
		[
			'attrs'             => [ 'id' => 'wpbridge-overview-distribution' ],
			'title'             => __( '全站扩展来源分布', 'wpbridge' ),
			'icon'              => 'cloud',
			'tip'               => __( '扫描全站插件与主题的 Update URI 声明、商业商城匹配与自定义绑定，点击任意来源可直接筛选。', 'wpbridge' ),
			'head_control_html' => $wpbridge_dist_head,
		]
	);
	?>
	<div class="wpbridge-dist">
		<?php if ( empty( $wpbridge_active_buckets ) ) : ?>
			<p class="wpbridge-dist__empty"><?php esc_html_e( '尚未扫描到已安装的插件或主题。', 'wpbridge' ); ?></p>
		<?php else : ?>
			<svg class="wpbridge-dist__bar" data-wenpai-art="1" viewBox="0 0 1000 8" preserveAspectRatio="none" aria-hidden="true" focusable="false">
				<defs>
					<clipPath id="wpbridge-dist-clip">
						<rect x="0" y="0" width="1000" height="8" rx="4" ry="4" />
					</clipPath>
				</defs>
				<g clip-path="url(#wpbridge-dist-clip)">
					<?php foreach ( $wpbridge_bar_segments as $wpbridge_seg ) : ?>
						<rect
							class="wpbridge-dist__seg wpbridge-dist__seg--<?php echo esc_attr( $wpbridge_seg['tone'] ); ?>"
							x="<?php echo esc_attr( (string) $wpbridge_seg['x'] ); ?>"
							y="0"
							width="<?php echo esc_attr( (string) $wpbridge_seg['width'] ); ?>"
							height="8"
						/>
					<?php endforeach; ?>
				</g>
			</svg>
			<div class="wpbridge-dist__legend" role="list" aria-label="<?php esc_attr_e( '扩展来源分布', 'wpbridge' ); ?>">
				<?php foreach ( $wpbridge_active_buckets as $wpbridge_bk_item ) : ?>
					<a class="wpbridge-dist__item" href="<?php echo esc_url( $wpbridge_bk_item['href'] ); ?>" role="listitem">
						<span class="wpbridge-dist__swatch wpbridge-dist__swatch--<?php echo esc_attr( (string) $wpbridge_bk_item['tone'] ); ?>" aria-hidden="true"></span>
						<span class="wpbridge-dist__label"><?php echo esc_html( (string) $wpbridge_bk_item['label'] ); ?></span>
						<span class="wpbridge-dist__count">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: extension count */
									__( '%d 款', 'wpbridge' ),
									(int) $wpbridge_bk_item['count']
								)
							);
							?>
						</span>
						<span class="wpbridge-dist__pct"><?php echo esc_html( $wpbridge_pct( (int) $wpbridge_bk_item['count'] ) ); ?></span>
					</a>
				<?php endforeach; ?>
				<?php if ( $wpbridge_protected > 0 ) : ?>
					<a class="wpbridge-dist__item wpbridge-dist__item--protected" href="<?php echo esc_url( AdminPage::page_url( [ 'tab' => 'projects', 'filter' => 'locked' ] ) ); ?>" role="listitem">
						<span class="wpbridge-dist__label"><?php esc_html_e( '已锁定或暂停', 'wpbridge' ); ?></span>
						<span class="wpbridge-dist__count">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: protected extension count */
									__( '%d 款', 'wpbridge' ),
									$wpbridge_protected
								)
							);
							?>
						</span>
					</a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>
	<?php \Wenpai_Admin_UI::card_close(); ?>

	<div class="wenpai-split wenpai-split--equal">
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
					? __( '数字签名校验与升级前自动快照生效中', 'wpbridge' )
					: __( '当前未开启安装包签名校验', 'wpbridge' ),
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

		// 右栏：3 级解析路由链（单行裸图标 + ? 气泡说明，零折行挤压）.
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '解析路由优先级', 'wpbridge' ),
				'icon'  => 'shield-check',
				'tip'   => __( '检查更新时依次按 1 至 3 命中首个可用源，单源异常将自动冷却 30 分钟并回退。', 'wpbridge' ),
			]
		);

		foreach ( $wpbridge_pipeline as $wpbridge_tier ) {
			$wpbridge_step = (string) $wpbridge_tier['step'];
			\Wenpai_Admin_UI::row(
				[
					'icon'  => $wpbridge_tier_icons[ $wpbridge_step ] ?? 'cloud',
					'title' => (string) $wpbridge_tier['title'],
					'tip'   => (string) $wpbridge_tier['desc'],
					'pill'  => $wpbridge_tier['pill'],
				]
			);
		}

		\Wenpai_Admin_UI::card_foot(
			[
				'meta'    => __( '异常自动冷却回退', 'wpbridge' ),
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

	<?php if ( $wpbridge_wpbee_active || empty( $wpbridge_display['whitelabel'] ) ) : ?>
		<?php
		// 文派小蜜蜂（WPBee）多站集中运维协同与安装推荐位（已启用展示联动状态，未启用展示安装引导，白标隐藏外链）.
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '多站集中运维与远程巡检', 'wpbridge' ),
				'icon'  => 'server',
				'attrs' => [ 'id' => 'wpbridge-wpbee-slot' ],
			]
		);
		if ( $wpbridge_wpbee_active ) {
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'server',
					'title'        => __( '文派小蜜蜂（WPBee）', 'wpbridge' ),
					'desc'         => sprintf(
						/* translators: 1: extensions, 2: locked, 3: backups */
						__( '已同步只读更新摘要（%1$d 款扩展 · %2$d 项版本锁定 · %3$d 份回退快照），远程批量升级自动跳过本站已锁定版本。', 'wpbridge' ),
						$wpbridge_total_ext,
						(int) $wpbridge_dist['locked'],
						count( $wpbridge_backups )
					),
					'control_html' => '<span class="wenpai-row wenpai-row--tight">'
						. \Wenpai_Admin_UI::pill_html( [ 'text' => __( '已联动', 'wpbridge' ), 'state' => 'ok' ] )
						. \Wenpai_Admin_UI::button_html(
							[
								'label'   => __( '打开小蜜蜂', 'wpbridge' ),
								'href'    => $wpbridge_wpbee_url,
								'variant' => 'secondary',
								'size'    => 'sm',
							]
						) . '</span>',
				]
			);
		} else {
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'server',
					'title'        => __( '同时管理多台 WordPress 站点？', 'wpbridge' ),
					'desc'         => __( '安装文派小蜜蜂（WPBee）后，可在一个面板集中巡检多站更新队列、安全批量升级，并自动尊重云桥设置的版本锁定与回退快照。', 'wpbridge' ),
					'control_html' => \Wenpai_Admin_UI::button_html(
						[
							'label'   => __( '了解并安装小蜜蜂', 'wpbridge' ),
							'href'    => \Wenpai_Admin_UI::outbound_url( 'https://wpbee.com', 'wpbridge', 'overview_wpbee', [ 'whitelabel' => ! empty( $wpbridge_display['whitelabel'] ) ] ),
							'target'  => '_blank',
							'variant' => 'secondary',
							'size'    => 'sm',
						]
					),
				]
			);
		}
		\Wenpai_Admin_UI::card_close();
		?>
	<?php endif; ?>
</div>
