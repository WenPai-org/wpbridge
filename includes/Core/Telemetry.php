<?php
/**
 * D-54 Help Page opt-in zero-PII UsageBeacon & SuiteRegistrar controller for WPBridge.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Core;

use WPBridge\Admin\AdminPage;
use WPBridge\Admin\SuiteIntegration;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * SuiteRegistrar M1 registration and strictly opt-in anonymous UsageBeacon.
 */
final class Telemetry {

	public const OPT_IN_OPTION = 'wpbridge_telemetry_opt_in';
	public const POST_ACTION   = 'wpbridge_save_telemetry';
	public const NONCE_ACTION  = 'wpbridge_telemetry_opt_in';
	public const ENDPOINT_URL  = 'https://updates.wenpai.net/api/v1/telemetry';
	public const CRON_HOOK     = 'wenpai_core_usage_beacon_wpbridge';

	/** @var bool */
	private static bool $initialized = false;

	/**
	 * Register admin-post toggle handler.
	 */
	public static function init(): void {
		if ( self::$initialized || ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'admin_post_' . self::POST_ACTION, [ __CLASS__, 'handle_post_save' ] );
		self::$initialized = true;
	}

	/**
	 * Reset static state for unit tests.
	 */
	public static function reset_for_tests(): void {
		self::$initialized = false;
	}

	/**
	 * Whether anonymous telemetry is explicitly opted in (strictly false by default).
	 */
	public static function is_opted_in(): bool {
		$val = function_exists( 'get_option' ) ? get_option( self::OPT_IN_OPTION, false ) : false;
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) ) {
			return 1 === $val;
		}
		if ( is_string( $val ) ) {
			return in_array( strtolower( trim( $val ) ), [ '1', 'true', 'yes', 'on' ], true );
		}
		return false;
	}

	/**
	 * Persist opt-in preference and sync EcoServiceGuard + UsageBeacon cron.
	 */
	public static function set_opt_in( bool $enabled ): bool {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPT_IN_OPTION, $enabled ? 1 : 0, false );
		}
		MultisiteStore::ensure_core_loaded();
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) && class_exists( '\WenPai\PluginCore\Telemetry\UsageBeacon' ) ) {
			( new \WenPai\PluginCore\Ecosystem\EcoServiceGuard( 'wpbridge', [ \WenPai\PluginCore\Telemetry\UsageBeacon::SERVICE_ID ] ) )
				->set_service_enabled( \WenPai\PluginCore\Telemetry\UsageBeacon::SERVICE_ID, $enabled );
		}
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon( 'wpbridge' );
			if ( null !== $beacon ) {
				$beacon->register_cron();
			}
		}
		return true;
	}

	/**
	 * Register WPBridge with SuiteRegistrar (M1 + UsageBeacon).
	 */
	public static function register_suite(): bool {
		MultisiteStore::ensure_core_loaded();
		if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			return false;
		}

		\WenPai\PluginCore\Ecosystem\SuiteRegistrar::register(
			[
				'slug'              => 'wpbridge',
				'name'              => '文派云桥',
				'plugin_name'       => 'WPBridge',
				'version'           => defined( 'WPBRIDGE_VERSION' ) ? (string) WPBRIDGE_VERSION : '1.4.0',
				'homepage_url'      => 'https://wpcy.com/bridge',
				'docs_url'          => 'https://wpcy.com/document',
				'support_url'       => 'https://wpcy.com/support',
				'multisite_profile' => 'M1',
				'store'             => MultisiteStore::store(),
				'diagnostics'       => [ __CLASS__, 'diagnostics_payload' ],
				'status'            => [ __CLASS__, 'suite_status_payload' ],
				'telemetry'         => self::beacon_spec(),
			]
		);

		return true;
	}

	/**
	 * UsageBeacon specification (zero-PII).
	 *
	 * @return array<string, mixed>
	 */
	public static function beacon_spec(): array {
		return [
			'endpoint'          => self::ENDPOINT_URL,
			'opt_in_option'     => self::OPT_IN_OPTION,
			'features_callback' => [ __CLASS__, 'enabled_features' ],
		];
	}

	/**
	 * Return secret-free enabled feature flags for anonymous UsageBeacon.
	 *
	 * @return string[]
	 */
	public static function enabled_features(): array {
		$settings = ( new Settings() )->get_all();
		$features = [ 'wenpai_open_channel' ];
		if ( ! empty( $settings['signature_verification'] ) ) {
			$features[] = 'signature_verification';
		}
		if ( ! empty( $settings['backup_enabled'] ) ) {
			$features[] = 'pre_upgrade_backup';
		}
		if ( ! empty( $settings['fallback_enabled'] ) ) {
			$features[] = 'channel_fallback';
		}
		if ( SuiteIntegration::is_wpcy_active() ) {
			$features[] = 'wpcy_linked';
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$features[] = 'multisite_m1';
		}
		return $features;
	}

	/**
	 * SuiteRegistrar diagnostics callback.
	 *
	 * @return array<string, mixed>
	 */
	public static function diagnostics_payload(): array {
		$snap = SuiteIntegration::collect_channel_snapshot();
		return [
			'version' => $snap['version'],
			'health'  => 'bad' === $snap['state'] ? 'error' : ( 'warn' === $snap['state'] ? 'warn' : 'ok' ),
			'summary' => $snap['summary'],
			'details' => [
				'enabled_sources' => $snap['enabled_sources'],
				'vendor_count'    => $snap['vendor_count'],
			],
		];
	}

	/**
	 * SuiteRegistrar service status callback.
	 *
	 * @return array<string, mixed>
	 */
	public static function suite_status_payload(): array {
		$snap = SuiteIntegration::collect_channel_snapshot();
		return [
			'status'       => 'bad' === $snap['state'] ? 'error' : ( 'warn' === $snap['state'] ? 'warn' : 'ok' ),
			'summary'      => $snap['summary'],
			'action_label' => __( '管理更新源', 'wpbridge' ),
			'action_url'   => AdminPage::page_url( [ 'tab' => 'sources' ] ),
		];
	}

	/**
	 * Build D-54 `telemetry_opt_in` config for `Wenpai_Admin_UI::help_page()`.
	 *
	 * @param array<string, mixed> $display Suite display metadata.
	 * @return array<string, mixed>
	 */
	public static function help_page_config( array $display ): array {
		$action_url = function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php';
		$nonce      = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::NONCE_ACTION ) : '';
		return [
			'enabled'        => self::is_opted_in(),
			'option_name'    => self::OPT_IN_OPTION,
			'action_url'     => $action_url,
			'ajax_action'    => self::POST_ACTION,
			'nonce'          => $nonce,
			'nonce_name'     => '_wpnonce',
			'endpoint_label' => 'updates.wenpai.net',
			'whitelabel'     => ! empty( $display['whitelabel'] ),
			'hide_links'     => ! empty( $display['hide_links'] ),
		];
	}

	/**
	 * Handle D-54 telemetry opt-in form submission.
	 */
	public static function handle_post_save(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html__( '权限不足', 'wpbridge' ) );
			}
			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::NONCE_ACTION );
		}
		$raw     = isset( $_POST[ self::OPT_IN_OPTION ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::OPT_IN_OPTION ] ) ) : '0';
		$enabled = in_array( strtolower( trim( $raw ) ), [ '1', 'true', 'yes', 'on' ], true );
		self::set_opt_in( $enabled );

		$target = AdminPage::page_url( [ 'tab' => 'help', 'saved' => '1' ] );
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $target );
		}
		if ( ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
			exit;
		}
	}
}
