<?php
/**
 * 授权商业商城管理后台控制器（支持 WC AM / WooCommerce / 标准 JSON 商城）
 *
 * @package WPBridge
 * @since 0.9.8
 */

declare(strict_types=1);

namespace WPBridge\Admin;

use WPBridge\Commercial\AutoMatcher;
use WPBridge\Commercial\BridgeManager;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;
use WPBridge\Security\Encryption;
use WPBridge\Security\Validator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VendorAdmin {

	private Settings $settings;
	private ?BridgeManager $bridge_manager = null;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;

		add_action( 'wp_ajax_wpbridge_add_vendor', [ $this, 'ajax_add_vendor' ] );
		add_action( 'wp_ajax_wpbridge_remove_vendor', [ $this, 'ajax_remove_vendor' ] );
		add_action( 'wp_ajax_wpbridge_test_vendor', [ $this, 'ajax_test_vendor' ] );
		add_action( 'wp_ajax_wpbridge_toggle_vendor', [ $this, 'ajax_toggle_vendor' ] );
		add_action( 'wp_ajax_wpbridge_sync_vendor_plugins', [ $this, 'ajax_sync_vendor_plugins' ] );
		add_action( 'wp_ajax_wpbridge_activate_preset', [ $this, 'ajax_activate_preset' ] );
		add_action( 'wp_ajax_wpbridge_deactivate_preset', [ $this, 'ajax_deactivate_preset' ] );
		add_action( 'wp_ajax_wpbridge_rematch_products', [ $this, 'ajax_rematch_products' ] );
		add_action( 'wp_ajax_wpbridge_bind_vendor_update', [ $this, 'ajax_bind_vendor_update' ] );
	}

	private function post_value( string $key, $default = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null;
		return is_scalar( $value ) ? $value : $default;
	}

	private function get_bridge_manager(): BridgeManager {
		return $this->bridge_manager ??= new BridgeManager( $this->settings, RemoteConfig::get_instance() );
	}

	private function verify_admin_ajax(): bool {
		check_ajax_referer( 'wpbridge_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpbridge' ) ] );
			return false;
		}
		return true;
	}

	public function ajax_add_vendor(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$vendor_id       = sanitize_key( (string) $this->post_value( 'vendor_id', '' ) );
		$name            = sanitize_text_field( (string) $this->post_value( 'name', '' ) );
		$type            = sanitize_key( (string) $this->post_value( 'type', 'wc_am' ) );
		$api_url         = esc_url_raw( (string) $this->post_value( 'api_url', '' ) );
		$email           = sanitize_email( (string) $this->post_value( 'email', '' ) );
		$license_key     = sanitize_text_field( (string) $this->post_value( 'license_key', '' ) );
		$api_key         = sanitize_text_field( (string) $this->post_value( 'api_key', '' ) );
		$consumer_key    = sanitize_text_field( (string) $this->post_value( 'consumer_key', '' ) );
		$consumer_secret = sanitize_text_field( (string) $this->post_value( 'consumer_secret', '' ) );

		if ( '' === $api_url || ! Validator::is_valid_url( $api_url ) ) {
			wp_send_json_error( [ 'message' => __( '商城接口地址无效或不允许访问内网地址', 'wpbridge' ) ] );
			return;
		}
		if ( ! in_array( $type, [ 'wc_am', 'woocommerce', 'json_mall', 'json' ], true ) ) {
			wp_send_json_error( [ 'message' => __( '不支持的商城协议类型', 'wpbridge' ) ] );
			return;
		}
		if ( 'json' === $type ) {
			$type = 'json_mall';
		}

		$host = (string) wp_parse_url( $api_url, PHP_URL_HOST );
		if ( '' === $name ) {
			$name = '' !== $host ? $host : __( '自定义商城', 'wpbridge' );
		}
		if ( '' === $vendor_id ) {
			$vendor_id = 'mall-' . sanitize_key( str_replace( '.', '-', $host ) ) . '-' . substr( md5( $api_url ), 0, 6 );
		}

		if ( 'wc_am' === $type && ( '' === $email || '' === $license_key ) ) {
			wp_send_json_error( [ 'message' => __( 'WC AM 商城需同时填写购买邮箱与授权密钥', 'wpbridge' ) ] );
			return;
		}
		if ( 'woocommerce' === $type && ( '' === $consumer_key || '' === $consumer_secret ) ) {
			wp_send_json_error( [ 'message' => __( 'WooCommerce REST 商城需填写 Consumer Key 与 Secret', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->add_vendor_v2(
			$vendor_id,
			[
				'name'            => $name,
				'type'            => $type,
				'auth_mode'       => 'wc_am' === $type ? 'wc_am' : 'rest',
				'api_url'         => $api_url,
				'email'           => $email,
				'license_key'     => $license_key,
				'api_key'         => $api_key,
				'consumer_key'    => $consumer_key,
				'consumer_secret' => $consumer_secret,
				'is_preset'       => false,
			]
		);
		if ( ! $result['success'] ) {
			wp_send_json_error( $result );
			return;
		}

		$vendor = $this->get_bridge_manager()->get_vendor_manager()->get_vendor( $vendor_id );
		if ( $vendor && ! $vendor->verify_credentials() ) {
			$this->get_bridge_manager()->remove_vendor( $vendor_id );
			wp_send_json_error( [ 'message' => __( '商城授权验证未通过，请核对地址与凭据', 'wpbridge' ) ] );
			return;
		}

		$this->register_vendor_source( $vendor_id, $name, $api_url );
		do_action( 'wpbridge_vendor_config_saved', $vendor_id );
		AdminPage::flush_update_transients();

		$result['vendor_id'] = $vendor_id;
		wp_send_json_success( $result );
	}

	public function ajax_remove_vendor(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$vendor_id = sanitize_key( (string) $this->post_value( 'vendor_id', '' ) );
		if ( '' === $vendor_id ) {
			wp_send_json_error( [ 'message' => __( '缺少商城标识', 'wpbridge' ) ] );
			return;
		}
		$result = $this->get_bridge_manager()->remove_vendor( $vendor_id );
		if ( ! $result['success'] ) {
			wp_send_json_error( $result );
			return;
		}
		$this->unregister_vendor_source( $vendor_id );
		AdminPage::flush_update_transients();
		wp_send_json_success( $result );
	}

	public function ajax_test_vendor(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$vendor_id = sanitize_key( (string) $this->post_value( 'vendor_id', '' ) );
		if ( '' === $vendor_id ) {
			wp_send_json_error( [ 'message' => __( '缺少商城标识', 'wpbridge' ) ] );
			return;
		}
		$result = $this->get_bridge_manager()->get_vendor_manager()->test_vendor( $vendor_id );
		$result['success'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
	}

	public function ajax_toggle_vendor(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$vendor_id = sanitize_key( (string) $this->post_value( 'vendor_id', '' ) );
		$enabled   = 1 === (int) $this->post_value( 'enabled', 0 );
		$vendors   = $this->settings->get( 'vendors', [] );

		if ( '' === $vendor_id || ! is_array( $vendors ) || ! isset( $vendors[ $vendor_id ] ) ) {
			wp_send_json_error( [ 'message' => __( '商城连接不存在', 'wpbridge' ) ] );
			return;
		}

		$vendors[ $vendor_id ]['enabled'] = $enabled;
		$this->settings->set( 'vendors', $vendors );
		( new SourceRegistry() )->toggle( 'vendor_' . $vendor_id, $enabled );
		AdminPage::flush_update_transients();

		wp_send_json_success(
			[
				'message' => $enabled ? __( '商城更新源已启用', 'wpbridge' ) : __( '商城更新源已停用', 'wpbridge' ),
			]
		);
	}

	public function ajax_sync_vendor_plugins(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$vendor_id      = sanitize_key( (string) $this->post_value( 'vendor_id', '' ) );
		$vendor_manager = $this->get_bridge_manager()->get_vendor_manager();

		if ( '' !== $vendor_id ) {
			$vendor = $vendor_manager->get_vendor( $vendor_id );
			if ( ! $vendor ) {
				wp_send_json_error( [ 'message' => __( '商城连接不存在或尚未启用', 'wpbridge' ) ] );
				return;
			}
			$vendor->clear_all_cache();
			$result = $vendor->get_plugins();
			$count  = (int) ( $result['total'] ?? count( $result['plugins'] ?? [] ) );

			$vendors = $this->settings->get( 'vendors', [] );
			if ( is_array( $vendors ) && isset( $vendors[ $vendor_id ] ) ) {
				$vendors[ $vendor_id ]['product_count'] = $count;
				$vendors[ $vendor_id ]['last_synced']   = time();
				$this->settings->set( 'vendors', $vendors );
			}
		} else {
			foreach ( $vendor_manager->get_vendors() as $v ) {
				$v->clear_all_cache();
			}
			$count = count( $vendor_manager->get_all_plugins() );
		}

		( new AutoMatcher() )->force_scan();
		AdminPage::flush_update_transients();

		wp_send_json_success(
			[
				'message' => sprintf( /* translators: %d: synced product count */ __( '同步完成，共识别 %d 款已授权商业产品', 'wpbridge' ), $count ),
				'count'   => $count,
			]
		);
	}

	public function ajax_activate_preset(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$preset_id = sanitize_key( (string) $this->post_value( 'preset_id', '' ) );
		$email     = sanitize_email( (string) $this->post_value( 'email', '' ) );
		$license   = sanitize_text_field( (string) $this->post_value( 'license_key', '' ) );

		$preset = '' !== $preset_id ? PresetRegistry::get_preset( $preset_id ) : null;
		if ( null === $preset ) {
			wp_send_json_error( [ 'message' => __( '无效的预设商城源', 'wpbridge' ) ] );
			return;
		}
		if ( 'coming_soon' === ( $preset['status'] ?? '' ) ) {
			wp_send_json_error( [ 'message' => __( '该商城源即将上线，敬请期待', 'wpbridge' ) ] );
			return;
		}
		if ( '' === $email || '' === $license ) {
			wp_send_json_error( [ 'message' => __( '请填写购买邮箱与授权密钥', 'wpbridge' ) ] );
			return;
		}

		$existing_vendors = $this->settings->get( 'vendors', [] );
		if ( is_array( $existing_vendors ) && isset( $existing_vendors[ $preset_id ] ) ) {
			$this->get_bridge_manager()->remove_vendor( $preset_id );
		}

		$result = $this->get_bridge_manager()->add_vendor_v2(
			$preset_id,
			[
				'name'        => $preset['name'],
				'type'        => $preset['type'],
				'auth_mode'   => $preset['auth_mode'] ?? 'wc_am',
				'api_url'     => $preset['api_url'],
				'email'       => $email,
				'license_key' => $license,
				'is_preset'   => true,
			]
		);

		if ( ! $result['success'] ) {
			wp_send_json_error( $result );
			return;
		}

		$vendor = $this->get_bridge_manager()->get_vendor_manager()->get_vendor( $preset_id );
		if ( $vendor && ! $vendor->verify_credentials() ) {
			$this->get_bridge_manager()->remove_vendor( $preset_id );
			wp_send_json_error( [ 'message' => __( '授权验证未通过，请检查购买邮箱与授权密钥是否正确', 'wpbridge' ) ] );
			return;
		}

		$product_count = 0;
		if ( $vendor && method_exists( $vendor, 'wc_am_product_list' ) ) {
			$list_response = $vendor->wc_am_product_list();
			if ( ! empty( $list_response['success'] ) && ! empty( $list_response['data']['product_list'] ) ) {
				$pl = $list_response['data']['product_list'];
				if ( isset( $pl['non_wc_subs_resources'] ) && is_array( $pl['non_wc_subs_resources'] ) ) {
					$product_count = count( $pl['non_wc_subs_resources'] );
				} elseif ( isset( $pl[0] ) ) {
					$product_count = count( $pl );
				}
			}
		}

		$vendors = $this->settings->get( 'vendors', [] );
		if ( is_array( $vendors ) && isset( $vendors[ $preset_id ] ) ) {
			$vendors[ $preset_id ]['product_count'] = $product_count;
			$vendors[ $preset_id ]['last_synced']   = time();
			$this->settings->set( 'vendors', $vendors );
		}

		$this->register_vendor_source( $preset_id, (string) $preset['name'], (string) ( $preset['api_url'] ?? '' ) );
		( new AutoMatcher() )->force_scan();
		AdminPage::flush_update_transients();

		$result['product_count'] = $product_count;
		$result['message']       = $product_count > 0
			? sprintf( /* translators: %d: authorized product count */ __( '授权验证通过，已识别 %d 款商业产品', 'wpbridge' ), $product_count )
			: __( '商城授权已连接', 'wpbridge' );

		wp_send_json_success( $result );
	}

	public function ajax_deactivate_preset(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$preset_id = sanitize_key( (string) $this->post_value( 'preset_id', '' ) );
		if ( '' === $preset_id || null === PresetRegistry::get_preset( $preset_id ) ) {
			wp_send_json_error( [ 'message' => __( '无效的预设商城源', 'wpbridge' ) ] );
			return;
		}

		$result = $this->get_bridge_manager()->remove_vendor( $preset_id );
		Encryption::delete_secure( "vendor_{$preset_id}_license_key" );
		Encryption::delete_secure( "vendor_{$preset_id}_api_key" );
		$this->unregister_vendor_source( $preset_id );
		AdminPage::flush_update_transients();

		if ( $result['success'] ) {
			wp_send_json_success( [ 'message' => __( '已断开商城授权连接', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_error( $result );
	}

	public function ajax_rematch_products(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$summary = ( new AutoMatcher() )->run_scan();
		set_transient( AutoMatcher::CACHE_KEY, time(), AutoMatcher::SCAN_INTERVAL );
		AdminPage::flush_update_transients();

		$matched = (int) ( $summary['matched'] ?? 0 );
		wp_send_json_success(
			[
				'matched' => $matched,
				'message' => sprintf( /* translators: %d: matched extension count */ __( '重新匹配完成，共绑定 %d 项已安装扩展', 'wpbridge' ), $matched ),
			]
		);
	}

	public function ajax_bind_vendor_update(): void {
		if ( ! $this->verify_admin_ajax() ) {
			return;
		}

		$slug      = sanitize_text_field( (string) $this->post_value( 'plugin_slug', '' ) );
		$vendor_id = sanitize_key( (string) $this->post_value( 'vendor_id', '' ) );
		$item_type = sanitize_key( (string) $this->post_value( 'item_type', 'plugin' ) );
		$enabled   = 1 === (int) $this->post_value( 'enabled', 0 );

		if ( '' === $slug || '' === $vendor_id ) {
			wp_send_json_error( [ 'message' => __( '参数不完整', 'wpbridge' ) ] );
			return;
		}

		if ( 'theme' === $item_type ) {
			$theme = wp_get_theme( $slug );
			if ( ! $theme->exists() ) {
				$found_slug = '';
				foreach ( wp_get_themes() as $ts => $to ) {
					unset( $to );
					if ( strtolower( (string) $ts ) === strtolower( $slug ) ) {
						$found_slug = (string) $ts;
						break;
					}
				}
				if ( '' === $found_slug ) {
					wp_send_json_error( [ 'message' => __( '未找到已安装的主题', 'wpbridge' ) ] );
					return;
				}
				$slug = $found_slug;
			}
			$item_key = 'theme:' . $slug;
		} else {
			$plugin_file = $this->resolve_plugin_file( $slug );
			if ( '' === $plugin_file ) {
				wp_send_json_error( [ 'message' => __( '未找到已安装的插件', 'wpbridge' ) ] );
				return;
			}
			$item_key = 'plugin:' . $plugin_file;
		}

		$source_key      = 'vendor_' . $vendor_id;
		$source_registry = new SourceRegistry();
		$item_manager    = new ItemSourceManager( $source_registry );

		if ( $enabled ) {
			if ( ! $source_registry->get( $source_key ) ) {
				wp_send_json_error( [ 'message' => __( '商城更新源尚未连接', 'wpbridge' ) ] );
				return;
			}
			$ok = $item_manager->set_source( $item_key, $source_key, 50 );
		} else {
			$item_manager->delete( $item_key );
			$ok = true;
		}

		if ( $ok ) {
			AdminPage::flush_update_transients();
			wp_send_json_success( [ 'message' => $enabled ? __( '已绑定至商城更新源', 'wpbridge' ) : __( '已恢复默认更新通道', 'wpbridge' ) ] );
			return;
		}

		wp_send_json_error( [ 'message' => __( '操作未完成', 'wpbridge' ) ] );
	}

	private function register_vendor_source( string $vendor_id, string $vendor_name, string $api_url ): void {
		$source_key      = 'vendor_' . $vendor_id;
		$source_registry = new SourceRegistry();
		if ( $source_registry->get( $source_key ) ) {
			return;
		}

		$source_registry->add(
			[
				'source_key'       => $source_key,
				'name'             => $vendor_name,
				'type'             => SourceRegistry::TYPE_VENDOR,
				'api_url'          => '' !== $api_url ? $api_url : 'vendor://' . $vendor_id,
				'enabled'          => true,
				'is_preset'        => false,
				'default_priority' => 50,
				'metadata'         => [ 'vendor_id' => $vendor_id ],
			]
		);
	}

	private function unregister_vendor_source( string $vendor_id ): void {
		$source_registry = new SourceRegistry();
		$source_key      = 'vendor_' . $vendor_id;
		if ( $source_registry->get( $source_key ) ) {
			$source_registry->delete( $source_key );
		}
	}

	private function resolve_plugin_file( string $slug ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed  = get_plugins();
		$slug_lower = strtolower( $slug );

		foreach ( $installed as $file => $data ) {
			unset( $data );
			if ( strtolower( dirname( $file ) ) === $slug_lower || strtolower( basename( $file, '.php' ) ) === $slug_lower ) {
				return $file;
			}
		}
		foreach ( $installed as $file => $data ) {
			if ( sanitize_title( (string) ( $data['Name'] ?? '' ) ) === $slug_lower ) {
				return $file;
			}
		}
		return '';
	}
}
