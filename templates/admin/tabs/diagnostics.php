<?php
/**
 * 诊断工具 Tab 内容（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $sources 源列表
 * @var array $stats   统计信息
 * @var array $settings 设置
 * @var array $health_status 健康状态
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\UpdateSource\SourceType;

$has_ui = class_exists( '\\Wenpai_Admin_UI', false );
?>

<div class="wenpai-stack">
	<!-- 诊断工具操作条 -->
	<div class="wpbridge-diagnostics-header">
		<div class="wpbridge-diagnostics-info">
			<h2><?php esc_html_e( '连通性与环境自检', 'wpbridge' ); ?></h2>
			<p><?php esc_html_e( '检测已启用更新源的响应状态、运行环境依赖与当前配置，可导出脱敏诊断报告。', 'wpbridge' ); ?></p>
		</div>
		<div class="wpbridge-diagnostics-actions">
			<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-run-all-diagnostics">
				<?php esc_html_e( '运行全部诊断', 'wpbridge' ); ?>
			</button>
			<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-export-diagnostics">
				<?php esc_html_e( '导出报告', 'wpbridge' ); ?>
			</button>
		</div>
	</div>

	<!-- 诊断结果概览 -->
	<div class="wpbridge-diagnostics-summary wpbridge-hidden" aria-live="polite" aria-atomic="true">
		<div class="wpbridge-diagnostics-summary-item wpbridge-diagnostics-passed">
			<span class="wpbridge-diagnostics-count">0</span>
			<span><?php esc_html_e( '通过', 'wpbridge' ); ?></span>
		</div>
		<div class="wpbridge-diagnostics-summary-item wpbridge-diagnostics-warnings">
			<span class="wpbridge-diagnostics-count">0</span>
			<span><?php esc_html_e( '警告', 'wpbridge' ); ?></span>
		</div>
		<div class="wpbridge-diagnostics-summary-item wpbridge-diagnostics-failed">
			<span class="wpbridge-diagnostics-count">0</span>
			<span><?php esc_html_e( '失败', 'wpbridge' ); ?></span>
		</div>
	</div>

	<!-- 更新源连通性测试 -->
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title'      => __( '更新源连通性', 'wpbridge' ),
				'icon'       => 'cloud',
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '测试全部', 'wpbridge' ),
						'variant' => 'secondary',
						'class'   => 'wpbridge-test-all-sources',
					]
				),
			]
		);
	}
	?>
	<div class="wpbridge-diagnostics-section">
		<?php if ( empty( $sources ) ) : ?>
			<?php
			if ( $has_ui ) {
				\Wenpai_Admin_UI::empty_state(
					[
						'text' => __( '尚未配置更新源', 'wpbridge' ),
						'meta' => __( '先在「更新管理」中添加或启用更新源，再执行连通性检测。', 'wpbridge' ),
					]
				);
			}
			?>
		<?php else : ?>
			<div class="wpbridge-source-tests">
				<?php foreach ( $sources as $source ) : ?>
					<div class="wpbridge-source-test-item" data-source-id="<?php echo esc_attr( $source->id ); ?>">
						<div class="wpbridge-source-test-info">
							<div class="wpbridge-source-test-name">
								<?php echo esc_html( $source->name ?: $source->id ); ?>
							</div>
							<div class="wpbridge-source-test-url"><?php echo esc_html( $source->api_url ); ?></div>
						</div>
						<div class="wpbridge-source-test-meta">
							<span class="wpbridge-badge wpbridge-badge-type <?php echo esc_attr( $source->type ); ?>">
								<?php echo esc_html( SourceType::get_label( $source->type ) ); ?>
							</span>
							<span class="wpbridge-source-test-status">
								<?php if ( ! $source->enabled ) : ?>
									<span class="wpbridge-badge wpbridge-badge-disabled"><?php esc_html_e( '已禁用', 'wpbridge' ); ?></span>
								<?php elseif ( isset( $health_status[ $source->id ] ) && is_array( $health_status[ $source->id ] ) ) : ?>
									<?php
									$status        = $health_status[ $source->id ];
									$status_class  = $status['status'] ?? 'unknown';
									$status_labels = [
										'healthy'  => __( '正常', 'wpbridge' ),
										'degraded' => __( '降级', 'wpbridge' ),
										'failed'   => __( '失败', 'wpbridge' ),
									];
									?>
									<span class="wpbridge-badge wpbridge-badge-status <?php echo esc_attr( $status_class ); ?>">
										<?php echo esc_html( $status_labels[ $status_class ] ?? $status_class ); ?>
									</span>
									<?php if ( ! empty( $status['response_time'] ) ) : ?>
										<span class="wpbridge-source-test-time"><?php echo esc_html( (string) $status['response_time'] ); ?>ms</span>
									<?php endif; ?>
								<?php else : ?>
									<span class="wpbridge-badge wpbridge-badge-unknown"><?php esc_html_e( '未测试', 'wpbridge' ); ?></span>
								<?php endif; ?>
							</span>
						</div>
						<div class="wpbridge-source-test-actions">
							<button type="button"
									class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-test-single-source"
									data-source-id="<?php echo esc_attr( $source->id ); ?>"
									<?php disabled( ! $source->enabled ); ?>>
								<?php esc_html_e( '测试', 'wpbridge' ); ?>
							</button>
						</div>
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

	<!-- 系统环境检查 -->
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title'      => __( '系统环境', 'wpbridge' ),
				'icon'       => 'tools',
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '重新检查', 'wpbridge' ),
						'variant' => 'secondary',
						'class'   => 'wpbridge-check-environment',
					]
				),
			]
		);
	}
	?>
	<div class="wpbridge-diagnostics-section">
		<div class="wpbridge-environment-checks">
			<?php
			$php_version     = PHP_VERSION;
			$php_ok          = version_compare( $php_version, '7.4', '>=' );
			$wp_version      = (string) get_bloginfo( 'version' );
			$wp_ok           = version_compare( $wp_version, '5.9', '>=' );
			$curl_ok         = function_exists( 'curl_version' );
			$curl_version    = $curl_ok ? (string) ( curl_version()['version'] ?? '' ) : __( '未安装', 'wpbridge' );
			$openssl_ok      = extension_loaded( 'openssl' );
			$openssl_version = $openssl_ok ? OPENSSL_VERSION_TEXT : __( '未安装', 'wpbridge' );
			$json_ok         = function_exists( 'json_encode' );
			$http_ok         = ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL;
			$memory_limit    = (string) ini_get( 'memory_limit' );
			$memory_bytes    = wp_convert_hr_to_bytes( $memory_limit );
			$memory_ok       = $memory_bytes >= 67108864;
			$max_execution   = (string) ini_get( 'max_execution_time' );
			$execution_ok    = 0 === (int) $max_execution || (int) $max_execution >= 30;

			$env_items = [
				[ $php_ok ? 'passed' : 'failed', __( 'PHP 版本', 'wpbridge' ), $php_version, __( '要求 >= 7.4', 'wpbridge' ) ],
				[ $wp_ok ? 'passed' : 'failed', __( 'WordPress 版本', 'wpbridge' ), $wp_version, __( '要求 >= 5.9', 'wpbridge' ) ],
				[ $curl_ok ? 'passed' : 'failed', __( 'cURL 扩展', 'wpbridge' ), $curl_version, __( '必需', 'wpbridge' ) ],
				[ $openssl_ok ? 'passed' : 'failed', __( 'OpenSSL 扩展', 'wpbridge' ), $openssl_version, __( '必需', 'wpbridge' ) ],
				[ $json_ok ? 'passed' : 'failed', __( 'JSON 扩展', 'wpbridge' ), $json_ok ? __( '已安装', 'wpbridge' ) : __( '未安装', 'wpbridge' ), __( '必需', 'wpbridge' ) ],
				[ $http_ok ? 'passed' : 'warning', __( '外部 HTTP 请求', 'wpbridge' ), $http_ok ? __( '允许', 'wpbridge' ) : __( '已阻止', 'wpbridge' ), __( '推荐允许', 'wpbridge' ) ],
				[ $memory_ok ? 'passed' : 'warning', __( '内存限制', 'wpbridge' ), $memory_limit, __( '推荐 >= 64M', 'wpbridge' ) ],
				[ $execution_ok ? 'passed' : 'warning', __( '最大执行时间', 'wpbridge' ), $max_execution . 's', __( '推荐 >= 30s', 'wpbridge' ) ],
			];

			foreach ( $env_items as $item ) :
				$icon_class = 'passed' === $item[0] ? 'dashicons-yes-alt' : ( 'warning' === $item[0] ? 'dashicons-warning' : 'dashicons-dismiss' );
				?>
				<div class="wpbridge-check-item <?php echo esc_attr( $item[0] ); ?>">
					<span class="wpbridge-check-icon dashicons <?php echo esc_attr( $icon_class ); ?>" aria-hidden="true"></span>
					<div class="wpbridge-check-info">
						<span class="wpbridge-check-label"><?php echo esc_html( $item[1] ); ?></span>
						<span class="wpbridge-check-value"><?php echo esc_html( $item[2] ); ?></span>
					</div>
					<span class="wpbridge-check-requirement"><?php echo esc_html( $item[3] ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_close();
	}
	?>

	<!-- 配置检查 -->
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '配置检查', 'wpbridge' ),
				'icon'  => 'settings',
			]
		);
	}
	?>
	<div class="wpbridge-diagnostics-section">
		<div class="wpbridge-config-checks">
			<?php
			$debug_mode      = ! empty( $settings['debug_mode'] );
			$request_timeout = (int) ( $settings['request_timeout'] ?? 10 );
			$timeout_ok      = $request_timeout >= 5 && $request_timeout <= 30;
			$cache_ttl       = (int) ( $settings['cache_ttl'] ?? 43200 );
			$cache_hours     = $cache_ttl / 3600;
			$enabled_sources = (int) ( $stats['enabled'] ?? 0 );

			$cfg_items = [
				[ $debug_mode ? 'warning' : 'passed', __( '调试模式', 'wpbridge' ), $debug_mode ? __( '已启用', 'wpbridge' ) : __( '已禁用', 'wpbridge' ), __( '生产环境建议禁用', 'wpbridge' ) ],
				[ $timeout_ok ? 'passed' : 'warning', __( '请求超时', 'wpbridge' ), $request_timeout . 's', __( '建议 5-30 秒', 'wpbridge' ) ],
				[ 'passed', __( '缓存有效期', 'wpbridge' ), $cache_hours . ' ' . __( '小时', 'wpbridge' ), __( '当前设置', 'wpbridge' ) ],
				[ $enabled_sources > 0 ? 'passed' : 'warning', __( '启用的更新源', 'wpbridge' ), (string) $enabled_sources, __( '至少需要 1 个', 'wpbridge' ) ],
			];

			foreach ( $cfg_items as $item ) :
				$icon_class = 'passed' === $item[0] ? 'dashicons-yes-alt' : 'dashicons-warning';
				?>
				<div class="wpbridge-check-item <?php echo esc_attr( $item[0] ); ?>">
					<span class="wpbridge-check-icon dashicons <?php echo esc_attr( $icon_class ); ?>" aria-hidden="true"></span>
					<div class="wpbridge-check-info">
						<span class="wpbridge-check-label"><?php echo esc_html( $item[1] ); ?></span>
						<span class="wpbridge-check-value"><?php echo esc_html( $item[2] ); ?></span>
					</div>
					<span class="wpbridge-check-requirement"><?php echo esc_html( $item[3] ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
	<?php
	if ( $has_ui ) {
		\Wenpai_Admin_UI::card_close();
	}
	?>
</div>

<!-- 诊断报告导出模态框 -->
<div id="wpbridge-export-modal" class="wpbridge-modal wpbridge-hidden" role="dialog" aria-modal="true" aria-labelledby="wpbridge-export-modal-title">
	<div class="wpbridge-modal-content">
		<div class="wpbridge-modal-header">
			<h3 id="wpbridge-export-modal-title"><?php esc_html_e( '诊断报告', 'wpbridge' ); ?></h3>
			<button type="button" class="wpbridge-modal-close" aria-label="<?php esc_attr_e( '关闭', 'wpbridge' ); ?>">&times;</button>
		</div>
		<div class="wpbridge-modal-body">
			<textarea id="wpbridge-diagnostics-report" class="wpbridge-diagnostics-textarea" readonly></textarea>
		</div>
		<div class="wpbridge-modal-footer">
			<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-copy-report">
				<?php esc_html_e( '复制到剪贴板', 'wpbridge' ); ?>
			</button>
			<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-download-report">
				<?php esc_html_e( '下载报告', 'wpbridge' ); ?>
			</button>
		</div>
	</div>
</div>
