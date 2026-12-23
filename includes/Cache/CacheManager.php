<?php
/**
 * 缓存管理器
 *
 * @package WPBridge
 */

namespace WPBridge\Cache;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 缓存管理器类
 */
class CacheManager {

	/**
	 * 缓存组名
	 *
	 * @var string
	 */
	const CACHE_GROUP = 'wpbridge';

	/**
	 * 缓存代次版本号选项名（持久化于选项表，autoload=false）
	 *
	 * @var string
	 */
	const CACHE_GEN_OPTION = 'wpbridge_cache_gen';

	/**
	 * 对象缓存内的代次版本号键名
	 *
	 * @var string
	 */
	const CACHE_GEN_CACHE_KEY = 'cache_gen';

	/**
	 * 默认 TTL（12 小时）
	 *
	 * @var int
	 */
	const DEFAULT_TTL = 43200;

	/**
	 * 读取当前缓存代次版本号（>= 1）
	 *
	 * @return int
	 */
	public static function get_generation(): int {
		if ( wp_using_ext_object_cache() ) {
			$cached = wp_cache_get( self::CACHE_GEN_CACHE_KEY, self::CACHE_GROUP );
			if ( false !== $cached && is_numeric( $cached ) && (int) $cached >= 1 ) {
				return (int) $cached;
			}
		}

		$gen = function_exists( 'get_option' ) ? (int) get_option( self::CACHE_GEN_OPTION, 1 ) : 1;
		if ( $gen < 1 ) {
			$gen = 1;
		}

		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( self::CACHE_GEN_CACHE_KEY, $gen, self::CACHE_GROUP, 0 );
		}

		return $gen;
	}

	/**
	 * 递增缓存代次版本号，使 Redis / Memcached 持久对象缓存实现 O(1) 瞬时全量失效
	 *
	 * @return int 递增后的新代次版本号
	 */
	public static function bump_generation(): int {
		$next = self::get_generation() + 1;

		if ( function_exists( 'update_option' ) ) {
			update_option( self::CACHE_GEN_OPTION, $next, false );
		}

		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( self::CACHE_GEN_CACHE_KEY, $next, self::CACHE_GROUP, 0 );
		}

		return $next;
	}

	/**
	 * 构造嵌入代次版本号的对象缓存键名
	 *
	 * @param string $key 业务缓存键
	 * @return string
	 */
	public function build_object_cache_key( string $key ): string {
		return 'g' . self::get_generation() . ':' . $key;
	}

	/**
	 * 构造嵌入代次版本号的 transient 键名
	 *
	 * @param string $key 业务缓存键
	 * @return string
	 */
	public function build_transient_key( string $key ): string {
		return 'wpbridge_g' . self::get_generation() . '_' . $key;
	}

	/**
	 * 获取缓存
	 *
	 * @param string $key 缓存键
	 * @return mixed|false
	 */
	public function get( string $key ) {
		// 优先使用带代次版本号的对象缓存
		if ( wp_using_ext_object_cache() ) {
			$value = wp_cache_get( $this->build_object_cache_key( $key ), self::CACHE_GROUP );
			if ( false !== $value ) {
				return $value;
			}
		}

		// 降级到嵌入代次版本号的 transient
		return get_transient( $this->build_transient_key( $key ) );
	}

	/**
	 * 设置缓存
	 *
	 * @param string $key   缓存键
	 * @param mixed  $value 缓存值
	 * @param int    $ttl   过期时间（秒）
	 * @return bool
	 */
	public function set( string $key, $value, int $ttl = self::DEFAULT_TTL ): bool {
		// 使用带代次版本号的对象缓存
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $this->build_object_cache_key( $key ), $value, self::CACHE_GROUP, $ttl );
		}

		// 同时存储到嵌入代次版本号的 transient
		return set_transient( $this->build_transient_key( $key ), $value, $ttl );
	}

	/**
	 * 删除缓存
	 *
	 * @param string $key 缓存键
	 * @return bool
	 */
	public function delete( string $key ): bool {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $this->build_object_cache_key( $key ), self::CACHE_GROUP );
		}

		return delete_transient( $this->build_transient_key( $key ) );
	}

	/**
	 * 获取带过期缓存兜底的值
	 *
	 * @param string   $key      缓存键
	 * @param callable $callback 获取新值的回调
	 * @param int      $ttl      正常 TTL
	 * @param int      $stale_ttl 过期缓存可用时间
	 * @return mixed
	 */
	public function get_with_fallback( string $key, callable $callback, int $ttl = self::DEFAULT_TTL, int $stale_ttl = 604800 ) {
		// 尝试获取正常缓存
		$value = $this->get( $key );

		if ( false !== $value ) {
			return $value;
		}

		// 尝试获取新值
		try {
			$new_value = $callback();

			if ( null !== $new_value && false !== $new_value ) {
				$this->set( $key, $new_value, $ttl );

				// 同时存储一份过期缓存备份
				$this->set( $key . '_stale', $new_value, $stale_ttl );

				return $new_value;
			}
		} catch ( \Exception $e ) {
			// 获取新值失败，尝试使用过期缓存
		}

		// 尝试使用过期缓存
		$stale_value = $this->get( $key . '_stale' );

		if ( false !== $stale_value ) {
			return $stale_value;
		}

		return false;
	}

	/**
	 * 清除所有缓存（对象缓存环境下 O(1) 递增代次版本号瞬时失效，非对象缓存下保留 SQL 清理）
	 */
	public function flush(): void {
		$next_gen = self::bump_generation();

		if ( wp_using_ext_object_cache() ) {
			if ( function_exists( 'wp_cache_flush_group' ) && ( ! function_exists( 'wp_cache_supports' ) || wp_cache_supports( 'flush_group' ) ) ) {
				call_user_func( 'wp_cache_flush_group', self::CACHE_GROUP );
			}
			wp_cache_set( self::CACHE_GEN_CACHE_KEY, $next_gen, self::CACHE_GROUP, 0 );
			return;
		}

		global $wpdb;

		if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_wpbridge_' ) . '%'
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_timeout_wpbridge_' ) . '%'
				)
			);
		}
	}

	/**
	 * 获取缓存统计
	 *
	 * @return array
	 */
	public function get_stats(): array {
		global $wpdb;

		$gen   = self::get_generation();
		$count = 0;

		if ( ! wp_using_ext_object_cache() && isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'esc_like' ) ) {
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_wpbridge_g' . $gen . '_' ) . '%'
				)
			);
		}

		return [
			'transient_count'   => $count,
			'cache_generation'  => $gen,
			'object_cache'      => wp_using_ext_object_cache(),
			'object_cache_type' => $this->get_object_cache_type(),
		];
	}

	/**
	 * 获取对象缓存类型
	 *
	 * @return string
	 */
	private function get_object_cache_type(): string {
		if ( ! wp_using_ext_object_cache() ) {
			return 'none';
		}

		global $wp_object_cache;

		if ( isset( $wp_object_cache->redis ) || class_exists( 'Redis' ) ) {
			return 'redis';
		}

		if ( isset( $wp_object_cache->mc ) || class_exists( 'Memcached' ) ) {
			return 'memcached';
		}

		return 'unknown';
	}
}
