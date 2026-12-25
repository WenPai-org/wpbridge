<?php
/**
 * 供应商管理器
 *
 * 管理已连接的授权商城更新源（WC AM / WooCommerce / 标准 JSON 商城）。
 *
 * @package WPBridge
 * @since 0.9.7
 */

declare(strict_types=1);

namespace WPBridge\Commercial\Vendors;

use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\Security\Encryption;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VendorManager {

	private Settings $settings;

	/**
	 * @var array<string, VendorInterface>
	 */
	private array $vendors = [];

	private static ?VendorManager $instance = null;

	private const SENSITIVE_FIELDS = [ 'api_key', 'api_secret', 'license_key', 'consumer_key', 'consumer_secret' ];

	public static function get_instance( ?Settings $settings = null ): VendorManager {
		if ( null === self::$instance ) {
			self::$instance = new self( $settings ?? new Settings() );
		}
		return self::$instance;
	}

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->load_vendors();
	}

	private function load_vendors(): void {
		$vendor_configs = $this->settings->get( 'vendors', [] );
		if ( is_array( $vendor_configs ) ) {
			foreach ( $vendor_configs as $vendor_id => $config ) {
				if ( ! is_array( $config ) || empty( $config['enabled'] ) ) {
					continue;
				}
				$decrypted = self::decrypt_config( $config, (string) $vendor_id );
				$vendor    = $this->create_vendor( (string) $vendor_id, $decrypted );
				if ( null !== $vendor ) {
					$this->vendors[ (string) $vendor_id ] = $vendor;
				}
			}
		}

		$this->load_inherited_preset_vendors();

		do_action( 'wpbridge_register_vendors', $this );
	}

	/**
	 * 只读继承文派叶子等套件已连接的预设商城凭据（本地已配置时始终以本地配置优先）。
	 */
	private function load_inherited_preset_vendors(): void {
		if ( ! function_exists( 'apply_filters' ) ) {
			return;
		}

		foreach ( PresetRegistry::get_presets() as $preset_id => $preset ) {
			$vendor_id = (string) $preset_id;
			if ( isset( $this->vendors[ $vendor_id ] ) || ! is_array( $preset ) ) {
				continue;
			}
			if ( 'available' !== (string) ( $preset['status'] ?? '' ) ) {
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 套件级商业商城凭据继承契约。
			$creds = apply_filters( 'wpcy_provider_credentials', null, $vendor_id );
			if ( ! is_array( $creds ) ) {
				continue;
			}

			$license_key = isset( $creds['license_key'] ) && is_string( $creds['license_key'] ) ? trim( $creds['license_key'] ) : '';
			$api_url     = isset( $creds['api_url'] ) && is_string( $creds['api_url'] ) && '' !== trim( $creds['api_url'] )
				? trim( $creds['api_url'] )
				: (string) ( $preset['api_url'] ?? '' );
			if ( '' === $license_key || '' === $api_url ) {
				continue;
			}

			$vendor = $this->create_vendor(
				$vendor_id,
				[
					'enabled'     => true,
					'name'        => (string) ( $preset['name'] ?? $vendor_id ),
					'type'        => (string) ( $preset['type'] ?? 'wc_am' ),
					'auth_mode'   => (string) ( $preset['auth_mode'] ?? 'wc_am' ),
					'api_url'     => $api_url,
					'license_key' => $license_key,
					'instance'    => isset( $creds['instance'] ) && is_string( $creds['instance'] ) ? trim( $creds['instance'] ) : '',
					'email'       => isset( $creds['email_masked'] ) && is_string( $creds['email_masked'] ) ? trim( $creds['email_masked'] ) : '',
					'inherited'   => true,
				]
			);
			if ( null !== $vendor ) {
				$this->vendors[ $vendor_id ] = $vendor;
			}
		}
	}

	private function create_vendor( string $vendor_id, array $config ): ?VendorInterface {
		$type = (string) ( $config['type'] ?? 'woocommerce' );
		$name = (string) ( $config['name'] ?? $vendor_id );

		switch ( $type ) {
			case 'woocommerce':
			case 'wc_am':
				return new WooCommerceVendor( $vendor_id, $name, $config );

			case 'json':
			case 'json_mall':
				return new JsonMallVendor( $vendor_id, $name, $config );

			default:
				Logger::warning(
					'跳过未支持的商城源类型',
					[
						'vendor_id' => $vendor_id,
						'type'      => $type,
					]
				);
				return null;
		}
	}

	public function register( VendorInterface $vendor ): void {
		$this->vendors[ $vendor->get_id() ] = $vendor;
	}

	public function get_vendor( string $vendor_id ): ?VendorInterface {
		return $this->vendors[ $vendor_id ] ?? null;
	}

	/**
	 * @return array<string, VendorInterface>
	 */
	public function get_vendors( bool $only_available = false ): array {
		if ( ! $only_available ) {
			return $this->vendors;
		}
		return array_filter(
			$this->vendors,
			static fn( VendorInterface $vendor ): bool => $vendor->is_available()
		);
	}

	public function get_vendors_info(): array {
		$info = [];
		foreach ( $this->vendors as $vendor ) {
			$info[ $vendor->get_id() ] = array_merge(
				$vendor->get_info(),
				[ 'available' => $vendor->is_available() ]
			);
		}
		return $info;
	}

	public function search_plugins( string $keyword, string $vendor_id = '' ): array {
		$results = [];
		$vendors = '' !== $vendor_id
			? [ $this->get_vendor( $vendor_id ) ]
			: $this->get_vendors( true );

		foreach ( $vendors as $vendor ) {
			if ( null === $vendor ) {
				continue;
			}
			try {
				foreach ( $vendor->search_plugins( $keyword ) as $plugin ) {
					$plugin['vendor_id']   = $vendor->get_id();
					$plugin['vendor_name'] = $vendor->get_info()['name'] ?? '';
					$results[]             = $plugin;
				}
			} catch ( \Exception $e ) {
				Logger::error(
					'Vendor search failed',
					[
						'vendor' => $vendor->get_id(),
						'error'  => $e->getMessage(),
					]
				);
			}
		}

		return $results;
	}

	public function get_plugin( string $slug ): ?array {
		foreach ( $this->get_vendors( true ) as $vendor ) {
			$plugin = $vendor->get_plugin( $slug );
			if ( null !== $plugin ) {
				$plugin['vendor_id']   = $vendor->get_id();
				$plugin['vendor_name'] = $vendor->get_info()['name'] ?? '';
				return $plugin;
			}
		}
		return null;
	}

	public function check_update( string $slug, string $current_version ): ?array {
		foreach ( $this->get_vendors( true ) as $vendor ) {
			$update = $vendor->check_update( $slug, $current_version );
			if ( null !== $update ) {
				$update['vendor_id']   = $vendor->get_id();
				$update['vendor_name'] = $vendor->get_info()['name'] ?? '';
				return $update;
			}
		}
		return null;
	}

	public function get_download_url( string $slug, string $vendor_id = '', string $version = '' ): ?string {
		if ( '' !== $vendor_id ) {
			$vendor = $this->get_vendor( $vendor_id );
			if ( null !== $vendor ) {
				return $vendor->get_download_url( $slug, $version );
			}
		}

		foreach ( $this->get_vendors( true ) as $vendor ) {
			if ( null !== $vendor->get_plugin( $slug ) ) {
				return $vendor->get_download_url( $slug, $version );
			}
		}

		return null;
	}

	public function add_vendor_config( string $vendor_id, array $config ): bool {
		$vendors               = $this->settings->get( 'vendors', [] );
		$vendors               = is_array( $vendors ) ? $vendors : [];
		$vendors[ $vendor_id ] = self::encrypt_config( $config );

		$result = $this->settings->set( 'vendors', $vendors );
		if ( $result ) {
			$vendor = $this->create_vendor( $vendor_id, $config );
			if ( null !== $vendor ) {
				$this->vendors[ $vendor_id ] = $vendor;
			}
		}

		return $result;
	}

	public function remove_vendor_config( string $vendor_id ): bool {
		$vendors = $this->settings->get( 'vendors', [] );
		if ( ! is_array( $vendors ) || ! isset( $vendors[ $vendor_id ] ) ) {
			return false;
		}

		unset( $vendors[ $vendor_id ], $this->vendors[ $vendor_id ] );
		return $this->settings->set( 'vendors', $vendors );
	}

	public function test_vendor( string $vendor_id ): array {
		$vendor = $this->get_vendor( $vendor_id );
		if ( null === $vendor ) {
			return [
				'success' => false,
				'message' => __( '商城连接不存在或尚未启用', 'wpbridge' ),
			];
		}

		if ( ! $vendor->is_available() ) {
			return [
				'success' => false,
				'message' => __( '商城授权验证未通过，请核对地址与密钥', 'wpbridge' ),
			];
		}

		$plugins = $vendor->get_plugins( 1, 10 );
		return [
			'success'      => true,
			'message'      => __( '连接成功', 'wpbridge' ),
			'plugin_count' => $plugins['total'] ?? count( $plugins['plugins'] ?? [] ),
		];
	}

	public function get_all_plugins(): array {
		$all_plugins = [];
		foreach ( $this->get_vendors( true ) as $vendor ) {
			$result      = $vendor->get_plugins();
			$plugins     = $result['plugins'] ?? [];
			$vendor_info = $vendor->get_info();

			foreach ( $plugins as $plugin ) {
				$slug = (string) ( $plugin['slug'] ?? '' );
				if ( '' === $slug || isset( $all_plugins[ $slug ] ) ) {
					continue;
				}
				$plugin['source']     = 'vendor';
				$plugin['vendor']     = $vendor_info['name'] ?? $vendor->get_id();
				$plugin['vendor_id']  = $vendor->get_id();
				$all_plugins[ $slug ] = $plugin;
			}
		}

		return $all_plugins;
	}

	public function get_stats(): array {
		$total_vendors  = count( $this->vendors );
		$active_vendors = count( $this->get_vendors( true ) );
		$total_plugins  = 0;

		foreach ( $this->get_vendors( true ) as $vendor ) {
			$plugins        = $vendor->get_plugins( 1, 1 );
			$total_plugins += (int) ( $plugins['total'] ?? 0 );
		}

		return [
			'total_vendors'  => $total_vendors,
			'active_vendors' => $active_vendors,
			'total_plugins'  => $total_plugins,
		];
	}

	private static function encrypt_config( array $config ): array {
		foreach ( self::SENSITIVE_FIELDS as $field ) {
			if ( ! empty( $config[ $field ] ) && ! Encryption::is_encrypted( (string) $config[ $field ] ) ) {
				$config[ $field ] = Encryption::encrypt( (string) $config[ $field ] );
			}
		}
		return $config;
	}

	private static function decrypt_config( array $config, string $vendor_id = '' ): array {
		foreach ( self::SENSITIVE_FIELDS as $field ) {
			if ( empty( $config[ $field ] ) ) {
				continue;
			}
			if ( '***encrypted***' === $config[ $field ] && '' !== $vendor_id ) {
				$config[ $field ] = Encryption::get_secure( "vendor_{$vendor_id}_{$field}", '' );
				continue;
			}
			if ( Encryption::is_encrypted( (string) $config[ $field ] ) ) {
				$config[ $field ] = Encryption::decrypt( (string) $config[ $field ] );
			}
		}
		return $config;
	}
}
