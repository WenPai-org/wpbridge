<?php
/**
 * WP-CLI 命令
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

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 管理 WPBridge 更新源和缓存
 *
 * ## EXAMPLES
 *
 *     # 列出所有更新源
 *     $ wp bridge source list
 *
 *     # 添加更新源
 *     $ wp bridge source add https://example.com/updates.json --name="My Source"
 *
 *     # 检查所有源
 *     $ wp bridge check
 *
 *     # 清除缓存
 *     $ wp bridge cache clear
 */
require_once __DIR__ . '/BridgeCommandOpsTrait.php';

class BridgeCommand {
	use BridgeCommandOpsTrait;


	/**
	 * 设置实例
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * 源管理器
	 *
	 * @var SourceManager
	 */
	private SourceManager $source_manager;

	/**
	 * 构造函数
	 */
	public function __construct() {
		$this->settings       = new Settings();
		$this->source_manager = new SourceManager( $this->settings );
	}

	/**
	 * Show or retry durable Hub-Spoke compensation records.
	 *
	 * [--process]
	 * : Retry due remote revocations before printing status.
	 *
	 * @subcommand hub-reconcile
	 */
	public function hub_reconcile( $args, $assoc_args ): void {
		unset( $args );
		$store = new HubSpokeStore();
		if ( Utils\get_flag_value( $assoc_args, 'process', false ) ) {
			WP_CLI::log( wp_json_encode( $store->process_reconciles() ) );
		}
		WP_CLI::log( wp_json_encode( $store->reconcile_statuses() ) );
	}

	/**
	 * 列出所有更新源
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : 输出格式
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * [--enabled]
	 * : 只显示启用的源
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge source list
	 *     $ wp bridge source list --format=json
	 *     $ wp bridge source list --enabled
	 *
	 * @subcommand source list
	 */
	public function source_list( $args, $assoc_args ) {
		$enabled_only = Utils\get_flag_value( $assoc_args, 'enabled', false );

		$sources = $enabled_only
			? $this->source_manager->get_enabled()
			: $this->source_manager->get_all();

		if ( empty( $sources ) ) {
			WP_CLI::warning( '没有更新源' );
			return;
		}

		$items = [];
		foreach ( $sources as $source ) {
			$items[] = [
				'id'       => $source->id,
				'name'     => $source->name,
				'type'     => $source->type,
				'api_url'  => $source->api_url,
				'slug'     => $source->slug ?: '(all)',
				'enabled'  => $source->enabled ? 'yes' : 'no',
				'priority' => $source->priority,
				'preset'   => $source->is_preset ? 'yes' : 'no',
			];
		}

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		Utils\format_items(
			$format,
			$items,
			[
				'id',
				'name',
				'type',
				'api_url',
				'slug',
				'enabled',
				'priority',
				'preset',
			]
		);
	}

	/**
	 * 添加更新源
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : 更新源 URL
	 *
	 * [--name=<name>]
	 * : 源名称
	 *
	 * [--type=<type>]
	 * : 源类型
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - github
	 *   - gitlab
	 *   - gitee
	 *   - arkpress
	 *   - aspirecloud
	 * ---
	 *
	 * [--slug=<slug>]
	 * : 插件/主题 slug
	 *
	 * [--item-type=<item_type>]
	 * : 项目类型
	 * ---
	 * default: plugin
	 * options:
	 *   - plugin
	 *   - theme
	 * ---
	 *
	 * [--priority=<priority>]
	 * : 优先级 (0-100)
	 * ---
	 * default: 50
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge source add https://example.com/updates.json --name="My Plugin"
	 *     $ wp bridge source add github.com/user/repo --type=github --name="GitHub Plugin"
	 *
	 * @subcommand source add
	 */
	public function source_add( $args, $assoc_args ) {
		$url = $args[0];

		$source            = new SourceModel();
		$source->api_url   = $url;
		$source->name      = Utils\get_flag_value( $assoc_args, 'name', '' );
		$source->type      = Utils\get_flag_value( $assoc_args, 'type', SourceType::JSON );
		$source->slug      = Utils\get_flag_value( $assoc_args, 'slug', '' );
		$source->item_type = Utils\get_flag_value( $assoc_args, 'item-type', 'plugin' );
		$source->priority  = (int) Utils\get_flag_value( $assoc_args, 'priority', 50 );
		$source->enabled   = true;

		// 自动检测类型
		if ( empty( $assoc_args['type'] ) ) {
			$source->type = $this->detect_source_type( $url );
		}

		// 自动生成名称
		if ( empty( $source->name ) ) {
			$source->name = $this->generate_source_name( $url, $source->type );
		}

		// 验证
		$errors = $source->validate();
		if ( ! empty( $errors ) ) {
			WP_CLI::error( implode( "\n", $errors ) );
		}

		if ( $this->source_manager->add( $source ) ) {
			WP_CLI::success( sprintf( '已添加更新源: %s', $source->name ) );
		} else {
			WP_CLI::error( '添加失败' );
		}
	}

	/**
	 * 删除更新源
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : 源 ID
	 *
	 * [--yes]
	 * : 跳过确认
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge source remove source_abc123
	 *
	 * @subcommand source remove
	 */
	public function source_remove( $args, $assoc_args ) {
		$source_id = $args[0];

		$source = $this->source_manager->get( $source_id );

		if ( null === $source ) {
			WP_CLI::error( '源不存在' );
		}

		if ( $source->is_preset ) {
			WP_CLI::error( '不能删除预置源' );
		}

		WP_CLI::confirm( sprintf( '确定要删除 "%s" 吗?', $source->name ), $assoc_args );

		if ( $this->source_manager->delete( $source_id ) ) {
			WP_CLI::success( '已删除' );
		} else {
			WP_CLI::error( '删除失败' );
		}
	}

	/**
	 * 启用更新源
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : 源 ID
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge source enable source_abc123
	 *
	 * @subcommand source enable
	 */
	public function source_enable( $args, $assoc_args ) {
		$source_id = $args[0];

		if ( $this->source_manager->toggle( $source_id, true ) ) {
			WP_CLI::success( '已启用' );
		} else {
			WP_CLI::error( '操作失败' );
		}
	}

	/**
	 * 禁用更新源
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : 源 ID
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge source disable source_abc123
	 *
	 * @subcommand source disable
	 */
	public function source_disable( $args, $assoc_args ) {
		$source_id = $args[0];

		if ( $this->source_manager->toggle( $source_id, false ) ) {
			WP_CLI::success( '已禁用' );
		} else {
			WP_CLI::error( '操作失败' );
		}
	}

	/**
	 * 检查所有更新源
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : 输出格式
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bridge check
	 *
	 * @subcommand check
	 */
	public function check( $args, $assoc_args ) {
		$sources = $this->source_manager->get_enabled_sorted();

		if ( empty( $sources ) ) {
			WP_CLI::warning( '没有启用的更新源' );
			return;
		}

		$checker = new HealthChecker();
		$results = [];

		foreach ( $sources as $source ) {
			WP_CLI::log( sprintf( '检查 %s...', $source->name ) );

			$status = $checker->check( $source, true );

			$results[] = [
				'id'            => $source->id,
				'name'          => $source->name,
				'status'        => $status->status,
				'response_time' => $status->response_time . 'ms',
				'error'         => $status->error ?: '-',
			];
		}

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		WP_CLI::log( '' );
		Utils\format_items(
			$format,
			$results,
			[
				'id',
				'name',
				'status',
				'response_time',
				'error',
			]
		);

		// 统计
		$healthy = count( array_filter( $results, fn( $r ) => $r['status'] === 'healthy' ) );
		$total   = count( $results );

		WP_CLI::log( '' );
		WP_CLI::log( sprintf( '健康: %d/%d', $healthy, $total ) );
	}

}
