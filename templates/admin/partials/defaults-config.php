<?php
/**
 * 默认规则配置部分模板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array           $all_sources      所有可用源
 * @var SourceRegistry  $source_registry  源注册表
 * @var DefaultsManager $defaults_manager 默认规则管理器
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Core\DefaultsManager;

$defaults       = $defaults_manager->get_all();
$global_sources = $defaults['global']['source_order'] ?? [];
$plugin_sources = $defaults['plugin']['source_order'] ?? [];
$theme_sources  = $defaults['theme']['source_order'] ?? [];
$has_ui         = class_exists( '\\Wenpai_Admin_UI', false );
?>

<div class="wpbridge-defaults-config wenpai-stack">
	<form method="post" id="wpbridge-defaults-form" class="wenpai-stack">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="save_defaults">

		<!-- 全局默认 -->
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '全局默认更新源', 'wpbridge' ),
					'desc'  => __( '当项目未单独配置更新源时，按以下顺序依次检查。', 'wpbridge' ),
					'icon'  => 'cloud',
				]
			);
		}
		?>
		<div class="wpbridge-config-card-body">
			<div class="wpbridge-source-order" id="wpbridge-global-sources" data-scope="global">
				<?php foreach ( $all_sources as $source ) : ?>
					<div class="wpbridge-source-order-item" data-source-key="<?php echo esc_attr( $source['source_key'] ); ?>">
						<span class="wpbridge-drag-handle dashicons dashicons-menu" aria-hidden="true"></span>
						<span class="wpbridge-source-order-name"><?php echo esc_html( $source['name'] ); ?></span>
						<span class="wpbridge-source-order-type wpbridge-badge"><?php echo esc_html( $source['type'] ); ?></span>
						<label class="wpbridge-toggle wpbridge-toggle-sm">
							<input type="checkbox" name="global_sources[<?php echo esc_attr( $source['source_key'] ); ?>]"
									value="1" <?php checked( isset( $global_sources[ $source['source_key'] ] ) || empty( $global_sources ) ); ?>>
							<span class="wpbridge-toggle-track"></span>
						</label>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_close();
		}
		?>

		<!-- 插件默认 -->
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '插件默认规则', 'wpbridge' ),
					'desc'  => __( '覆盖全局默认顺序，仅对插件生效。', 'wpbridge' ),
					'icon'  => 'plug',
				]
			);
		}
		?>
		<div class="wpbridge-config-card-body">
			<label class="wpbridge-checkbox">
				<input type="checkbox" name="plugin_override" id="plugin_override"
						<?php checked( ! empty( $plugin_sources ) ); ?>>
				<span><?php esc_html_e( '为插件使用单独的默认源配置', 'wpbridge' ); ?></span>
			</label>
			<div class="wpbridge-source-order wpbridge-source-order-override<?php echo empty( $plugin_sources ) ? ' wpbridge-hidden' : ''; ?>" id="wpbridge-plugin-sources" data-scope="plugin">
				<?php foreach ( $all_sources as $source ) : ?>
					<div class="wpbridge-source-order-item" data-source-key="<?php echo esc_attr( $source['source_key'] ); ?>">
						<span class="wpbridge-drag-handle dashicons dashicons-menu" aria-hidden="true"></span>
						<span class="wpbridge-source-order-name"><?php echo esc_html( $source['name'] ); ?></span>
						<span class="wpbridge-source-order-type wpbridge-badge"><?php echo esc_html( $source['type'] ); ?></span>
						<label class="wpbridge-toggle wpbridge-toggle-sm">
							<input type="checkbox" name="plugin_sources[<?php echo esc_attr( $source['source_key'] ); ?>]"
									value="1" <?php checked( isset( $plugin_sources[ $source['source_key'] ] ) ); ?>>
							<span class="wpbridge-toggle-track"></span>
						</label>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_close();
		}
		?>

		<!-- 主题默认 -->
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '主题默认规则', 'wpbridge' ),
					'desc'  => __( '覆盖全局默认顺序，仅对主题生效。', 'wpbridge' ),
					'icon'  => 'image',
				]
			);
		}
		?>
		<div class="wpbridge-config-card-body">
			<label class="wpbridge-checkbox">
				<input type="checkbox" name="theme_override" id="theme_override"
						<?php checked( ! empty( $theme_sources ) ); ?>>
				<span><?php esc_html_e( '为主题使用单独的默认源配置', 'wpbridge' ); ?></span>
			</label>
			<div class="wpbridge-source-order wpbridge-source-order-override<?php echo empty( $theme_sources ) ? ' wpbridge-hidden' : ''; ?>" id="wpbridge-theme-sources" data-scope="theme">
				<?php foreach ( $all_sources as $source ) : ?>
					<div class="wpbridge-source-order-item" data-source-key="<?php echo esc_attr( $source['source_key'] ); ?>">
						<span class="wpbridge-drag-handle dashicons dashicons-menu" aria-hidden="true"></span>
						<span class="wpbridge-source-order-name"><?php echo esc_html( $source['name'] ); ?></span>
						<span class="wpbridge-source-order-type wpbridge-badge"><?php echo esc_html( $source['type'] ); ?></span>
						<label class="wpbridge-toggle wpbridge-toggle-sm">
							<input type="checkbox" name="theme_sources[<?php echo esc_attr( $source['source_key'] ); ?>]"
									value="1" <?php checked( isset( $theme_sources[ $source['source_key'] ] ) ); ?>>
							<span class="wpbridge-toggle-track"></span>
						</label>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_foot(
				[
					'actions' => [
						[
							'label'   => __( '保存默认规则', 'wpbridge' ),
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
					<?php esc_html_e( '保存默认规则', 'wpbridge' ); ?>
				</button>
			</div>
			<?php
		}
		?>
	</form>
</div>
