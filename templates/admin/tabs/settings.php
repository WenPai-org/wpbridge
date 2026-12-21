<?php
/**
 * 设置 Tab 内容（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $settings 设置
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$has_ui = class_exists( '\\Wenpai_Admin_UI', false );
?>

<form method="post" class="wpbridge-settings-form">
	<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
	<input type="hidden" name="wpbridge_action" value="save_settings">
	<input type="hidden" name="debug_mode" id="wpbridge-debug-hidden" value="<?php echo ! empty( $settings['debug_mode'] ) ? '1' : '0'; ?>">

	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '常规设置', 'wpbridge' ),
				'icon'  => 'settings',
			]
		);
	}
	?>
	<div class="wpbridge-settings-panel">
		<!-- 更新前备份 -->
		<div class="wpbridge-settings-row">
			<div class="wpbridge-settings-info">
				<h3 class="wpbridge-settings-title">
					<?php esc_html_e( '更新前备份', 'wpbridge' ); ?>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::tip( __( '在升级插件或主题前自动创建本地备份，异常时可一键回滚至上一版本。', 'wpbridge' ) );
					}
					?>
				</h3>
			</div>
			<label class="wpbridge-toggle">
				<input type="checkbox" name="backup_enabled" value="1" <?php checked( $settings['backup_enabled'] ?? true ); ?>>
				<span class="wpbridge-toggle-track"></span>
			</label>
		</div>

		<!-- 缓存时间 -->
		<div class="wpbridge-settings-row">
			<div class="wpbridge-settings-info">
				<h3 class="wpbridge-settings-title">
					<?php esc_html_e( '缓存时间', 'wpbridge' ); ?>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::tip( __( '更新检查结果的缓存有效期。较长缓存减少外部请求，较短缓存更快发现新版本。', 'wpbridge' ) );
					}
					?>
				</h3>
			</div>
			<select name="cache_ttl" class="wpbridge-form-select wpbridge-form-input-md">
				<option value="3600" <?php selected( $settings['cache_ttl'] ?? 43200, 3600 ); ?>>
					<?php esc_html_e( '1 小时', 'wpbridge' ); ?>
				</option>
				<option value="21600" <?php selected( $settings['cache_ttl'] ?? 43200, 21600 ); ?>>
					<?php esc_html_e( '6 小时', 'wpbridge' ); ?>
				</option>
				<option value="43200" <?php selected( $settings['cache_ttl'] ?? 43200, 43200 ); ?>>
					<?php esc_html_e( '12 小时（推荐）', 'wpbridge' ); ?>
				</option>
				<option value="86400" <?php selected( $settings['cache_ttl'] ?? 43200, 86400 ); ?>>
					<?php esc_html_e( '24 小时', 'wpbridge' ); ?>
				</option>
			</select>
		</div>

		<!-- 请求超时 -->
		<div class="wpbridge-settings-row">
			<div class="wpbridge-settings-info">
				<h3 class="wpbridge-settings-title">
					<?php esc_html_e( '请求超时', 'wpbridge' ); ?>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::tip( __( '请求远程更新源的超时时间（5-60 秒），网络较慢时可适当调高。', 'wpbridge' ) );
					}
					?>
				</h3>
			</div>
			<div class="wpbridge-inline-group">
				<input type="number"
						name="request_timeout"
						value="<?php echo esc_attr( (string) ( $settings['request_timeout'] ?? 10 ) ); ?>"
						min="5"
						max="60"
						class="wpbridge-form-input wpbridge-form-input-sm">
				<span class="wpbridge-text-muted"><?php esc_html_e( '秒', 'wpbridge' ); ?></span>
			</div>
		</div>

		<!-- Tier 0 核心更新通道状态（只读声明） -->
		<div class="wpbridge-settings-row">
			<div class="wpbridge-settings-info">
				<h3 class="wpbridge-settings-title">
					<?php esc_html_e( '核心更新通道', 'wpbridge' ); ?>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::tip( __( '文派云桥内置核心更新服务（wpbridge_updates），保障插件自身更新与安全校验，支持接入企业私有镜像。', 'wpbridge' ) );
					}
					?>
				</h3>
				<p class="wpbridge-settings-desc"><code>https://updates.wenpai.net</code></p>
			</div>
			<?php
			if ( $has_ui ) {
				\Wenpai_Admin_UI::pill(
					[
						'text'  => __( '核心必选', 'wpbridge' ),
						'state' => 'ok',
					]
				);
			}
			?>
		</div>
	</div>
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_foot(
			[
				'actions' => [
					[
						'label'   => __( '保存设置', 'wpbridge' ),
						'variant' => 'primary',
						'type'    => 'submit',
					],
				],
			]
		);
		\Wenpai_Admin_UI::card_close();
	} else {
		?>
		<div class="wpbridge-form-actions">
			<button type="submit" class="wpbridge-btn wpbridge-btn-primary">
				<?php esc_html_e( '保存设置', 'wpbridge' ); ?>
			</button>
		</div>
		<?php
	}
	?>
</form>

<!-- 维护工具 -->
<?php
if ( $has_ui ) {
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '维护工具', 'wpbridge' ),
			'icon'  => 'tools',
		]
	);
}
?>
<div class="wpbridge-settings-panel">
	<div class="wpbridge-settings-row">
		<div class="wpbridge-settings-info">
			<h3 class="wpbridge-settings-title">
				<?php esc_html_e( '清除全部缓存', 'wpbridge' ); ?>
				<?php
				if ( $has_ui ) {
					\Wenpai_Admin_UI::tip( __( '清空全部更新源检查缓存，下次检查更新时重新向远程源拉取最新信息。', 'wpbridge' ) );
				}
				?>
			</h3>
		</div>
		<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-clear-cache">
			<?php esc_html_e( '清除缓存', 'wpbridge' ); ?>
		</button>
	</div>

	<div class="wpbridge-settings-row">
		<div class="wpbridge-settings-info">
			<h3 class="wpbridge-settings-title">
				<?php esc_html_e( '调试模式', 'wpbridge' ); ?>
				<?php
				if ( $has_ui ) {
					\Wenpai_Admin_UI::tip( __( '记录详细的请求与响应日志，仅在排查故障时临时开启，开启后日志显示在页面下方。', 'wpbridge' ) );
				}
				?>
			</h3>
		</div>
		<label class="wpbridge-toggle">
			<input type="checkbox" class="wpbridge-toggle-debug"
					<?php checked( $settings['debug_mode'] ?? false ); ?>>
			<span class="wpbridge-toggle-track"></span>
		</label>
	</div>
</div>
<?php
if ( $has_ui ) {
	\Wenpai_Admin_UI::card_close();
}
?>

<!-- 配置导入导出 -->
<?php
if ( $has_ui ) {
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '配置导入与导出', 'wpbridge' ),
			'icon'  => 'transfer',
		]
	);
}
?>
<div class="wpbridge-settings-panel">
	<div class="wpbridge-settings-row">
		<div class="wpbridge-settings-info">
			<h3 class="wpbridge-settings-title">
				<?php esc_html_e( '导出配置', 'wpbridge' ); ?>
				<?php
				if ( $has_ui ) {
					\Wenpai_Admin_UI::tip( __( '导出为 JSON 文件用于备份或迁移；默认自动剔除访问令牌与密钥。', 'wpbridge' ) );
				}
				?>
			</h3>
		</div>
		<div class="wpbridge-inline-group">
			<label class="wpbridge-import-export-label">
				<input type="checkbox" id="wpbridge-export-secrets">
				<?php esc_html_e( '包含敏感信息', 'wpbridge' ); ?>
			</label>
			<button type="button" class="wpbridge-btn wpbridge-btn-secondary" id="wpbridge-export-config">
				<?php esc_html_e( '导出', 'wpbridge' ); ?>
			</button>
		</div>
	</div>

	<div class="wpbridge-settings-row">
		<div class="wpbridge-settings-info">
			<h3 class="wpbridge-settings-title">
				<?php esc_html_e( '导入配置', 'wpbridge' ); ?>
				<?php
				if ( $has_ui ) {
					\Wenpai_Admin_UI::tip( __( '从 JSON 配置文件恢复更新源与设置，可选择合并到现有配置或覆盖。', 'wpbridge' ) );
				}
				?>
			</h3>
		</div>
		<div class="wpbridge-inline-group">
			<label class="wpbridge-import-export-label">
				<input type="checkbox" id="wpbridge-import-merge" checked>
				<?php esc_html_e( '合并配置', 'wpbridge' ); ?>
			</label>
			<input type="file" id="wpbridge-import-file" accept=".json" class="wpbridge-hidden">
			<button type="button" class="wpbridge-btn wpbridge-btn-secondary" id="wpbridge-import-config">
				<?php esc_html_e( '导入', 'wpbridge' ); ?>
			</button>
		</div>
	</div>
</div>
<?php
if ( $has_ui ) {
	\Wenpai_Admin_UI::card_close();
}
?>
