<?php
/**
 * 标准 JSON 商城授权供应商适配器
 *
 * 兼容通用第三方开发者商城或团队私有 JSON 授权目录清单。
 *
 * @package WPBridge
 * @since 1.4.0
 */

declare(strict_types=1);

namespace WPBridge\Commercial\Vendors;

use WPBridge\Security\Validator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JsonMallVendor extends AbstractVendor {

	private string $vendor_id;
	private string $name;

	public function __construct( string $vendor_id, string $name, array $config = [] ) {
		$this->vendor_id = $vendor_id;
		$this->name      = $name;
		parent::__construct( $config );
	}

	protected function get_default_config(): array {
		return array_merge(
			parent::get_default_config(),
			[
				'license_key' => '',
				'email'       => '',
			]
		);
	}

	public function get_id(): string {
		return $this->vendor_id;
	}

	public function get_info(): array {
		return [
			'id'           => $this->vendor_id,
			'name'         => $this->name,
			'url'          => (string) ( $this->config['api_url'] ?? '' ),
			'api_type'     => 'json_mall',
			'requires_key' => false,
		];
	}

	protected function get_request_headers(): array {
		$headers = parent::get_request_headers();
		$token   = trim( (string) ( $this->config['api_key'] ?: ( $this->config['license_key'] ?? '' ) ) );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . preg_replace( '/[\r\n]+/', '', $token );
			$headers['X-API-Key']     = preg_replace( '/[\r\n]+/', '', $token );
		}
		$email = trim( (string) ( $this->config['email'] ?? '' ) );
		if ( '' !== $email ) {
			$headers['X-License-Email'] = preg_replace( '/[\r\n]+/', '', $email );
		}
		return $headers;
	}

	private function fetch_manifest(): ?array {
		$raw_url = trim( (string) ( $this->config['api_url'] ?? '' ) );
		if ( '' === $raw_url || ! Validator::is_valid_url( $raw_url ) ) {
			return null;
		}
		if ( 0 === strpos( $raw_url, 'http://' ) ) {
			$raw_url = 'https://' . substr( $raw_url, 7 );
		}

		$response = $this->http_request(
			$raw_url,
			[
				'method'    => 'GET',
				'timeout'   => (int) ( $this->config['timeout'] ?? 15 ),
				'headers'   => $this->get_request_headers(),
				'sslverify' => true,
			]
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $decoded ) ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function extract_catalog_items( array $manifest ): array {
		$candidates = [];
		if ( isset( $manifest['plugins'] ) && is_array( $manifest['plugins'] ) ) {
			$candidates = $manifest['plugins'];
		} elseif ( isset( $manifest['products'] ) && is_array( $manifest['products'] ) ) {
			$candidates = $manifest['products'];
		} elseif ( isset( $manifest['data']['plugins'] ) && is_array( $manifest['data']['plugins'] ) ) {
			$candidates = $manifest['data']['plugins'];
		} elseif ( isset( $manifest['data'] ) && is_array( $manifest['data'] ) && isset( $manifest['data'][0] ) ) {
			$candidates = $manifest['data'];
		} elseif ( isset( $manifest['slug'], $manifest['version'] ) ) {
			$candidates = [ $manifest ];
		} elseif ( isset( $manifest[0] ) && is_array( $manifest[0] ) ) {
			$candidates = $manifest;
		}

		$normalized = [];
		foreach ( $candidates as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug = sanitize_title( (string) ( $item['slug'] ?? ( is_string( $key ) ? $key : '' ) ) );
			if ( '' === $slug ) {
				continue;
			}
			$download_url = (string) ( $item['download_url'] ?? $item['package'] ?? '' );
			if ( '' !== $download_url && ! Validator::is_valid_url( $download_url ) ) {
				$download_url = '';
			}
			$normalized[] = [
				'slug'         => $slug,
				'name'         => sanitize_text_field( (string) ( $item['name'] ?? $item['title'] ?? $slug ) ),
				'version'      => sanitize_text_field( (string) ( $item['version'] ?? $item['new_version'] ?? '' ) ),
				'download_url' => $download_url,
				'changelog'    => isset( $item['sections']['changelog'] ) ? (string) $item['sections']['changelog'] : (string) ( $item['changelog'] ?? '' ),
				'tested'       => sanitize_text_field( (string) ( $item['tested'] ?? '' ) ),
				'requires'     => sanitize_text_field( (string) ( $item['requires'] ?? '' ) ),
				'requires_php' => sanitize_text_field( (string) ( $item['requires_php'] ?? '' ) ),
				'type'         => in_array( $item['type'] ?? 'plugin', [ 'plugin', 'theme' ], true ) ? $item['type'] : 'plugin',
			];
		}

		return $normalized;
	}

	public function verify_credentials(): bool {
		$manifest = $this->fetch_manifest();
		if ( null === $manifest ) {
			return false;
		}
		if ( isset( $manifest['success'] ) && false === $manifest['success'] ) {
			return false;
		}
		return true;
	}

	public function get_plugins( int $page = 1, int $limit = 100 ): array {
		$cache_key = "catalog_{$page}_{$limit}";
		$cached    = $this->get_cache( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$manifest = $this->fetch_manifest();
		if ( null === $manifest ) {
			return [ 'plugins' => [], 'total' => 0, 'pages' => 0 ];
		}

		$items  = $this->extract_catalog_items( $manifest );
		$total  = count( $items );
		$limit  = max( 1, $limit );
		$offset = max( 0, ( $page - 1 ) * $limit );
		$result = [
			'plugins' => array_slice( $items, $offset, $limit ),
			'total'   => $total,
			'pages'   => (int) ceil( $total / $limit ),
		];

		$this->set_cache( $cache_key, $result );
		return $result;
	}

	public function search_plugins( string $keyword ): array {
		$keyword = strtolower( trim( $keyword ) );
		$all     = $this->get_plugins( 1, 500 )['plugins'] ?? [];
		if ( '' === $keyword ) {
			return $all;
		}
		return array_values(
			array_filter(
				$all,
				static fn( array $item ): bool => false !== strpos( strtolower( $item['slug'] . ' ' . $item['name'] ), $keyword )
			)
		);
	}

	public function get_plugin( string $slug ): ?array {
		foreach ( $this->get_plugins( 1, 500 )['plugins'] ?? [] as $item ) {
			if ( ( $item['slug'] ?? '' ) === $slug ) {
				return $item;
			}
		}
		return null;
	}

	public function check_update( string $slug, string $current_version ): ?array {
		$item = $this->get_plugin( $slug );
		if ( null === $item || '' === ( $item['version'] ?? '' ) ) {
			return null;
		}
		if ( '' !== $current_version && version_compare( $item['version'], $current_version, '<=' ) ) {
			return null;
		}
		return $item;
	}

	public function get_download_url( string $slug, string $version = '' ): ?string {
		unset( $version );
		$item = $this->get_plugin( $slug );
		$url  = (string) ( $item['download_url'] ?? '' );
		return '' !== $url ? $url : null;
	}
}
