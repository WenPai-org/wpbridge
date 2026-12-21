<?php
/**
 * 设置页模板（更新与安全策略 + 配置迁移 + 折叠式连通性自检与调试日志）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Core\Logger;
use WPBridge\Core\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings    = new Settings();
$wpbridge_sig_verify  = (bool) $wpbridge_settings->get( 'signature_verification', true );
$wpbridge_auto_backup = (bool) $wpbridge_settings->get( 'backup_enabled', true );
$wpbridge_cache_ttl   = (int) $wpbridge_settings->get( 'cache_ttl', 43200 );
$wpbridge_timeout     = (int) $wpbridge_settings->get( 'request_timeout', 10 );
$wpbridge_debug_mode  = (bool) $wpbridge_settings->get( 'debug_mode', false );
$wpbridge_recent_logs = array_slice( Logger::get_logs(), 0, 30 );
$wpbridge_open_diag   = ! empty( $wpbridge_open_diagnostics );

\Wenpai_Admin_Shell::page_head(
	__( '设置', 'wpbridge' ),
	__( '管理更新包完整性校验、升级前自动备份、网络缓存参数及站点配置导入导出。', 'wpbridge' )
);
?>
<div class="wenpai-stack">
	<?php
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '更新与安全策略', 'wpbridge' ),
			'icon'  => 'shield-check',
			'sub'   => __( '所有本地更新路由、数字签名核验与回滚备份能力均完整开放，无下载次数限制。', 'wpbridge' ),
		]
	);
	?>
	<form method="post" action="<?php echo esc_url( AdminPage::page_url( [ 'tab' => 'settings' ] ) ); ?>">
		<?php wp_nonce_field( 'wpbridge_action', 'wpbridge_nonce' ); ?>
		<input type="hidden" name="wpbridge_action" value="save_settings" />

		<?php
		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'wpcy',
				'title'        => __( '文派核心更新通道（wpbridge_updates）', 'wpbridge' ),
				'title_id'     => 'wpbridge-lbl-tier0',
				'desc'         => __( '文派开源生态基础更新服务（https://updates.wenpai.net），保障插件自身与核心组件持续获得安全修复。', 'wpbridge' ),
				'pill'         => [
					'text'  => __( '核心必选', 'wpbridge' ),
					'state' => 'ok',
				],
				'control_html' => \Wenpai_Admin_Settings::switch_html(
					[
						'id'         => 'wpbridge-tier0-updates',
						'checked'    => true,
						'disabled'   => true,
						'labelledby' => 'wpbridge-lbl-tier0',
					]
				),
			]
		);

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'shield-check',
				'title'        => __( '安装包数字签名与摘要校验', 'wpbridge' ),
				'title_id'     => 'wpbridge-lbl-sig',
				'desc'         => __( '安装更新包前自动验证 SHA-256 哈希摘要与发布签名，拒绝被篡改的归档文件。', 'wpbridge' ),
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
				'title'        => __( '升级前自动备份旧版本', 'wpbridge' ),
				'title_id'     => 'wpbridge-lbl-backup',
				'desc'         => __( '执行插件或主题更新前自动保存本地备份包，便于在出现兼容性问题时快速回滚。', 'wpbridge' ),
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
			43200 => __( '12 小时（推荐）', 'wpbridge' ),
			86400 => __( '24 小时', 'wpbridge' ),
		];
		$wpbridge_ttl_select  = '<select id="wpbridge-cache-ttl" name="cache_ttl" aria-labelledby="wpbridge-lbl-ttl">';
		foreach ( $wpbridge_ttl_options as $wpbridge_tval => $wpbridge_ttext ) {
			$wpbridge_ttl_select .= '<option value="' . esc_attr( (string) $wpbridge_tval ) . '"' . selected( $wpbridge_cache_ttl, $wpbridge_tval, false ) . '>' . esc_html( $wpbridge_ttext ) . '</option>';
		}
		$wpbridge_ttl_select .= '</select>';

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'refresh',
				'title'        => __( '更新元数据缓存周期', 'wpbridge' ),
				'title_id'     => 'wpbridge-lbl-ttl',
				'desc'         => __( '远程更新源版本信息的本地缓存有效时长，降低后台加载时的外部请求频次。', 'wpbridge' ),
				'control_html' => $wpbridge_ttl_select,
			]
		);

		$wpbridge_timeout_input = '<input type="number" id="wpbridge-req-timeout" name="request_timeout" class="small-text" min="5" max="60" value="' . esc_attr( (string) $wpbridge_timeout ) . '" aria-labelledby="wpbridge-lbl-timeout" />';

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'cloud',
				'title'        => __( '远程请求超时时间（秒）', 'wpbridge' ),
				'title_id'     => 'wpbridge-lbl-timeout',
				'desc'         => __( '单次更新源连通与元数据拉取的最大等待秒数（范围 5–60 秒）。', 'wpbridge' ),
				'control_html' => $wpbridge_timeout_input,
			]
		);

		\Wenpai_Admin_UI::row(
			[
				'icon'         => 'tools',
				'title'        => __( '调试日志记录', 'wpbridge' ),
				'title_id'     => 'wpbridge-lbl-debug',
				'desc'         => __( '开启后记录更新路由与连通明细，敏感凭据自动脱敏（保留最近 100 条）。', 'wpbridge' ),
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
				'meta'    => __( '保存后立即应用于后续更新检查', 'wpbridge' ),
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
	<?php
	\Wenpai_Admin_UI::card_close();

	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '配置备份与迁移', 'wpbridge' ),
			'icon'  => 'upload',
			'sub'   => __( '将当前站点的更新源列表、归属路由与版本锁定规则导出为 JSON 文件，或迁移至其他站点。', 'wpbridge' ),
		]
	);

	$wpbridge_export_ctl = '<span class="wpbridge-row-controls">'
		. '<label class="wpbridge-inline-check" for="wpbridge-export-secrets">'
		. '<input type="checkbox" id="wpbridge-export-secrets" value="1" />'
		. '<span>' . esc_html__( '包含加密凭据', 'wpbridge' ) . '</span></label>'
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '导出配置 JSON', 'wpbridge' ),
				'variant' => 'secondary',
				'size'    => 'sm',
				'attrs'   => [ 'data-wpbridge-action' => 'export-config' ],
			]
		) . '</span>';

	\Wenpai_Admin_UI::row(
		[
			'icon'         => 'download',
			'title'        => __( '导出站点更新源配置', 'wpbridge' ),
			'desc'         => __( '默认仅导出非敏感源地址与归属规则；勾选包含加密凭据时请妥善保管导出文件。', 'wpbridge' ),
			'control_html' => $wpbridge_export_ctl,
		]
	);

	$wpbridge_import_ctl = '<span class="wpbridge-row-controls">'
		. '<label class="wpbridge-file-label" for="wpbridge-import-file">'
		. '<span class="screen-reader-text">' . esc_html__( '选择要导入的 JSON 配置文件', 'wpbridge' ) . '</span>'
		. '<input type="file" id="wpbridge-import-file" accept=".json,application/json" />'
		. '</label>'
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '导入并合并', 'wpbridge' ),
				'variant' => 'secondary',
				'size'    => 'sm',
				'attrs'   => [ 'data-wpbridge-action' => 'import-config' ],
			]
		) . '</span>';

	\Wenpai_Admin_UI::row(
		[
			'icon'         => 'upload',
			'title'        => __( '导入站点更新源配置', 'wpbridge' ),
			'desc'         => __( '选择先前导出的 JSON 文件，增量合并更新源、扩展归属与安全设置。', 'wpbridge' ),
			'control_html' => $wpbridge_import_ctl,
		]
	);

	\Wenpai_Admin_UI::card_close();

	$wpbridge_log_lines = [];
	foreach ( $wpbridge_recent_logs as $wpbridge_log ) {
		$wpbridge_lvl         = strtoupper( (string) ( $wpbridge_log['level'] ?? 'INFO' ) );
		$wpbridge_time        = (string) ( $wpbridge_log['time'] ?? '' );
		$wpbridge_msg         = (string) ( $wpbridge_log['message'] ?? '' );
		$wpbridge_log_lines[] = '[' . $wpbridge_time . '] [' . $wpbridge_lvl . '] ' . $wpbridge_msg;
	}

	$wpbridge_diag_controls = '<span class="wpbridge-row-controls">'
		. \Wenpai_Admin_UI::button_html(
			[
				'label'   => __( '运行连通性自检', 'wpbridge' ),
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
		) . '</span>';

	$wpbridge_diag_body = '<div id="wpbridge-diagnostics-output" class="wpbridge-diag-out" aria-live="polite"></div>';
	if ( ! empty( $wpbridge_log_lines ) ) {
		$wpbridge_diag_body .= \Wenpai_Admin_UI::code_block_html(
			[
				'code' => implode( "\n", $wpbridge_log_lines ),
				'lang' => 'log',
				'copy' => true,
			]
		);
	} else {
		$wpbridge_diag_body .= '<p class="wpbridge-fold-note">' . esc_html__( '当前尚无运行日志。开启上方「调试日志记录」后将在此显示路由明细。', 'wpbridge' ) . '</p>';
	}

	\Wenpai_Admin_UI::disclosure(
		[
			'title'        => __( '连通性自检与调试日志', 'wpbridge' ),
			'desc'         => __( '测试所有活跃更新源的实时连通耗时，并查看已自动脱敏的本地调试日志。', 'wpbridge' ),
			'meta'         => __( '按需展开', 'wpbridge' ),
			'icon'         => 'tools',
			'open'         => $wpbridge_open_diag,
			'control_html' => $wpbridge_diag_controls,
			'body_html'    => $wpbridge_diag_body,
			'attrs'        => [ 'id' => 'wpbridge-diagnostics-disclosure' ],
		]
	);
	?>
</div>
