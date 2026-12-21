<?php
/**
 * 设置页模板（安全与路由策略 / 升级快照库与配置迁移 / 连通诊断）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\ViewData;
use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\SourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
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
		<div class="wenpai-split wenpai-split--studio">
			<div class="wenpai-stack">
				<?php
				\Wenpai_Admin_UI::card_open(
					[
						'title' => __( '更新与安全策略', 'wpbridge' ),
						'icon'  => 'shield-check',
					]
				);
				?>
				<form method="post" action="<?php echo esc_url( AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'general' ] ) ); ?>">
					<?php wp_nonce_field( 'wpbridge_save_settings', 'wpbridge_nonce' ); ?>
					<input type="hidden" name="wpbridge_action" value="save_settings" />
					<?php
					\Wenpai_Admin_UI::row(
						[
							'icon'         => 'wpcy',
							'title'        => __( '文派核心更新通道', 'wpbridge' ),
							'tip'          => __( '为文派生态插件提供稳定的国内更新源与签名校验，作为基础设施核心通道默认开启。', 'wpbridge' ),
							'control_html' => \Wenpai_Admin_UI::pill_html( [ 'text' => __( '核心必选', 'wpbridge' ), 'state' => 'ok' ] ),
						]
					);

					\Wenpai_Admin_UI::row(
						[
							'icon'         => 'shield-check',
							'title'        => __( '安装包签名校验', 'wpbridge' ),
							'title_id'     => 'wpbridge-lbl-sig',
							'tip'          => __( '安装前校验远端发布的数字签名与文件完整性，防止下载包被篡改。', 'wpbridge' ),
							'control_html' => \Wenpai_Admin_Settings::switch_html(
								[
									'id'         => 'wpbridge-sig-verify',
									'name'       => 'signature_verification',
									'checked'    => $wpbridge_sig_verify,
									'labelledby' => 'wpbridge-lbl-sig',
								]
							),
						]
					);

					\Wenpai_Admin_UI::row(
						[
							'icon'         => 'download',
							'title'        => __( '升级前自动备份', 'wpbridge' ),
							'title_id'     => 'wpbridge-lbl-backup',
							'tip'          => __( '执行插件或主题更新前自动保存本地旧版本快照（单扩展最多保留 5 份），随时一键回退。', 'wpbridge' ),
							'control_html' => \Wenpai_Admin_Settings::switch_html(
								[
									'id'         => 'wpbridge-auto-backup',
									'name'       => 'backup_enabled',
									'checked'    => $wpbridge_auto_backup,
									'labelledby' => 'wpbridge-lbl-backup',
								]
							),
						]
					);

					$wpbridge_ttl_options = [
						3600  => __( '1 小时', 'wpbridge' ),
						21600 => __( '6 小时', 'wpbridge' ),
						43200 => __( '12 小时', 'wpbridge' ),
						86400 => __( '24 小时', 'wpbridge' ),
					];
					$wpbridge_ttl_select  = '<select id="wpbridge-cache-ttl" name="cache_ttl" class="wpbridge-setting-select" aria-labelledby="wpbridge-lbl-ttl">';
					foreach ( $wpbridge_ttl_options as $wpbridge_tval => $wpbridge_ttext ) {
						$wpbridge_ttl_select .= '<option value="' . esc_attr( (string) $wpbridge_tval ) . '"' . selected( $wpbridge_cache_ttl, $wpbridge_tval, false ) . '>' . esc_html( $wpbridge_ttext ) . '</option>';
					}
					$wpbridge_ttl_select .= '</select>';

					\Wenpai_Admin_UI::row(
						[
							'icon'         => 'refresh',
							'title'        => __( '缓存时长', 'wpbridge' ),
							'title_id'     => 'wpbridge-lbl-ttl',
							'tip'          => __( '远程更新源版本信息的本地缓存有效时长，减少后台加载时的外部请求。', 'wpbridge' ),
							'control_html' => $wpbridge_ttl_select,
						]
					);

					$wpbridge_timeout_input = '<span class="wpbridge-inline-unit"><input type="number" id="wpbridge-req-timeout" name="request_timeout" class="small-text" min="5" max="60" value="' . esc_attr( (string) $wpbridge_timeout ) . '" aria-labelledby="wpbridge-lbl-timeout" /><span>' . esc_html__( '秒', 'wpbridge' ) . '</span></span>';

					\Wenpai_Admin_UI::row(
						[
							'icon'         => 'cloud',
							'title'        => __( '请求超时', 'wpbridge' ),
							'title_id'     => 'wpbridge-lbl-timeout',
							'tip'          => __( '单次更新源连通与版本检查的最大等待时间，可选范围 5 至 60 秒。', 'wpbridge' ),
							'control_html' => $wpbridge_timeout_input,
						]
					);

					\Wenpai_Admin_UI::row(
						[
							'icon'         => 'tools',
							'title'        => __( '调试日志', 'wpbridge' ),
							'title_id'     => 'wpbridge-lbl-debug',
							'tip'          => __( '开启后记录最近 100 条更新检测与连通明细，敏感凭据会自动脱敏。', 'wpbridge' ),
							'control_html' => \Wenpai_Admin_Settings::switch_html(
								[
									'id'         => 'wpbridge-debug-mode',
									'name'       => 'debug_mode',
									'checked'    => $wpbridge_debug_mode,
									'labelledby' => 'wpbridge-lbl-debug',
								]
							),
						]
					);

					\Wenpai_Admin_UI::card_foot(
						[
							'meta'    => __( '保存后应用于后续更新检查', 'wpbridge' ),
							'actions' => [
								[
									'label'   => __( '保存设置', 'wpbridge' ),
									'type'    => 'submit',
									'variant' => 'primary',
								],
							],
							'start'   => true,
						]
					);
					?>
				</form>
				<?php \Wenpai_Admin_UI::card_close(); ?>
			</div>

			<div class="wenpai-stack">
				<?php
				\Wenpai_Admin_UI::card_open(
					[
						'title' => __( '安全运行说明', 'wpbridge' ),
						'icon'  => 'info',
					]
				);
				\Wenpai_Admin_UI::row(
					[
						'title' => __( '开源免费使用', 'wpbridge' ),
						'desc'  => __( '本地更新源管理、商城授权验证与版本锁定全部无次数限制。', 'wpbridge' ),
					]
				);
				\Wenpai_Admin_UI::row(
					[
						'title' => __( '凭据本地加密', 'wpbridge' ),
						'desc'  => __( '商城密钥与私有仓库令牌均采用站点密钥加密保存。', 'wpbridge' ),
					]
				);
				ob_start();
				?>
				<span class="meta"><a href="https://wpcy.com/docs/wpbridge" target="_blank" rel="noopener"><?php esc_html_e( '协议文档', 'wpbridge' ); ?></a></span>
				<?php
				$wpbridge_protocol_link = trim( (string) ob_get_clean() );

				\Wenpai_Admin_UI::card_foot(
					[
						'meta_html' => $wpbridge_protocol_link,
						'actions'   => [
							[
								'label'   => __( '连通诊断', 'wpbridge' ),
								'href'    => AdminPage::page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] ),
								'variant' => 'ghost',
							],
						],
						'start'     => true,
					]
				);
				\Wenpai_Admin_UI::card_close();
				?>
			</div>
		</div>
	<?php elseif ( 'backup' === $wpbridge_section ) : ?>
		<?php
		$wpbridge_installed = ViewData::installed_items( $wpbridge_settings, $wpbridge_source_manager );
		$wpbridge_snapshots = ViewData::recent_backups( $wpbridge_installed['all'], 20 );

		// 上方：本地升级回退快照库（真实 BackupManager 数据）.
		\Wenpai_Admin_UI::card_open(
			[
				'title' => sprintf( /* translators: %d: count */ __( '升级前自动快照 (%d)', 'wpbridge' ), count( $wpbridge_snapshots ) ),
				'icon'  => 'refresh',
				'tip'   => __( '每次升级插件或主题前自动保存的本地压缩包，每个扩展最多保留 5 份，支持一键回退到旧版本。', 'wpbridge' ),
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
									'data-wpbridge-action'    => 'rollback-backup',
									'data-wpbridge-item-key'  => (string) $wpbridge_sn['item_key'],
									'data-wpbridge-backup-id' => (string) $wpbridge_sn['backup_id'],
								],
							]
						),
					]
				);
			}
		}
		\Wenpai_Admin_UI::card_close();
		?>

		<div class="wenpai-grid-2 wpbridge-equal-grid">
			<?php
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '导出站点规则', 'wpbridge' ),
					'icon'  => 'download',
					'tip'   => __( '将当前站点的更新源列表、扩展归属与安全策略导出为 JSON 文件。', 'wpbridge' ),
				]
			);
			?>
			<div class="wpbridge-tool-card-body">
				<p class="wpbridge-fold-note"><?php esc_html_e( '默认仅导出非敏感源地址与归属规则，适合迁移至测试站或同类站点。', 'wpbridge' ); ?></p>
				<label class="wpbridge-inline-check" for="wpbridge-export-secrets">
					<input type="checkbox" id="wpbridge-export-secrets" value="1" />
					<span><?php esc_html_e( '包含已加密的商城与仓库凭据', 'wpbridge' ); ?></span>
				</label>
			</div>
			<?php
			\Wenpai_Admin_UI::card_foot(
				[
					'actions' => [
						[
							'label'   => __( '导出 JSON', 'wpbridge' ),
							'variant' => 'primary',
							'attrs'   => [ 'data-wpbridge-action' => 'export-config' ],
						],
					],
				]
			);
			\Wenpai_Admin_UI::card_close();

			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '导入站点规则', 'wpbridge' ),
					'icon'  => 'upload',
					'tip'   => __( '选择先前导出的 JSON 文件，按增量方式合并更新源、归属与安全策略。', 'wpbridge' ),
				]
			);
			?>
			<div class="wpbridge-tool-card-body">
				<label class="wpbridge-dropzone" for="wpbridge-import-file">
					<input type="file" id="wpbridge-import-file" class="wpbridge-dropzone__input" accept=".json,application/json" />
					<span class="wpbridge-dropzone__title"><?php esc_html_e( '点击选择配置文件', 'wpbridge' ); ?></span>
					<span class="wpbridge-dropzone__file" id="wpbridge-import-filename"><?php esc_html_e( '支持 .json 格式，不含明文密钥', 'wpbridge' ); ?></span>
				</label>
			</div>
			<?php
			\Wenpai_Admin_UI::card_foot(
				[
					'actions' => [
						[
							'label'   => __( '导入并合并', 'wpbridge' ),
							'variant' => 'secondary',
							'attrs'   => [ 'data-wpbridge-action' => 'import-config' ],
						],
					],
				]
			);
			\Wenpai_Admin_UI::card_close();
			?>
		</div>
	<?php else : ?>
		<?php
		$wpbridge_logs      = array_reverse( Logger::get_logs( 30 ) );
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
				'head_control_html' => '<span class="wpbridge-row-controls">'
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
							'attrs'   => [ 'data-wpbridge-action' => 'clear-logs' ],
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
					'text' => __( '暂无调试日志。点击右上角「测试连接」检查当前所有更新通道状态。', 'wpbridge' ),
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
