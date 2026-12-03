<?php
/**
 * WP-CLI cache, diagnose, config import/export, and source helper methods.
 *
 * @package WPBridge
 */

namespace WPBridge\CLI;

use WPBridge\Core\Settings;
use WPBridge\Core\Plugin;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;
use WPBridge\Cache\HealthChecker;
use WPBridge\Performance\BackgroundUpdater;
use WPBridge\HubSpoke\HubSpokeStore;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait BridgeCommandOpsTrait {
	/**
	 * 清除缓存
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge cache clear
	 *
	 * @subcommand cache clear
	 */
	public function cache_clear( $args, $assoc_args ) {
		Plugin::clear_all_cache();
		WP_CLI::success( '缓存已清除' );
	}

	/**
	 * 查看缓存状态
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge cache status
	 *
	 * @subcommand cache status
	 */
	public function cache_status( $args, $assoc_args ) {
		$cache = new \WPBridge\Cache\CacheManager();
		$stats = $cache->get_stats();

		WP_CLI::log( sprintf( 'Transient 缓存数: %d', $stats['transient_count'] ) );
		WP_CLI::log( sprintf( '对象缓存: %s', $stats['object_cache'] ? '是' : '否' ) );
		WP_CLI::log( sprintf( '对象缓存类型: %s', $stats['object_cache_type'] ) );

		// 后台更新状态
		$updater = new BackgroundUpdater( $this->settings );
		$status  = $updater->get_status();

		WP_CLI::log( '' );
		WP_CLI::log( '后台更新:' );
		WP_CLI::log( sprintf( '  已调度: %s', $status['scheduled'] ? '是' : '否' ) );
		if ( $status['next_run'] ) {
			WP_CLI::log( sprintf( '  下次运行: %s (%s)', $status['next_run'], $status['next_run_human'] ) );
		}
	}

	/**
	 * 生成诊断报告
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : 输出格式
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge diagnose
	 *
	 * @subcommand diagnose
	 */
	public function diagnose( $args, $assoc_args ) {
		$format = Utils\get_flag_value( $assoc_args, 'format', 'text' );

		$report = [
			'wpbridge_version'  => WPBRIDGE_VERSION,
			'wordpress_version' => get_bloginfo( 'version' ),
			'php_version'       => PHP_VERSION,
			'sources'           => $this->source_manager->get_stats(),
			'settings'          => $this->settings->get_all(),
		];

		if ( $format === 'json' ) {
			WP_CLI::log( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
		} else {
			WP_CLI::log( '=== WPBridge 诊断报告 ===' );
			WP_CLI::log( '' );
			WP_CLI::log( sprintf( 'WPBridge 版本: %s', $report['wpbridge_version'] ) );
			WP_CLI::log( sprintf( 'WordPress 版本: %s', $report['wordpress_version'] ) );
			WP_CLI::log( sprintf( 'PHP 版本: %s', $report['php_version'] ) );
			WP_CLI::log( '' );
			WP_CLI::log( '更新源统计:' );
			WP_CLI::log( sprintf( '  总数: %d', $report['sources']['total'] ) );
			WP_CLI::log( sprintf( '  已启用: %d', $report['sources']['enabled'] ) );
			WP_CLI::log( '' );
			WP_CLI::log( '设置:' );
			WP_CLI::log( sprintf( '  调试模式: %s', $report['settings']['debug_mode'] ? '是' : '否' ) );
			WP_CLI::log( sprintf( '  缓存时间: %d 秒', $report['settings']['cache_ttl'] ) );
			WP_CLI::log( sprintf( '  请求超时: %d 秒', $report['settings']['request_timeout'] ) );
		}
	}

	/**
	 * 导出配置
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : 导出文件路径
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge config export
	 *     $ wp bridge config export /path/to/config.json
	 *
	 * @subcommand config export
	 */
	public function config_export( $args, $assoc_args ) {
		$sources  = $this->source_manager->get_all();
		$settings = $this->settings->get_all();

		$export = [
			'version'  => WPBRIDGE_VERSION,
			'exported' => current_time( 'mysql' ),
			'sources'  => array_map( fn( $s ) => $s->to_array(), $sources ),
			'settings' => $settings,
		];

		// 移除敏感信息
		foreach ( $export['sources'] as &$source ) {
			$source['auth_token'] = '';
		}

		$json = wp_json_encode( $export, JSON_PRETTY_PRINT );

		if ( ! empty( $args[0] ) ) {
			$file_path = $args[0];
			// 验证路径是否可写
			$dir = dirname( $file_path );
			if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
				WP_CLI::error( '目标目录不存在或不可写' );
			}
			// 使用 WordPress 文件系统 API
			global $wp_filesystem;
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();
			if ( $wp_filesystem->put_contents( $file_path, $json, FS_CHMOD_FILE ) ) {
				WP_CLI::success( sprintf( '已导出到 %s', $file_path ) );
			} else {
				WP_CLI::error( '写入文件失败' );
			}
		} else {
			WP_CLI::log( $json );
		}
	}

	/**
	 * 导入配置
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : 配置文件路径
	 *
	 * [--yes]
	 * : 跳过确认
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge config import /path/to/config.json
	 *
	 * @subcommand config import
	 */
	public function config_import( $args, $assoc_args ) {
		$file = $args[0];

		if ( ! file_exists( $file ) ) {
			WP_CLI::error( '文件不存在' );
		}

		// 使用 WordPress 文件系统 API
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		$json = $wp_filesystem->get_contents( $file );

		if ( false === $json ) {
			WP_CLI::error( '读取文件失败' );
		}

		$data = json_decode( $json, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			WP_CLI::error( 'JSON 解析失败: ' . json_last_error_msg() );
		}

		WP_CLI::confirm( '这将覆盖现有配置，确定继续吗?', $assoc_args );

		// 导入设置
		if ( ! empty( $data['settings'] ) ) {
			$this->settings->update( $data['settings'] );
			WP_CLI::log( '已导入设置' );
		}

		// 导入源
		if ( ! empty( $data['sources'] ) ) {
			$count = 0;
			foreach ( $data['sources'] as $source_data ) {
				// 跳过预置源
				if ( ! empty( $source_data['is_preset'] ) ) {
					continue;
				}

				$source     = SourceModel::from_array( $source_data );
				$source->id = ''; // 生成新 ID

				if ( $this->source_manager->add( $source ) ) {
					++$count;
				}
			}
			WP_CLI::log( sprintf( '已导入 %d 个更新源', $count ) );
		}

		WP_CLI::success( '导入完成' );
	}

	/**
	 * 检测源类型
	 *
	 * @param string $url URL
	 * @return string
	 */
	private function detect_source_type( string $url ): string {
		if ( strpos( $url, 'github.com' ) !== false || strpos( $url, 'github/' ) !== false ) {
			return SourceType::GITHUB;
		}

		if ( strpos( $url, 'gitlab.com' ) !== false || strpos( $url, 'gitlab/' ) !== false ) {
			return SourceType::GITLAB;
		}

		if ( strpos( $url, 'gitee.com' ) !== false || strpos( $url, 'gitee/' ) !== false ) {
			return SourceType::GITEE;
		}

		return SourceType::JSON;
	}

	/**
	 * 生成源名称
	 *
	 * @param string $url  URL
	 * @param string $type 类型
	 * @return string
	 */
	private function generate_source_name( string $url, string $type ): string {
		$parsed = wp_parse_url( $url );
		$host   = $parsed['host'] ?? '';
		$path   = $parsed['path'] ?? '';

		if ( in_array( $type, [ SourceType::GITHUB, SourceType::GITLAB, SourceType::GITEE ], true ) ) {
			// 提取 owner/repo
			$path = trim( $path, '/' );
			$path = preg_replace( '#\.git$#', '', $path );
			return $path ?: $host;
		}

		return $host ?: $url;
	}
}
