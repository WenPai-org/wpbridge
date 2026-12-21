<?php
/**
 * 更新源列表兼容模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $sources 源列表
 * @var array $stats   统计信息
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;
use WPBridge\UpdateSource\SourceType;

$has_ui = class_exists( '\\Wenpai_Admin_UI', false );

AdminPage::render_shell_open( 'projects' );
if ( class_exists( '\\Wenpai_Admin_Shell', false ) ) {
	\Wenpai_Admin_Shell::page_head(
		__( '更新源列表', 'wpbridge' ),
		__( '查看并管理当前站点配置的全部更新源。', 'wpbridge' ),
		$has_ui
			? \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '添加更新源', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'action' => 'add' ] ),
					'variant' => 'primary',
				]
			)
			: ''
	);
}
?>

<div class="wpbridge-wrap wpbridge-content wenpai-stack">
	<?php settings_errors( 'wpbridge' ); ?>

	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::statbar(
			[
				'items' => [
					[ 'label' => __( '更新源总数', 'wpbridge' ), 'value' => (string) ( $stats['total'] ?? 0 ) ],
					[ 'label' => __( '已启用', 'wpbridge' ), 'value' => (string) ( $stats['enabled'] ?? 0 ) ],
				],
			]
		);
		\Wenpai_Admin_UI::card_open(
			[
				'title'      => __( '更新源', 'wpbridge' ),
				'icon'       => 'cloud',
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '清除缓存', 'wpbridge' ),
						'variant' => 'secondary',
						'class'   => 'wpbridge-clear-cache',
					]
				),
			]
		);
	}
	?>

	<table class="wp-list-table widefat fixed striped wpbridge-sources-table">
		<thead>
			<tr>
				<th class="column-status"><?php esc_html_e( '状态', 'wpbridge' ); ?></th>
				<th class="column-name"><?php esc_html_e( '名称', 'wpbridge' ); ?></th>
				<th class="column-type"><?php esc_html_e( '类型', 'wpbridge' ); ?></th>
				<th class="column-slug"><?php esc_html_e( 'Slug', 'wpbridge' ); ?></th>
				<th class="column-priority"><?php esc_html_e( '优先级', 'wpbridge' ); ?></th>
				<th class="column-actions"><?php esc_html_e( '操作', 'wpbridge' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $sources ) ) : ?>
				<tr>
					<td colspan="6" class="wpbridge-no-items">
						<?php esc_html_e( '尚未添加更新源', 'wpbridge' ); ?>
					</td>
				</tr>
			<?php else : ?>
				<?php foreach ( $sources as $source ) : ?>
					<?php $edit_url = AdminPage::page_url( [ 'action' => 'edit', 'source' => $source->id ] ); ?>
					<tr data-source-id="<?php echo esc_attr( $source->id ); ?>">
						<td class="column-status">
							<label class="wpbridge-toggle">
								<input type="checkbox"
										class="wpbridge-toggle-source"
										<?php checked( $source->enabled ); ?>
										data-source-id="<?php echo esc_attr( $source->id ); ?>">
								<span class="wpbridge-toggle-track"></span>
							</label>
						</td>
						<td class="column-name">
							<a href="<?php echo esc_url( $edit_url ); ?>">
								<?php echo esc_html( $source->name ?: $source->id ); ?>
							</a>
							<?php if ( $source->is_preset ) : ?>
								<span class="wpbridge-badge wpbridge-badge-preset"><?php esc_html_e( '预置', 'wpbridge' ); ?></span>
							<?php endif; ?>
							<div class="wpbridge-source-url">
								<?php echo esc_html( $source->api_url ); ?>
							</div>
						</td>
						<td class="column-type">
							<span class="wpbridge-type-badge wpbridge-type-<?php echo esc_attr( $source->type ); ?>">
								<?php echo esc_html( SourceType::get_label( $source->type ) ); ?>
							</span>
						</td>
						<td class="column-slug">
							<?php echo esc_html( $source->slug ?: __( '全部', 'wpbridge' ) ); ?>
						</td>
						<td class="column-priority">
							<?php echo esc_html( (string) $source->priority ); ?>
						</td>
						<td class="column-actions">
							<button type="button"
									class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-test-source"
									data-source-id="<?php echo esc_attr( $source->id ); ?>">
								<?php esc_html_e( '测试', 'wpbridge' ); ?>
							</button>
							<a href="<?php echo esc_url( $edit_url ); ?>"
								class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm">
								<?php esc_html_e( '编辑', 'wpbridge' ); ?>
							</a>
							<?php if ( ! $source->is_preset ) : ?>
								<button type="button"
										class="wpbridge-btn wpbridge-btn-danger wpbridge-btn-sm wpbridge-delete-source"
										data-source-id="<?php echo esc_attr( $source->id ); ?>">
									<?php esc_html_e( '删除', 'wpbridge' ); ?>
								</button>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_close();
	}
	?>

	<form id="wpbridge-delete-form" method="post" class="wpbridge-hidden">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="delete_source">
		<input type="hidden" name="source_id" id="wpbridge-delete-source-id" value="">
	</form>
</div>

<?php
AdminPage::render_shell_close();
