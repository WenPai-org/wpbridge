<?php
/**
 * 健康检查器
 *
 * @package WPBridge
 */

namespace WPBridge\Cache;

use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\Handlers\HealthStatus;
use WPBridge\Core\Logger;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 健康检查器类
 */
class HealthChecker {

	/**
	 * 缓存管理器
	 *
	 * @var CacheManager
	 */
	private CacheManager $cache;

	/**
	 * 健康状态缓存 TTL（1 小时）
	 *
	 * @var int
	 */
	const HEALTH_CACHE_TTL = 3600;

	/**
	 * 失败源冷却时间（30 分钟）
	 *
	 * @var int
	 */
	const FAILED_COOLDOWN = 1800;

	/**
	 * 健康状态子代次版本号选项名
	 *
	 * @var string
	 */
	const HEALTH_GEN_OPTION = 'wpbridge_health_cache_gen';

	/**
	 * 对象缓存内的健康状态子代次键名
	 *
	 * @var string
	 */
	const HEALTH_GEN_CACHE_KEY = 'health_cache_gen';

	/**
	 * 构造函数
	 */
	public function __construct() {
		$this->cache = new CacheManager();
	}

	/**
	 * 获取健康缓存子代次版本号（>= 1）
	 *
	 * @return int
	 */
	public static function get_health_generation(): int {
		if ( wp_using_ext_object_cache() ) {
			$cached = wp_cache_get( self::HEALTH_GEN_CACHE_KEY, CacheManager::CACHE_GROUP );
			if ( false !== $cached && is_numeric( $cached ) && (int) $cached >= 1 ) {
				return (int) $cached;
			}
		}

		$gen = function_exists( 'get_option' ) ? (int) get_option( self::HEALTH_GEN_OPTION, 1 ) : 1;
		if ( $gen < 1 ) {
			$gen = 1;
		}

		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( self::HEALTH_GEN_CACHE_KEY, $gen, CacheManager::CACHE_GROUP, 0 );
		}

		return $gen;
	}

	/**
	 * 递增健康缓存子代次版本号，使 clear_all() 在 Redis / Memcached 下 O(1) 失效全部健康与冷却状态
	 *
	 * @return int
	 */
	public static function bump_health_generation(): int {
		$next = self::get_health_generation() + 1;

		if ( function_exists( 'update_option' ) ) {
			update_option( self::HEALTH_GEN_OPTION, $next, false );
		}

		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( self::HEALTH_GEN_CACHE_KEY, $next, CacheManager::CACHE_GROUP, 0 );
		}

		return $next;
	}

	/**
	 * 构造带健康代次的健康状态键名
	 *
	 * @param string $source_id 源 ID
	 * @return string
	 */
	private function health_cache_key( string $source_id ): string {
		return 'health_h' . self::get_health_generation() . '_' . $source_id;
	}

	/**
	 * 构造带健康代次的冷却状态键名
	 *
	 * @param string $source_id 源 ID
	 * @return string
	 */
	private function cooldown_cache_key( string $source_id ): string {
		return 'cooldown_h' . self::get_health_generation() . '_' . $source_id;
	}

	/**
	 * 检查源健康状态
	 *
	 * @param SourceModel $source 源模型
	 * @param bool        $force  是否强制检查
	 * @return HealthStatus
	 */
	public function check( SourceModel $source, bool $force = false ): HealthStatus {
		$cache_key = $this->health_cache_key( $source->id );

		// 检查缓存
		if ( ! $force ) {
			$cached = $this->cache->get( $cache_key );
			if ( false !== $cached && $cached instanceof HealthStatus ) {
				return $cached;
			}
		}

		// 检查是否在冷却期
		if ( ! $force && $this->is_in_cooldown( $source->id ) ) {
			return HealthStatus::failed( __( '源在冷却期内', 'wpbridge' ) );
		}

		// 执行健康检查
		$handler = $source->get_handler();

		if ( null === $handler ) {
			$status = HealthStatus::failed( __( '无法获取处理器', 'wpbridge' ) );
		} else {
			$status = $handler->test_connection();
		}

		// 缓存结果
		$ttl = $status->is_healthy() ? self::HEALTH_CACHE_TTL : self::FAILED_COOLDOWN;
		$this->cache->set( $cache_key, $status, $ttl );

		// 如果失败，设置冷却
		if ( ! $status->is_available() ) {
			$this->set_cooldown( $source->id, $status->error );
		}

		Logger::debug(
			'健康检查完成',
			[
				'source' => $source->id,
				'status' => $status->status,
				'time'   => $status->response_time,
			]
		);

		return $status;
	}

	/**
	 * 批量检查源健康状态
	 *
	 * @param SourceModel[] $sources 源列表
	 * @return array<string, HealthStatus>
	 */
	public function check_all( array $sources ): array {
		$results = [];

		foreach ( $sources as $source ) {
			$results[ $source->id ] = $this->check( $source );
		}

		return $results;
	}

	/**
	 * 获取源健康状态（仅从缓存）
	 *
	 * @param string $source_id 源 ID
	 * @return HealthStatus|null
	 */
	public function get_status( string $source_id ): ?HealthStatus {
		$cached = $this->cache->get( $this->health_cache_key( $source_id ) );

		if ( false !== $cached && $cached instanceof HealthStatus ) {
			return $cached;
		}

		return null;
	}

	/**
	 * 检查源是否在冷却期
	 *
	 * @param string $source_id 源 ID
	 * @return bool
	 */
	public function is_in_cooldown( string $source_id ): bool {
		$cooldown = $this->cache->get( $this->cooldown_cache_key( $source_id ) );
		return false !== $cooldown;
	}

	/**
	 * 设置源冷却（熔断）
	 *
	 * @param string $source_id 源 ID
	 * @param string $reason    触发熔断的错误原因
	 */
	public function set_cooldown( string $source_id, string $reason = '' ): void {
		$this->cache->set( $this->cooldown_cache_key( $source_id ), time(), self::FAILED_COOLDOWN );

		$existing = $this->get_status( $source_id );
		if ( null === $existing || $existing->is_available() ) {
			$failed = HealthStatus::failed( '' !== $reason ? $reason : __( '源请求失败，进入冷却期', 'wpbridge' ) );
			$this->cache->set( $this->health_cache_key( $source_id ), $failed, self::FAILED_COOLDOWN );
		}

		Logger::info(
			'源进入冷却期',
			[
				'source'   => $source_id,
				'duration' => self::FAILED_COOLDOWN,
				'reason'   => $reason,
			]
		);
	}

	/**
	 * 清除源冷却
	 *
	 * @param string $source_id 源 ID
	 */
	public function clear_cooldown( string $source_id ): void {
		$this->cache->delete( $this->cooldown_cache_key( $source_id ) );
		$this->cache->delete( $this->health_cache_key( $source_id ) );
	}

	/**
	 * 清除所有健康状态缓存（对象缓存环境下递增子代次 O(1) 失效，非对象缓存下保留 SQL 清理）
	 */
	public function clear_all(): void {
		self::bump_health_generation();

		if ( wp_using_ext_object_cache() ) {
			return;
		}

		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) ) {
			foreach ( [ 'health_', 'cooldown_' ] as $segment ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
						$wpdb->esc_like( '_transient_wpbridge_' ) . '%' . $wpdb->esc_like( '_' . $segment ) . '%',
						$wpdb->esc_like( '_transient_wpbridge_' . $segment ) . '%'
					)
				);
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
						$wpdb->esc_like( '_transient_timeout_wpbridge_' ) . '%' . $wpdb->esc_like( '_' . $segment ) . '%',
						$wpdb->esc_like( '_transient_timeout_wpbridge_' . $segment ) . '%'
					)
				);
			}
		}
	}
}
