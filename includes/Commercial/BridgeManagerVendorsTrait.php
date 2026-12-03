<?php
/**
 * BridgeManager vendor CRUD, encryption, and custom plugin management.
 *
 * @package WPBridge
 */

namespace WPBridge\Commercial;

use WPBridge\Core\Settings;
use WPBridge\Core\RemoteConfig;
use WPBridge\Core\Logger;
use WPBridge\Commercial\Vendors\VendorManager;
use WPBridge\Security\Encryption;
use WPBridge\HubSpoke\CredentialBoundary;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait BridgeManagerVendorsTrait {
	/**
	 * 添加供应商（v2 灵活配置接口）
	 *
	 * @param string $vendor_id 供应商 ID
	 * @param array  $config    供应商配置
	 * @return array
	 */
	public function add_vendor_v2( string $vendor_id, array $config ): array {
		if ( CredentialBoundary::contains_nonempty_credentials( $config ) && ! CredentialBoundary::mutation_allowed() ) { return [ 'success' => false, 'message' => __( 'Active Spoke 不能保存供应商凭据。', 'wpbridge' ) ]; }
		$vendors = (array) ( new Settings() )->get( 'vendors', [] );

		if ( isset( $vendors[ $vendor_id ] ) ) {
			return [
				'success' => false,
				'message' => __( '供应商 ID 已存在', 'wpbridge' ),
			];
		}

		$plain_config = $config;
		$sensitive_fields = [ 'license_key', 'api_key', 'consumer_key', 'consumer_secret' ];
		$secure_keys = [];
		foreach ( $sensitive_fields as $field ) {
			if ( ! empty( $config[ $field ] ) ) {
				$secure_key = "vendor_{$vendor_id}_{$field}";
				$secure_keys[] = $secure_key;
				$config[ $field ] = '***encrypted***';
			}
		}

		$config['enabled']    = $config['enabled'] ?? true;
		$config['created_at'] = time();

		$option_names = array_merge( [ Settings::OPTION_SETTINGS, 'wpbridge_secure_vendor_manifest' ], array_map( static fn( string $key ): string => 'wpbridge_secure_' . $key, $secure_keys ) );
		$committed = CredentialBoundary::transactional_write(
			$plain_config,
			[],
			$option_names,
			function ( array $current ) use ( $plain_config, $config, $vendor_id, $secure_keys ) {
				$settings = (array) ( $current[ Settings::OPTION_SETTINGS ] ?? [] );
				$vendors = (array) ( $settings['vendors'] ?? [] );
				if ( isset( $vendors[ $vendor_id ] ) ) { return false; }
				$vendors[ $vendor_id ] = $config;
				$mutations = [];
				foreach ( $secure_keys as $secure_key ) {
					$field = substr( $secure_key, strlen( 'vendor_' . $vendor_id . '_' ) );
					$encrypted_value = Encryption::encrypt( (string) $plain_config[ $field ] );
					if ( '' === $encrypted_value ) { return false; }
					$mutations[ 'wpbridge_secure_' . $secure_key ] = $encrypted_value;
				}
				$settings['vendors'] = $vendors;
				$mutations[ Settings::OPTION_SETTINGS ] = $settings;
				if ( [] !== $secure_keys ) {
					$mutations['wpbridge_secure_vendor_manifest'] = array_values( array_unique( array_merge( (array) ( $current['wpbridge_secure_vendor_manifest'] ?? [] ), $secure_keys ) ) );
				}
				return $mutations;
			}
		);
		if ( ! $committed ) { $this->settings = new Settings(); return [ 'success' => false, 'message' => __( '供应商凭据无法原子保存。', 'wpbridge' ) ]; }
		$this->settings = new Settings();

		// 解密后实例化
		$decrypted = $this->decrypt_vendor_config( $vendor_id, $config );
		$type      = $config['type'] ?? 'woocommerce';
		$name      = $config['name'] ?? $vendor_id;

		switch ( $type ) {
			case 'woocommerce':
			case 'wc_am':
				$vendor = new Vendors\WooCommerceVendor( $vendor_id, $name, $decrypted );
				$this->vendor_manager->register( $vendor );
				break;

			case 'bridge_api':
				$vendor = new Vendors\BridgeApiVendor( $vendor_id, $name, $decrypted );
				$this->vendor_manager->register( $vendor );
				break;
		}

		Logger::info(
			'Vendor added (v2)',
			[
				'vendor_id' => $vendor_id,
				'type'      => $type,
			]
		);

		return [
			'success' => true,
			'message' => __( '供应商已添加', 'wpbridge' ),
		];
	}

	/**
	 * 解密供应商配置中的敏感字段
	 *
	 * @param string $vendor_id 供应商 ID
	 * @param array  $config    供应商配置
	 * @return array 解密后的配置
	 */
	public function decrypt_vendor_config( string $vendor_id, array $config ): array {
		$result = CredentialBoundary::guarded_read( static function () use ( $vendor_id, $config ): array {
			$output = $config;
			$sensitive_fields = [ 'license_key', 'api_key', 'consumer_key', 'consumer_secret' ];
			foreach ( $sensitive_fields as $field ) {
				if ( isset( $output[ $field ] ) && $output[ $field ] === '***encrypted***' ) {
					$output[ $field ] = Encryption::get_secure( "vendor_{$vendor_id}_{$field}", '' );
				}
			}
			return $output;
		} );
		return is_array( $result ) ? $result : $config;
	}

	/**
	 * 添加供应商
	 *
	 * @deprecated 1.1.0 使用 add_vendor_v2() 代替
	 *
	 * @param string $vendor_id       供应商 ID
	 * @param string $name            供应商名称
	 * @param string $type            供应商类型 (woocommerce)
	 * @param string $api_url         API 地址
	 * @param string $consumer_key    Consumer Key
	 * @param string $consumer_secret Consumer Secret
	 * @return array
	 */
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

	/**
	 * 移除供应商
	 *
	 * @param string $vendor_id 供应商 ID
	 * @return array
	 */
	public function remove_vendor( string $vendor_id ): array {
		$vendors = $this->settings->get( 'vendors', [] );

		if ( ! isset( $vendors[ $vendor_id ] ) ) {
			return [
				'success' => false,
				'message' => __( '供应商不存在', 'wpbridge' ),
			];
		}

		// 清理加密存储的敏感数据
		$sensitive_fields = [ 'license_key', 'api_key', 'consumer_key', 'consumer_secret' ];
		foreach ( $sensitive_fields as $field ) {
			Encryption::delete_secure( "vendor_{$vendor_id}_{$field}" );
		}

		$this->vendor_manager->remove_vendor_config( $vendor_id );

		// 持久化删除到设置存储
		unset( $vendors[ $vendor_id ] );
		$this->settings->set( 'vendors', $vendors );

		Logger::info( 'Vendor removed', [ 'vendor_id' => $vendor_id ] );

		return [
			'success' => true,
			'message' => __( '供应商已移除', 'wpbridge' ),
		];
	}

	/**
	 * 获取所有供应商
	 *
	 * @return array
	 */
	public function get_vendors(): array {
		return $this->settings->get( 'vendors', [] );
	}

	/**
	 * 测试供应商连接
	 *
	 * @param string $vendor_id 供应商 ID
	 * @return array
	 */
	public function test_vendor_connection( string $vendor_id ): array {
		$vendor = $this->vendor_manager->get_vendor( $vendor_id );

		if ( ! $vendor ) {
			return [
				'success' => false,
				'message' => __( '供应商不存在或未启用', 'wpbridge' ),
			];
		}

		$result = $vendor->is_available();

		return [
			'success' => $result,
			'message' => $result
				? __( '连接成功', 'wpbridge' )
				: __( '连接失败', 'wpbridge' ),
		];
	}

	/**
	 * 添加自定义插件
	 *
	 * @param string $plugin_slug 插件 slug
	 * @param array  $info        插件信息
	 * @return array
	 */
	public function add_custom_plugin( string $plugin_slug, array $info ): array {
		$custom = $this->settings->get( 'custom_plugins', [] );

		$custom[ $plugin_slug ] = array_merge(
			$info,
			[
				'added_at' => time(),
			]
		);

		$this->settings->set( 'custom_plugins', $custom );

		Logger::info( 'Custom plugin added', [ 'plugin' => $plugin_slug ] );

		return [
			'success' => true,
			'message' => __( '自定义插件已添加', 'wpbridge' ),
		];
	}

	/**
	 * 移除自定义插件
	 *
	 * @param string $plugin_slug 插件 slug
	 * @return array
	 */
	public function remove_custom_plugin( string $plugin_slug ): array {
		$custom = $this->settings->get( 'custom_plugins', [] );

		if ( ! isset( $custom[ $plugin_slug ] ) ) {
			return [
				'success' => false,
				'message' => __( '自定义插件不存在', 'wpbridge' ),
			];
		}

		unset( $custom[ $plugin_slug ] );
		$this->settings->set( 'custom_plugins', $custom );

		return [
			'success' => true,
			'message' => __( '自定义插件已移除', 'wpbridge' ),
		];
	}
}
