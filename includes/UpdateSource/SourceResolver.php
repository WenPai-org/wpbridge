<?php
/**
 * 更新源解析器
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

use WPBridge\Core\DefaultsManager;
use WPBridge\Core\ItemSourceManager;
use WPBridge\Core\SourceRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新源解析器类
 */
class SourceResolver {

	private SourceRegistry $source_registry;
	private ItemSourceManager $item_manager;
	private DefaultsManager $defaults_manager;

	public function __construct() {
		$this->source_registry  = new SourceRegistry();
		$this->item_manager     = new ItemSourceManager( $this->source_registry );
		$this->defaults_manager = new DefaultsManager();
	}

	/**
	 * 解析指定项目的更新源
	 *
	 * @return array{mode:string,sources:SourceModel[],has_wporg:bool}
	 */
	public function resolve( string $item_key, string $slug, string $item_type ): array {
		$config = $this->item_manager->get( $item_key );
		$mode   = $config['mode'] ?? ItemSourceManager::MODE_DEFAULT;

		if ( ItemSourceManager::MODE_DISABLED === $mode ) {
			return [
				'mode'      => $mode,
				'sources'   => [],
				'has_wporg' => false,
			];
		}

		$sources = $this->item_manager->get_effective_sources( $item_key, $this->defaults_manager );
		if ( empty( $sources ) ) {
			return [
				'mode'      => $mode,
				'sources'   => [],
				'has_wporg' => false,
			];
		}

		$has_wporg = false;
		$models    = [];
		foreach ( $sources as $source ) {
			if ( ( $source['type'] ?? '' ) === SourceRegistry::TYPE_WPORG ) {
				$has_wporg = true;
			}

			$model = $this->convert_source( $source, $item_type, $slug, ItemSourceManager::MODE_CUSTOM === $mode );
			if ( null !== $model ) {
				$models[] = $model;
			}
		}

		return [
			'mode'      => $mode,
			'sources'   => $models,
			'has_wporg' => $has_wporg,
		];
	}

	private function convert_source( array $source, string $item_type, string $slug, bool $force_slug ): ?SourceModel {
		$type = $this->map_type( $source );
		if ( null === $type ) {
			return null;
		}

		$source_with_type         = $source;
		$source_with_type['type'] = $type;

		$model = SourceModel::from_registry_entry( $source_with_type, $item_type, $slug, $force_slug );
		if ( null !== $model ) {
			if ( ! empty( $source['artifact_public_keys'] ) && is_array( $source['artifact_public_keys'] ) ) {
				$model->metadata['artifact_public_keys'] = $source['artifact_public_keys'];
			}
			if ( ! empty( $source['signature_required'] ) ) {
				$model->metadata['signature_required'] = true;
			}
		}

		return $model;
	}

	private function map_type( array $source ): ?string {
		$raw_meta      = is_array( $source['metadata'] ?? null ) ? $source['metadata'] : [];
		$explicit_type = (string) ( $raw_meta['source_type'] ?? '' );
		if ( '' !== $explicit_type && SourceType::is_valid( $explicit_type ) ) {
			return $explicit_type;
		}

		$type = (string) ( $source['type'] ?? '' );

		switch ( $type ) {
			case SourceRegistry::TYPE_WPORG:
				return null;
			case SourceRegistry::TYPE_MIRROR:
			case SourceRegistry::TYPE_ARKPRESS:
				return SourceType::ARKPRESS;
			case SourceRegistry::TYPE_ASPIRECLOUD:
				return SourceType::ASPIRECLOUD;
			case SourceRegistry::TYPE_FAIR:
				return SourceType::FAIR;
			case SourceRegistry::TYPE_JSON:
				return SourceType::JSON;
			case SourceRegistry::TYPE_PUC:
				return SourceType::PUC;
			case SourceRegistry::TYPE_ZIP:
				return SourceType::ZIP;
			case SourceRegistry::TYPE_BRIDGE_SERVER:
				return SourceType::BRIDGE_SERVER;
			case SourceRegistry::TYPE_GIT:
				return $this->resolve_git_type( (string) ( $source['api_url'] ?? '' ) );
			case SourceRegistry::TYPE_CUSTOM:
				return $this->guess_custom_type( (string) ( $source['api_url'] ?? '' ) );
			case SourceRegistry::TYPE_VENDOR:
				return SourceType::VENDOR;
			default:
				return SourceType::is_valid( $type ) ? $type : null;
		}
	}

	private function resolve_git_type( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( false !== strpos( $host, 'github.com' ) ) {
			return SourceType::GITHUB;
		}
		if ( false !== strpos( $host, 'gitlab' ) ) {
			return SourceType::GITLAB;
		}
		if ( false !== strpos( $host, 'gitee.com' ) ) {
			return SourceType::GITEE;
		}
		return SourceType::WENPAI_GIT;
	}

	private function guess_custom_type( string $url ): string {
		return preg_match( '/\.zip$/i', $url ) ? SourceType::ZIP : SourceType::JSON;
	}
}
