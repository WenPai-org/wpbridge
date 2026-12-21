<?php
/**
 * 商业扩展桥接管理器
 *
 * 统一管理已授权商城源与桥接扩展列表，本地全部功能免费开源无任何次数或数量限制。
 *
 * @package WPBridge
 * @since 0.9.7
 */

declare(strict_types=1);

namespace WPBridge\Commercial;

use WPBridge\Commercial\Vendors\VendorManager;
use WPBridge\Core\Logger;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Settings;
use WPBridge\Security\Encryption;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BridgeManager {

	private Settings $settings;
	private RemoteConfig $remote_config;
	private VendorManager $vendor_manager;
	private ?BridgeClient $bridge_client = null;

	public function __construct( Settings $settings, RemoteConfig $remote_config ) {
		$this->settings       = $settings;
		$this->remote_config  = $remote_config;
		$this->vendor_manager = VendorManager::get_instance( $settings );

		$this->init_bridge_client();
		$this->init_vendors();
	}

	private function init_bridge_client(): void {
		$server_url = (string) $this->settings->get( 'bridge_server_url', '' );
		$api_key    = Encryption::get_secure( 'bridge_server_api_key', '' );

		if ( '' !== $server_url ) {
			$this->bridge_client = new BridgeClient( $server_url, $api_key );
		}
	}

	public function get_bridge_client(): ?BridgeClient {
		return $this->bridge_client;
	}

	public function set_bridge_server( string $server_url, string $api_key ): array {
		$client = new BridgeClient( $server_url, $api_key );
		if ( ! $client->health_check() ) {
			return [
				'success' => false,
				'message' => __( '无法连接到 Bridge Server', 'wpbridge' ),
			];
		}

		if ( '' !== $api_key && ! Encryption::store_secure( 'bridge_server_api_key', $api_key ) ) {
			return [
				'success' => false,
				'message' => __( '密钥加密保存失败', 'wpbridge' ),
			];
		}
		if ( '' === $api_key ) {
			Encryption::delete_secure( 'bridge_server_api_key' );
		}

		$this->settings->set( 'bridge_server_url', $server_url );
		$this->bridge_client = $client;

		Logger::info( 'Bridge server configured', [ 'url' => $server_url ] );
		return [
			'success' => true,
			'message' => __( 'Bridge Server 配置已保存', 'wpbridge' ),
		];
	}

	private function init_vendors(): void {
		$vendor_configs = $this->settings->get( 'vendors', [] );
		if ( ! is_array( $vendor_configs ) ) {
			return;
		}

		foreach ( $vendor_configs as $vendor_id => $config ) {
			if ( ! is_array( $config ) || empty( $config['enabled'] ) ) {
				continue;
			}
			$vendor = $this->instantiate_vendor( (string) $vendor_id, $this->decrypt_vendor_config( (string) $vendor_id, $config ) );
			if ( null !== $vendor ) {
				$this->vendor_manager->register( $vendor );
			}
		}
	}

	private function instantiate_vendor( string $vendor_id, array $decrypted ): ?Vendors\VendorInterface {
		$type = (string) ( $decrypted['type'] ?? 'woocommerce' );
		$name = (string) ( $decrypted['name'] ?? $vendor_id );

		switch ( $type ) {
			case 'woocommerce':
			case 'wc_am':
				return new Vendors\WooCommerceVendor( $vendor_id, $name, $decrypted );

			case 'json':
			case 'json_mall':
				return new Vendors\JsonMallVendor( $vendor_id, $name, $decrypted );

			default:
				return null;
		}
	}

	public function get_available_plugins(): array {
		if ( $this->bridge_client && $this->bridge_client->is_configured() ) {
			$plugins = $this->bridge_client->list_plugins();
			if ( ! empty( $plugins ) ) {
				$result = [];
				foreach ( $plugins as $plugin ) {
					if ( ! empty( $plugin['slug'] ) ) {
						$result[ $plugin['slug'] ] = $plugin;
					}
				}
				return $result;
			}
		}

		$commercial = $this->remote_config->get_commercial_plugins();
		$result     = [];
		foreach ( $commercial as $value ) {
			if ( is_string( $value ) ) {
				$result[ $value ] = [ 'slug' => $value, 'name' => $value ];
			} elseif ( is_array( $value ) && isset( $value['slug'] ) ) {
				$result[ $value['slug'] ] = $value;
			}
		}
		return $result;
	}

	public function get_plugin_download_url( string $slug ): ?string {
		if ( $this->bridge_client && $this->bridge_client->is_configured() ) {
			return $this->bridge_client->get_download_url( $slug );
		}
		return null;
	}

	public function get_all_available_plugins(): array {
		$plugins = $this->vendor_manager->get_all_plugins();
		$custom  = $this->settings->get( 'custom_plugins', [] );
		if ( is_array( $custom ) ) {
			foreach ( $custom as $slug => $info ) {
				if ( ! isset( $plugins[ $slug ] ) && is_array( $info ) ) {
					$plugins[ $slug ] = array_merge( $info, [ 'source' => 'custom', 'vendor' => null ] );
				}
			}
		}
		return $plugins;
	}

	public function get_vendor_manager(): VendorManager {
		return $this->vendor_manager;
	}

	public function get_bridged_plugins(): array {
		$bridged = $this->settings->get( 'bridged_plugins', [] );
		return is_array( $bridged ) ? $bridged : [];
	}

	public function enable_bridge( string $plugin_slug, string $plugin_file = '' ): array {
		unset( $plugin_file );
		$all_available = $this->get_all_available_plugins();
		if ( ! isset( $all_available[ $plugin_slug ] ) ) {
			return [
				'success' => false,
				'message' => __( '该扩展不在已连接的商城授权列表中', 'wpbridge' ),
				'code'    => 'not_available',
			];
		}

		$plugin_info = $all_available[ $plugin_slug ];
		$bridged     = $this->get_bridged_plugins();
		if ( ! in_array( $plugin_slug, $bridged, true ) ) {
			$bridged[] = $plugin_slug;
			$this->settings->set( 'bridged_plugins', $bridged );
			Logger::info( 'Plugin bridge enabled', [ 'plugin' => $plugin_slug ] );
		}

		return [
			'success' => true,
			'message' => __( '更新桥接已启用', 'wpbridge' ),
			'code'    => 'enabled',
			'source'  => $plugin_info['source'] ?? 'vendor',
			'vendor'  => $plugin_info['vendor'] ?? null,
		];
	}

	public function disable_bridge( string $plugin_slug ): array {
		$bridged = array_values( array_diff( $this->get_bridged_plugins(), [ $plugin_slug ] ) );
		if ( $this->settings->set( 'bridged_plugins', $bridged ) ) {
			Logger::info( 'Plugin bridge disabled', [ 'plugin' => $plugin_slug ] );
			return [
				'success' => true,
				'message' => __( '更新桥接已关闭', 'wpbridge' ),
			];
		}

		return [
			'success' => false,
			'message' => __( '关闭失败', 'wpbridge' ),
		];
	}

	public function is_bridged( string $plugin_slug ): bool {
		return in_array( $plugin_slug, $this->get_bridged_plugins(), true );
	}

	public function get_stats(): array {
		$bridged   = $this->get_bridged_plugins();
		$available = $this->get_available_plugins();

		return [
			'bridged_count'   => count( $bridged ),
			'available_count' => count( $available ),
			'plugins_used'    => count( $bridged ),
			'can_add_more'    => true,
		];
	}

	public function get_installed_bridgeable_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all_plugins = get_plugins();
		$available   = $this->get_available_plugins();
		$bridged     = $this->get_bridged_plugins();
		$result      = [];

		foreach ( $all_plugins as $file => $data ) {
			$slug = dirname( $file );
			if ( '.' === $slug ) {
				$slug = basename( $file, '.php' );
			}
			if ( isset( $available[ $slug ] ) ) {
				$result[ $slug ] = [
					'file'       => $file,
					'name'       => $data['Name'],
					'version'    => $data['Version'],
					'is_bridged' => in_array( $slug, $bridged, true ),
					'available'  => $available[ $slug ],
				];
			}
		}

		return $result;
	}

	public function sync_available_plugins(): bool {
		return $this->remote_config->refresh();
	}

	/**
	 * 添加授权商城连接（加密持久化敏感凭据）
	 */
	public function add_vendor_v2( string $vendor_id, array $config ): array {
		$vendors = $this->settings->get( 'vendors', [] );
		$vendors = is_array( $vendors ) ? $vendors : [];

		if ( isset( $vendors[ $vendor_id ] ) ) {
			return [
				'success' => false,
				'message' => __( '该商城标识已存在', 'wpbridge' ),
			];
		}

		$sensitive_fields = [ 'license_key', 'api_key', 'consumer_key', 'consumer_secret' ];
		$secure_keys      = [];
		foreach ( $sensitive_fields as $field ) {
			if ( ! empty( $config[ $field ] ) ) {
				$secure_key = "vendor_{$vendor_id}_{$field}";
				if ( ! Encryption::store_secure( $secure_key, (string) $config[ $field ] ) ) {
					foreach ( $secure_keys as $saved_key ) {
						Encryption::delete_secure( $saved_key );
					}
					return [
						'success' => false,
						'message' => __( '商城凭据加密保存失败', 'wpbridge' ),
					];
				}
				$secure_keys[]    = $secure_key;
				$config[ $field ] = '***encrypted***';
			}
		}

		if ( [] !== $secure_keys ) {
			$manifest = get_option( 'wpbridge_secure_vendor_manifest', [] );
			$manifest = is_array( $manifest ) ? $manifest : [];
			update_option( 'wpbridge_secure_vendor_manifest', array_values( array_unique( array_merge( $manifest, $secure_keys ) ) ), false );
		}

		$config['enabled']       = $config['enabled'] ?? true;
		$config['created_at']    = time();
		$vendors[ $vendor_id ]   = $config;
		$this->settings->set( 'vendors', $vendors );

		$decrypted = $this->decrypt_vendor_config( $vendor_id, $config );
		$vendor    = $this->instantiate_vendor( $vendor_id, $decrypted );
		if ( null !== $vendor ) {
			$this->vendor_manager->register( $vendor );
		}

		Logger::info( 'Vendor added (v2)', [ 'vendor_id' => $vendor_id, 'type' => $config['type'] ?? 'woocommerce' ] );

		return [
			'success' => true,
			'message' => __( '商城连接已添加', 'wpbridge' ),
		];
	}

	public function decrypt_vendor_config( string $vendor_id, array $config ): array {
		$output           = $config;
		$sensitive_fields = [ 'license_key', 'api_key', 'consumer_key', 'consumer_secret' ];
		foreach ( $sensitive_fields as $field ) {
			if ( isset( $output[ $field ] ) && '***encrypted***' === $output[ $field ] ) {
				$output[ $field ] = Encryption::get_secure( "vendor_{$vendor_id}_{$field}", '' );
			}
		}
		return $output;
	}

	public function add_vendor(
		string $vendor_id,
		string $name,
		string $type,
		string $api_url,
		string $consumer_key,
		string $consumer_secret
	): array {
		return $this->add_vendor_v2(
			$vendor_id,
			[
				'name'            => $name,
				'type'            => $type,
				'api_url'         => $api_url,
				'consumer_key'    => $consumer_key,
				'consumer_secret' => $consumer_secret,
			]
		);
	}

	public function remove_vendor( string $vendor_id ): array {
		$vendors = $this->settings->get( 'vendors', [] );
		if ( ! is_array( $vendors ) || ! isset( $vendors[ $vendor_id ] ) ) {
			return [
				'success' => false,
				'message' => __( '商城连接不存在', 'wpbridge' ),
			];
		}

		foreach ( [ 'license_key', 'api_key', 'consumer_key', 'consumer_secret' ] as $field ) {
			Encryption::delete_secure( "vendor_{$vendor_id}_{$field}" );
		}

		$this->vendor_manager->remove_vendor_config( $vendor_id );
		unset( $vendors[ $vendor_id ] );
		$this->settings->set( 'vendors', $vendors );

		Logger::info( 'Vendor removed', [ 'vendor_id' => $vendor_id ] );

		return [
			'success' => true,
			'message' => __( '商城连接已移除', 'wpbridge' ),
		];
	}

	public function get_vendors(): array {
		$vendors = $this->settings->get( 'vendors', [] );
		return is_array( $vendors ) ? $vendors : [];
	}

	public function test_vendor_connection( string $vendor_id ): array {
		$vendor = $this->vendor_manager->get_vendor( $vendor_id );
		if ( ! $vendor ) {
			return [
				'success' => false,
				'message' => __( '商城连接不存在或未启用', 'wpbridge' ),
			];
		}

		$result = $vendor->is_available();
		return [
			'success' => $result,
			'message' => $result ? __( '连接成功', 'wpbridge' ) : __( '连接失败', 'wpbridge' ),
		];
	}

	public function add_custom_plugin( string $plugin_slug, array $info ): array {
		$custom                 = $this->settings->get( 'custom_plugins', [] );
		$custom                 = is_array( $custom ) ? $custom : [];
		$custom[ $plugin_slug ] = array_merge( $info, [ 'added_at' => time() ] );
		$this->settings->set( 'custom_plugins', $custom );

		Logger::info( 'Custom plugin added', [ 'plugin' => $plugin_slug ] );
		return [
			'success' => true,
			'message' => __( '自定义扩展已添加', 'wpbridge' ),
		];
	}

	public function remove_custom_plugin( string $plugin_slug ): array {
		$custom = $this->settings->get( 'custom_plugins', [] );
		if ( ! is_array( $custom ) || ! isset( $custom[ $plugin_slug ] ) ) {
			return [
				'success' => false,
				'message' => __( '自定义扩展不存在', 'wpbridge' ),
			];
		}

		unset( $custom[ $plugin_slug ] );
		$this->settings->set( 'custom_plugins', $custom );
		return [
			'success' => true,
			'message' => __( '自定义扩展已移除', 'wpbridge' ),
		];
	}
}
