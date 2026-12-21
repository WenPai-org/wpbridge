<?php
/**
 * 更新源管理器
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Core\Logger;
use WPBridge\Core\Settings;
use WPBridge\Core\SourceRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新源管理器类
 */
class SourceManager {

	private Settings $settings;

	/**
	 * 缓存的源模型
	 *
	 * @var array<string, SourceModel>
	 */
	private array $source_models = [];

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
	 * @return SourceModel[]
	 */
	public function get_enabled(): array {
		return array_filter(
			$this->get_all(),
			static fn( SourceModel $source ): bool => $source->enabled
		);
	}

	/**
	 * @return SourceModel[]
	 */
	public function get_enabled_sorted(): array {
		$enabled = $this->get_enabled();
		uasort(
			$enabled,
			static fn( SourceModel $a, SourceModel $b ): int => $a->priority <=> $b->priority
		);
		return $enabled;
	}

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
	 * @return SourceModel[]
	 */
	public function get_by_slug( string $slug, string $item_type = 'plugin' ): array {
		return array_filter(
			$this->get_enabled_sorted(),
			static function ( SourceModel $source ) use ( $slug, $item_type ): bool {
				if ( empty( $source->slug ) ) {
					return $source->item_type === $item_type;
				}
				return $source->slug === $slug && $source->item_type === $item_type;
			}
		);
	}

	public function add( SourceModel $source ): bool {
		$errors = $source->validate();
		if ( ! empty( $errors ) ) {
			Logger::error( '添加源失败：验证错误', [ 'errors' => $errors ] );
			return false;
		}

		if ( empty( $source->id ) ) {
			$source->id = 'source_' . wp_generate_uuid4();
		}

		$result = $this->settings->add_source( $source->to_array() );
		if ( $result ) {
			$this->source_models[ $source->id ] = $source;
			Logger::info( '添加源成功', [ 'id' => $source->id, 'name' => $source->name ] );
		}

		return $result;
	}

	public function update( SourceModel $source ): bool {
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

	public function delete( string $id ): bool {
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

	public function toggle( string $id, bool $enabled ): bool {
		$result = $this->settings->toggle_source( $id, $enabled );
		if ( $result && isset( $this->source_models[ $id ] ) ) {
			$this->source_models[ $id ]->enabled = $enabled;
			Logger::info( $enabled ? '启用源' : '禁用源', [ 'id' => $id ] );
		}
		return $result;
	}

	public function get_stats(): array {
		$all     = $this->get_all();
		$enabled = $this->get_enabled();
		$by_type = [];
		foreach ( $all as $source ) {
			$by_type[ $source->type ] = ( $by_type[ $source->type ] ?? 0 ) + 1;
		}

		return [
			'total'   => count( $all ),
			'enabled' => count( $enabled ),
			'by_type' => $by_type,
		];
	}

	public function clear_cache(): void {
		$this->source_models = [];
		$this->settings->clear_cache();
	}
}
