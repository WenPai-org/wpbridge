<?php
/**
 * 商业插件桥接管理器
 *
 * 管理桥接插件列表，提供启用/禁用功能
 *
 * @package WPBridge
 * @since 0.9.7
 */

declare(strict_types=1);

namespace WPBridge\Commercial;

use WPBridge\Core\Settings;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Logger;
use WPBridge\Commercial\Vendors\VendorManager;
use WPBridge\Security\Encryption;
use WPBridge\HubSpoke\CredentialBoundary;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BridgeManager 类
 */
require_once __DIR__ . '/BridgeManagerPluginsTrait.php';
require_once __DIR__ . '/BridgeManagerVendorsTrait.php';

class BridgeManager {
	use BridgeManagerPluginsTrait;
	use BridgeManagerVendorsTrait;


	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 远程配置实例
	 *
	 * @var RemoteConfig
	 */
	private RemoteConfig $remote_config;

	/**
	 * 供应商管理器
	 *
	 * @var VendorManager
	 */
	private VendorManager $vendor_manager;

	/**
	 * Bridge Server 客户端
	 *
	 * @var BridgeClient|null
	 */
	private ?BridgeClient $bridge_client = null;

	/**
	 * 订阅管理器
	 *
	 * @var SubscriptionManager|null
	 */
	private ?SubscriptionManager $subscription_manager = null;

	/**
	 * 构造函数
	 *
	 * @param Settings     $settings      设置实例
	 * @param RemoteConfig $remote_config 远程配置实例
	 */
	public function __construct( Settings $settings, RemoteConfig $remote_config ) {
		$this->settings       = $settings;
		$this->remote_config  = $remote_config;
		$this->vendor_manager = VendorManager::get_instance( $settings );

		// 初始化 Bridge Server 客户端
		$this->init_bridge_client();

		// 初始化已配置的供应商
		$this->init_vendors();

		// 初始化订阅管理器
		$this->subscription_manager = new SubscriptionManager( $settings, $this->vendor_manager );
	}

	/**
	 * 初始化 Bridge Server 客户端
	 *
	 * @return void
	 */
	private function init_bridge_client(): void {
		$config = CredentialBoundary::guarded_read(
			function (): array {
				return [
					'server_url' => (string) ( new Settings() )->get( 'bridge_server_url', '' ),
					'api_key' => Encryption::get_secure( 'bridge_server_api_key', '' ),
				];
			}
		);
		if ( ! is_array( $config ) ) { return; }
		$server_url = $config['server_url'];
		$api_key = $config['api_key'];

		if ( ! empty( $server_url ) ) {
			$this->bridge_client = new BridgeClient( $server_url, $api_key );
		}
	}

	/**
	 * 获取 Bridge Server 客户端
	 *
	 * @return BridgeClient|null
	 */
	public function get_bridge_client(): ?BridgeClient {
		return $this->bridge_client;
	}

	/**
	 * 设置 Bridge Server 配置
	 *
	 * @param string $server_url 服务端 URL
	 * @param string $api_key    API Key
	 * @return array
	 */
	public function set_bridge_server( string $server_url, string $api_key ): array {
		if ( '' !== $api_key && ! CredentialBoundary::mutation_allowed() ) { return [ 'success' => false, 'message' => __( 'Active Spoke 不能保存上游凭据。', 'wpbridge' ) ]; }
		// 验证连接
		$client = new BridgeClient( $server_url, $api_key );

		if ( ! $client->health_check() ) {
			return [
				'success' => false,
				'message' => __( '无法连接到 Bridge Server', 'wpbridge' ),
			];
		}

		$secure_option = 'wpbridge_secure_bridge_server_api_key';
		$committed = CredentialBoundary::transactional_write(
			[ 'api_key' => $api_key ],
			[],
			[ Settings::OPTION_SETTINGS, $secure_option ],
			static function ( array $current ) use ( $server_url, $api_key, $secure_option ) {
				$settings = (array) ( $current[ Settings::OPTION_SETTINGS ] ?? [] );
				$settings['bridge_server_url'] = $server_url;
				$encrypted_api_key = Encryption::encrypt( $api_key );
				if ( '' !== $api_key && '' === $encrypted_api_key ) { return false; }
				return [
					Settings::OPTION_SETTINGS => $settings,
					$secure_option => $encrypted_api_key,
				];
			}
		);
		if ( ! $committed ) {
			$this->settings = new Settings();
			return [ 'success' => false, 'message' => __( 'Active Spoke 不能保存上游凭据。', 'wpbridge' ) ];
		}
		$this->settings = new Settings();

		$this->bridge_client = $client;

		Logger::info( 'Bridge server configured', [ 'url' => $server_url ] );

		return [
			'success' => true,
			'message' => __( 'Bridge Server 配置成功', 'wpbridge' ),
		];
	}

	/**
	 * 初始化供应商
	 *
	 * @return void
	 */
	private function init_vendors(): void {
		CredentialBoundary::guarded_read( function (): bool {
			$vendor_configs = ( new Settings() )->get( 'vendors', [] );

			foreach ( $vendor_configs as $vendor_id => $config ) {
				if ( empty( $config['enabled'] ) ) {
					continue;
				}

				$type = $config['type'] ?? 'woocommerce';

				// 解密敏感字段
				$decrypted = $this->decrypt_vendor_config( $vendor_id, $config );

				switch ( $type ) {
					case 'woocommerce':
					case 'wc_am':
						$vendor = new Vendors\WooCommerceVendor(
							$vendor_id,
							$config['name'] ?? $vendor_id,
							$decrypted
						);
						$this->vendor_manager->register( $vendor );
						break;

					case 'bridge_api':
						$vendor = new Vendors\BridgeApiVendor(
							$vendor_id,
							$config['name'] ?? $vendor_id,
							$decrypted
						);
						$this->vendor_manager->register( $vendor );
						break;
				}
			}
			return true;
		} );
	}

}
