<?php
/**
 * 插件与主题页模板（kit 原生 .tbl 表格 + 单行筛选搜索栏 + 多选批量路由 + 行内直连/锁版/回退）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\SuiteIntegration;
use WPBridge\Admin\ViewData;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_registry       = new SourceRegistry();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_installed      = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
$wpbridge_source_choices = ViewData::source_choices( $wpbridge_settings, $wpbridge_registry, $wpbridge_source_manager );
$wpbridge_proj_display   = SuiteIntegration::display();
$wpbridge_proj_wl        = ! empty( $wpbridge_proj_display['whitelabel'] );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter tab query parameter.
$wpbridge_init_filter = isset( $_GET['filter'] ) ? sanitize_key( (string) wp_unslash( $_GET['filter'] ) ) : 'all';
$wpbridge_valid_flt   = [ 'all', 'wenpai', 'vendor', 'custom', 'wporg', 'locked', 'paused' ];
if ( ! in_array( $wpbridge_init_filter, $wpbridge_valid_flt, true ) ) {
	$wpbridge_init_filter = 'all';
}

$wpbridge_render_table = static function (
	array $items,
	string $table_id
) use (
	$wpbridge_source_choices
): string {
	if ( empty( $items ) ) {
		return \Wenpai_Admin_UI::empty_state_html(
			[
				'icon' => 'plug',
				'text' => __( '当前分类下还没有已安装的扩展。', 'wpbridge' ),
			]
		);
	}

	ob_start();
	?>
	<div class="wenpai-table-wrap">
		<table class="tbl" id="<?php echo esc_attr( $table_id ); ?>">
			<thead>
				<tr>
					<th class="wpbridge-col-check">
						<input type="checkbox" data-wpbridge-check-all aria-label="<?php esc_attr_e( '全选当前列表', 'wpbridge' ); ?>" />
					</th>
					<th><?php esc_html_e( '扩展', 'wpbridge' ); ?></th>
					<th><?php esc_html_e( '版本', 'wpbridge' ); ?></th>
					<th><?php esc_html_e( '更新来源', 'wpbridge' ); ?></th>
					<th><?php esc_html_e( '操作', 'wpbridge' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $it ) : ?>
					<?php
					$item_key   = (string) $it['item_key'];
					$drawer_id  = 'wpbridge-drawer-' . md5( $item_key );
					$current    = (string) $it['current'];
					$bucket     = (string) $it['bucket'];
					$locked     = ! empty( $it['locked'] );
					$lock_info  = is_array( $it['lock_info'] ) ? $it['lock_info'] : [];
					$lock_type  = (string) ( $lock_info['type'] ?? 'current' );
					$lock_ver       = (string) ( $lock_info['version'] ?? $it['version'] );
					$base_search    = strtolower( (string) $it['title'] . ' ' . (string) $it['slug'] );
					$search_hay     = strtolower( $base_search . ' ' . (string) $it['source_label'] );
					$default_bucket = (string) ( $it['default_bucket'] ?? 'wporg' );
					$state_tags     = $bucket . ( $locked ? ' locked' : '' ) . ( (int) $it['backup_count'] > 0 ? ' backup' : '' );

					$choices = $wpbridge_source_choices;
					if ( 'default' === $current ) {
						$choices['default'] = (string) $it['source_label'];
					}
					// 去重：当默认通道已解析为 WordPress.org 时移除重复的 wporg 选项，避免下拉出现两条 WordPress.org.
					if ( 'WordPress.org' === ( $choices['default'] ?? '' ) ) {
						unset( $choices['wporg'] );
					}
					if ( ! isset( $choices[ $current ] ) ) {
						$choices[ $current ] = (string) $it['source_label'];
					}
					?>
					<tr
						data-wpbridge-ext-row
						data-wpbridge-buckets="<?php echo esc_attr( $state_tags ); ?>"
						data-wpbridge-default-bucket="<?php echo esc_attr( $default_bucket ); ?>"
						data-wpbridge-base-search="<?php echo esc_attr( $base_search ); ?>"
						data-wpbridge-search="<?php echo esc_attr( $search_hay ); ?>"
						data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"
					>
						<td class="wpbridge-col-check">
							<input
								type="checkbox"
								data-wpbridge-ext-check
								value="<?php echo esc_attr( $item_key ); ?>"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: item title */ __( '选择 %s', 'wpbridge' ), (string) $it['title'] ) ); ?>"
							/>
						</td>
						<td>
							<div class="wpbridge-app-cell">
								<?php
								// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ViewData::item_icon_html() escapes all URLs and text.
								echo ViewData::item_icon_html( $it );
								?>
								<div>
									<div class="t"><?php echo esc_html( (string) $it['title'] ); ?></div>
									<div class="d"><?php echo esc_html( (string) $it['slug'] ); ?></div>
								</div>
							</div>
						</td>
						<td class="num">
							<span class="wenpai-row wenpai-row--tight">
								<span><?php echo esc_html( (string) $it['version'] ); ?></span>
								<?php if ( ! empty( $it['has_update'] ) ) : ?>
									<?php echo wp_kses_post( \Wenpai_Admin_UI::pill_html( [ 'text' => '→ ' . (string) $it['new_version'], 'state' => 'ok' ] ) ); ?>
								<?php elseif ( $locked ) : ?>
									<?php echo wp_kses_post( \Wenpai_Admin_UI::pill_html( [ 'text' => __( '已锁定', 'wpbridge' ), 'state' => 'warn' ] ) ); ?>
								<?php endif; ?>
							</span>
						</td>
						<td>
							<select
								class="wpbridge-source-select--quiet<?php echo 'default' !== $current ? ' is-custom' : ''; ?>"
								data-wpbridge-item-source="<?php echo esc_attr( $item_key ); ?>"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: item title */ __( '%s 的更新来源', 'wpbridge' ), (string) $it['title'] ) ); ?>"
							>
								<?php foreach ( $choices as $sk => $sl ) : ?>
									<option value="<?php echo esc_attr( (string) $sk ); ?>"<?php selected( $current, (string) $sk ); ?>>
										<?php echo esc_html( (string) $sl ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
							<span class="wenpai-row-actions">
								<button
									type="button"
									class="btn btn-ghost btn-sm"
									data-wpbridge-open-drawer="<?php echo esc_attr( $drawer_id ); ?>"
									data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"
									aria-controls="<?php echo esc_attr( $drawer_id ); ?>"
									aria-expanded="false"
								>
									<?php
									echo esc_html(
										(int) $it['backup_count'] > 0
											? sprintf( /* translators: %d: backups */ __( '管理 (%d)', 'wpbridge' ), (int) $it['backup_count'] )
											: __( '管理', 'wpbridge' )
									);
									?>
								</button>
							</span>
						</td>
					</tr>
					<tr id="<?php echo esc_attr( $drawer_id ); ?>" class="wpbridge-drawer-row" data-wpbridge-drawer-for="<?php echo esc_attr( $item_key ); ?>" hidden>
						<td colspan="5">
							<div class="wpbridge-item-drawer">
								<form class="wenpai-stack wenpai-stack--xs" data-wpbridge-form="item-lock">
									<input type="hidden" name="item_key" value="<?php echo esc_attr( $item_key ); ?>" />
									<input type="hidden" name="lock_type" value="current" />
									<input type="hidden" name="version" value="<?php echo esc_attr( (string) $it['version'] ); ?>" />
									<div class="wpbridge-drawer-head"><?php esc_html_e( '版本锁定', 'wpbridge' ); ?></div>
									<p class="wpbridge-row-meta">
										<?php
										echo esc_html(
											$locked
												? sprintf( /* translators: %s: locked version */ __( '已锁定在 v%s，后续检查更新时将自动跳过。', 'wpbridge' ), '' !== $lock_ver ? $lock_ver : (string) $it['version'] )
												: sprintf( /* translators: %s: current version */ __( '当前版本 v%s，锁定后可防止误升级破坏定制样式或功能。', 'wpbridge' ), (string) $it['version'] )
										);
										?>
									</p>
									<div class="wenpai-row wenpai-row--tight">
										<?php if ( $locked ) : ?>
											<button type="button" class="btn btn-secondary btn-sm" data-wpbridge-action="unlock-version" data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"><?php esc_html_e( '解除版本锁定', 'wpbridge' ); ?></button>
										<?php else : ?>
											<button type="submit" class="btn btn-secondary btn-sm"><?php esc_html_e( '锁定当前版本', 'wpbridge' ); ?></button>
										<?php endif; ?>
										<?php if ( 'default' !== $current ) : ?>
											<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="reset-item-source" data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"><?php esc_html_e( '恢复默认来源', 'wpbridge' ); ?></button>
										<?php endif; ?>
									</div>
								</form>

								<div class="wenpai-stack wenpai-stack--xs">
									<div class="wpbridge-drawer-head"><?php esc_html_e( '升级快照与回退', 'wpbridge' ); ?></div>
									<div class="wenpai-stack wenpai-stack--xs" data-wpbridge-backup-slot="<?php echo esc_attr( $item_key ); ?>">
										<span class="wpbridge-row-meta"><?php esc_html_e( '展开后自动加载本地快照…', 'wpbridge' ); ?></span>
									</div>
								</div>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
	return (string) ob_get_clean();
};
?>
<div class="wenpai-stack" data-wpbridge-init-filter="<?php echo esc_attr( $wpbridge_init_filter ); ?>">
	<?php
	// 标题自明省略 lede.
	\Wenpai_Admin_Shell::page_head(
		__( '插件与主题', 'wpbridge' ),
		'',
		\Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '匹配商城产品', 'wpbridge' ),
				'variant' => 'secondary',
				'attrs'   => [ 'data-wpbridge-action' => 'rematch-products' ],
			]
		)
	);

	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '扩展路由表', 'wpbridge' ),
			'icon'              => 'plug',
			'tip'               => __( '勾选多行可批量切换更新源；点击行尾「管理」可锁定当前版本或回退历史快照。', 'wpbridge' ),
			'head_control_html' => \Wenpai_Admin_UI::view_tabs_html(
				[
					'group' => 'projects',
					'items' => [
						[ 'id' => 'plugins', 'label' => sprintf( /* translators: %d: count */ __( '插件 (%d)', 'wpbridge' ), count( $wpbridge_installed['plugins'] ) ), 'active' => true ],
						[ 'id' => 'themes', 'label' => sprintf( /* translators: %d: count */ __( '主题 (%d)', 'wpbridge' ), count( $wpbridge_installed['themes'] ) ), 'active' => false ],
					],
				]
			),
		]
	);
	?>
	<div class="wpbridge-toolbar">
		<div class="wenpai-row wenpai-row--tight">
			<label class="screen-reader-text" for="wpbridge-ext-filter-sel"><?php esc_html_e( '按更新来源筛选', 'wpbridge' ); ?></label>
			<select id="wpbridge-ext-filter-sel" data-wpbridge-ext-filter-select>
				<?php
				$wpbridge_flt_opts = [
					'all'    => __( '全部来源', 'wpbridge' ),
					'wenpai' => $wpbridge_proj_wl ? __( '核心更新源', 'wpbridge' ) : __( '文派开源更新源', 'wpbridge' ),
					'vendor' => __( '商业商城', 'wpbridge' ),
					'custom' => __( '第三方声明源', 'wpbridge' ),
					'wporg'  => 'WordPress.org',
					'locked' => __( '已锁定版本', 'wpbridge' ),
					'paused' => __( '已暂停更新', 'wpbridge' ),
				];
				foreach ( $wpbridge_flt_opts as $wpbridge_fk => $wpbridge_fl ) :
					?>
					<option value="<?php echo esc_attr( $wpbridge_fk ); ?>" data-wpbridge-filter-label="<?php echo esc_attr( $wpbridge_fl ); ?>"<?php selected( $wpbridge_init_filter, $wpbridge_fk ); ?>><?php echo esc_html( $wpbridge_fl ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="wpbridge-toolbar__search">
			<label class="screen-reader-text" for="wpbridge-ext-search"><?php esc_html_e( '搜索扩展名称、目录或来源', 'wpbridge' ); ?></label>
			<input type="search" id="wpbridge-ext-search" placeholder="<?php esc_attr_e( '搜索名称、目录或来源', 'wpbridge' ); ?>" data-wpbridge-ext-search />
		</div>
	</div>

	<div class="wpbridge-batch-bar" id="wpbridge-batch-bar" hidden>
		<span class="wpbridge-row-meta" data-wpbridge-batch-count></span>
		<div class="wenpai-row wenpai-row--tight">
			<select id="wpbridge-batch-source" aria-label="<?php esc_attr_e( '批量目标更新源', 'wpbridge' ); ?>">
				<?php foreach ( $wpbridge_source_choices as $wpbridge_bsk => $wpbridge_bsl ) : ?>
					<?php if ( 'default' === $wpbridge_bsk || 'disabled' === $wpbridge_bsk ) { continue; } ?>
					<option value="<?php echo esc_attr( (string) $wpbridge_bsk ); ?>"><?php echo esc_html( (string) $wpbridge_bsl ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="button" class="btn btn-secondary btn-sm" data-wpbridge-batch-action="set_source"><?php esc_html_e( '应用更新源', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-batch-action="disable"><?php esc_html_e( '暂停更新', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-batch-action="reset_default"><?php esc_html_e( '恢复默认', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-batch-clear><?php esc_html_e( '取消', 'wpbridge' ); ?></button>
		</div>
	</div>

	<div class="wenpai-view-panes" data-wenpai-panes="projects">
		<div class="wenpai-view-pane" role="tabpanel" data-wenpai-pane="plugins">
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic value inside $wpbridge_render_table is individually escaped.
			echo $wpbridge_render_table( $wpbridge_installed['plugins'], 'wpbridge-table-plugins' );
			?>
		</div>
		<div class="wenpai-view-pane is-inactive" role="tabpanel" data-wenpai-pane="themes" inert>
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic value inside $wpbridge_render_table is individually escaped.
			echo $wpbridge_render_table( $wpbridge_installed['themes'], 'wpbridge-table-themes' );
			?>
		</div>
	</div>
	<p class="wpbridge-filter-none" id="wpbridge-ext-empty-hint" hidden><?php esc_html_e( '当前筛选条件下没有匹配的扩展。', 'wpbridge' ); ?></p>
	<?php
	$wpbridge_proj_wpbee_active = SuiteIntegration::is_wpbee_active();
	if ( ! $wpbridge_proj_wl && $wpbridge_proj_wpbee_active ) {
		\Wenpai_Admin_UI::card_foot(
			[
				'meta'    => __( '已联动文派小蜜蜂 · 多站远程批量升级将自动跳过本站已锁定版本', 'wpbridge' ),
				'actions' => [
					[
						'label'   => __( '打开小蜜蜂', 'wpbridge' ),
						'href'    => SuiteIntegration::wpbee_settings_url(),
						'variant' => 'ghost',
					],
				],
				'start'   => true,
			]
		);
	} elseif ( ! $wpbridge_proj_wl ) {
		\Wenpai_Admin_UI::card_foot(
			[
				'meta'    => __( '多站点统一巡检、批量升级与跨站版本锁定可配合文派小蜜蜂使用', 'wpbridge' ),
				'actions' => [
					[
						'label'   => __( '了解文派小蜜蜂 ↗', 'wpbridge' ),
						'href'    => \Wenpai_Admin_UI::outbound_url( 'https://wpbee.com', 'wpbridge', 'projects_wpbee', [ 'whitelabel' => $wpbridge_proj_wl ] ),
						'target'  => '_blank',
						'variant' => 'ghost',
					],
				],
				'start'   => true,
			]
		);
	}
	\Wenpai_Admin_UI::card_close();
	?>
</div>
