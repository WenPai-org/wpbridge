<?php
/**
 * 插件管理界面资源加载 Trait
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 负责注册和加载 WPBridge 管理后台 CSS/JS 资源及本地化文案
 */
trait PluginAssetsTrait {

	/**
	 * 加载管理界面资源
	 *
	 * @param string $hook 当前页面钩子
	 */
	public function enqueue_admin_assets( string $hook ): void {
		// 只在插件页面加载
		if ( strpos( $hook, 'wpbridge' ) === false ) {
			return;
		}

		wp_enqueue_style(
			'wpbridge-admin',
			WPBRIDGE_URL . 'assets/css/admin.css',
			[],
			WPBRIDGE_VERSION
		);

		$modules = [
			'wpbridge-admin-core'        => [ 'assets/js/admin/core.js', [ 'jquery' ] ],
			'wpbridge-admin-modal'       => [ 'assets/js/admin/modal.js', [ 'jquery', 'wpbridge-admin-core' ] ],
			'wpbridge-admin-sources'     => [ 'assets/js/admin/sources-keys-logs.js', [ 'jquery', 'wpbridge-admin-core', 'wpbridge-admin-modal' ] ],
			'wpbridge-admin-projects'    => [ 'assets/js/admin/projects.js', [ 'jquery', 'wpbridge-admin-core', 'wpbridge-admin-modal' ] ],
			'wpbridge-admin-setup'       => [ 'assets/js/admin/setup.js', [ 'jquery', 'wpbridge-admin-core', 'wpbridge-admin-modal' ] ],
			'wpbridge-admin-diagnostics' => [ 'assets/js/admin/diagnostics-config.js', [ 'jquery', 'wpbridge-admin-core', 'wpbridge-admin-modal' ] ],
			'wpbridge-admin-versions'    => [ 'assets/js/admin/versions-changelog.js', [ 'jquery', 'wpbridge-admin-core', 'wpbridge-admin-modal' ] ],
			'wpbridge-admin-vendors'     => [ 'assets/js/admin/vendors-actions.js', [ 'jquery', 'wpbridge-admin-core', 'wpbridge-admin-modal' ] ],
		];

		foreach ( $modules as $handle => $config ) {
			wp_enqueue_script(
				$handle,
				WPBRIDGE_URL . $config[0],
				$config[1],
				WPBRIDGE_VERSION,
				true
			);
		}

		wp_enqueue_script(
			'wpbridge-admin',
			WPBRIDGE_URL . 'assets/js/admin.js',
			array_merge( [ 'jquery' ], array_keys( $modules ) ),
			WPBRIDGE_VERSION,
			true
		);

		wp_localize_script(
			'wpbridge-admin',
			'wpbridge',
			[
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wpbridge_nonce' ),
				'i18n'     => [
					'confirm_delete'            => __( '确定要删除这个更新源吗？', 'wpbridge' ),
					'confirm_revoke'            => __( '确定要撤销此 API Key 吗？', 'wpbridge' ),
					'confirm_clear_logs'        => __( '确定要清除所有日志吗？', 'wpbridge' ),
					'testing'                   => __( '测试中...', 'wpbridge' ),
					'success'                   => __( '成功', 'wpbridge' ),
					'failed'                    => __( '操作失败', 'wpbridge' ),
					'enabled'                   => __( '已启用', 'wpbridge' ),
					'disabled'                  => __( '已禁用', 'wpbridge' ),
					'healthy'                   => __( '正常', 'wpbridge' ),
					'degraded'                  => __( '降级', 'wpbridge' ),
					'failed_status'             => __( '失败', 'wpbridge' ),
					'test_success'              => __( '连接成功', 'wpbridge' ),
					'test_degraded'             => __( '连接异常', 'wpbridge' ),
					'cache_cleared'             => __( '缓存已清除', 'wpbridge' ),
					'logs_cleared'              => __( '日志已清除', 'wpbridge' ),
					'no_logs'                   => __( '暂无日志记录', 'wpbridge' ),
					'enter_key_name'            => __( '请输入 API Key 名称：', 'wpbridge' ),
					'key_generated'             => __( 'API Key 已生成，请妥善保存：', 'wpbridge' ),
					'key_warning'               => __( '此 Key 只会显示一次，请立即复制保存。', 'wpbridge' ),
					'key_revoked'               => __( 'API Key 已撤销', 'wpbridge' ),
					// 诊断工具相关
					'close_notice'              => __( '关闭此通知', 'wpbridge' ),
					'copied'                    => __( '已复制到剪贴板', 'wpbridge' ),
					'diagnostics_complete'      => __( '诊断完成', 'wpbridge' ),
					'environment_ok'            => __( '环境检查已完成', 'wpbridge' ),
					'diagnostics_report'        => __( 'WPBridge 诊断报告', 'wpbridge' ),
					'generated_at'              => __( '生成时间', 'wpbridge' ),
					'system_info'               => __( '系统信息', 'wpbridge' ),
					'environment_check'         => __( '环境检查', 'wpbridge' ),
					'config_check'              => __( '配置检查', 'wpbridge' ),
					'source_status'             => __( '更新源状态', 'wpbridge' ),
					'passed'                    => __( '通过', 'wpbridge' ),
					'warning'                   => __( '警告', 'wpbridge' ),
					'not_tested'                => __( '未测试', 'wpbridge' ),
					'status'                    => __( '状态', 'wpbridge' ),
					// 插件类型相关
					'type_free'                 => __( '免费', 'wpbridge' ),
					'type_commercial'           => __( '商业', 'wpbridge' ),
					'type_private'              => __( '私有', 'wpbridge' ),
					'type_unknown'              => __( '第三方', 'wpbridge' ),
					'type_saved'                => __( '插件类型已保存', 'wpbridge' ),
					'manual_mark'               => __( '手动标记', 'wpbridge' ),
					'manual_marked'             => __( '当前为手动标记', 'wpbridge' ),
					// 配置导入导出
					'config_exported'           => __( '配置已导出', 'wpbridge' ),
					'config_imported'           => __( '配置已导入', 'wpbridge' ),
					'import_failed'             => __( '导入失败', 'wpbridge' ),
					'invalid_file'              => __( '无效的配置文件', 'wpbridge' ),
					'confirm_import'            => __( '确定要导入配置吗？这将覆盖当前设置。', 'wpbridge' ),
					// 版本锁定
					'version_locked'            => __( '版本已锁定', 'wpbridge' ),
					'version_unlocked'          => __( '版本已解锁', 'wpbridge' ),
					'lock_current'              => __( '锁定当前版本', 'wpbridge' ),
					'lock_specific'             => __( '锁定指定版本', 'wpbridge' ),
					'lock_ignore'               => __( '忽略特定版本', 'wpbridge' ),
					'confirm_unlock'            => __( '确定要解锁此版本吗？', 'wpbridge' ),
					// 备份回滚
					'rollback_success'          => __( '回滚成功', 'wpbridge' ),
					'rollback_failed'           => __( '回滚失败', 'wpbridge' ),
					'confirm_rollback'          => __( '确定要回滚到此版本吗？当前版本将被覆盖。', 'wpbridge' ),
					'no_backups'                => __( '暂无备份', 'wpbridge' ),
					// 更新日志
					'changelog_title'           => __( '更新日志', 'wpbridge' ),
					'changelog_error'           => __( '获取更新日志失败', 'wpbridge' ),
					'loading'                   => __( '加载中...', 'wpbridge' ),
					'last_updated'              => __( '最后更新', 'wpbridge' ),
					'recent_versions'           => __( '最近版本', 'wpbridge' ),
					'no_changelog'              => __( '暂无更新日志', 'wpbridge' ),
					// 模态框通用
					'confirm_title'             => __( '确认操作', 'wpbridge' ),
					'confirm_btn'               => __( '确定', 'wpbridge' ),
					'cancel_btn'                => __( '取消', 'wpbridge' ),
					'delete_btn'                => __( '删除', 'wpbridge' ),
					'copy'                      => __( '复制', 'wpbridge' ),
					// 错误反馈
					'error_timeout'             => __( '请求超时，请检查网络后重试', 'wpbridge' ),
					'error_aborted'             => __( '请求已取消', 'wpbridge' ),
					'error_offline'             => __( '网络已断开，请检查网络连接', 'wpbridge' ),
					'error_forbidden'           => __( '权限不足，请刷新页面后重试', 'wpbridge' ),
					'error_server'              => __( '服务器错误，请稍后重试', 'wpbridge' ),
					'error_network'             => __( '无法连接服务器，请检查网络', 'wpbridge' ),
					// 删除更新源
					'confirm_delete_title'      => __( '删除更新源', 'wpbridge' ),
					// API Key
					'generate_api_key'          => __( '生成 API Key', 'wpbridge' ),
					'key_name_placeholder'      => __( '例如：我的应用', 'wpbridge' ),
					'key_name_required'         => __( '请输入名称', 'wpbridge' ),
					'key_generated_title'       => __( 'API Key 已生成', 'wpbridge' ),
					'revoke_key_title'          => __( '撤销 API Key', 'wpbridge' ),
					'revoke_btn'                => __( '撤销', 'wpbridge' ),
					// 清除日志
					'clear_logs_title'          => __( '清除日志', 'wpbridge' ),
					'clear_btn'                 => __( '清除', 'wpbridge' ),
					// 批量操作
					'bulk_action_title'         => __( '批量操作', 'wpbridge' ),
					'confirm_bulk_action'       => __( '确定要对选中的 {count} 个项目执行"{action}"操作吗？', 'wpbridge' ),
					'action_set_source'         => __( '设置更新源', 'wpbridge' ),
					'action_reset'              => __( '重置为默认', 'wpbridge' ),
					'action_disable'            => __( '禁用更新', 'wpbridge' ),
					// 导入配置
					'import_config_title'       => __( '导入配置', 'wpbridge' ),
					'import_btn'                => __( '导入', 'wpbridge' ),
					// 解锁版本
					'unlock_version_title'      => __( '解锁版本', 'wpbridge' ),
					'unlock_btn'                => __( '解锁', 'wpbridge' ),
					// 异步检测
					'no_plugins'                => __( '没有插件需要检测', 'wpbridge' ),
					'detecting'                 => __( '正在检测插件...', 'wpbridge' ),
					'detection_complete'        => __( '检测完成', 'wpbridge' ),
					'progress'                  => __( '检测进度', 'wpbridge' ),
					// 预设供应商
					'activate'                  => __( '激活', 'wpbridge' ),
					'deactivate_btn'            => __( '停用', 'wpbridge' ),
					'deactivate_preset_title'   => __( '停用供应商', 'wpbridge' ),
					'confirm_deactivate_preset' => __( '确定要停用此预设供应商吗？授权凭据将被清除。', 'wpbridge' ),
					'fill_required'             => __( '请填写必填字段', 'wpbridge' ),
				],
			]
		);
	}
}
