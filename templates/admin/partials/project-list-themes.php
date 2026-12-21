<?php
/**
 * 主题列表部分模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array             $installed_themes 已安装主题
 * @var array             $all_sources      所有可用源
 * @var ItemSourceManager $item_manager     项目配置管理器
 * @var DefaultsManager   $defaults_manager 默认规则管理器
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\VersionLock;

$current_theme      = wp_get_theme();
$current_theme_slug = $current_theme->get_stylesheet();
$version_lock       = VersionLock::get_instance();
$has_ui             = class_exists( '\\Wenpai_Admin_UI', false );

if ( $has_ui ) {
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '已安装主题', 'wpbridge' ),
			'icon'  => 'image',
		]
	);
}
?>

<!-- 批量操作工具栏 -->
<div class="wpbridge-toolbar">
	<div class="wpbridge-toolbar-left">
		<label class="wpbridge-checkbox-all">
			<input type="checkbox" id="wpbridge-select-all-themes">
			<span><?php esc_html_e( '全选', 'wpbridge' ); ?></span>
		</label>
		<select id="wpbridge-bulk-action-themes" class="wpbridge-select">
			<option value=""><?php esc_html_e( '批量操作', 'wpbridge' ); ?></option>
			<option value="set_source"><?php esc_html_e( '设置更新源', 'wpbridge' ); ?></option>
			<option value="reset_default"><?php esc_html_e( '重置为默认', 'wpbridge' ); ?></option>
			<option value="disable"><?php esc_html_e( '禁用更新', 'wpbridge' ); ?></option>
		</select>
		<select id="wpbridge-bulk-source-themes" class="wpbridge-select wpbridge-bulk-source-select wpbridge-hidden">
			<option value=""><?php esc_html_e( '选择更新源', 'wpbridge' ); ?></option>
			<?php foreach ( $all_sources as $source ) : ?>
				<option value="<?php echo esc_attr( $source['source_key'] ); ?>">
					<?php echo esc_html( $source['name'] ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm" id="wpbridge-apply-bulk-themes">
			<?php esc_html_e( '应用', 'wpbridge' ); ?>
		</button>
	</div>
	<div class="wpbridge-toolbar-right">
		<input type="search" class="wpbridge-search" id="wpbridge-search-themes" placeholder="<?php esc_attr_e( '搜索主题...', 'wpbridge' ); ?>" autocomplete="off">
	</div>
</div>

<!-- 主题列表 -->
<div class="wpbridge-project-list" id="wpbridge-themes-list">
	<?php if ( empty( $installed_themes ) ) : ?>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::empty_state(
				[
					'text' => __( '未检测到已安装主题', 'wpbridge' ),
					'meta' => __( '安装主题后，可在此指定自定义更新源或锁定版本。', 'wpbridge' ),
				]
			);
		}
		?>
	<?php else : ?>
		<?php
		foreach ( $installed_themes as $theme_slug => $theme ) :
			$item_key           = 'theme:' . $theme_slug;
			$config             = $item_manager->get( $item_key );
			$mode               = $config['mode'] ?? ItemSourceManager::MODE_DEFAULT;
			$saved_url          = '';
			$has_saved_token    = false;
			$vendor_source_name = '';

			if ( ItemSourceManager::MODE_CUSTOM === $mode && ! empty( $config['source_ids'] ) ) {
				$first_source_key = array_key_first( $config['source_ids'] );
				$saved_source     = $source_registry->get( $first_source_key );
				if ( $saved_source ) {
					$saved_url       = $saved_source['api_url'] ?? '';
					$has_saved_token = ! empty( $saved_source['auth_secret_ref'] );
				}
				foreach ( $config['source_ids'] as $sk => $pri ) {
					if ( strpos( $sk, 'vendor_' ) === 0 ) {
						$vs                 = $source_registry->get( $sk );
						$vendor_source_name = $vs['name'] ?? '';
						break;
					}
				}
			}

			$is_active = $theme_slug === $current_theme_slug;
			$lock_info = $version_lock->get( $item_key );
			$is_locked = null !== $lock_info;
			?>
			<div class="wpbridge-project-item" data-item-key="<?php echo esc_attr( $item_key ); ?>" data-item-type="theme">
				<div class="wpbridge-project-checkbox">
					<input type="checkbox" class="wpbridge-project-select" value="<?php echo esc_attr( $item_key ); ?>">
				</div>

				<button type="button" class="wpbridge-btn wpbridge-btn-icon wpbridge-project-expand"
						data-item-key="<?php echo esc_attr( $item_key ); ?>"
						title="<?php esc_attr_e( '展开配置', 'wpbridge' ); ?>"
						aria-label="<?php esc_attr_e( '展开配置', 'wpbridge' ); ?>">
					<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>

				<div class="wpbridge-project-thumbnail">
					<?php
					$screenshot = $theme->get_screenshot();
					if ( $screenshot ) :
						$screenshot_url = $theme->get_stylesheet_directory_uri() . '/' . basename( $screenshot );
						?>
						<img loading="lazy" src="<?php echo esc_url( $screenshot_url ); ?>" alt="<?php echo esc_attr( $theme->get( 'Name' ) ); ?>">
					<?php else : ?>
						<span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span>
					<?php endif; ?>
				</div>

				<div class="wpbridge-project-info">
					<div class="wpbridge-project-name">
						<?php echo esc_html( $theme->get( 'Name' ) ); ?>
						<?php if ( $is_active ) : ?>
							<span class="wpbridge-badge wpbridge-badge-success"><?php esc_html_e( '当前主题', 'wpbridge' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="wpbridge-project-meta">
						<span class="wpbridge-project-version">v<?php echo esc_html( $theme->get( 'Version' ) ); ?></span>
						<span class="wpbridge-project-slug"><?php echo esc_html( $theme_slug ); ?></span>
						<?php if ( $theme->get( 'Author' ) ) : ?>
							<span class="wpbridge-project-author"><?php echo esc_html( $theme->get( 'Author' ) ); ?></span>
						<?php endif; ?>
					</div>
				</div>

				<div class="wpbridge-project-status">
					<?php if ( $is_locked ) : ?>
						<span class="wpbridge-status-badge wpbridge-status-locked wpbridge-version-lock-badge"
								data-item-key="<?php echo esc_attr( $item_key ); ?>"
								title="<?php echo esc_attr( VersionLock::get_type_label( $lock_info['type'] ) ); ?>">
							<?php esc_html_e( '已锁定', 'wpbridge' ); ?>
						</span>
					<?php endif; ?>
					<?php if ( ItemSourceManager::MODE_DISABLED === $mode ) : ?>
						<span class="wpbridge-status-badge wpbridge-status-disabled">
							<?php esc_html_e( '已禁用', 'wpbridge' ); ?>
						</span>
						<?php
					elseif ( ItemSourceManager::MODE_CUSTOM === $mode ) :
						if ( $vendor_source_name ) :
							?>
							<span class="wpbridge-status-badge wpbridge-status-vendor">
								<?php echo esc_html( $vendor_source_name ); ?>
							</span>
						<?php else : ?>
							<span class="wpbridge-status-badge wpbridge-status-custom">
								<?php esc_html_e( '自定义', 'wpbridge' ); ?>
							</span>
						<?php endif; ?>
					<?php else : ?>
						<span class="wpbridge-status-badge wpbridge-status-default">
							<?php esc_html_e( '默认', 'wpbridge' ); ?>
						</span>
					<?php endif; ?>
				</div>

				<!-- 内联配置面板（默认折叠） -->
				<div class="wpbridge-project-config-panel wpbridge-hidden" data-item-key="<?php echo esc_attr( $item_key ); ?>">
					<?php if ( ! empty( $vendor_source_name ) ) : ?>
					<div class="wpbridge-config-row">
						<label class="wpbridge-config-label"><?php esc_html_e( '更新地址', 'wpbridge' ); ?></label>
						<div class="wpbridge-config-field">
							<input type="text" class="wpbridge-form-input wpbridge-input-readonly" readonly
									value="<?php echo esc_attr( $vendor_source_name ); ?>">
							<p class="wpbridge-form-help"><?php esc_html_e( '由供应商接管更新，如需改用自定义源请先在「供应商」页取消接管。', 'wpbridge' ); ?></p>
						</div>
					</div>
					<?php else : ?>
					<div class="wpbridge-config-row">
						<label class="wpbridge-config-label">
							<?php esc_html_e( '更新地址', 'wpbridge' ); ?>
							<?php
							if ( $has_ui ) {
								\Wenpai_Admin_UI::tip( __( '粘贴 Git 仓库、JSON API 或 ZIP 下载地址，保存时会自动识别类型。', 'wpbridge' ) );
							}
							?>
						</label>
						<div class="wpbridge-config-field">
							<input type="url" class="wpbridge-form-input wpbridge-inline-url"
									data-item-key="<?php echo esc_attr( $item_key ); ?>"
									value="<?php echo esc_attr( $saved_url ); ?>"
									placeholder="https://github.com/owner/repo"
									autocomplete="off">
						</div>
					</div>
					<?php endif; ?>
					<div class="wpbridge-config-row">
						<label class="wpbridge-config-label"><?php esc_html_e( '访问令牌', 'wpbridge' ); ?></label>
						<div class="wpbridge-config-field">
							<input type="password" class="wpbridge-form-input wpbridge-inline-token"
									data-item-key="<?php echo esc_attr( $item_key ); ?>"
									placeholder="<?php echo $has_saved_token ? esc_attr__( '已保存（留空保持不变）', 'wpbridge' ) : esc_attr__( '可选，用于私有仓库', 'wpbridge' ); ?>"
									autocomplete="new-password">
						</div>
					</div>
					<!-- 版本锁定 -->
					<div class="wpbridge-config-row">
						<label class="wpbridge-config-label">
							<?php esc_html_e( '版本锁定', 'wpbridge' ); ?>
							<?php
							if ( $has_ui ) {
								\Wenpai_Admin_UI::tip( __( '锁定后将阻止 WordPress 提示或自动安装此主题的新版本。', 'wpbridge' ) );
							}
							?>
						</label>
						<div class="wpbridge-config-field">
							<div class="wpbridge-version-lock-controls" data-item-key="<?php echo esc_attr( $item_key ); ?>" data-current-version="<?php echo esc_attr( $theme->get( 'Version' ) ); ?>">
								<?php if ( $is_locked ) : ?>
									<span class="wpbridge-lock-status">
										<?php echo esc_html( VersionLock::get_type_label( $lock_info['type'] ) ); ?>
										<?php if ( ! empty( $lock_info['version'] ) ) : ?>
											(v<?php echo esc_html( $lock_info['version'] ); ?>)
										<?php endif; ?>
									</span>
									<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-unlock-version"
											data-item-key="<?php echo esc_attr( $item_key ); ?>">
										<?php esc_html_e( '解锁', 'wpbridge' ); ?>
									</button>
								<?php else : ?>
									<select class="wpbridge-form-input wpbridge-lock-type-select">
										<option value=""><?php esc_html_e( '不锁定', 'wpbridge' ); ?></option>
										<option value="current"><?php esc_html_e( '锁定当前版本', 'wpbridge' ); ?></option>
									</select>
									<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-lock-version wpbridge-hidden"
											data-item-key="<?php echo esc_attr( $item_key ); ?>">
										<?php esc_html_e( '锁定', 'wpbridge' ); ?>
									</button>
								<?php endif; ?>
							</div>
						</div>
					</div>
					<div class="wpbridge-config-actions">
						<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-btn-sm wpbridge-save-inline"
								data-item-key="<?php echo esc_attr( $item_key ); ?>">
							<?php esc_html_e( '保存', 'wpbridge' ); ?>
						</button>
						<?php if ( ItemSourceManager::MODE_DEFAULT !== $mode ) : ?>
						<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-reset-default"
								data-item-key="<?php echo esc_attr( $item_key ); ?>">
							<?php esc_html_e( '重置为默认', 'wpbridge' ); ?>
						</button>
						<?php endif; ?>
						<?php if ( ItemSourceManager::MODE_DISABLED === $mode ) : ?>
						<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-enable-update"
								data-item-key="<?php echo esc_attr( $item_key ); ?>">
							<?php esc_html_e( '启用更新', 'wpbridge' ); ?>
						</button>
						<?php else : ?>
						<button type="button" class="wpbridge-btn wpbridge-btn-danger wpbridge-btn-sm wpbridge-disable-update"
								data-item-key="<?php echo esc_attr( $item_key ); ?>">
							<?php esc_html_e( '禁用更新', 'wpbridge' ); ?>
						</button>
						<?php endif; ?>
					</div>
				</div>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>
</div>

<?php
if ( $has_ui ) {
	\Wenpai_Admin_UI::card_close();
}
?>
