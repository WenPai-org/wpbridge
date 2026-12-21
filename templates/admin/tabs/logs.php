<?php
/**
 * 调试日志面板（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $logs 日志列表
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$has_ui = class_exists( '\\Wenpai_Admin_UI', false );

if ( $has_ui ) {
	\Wenpai_Admin_UI::card_open(
		[
			'title'      => __( '调试日志', 'wpbridge' ),
			'desc'       => __( '仅在启用调试模式时记录，生产环境排查后建议关闭。', 'wpbridge' ),
			'icon'       => 'code',
			'right_html' => \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '清除日志', 'wpbridge' ),
					'variant' => 'secondary',
					'class'   => 'wpbridge-clear-logs',
				]
			),
		]
	);
}
?>

<div class="wpbridge-logs-panel">
	<?php if ( empty( $logs ) ) : ?>
		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::empty_state(
				[
					'text' => __( '尚无调试日志记录', 'wpbridge' ),
					'meta' => __( '触发更新检查或测试更新源连通性后，日志将显示在这里。', 'wpbridge' ),
				]
			);
		} else {
			?>
			<div class="wpbridge-logs-empty">
				<p><?php esc_html_e( '尚无调试日志记录', 'wpbridge' ); ?></p>
			</div>
			<?php
		}
		?>
	<?php else : ?>
		<div class="wpbridge-logs-list">
			<?php foreach ( array_slice( $logs, 0, 100 ) as $log ) : ?>
				<div class="wpbridge-log-item">
					<span class="wpbridge-log-level <?php echo esc_attr( $log['level'] ); ?>">
						<?php echo esc_html( strtoupper( $log['level'] ) ); ?>
					</span>
					<span class="wpbridge-log-time">
						<?php echo esc_html( $log['time'] ); ?>
					</span>
					<span class="wpbridge-log-message">
						<?php echo esc_html( $log['message'] ); ?>
						<?php if ( ! empty( $log['context'] ) ) : ?>
							<code class="wpbridge-log-context">
								<?php echo esc_html( wp_json_encode( $log['context'], JSON_UNESCAPED_UNICODE ) ); ?>
							</code>
						<?php endif; ?>
					</span>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>

<?php
if ( $has_ui ) {
	\Wenpai_Admin_UI::card_close();
}
?>
