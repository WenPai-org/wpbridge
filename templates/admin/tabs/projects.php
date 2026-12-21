<?php
/**
 * 插件与主题页模板（真实来源识别 + 多选批量路由 + 行内直连/锁版/快照回退工作台）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\ViewData;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_registry       = new SourceRegistry();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_installed      = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
$wpbridge_source_choices = ViewData::source_choices( $wpbridge_settings, $wpbridge_registry, $wpbridge_source_manager );
$wpbridge_inline_types   = [
	SourceType::WENPAI_GIT => SourceType::get_label( SourceType::WENPAI_GIT ),
	SourceType::GITHUB     => SourceType::get_label( SourceType::GITHUB ),
	SourceType::GITLAB     => SourceType::get_label( SourceType::GITLAB ),
	SourceType::GITEE      => SourceType::get_label( SourceType::GITEE ),
	SourceType::JSON       => SourceType::get_label( SourceType::JSON ),
	SourceType::ZIP        => SourceType::get_label( SourceType::ZIP ),
];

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
	$wpbridge_source_choices,
	$wpbridge_inline_types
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
	<div class="wpbridge-table-wrap">
		<table class="wenpai-table wpbridge-ext-table" id="<?php echo esc_attr( $table_id ); ?>">
			<thead>
				<tr>
					<th class="wpbridge-col-check">
						<input type="checkbox" class="wpbridge-check-all" data-wpbridge-check-all aria-label="<?php esc_attr_e( '全选当前列表', 'wpbridge' ); ?>" />
					</th>
					<th><?php esc_html_e( '扩展名称', 'wpbridge' ); ?></th>
					<th><?php esc_html_e( '版本', 'wpbridge' ); ?></th>
					<th><?php esc_html_e( '当前更新来源', 'wpbridge' ); ?></th>
					<th class="wpbridge-col-ops"><?php esc_html_e( '管理', 'wpbridge' ); ?></th>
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
					$lock_ver   = (string) ( $lock_info['version'] ?? $it['version'] );
					$search_hay = strtolower( (string) $it['title'] . ' ' . (string) $it['slug'] . ' ' . (string) $it['source_label'] );
					$state_tags = $bucket . ( $locked ? ' locked' : '' ) . ( (int) $it['backup_count'] > 0 ? ' backup' : '' );

					$choices = $wpbridge_source_choices;
					if ( 'default' === $current ) {
						$choices['default'] = (string) $it['source_label'];
					}
					if ( ! isset( $choices[ $current ] ) ) {
						$choices[ $current ] = (string) $it['source_label'];
					}
					?>
					<tr
						class="wpbridge-ext-row"
						data-wpbridge-ext-row
						data-wpbridge-buckets="<?php echo esc_attr( $state_tags ); ?>"
						data-wpbridge-search="<?php echo esc_attr( $search_hay ); ?>"
						data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"
					>
						<td class="wpbridge-col-check">
							<input
								type="checkbox"
								class="wpbridge-ext-check"
								data-wpbridge-ext-check
								value="<?php echo esc_attr( $item_key ); ?>"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: item title */ __( '选择 %s', 'wpbridge' ), (string) $it['title'] ) ); ?>"
							/>
						</td>
						<td>
							<span class="wpbridge-item-cell">
								<span class="wpbridge-item-title"><?php echo esc_html( (string) $it['title'] ); ?></span>
								<span class="wpbridge-slug-chip"><?php echo esc_html( (string) $it['slug'] ); ?></span>
							</span>
						</td>
						<td>
							<span class="wpbridge-ver-cell">
								<span class="wpbridge-ver-num"><?php echo esc_html( (string) $it['version'] ); ?></span>
								<?php if ( ! empty( $it['has_update'] ) ) : ?>
									<?php echo wp_kses_post( \Wenpai_Admin_UI::pill_html( [ 'text' => '-> ' . (string) $it['new_version'], 'state' => 'ok' ] ) ); ?>
								<?php elseif ( $locked ) : ?>
									<?php echo wp_kses_post( \Wenpai_Admin_UI::pill_html( [ 'text' => __( '已锁定', 'wpbridge' ), 'state' => 'warn' ] ) ); ?>
								<?php endif; ?>
							</span>
						</td>
						<td>
							<select
								class="wpbridge-source-select wpbridge-source-select--quiet<?php echo 'default' !== $current ? ' is-custom' : ''; ?>"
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
						<td class="wpbridge-col-ops">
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
										? sprintf( /* translators: %d: backups */ __( '管理 (%d 快照)', 'wpbridge' ), (int) $it['backup_count'] )
										: __( '管理', 'wpbridge' )
								);
								?>
							</button>
						</td>
					</tr>
					<tr id="<?php echo esc_attr( $drawer_id ); ?>" class="wpbridge-drawer-row" data-wpbridge-drawer-for="<?php echo esc_attr( $item_key ); ?>" hidden>
						<td colspan="5">
							<div class="wpbridge-item-drawer">
								<form class="wpbridge-drawer-col" data-wpbridge-form="item-inline-source">
									<input type="hidden" name="item_key" value="<?php echo esc_attr( $item_key ); ?>" />
									<div class="wpbridge-drawer-head"><?php esc_html_e( '专属直连源', 'wpbridge' ); ?></div>
									<input type="url" name="url" class="wpbridge-search-input" placeholder="https://feicode.com/team/plugin" required />
									<div class="wpbridge-drawer-inline">
										<select name="type" class="wpbridge-source-select">
											<?php foreach ( $wpbridge_inline_types as $tk => $tl ) : ?>
												<option value="<?php echo esc_attr( (string) $tk ); ?>"><?php echo esc_html( (string) $tl ); ?></option>
											<?php endforeach; ?>
										</select>
										<input type="password" name="token" class="wpbridge-search-input" placeholder="<?php esc_attr_e( '私有令牌（可选）', 'wpbridge' ); ?>" autocomplete="new-password" />
									</div>
									<div class="wpbridge-action-bar">
										<button type="submit" class="btn btn-secondary btn-sm"><?php esc_html_e( '绑定直连源', 'wpbridge' ); ?></button>
										<?php if ( 'default' !== $current ) : ?>
											<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="reset-item-source" data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"><?php esc_html_e( '恢复默认', 'wpbridge' ); ?></button>
										<?php endif; ?>
									</div>
								</form>

								<form class="wpbridge-drawer-col" data-wpbridge-form="item-lock">
									<input type="hidden" name="item_key" value="<?php echo esc_attr( $item_key ); ?>" />
									<div class="wpbridge-drawer-head"><?php esc_html_e( '版本锁定', 'wpbridge' ); ?></div>
									<div class="wpbridge-drawer-inline">
										<select name="lock_type" class="wpbridge-source-select">
											<option value="current"<?php selected( $lock_type, 'current' ); ?>><?php esc_html_e( '锁定当前版本', 'wpbridge' ); ?></option>
											<option value="specific"<?php selected( $lock_type, 'specific' ); ?>><?php esc_html_e( '锁定上限版本', 'wpbridge' ); ?></option>
										</select>
										<input type="text" name="version" class="wpbridge-search-input" value="<?php echo esc_attr( $lock_ver ); ?>" placeholder="<?php echo esc_attr( (string) $it['version'] ); ?>" />
									</div>
									<div class="wpbridge-action-bar">
										<button type="submit" class="btn btn-secondary btn-sm"><?php echo esc_html( $locked ? __( '更新锁定', 'wpbridge' ) : __( '保存锁定', 'wpbridge' ) ); ?></button>
										<?php if ( $locked ) : ?>
											<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="unlock-version" data-wpbridge-item-key="<?php echo esc_attr( $item_key ); ?>"><?php esc_html_e( '解除锁定', 'wpbridge' ); ?></button>
										<?php endif; ?>
									</div>
								</form>

								<div class="wpbridge-drawer-col">
									<div class="wpbridge-drawer-head"><?php esc_html_e( '升级快照与回退', 'wpbridge' ); ?></div>
									<div class="wpbridge-backup-list" data-wpbridge-backup-slot="<?php echo esc_attr( $item_key ); ?>">
										<span class="wpbridge-state-muted"><?php esc_html_e( '展开后自动加载本地快照…', 'wpbridge' ); ?></span>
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
	\Wenpai_Admin_Shell::page_head(
		__( '插件与主题', 'wpbridge' ),
		__( '查看每款扩展实际命中的更新渠道，支持多选批量改源、直连私有仓库、版本锁定与快照回退', 'wpbridge' ),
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
			'tip'               => __( '点击行首复选框可批量切换更新源；点击行尾「管理」可为单个扩展直连仓库、锁定版本或回退历史快照。', 'wpbridge' ),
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
	<div class="wpbridge-filter-bar">
		<div class="wpbridge-filter-pills" role="group" aria-label="<?php esc_attr_e( '按更新来源筛选', 'wpbridge' ); ?>">
			<?php
			$wpbridge_chips = [
				'all'    => __( '全部', 'wpbridge' ),
				'wenpai' => __( '文派开源', 'wpbridge' ),
				'vendor' => __( '商业商城', 'wpbridge' ),
				'custom' => __( '私有与声明源', 'wpbridge' ),
				'wporg'  => 'WordPress.org',
				'locked' => __( '已锁定', 'wpbridge' ),
				'paused' => __( '已暂停', 'wpbridge' ),
			];
			foreach ( $wpbridge_chips as $wpbridge_ck => $wpbridge_cl ) :
				$wpbridge_is_act = $wpbridge_init_filter === $wpbridge_ck;
				?>
				<button
					type="button"
					class="wpbridge-filter-chip<?php echo $wpbridge_is_act ? ' is-active' : ''; ?>"
					data-wpbridge-ext-filter="<?php echo esc_attr( $wpbridge_ck ); ?>"
					aria-pressed="<?php echo $wpbridge_is_act ? 'true' : 'false'; ?>"
				><?php echo esc_html( $wpbridge_cl ); ?></button>
			<?php endforeach; ?>
		</div>
		<div class="wpbridge-filter-search">
			<label class="screen-reader-text" for="wpbridge-ext-search"><?php esc_html_e( '搜索扩展名称、目录或来源', 'wpbridge' ); ?></label>
			<input type="search" id="wpbridge-ext-search" class="wpbridge-search-input" placeholder="<?php esc_attr_e( '搜索名称、目录或来源', 'wpbridge' ); ?>" data-wpbridge-ext-search />
		</div>
	</div>

	<div class="wpbridge-batch-bar" id="wpbridge-batch-bar" hidden>
		<span class="wpbridge-batch-bar__count" data-wpbridge-batch-count></span>
		<div class="wpbridge-row-controls">
			<select class="wpbridge-source-select" id="wpbridge-batch-source" aria-label="<?php esc_attr_e( '批量目标更新源', 'wpbridge' ); ?>">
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

	<?php
	?>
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
	<?php
	?>
	<p class="wpbridge-filter-empty" id="wpbridge-ext-empty-hint" hidden><?php esc_html_e( '当前筛选条件下没有匹配的扩展。', 'wpbridge' ); ?></p>
	<?php \Wenpai_Admin_UI::card_close(); ?>
</div>
