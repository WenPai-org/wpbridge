<?php
/**
 * 更新源编辑模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var \WPBridge\UpdateSource\SourceModel|null $source 源模型
 * @var array                                   $types  类型列表
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;

$is_edit = null !== $source;
$title   = $is_edit ? __( '编辑更新源', 'wpbridge' ) : __( '添加更新源', 'wpbridge' );
$has_ui  = class_exists( '\\Wenpai_Admin_UI', false );

// 当前类型判断
$current_type = $source->type ?? '';
$git_types    = [ 'github', 'gitlab', 'gitee' ];
$is_git_type  = in_array( $current_type, $git_types, true );
$is_vendor    = 'vendor' === $current_type;
$is_bridge    = 'bridge_server' === $current_type;

// 类型描述和输入提示配置
$type_hints = [
	'git'           => [
		'desc'        => __( '从 GitHub、GitLab 或 Gitee 仓库的 Release 获取更新，粘贴仓库地址即可自动识别平台。', 'wpbridge' ),
		'placeholder' => 'https://github.com/owner/repo',
	],
	'json'          => [
		'desc'        => __( '标准 JSON API 接口，兼容 WordPress 插件更新检查格式，可用 {slug} 变量匹配不同插件。', 'wpbridge' ),
		'placeholder' => 'https://updates.your-site.test/api/{slug}.json',
	],
	'zip'           => [
		'desc'        => __( '直接指向 ZIP 安装包的下载地址，适合手动托管的插件或主题。', 'wpbridge' ),
		'placeholder' => 'https://updates.your-site.test/packages/my-plugin-v1.2.3.zip',
	],
	'wenpai_git'    => [
		'desc'        => __( '菲码源库 (feiCode) 的 Release 更新，填写仓库地址。', 'wpbridge' ),
		'placeholder' => 'https://feicode.com/owner/repo',
	],
	'puc'           => [
		'desc'        => __( '兼容 Plugin Update Checker 的自建更新服务器。', 'wpbridge' ),
		'placeholder' => 'https://updates.your-site.test/puc/v5/check',
	],
	'bridge_server' => [
		'desc'        => __( '连接到另一个启用了 Bridge API 的 WordPress 站点，接收其分发的插件和主题更新。', 'wpbridge' ),
		'placeholder' => 'https://hub.your-site.test/wp-json/bridge/v1/',
	],
];

$back_url = AdminPage::page_url( [ 'tab' => 'projects', 'subtab' => 'sources' ] );

AdminPage::render_shell_open( 'projects' );
?>

<div class="wpbridge-wrap wpbridge-content wenpai-stack">
	<div class="wpbridge-editor-head wenpai-row">
		<a href="<?php echo esc_url( $back_url ); ?>" class="wpbridge-back-link" aria-label="<?php esc_attr_e( '返回云桥', 'wpbridge' ); ?>">
			<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
		</a>
		<h1 class="wenpai-h1"><?php echo esc_html( $title ); ?></h1>
	</div>

	<?php settings_errors( 'wpbridge' ); ?>

	<?php if ( $is_vendor && $has_ui ) : ?>
		<?php
		\Wenpai_Admin_UI::notice(
			[
				'level' => 'info',
				'text'  => __( '此更新源由供应商自动维护，无法手动编辑；如需调整请前往「供应商」页管理连接。', 'wpbridge' ),
			]
		);
		?>
	<?php endif; ?>

	<form method="post" class="wpbridge-editor-form wenpai-stack">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="save_source">
		<input type="hidden" name="source_id" value="<?php echo esc_attr( $source->id ?? '' ); ?>">

		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '更新源信息', 'wpbridge' ),
					'icon'  => 'cloud',
				]
			);
		}
		?>
		<div class="wpbridge-form-section">
			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-source-type">
					<?php esc_html_e( '类型', 'wpbridge' ); ?>
					<span class="required">*</span>
				</label>
				<div>
					<select name="type" id="wpbridge-source-type" class="wpbridge-form-select" <?php echo $is_vendor ? 'disabled' : ''; ?>>
						<option value="git" <?php selected( $is_git_type || ( empty( $current_type ) && ! $is_vendor ) ); ?>>
							<?php esc_html_e( 'Git 仓库', 'wpbridge' ); ?>
						</option>
						<option value="json" <?php selected( $current_type, 'json' ); ?>>
							<?php esc_html_e( 'JSON API', 'wpbridge' ); ?>
						</option>
						<option value="zip" <?php selected( $current_type, 'zip' ); ?>>
							<?php esc_html_e( 'ZIP 下载地址', 'wpbridge' ); ?>
						</option>
						<option value="wenpai_git" <?php selected( $current_type, 'wenpai_git' ); ?>>
							<?php esc_html_e( '菲码源库 (feiCode)', 'wpbridge' ); ?>
						</option>
						<option value="puc" <?php selected( $current_type, 'puc' ); ?>>
							<?php esc_html_e( 'PUC Server', 'wpbridge' ); ?>
						</option>
						<option value="bridge_server" <?php selected( $current_type, 'bridge_server' ); ?>>
							<?php esc_html_e( 'Bridge API (Hub 站点)', 'wpbridge' ); ?>
						</option>
						<?php if ( $is_vendor ) : ?>
						<option value="vendor" selected>
							<?php esc_html_e( '供应商', 'wpbridge' ); ?>
						</option>
						<?php endif; ?>
					</select>
					<p class="wpbridge-form-help" id="wpbridge-type-desc"></p>
				</div>
			</div>

			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-source-url">
					<?php esc_html_e( '地址', 'wpbridge' ); ?>
					<span class="required">*</span>
				</label>
				<div>
					<input type="url"
							name="api_url"
							id="wpbridge-source-url"
							value="<?php echo esc_url( $source->api_url ?? '' ); ?>"
							class="wpbridge-form-input wpbridge-input-full"
							required>
				</div>
			</div>

			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-source-name">
					<?php esc_html_e( '名称', 'wpbridge' ); ?>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::tip( __( '留空时自动从地址或仓库名提取。', 'wpbridge' ) );
					}
					?>
				</label>
				<div>
					<input type="text"
							name="name"
							id="wpbridge-source-name"
							value="<?php echo esc_attr( $source->name ?? '' ); ?>"
							class="wpbridge-form-input"
							placeholder="<?php esc_attr_e( '留空自动生成', 'wpbridge' ); ?>">
				</div>
			</div>
		</div>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_close();
		}
		?>

		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '匹配与认证', 'wpbridge' ),
					'icon'  => 'key',
				]
			);
		}
		?>
		<div class="wpbridge-form-section">
			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-match-mode">
					<?php esc_html_e( '匹配目标', 'wpbridge' ); ?>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::tip( __( '智能匹配会从仓库名或 URL 自动提取插件或主题标识；如需指定其他目录名可切为手动指定。', 'wpbridge' ) );
					}
					?>
				</label>
				<div>
					<?php
					$current_slug      = $source->slug ?? '';
					$current_item_type = $source->item_type ?? 'plugin';
					$match_mode        = empty( $current_slug ) ? 'auto' : 'manual';
					?>
					<select name="match_mode" id="wpbridge-match-mode" class="wpbridge-form-select">
						<option value="auto" <?php selected( $match_mode, 'auto' ); ?>>
							<?php esc_html_e( '智能匹配：从地址自动识别插件或主题', 'wpbridge' ); ?>
						</option>
						<option value="manual" <?php selected( $match_mode, 'manual' ); ?>>
							<?php esc_html_e( '手动指定', 'wpbridge' ); ?>
						</option>
					</select>
					<div id="wpbridge-manual-match" class="wpbridge-manual-match<?php echo 'auto' === $match_mode ? ' wpbridge-hidden' : ''; ?>">
						<div class="wenpai-row wenpai-row--tight">
							<select name="item_type" class="wpbridge-form-select wpbridge-select-auto" aria-label="<?php esc_attr_e( '项目类型', 'wpbridge' ); ?>">
								<option value="plugin" <?php selected( $current_item_type, 'plugin' ); ?>>
									<?php esc_html_e( '插件', 'wpbridge' ); ?>
								</option>
								<option value="theme" <?php selected( $current_item_type, 'theme' ); ?>>
									<?php esc_html_e( '主题', 'wpbridge' ); ?>
								</option>
							</select>
							<input type="text"
									name="slug"
									aria-label="<?php esc_attr_e( '插件或主题标识', 'wpbridge' ); ?>"
									value="<?php echo esc_attr( $current_slug ); ?>"
									class="wpbridge-form-input wpbridge-input-flex"
									placeholder="<?php esc_attr_e( 'my-plugin（留空匹配所有）', 'wpbridge' ); ?>">
						</div>
					</div>
				</div>
			</div>

			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-source-auth-token"><?php esc_html_e( '访问令牌', 'wpbridge' ); ?></label>
				<div>
					<input type="password"
							name="auth_token"
							id="wpbridge-source-auth-token"
							value="<?php echo esc_attr( ! empty( $source->auth_token ) ? '********' : '' ); ?>"
							class="wpbridge-form-input"
							autocomplete="new-password"
							placeholder="<?php echo esc_attr( ! empty( $source->auth_token ) ? __( '已设置（留空保持不变）', 'wpbridge' ) : __( '私有仓库填写，公开仓库留空', 'wpbridge' ) ); ?>">
				</div>
			</div>

			<div class="wpbridge-form-row" id="wpbridge-wenpai-pairing" role="group" aria-labelledby="wpbridge-wenpai-pairing-label"<?php echo $is_bridge ? '' : ' hidden'; ?>>
				<label class="wpbridge-form-label" id="wpbridge-wenpai-pairing-label"><?php esc_html_e( '文派账户', 'wpbridge' ); ?></label>
				<div class="wenpai-stack wenpai-stack--xs">
					<input type="url"
						name="license_server_url"
						aria-label="<?php esc_attr_e( '授权服务地址', 'wpbridge' ); ?>"
						value="<?php echo esc_url( $source->metadata['license_server_url'] ?? 'https://license.wenpai.net' ); ?>"
						class="wpbridge-form-input"
						placeholder="https://license.wenpai.net">
					<input type="password"
						name="update_pairing_code"
						aria-label="<?php esc_attr_e( '一次性连接码', 'wpbridge' ); ?>"
						value=""
						class="wpbridge-form-input"
						autocomplete="one-time-code"
						pattern="WPB1-[A-Za-z0-9_-]{43}"
						placeholder="<?php esc_attr_e( '粘贴 WooCommerce 我的账户中生成的一次性连接码', 'wpbridge' ); ?>">
					<p class="wpbridge-form-help">
						<?php
						if ( ! empty( $source->metadata['update_device_id'] ) ) {
							esc_html_e( '此站点已连接。留空不会改变现有设备授权；填写新连接码会轮换站点密钥。', 'wpbridge' );
						} else {
							esc_html_e( '连接码只能使用一次，站点私钥加密保存在本地，不会发送到授权服务。', 'wpbridge' );
						}
						?>
					</p>
				</div>
			</div>

			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-source-priority"><?php esc_html_e( '优先级', 'wpbridge' ); ?></label>
				<div>
					<?php
					$current_priority = $source->priority ?? 50;
					if ( $current_priority <= 20 ) {
						$priority_level = 'primary';
					} elseif ( $current_priority <= 60 ) {
						$priority_level = 'secondary';
					} else {
						$priority_level = 'fallback';
					}
					?>
					<select name="priority_level" id="wpbridge-source-priority" class="wpbridge-form-select">
						<option value="primary" <?php selected( $priority_level, 'primary' ); ?>>
							<?php esc_html_e( '首选：优先使用此源', 'wpbridge' ); ?>
						</option>
						<option value="secondary" <?php selected( $priority_level, 'secondary' ); ?>>
							<?php esc_html_e( '备选：首选不可用时使用', 'wpbridge' ); ?>
						</option>
						<option value="fallback" <?php selected( $priority_level, 'fallback' ); ?>>
							<?php esc_html_e( '兜底：其他源都不可用时使用', 'wpbridge' ); ?>
						</option>
					</select>
				</div>
			</div>

			<div class="wpbridge-form-row">
				<label class="wpbridge-form-label" for="wpbridge-source-enabled"><?php esc_html_e( '启用', 'wpbridge' ); ?></label>
				<div>
					<label class="wpbridge-toggle">
						<input type="checkbox" name="enabled" id="wpbridge-source-enabled" value="1" <?php checked( $source->enabled ?? true ); ?>>
						<span class="wpbridge-toggle-track"></span>
					</label>
				</div>
			</div>
		</div>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_foot(
				[
					'actions' => [
						[
							'label'   => __( '取消', 'wpbridge' ),
							'href'    => $back_url,
							'variant' => 'secondary',
						],
						[
							'label'   => $is_edit ? __( '保存更改', 'wpbridge' ) : __( '添加更新源', 'wpbridge' ),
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
					<?php echo esc_html( $is_edit ? __( '保存更改', 'wpbridge' ) : __( '添加更新源', 'wpbridge' ) ); ?>
				</button>
				<a href="<?php echo esc_url( $back_url ); ?>" class="wpbridge-btn wpbridge-btn-secondary">
					<?php esc_html_e( '取消', 'wpbridge' ); ?>
				</a>
			</div>
			<?php
		}
		?>
	</form>
</div>

<script>
(function() {
	var typeHints =
	<?php
	echo wp_json_encode(
		array_map(
			static function ( $h ) {
				return [
					'desc'        => $h['desc'],
					'placeholder' => $h['placeholder'],
				];
			},
			$type_hints
		)
	);
	?>
	;

	var typeSelect = document.getElementById('wpbridge-source-type');
	var descEl     = document.getElementById('wpbridge-type-desc');
	var urlInput   = document.getElementById('wpbridge-source-url');
	var matchMode  = document.getElementById('wpbridge-match-mode');
	var manualBox  = document.getElementById('wpbridge-manual-match');
	var pairingBox = document.getElementById('wpbridge-wenpai-pairing');

	function updateHint() {
		if (!typeSelect) {
			return;
		}
		var val  = typeSelect.value;
		var hint = typeHints[val];
		if (hint) {
			if (descEl) {
				descEl.textContent = hint.desc;
			}
			if (urlInput) {
				urlInput.placeholder = hint.placeholder;
			}
		}
		if (pairingBox) {
			pairingBox.hidden = val !== 'bridge_server';
		}
	}

	if (typeSelect) {
		typeSelect.addEventListener('change', updateHint);
		updateHint();
	}

	if (matchMode && manualBox) {
		matchMode.addEventListener('change', function() {
			manualBox.classList.toggle('wpbridge-hidden', this.value !== 'manual');
		});
	}
})();
</script>

<?php
AdminPage::render_shell_close();
