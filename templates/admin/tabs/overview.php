<?php
/**
 * 概览 Tab 内容 - 状态工作台（wenpai-admin-ui 4.0）
 *
 * @package WPBridge
 * @since   1.3.0
 * @var array $sources 源列表
 * @var array $stats   统计信息
 * @var array $settings 设置
 * @var array $health_status 健康状态
 * @var array $subscription 订阅信息
 * @var \WPBridge\Commercial\BridgeManager $bridge_manager
 */

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;

// 统计数据
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$plugins_count = count( get_plugins() );
$themes_count  = count( wp_get_themes() );

// 供应商统计
$vendor_manager = $bridge_manager->get_vendor_manager();
$vendors_info   = $vendor_manager->get_vendors_info();
$vendor_count   = count( $vendors_info );

// 健康源统计
$healthy_count = 0;
$failed_count  = 0;
foreach ( $health_status as $status ) {
	if ( is_array( $status ) && isset( $status['status'] ) ) {
		if ( 'healthy' === $status['status'] ) {
			++$healthy_count;
		} elseif ( 'failed' === $status['status'] ) {
			++$failed_count;
		}
	}
}
$total_checked       = count( $health_status );
$health_percent      = $total_checked > 0 ? round( ( $healthy_count / $total_checked ) * 100 ) : 0;
$health_status_class = $failed_count > 0 ? 'error' : ( $total_checked > $healthy_count ? 'warning' : 'success' );

// 订阅
$plan_label      = $subscription['label'] ?? 'Free';
$plan_name       = $subscription['plan'] ?? 'free';
$is_free         = 'free' === $plan_name;
$daily_downloads = $subscription['daily_downloads'] ?? 0;
$features        = $subscription['features'] ?? [];
$debug_mode      = ! empty( $settings['debug_mode'] );
$display         = SuiteIntegration::display();

$vendors_url  = AdminPage::page_url( [ 'tab' => 'vendors' ] );
$sources_url  = AdminPage::page_url( [ 'tab' => 'projects', 'subtab' => 'sources' ] );
$projects_url = AdminPage::page_url( [ 'tab' => 'projects', 'subtab' => 'plugins' ] );
$api_url      = AdminPage::page_url( [ 'tab' => 'api' ] );
$settings_url = AdminPage::page_url( [ 'tab' => 'settings' ] );
$diag_url     = AdminPage::page_url( [ 'tab' => 'diagnostics' ] );
?>

<?php if ( 0 === (int) $stats['total'] && 0 === $vendor_count ) : ?>
	<?php
	if ( class_exists( '\\Wenpai_Admin_UI', false ) ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '快速开始', 'wpbridge' ),
				'desc'  => __( '完成以下任一步骤，即可开始管理站点更新源。', 'wpbridge' ),
				'icon'  => 'sparkle',
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'title'      => __( '1. 激活供应商', 'wpbridge' ),
				'desc'       => __( '连接已购插件商城，自动获取正版更新推送。', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '前往供应商', 'wpbridge' ),
						'href'    => $vendors_url,
						'variant' => 'primary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'title'      => __( '2. 添加更新源', 'wpbridge' ),
				'desc'       => __( '添加自定义 Git 仓库、JSON API 或 ZIP 更新地址。', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '添加更新源', 'wpbridge' ),
						'href'    => $sources_url,
						'variant' => 'secondary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'title'      => __( '3. 配置项目规则', 'wpbridge' ),
				'desc'       => __( '为已安装插件与主题指定更新源或锁定版本。', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '管理项目', 'wpbridge' ),
						'href'    => $projects_url,
						'variant' => 'secondary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::card_close();
	}
	?>
<?php endif; ?>

<?php if ( $debug_mode && class_exists( '\\Wenpai_Admin_UI', false ) ) : ?>
	<?php
	\Wenpai_Admin_UI::notice(
		[
			'level' => 'warn',
			'text'  => __( '调试模式当前已开启，排查完成后建议在设置中关闭以降低性能开销。', 'wpbridge' ),
		]
	);
	?>
<?php endif; ?>

<!-- 核心指标（保留 4 枚可访问图标链接） -->
<div class="wpbridge-metrics">
	<div class="wpbridge-metric-card">
		<div class="wpbridge-metric-content">
			<div class="wpbridge-metric-label"><?php esc_html_e( '更新源', 'wpbridge' ); ?></div>
			<div class="wpbridge-metric-value"><?php echo esc_html( (string) $stats['total'] ); ?></div>
			<div class="wpbridge-metric-sub">
				<?php
				printf(
					/* translators: %d: enabled source count */
					esc_html__( '%d 个已启用', 'wpbridge' ),
					absint( $stats['enabled'] )
				);
				?>
			</div>
		</div>
		<a href="<?php echo esc_url( $sources_url ); ?>" class="wpbridge-metric-link" aria-label="<?php esc_attr_e( '查看更新源', 'wpbridge' ); ?>">
			<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
		</a>
	</div>

	<div class="wpbridge-metric-card">
		<div class="wpbridge-metric-content">
			<div class="wpbridge-metric-label"><?php esc_html_e( '受管项目', 'wpbridge' ); ?></div>
			<div class="wpbridge-metric-value"><?php echo esc_html( (string) ( $plugins_count + $themes_count ) ); ?></div>
			<div class="wpbridge-metric-sub">
				<?php
				printf(
					/* translators: 1: plugin count, 2: theme count */
					esc_html__( '%1$d 插件 · %2$d 主题', 'wpbridge' ),
					absint( $plugins_count ),
					absint( $themes_count )
				);
				?>
			</div>
		</div>
		<a href="<?php echo esc_url( $projects_url ); ?>" class="wpbridge-metric-link" aria-label="<?php esc_attr_e( '查看项目', 'wpbridge' ); ?>">
			<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
		</a>
	</div>

	<div class="wpbridge-metric-card">
		<div class="wpbridge-metric-content">
			<div class="wpbridge-metric-label"><?php esc_html_e( '供应商', 'wpbridge' ); ?></div>
			<div class="wpbridge-metric-value"><?php echo esc_html( (string) $vendor_count ); ?></div>
			<div class="wpbridge-metric-sub"><?php echo esc_html( $plan_label ); ?></div>
		</div>
		<a href="<?php echo esc_url( $vendors_url ); ?>" class="wpbridge-metric-link" aria-label="<?php esc_attr_e( '查看供应商', 'wpbridge' ); ?>">
			<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
		</a>
	</div>

	<div class="wpbridge-metric-card">
		<div class="wpbridge-metric-content">
			<div class="wpbridge-metric-label"><?php esc_html_e( '通道健康度', 'wpbridge' ); ?></div>
			<?php if ( $total_checked > 0 ) : ?>
				<div class="wpbridge-metric-value wpbridge-metric-value-<?php echo esc_attr( $health_status_class ); ?>">
					<?php echo esc_html( (string) $health_percent ); ?>%
				</div>
				<div class="wpbridge-metric-sub">
					<?php echo esc_html( (string) $healthy_count ); ?>/<?php echo esc_html( (string) $total_checked ); ?> <?php esc_html_e( '源正常', 'wpbridge' ); ?>
				</div>
			<?php else : ?>
				<div class="wpbridge-metric-value wpbridge-metric-value-muted">--</div>
				<div class="wpbridge-metric-sub"><?php esc_html_e( '待运行连通性测试', 'wpbridge' ); ?></div>
			<?php endif; ?>
		</div>
		<a href="<?php echo esc_url( $diag_url ); ?>" class="wpbridge-metric-link" aria-label="<?php esc_attr_e( '查看更新源健康度', 'wpbridge' ); ?>">
			<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
		</a>
	</div>
</div>

<!-- 快速入口 | 方案与权益 -->
<div class="wenpai-grid-2">
	<?php
	if ( class_exists( '\\Wenpai_Admin_UI', false ) ) {
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '常用操作', 'wpbridge' ),
				'icon'  => 'overview',
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'icon'       => 'globe',
				'title'      => __( '连接供应商', 'wpbridge' ),
				'desc'       => __( '接入商业插件商城，获取正版更新', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '进入', 'wpbridge' ),
						'href'    => $vendors_url,
						'variant' => 'secondary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'icon'       => 'cloud',
				'title'      => __( '管理更新源', 'wpbridge' ),
				'desc'       => __( '配置 Git 仓库、JSON API 或私有源', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '进入', 'wpbridge' ),
						'href'    => $sources_url,
						'variant' => 'secondary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'icon'       => 'code',
				'title'      => __( 'Bridge API', 'wpbridge' ),
				'desc'       => __( '主站授权后向子站点安全分发更新', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '进入', 'wpbridge' ),
						'href'    => $api_url,
						'variant' => 'secondary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::row(
			[
				'icon'       => 'settings',
				'title'      => __( '基础设置', 'wpbridge' ),
				'desc'       => __( '备份策略、缓存时间与导入导出', 'wpbridge' ),
				'right_html' => \Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '进入', 'wpbridge' ),
						'href'    => $settings_url,
						'variant' => 'secondary',
					]
				),
			]
		);
		\Wenpai_Admin_UI::card_close();
	}
	?>

	<div class="wpbridge-plan-section">
		<div class="wpbridge-plan-section-header">
			<div class="wpbridge-plan-section-title">
				<h3><?php echo $is_free ? esc_html__( '方案对比', 'wpbridge' ) : esc_html__( '当前权益', 'wpbridge' ); ?></h3>
				<?php
				if ( class_exists( '\\Wenpai_Admin_UI', false ) ) {
					\Wenpai_Admin_UI::pill(
						[
							'text'  => $plan_label,
							'state' => $is_free ? 'mute' : 'ok',
						]
					);
				}
				?>
			</div>
			<?php if ( ! $display['whitelabel'] ) : ?>
				<?php if ( $is_free ) : ?>
					<a href="https://mall.weixiaoduo.com/item/wpbridge-pro" target="_blank" rel="noopener" class="btn btn-primary">
						<?php esc_html_e( '升级 Pro', 'wpbridge' ); ?>
					</a>
				<?php elseif ( 'pro' === $plan_name ) : ?>
					<a href="https://mall.weixiaoduo.com/item/wpbridge-pro" target="_blank" rel="noopener" class="btn btn-primary">
						<?php esc_html_e( '升级企业版', 'wpbridge' ); ?>
					</a>
				<?php elseif ( 'pro_enterprise' === $plan_name ) : ?>
					<a href="https://mall.weixiaoduo.com/item/wpbridge-all-access" target="_blank" rel="noopener" class="btn btn-secondary">
						<?php esc_html_e( '了解 All Access', 'wpbridge' ); ?>
					</a>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php if ( $is_free ) : ?>
			<div class="wpbridge-plan-grid wpbridge-plan-grid--4col">
				<?php $current_plan = $plan_name; ?>
				<div class="wpbridge-plan-grid-header">
					<span></span>
					<span<?php echo 'free' === $current_plan ? ' class="wpbridge-plan-grid-current"' : ''; ?>><?php esc_html_e( '免费版', 'wpbridge' ); ?></span>
					<span<?php echo 'pro' === $current_plan ? ' class="wpbridge-plan-grid-current"' : ''; ?>><?php esc_html_e( '专业版', 'wpbridge' ); ?></span>
					<span<?php echo in_array( $current_plan, [ 'pro_enterprise', 'all_access' ], true ) ? ' class="wpbridge-plan-grid-current"' : ''; ?>><?php esc_html_e( '企业版', 'wpbridge' ); ?></span>
				</div>
				<div class="wpbridge-plan-grid-row">
					<span class="wpbridge-plan-grid-label wpbridge-plan-grid-label--stacked">
						<span>
							<?php esc_html_e( '商业产品下载', 'wpbridge' ); ?>
							<small class="wpbridge-plan-grid-hint"><?php esc_html_e( '从供应商处安装和更新商业插件/主题', 'wpbridge' ); ?></small>
						</span>
					</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-free">-</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro"><?php esc_html_e( '50 次/天', 'wpbridge' ); ?></span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro"><?php esc_html_e( '500 次/天', 'wpbridge' ); ?></span>
				</div>
				<div class="wpbridge-plan-grid-row">
					<span class="wpbridge-plan-grid-label wpbridge-plan-grid-label--stacked">
						<span>
							<?php esc_html_e( 'Bridge API', 'wpbridge' ); ?>
							<small class="wpbridge-plan-grid-hint"><?php esc_html_e( '单站维护更新源并向多站分发', 'wpbridge' ); ?></small>
						</span>
					</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-free">-</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro">&#10003;</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro">&#10003;</span>
				</div>
				<div class="wpbridge-plan-grid-row">
					<span class="wpbridge-plan-grid-label wpbridge-plan-grid-label--stacked">
						<span>
							<?php esc_html_e( 'Bridge Server', 'wpbridge' ); ?>
							<small class="wpbridge-plan-grid-hint"><?php esc_html_e( '子站连接主站 API 自动接收更新', 'wpbridge' ); ?></small>
						</span>
					</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-free">-</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro">&#10003;</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro">&#10003;</span>
				</div>
				<div class="wpbridge-plan-grid-row">
					<span class="wpbridge-plan-grid-label wpbridge-plan-grid-label--stacked">
						<span>
							<?php esc_html_e( '优先技术支持', 'wpbridge' ); ?>
							<small class="wpbridge-plan-grid-hint"><?php esc_html_e( '工单 24h 内响应', 'wpbridge' ); ?></small>
						</span>
					</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-free">-</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro">-</span>
					<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-pro">&#10003;</span>
				</div>
				<?php if ( 'all_access' !== $current_plan && ! $display['whitelabel'] ) : ?>
					<div class="wpbridge-plan-grid-row wpbridge-plan-grid-row--allaccess">
						<span class="wpbridge-plan-grid-label wpbridge-plan-grid-label--stacked">
							<span>
								<a href="https://mall.weixiaoduo.com/item/wpbridge-all-access" target="_blank" rel="noopener">All Access</a>
								<small class="wpbridge-plan-grid-hint"><?php esc_html_e( '全部产品更新、去限制补丁与原创中文语言包', 'wpbridge' ); ?></small>
							</span>
						</span>
						<span class="wpbridge-plan-grid-value wpbridge-plan-grid-value-allaccess"><?php esc_html_e( '全部产品 · 无限下载', 'wpbridge' ); ?></span>
					</div>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<div class="wpbridge-benefits">
				<?php
				$daily_label = $daily_downloads >= PHP_INT_MAX ? __( '无限', 'wpbridge' ) : (string) $daily_downloads;
				$benefits    = [
					[ 'yes', __( '自定义更新源', 'wpbridge' ), __( '无限', 'wpbridge' ), __( '支持私有仓库与自托管更新服务器', 'wpbridge' ) ],
					[ 'yes', __( '供应商连接', 'wpbridge' ), __( '无限', 'wpbridge' ), __( '支持接入商业插件商城', 'wpbridge' ) ],
					[ 'yes', __( '商业产品下载', 'wpbridge' ), $daily_label, __( '从供应商安装和更新商业插件/主题', 'wpbridge' ) ],
					[ in_array( 'bridge_api', $features, true ) ? 'yes' : 'no', 'Bridge API', '', __( '多站点统一分发更新', 'wpbridge' ) ],
					[ in_array( 'bridge_server', $features, true ) ? 'yes' : 'no', 'Bridge Server', '', __( '子站自动接收主站更新推送', 'wpbridge' ) ],
					[ in_array( 'priority_support', $features, true ) ? 'yes' : 'no', __( '优先技术支持', 'wpbridge' ), '', __( '工单 24h 内响应', 'wpbridge' ) ],
				];

				if ( 'all_access' === $plan_name ) {
					$benefits[] = [ 'yes', 'All Access', __( '已激活', 'wpbridge' ), __( '全部插件和主题持续更新推送', 'wpbridge' ) ];
					$benefits[] = [ 'yes', __( '中文翻译语言包', 'wpbridge' ), '', __( '商业产品完整中文语言包', 'wpbridge' ) ];
				}
				?>
				<?php foreach ( $benefits as $b ) : ?>
					<div class="wpbridge-benefit-item <?php echo 'yes' === $b[0] ? 'is-active' : 'is-inactive'; ?>">
						<span class="wpbridge-benefit-text">
							<span class="wpbridge-benefit-name">
								<?php echo esc_html( $b[1] ); ?>
								<?php if ( '' !== $b[2] ) : ?>
									<span class="wpbridge-benefit-value"><?php echo esc_html( $b[2] ); ?></span>
								<?php endif; ?>
							</span>
							<small class="wpbridge-benefit-desc"><?php echo esc_html( $b[3] ); ?></small>
						</span>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>
</div>

<?php
if ( class_exists( '\\Wenpai_Admin_UI', false ) && ! $display['whitelabel'] ) {
	\Wenpai_Admin_UI::affiliated_plugins(
		[
			'current_slug' => 'wpbridge',
			'only'         => [ 'wp-china-yes', 'wpmind', 'wpsss' ],
			'synergies'    => [
				'wp-china-yes' => __( '与文派叶子协同接管 WP.org 镜像与集中更新状态', 'wpbridge' ),
				'wpmind'       => __( '通过文派云桥统一维护站内 AI 能力组件更新', 'wpbridge' ),
				'wpsss'        => __( '将更新前备份与站点媒体协同托管至对象存储', 'wpbridge' ),
			],
		]
	);
}
?>
