<?php
/**
 * 设置页模板（D-49 单列 .wenpai-stack + subnav + 与 Wenpai_Admin_Tools 1:1 统一的导出/导入样式）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;
use WPBridge\Admin\ViewData;
use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_set_display    = SuiteIntegration::display();
$wpbridge_set_wl         = ! empty( $wpbridge_set_display['whitelabel'] );
$wpbridge_sig_verify     = (bool) $wpbridge_settings->get( 'signature_verification', true );
$wpbridge_auto_backup    = (bool) $wpbridge_settings->get( 'backup_enabled', true );
$wpbridge_cache_ttl      = (int) $wpbridge_settings->get( 'cache_ttl', 43200 );
$wpbridge_timeout        = (int) $wpbridge_settings->get( 'request_timeout', 10 );
$wpbridge_debug_mode     = (bool) $wpbridge_settings->get( 'debug_mode', false );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subnav selector.
$wpbridge_raw_tab = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'settings';
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only subnav selector.
$wpbridge_section = isset( $_GET['section'] ) ? sanitize_key( (string) wp_unslash( $_GET['section'] ) ) : ( 'diagnostics' === $wpbridge_raw_tab ? 'diagnostics' : 'general' );
if ( ! in_array( $wpbridge_section, [ 'general', 'backup', 'diagnostics' ], true ) ) {
	$wpbridge_section = 'general';
}
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_Shell::page_head( __( '设置', 'wpbridge' ) );

	\Wenpai_Admin_UI::subnav(
		[
			'aria_label' => __( '设置分区', 'wpbridge' ),
			'current'    => $wpbridge_section,
			'items'      => [
				[
					'id'    => 'general',
					'label' => __( '常规与安全', 'wpbridge' ),
					'url'   => AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'general' ] ),
				],
				[
					'id'    => 'backup',
					'label' => __( '快照与迁移', 'wpbridge' ),
					'url'   => AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'backup' ] ),
				],
				[
					'id'    => 'diagnostics',
					'label' => __( '连通诊断', 'wpbridge' ),
					'url'   => AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] ),
				],
			],
		]
	);
	?>

	<?php if ( 'general' === $wpbridge_section ) : ?>
		<?php
		if ( class_exists( '\WPBridge\Admin\MultisiteUI' ) ) {
			\WPBridge\Admin\MultisiteUI::render_scope_banner( false );
		}
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '更新与安全策略', 'wpbridge' ),
				'icon'  => 'shield-check',
			]
		);
		?>
		<form method="post" action="<?php echo esc_url( AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'general' ] ) ); ?>">
			<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
			<input type="hidden" name="wpbridge_action" value="save_settings" />
			<?php
			\Wenpai_Admin_UI::row(
				[
					'icon'         => $wpbridge_set_wl ? 'cloud' : 'wpcy',
					'title'        => $wpbridge_set_wl ? __( '核心更新源', 'wpbridge' ) : __( '文派开源更新源', 'wpbridge' ),
					'tip'          => $wpbridge_set_wl
						? __( '作为系统基础设施核心通道默认开启，提供稳定更新与数字签名校验。', 'wpbridge' )
						: __( '为文派生态插件提供稳定的国内更新源与数字签名校验，作为基础设施核心通道默认开启。', 'wpbridge' ),
					'control_html' => \Wenpai_Admin_UI::pill_html( [ 'text' => __( '核心必选', 'wpbridge' ), 'state' => 'ok' ] ),
				]
			);

			$wpbridge_ms_badge  = static function ( string $key ): string {
				return class_exists( '\\WPBridge\\Admin\\MultisiteUI' ) ? \WPBridge\Admin\MultisiteUI::provenance_badge_html( $key ) : '';
			};
			$wpbridge_ms_locked = static function ( string $key ): bool {
				return class_exists( '\\WPBridge\\Core\\MultisiteStore' ) && \WPBridge\Core\MultisiteStore::is_key_locked( $key );
			};
			$wpbridge_locked_desc = __( '已由多站点网络管理员锁定。', 'wpbridge' );

			$wpbridge_lock_sig = $wpbridge_ms_locked( 'signature_verification' );
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'shield-check',
					'title_html'   => esc_html__( '安装包签名校验', 'wpbridge' ) . $wpbridge_ms_badge( 'signature_verification' ),
					'title_id'     => 'wpbridge-lbl-sig',
					'desc'         => $wpbridge_lock_sig ? $wpbridge_locked_desc : '',
					'tip'          => __( '安装前校验远端发布的数字签名与文件完整性，防止下载包被篡改。', 'wpbridge' ),
					'control_html' => \Wenpai_Admin_Settings::switch_html(
						[
							'id'         => 'wpbridge-sig-verify',
							'name'       => 'signature_verification',
							'checked'    => $wpbridge_sig_verify,
							'disabled'   => $wpbridge_lock_sig,
							'labelledby' => 'wpbridge-lbl-sig',
						]
					),
				]
			);

			$wpbridge_lock_backup = $wpbridge_ms_locked( 'backup_enabled' );
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'download',
					'title_html'   => esc_html__( '升级前自动备份', 'wpbridge' ) . $wpbridge_ms_badge( 'backup_enabled' ),
					'title_id'     => 'wpbridge-lbl-backup',
					'desc'         => $wpbridge_lock_backup ? $wpbridge_locked_desc : '',
					'tip'          => __( '执行插件或主题更新前自动保存本地旧版本快照（单扩展最多保留 5 份），随时回退。', 'wpbridge' ),
					'control_html' => \Wenpai_Admin_Settings::switch_html(
						[
							'id'         => 'wpbridge-auto-backup',
							'name'       => 'backup_enabled',
							'checked'    => $wpbridge_auto_backup,
							'disabled'   => $wpbridge_lock_backup,
							'labelledby' => 'wpbridge-lbl-backup',
						]
					),
				]
			);

			$wpbridge_lock_ttl    = $wpbridge_ms_locked( 'cache_ttl' );
			$wpbridge_ttl_options = [
				3600  => __( '1 小时', 'wpbridge' ),
				21600 => __( '6 小时', 'wpbridge' ),
				43200 => __( '12 小时', 'wpbridge' ),
				86400 => __( '24 小时', 'wpbridge' ),
			];
			$wpbridge_ttl_select  = '<select id="wpbridge-cache-ttl" name="cache_ttl" class="wpbridge-setting-select" aria-labelledby="wpbridge-lbl-ttl"' . disabled( $wpbridge_lock_ttl, true, false ) . '>';
			foreach ( $wpbridge_ttl_options as $wpbridge_tval => $wpbridge_ttext ) {
				$wpbridge_ttl_select .= '<option value="' . esc_attr( (string) $wpbridge_tval ) . '"' . selected( $wpbridge_cache_ttl, $wpbridge_tval, false ) . '>' . esc_html( $wpbridge_ttext ) . '</option>';
			}
			$wpbridge_ttl_select .= '</select>';

			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'refresh',
					'title_html'   => esc_html__( '缓存时长', 'wpbridge' ) . $wpbridge_ms_badge( 'cache_ttl' ),
					'title_id'     => 'wpbridge-lbl-ttl',
					'desc'         => $wpbridge_lock_ttl ? $wpbridge_locked_desc : '',
					'tip'          => __( '远程更新源版本信息的本地缓存有效时长，减少后台加载时的外部请求。', 'wpbridge' ),
					'control_html' => $wpbridge_ttl_select,
				]
			);

			$wpbridge_lock_timeout  = $wpbridge_ms_locked( 'request_timeout' );
			$wpbridge_timeout_input = '<span class="wenpai-row wenpai-row--tight wpbridge-nowrap"><input type="number" id="wpbridge-req-timeout" name="request_timeout" class="small-text" min="5" max="60" value="' . esc_attr( (string) $wpbridge_timeout ) . '" aria-labelledby="wpbridge-lbl-timeout"' . disabled( $wpbridge_lock_timeout, true, false ) . ' /><span class="wpbridge-row-meta">' . esc_html__( '秒', 'wpbridge' ) . '</span></span>';

			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'cloud',
					'title_html'   => esc_html__( '请求超时', 'wpbridge' ) . $wpbridge_ms_badge( 'request_timeout' ),
					'title_id'     => 'wpbridge-lbl-timeout',
					'desc'         => $wpbridge_lock_timeout ? $wpbridge_locked_desc : '',
					'tip'          => __( '单次更新源连通与版本检查的最大等待时间，可选范围 5 至 60 秒。', 'wpbridge' ),
					'control_html' => $wpbridge_timeout_input,
				]
			);

			$wpbridge_lock_debug = $wpbridge_ms_locked( 'debug_mode' );
			\Wenpai_Admin_UI::row(
				[
					'icon'         => 'tools',
					'title_html'   => esc_html__( '调试日志', 'wpbridge' ) . $wpbridge_ms_badge( 'debug_mode' ),
					'title_id'     => 'wpbridge-lbl-debug',
					'desc'         => $wpbridge_lock_debug ? $wpbridge_locked_desc : '',
					'tip'          => __( '开启后记录最近 100 条更新检测与连通明细，敏感凭据会自动脱敏。', 'wpbridge' ),
					'control_html' => \Wenpai_Admin_Settings::switch_html(
						[
							'id'         => 'wpbridge-debug-mode',
							'name'       => 'debug_mode',
							'checked'    => $wpbridge_debug_mode,
							'disabled'   => $wpbridge_lock_debug,
							'labelledby' => 'wpbridge-lbl-debug',
						]
					),
				]
			);

			$wpbridge_docs_url = (string) ( $wpbridge_set_display['docs_url'] ?? '' );
			ob_start();
			?>
			<span class="meta"><?php esc_html_e( '凭据本地加密保存', 'wpbridge' ); ?><?php if ( '' !== $wpbridge_docs_url ) : ?> · <a href="<?php echo esc_url( \Wenpai_Admin_UI::outbound_url( $wpbridge_docs_url, 'wpbridge', 'settings_docs', [ 'whitelabel' => $wpbridge_set_wl ] ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '协议文档', 'wpbridge' ); ?> <span aria-hidden="true">↗</span></a><?php endif; ?></span>
			<?php
			$wpbridge_foot_meta = trim( (string) ob_get_clean() );

			\Wenpai_Admin_UI::card_foot(
				[
					'meta_html' => $wpbridge_foot_meta,
					'actions'   => [
						[
							'label'   => __( '保存设置', 'wpbridge' ),
							'type'    => 'submit',
							'variant' => 'primary',
						],
					],
					'start'     => true,
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>

	<?php elseif ( 'backup' === $wpbridge_section ) : ?>
		<?php
		$wpbridge_installed = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
		$wpbridge_snapshots = ViewData::recent_backups( $wpbridge_installed['all'], 20 );

		// 1. 升级前自动快照库（云桥专属回退能力）.
		\Wenpai_Admin_UI::card_open(
			[
				'title' => sprintf( /* translators: %d: count */ __( '升级前自动快照 (%d)', 'wpbridge' ), count( $wpbridge_snapshots ) ),
				'icon'  => 'refresh',
				'tip'   => __( '每次升级插件或主题前自动保存的本地压缩包，每个扩展最多保留 5 份，支持随时回退到旧版本。', 'wpbridge' ),
			]
		);
		if ( empty( $wpbridge_snapshots ) ) {
			\Wenpai_Admin_UI::empty_state(
				[
					'icon' => 'download',
					'text' => __( '当前还没有本地回退快照。启用「升级前自动备份」后，升级任意插件或主题都会自动归档在此。', 'wpbridge' ),
				]
			);
		} else {
			foreach ( $wpbridge_snapshots as $wpbridge_sn ) {
				$wpbridge_sz = function_exists( 'size_format' ) ? (string) size_format( (int) $wpbridge_sn['size'] ) : (string) $wpbridge_sn['size'] . ' B';
				\Wenpai_Admin_UI::row(
					[
						'icon'         => 'refresh',
						'title'        => (string) $wpbridge_sn['title'] . ' · v' . (string) $wpbridge_sn['version'],
						'desc'         => trim( (string) $wpbridge_sn['created_at'] . ' · ' . $wpbridge_sz ),
						'control_html' => \Wenpai_Admin_UI::button_html(
							[
								'label'   => __( '回退到此版本', 'wpbridge' ),
								'variant' => 'ghost',
								'size'    => 'sm',
								'attrs'   => [
									'data-wpbridge-action'       => 'rollback-backup',
									'data-wpbridge-item-key'     => (string) $wpbridge_sn['item_key'],
									'data-wpbridge-backup-id'    => (string) $wpbridge_sn['backup_id'],
									'data-wenpai-confirm'        => __( '确定回退到该历史快照吗？当前目录文件将被旧版本覆盖。', 'wpbridge' ),
									'data-wenpai-confirm-title'  => __( '回退快照', 'wpbridge' ),
									'data-wenpai-confirm-ok'     => __( '确认回退', 'wpbridge' ),
									'data-wenpai-confirm-danger' => '1',
								],
							]
						),
					]
				);
			}
		}
		\Wenpai_Admin_UI::card_close();

		// 2. 导出设置（严格对齐 Wenpai_Admin_Tools 0.15.0 .wenpai-tool-card--export 单行样式）.
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '导出设置', 'wpbridge' ),
				'sub'   => __( '下载一份设置文件（JSON），不含密钥。', 'wpbridge' ),
				'icon'  => 'download',
				'class' => 'wenpai-tool-card wenpai-tool-card--export',
				'attrs' => [ 'id' => 'wpbridge-tools-export' ],
			]
		);
		?>
		<form>
			<?php
			\Wenpai_Admin_UI::card_foot(
				[
					'actions' => [
						[
							'label'   => __( '导出设置', 'wpbridge' ),
							'type'    => 'button',
							'variant' => 'secondary',
							'attrs'   => [ 'data-wpbridge-action' => 'export-config' ],
						],
					],
				]
			);
			?>
		</form>
		<?php
		\Wenpai_Admin_UI::card_close();

		// 3. 导入设置（严格对齐 Wenpai_Admin_Tools 0.15.0 .wenpai-tool-card--import + .wenpai-gate 确认门样式）.
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '导入设置', 'wpbridge' ),
				'sub'   => __( '从导出的配置文件合并恢复设置，已保存密钥保持不变。', 'wpbridge' ),
				'icon'  => 'cloud',
				'class' => 'wenpai-tool-card wenpai-tool-card--import',
				'attrs' => [ 'id' => 'wpbridge-tools-import' ],
			]
		);
		?>
		<form>
			<div class="field wenpai-field--center">
				<label class="field-label" for="wpbridge-import-file"><?php esc_html_e( '设置文件', 'wpbridge' ); ?></label>
				<div class="field-ctl">
					<input id="wpbridge-import-file" type="file" accept=".json,application/json" />
				</div>
			</div>
			<?php
			$wpbridge_gate = \Wenpai_Admin_UI::gate_html(
				[
					'name'    => 'wpbridge_import_confirm',
					'label'   => __( '我已确认导入此文件并合并到当前设置', 'wpbridge' ),
					'text_id' => 'wpbridge-import-gate-text',
				]
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gate_html() is kit-escaped.
			echo $wpbridge_gate;

			\Wenpai_Admin_UI::card_foot(
				[
					'actions' => [
						[
							'label'      => __( '导入设置', 'wpbridge' ),
							'type'       => 'button',
							'variant'    => 'primary',
							'need_apply' => true,
							'attrs'      => [
								'data-wpbridge-action' => 'import-config',
								'aria-describedby'     => 'wpbridge-import-gate-text',
							],
						],
					],
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>

	<?php else : ?>
		<?php
		$wpbridge_logs      = array_slice( Logger::get_logs(), 0, 30 );
		$wpbridge_log_lines = [];
		foreach ( $wpbridge_logs as $wpbridge_entry ) {
			$wpbridge_log_lines[] = sprintf(
				'[%s] %s %s',
				(string) ( $wpbridge_entry['time'] ?? '' ),
				strtoupper( (string) ( $wpbridge_entry['level'] ?? 'INFO' ) ),
				(string) ( $wpbridge_entry['message'] ?? '' )
			);
		}

		\Wenpai_Admin_UI::card_open(
			[
				'title'             => __( '连通性自检与调试日志', 'wpbridge' ),
				'icon'              => 'tools',
				'tip'               => __( '实时检测全部已启用更新源与商业商城的网络延迟与接口状态；调试日志已自动脱敏。', 'wpbridge' ),
				'attrs'             => [ 'id' => 'wpbridge-diagnostics-panel' ],
				'head_control_html' => '<span class="wenpai-row wenpai-row--tight">'
					. \Wenpai_Admin_UI::button_html(
						[
							'label'   => __( '测试连接', 'wpbridge' ),
							'variant' => 'secondary',
							'size'    => 'sm',
							'attrs'   => [ 'data-wpbridge-action' => 'run-diagnostics' ],
						]
					)
					. \Wenpai_Admin_UI::button_html(
						[
							'label'   => __( '清空日志', 'wpbridge' ),
							'variant' => 'ghost',
							'size'    => 'sm',
							'attrs'   => [
								'data-wpbridge-action'       => 'clear-logs',
								'data-wenpai-confirm'        => __( '确定清空当前调试日志吗？', 'wpbridge' ),
								'data-wenpai-confirm-title'  => __( '清空日志', 'wpbridge' ),
								'data-wenpai-confirm-ok'     => __( '确认清空', 'wpbridge' ),
								'data-wenpai-confirm-danger' => '1',
							],
						]
					) . '</span>',
			]
		);
		?>
		<div id="wpbridge-diag-output" class="wpbridge-diag-out" aria-live="polite"></div>
		<?php
		if ( empty( $wpbridge_log_lines ) ) {
			\Wenpai_Admin_UI::empty_state(
				[
					'icon' => 'info',
					'text' => __( '当前还没有调试日志。点击右上角「测试连接」检查当前所有更新通道状态。', 'wpbridge' ),
				]
			);
		} else {
			\Wenpai_Admin_UI::code_block(
				[
					'code' => implode( "\n", $wpbridge_log_lines ),
					'lang' => 'log',
				]
			);
		}
		\Wenpai_Admin_UI::card_close();
		?>
	<?php endif; ?>
</div>
