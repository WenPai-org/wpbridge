<?php
/**
 * Bridge API Tab 内容（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $settings 设置
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$api_settings = $settings['api'] ?? [];
$api_enabled  = ! empty( $api_settings['enabled'] );
$require_auth = ! empty( $api_settings['require_auth'] );
$rate_limit   = $api_settings['rate_limit'] ?? 100;
$api_keys     = $api_settings['keys'] ?? [];
$api_endpoint = rest_url( 'bridge/v1/' );
$has_ui       = class_exists( '\\Wenpai_Admin_UI', false );
?>

<?php if ( $is_feature_locked( 'bridge_api' ) ) : ?>
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::notice(
			[
				'level' => 'warn',
				'text'  => __( 'Bridge API 需要 Pro 及以上订阅才能使用。', 'wpbridge' ),
			]
		);
	} else {
		?>
		<div class="wpbridge-upgrade-notice">
			<?php esc_html_e( 'Bridge API 需要 Pro 及以上订阅才能使用。', 'wpbridge' ); ?>
		</div>
		<?php
	}
	?>
<?php endif; ?>

<div class="wenpai-stack <?php echo $is_feature_locked( 'bridge_api' ) ? 'wpbridge-feature-locked' : ''; ?>">
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::notice(
			[
				'level' => 'info',
				'text'  => __( '一个授权，多站分发：在本站激活商业插件与主题后，生成 API Key 即可向其他站点安全分发更新，无需在各子站重复输入商城密钥。', 'wpbridge' ),
			]
		);
	}
	?>

	<!-- API 设置 -->
	<form method="post" class="wpbridge-api-form">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="save_api_settings">

		<?php
		if ( $has_ui ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '分发服务设置', 'wpbridge' ),
					'icon'  => 'code',
				]
			);
		}
		?>
		<div class="wpbridge-settings-panel">
			<div class="wpbridge-settings-row">
				<div class="wpbridge-settings-info">
					<h3 class="wpbridge-settings-title">
						<?php esc_html_e( '启用 Bridge API', 'wpbridge' ); ?>
						<?php
						if ( $has_ui ) {
							\Wenpai_Admin_UI::tip( __( '开启后，本站将作为更新分发主站对外响应授权子站的更新查询请求。', 'wpbridge' ) );
						}
						?>
					</h3>
				</div>
				<label class="wpbridge-toggle">
					<input type="checkbox" name="api_enabled" value="1" <?php checked( $api_enabled ); ?>>
					<span class="wpbridge-toggle-track"></span>
				</label>
			</div>

			<?php if ( $api_enabled ) : ?>
			<div class="wpbridge-settings-row">
				<div class="wpbridge-settings-info">
					<h3 class="wpbridge-settings-title"><?php esc_html_e( 'API 端点', 'wpbridge' ); ?></h3>
					<p class="wpbridge-settings-desc"><?php esc_html_e( '在子站连接 Bridge API 时填写此地址。', 'wpbridge' ); ?></p>
				</div>
				<div class="wenpai-row wenpai-row--tight">
					<code class="wpbridge-endpoint-url"><?php echo esc_html( $api_endpoint ); ?></code>
					<?php
					if ( $has_ui ) {
						\Wenpai_Admin_UI::copy_button(
							[
								'text'  => $api_endpoint,
								'label' => __( '复制', 'wpbridge' ),
							]
						);
					}
					?>
				</div>
			</div>
			<?php endif; ?>

			<div class="wpbridge-settings-row">
				<div class="wpbridge-settings-info">
					<h3 class="wpbridge-settings-title">
						<?php esc_html_e( '需要 API Key 认证', 'wpbridge' ); ?>
						<?php
						if ( $has_ui ) {
							\Wenpai_Admin_UI::tip( __( '建议始终开启，确保只有持有有效 API Key 的子站点才能获取更新。', 'wpbridge' ) );
						}
						?>
					</h3>
				</div>
				<label class="wpbridge-toggle">
					<input type="checkbox" name="require_auth" value="1" <?php checked( $require_auth ); ?>>
					<span class="wpbridge-toggle-track"></span>
				</label>
			</div>

			<div class="wpbridge-settings-row">
				<div class="wpbridge-settings-info">
					<h3 class="wpbridge-settings-title">
						<?php esc_html_e( '速率限制', 'wpbridge' ); ?>
						<?php
						if ( $has_ui ) {
							\Wenpai_Admin_UI::tip( __( '单个 IP 每分钟允许的最大请求次数（范围 10-10000）。', 'wpbridge' ) );
						}
						?>
					</h3>
				</div>
				<div class="wpbridge-inline-group">
					<input type="number"
							name="rate_limit"
							value="<?php echo esc_attr( (string) $rate_limit ); ?>"
							min="10"
							max="10000"
							class="wpbridge-form-input wpbridge-form-input-sm">
					<span class="wpbridge-text-muted"><?php esc_html_e( '次/分钟', 'wpbridge' ); ?></span>
				</div>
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

	<!-- API Keys -->
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title'      => __( 'API Keys', 'wpbridge' ),
				'icon'       => 'key',
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '生成新 Key', 'wpbridge' ),
						'variant' => 'primary',
						'class'   => 'wpbridge-generate-api-key',
					]
				),
			]
		);
	}
	?>
	<div class="wpbridge-settings-panel">
		<?php if ( empty( $api_keys ) ) : ?>
			<?php
			if ( $has_ui ) {
				\Wenpai_Admin_UI::empty_state(
					[
						'text' => __( '尚未创建 API Key', 'wpbridge' ),
						'meta' => __( '生成新 Key 后提供给需要接入分发服务的子站点。', 'wpbridge' ),
					]
				);
			}
			?>
		<?php else : ?>
			<div class="wpbridge-api-keys-list">
				<?php foreach ( $api_keys as $key_data ) : ?>
					<div class="wpbridge-settings-row" data-key-id="<?php echo esc_attr( $key_data['id'] ?? '' ); ?>">
						<div class="wpbridge-settings-info">
							<h3 class="wpbridge-settings-title">
								<?php echo esc_html( $key_data['name'] ?? __( '未命名', 'wpbridge' ) ); ?>
								<?php if ( ! empty( $key_data['key_prefix'] ) ) : ?>
									<code class="wpbridge-key-prefix"><?php echo esc_html( $key_data['key_prefix'] ); ?></code>
								<?php endif; ?>
							</h3>
							<p class="wpbridge-settings-desc">
								<?php
								$created_at = $key_data['created_at'] ?? '';
								if ( ! empty( $created_at ) ) {
									$timestamp = is_numeric( $created_at ) ? (int) $created_at : (int) strtotime( (string) $created_at );
									printf(
										/* translators: %s: API key creation date */
										esc_html__( '创建于 %s', 'wpbridge' ),
										esc_html( date_i18n( get_option( 'date_format' ), $timestamp ) )
									);
								}
								$last_used = $key_data['last_used'] ?? null;
								if ( ! empty( $last_used ) ) {
									$last_timestamp = is_numeric( $last_used ) ? (int) $last_used : (int) strtotime( (string) $last_used );
									printf(
										/* translators: %s: human-readable time since the API key was last used */
										' &middot; ' . esc_html__( '最后使用 %s', 'wpbridge' ),
										esc_html( human_time_diff( $last_timestamp, time() ) . __( '前', 'wpbridge' ) )
									);
								}
								?>
							</p>
						</div>
						<button type="button"
								class="wpbridge-btn wpbridge-btn-danger wpbridge-btn-sm wpbridge-revoke-api-key"
								data-key-id="<?php echo esc_attr( $key_data['id'] ?? '' ); ?>">
							<?php esc_html_e( '撤销', 'wpbridge' ); ?>
						</button>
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

	<!-- API 接口参考（kit disclosure 折叠卡） -->
	<?php
	if ( $has_ui ) {
		$api_docs_html  = '<div class="wenpai-stack wenpai-stack--sm">';
		$api_docs_html .= '<p>' . esc_html__( '在 HTTP 请求头中附带 API Key：', 'wpbridge' ) . '</p>';
		$api_docs_html .= \Wenpai_Admin_UI::code_block_html(
			[
				'code' => 'X-WPBridge-API-Key: your_api_key',
				'copy' => true,
			]
		);
		$api_docs_html .= '<ul class="wpbridge-api-endpoints">'
			. '<li><code>GET /wp-json/bridge/v1/status</code> - ' . esc_html__( 'API 状态', 'wpbridge' ) . '</li>'
			. '<li><code>GET /wp-json/bridge/v1/sources</code> - ' . esc_html__( '获取更新源列表', 'wpbridge' ) . '</li>'
			. '<li><code>GET /wp-json/bridge/v1/check/{source_id}</code> - ' . esc_html__( '检查更新源状态', 'wpbridge' ) . '</li>'
			. '<li><code>GET /wp-json/bridge/v1/plugins/{slug}/info</code> - ' . esc_html__( '获取插件信息', 'wpbridge' ) . '</li>'
			. '<li><code>GET /wp-json/bridge/v1/themes/{slug}/info</code> - ' . esc_html__( '获取主题信息', 'wpbridge' ) . '</li>'
			. '</ul></div>';

		\Wenpai_Admin_UI::disclosure(
			[
				'title'     => __( 'API 接口参考', 'wpbridge' ),
				'meta'      => 'REST v1',
				'icon'      => 'book',
				'body_html' => $api_docs_html,
			]
		);
	}
	?>
</div>
