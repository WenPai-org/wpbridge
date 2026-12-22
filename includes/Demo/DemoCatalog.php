<?php
/**
 * Synthetic Chinese-station demo presets for WPBridge (DEMO-STD-2026-21).
 *
 * Strictly zero PII, zero real tokens/keys, and zero external HTTP requests.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Demo;

use WPBridge\Core\MultisiteStore;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Synthetic state presets for `wp wpbridge demo`.
 */
final class DemoCatalog {

	/**
	 * Supported demo state identifiers.
	 *
	 * @return string[]
	 */
	public static function states(): array {
		return [ 'empty', 'demo', 'error', 'multisite' ];
	}

	/**
	 * Build synthetic preset payload for a state.
	 *
	 * @return array<string, mixed>
	 */
	public static function preset( string $state ): array {
		$base = MultisiteStore::defaults();
		$now  = gmdate( 'Y-m-d H:i:s' );

		$core_source = [
			'id'         => 'wenpai-open',
			'name'       => '文派开源更新源',
			'type'       => 'json',
			'api_url'    => 'https://updates.wenpai.net/api/v1/plugins/{slug}/info',
			'slug'       => '',
			'item_type'  => 'plugin',
			'auth_token' => '',
			'enabled'    => true,
			'priority'   => 10,
			'is_preset'  => true,
			'metadata'   => [],
		];

		if ( 'empty' === $state ) {
			return [
				'settings' => $base,
				'sources'  => [ $core_source ],
				'locks'    => [],
				'logs'     => [],
				'health'   => [],
				'network'  => null,
			];
		}

		if ( 'error' === $state ) {
			return [
				'settings' => array_merge(
					$base,
					[
						'request_timeout' => 8,
						'debug_mode'      => true,
					]
				),
				'sources'  => [ $core_source ],
				'locks'    => [],
				'logs'     => [
					[
						'time'    => $now,
						'level'   => 'ERROR',
						'message' => '演示故障：上游更新源连接超时（HTTP 504），已触发主备自动保护。',
					],
				],
				'health'   => [
					'wenpai-open' => [
						'status'     => 'failed',
						'checked_at' => time(),
						'latency_ms' => 8000,
						'message'    => 'Gateway Timeout (Demo)',
					],
				],
				'network'  => null,
			];
		}

		$healthy_settings = array_merge(
			$base,
			[
				'signature_verification' => true,
				'backup_enabled'         => true,
				'fallback_enabled'       => true,
				'cache_ttl'              => 21600,
				'request_timeout'        => 12,
				'vendors'                => [
					'weixiaoduo-mall' => [
						'name'          => '薇晓朵商城',
						'type'          => 'wc_am',
						'auth_mode'     => 'wc_am',
						'api_url'       => 'https://mall.weixiaoduo.com',
						'email'         => 'demo-team@example.invalid',
						'enabled'       => true,
						'is_preset'     => true,
						'product_count' => 4,
					],
				],
			]
		);

		$locks = [
			'plugin:wpfonts/wpfonts.php' => [
				'type'      => 'current',
				'version'   => '1.3.0',
				'locked_at' => $now,
			],
		];

		$logs = [
			[
				'time'    => $now,
				'level'   => 'INFO',
				'message' => '文派开源更新源数字签名校验通过（Ed25519 + SHA-256），共巡检 12 款扩展。',
			],
		];

		$health = [
			'wenpai-open' => [
				'status'     => 'healthy',
				'checked_at' => time(),
				'latency_ms' => 42,
			],
		];

		if ( 'multisite' === $state ) {
			$site_override                    = $healthy_settings;
			$site_override['request_timeout'] = 20;
			return [
				'settings' => $site_override,
				'sources'  => [ $core_source ],
				'locks'    => $locks,
				'logs'     => $logs,
				'health'   => $health,
				'network'  => [
					'enabled'   => true,
					'values'    => [
						'signature_verification' => true,
						'backup_enabled'         => true,
						'fallback_enabled'       => true,
						'cache_ttl'              => 43200,
						'request_timeout'        => 10,
						'debug_mode'             => false,
					],
					'locked'    => [ 'signature_verification', 'backup_enabled' ],
					'hide_menu' => false,
				],
			];
		}

		return [
			'settings' => $healthy_settings,
			'sources'  => [ $core_source ],
			'locks'    => $locks,
			'logs'     => $logs,
			'health'   => $health,
			'network'  => null,
		];
	}
}
