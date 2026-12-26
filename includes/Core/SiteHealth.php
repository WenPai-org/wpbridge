<?php
/**
 * WordPress Site Health 集成（合并为 2 项精简中文检查并支持白标中性化）
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

use WPBridge\Cache\HealthChecker;
use WPBridge\UpdateSource\SourceModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteHealth {

	private ?Settings $settings = null;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->init_hooks();
	}

	private function init_hooks(): void {
		add_filter( 'site_status_tests', [ $this, 'add_tests' ] );
		add_filter( 'debug_information', [ $this, 'add_debug_info' ] );
	}

	private function brand_name(): string {
		if ( class_exists( '\\WPBridge\\Admin\\SuiteIntegration' ) ) {
			$display = \WPBridge\Admin\SuiteIntegration::display();
			if ( ! empty( $display['brand'] ) && is_string( $display['brand'] ) ) {
				return $display['brand'];
			}
		}
		return __( '文派云桥', 'wpbridge' ); // wenpai-lint-disable-line copy-hard-bans
	}

	private function plain_text( string $html ): string {
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			return wp_strip_all_tags( $html );
		}
		return trim( (string) preg_replace( '/<[^>]*>/', '', $html ) );
	}

	public function add_tests( array $tests ): array {
		$brand = $this->brand_name();

		$tests['direct']['wpbridge_sources'] = [
			'label' => sprintf( /* translators: %s: plugin brand name */ __( '%s：更新源状态', 'wpbridge' ), $brand ),
			'test'  => [ $this, 'test_sources' ],
		];
		$tests['direct']['wpbridge_config']  = [
			'label' => sprintf( /* translators: %s: plugin brand name */ __( '%s：配置与更新安全', 'wpbridge' ), $brand ),
			'test'  => [ $this, 'test_config' ],
		];

		return $tests;
	}

	/**
	 * @param array<string, string> $query 附加查询参数.
	 */
	private function admin_page_url( array $query = [] ): string {
		if ( class_exists( '\\Wenpai_Admin_Menu', false ) ) {
			return \Wenpai_Admin_Menu::url( 'wpbridge', $query );
		}
		if ( class_exists( '\\WPBridge\\Admin\\AdminPage', false ) ) {
			return \WPBridge\Admin\AdminPage::page_url( $query );
		}
		return admin_url( 'options-general.php?' . http_build_query( array_merge( [ 'page' => 'wpbridge' ], $query ) ) );
	}

	public function test_sources(): array {
		$brand          = $this->brand_name();
		$sources        = $this->settings instanceof Settings ? $this->settings->get_enabled_sources() : [];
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

		if ( empty( $sources ) ) {
			return [
				'label'       => sprintf( /* translators: %s: plugin brand name */ __( '%s：未启用更新源', 'wpbridge' ), $brand ),
				'status'      => 'recommended',
				'badge'       => [ 'label' => __( '推荐', 'wpbridge' ), 'color' => 'orange' ],
				'description' => sprintf(
					'<p>%s</p>',
					esc_html( sprintf( /* translators: %s: plugin brand name */ __( '您尚未启用任何更新源，可在%s更新源页面开启所需通道。', 'wpbridge' ), $brand ) )
				),
				'actions'     => sprintf( '<a href="%s">%s</a>', esc_url( $this->admin_page_url( [ 'tab' => 'sources' ] ) ), esc_html__( '管理更新源', 'wpbridge' ) ),
				'test'        => 'wpbridge_sources',
			];
		}

		if ( $failed > 0 ) {
			return [
				'label'       => sprintf( /* translators: 1: brand, 2: failed count */ __( '%1$s：%2$d 个更新源不可用', 'wpbridge' ), $brand, $failed ),
				'status'      => 'critical',
				'badge'       => [ 'label' => __( '错误', 'wpbridge' ), 'color' => 'red' ],
				'description' => sprintf(
					'<p>%s</p><p>%s：%s</p>',
					esc_html__( '部分更新源无法连接，可能影响对应插件或主题的更新检测。', 'wpbridge' ),
					esc_html__( '不可用的更新源', 'wpbridge' ),
					esc_html( implode( '、', $failed_sources ) )
				),
				'actions'     => sprintf( '<a href="%s">%s</a>', esc_url( $this->admin_page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] ) ), esc_html__( '查看诊断', 'wpbridge' ) ),
				'test'        => 'wpbridge_sources',
			];
		}

		if ( $degraded > 0 ) {
			return [
				'label'       => sprintf( /* translators: 1: brand, 2: slow count */ __( '%1$s：%2$d 个更新源响应较慢', 'wpbridge' ), $brand, $degraded ),
				'status'      => 'recommended',
				'badge'       => [ 'label' => __( '警告', 'wpbridge' ), 'color' => 'orange' ],
				'description' => '<p>' . esc_html__( '部分更新源响应时间较长，可能影响更新检查速度。', 'wpbridge' ) . '</p>',
				'actions'     => sprintf( '<a href="%s">%s</a>', esc_url( $this->admin_page_url( [ 'tab' => 'settings', 'section' => 'diagnostics' ] ) ), esc_html__( '查看诊断', 'wpbridge' ) ),
				'test'        => 'wpbridge_sources',
			];
		}

		return [
			'label'       => sprintf( /* translators: 1: brand, 2: healthy count */ __( '%1$s：全部 %2$d 个更新源正常', 'wpbridge' ), $brand, $healthy ),
			'status'      => 'good',
			'badge'       => [ 'label' => __( '正常', 'wpbridge' ), 'color' => 'green' ],
			'description' => '<p>' . esc_html__( '所有已启用的更新源均可正常连接。', 'wpbridge' ) . '</p>',
			'test'        => 'wpbridge_sources',
		];
	}

	/**
	 * 合并检查本地配置、插件版本一致性与自身更新签名策略
	 */
	public function test_config(): array {
		$brand   = $this->brand_name();
		$issues  = [];
		$actions = [];

		if ( $this->settings instanceof Settings ) {
			if ( $this->settings->is_debug() ) {
				$issues[] = __( '调试日志已启用，建议在正式站点排障结束后关闭', 'wpbridge' );
			}
			if ( $this->settings->get_cache_ttl() < 3600 ) {
				$issues[] = __( '缓存时长设置过短，可能导致频繁请求', 'wpbridge' );
			}
			if ( ! $this->settings->get( 'backup_enabled', true ) ) {
				$issues[] = __( '升级前自动备份已关闭，建议启用以便回退', 'wpbridge' );
			}
			if ( ! class_exists( 'ZipArchive' ) ) {
				$issues[] = __( 'PHP ZipArchive 扩展未安装，快照备份功能不可用', 'wpbridge' );
			}
			if ( ! empty( $issues ) ) {
				$actions[] = sprintf( '<a href="%s">%s</a>', esc_url( $this->admin_page_url( [ 'tab' => 'settings' ] ) ), esc_html__( '调整设置', 'wpbridge' ) );
			}
		}

		$version_check = $this->test_updater_version();
		if ( 'good' !== ( $version_check['status'] ?? 'good' ) ) {
			$issues[] = $this->plain_text( (string) ( $version_check['description'] ?? $version_check['label'] ?? '' ) );
			if ( ! empty( $version_check['actions'] ) ) {
				$actions[] = (string) $version_check['actions'];
			}
		}

		$sig_check = $this->test_selfupdate_signature();
		if ( 'good' !== ( $sig_check['status'] ?? 'good' ) ) {
			$issues[] = $this->plain_text( (string) ( $sig_check['description'] ?? $sig_check['label'] ?? '' ) );
		}

		if ( ! empty( $issues ) ) {
			$result = [
				'label'       => sprintf( /* translators: %s: brand */ __( '%s：配置与更新安全需要关注', 'wpbridge' ), $brand ),
				'status'      => 'recommended',
				'badge'       => [ 'label' => __( '建议', 'wpbridge' ), 'color' => 'orange' ],
				'description' => sprintf(
					'<p>%s</p><ul><li>%s</li></ul>',
					esc_html__( '发现以下配置或更新安全项需要关注：', 'wpbridge' ),
					implode( '</li><li>', array_map( 'esc_html', $issues ) )
				),
				'test'        => 'wpbridge_config',
			];
			if ( ! empty( $actions ) ) {
				$result['actions'] = implode( ' ', $actions );
			}
			return $result;
		}

		$sig_note = $this->plain_text( (string) ( $sig_check['description'] ?? '' ) );
		return [
			'label'       => sprintf( /* translators: %s: brand */ __( '%s：配置与更新安全正常', 'wpbridge' ), $brand ),
			'status'      => 'good',
			'badge'       => [ 'label' => __( '正常', 'wpbridge' ), 'color' => 'green' ],
			'description' => sprintf(
				'<p>%s</p>%s',
				esc_html( sprintf( /* translators: %s: brand */ __( '%s本地策略、版本号一致性与自身更新校验均正常运行。', 'wpbridge' ), $brand ) ),
				'' !== $sig_note ? '<p>' . esc_html( $sig_note ) . '</p>' : ''
			),
			'test'        => 'wpbridge_config',
		];
	}

	public function test_updater_version(): array {
		$brand = $this->brand_name();
		if ( ! defined( 'WPBRIDGE_FILE' ) || ! defined( 'WPBRIDGE_VERSION' ) ) {
			return [
				'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新检查正常', 'wpbridge' ), $brand ),
				'status'      => 'good',
				'badge'       => [ 'label' => __( '正常', 'wpbridge' ), 'color' => 'green' ],
				'description' => '<p>' . esc_html__( '自身更新版本校验正常。', 'wpbridge' ) . '</p>',
				'test'        => 'wpbridge_config',
			];
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data    = get_plugin_data( WPBRIDGE_FILE, false, false );
		$header_version = sanitize_text_field( (string) ( $plugin_data['Version'] ?? '' ) );
		$plugins_url    = admin_url( 'plugins.php' );
		if ( is_multisite() && defined( 'WPBRIDGE_BASENAME' ) && is_plugin_active_for_network( WPBRIDGE_BASENAME ) ) {
			$plugins_url = network_admin_url( 'plugins.php' );
		}

		if ( '' !== $header_version && WPBRIDGE_VERSION === $header_version ) {
			return [
				'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新检查正常', 'wpbridge' ), $brand ),
				'status'      => 'good',
				'badge'       => [ 'label' => __( '正常', 'wpbridge' ), 'color' => 'green' ],
				'description' => sprintf(
					'<p>%s</p>',
					esc_html( sprintf( /* translators: %s: plugin version */ __( '插件头版本号与运行中的版本号一致（%s），自身更新检查正常进行。', 'wpbridge' ), WPBRIDGE_VERSION ) )
				),
				'test'        => 'wpbridge_config',
			];
		}

		return [
			'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新检查已暂停', 'wpbridge' ), $brand ),
			'status'      => 'recommended',
			'badge'       => [ 'label' => __( '建议', 'wpbridge' ), 'color' => 'orange' ],
			'description' => sprintf(
				'<p>%s</p><p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: header version, 2: running version, 3: brand */
						__( '插件主文件头部的版本号（%1$s）与运行中的版本号（%2$s）不一致或为空，%3$s自身的更新检查已暂停。', 'wpbridge' ),
						'' === $header_version ? __( '空', 'wpbridge' ) : $header_version,
						WPBRIDGE_VERSION,
						$brand
					)
				),
				esc_html( sprintf( /* translators: %s: brand */ __( '请重新安装当前版本的%s，或检查插件主文件是否部署不完整。', 'wpbridge' ), $brand ) )
			),
			'actions'     => sprintf( '<a href="%s">%s</a>', esc_url( $plugins_url ), esc_html__( '打开插件页', 'wpbridge' ) ),
			'test'        => 'wpbridge_config',
		];
	}

	public function test_selfupdate_signature(): array {
		$brand      = $this->brand_name();
		$good_badge = [ 'label' => __( '正常', 'wpbridge' ), 'color' => 'green' ];
		$overridden = function_exists( 'apply_filters' ) && defined( 'WPBRIDGE_BASENAME' )
			? (bool) apply_filters( 'wenpai_updater_override', false, dirname( WPBRIDGE_BASENAME ) ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			: false;

		if ( $overridden ) {
			return [
				'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新已由集中更新接管', 'wpbridge' ), $brand ),
				'status'      => 'good',
				'badge'       => $good_badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html( sprintf( /* translators: %s: brand */ __( '%s自身的更新已由站点集中更新机制统一接管，本地自更新签名策略不单独生效。', 'wpbridge' ), $brand ) )
				),
				'test'        => 'wpbridge_config',
			];
		}

		if ( defined( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ) ) {
			$valid_keys = is_array( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS ) && class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' )
				? \WPBridge\Security\PackageIntegrityVerifier::trusted_keys( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS )
				: [];

			if ( [] === $valid_keys ) {
				return [
					'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新签名公钥配置无效，自更新已暂停', 'wpbridge' ), $brand ),
					'status'      => 'recommended',
					'badge'       => [ 'label' => __( '建议', 'wpbridge' ), 'color' => 'orange' ],
					'description' => sprintf(
						'<p>%s</p><p>%s</p>',
						esc_html__( '站点已开启自身更新严格验签，但未检测到格式有效的签名公钥，自身更新已暂停。', 'wpbridge' ),
						esc_html( sprintf( /* translators: %s: brand */ __( '请在站点配置中修正或移除无效的签名公钥配置；修复前，%s不会自动安装自身更新。', 'wpbridge' ), $brand ) )
					),
					'test'        => 'wpbridge_config',
				];
			}

			return [
				'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新包严格验签已启用', 'wpbridge' ), $brand ),
				'status'      => 'good',
				'badge'       => $good_badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: valid key count, 2: brand */
							__( '已配置 %1$d 个有效签名公钥，%2$s自身的更新包必须携带有效的数字签名和 SHA-256 摘要，缺少或无效时会拒绝更新。', 'wpbridge' ),
							count( $valid_keys ),
							$brand
						)
					)
				),
				'test'        => 'wpbridge_config',
			];
		}

		return [
			'label'       => sprintf( /* translators: %s: brand */ __( '%s：自身更新包完整性校验正常', 'wpbridge' ), $brand ),
			'status'      => 'good',
			'badge'       => $good_badge,
			'description' => sprintf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: brand */
						__( '%s自身的更新包在服务端提供 SHA-256 摘要或数字签名时会自动校验完整性，校验失败即拒绝安装；如需强制全部自身更新携带签名，可在站点配置中启用严格验签公钥。', 'wpbridge' ),
						$brand
					)
				)
			),
			'test'        => 'wpbridge_config',
		];
	}

	public function add_debug_info( array $info ): array {
		if ( ! $this->settings instanceof Settings ) {
			return $info;
		}
		$brand           = $this->brand_name();
		$sources         = $this->settings->get_sources();
		$enabled_sources = $this->settings->get_enabled_sources();
		$version_lock    = VersionLock::get_instance();
		$backup_manager  = BackupManager::get_instance();

		$info['wpbridge'] = [
			'label'  => $brand,
			'fields' => [
				'version'         => [ 'label' => __( '版本', 'wpbridge' ), 'value' => WPBRIDGE_VERSION ],
				'total_sources'   => [ 'label' => __( '总更新源数', 'wpbridge' ), 'value' => count( $sources ) ],
				'enabled_sources' => [ 'label' => __( '已启用更新源', 'wpbridge' ), 'value' => count( $enabled_sources ) ],
				'locked_items'    => [ 'label' => __( '已锁定项目数', 'wpbridge' ), 'value' => count( $version_lock->get_all() ) ],
				'backup_size'     => [ 'label' => __( '备份总大小', 'wpbridge' ), 'value' => size_format( $backup_manager->get_total_size() ) ],
				'debug_mode'      => [ 'label' => __( '调试日志', 'wpbridge' ), 'value' => $this->settings->is_debug() ? __( '已启用', 'wpbridge' ) : __( '已关闭', 'wpbridge' ) ],
				'cache_ttl'       => [ 'label' => __( '缓存时长', 'wpbridge' ), 'value' => human_time_diff( 0, $this->settings->get_cache_ttl() ) ],
				'backup_enabled'  => [ 'label' => __( '升级前自动备份', 'wpbridge' ), 'value' => $this->settings->get( 'backup_enabled', true ) ? __( '已启用', 'wpbridge' ) : __( '已关闭', 'wpbridge' ) ],
			],
		];

		return $info;
	}
}
