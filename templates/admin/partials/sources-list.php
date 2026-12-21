<?php
/**
 * 更新源列表部分模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var SourceModel[]  $sources         所有更新源（来自 SourceManager）
 * @var SourceRegistry $source_registry 源注册表
 * @var array          $health_status   健康状态（来自 main.php）
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;
use WPBridge\Core\SourceRegistry;
use WPBridge\UpdateSource\SourceType;

$has_ui = class_exists( '\\Wenpai_Admin_UI', false );

// 获取 SourceRegistry 中的供应商源
$_registry      = new SourceRegistry();
$_registry_all  = $_registry->get_all();
$vendor_sources = array_filter( $_registry_all, static fn( $s ) => ( $s['type'] ?? '' ) === SourceRegistry::TYPE_VENDOR );

// 自定义源（非预设、非内联）
$custom_sources = array_filter( $sources, static fn( $s ) => ! $s->is_preset && ! $s->is_inline );

// 预设源
$preset_sources = array_filter( $sources, static fn( $s ) => $s->is_preset );

// 统计
$total_count   = count( $preset_sources ) + count( $custom_sources ) + count( $vendor_sources );
$enabled_count = 0;
foreach ( $preset_sources as $s ) {
	if ( $s->enabled ) {
		++$enabled_count;
	}
}
foreach ( $custom_sources as $s ) {
	if ( $s->enabled ) {
		++$enabled_count;
	}
}
foreach ( $vendor_sources as $vs ) {
	if ( ! empty( $vs['enabled'] ) ) {
		++$enabled_count;
	}
}

// 渲染单个源行的测试状态
$render_test_status = static function ( string $source_id, bool $enabled ) use ( $health_status ): void {
	if ( ! $enabled ) {
		return;
	}
	$status = $health_status[ $source_id ] ?? null;
	if ( $status && is_array( $status ) ) {
		$s       = $status['status'] ?? 'unknown';
		$classes = [
			'healthy'  => 'wpbridge-badge-success',
			'degraded' => 'wpbridge-badge-warning',
			'failed'   => 'wpbridge-badge-danger',
		];
		$labels  = [
			'healthy'  => __( '正常', 'wpbridge' ),
			'degraded' => __( '降级', 'wpbridge' ),
			'failed'   => __( '失败', 'wpbridge' ),
		];
		echo '<span class="wpbridge-badge ' . esc_attr( $classes[ $s ] ?? '' ) . '">' . esc_html( $labels[ $s ] ?? $s ) . '</span>';
		if ( ! empty( $status['response_time'] ) ) {
			echo '<span class="wpbridge-source-test-time">' . esc_html( (string) $status['response_time'] ) . 'ms</span>';
		}
	}
};
?>

<div class="wpbridge-sources-section wenpai-stack">
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '更新源列表', 'wpbridge' ),
				'desc'  => sprintf(
					/* translators: 1: total count, 2: enabled count */
					__( '共 %1$d 个更新源，%2$d 个已启用。', 'wpbridge' ),
					absint( $total_count ),
					absint( $enabled_count )
				),
				'icon'  => 'cloud',
			]
		);
	}
	?>
	<!-- 工具栏 -->
	<div class="wpbridge-toolbar">
		<div class="wpbridge-toolbar-left">
			<span class="wpbridge-toolbar-info">
				<?php
				printf(
					/* translators: 1: total count, 2: enabled count */
					esc_html__( '共 %1$d 个更新源，%2$d 个已启用', 'wpbridge' ),
					absint( $total_count ),
					absint( $enabled_count )
				);
				?>
			</span>
		</div>
		<div class="wpbridge-toolbar-right">
			<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-test-all-sources">
				<?php esc_html_e( '测试全部', 'wpbridge' ); ?>
			</button>
			<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-btn-sm" id="wpbridge-show-add-source">
				<?php esc_html_e( '添加更新源', 'wpbridge' ); ?>
			</button>
		</div>
	</div>

	<!-- 内联添加表单（默认隐藏） -->
	<div class="wpbridge-add-source-form wpbridge-hidden" id="wpbridge-add-source-form">
		<div class="wpbridge-add-source-card">
			<div class="wpbridge-add-source-header">
				<span><?php esc_html_e( '添加更新源', 'wpbridge' ); ?></span>
			</div>
			<div class="wpbridge-add-source-body">
				<div class="wpbridge-add-source-row">
					<label class="wpbridge-add-source-label" for="wpbridge-new-source-url">
						<?php esc_html_e( '地址', 'wpbridge' ); ?>
						<span class="required">*</span>
						<?php
						if ( $has_ui ) {
							\Wenpai_Admin_UI::tip( __( '支持 GitHub、GitLab、Gitee、菲码源库（feiCode）仓库，以及 JSON API、ZIP 包与 Bridge API 端点，系统会自动识别类型。', 'wpbridge' ) );
						}
						?>
					</label>
					<div class="wpbridge-add-source-field">
						<input type="url" id="wpbridge-new-source-url" class="wpbridge-form-input"
								placeholder="<?php esc_attr_e( 'https://github.com/owner/repo 或 JSON/ZIP 地址', 'wpbridge' ); ?>"
								autocomplete="off">
					</div>
				</div>
				<div class="wpbridge-add-source-row">
					<label class="wpbridge-add-source-label" for="wpbridge-new-source-token"><?php esc_html_e( '访问令牌', 'wpbridge' ); ?></label>
					<div class="wpbridge-add-source-field">
						<input type="password" id="wpbridge-new-source-token" class="wpbridge-form-input"
								placeholder="<?php esc_attr_e( '私有仓库填写，公开仓库留空', 'wpbridge' ); ?>"
								autocomplete="new-password">
					</div>
				</div>
			</div>
			<div class="wpbridge-add-source-footer">
				<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-btn-sm" id="wpbridge-submit-source">
					<?php esc_html_e( '添加', 'wpbridge' ); ?>
				</button>
				<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm" id="wpbridge-cancel-add-source">
					<?php esc_html_e( '取消', 'wpbridge' ); ?>
				</button>
			</div>
		</div>
	</div>

	<!-- 源列表 -->
	<div class="wpbridge-source-list">
		<?php if ( 0 === $total_count ) : ?>
			<?php
			if ( $has_ui ) {
				\Wenpai_Admin_UI::empty_state(
					[
						'text' => __( '尚未添加更新源', 'wpbridge' ),
						'meta' => __( '点击上方「添加更新源」连接私有仓库或自托管服务器，或在「供应商」页激活商城连接。', 'wpbridge' ),
					]
				);
			}
			?>
		<?php else : ?>

			<?php if ( ! empty( $preset_sources ) ) : ?>
				<div class="wpbridge-source-group">
					<div class="wpbridge-source-group-header"><?php esc_html_e( '预设源', 'wpbridge' ); ?></div>
					<?php foreach ( $preset_sources as $source ) : ?>
						<div class="wpbridge-source-list-item <?php echo $source->enabled ? '' : 'wpbridge-source-disabled'; ?>" data-source-id="<?php echo esc_attr( $source->id ); ?>">
							<div class="wpbridge-source-list-info">
								<div class="wpbridge-source-list-name">
									<?php echo esc_html( $source->name ); ?>
									<span class="wpbridge-badge wpbridge-badge-type"><?php echo esc_html( SourceType::get_label( $source->type ) ); ?></span>
								</div>
								<div class="wpbridge-source-list-meta">
									<span class="wpbridge-source-list-url"><?php echo esc_html( $source->api_url ); ?></span>
									<span class="wpbridge-source-test-status"><?php $render_test_status( $source->id, $source->enabled ); ?></span>
								</div>
							</div>
							<div class="wpbridge-source-list-actions">
								<button type="button"
										class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-test-single-source"
										data-source-id="<?php echo esc_attr( $source->id ); ?>"
										<?php disabled( ! $source->enabled ); ?>
										title="<?php esc_attr_e( '测试连通性', 'wpbridge' ); ?>">
									<?php esc_html_e( '测试', 'wpbridge' ); ?>
								</button>
								<label class="wpbridge-toggle wpbridge-toggle-sm">
									<input type="checkbox" class="wpbridge-toggle-source"
											<?php checked( $source->enabled ); ?>
											data-source-id="<?php echo esc_attr( $source->id ); ?>">
									<span class="wpbridge-toggle-track"></span>
								</label>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $vendor_sources ) ) : ?>
				<div class="wpbridge-source-group">
					<div class="wpbridge-source-group-header"><?php esc_html_e( '供应商', 'wpbridge' ); ?></div>
					<?php foreach ( $vendor_sources as $vs ) : ?>
						<div class="wpbridge-source-list-item" data-source-id="<?php echo esc_attr( $vs['source_key'] ); ?>">
							<div class="wpbridge-source-list-info">
								<div class="wpbridge-source-list-name">
									<?php echo esc_html( $vs['name'] ?? '' ); ?>
									<span class="wpbridge-badge wpbridge-badge-vendor"><?php esc_html_e( '供应商', 'wpbridge' ); ?></span>
								</div>
								<div class="wpbridge-source-list-meta">
									<span class="wpbridge-source-list-url"><?php echo esc_html( $vs['api_url'] ?? '' ); ?></span>
								</div>
							</div>
							<div class="wpbridge-source-list-actions">
								<label class="wpbridge-toggle wpbridge-toggle-sm">
									<input type="checkbox" class="wpbridge-toggle-source"
											<?php checked( ! empty( $vs['enabled'] ) ); ?>
											data-source-id="<?php echo esc_attr( $vs['source_key'] ); ?>">
									<span class="wpbridge-toggle-track"></span>
								</label>
								<span class="wpbridge-source-list-hint"><?php esc_html_e( '由供应商管理', 'wpbridge' ); ?></span>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $custom_sources ) ) : ?>
				<div class="wpbridge-source-group">
					<div class="wpbridge-source-group-header"><?php esc_html_e( '自定义源', 'wpbridge' ); ?></div>
					<?php foreach ( $custom_sources as $source ) : ?>
						<div class="wpbridge-source-list-item <?php echo $source->enabled ? '' : 'wpbridge-source-disabled'; ?>" data-source-id="<?php echo esc_attr( $source->id ); ?>">
							<div class="wpbridge-source-list-info">
								<div class="wpbridge-source-list-name">
									<?php echo esc_html( $source->name ?: $source->id ); ?>
									<span class="wpbridge-badge wpbridge-badge-type"><?php echo esc_html( SourceType::get_label( $source->type ) ); ?></span>
								</div>
								<div class="wpbridge-source-list-meta">
									<span class="wpbridge-source-list-url"><?php echo esc_html( $source->api_url ); ?></span>
									<span class="wpbridge-source-test-status"><?php $render_test_status( $source->id, $source->enabled ); ?></span>
								</div>
							</div>
							<div class="wpbridge-source-list-actions">
								<button type="button"
										class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-test-single-source"
										data-source-id="<?php echo esc_attr( $source->id ); ?>"
										<?php disabled( ! $source->enabled ); ?>
										title="<?php esc_attr_e( '测试连通性', 'wpbridge' ); ?>">
									<?php esc_html_e( '测试', 'wpbridge' ); ?>
								</button>
								<label class="wpbridge-toggle wpbridge-toggle-sm">
									<input type="checkbox" class="wpbridge-toggle-source"
											<?php checked( $source->enabled ); ?>
											data-source-id="<?php echo esc_attr( $source->id ); ?>">
									<span class="wpbridge-toggle-track"></span>
								</label>
								<a href="<?php echo esc_url( AdminPage::page_url( [ 'action' => 'edit', 'source' => $source->id ] ) ); ?>"
									class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm"
									title="<?php esc_attr_e( '编辑', 'wpbridge' ); ?>">
									<?php esc_html_e( '编辑', 'wpbridge' ); ?>
								</a>
								<button type="button" class="wpbridge-btn wpbridge-btn-danger wpbridge-btn-sm wpbridge-delete-source"
										data-source-id="<?php echo esc_attr( $source->id ); ?>"
										title="<?php esc_attr_e( '删除', 'wpbridge' ); ?>">
									<?php esc_html_e( '删除', 'wpbridge' ); ?>
								</button>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

		<?php endif; ?>
	</div>
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_close();
	}
	?>

	<!-- 删除确认表单（供自定义源删除使用） -->
	<form id="wpbridge-delete-form" method="post" class="wpbridge-hidden">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="delete_source">
		<input type="hidden" name="source_id" id="wpbridge-delete-source-id" value="">
	</form>
</div>
