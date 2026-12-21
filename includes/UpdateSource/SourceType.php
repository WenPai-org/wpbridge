<?php
/**
 * 源类型枚举
 *
 * @package WPBridge
 */

namespace WPBridge\UpdateSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 更新源类型枚举
 */
class SourceType {

	const JSON          = 'json';
	const GITHUB        = 'github';
	const GITLAB        = 'gitlab';
	const GITEE         = 'gitee';
	const WENPAI_GIT    = 'wenpai_git';
	const ZIP           = 'zip';
	const ARKPRESS      = 'arkpress';
	const ASPIRECLOUD   = 'aspirecloud';
	const FAIR          = 'fair';
	const PUC           = 'puc';
	const BRIDGE_SERVER = 'bridge_server';
	const VENDOR        = 'vendor';

	const GIT_TYPES = [
		self::GITHUB,
		self::GITLAB,
		self::GITEE,
		self::WENPAI_GIT,
	];

	const SERVER_TYPES = [
		self::ARKPRESS,
		self::ASPIRECLOUD,
		self::FAIR,
		self::PUC,
		self::BRIDGE_SERVER,
	];

	const ALL_TYPES = [
		self::JSON,
		self::GITHUB,
		self::GITLAB,
		self::GITEE,
		self::WENPAI_GIT,
		self::ZIP,
		self::ARKPRESS,
		self::ASPIRECLOUD,
		self::FAIR,
		self::PUC,
		self::BRIDGE_SERVER,
		self::VENDOR,
	];

	public static function get_labels(): array {
		return [
			self::JSON          => __( 'JSON API', 'wpbridge' ),
			self::GITHUB        => __( 'GitHub', 'wpbridge' ),
			self::GITLAB        => __( 'GitLab', 'wpbridge' ),
			self::GITEE         => __( 'Gitee', 'wpbridge' ),
			self::WENPAI_GIT    => __( '菲码源库', 'wpbridge' ),
			self::ZIP           => __( 'ZIP URL', 'wpbridge' ),
			self::ARKPRESS      => __( 'ArkPress', 'wpbridge' ),
			self::ASPIRECLOUD   => __( 'AspireCloud', 'wpbridge' ),
			self::FAIR          => __( 'FAIR', 'wpbridge' ),
			self::PUC           => __( 'PUC Server', 'wpbridge' ),
			self::BRIDGE_SERVER => __( 'Bridge Server', 'wpbridge' ),
			self::VENDOR        => __( '授权商城', 'wpbridge' ),
		];
	}

	public static function get_label( string $type ): string {
		$labels = self::get_labels();
		return $labels[ $type ] ?? $type;
	}

	public static function is_valid( string $type ): bool {
		return in_array( $type, self::ALL_TYPES, true );
	}

	public static function is_git_type( string $type ): bool {
		return in_array( $type, self::GIT_TYPES, true );
	}

	public static function is_server_type( string $type ): bool {
		return in_array( $type, self::SERVER_TYPES, true );
	}

	public static function get_handler_class( string $type ): ?string {
		$handlers = [
			self::JSON          => 'WPBridge\\UpdateSource\\Handlers\\JsonHandler',
			self::GITHUB        => 'WPBridge\\UpdateSource\\Handlers\\GitHubHandler',
			self::GITLAB        => 'WPBridge\\UpdateSource\\Handlers\\GitLabHandler',
			self::GITEE         => 'WPBridge\\UpdateSource\\Handlers\\GiteeHandler',
			self::WENPAI_GIT    => 'WPBridge\\UpdateSource\\Handlers\\WenPaiGitHandler',
			self::ZIP           => 'WPBridge\\UpdateSource\\Handlers\\ZipHandler',
			self::ARKPRESS      => 'WPBridge\\UpdateSource\\Handlers\\ArkPressHandler',
			self::ASPIRECLOUD   => 'WPBridge\\UpdateSource\\Handlers\\AspireCloudHandler',
			self::FAIR          => 'WPBridge\\UpdateSource\\Handlers\\FairHandler',
			self::PUC           => 'WPBridge\\UpdateSource\\Handlers\\PUCHandler',
			self::BRIDGE_SERVER => 'WPBridge\\UpdateSource\\Handlers\\BridgeServerHandler',
			self::VENDOR        => 'WPBridge\\UpdateSource\\Handlers\\VendorHandler',
		];

		return $handlers[ $type ] ?? null;
	}
}
