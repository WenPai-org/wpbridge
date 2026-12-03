<?php
/**
 * BridgeClient vendor and plugin CRUD API endpoints.
 *
 * @package WPBridge
 */

namespace WPBridge\Commercial;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait BridgeClientResourcesTrait {
	/**
	 * 列出所有供应商（需要认证）
	 *
	 * @return array
	 */
	public function list_vendors(): array {
		$response = $this->request( 'GET', '/api/v1/admin/vendors', [], true );

		if ( is_wp_error( $response ) ) {
			Logger::error(
				'Failed to list vendors',
				[
					'error' => $response->get_error_message(),
				]
			);
			return [];
		}

		return $response;
	}

	/**
	 * 创建供应商（需要认证）
	 *
	 * @param array $data 供应商数据
	 * @return array
	 */
	public function create_vendor( array $data ): array {
		$response = $this->request( 'POST', '/api/v1/admin/vendors', $data, true );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		return [
			'success' => true,
			'data'    => $response,
		];
	}

	/**
	 * 更新供应商（需要认证）
	 *
	 * @param int   $id   供应商 ID
	 * @param array $data 供应商数据
	 * @return array
	 */
	public function update_vendor( int $id, array $data ): array {
		$response = $this->request( 'PUT', "/api/v1/admin/vendors/{$id}", $data, true );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		return [
			'success' => true,
			'data'    => $response,
		];
	}

	/**
	 * 删除供应商（需要认证）
	 *
	 * @param int $id 供应商 ID
	 * @return array
	 */
	public function delete_vendor( int $id ): array {
		$response = $this->request( 'DELETE', "/api/v1/admin/vendors/{$id}", [], true );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		return [
			'success' => true,
		];
	}

	/**
	 * 列出所有插件（需要认证）
	 *
	 * @return array
	 */
	public function list_plugins(): array {
		$response = $this->request( 'GET', '/api/v1/admin/plugins', [], true );

		if ( is_wp_error( $response ) ) {
			Logger::error(
				'Failed to list plugins',
				[
					'error' => $response->get_error_message(),
				]
			);
			return [];
		}

		return $response;
	}

	/**
	 * 创建插件（需要认证）
	 *
	 * @param array $data 插件数据
	 * @return array
	 */
	public function create_plugin( array $data ): array {
		$response = $this->request( 'POST', '/api/v1/admin/plugins', $data, true );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		return [
			'success' => true,
			'data'    => $response,
		];
	}

	/**
	 * 获取插件详情（需要认证）
	 *
	 * @param string $slug 插件 slug
	 * @return array|null
	 */
	public function get_plugin( string $slug ): ?array {
		$response = $this->request( 'GET', "/api/v1/admin/plugins/{$slug}", [], true );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		return $response;
	}

	/**
	 * 更新插件（需要认证）
	 *
	 * @param string $slug 插件 slug
	 * @param array  $data 插件数据
	 * @return array
	 */
	public function update_plugin( string $slug, array $data ): array {
		$response = $this->request( 'PUT', "/api/v1/admin/plugins/{$slug}", $data, true );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		return [
			'success' => true,
			'data'    => $response,
		];
	}

	/**
	 * 删除插件（需要认证）
	 *
	 * @param string $slug 插件 slug
	 * @return array
	 */
	public function delete_plugin( string $slug ): array {
		$response = $this->request( 'DELETE', "/api/v1/admin/plugins/{$slug}", [], true );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		return [
			'success' => true,
		];
	}
}
