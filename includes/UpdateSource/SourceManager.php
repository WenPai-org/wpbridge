<?php
/**
 * 更新源管理器
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Core\Settings;
use WPBridge\Core\Logger;
use WPBridge\Core\SourceRegistry;
use WPBridge\HubSpoke\CredentialBoundary;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新源管理器类
 */
class SourceManager {

	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 缓存的源模型
	 *
	 * @var array<string, SourceModel>
	 */
	private array $source_models = [];

	/**
	 * 构造函数
	 *
	 * @param Settings $settings 设置实例
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * 获取所有源（统一读取 wpbridge_sources 与 wpbridge_source_registry）
	 *
	 * @return SourceModel[]
	 */
	public function get_all(): array {
		$sources       = $this->settings->get_sources();
		$models        = [];
		$registry_rows = class_exists( SourceRegistry::class ) && function_exists( 'get_option' )
			? get_option( SourceRegistry::OPTION_NAME, [] )
			: [];
		$registry_map  = [];

		if ( is_array( $registry_rows ) ) {
			foreach ( $registry_rows as $reg_row ) {
				if ( is_array( $reg_row ) && ! empty( $reg_row['source_key'] ) ) {
					$registry_map[ (string) $reg_row['source_key'] ] = $reg_row;
				}
			}
		}

		foreach ( $sources as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}
			$model = SourceModel::from_array( $source );
			if ( '' === $model->id ) {
				continue;
			}
			if ( isset( $registry_map[ $model->id ] ) ) {
				$this->enrich_model_from_registry( $model, $registry_map[ $model->id ] );
			}
			$models[ $model->id ] = $model;
		}

		// 合并仅存在于 wpbridge_source_registry 中的非预置、非供应商源（如 hub_spoke 或注册表直写源），避免模板重复渲染预置/供应商项.
		foreach ( $registry_map as $source_key => $reg_row ) {
			if ( isset( $models[ $source_key ] ) ) {
				continue;
			}
			$reg_type = (string) ( $reg_row['type'] ?? '' );
			if ( ! empty( $reg_row['is_preset'] ) || in_array( $reg_type, [ SourceRegistry::TYPE_WPORG, SourceRegistry::TYPE_VENDOR ], true ) ) {
				continue;
			}
			$reg_model = SourceModel::from_registry_entry( $reg_row );
			if ( null !== $reg_model ) {
				$models[ $reg_model->id ] = $reg_model;
			}
		}

		$this->source_models = $models;
		return $models;
	}

	/**
	 * 用注册表记录补齐 SourceModel 缺失的鉴权方案、密钥或元数据.
	 *
	 * @param SourceModel $model   源模型.
	 * @param array       $reg_row 注册表记录.
	 */
	private function enrich_model_from_registry( SourceModel $model, array $reg_row ): void {
		$reg_meta = is_array( $reg_row['metadata'] ?? null ) ? $reg_row['metadata'] : [];
		if ( ! empty( $reg_meta ) ) {
			$model->metadata = array_merge( $reg_meta, $model->metadata );
		}
		$auth_type = strtolower( trim( (string) ( $reg_row['auth_type'] ?? '' ) ) );
		if ( '' !== $auth_type && SourceRegistry::AUTH_NONE !== $auth_type && '' === $model->get_auth_scheme() ) {
			$model->metadata['auth_scheme'] = $auth_type;
		}
		if ( ( '' === $model->auth_token || '***REDACTED***' === $model->auth_token ) && ! empty( $reg_row['auth_secret_ref'] ) ) {
			$secret = SourceModel::read_secret_option( (string) $reg_row['auth_secret_ref'] );
			if ( '' !== $secret ) {
				$model->auth_token = $secret;
			}
		}
		if ( '' === $model->slug && ! empty( $reg_row['slug'] ) ) {
			$model->slug = (string) $reg_row['slug'];
		}
	}

	/**
	 * 获取启用的源
	 *
	 * @return SourceModel[]
	 */
	public function get_enabled(): array {
		$all = $this->get_all();
		return array_filter(
			$all,
			function ( SourceModel $source ) {
				return $source->enabled;
			}
		);
	}

	/**
	 * 按优先级排序获取启用的源
	 *
	 * @return SourceModel[]
	 */
	public function get_enabled_sorted(): array {
		$enabled = $this->get_enabled();
		uasort(
			$enabled,
			function ( SourceModel $a, SourceModel $b ) {
				return $a->priority <=> $b->priority;
			}
		);
		return $enabled;
	}

	/**
	 * 获取单个源
	 *
	 * @param string $id 源 ID
	 * @return SourceModel|null
	 */
	public function get( string $id ): ?SourceModel {
		if ( isset( $this->source_models[ $id ] ) ) {
			return $this->source_models[ $id ];
		}

		$source       = $this->settings->get_source( $id );
		$registry_row = null;
		if ( class_exists( SourceRegistry::class ) && function_exists( 'get_option' ) ) {
			$registry_rows = get_option( SourceRegistry::OPTION_NAME, [] );
			if ( is_array( $registry_rows ) ) {
				foreach ( $registry_rows as $candidate ) {
					if ( is_array( $candidate ) && ( $candidate['source_key'] ?? '' ) === $id ) {
						$registry_row = $candidate;
						break;
					}
				}
			}
		}

		if ( null === $source ) {
			if ( null === $registry_row ) {
				return null;
			}
			$reg_model = SourceModel::from_registry_entry( $registry_row );
			if ( null !== $reg_model ) {
				$this->source_models[ $id ] = $reg_model;
			}
			return $reg_model;
		}

		$model = SourceModel::from_array( $source );
		if ( null !== $registry_row ) {
			$this->enrich_model_from_registry( $model, $registry_row );
		}
		$this->source_models[ $id ] = $model;
		return $model;
	}

	/**
	 * 根据 slug 获取源
	 *
	 * @param string $slug      插件/主题 slug
	 * @param string $item_type 项目类型
	 * @return SourceModel[]
	 */
	public function get_by_slug( string $slug, string $item_type = 'plugin' ): array {
		$all = $this->get_enabled_sorted();
		return array_filter(
			$all,
			function ( SourceModel $source ) use ( $slug, $item_type ) {
				// 空 slug 表示匹配所有
				if ( empty( $source->slug ) ) {
					return $source->item_type === $item_type;
				}
				return $source->slug === $slug && $source->item_type === $item_type;
			}
		);
	}

	/**
	 * 添加源
	 *
	 * @param SourceModel $source 源模型
	 * @return bool
	 */
	public function add( SourceModel $source ): bool {
		if ( ! CredentialBoundary::credential_write_allowed( $source->to_array() ) ) {
			return false;
		}
		// 验证
		$errors = $source->validate();
		if ( ! empty( $errors ) ) {
			Logger::error( '添加源失败：验证错误', [ 'errors' => $errors ] );
			return false;
		}

		// 生成 ID
		if ( empty( $source->id ) ) {
			$source->id = 'source_' . wp_generate_uuid4();
		}

		$result = $this->settings->add_source( $source->to_array() );

		if ( $result ) {
			$this->source_models[ $source->id ] = $source;
			Logger::info(
				'添加源成功',
				[
					'id'   => $source->id,
					'name' => $source->name,
				]
			);
		}

		return $result;
	}

	/**
	 * 更新源
	 *
	 * @param SourceModel $source 源模型
	 * @return bool
	 */
	public function update( SourceModel $source ): bool {
		if ( ! CredentialBoundary::credential_write_allowed( $source->to_array(), (array) $this->settings->get_source( $source->id ) ) ) {
			return false;
		}
		// 验证
		$errors = $source->validate();
		if ( ! empty( $errors ) ) {
			Logger::error( '更新源失败：验证错误', [ 'errors' => $errors ] );
			return false;
		}

		$result = $this->settings->update_source( $source->id, $source->to_array() );

		if ( $result ) {
			$this->source_models[ $source->id ] = $source;
			Logger::info( '更新源成功', [ 'id' => $source->id ] );
		}

		return $result;
	}

	/**
	 * 删除源
	 *
	 * @param string $id 源 ID
	 * @return bool
	 */
	public function delete( string $id ): bool {
		// 不允许删除预置源
		if ( PresetSources::is_preset_id( $id ) ) {
			Logger::warning( '尝试删除预置源', [ 'id' => $id ] );
			return false;
		}

		$result = $this->settings->delete_source( $id );

		if ( $result ) {
			unset( $this->source_models[ $id ] );
			Logger::info( '删除源成功', [ 'id' => $id ] );
		}

		return $result;
	}

	/**
	 * 启用/禁用源
	 *
	 * @param string $id      源 ID
	 * @param bool   $enabled 是否启用
	 * @return bool
	 */
	public function toggle( string $id, bool $enabled ): bool {
		$result = $this->settings->toggle_source( $id, $enabled );

		if ( $result && isset( $this->source_models[ $id ] ) ) {
			$this->source_models[ $id ]->enabled = $enabled;
			Logger::info( $enabled ? '启用源' : '禁用源', [ 'id' => $id ] );
		}

		return $result;
	}

	/**
	 * 获取源统计
	 *
	 * @return array
	 */
	public function get_stats(): array {
		$all     = $this->get_all();
		$enabled = $this->get_enabled();

		$by_type = [];
		foreach ( $all as $source ) {
			$type = $source->type;
			if ( ! isset( $by_type[ $type ] ) ) {
				$by_type[ $type ] = 0;
			}
			++$by_type[ $type ];
		}

		return [
			'total'   => count( $all ),
			'enabled' => count( $enabled ),
			'by_type' => $by_type,
		];
	}

	/**
	 * 清除缓存
	 */
	public function clear_cache(): void {
		$this->source_models = [];
		$this->settings->clear_cache();
	}
}
