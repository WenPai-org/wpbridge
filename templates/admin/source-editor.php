<?php
/**
 * 自定义更新源独立编辑页模板（遵循 wenpai-admin-ui subpage_head 与表单无障碍契约）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var SourceModel|null $source */
/** @var array<string, string> $types */
$wpbridge_edit_source = ( isset( $source ) && $source instanceof SourceModel ) ? $source : new SourceModel();
$wpbridge_type_map    = ( isset( $types ) && is_array( $types ) ) ? $types : SourceType::get_labels();
$wpbridge_editor_wl   = ! empty( SuiteIntegration::display()['whitelabel'] );
if ( $wpbridge_editor_wl && isset( $wpbridge_type_map[ SourceType::WENPAI_GIT ] ) ) {
	$wpbridge_type_map[ SourceType::WENPAI_GIT ] = __( '私有 Git 仓库', 'wpbridge' );
}
$wpbridge_is_core     = 'wenpai-open' === $wpbridge_edit_source->id;
$wpbridge_is_preset   = '' !== $wpbridge_edit_source->id && PresetSources::is_preset_id( $wpbridge_edit_source->id );

$wpbridge_priority_val = (int) ( $wpbridge_edit_source->priority ?: 50 );
if ( $wpbridge_priority_val <= 20 ) {
	$wpbridge_priority_level = 'primary';
} elseif ( $wpbridge_priority_val >= 80 ) {
	$wpbridge_priority_level = 'fallback';
} else {
	$wpbridge_priority_level = 'secondary';
}

AdminPage::render_shell_open( 'sources' );

\Wenpai_Admin_Shell::subpage_head(
	[
		'title'      => '' !== $wpbridge_edit_source->id ? __( '编辑更新源', 'wpbridge' ) : __( '新建更新源', 'wpbridge' ),
		'back_url'   => AdminPage::page_url( [ 'tab' => 'sources' ] ),
		'back_label' => __( '返回更新源列表', 'wpbridge' ),
	]
);

settings_errors( 'wpbridge' );
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '连接参数', 'wpbridge' ),
			'icon'  => 'cloud',
		]
	);
	?>
	<form method="post" action="<?php echo esc_url( AdminPage::page_url( [ 'tab' => 'sources' ] ) ); ?>" class="wpbridge-form-grid">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="save_source" />
		<input type="hidden" name="source_id" value="<?php echo esc_attr( (string) $wpbridge_edit_source->id ); ?>" />

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-name"><?php esc_html_e( '显示名称', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-source-name" name="name" class="regular-text" value="<?php echo esc_attr( (string) $wpbridge_edit_source->name ); ?>" required />
		</div>

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-type"><?php esc_html_e( '协议类型', 'wpbridge' ); ?></label>
			<select id="wpbridge-source-type" name="type">
				<?php foreach ( $wpbridge_type_map as $wpbridge_tkey => $wpbridge_tlabel ) : ?>
					<option value="<?php echo esc_attr( (string) $wpbridge_tkey ); ?>" <?php selected( (string) $wpbridge_edit_source->type, (string) $wpbridge_tkey ); ?>>
						<?php echo esc_html( (string) $wpbridge_tlabel ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>

		<div class="wpbridge-field wpbridge-field--full">
			<label class="wpbridge-form-label" for="wpbridge-source-api-url"><?php esc_html_e( '源地址', 'wpbridge' ); ?></label>
			<input type="url" id="wpbridge-source-api-url" name="api_url" class="large-text" value="<?php echo esc_attr( (string) $wpbridge_edit_source->api_url ); ?>" placeholder="<?php echo esc_attr( $wpbridge_editor_wl ? __( '输入更新源完整地址（HTTPS）', 'wpbridge' ) : 'https://updates.wenpai.net' ); ?>" required />
		</div>

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-slug"><?php esc_html_e( '目录名称', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-source-slug" name="slug" class="regular-text" value="<?php echo esc_attr( (string) $wpbridge_edit_source->slug ); ?>" placeholder="<?php esc_attr_e( '可选，用于绑定单个扩展', 'wpbridge' ); ?>" />
		</div>

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-item-type"><?php esc_html_e( '扩展类型', 'wpbridge' ); ?></label>
			<select id="wpbridge-source-item-type" name="item_type">
				<option value="plugin" <?php selected( (string) $wpbridge_edit_source->item_type, 'plugin' ); ?>><?php esc_html_e( '插件', 'wpbridge' ); ?></option>
				<option value="theme" <?php selected( (string) $wpbridge_edit_source->item_type, 'theme' ); ?>><?php esc_html_e( '主题', 'wpbridge' ); ?></option>
			</select>
		</div>

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-branch"><?php esc_html_e( 'Git 分支', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-source-branch" name="branch" class="regular-text" value="<?php echo esc_attr( (string) $wpbridge_edit_source->branch ); ?>" placeholder="main" />
		</div>

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-auth-token"><?php esc_html_e( '访问令牌', 'wpbridge' ); ?></label>
			<?php
			$wpbridge_has_token  = '' !== (string) $wpbridge_edit_source->auth_token;
			$wpbridge_token_html = \Wenpai_Admin_UI::secret_input_html(
				[
					'id'          => 'wpbridge-source-auth-token',
					'name'        => 'auth_token',
					'saved'       => $wpbridge_has_token,
					'placeholder' => $wpbridge_has_token ? __( '留空保持不变', 'wpbridge' ) : __( '输入访问令牌', 'wpbridge' ),
					'class'       => 'regular-text',
				]
			);
			echo $wpbridge_token_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::secret_input_html().
			?>
			<span class="wpbridge-field-hint"><?php esc_html_e( '留空表示不修改已保存的令牌。', 'wpbridge' ); ?></span>
		</div>

		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-source-priority"><?php esc_html_e( '优先级', 'wpbridge' ); ?></label>
			<select id="wpbridge-source-priority" name="priority_level">
				<option value="primary" <?php selected( $wpbridge_priority_level, 'primary' ); ?>><?php esc_html_e( '优先', 'wpbridge' ); ?></option>
				<option value="secondary" <?php selected( $wpbridge_priority_level, 'secondary' ); ?>><?php esc_html_e( '常规', 'wpbridge' ); ?></option>
				<option value="fallback" <?php selected( $wpbridge_priority_level, 'fallback' ); ?>><?php esc_html_e( '备用', 'wpbridge' ); ?></option>
			</select>
		</div>

		<div class="wpbridge-field wpbridge-field--full">
			<label class="wpbridge-form-label" for="wpbridge-source-enabled"><?php esc_html_e( '启用此更新源', 'wpbridge' ); ?></label>
			<div>
				<?php
				$wpbridge_enabled_html = \Wenpai_Admin_Settings::switch_html(
					[
						'id'       => 'wpbridge-source-enabled',
						'name'     => 'enabled',
						'checked'  => $wpbridge_is_core || ! empty( $wpbridge_edit_source->enabled ),
						'disabled' => $wpbridge_is_core,
						'label'    => __( '启用此更新源', 'wpbridge' ),
					]
				);
				echo $wpbridge_enabled_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_Settings::switch_html().
				?>
			</div>
		</div>

		<?php
		$wpbridge_foot_actions = [
			[
				'label'   => __( '取消', 'wpbridge' ),
				'href'    => AdminPage::page_url( [ 'tab' => 'sources' ] ),
				'variant' => 'ghost',
			],
			[
				'label'   => __( '保存更新源', 'wpbridge' ),
				'type'    => 'submit',
				'variant' => 'primary',
			],
		];
		\Wenpai_Admin_UI::card_foot(
			[
				'meta'    => $wpbridge_is_preset ? __( '系统预置源仅更新本地连接参数', 'wpbridge' ) : __( '凭据保存时自动加密存储', 'wpbridge' ),
				'actions' => $wpbridge_foot_actions,
				'start'   => true,
				'class'   => 'wpbridge-field--full',
			]
		);
		?>
	</form>
	<?php \Wenpai_Admin_UI::card_close(); ?>
</div>
<?php
AdminPage::render_shell_close();
