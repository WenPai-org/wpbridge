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
				'label' => __( '更新元数据缓存周期', 'wpbridge' ),
				'meta'  => __( '轮询节奏', 'wpbridge' ),
			],
			'request_timeout'        => [
				'label' => __( '远端请求超时阈值', 'wpbridge' ),
				'meta'  => __( '网络请求', 'wpbridge' ),
			],
			'debug_mode'             => [
				'label' => __( '调试日志记录', 'wpbridge' ),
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
			'name'           => $display['brand'] . ' · ' . ( $wl ? __( '多站点', 'wpbridge' ) : __( '文派多站点', 'wpbridge' ) ),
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
					'label' => __( '多站点默认与锁定', 'wpbridge' ),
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
			__( '文派多站点网络配置', 'wpbridge' ),
			__( '统一配置全网默认安装包签名校验、升级前快照策略与子站字段锁定规则。', 'wpbridge' )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query flag.
		if ( ! empty( $_GET['updated'] ) ) {
			\Wenpai_Admin_UI::notice(
				[
					'level' => 'ok',
					'text'  => __( '文派多站点网络配置已保存。', 'wpbridge' ),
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
				'icon'  => 'layers',
			]
		);
		$enable_row = \Wenpai_Admin_UI::row_html(
			[
				'icon'         => 'shield-check',
				'icon_style'   => 'bare',
				'title'        => __( '启用文派多站点默认配置', 'wpbridge' ),
				'desc'         => __( '开启后，各子站默认继承下方更新安全校验、快照与缓存策略。', 'wpbridge' ),
				'control_html' => '<input type="hidden" name="wpbridge_network_enabled" value="0" />'
					. '<input type="checkbox" id="wpbridge_network_enabled" name="wpbridge_network_enabled" value="1"' . checked( $net_enabled, true, false ) . ' />',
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
			'debug_mode'             => [ __( '调试日志记录', 'wpbridge' ), defined( 'WPBRIDGE_DEBUG_MODE' ) ],
		] as $field_key => $meta ) {
			$policy_row = \Wenpai_Admin_UI::row_html(
				[
					'title'        => $meta[0],
					'control_html' => '<input type="hidden" name="wpbridge_net[' . esc_attr( $field_key ) . ']" value="0" />'
						. '<input type="checkbox" name="wpbridge_net[' . esc_attr( $field_key ) . ']" value="1"' . checked( ! empty( $net[ $field_key ] ), true, false ) . ' /> '
						. self::network_lock_toggle_html( $field_key, (bool) $meta[1] ),
				]
			);
			echo $policy_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::row_html().
		}
		$timeout_row = \Wenpai_Admin_UI::row_html(
			[
				'title'        => __( '远端请求超时阈值（秒）', 'wpbridge' ),
				'control_html' => '<input type="number" name="wpbridge_net[request_timeout]" min="5" max="60" value="' . esc_attr( (string) (int) $net['request_timeout'] ) . '" class="small-text" /> '
					. self::network_lock_toggle_html( 'request_timeout', defined( 'WPBRIDGE_REQUEST_TIMEOUT' ) ),
			]
		);
		echo $timeout_row; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Wenpai_Admin_UI::row_html().
		\Wenpai_Admin_UI::card_close();

		\Wenpai_Admin_UI::savebar(
			[
				'message'      => __( '有未保存的文派多站点策略更改', 'wpbridge' ),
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
