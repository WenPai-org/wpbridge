<?php
/**
 * WordPress Site Health 集成
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

use WPBridge\Cache\HealthChecker;
use WPBridge\UpdateSource\SourceModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site Health 集成类
 */
class SiteHealth {

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->init_hooks();
	}

	private function init_hooks(): void {
		add_filter( 'site_status_tests', [ $this, 'add_tests' ] );
		add_filter( 'debug_information', [ $this, 'add_debug_info' ] );
	}

	public function add_tests( array $tests ): array {
		$tests['direct']['wpbridge_sources'] = [
			'label' => __( 'WPBridge 更新源状态', 'wpbridge' ),
			'test'  => [ $this, 'test_sources' ],
		];

		$tests['direct']['wpbridge_config'] = [
			'label' => __( 'WPBridge 配置检查', 'wpbridge' ),
			'test'  => [ $this, 'test_config' ],
		];

		$tests['direct']['wpbridge_updater_version'] = [
			'label' => __( 'WPBridge 自身更新检查', 'wpbridge' ),
			'test'  => [ $this, 'test_updater_version' ],
		];

		$tests['direct']['wpbridge_selfupdate_signature'] = [
			'label' => __( 'WPBridge 自身更新包签名校验', 'wpbridge' ),
			'test'  => [ $this, 'test_selfupdate_signature' ],
		];

		return $tests;
	}

	/**
	 * 生成 WPBridge 后台规范链接
	 *
	 * @param array<string, string> $query 附加查询参数.
	 */
	private function admin_page_url( array $query = [] ): string {
		if ( class_exists( '\\Wenpai_Admin_Menu', false ) ) {
			return \Wenpai_Admin_Menu::url( 'wpbridge', $query );
		}
		if ( class_exists( '\\WPBridge\\Admin\\AdminPage', false ) ) {
			return \WPBridge\Admin\AdminPage::page_url( $query );
		}
		$params = array_merge( [ 'page' => 'wpbridge' ], $query );
		return admin_url( 'options-general.php?' . http_build_query( $params ) );
	}

	/**
	 * 测试更新源状态
	 */
	public function test_sources(): array {
		$sources        = $this->settings->get_enabled_sources();
		$health_checker = new HealthChecker();

		$healthy        = 0;
		$degraded       = 0;
		$failed         = 0;
		$failed_sources = [];

		foreach ( $sources as $source ) {
			if ( ! $source instanceof SourceModel ) {
				$source = SourceModel::from_array( (array) $source );
			}
			$status = $health_checker->check( $source );

			if ( 'healthy' === $status->status ) {
				++$healthy;
			} elseif ( 'degraded' === $status->status ) {
				++$degraded;
			} else {
				++$failed;
				$failed_sources[] = $source->name;
			}
		}

		$total = count( $sources );

		if ( 0 === $total ) {
			return [
				'label'       => __( 'WPBridge: 未配置更新源', 'wpbridge' ),
				'status'      => 'recommended',
				'badge'       => [
					'label' => __( '推荐', 'wpbridge' ),
					'color' => 'orange',
				],
				'description' => sprintf(
					'<p>%s</p>',
					__( '您尚未启用任何更新源，可在文派云桥更新源页面开启所需通道。', 'wpbridge' ) // wenpai-lint-disable-line copy-hard-bans
				),
				'actions'     => sprintf(
					'<a href="%s">%s</a>',
					esc_url( $this->admin_page_url( [ 'tab' => 'sources' ] ) ),
					__( '管理更新源', 'wpbridge' )
				),
				'test'        => 'wpbridge_sources',
			];
		}

		if ( $failed > 0 ) {
			return [
				'label'       => sprintf(
					/* translators: %d: number of unavailable update sources */
					__( 'WPBridge: %d 个更新源不可用', 'wpbridge' ),
					$failed
				),
				'status'      => 'critical',
				'badge'       => [
					'label' => __( '错误', 'wpbridge' ),
					'color' => 'red',
				],
				'description' => sprintf(
					'<p>%s</p><p>%s: %s</p>',
					__( '部分更新源无法连接，可能影响对应插件或主题的更新检测。', 'wpbridge' ),
					__( '不可用的更新源', 'wpbridge' ),
					implode( ', ', $failed_sources )
				),
				'actions'     => sprintf(
					'<a href="%s">%s</a>',
					esc_url( $this->admin_page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] ) ),
					__( '查看诊断', 'wpbridge' )
				),
				'test'        => 'wpbridge_sources',
			];
		}

		if ( $degraded > 0 ) {
			return [
				'label'       => sprintf(
					/* translators: %d: number of slow update sources */
					__( 'WPBridge: %d 个更新源响应较慢', 'wpbridge' ),
					$degraded
				),
				'status'      => 'recommended',
				'badge'       => [
					'label' => __( '警告', 'wpbridge' ),
					'color' => 'orange',
				],
				'description' => sprintf(
					'<p>%s</p>',
					__( '部分更新源响应时间较长，可能影响更新检查速度。', 'wpbridge' )
				),
				'actions'     => sprintf(
					'<a href="%s">%s</a>',
					esc_url( $this->admin_page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] ) ),
					__( '查看诊断', 'wpbridge' )
				),
				'test'        => 'wpbridge_sources',
			];
		}

		return [
			'label'       => sprintf(
				/* translators: %d: number of healthy update sources */
				__( 'WPBridge: 所有 %d 个更新源正常', 'wpbridge' ),
				$healthy
			),
			'status'      => 'good',
			'badge'       => [
				'label' => __( '正常', 'wpbridge' ),
				'color' => 'green',
			],
			'description' => sprintf(
				'<p>%s</p>',
				__( '所有已启用的更新源均可正常连接。', 'wpbridge' )
			),
			'test'        => 'wpbridge_sources',
		];
	}

	/**
	 * 测试配置
	 */
	public function test_config(): array {
		$issues = [];

		if ( $this->settings->is_debug() ) {
			$issues[] = __( '调试模式已启用，建议在正式站点排障结束后关闭', 'wpbridge' );
		}

		if ( $this->settings->get_cache_ttl() < 3600 ) {
			$issues[] = __( '缓存时间设置过短，可能导致频繁请求', 'wpbridge' );
		}

		if ( ! $this->settings->get( 'backup_enabled', true ) ) {
			$issues[] = __( '更新前备份已关闭，建议启用以便回滚', 'wpbridge' );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			$issues[] = __( 'PHP ZipArchive 扩展未安装，备份功能将不可用', 'wpbridge' );
		}

		if ( ! empty( $issues ) ) {
			return [
				'label'       => __( 'WPBridge: 配置需要优化', 'wpbridge' ),
				'status'      => 'recommended',
				'badge'       => [
					'label' => __( '建议', 'wpbridge' ),
					'color' => 'orange',
				],
				'description' => sprintf(
					'<p>%s</p><ul><li>%s</li></ul>',
					__( '发现以下配置项可优化：', 'wpbridge' ),
					implode( '</li><li>', $issues )
				),
				'actions'     => sprintf(
					'<a href="%s">%s</a>',
					esc_url( $this->admin_page_url( [ 'tab' => 'settings' ] ) ),
					__( '调整设置', 'wpbridge' )
				),
				'test'        => 'wpbridge_config',
			];
		}

		return [
			'label'       => __( 'WPBridge: 配置正常', 'wpbridge' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( '正常', 'wpbridge' ),
				'color' => 'green',
			],
			'description' => sprintf(
				'<p>%s</p>',
				__( 'WPBridge 配置正确，各项本地策略正常运行。', 'wpbridge' )
			),
			'test'        => 'wpbridge_config',
		];
	}

	/**
	 * 测试插件头版本号与 WPBRIDGE_VERSION 是否一致
	 */
	public function test_updater_version(): array {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data    = get_plugin_data( WPBRIDGE_FILE, false, false );
		$header_version = sanitize_text_field( (string) ( $plugin_data['Version'] ?? '' ) );

		$plugins_url = admin_url( 'plugins.php' );
		if ( is_multisite() && is_plugin_active_for_network( WPBRIDGE_BASENAME ) ) {
			$plugins_url = network_admin_url( 'plugins.php' );
		}

		if ( '' !== $header_version && WPBRIDGE_VERSION === $header_version ) {
			return [
				'label'       => __( 'WPBridge: 自身更新检查正常', 'wpbridge' ),
				'status'      => 'good',
				'badge'       => [
					'label' => __( '正常', 'wpbridge' ),
					'color' => 'green',
				],
				'description' => sprintf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: WPBridge version */
							__( '插件头版本号与运行中的版本号一致（%s），云桥自身的更新检查正常进行。', 'wpbridge' ),
							WPBRIDGE_VERSION
						)
					)
				),
				'test'        => 'wpbridge_updater_version',
			];
		}

		return [
			'label'       => __( 'WPBridge: 自身更新检查已暂停', 'wpbridge' ),
			'status'      => 'recommended',
			'badge'       => [
				'label' => __( '建议', 'wpbridge' ),
				'color' => 'orange',
			],
			'description' => sprintf(
				'<p>%s</p><p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: version in the plugin file header, 2: running WPBRIDGE_VERSION */
						__( '插件主文件头部的版本号（%1$s）与运行中的版本号（%2$s）不一致或为空，云桥自身的更新检查和插件详情请求已暂停，此站点将收不到 WPBridge 的更新。', 'wpbridge' ),
						'' === $header_version ? __( '空', 'wpbridge' ) : $header_version,
						WPBRIDGE_VERSION
					)
				),
				esc_html__( '请重新安装当前版本的 WPBridge，或检查 wpbridge.php 是否被手动修改、只部署了部分文件或已损坏。', 'wpbridge' )
			),
			'actions'     => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $plugins_url ),
				esc_html__( '打开插件页', 'wpbridge' )
			),
			'test'        => 'wpbridge_updater_version',
		];
	}

	/**
	 * 自更新包签名校验状态
	 */
	public function test_selfupdate_signature(): array {
		$good_badge = [
			'label' => __( '正常', 'wpbridge' ),
			'color' => 'green',
		];

		$overridden = (bool) apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'wenpai_updater_override',
			false,
			dirname( WPBRIDGE_BASENAME )
		);
		if ( $overridden ) {
			return [
				'label'       => __( 'WPBridge: 自身更新已由集中更新接管', 'wpbridge' ),
				'status'      => 'good',
				'badge'       => $good_badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html__( 'WPBridge 自身的更新由 wp-china-yes 集中更新接管，本插件的自更新签名策略（包括 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS）不在此生效。', 'wpbridge' )
				),
				'test'        => 'wpbridge_selfupdate_signature',
			];
		}

		if ( defined( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ) ) {
			$valid_keys = is_array( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS ) && class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' )
				? \WPBridge\Security\PackageIntegrityVerifier::trusted_keys( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS )
				: [];

			if ( [] === $valid_keys ) {
				return [
					'label'       => __( '配置错误：WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 无有效公钥，自更新已暂停', 'wpbridge' ),
					'status'      => 'recommended',
					'badge'       => [
						'label' => __( '建议', 'wpbridge' ),
						'color' => 'orange',
					],
					'description' => sprintf(
						'<p>%s</p><p>%s</p>',
						esc_html__( '配置错误：WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 无有效公钥，自更新已暂停', 'wpbridge' ),
						esc_html__( '常量已定义，严格验签已开启，但其中没有格式有效的签名公钥（应为以 kid 为键的数组）。在修正或删除该常量之前，WPBridge 不会提供或安装自身的更新。', 'wpbridge' )
					),
					'test'        => 'wpbridge_selfupdate_signature',
				];
			}

			return [
				'label'       => __( 'WPBridge: 自身更新包严格验签已启用', 'wpbridge' ),
				'status'      => 'good',
				'badge'       => $good_badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: %d: number of valid configured public keys */
							__( '已在 wp-config.php 配置 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS（%d 个公钥）。WPBridge 自身的更新包必须携带有效的数字签名和 SHA-256 摘要，缺少或无效时会拒绝更新。', 'wpbridge' ),
							count( $valid_keys )
						)
					)
				),
				'test'        => 'wpbridge_selfupdate_signature',
			];
		}

		return [
			'label'       => __( 'WPBridge: 自身更新包签名校验（未启用严格模式）', 'wpbridge' ),
			'status'      => 'good',
			'badge'       => $good_badge,
			'description' => sprintf(
				'<p>%s</p><p>%s</p>',
				esc_html__( 'WPBridge 自身的更新包目前不强制要求签名：更新服务器提供 SHA-256 时会校验摘要；带签名且已配置 WPBRIDGE_ARTIFACT_PUBLIC_KEYS 时会验证签名，无效即拒绝；没有签名时照常更新并记录日志。', 'wpbridge' ),
				esc_html__( '更新服务器开始发布签名后，可在 wp-config.php 定义 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 启用严格验签，之后缺少签名或签名无效的自更新都会被拒绝。', 'wpbridge' )
			),
			'test'        => 'wpbridge_selfupdate_signature',
		];
	}

	/**
	 * 添加调试信息
	 */
	public function add_debug_info( array $info ): array {
		$sources         = $this->settings->get_sources();
		$enabled_sources = $this->settings->get_enabled_sources();
		$version_lock    = VersionLock::get_instance();
		$backup_manager  = BackupManager::get_instance();

		$info['wpbridge'] = [
			'label'  => 'WPBridge',
			'fields' => [
				'version'         => [ 'label' => __( '版本', 'wpbridge' ), 'value' => WPBRIDGE_VERSION ],
				'total_sources'   => [ 'label' => __( '总更新源数', 'wpbridge' ), 'value' => count( $sources ) ],
				'enabled_sources' => [ 'label' => __( '已启用更新源', 'wpbridge' ), 'value' => count( $enabled_sources ) ],
				'locked_items'    => [ 'label' => __( '已锁定项目数', 'wpbridge' ), 'value' => count( $version_lock->get_all() ) ],
				'backup_size'     => [ 'label' => __( '备份总大小', 'wpbridge' ), 'value' => size_format( $backup_manager->get_total_size() ) ],
				'debug_mode'      => [ 'label' => __( '调试模式', 'wpbridge' ), 'value' => $this->settings->is_debug() ? __( '已启用', 'wpbridge' ) : __( '已关闭', 'wpbridge' ) ],
				'cache_ttl'       => [ 'label' => __( '缓存时间', 'wpbridge' ), 'value' => human_time_diff( 0, $this->settings->get_cache_ttl() ) ],
				'backup_enabled'  => [ 'label' => __( '更新前备份', 'wpbridge' ), 'value' => $this->settings->get( 'backup_enabled', true ) ? __( '已启用', 'wpbridge' ) : __( '已关闭', 'wpbridge' ) ],
			],
		];

		return $info;
	}
}
