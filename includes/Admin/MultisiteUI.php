<?php
/**
 * Multisite M1 Network Admin workbench & provenance UI helpers for WPBridge (MULTISITE-STD-2026-20).
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Core\MultisiteStore;
use WPBridge\Core\Settings;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Network Admin `.wenpai-app` settings screen and subsite provenance helpers.
 */
final class MultisiteUI {

	public const NETWORK_SLUG = 'wpbridge-network';
	public const SAVE_ACTION  = 'wpbridge_save_network';

	/**
	 * Register Network Admin hooks.
	 */
	public function init(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'network_admin_menu', [ $this, 'register_network_menu' ] );
		add_action( 'network_admin_edit_' . self::SAVE_ACTION, [ $this, 'handle_network_save' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_network_assets' ] );
	}

	/**
	 * Register Network Admin Settings submenu.
	 */
	public function register_network_menu(): void {
		$display    = SuiteIntegration::display();
		$menu_label = '' !== $display['menu_label']
			? $display['menu_label']
			: ( ! empty( $display['whitelabel'] ) ? __( '更新', 'wpbridge' ) : __( '云桥', 'wpbridge' ) );
		if ( function_exists( 'add_submenu_page' ) ) {
			add_submenu_page(
				'settings.php',
				$display['brand'],
				$menu_label,
				'manage_network_options',
				self::NETWORK_SLUG,
				[ $this, 'render_network_page' ]
			);
		}
	}

	/**
	 * Enqueue wenpai-admin-ui kit on the Network Admin page.
	 */
	public function enqueue_network_assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( self::NETWORK_SLUG !== $page ) {
			return;
		}
		self::ensure_kit_loaded();
		if ( class_exists( '\Wenpai_Admin_Loader', false ) ) {
			\Wenpai_Admin_Loader::enqueue(
				[
					'full' => true,
					'body' => 'wpbridge-admin',
				]
			);
		}
	}

	/**
	 * Ensure wenpai-admin-ui kit is loaded.
	 */
	private static function ensure_kit_loaded(): void {
		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}
		if ( ! class_exists( '\Wenpai_Admin_UI', false ) && defined( 'WPBRIDGE_PATH' ) && is_readable( WPBRIDGE_PATH . 'lib/wenpai-admin-ui/php/load.php' ) ) {
			require_once WPBRIDGE_PATH . 'lib/wenpai-admin-ui/php/load.php';
		}
	}

	/**
	 * Build Network Admin URL for WPBridge.
	 *
	 * @param array<string, string> $args Optional query args.
	 */
	public static function network_settings_url( array $args = [] ): string {
		$query = array_merge( [ 'page' => self::NETWORK_SLUG ], $args );
		if ( function_exists( 'network_admin_url' ) && function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( $query, network_admin_url( 'settings.php' ) );
		}
		return 'settings.php?' . http_build_query( $query );
	}

	/**
	 * Catalog of M1 network-lockable fields.
	 *
	 * @return array<string, array{label: string, meta: string}>
	 */
	public static function lock_catalog(): array {
		return [
			'signature_verification' => [
				'label' => __( '安装包签名校验', 'wpbridge' ),
				'meta'  => __( '安全策略', 'wpbridge' ),
			],
			'backup_enabled'         => [
				'label' => __( '升级前自动备份', 'wpbridge' ),
				'meta'  => __( '快照回退', 'wpbridge' ),
			],
			'fallback_enabled'       => [
				'label' => __( '通道故障自动回退', 'wpbridge' ),
				'meta'  => __( '主备路由', 'wpbridge' ),
			],
			'cache_ttl'              => [
				'label' => __( '缓存时长', 'wpbridge' ),
				'meta'  => __( '轮询节奏', 'wpbridge' ),
			],
			'request_timeout'        => [
				'label' => __( '请求超时', 'wpbridge' ),
				'meta'  => __( '网络请求', 'wpbridge' ),
			],
			'debug_mode'             => [
				'label' => __( '调试日志', 'wpbridge' ),
				'meta'  => __( '排障诊断', 'wpbridge' ),
			],
		];
	}

	/**
	 * Resolve field provenance on a subsite.
	 */
	public static function field_provenance( string $key ): string {
		$consts = MultisiteStore::constant_map();
		if ( isset( $consts[ $key ] ) && defined( $consts[ $key ] ) ) {
			return 'constant';
		}
		if ( MultisiteStore::is_key_locked( $key ) ) {
			return 'network_locked';
		}
		$local = function_exists( 'get_option' ) ? get_option( Settings::OPTION_SETTINGS, [] ) : [];
		if ( is_array( $local ) && array_key_exists( $key, $local ) ) {
			$net = MultisiteStore::read_network_values();
			if ( ! array_key_exists( $key, $net ) || wp_json_encode( $local[ $key ] ) !== wp_json_encode( $net[ $key ] ) ) {
				return 'site_override';
			}
		}
		return 'network_default';
	}

	/**
	 * Summarize locked, inherited, and overridden counts.
	 *
	 * @param string[] $keys Optional subset of keys.
	 * @return array{locked: int, inherited: int, overridden: int}
	 */
	public static function provenance_summary( array $keys = [] ): array {
		$target = ! empty( $keys ) ? $keys : array_keys( self::lock_catalog() );
		$counts = [
			'locked'     => 0,
			'inherited'  => 0,
			'overridden' => 0,
		];
		foreach ( $target as $k ) {
			$src = self::field_provenance( (string) $k );
			if ( 'constant' === $src || 'network_locked' === $src ) {
				++$counts['locked'];
			} elseif ( 'site_override' === $src ) {
				++$counts['overridden'];
			} else {
				++$counts['inherited'];
			}
		}
		return $counts;
	}

	/**
	 * Render Multisite scope banner on Network Admin or subsite settings.
	 *
	 * @param bool     $is_network True when rendering Network Admin.
	 * @param string[] $keys       Optional keys for summary counts.
	 */
	public static function render_scope_banner( bool $is_network = false, array $keys = [] ): void {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return;
		}
		self::ensure_kit_loaded();
		if ( ! class_exists( '\Wenpai_Admin_UI', false ) || ! method_exists( '\Wenpai_Admin_UI', 'multisite_scope_banner' ) ) {
			return;
		}
		if ( $is_network ) {
			\Wenpai_Admin_UI::multisite_scope_banner( [ 'scope' => 'network' ] );
			return;
		}
		$summary = self::provenance_summary( $keys );
		\Wenpai_Admin_UI::multisite_scope_banner(
			[
				'scope'           => 'site',
				'locked_count'    => $summary['locked'],
				'inherited_count' => $summary['inherited'],
				'network_url'     => self::network_settings_url(),
			]
		);
	}

	/**
	 * Return provenance badge HTML on Multisite subsite screens (empty on single-site).
	 */
	public static function provenance_badge_html( string $key ): string {
		if ( '' === $key || ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return '';
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return '';
		}
		self::ensure_kit_loaded();
		if ( ! class_exists( '\Wenpai_Admin_UI', false ) || ! method_exists( '\Wenpai_Admin_UI', 'field_provenance_badge_html' ) ) {
			return '';
		}
		$source = self::field_provenance( $key );
		$labels = [
			'constant'        => __( '由 wp-config.php 锁定', 'wpbridge' ),
			'network_locked'  => __( '全网锁定', 'wpbridge' ),
			'network_default' => __( '继承全网', 'wpbridge' ),
			'site_override'   => __( '子站自定义', 'wpbridge' ),
		];
		return ' ' . (string) \Wenpai_Admin_UI::field_provenance_badge_html(
			$source,
			[
				'label'     => $labels[ $source ] ?? '',
				'field_key' => $key,
			]
		);
	}

	/**
	 * Render inline network lock toggle pill HTML.
	 */
	public static function network_lock_toggle_html( string $key, bool $disabled = false ): string {
		self::ensure_kit_loaded();
		if ( '' === $key || ! class_exists( '\Wenpai_Admin_UI', false ) || ! method_exists( '\Wenpai_Admin_UI', 'network_lock_toggle_html' ) ) {
			return '';
		}
		$locked = in_array( $key, MultisiteStore::get_locked_keys(), true );
		return (string) \Wenpai_Admin_UI::network_lock_toggle_html(
			$key,
			$locked,
			'_wenpai_locked_keys[]',
			[ 'disabled' => $disabled ]
		);
	}

	/**
	 * Render Network Admin `.wenpai-app` settings screen.
	 */
	public function render_network_page(): void {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_network_options' ) ) {
			return;
		}
		self::ensure_kit_loaded();
		$display     = SuiteIntegration::display();
		$net         = MultisiteStore::read_network_values();
		$net_enabled = MultisiteStore::is_network_enabled();
		$action_url  = function_exists( 'network_admin_url' )
			? network_admin_url( 'edit.php?action=' . self::SAVE_ACTION )
			: 'edit.php?action=' . self::SAVE_ACTION;

		$wl    = ! empty( $display['whitelabel'] );
		$ver   = defined( 'WPBRIDGE_VERSION' ) ? WPBRIDGE_VERSION : '1.4.0';
		$shell = [
			'slug'           => 'wpbridge',
			'name'           => $display['brand'],
			'mark_html'      => AdminPage::resolve_mark_html( $display ),
			'row_icon_style' => 'bare',
			'current'        => 'network',
			'version'        => ( $wl ? $display['brand'] : $display['plugin_name'] ) . ' ' . $ver,
			'whitelabel'     => $wl,
			'doc_url'        => $display['docs_url'],
			'doc_label'      => __( '使用文档', 'wpbridge' ),
			'feedback_url'   => $display['feedback_url'],
			'feedback_label' => __( '反馈', 'wpbridge' ),
			'tabs'           => [
				[
					'id'    => 'network',
					'label' => __( '网络策略', 'wpbridge' ),
					'url'   => self::network_settings_url(),
				],
			],
		];

		if ( '' !== $display['help_url'] ) {
			$shell['help_url']   = $display['help_url'];
			$shell['help_label'] = __( '帮助', 'wpbridge' );
		}

		\Wenpai_Admin_Shell::open( $shell );
		\Wenpai_Admin_Shell::page_head(
			$wl ? __( '多站点网络配置', 'wpbridge' ) : __( '文派多站点网络配置', 'wpbridge' ),
			__( '统一配置全网更新安全策略与字段锁定。', 'wpbridge' )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query flag.
		if ( ! empty( $_GET['updated'] ) ) {
			\Wenpai_Admin_UI::notice(
				[
					'level' => 'ok',
					'text'  => $wl ? __( '多站点网络配置已保存。', 'wpbridge' ) : __( '文派多站点网络配置已保存。', 'wpbridge' ),
				]
			);
		}

		echo '<div class="wenpai-stack">';
		self::render_scope_banner( true );

		echo '<form method="post" action="' . esc_url( $action_url ) . '" id="wpbridge-network-form" class="wenpai-stack">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::SAVE_ACTION );
		}

		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '网络策略与子站菜单可见性', 'wpbridge' ),
				'icon'  => 'layout',
			]
		);
		$enable_row = \Wenpai_Admin_UI::row_html(
			[
				'icon'         => 'shield-check',
				'icon_style'   => 'bare',
				'title'        => $wl ? __( '启用多站点默认配置', 'wpbridge' ) : __( '启用文派多站点默认配置', 'wpbridge' ),
				'title_id'     => 'wpbridge-net-lbl-enabled',
				'desc'         => __( '开启后，各子站默认继承下方更新安全校验、快照与缓存策略。', 'wpbridge' ),
				'control_html' => \Wenpai_Admin_Settings::switch_html(
					[
						'id'         => 'wpbridge_network_enabled',
						'name'       => 'wpbridge_network_enabled',
						'checked'    => $net_enabled,
						'labelledby' => 'wpbridge-net-lbl-enabled',
					]
				),
			]
		);
		echo $enable_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::row_html().
		if ( method_exists( '\Wenpai_Admin_UI', 'network_hide_subsite_menu_row' ) ) {
			\Wenpai_Admin_UI::network_hide_subsite_menu_row(
				[
					'checked' => MultisiteStore::is_subsite_menu_hidden(),
				]
			);
		}
		\Wenpai_Admin_UI::card_close();

		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '全网默认更新安全策略与字段锁定', 'wpbridge' ),
				'icon'  => 'server',
			]
		);
		foreach ( [
			'signature_verification' => [ __( '安装包签名校验', 'wpbridge' ), defined( 'WPBRIDGE_SIGNATURE_VERIFICATION' ) ],
			'backup_enabled'         => [ __( '升级前自动备份', 'wpbridge' ), defined( 'WPBRIDGE_BACKUP_ENABLED' ) ],
			'fallback_enabled'       => [ __( '通道故障自动回退', 'wpbridge' ), defined( 'WPBRIDGE_FALLBACK_ENABLED' ) ],
			'debug_mode'             => [ __( '调试日志', 'wpbridge' ), defined( 'WPBRIDGE_DEBUG_MODE' ) ],
		] as $field_key => $meta ) {
			$lbl_id     = 'wpbridge-net-lbl-' . $field_key;
			$policy_row = \Wenpai_Admin_UI::row_html(
				[
					'title'        => $meta[0],
					'title_id'     => $lbl_id,
					'control_html' => '<span class="wenpai-row wenpai-row--tight">'
						. \Wenpai_Admin_Settings::switch_html(
							[
								'id'         => 'wpbridge_net_' . $field_key,
								'name'       => 'wpbridge_net[' . $field_key . ']',
								'checked'    => ! empty( $net[ $field_key ] ),
								'disabled'   => (bool) $meta[1],
								'labelledby' => $lbl_id,
							]
						)
						. self::network_lock_toggle_html( $field_key, (bool) $meta[1] )
						. '</span>',
				]
			);
			echo $policy_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::row_html().
		}
		$net_ttl_opts = [
			3600  => __( '1 小时', 'wpbridge' ),
			21600 => __( '6 小时', 'wpbridge' ),
			43200 => __( '12 小时', 'wpbridge' ),
			86400 => __( '24 小时', 'wpbridge' ),
		];
		$net_ttl_val  = (int) ( $net['cache_ttl'] ?? 43200 );
		$net_ttl_sel  = '<select id="wpbridge_net_cache_ttl" name="wpbridge_net[cache_ttl]" aria-labelledby="wpbridge-net-lbl-cache-ttl"' . disabled( defined( 'WPBRIDGE_CACHE_TTL' ), true, false ) . '>';
		foreach ( $net_ttl_opts as $ttl_v => $ttl_l ) {
			$net_ttl_sel .= '<option value="' . esc_attr( (string) $ttl_v ) . '"' . selected( $net_ttl_val, $ttl_v, false ) . '>' . esc_html( $ttl_l ) . '</option>';
		}
		$net_ttl_sel .= '</select>';
		$ttl_row      = \Wenpai_Admin_UI::row_html(
			[
				'title'        => __( '缓存时长', 'wpbridge' ),
				'title_id'     => 'wpbridge-net-lbl-cache-ttl',
				'control_html' => '<span class="wenpai-row wenpai-row--tight">'
					. $net_ttl_sel
					. self::network_lock_toggle_html( 'cache_ttl', defined( 'WPBRIDGE_CACHE_TTL' ) )
					. '</span>',
			]
		);
		echo $ttl_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::row_html().
		$timeout_row = \Wenpai_Admin_UI::row_html(
			[
				'title'        => __( '请求超时（秒）', 'wpbridge' ),
				'title_id'     => 'wpbridge-net-lbl-timeout',
				'control_html' => '<span class="wenpai-row wenpai-row--tight">'
					. '<input type="number" id="wpbridge_net_request_timeout" name="wpbridge_net[request_timeout]" min="5" max="60" value="' . esc_attr( (string) (int) $net['request_timeout'] ) . '" class="small-text" aria-labelledby="wpbridge-net-lbl-timeout"' . disabled( defined( 'WPBRIDGE_REQUEST_TIMEOUT' ), true, false ) . ' />'
					. self::network_lock_toggle_html( 'request_timeout', defined( 'WPBRIDGE_REQUEST_TIMEOUT' ) )
					. '</span>',
			]
		);
		echo $timeout_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::row_html().
		\Wenpai_Admin_UI::card_close();

		\Wenpai_Admin_UI::savebar(
			[
				'message'      => $wl ? __( '有未保存的多站点策略更改', 'wpbridge' ) : __( '有未保存的文派多站点策略更改', 'wpbridge' ),
				'submit_label' => __( '保存网络设置', 'wpbridge' ),
			]
		);
		echo '</form></div>';
		\Wenpai_Admin_Shell::close( $shell );
	}

	/**
	 * Handle Network Admin form submission.
	 */
	public function handle_network_save(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network_options' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html__( '权限不足', 'wpbridge' ) );
			}
			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::SAVE_ACTION );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in MultisiteStore::save_network_values().
		$raw     = isset( $_POST['wpbridge_net'] ) && is_array( $_POST['wpbridge_net'] ) ? wp_unslash( $_POST['wpbridge_net'] ) : [];
		$enabled = isset( $_POST['wpbridge_network_enabled'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['wpbridge_network_enabled'] ) );
		MultisiteStore::save_network_values( $raw, $enabled );

		$locked = isset( $_POST['_wenpai_locked_keys'] ) && is_array( $_POST['_wenpai_locked_keys'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['_wenpai_locked_keys'] ) )
			: [];
		MultisiteStore::set_locked_keys( $locked );

		$hide_menu = isset( $_POST['_wenpai_hide_subsite_menu'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['_wenpai_hide_subsite_menu'] ) );
		MultisiteStore::set_subsite_menu_hidden( $hide_menu );

		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( self::network_settings_url( [ 'updated' => 'true' ] ) );
		}
		if ( ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
			exit;
		}
	}
}
