<?php
/**
 * WP-CLI command `wp wpbridge demo <seed|reset|status>` (DEMO-STD-2026-21).
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\Demo;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WPBRIDGE_TESTING' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Manage synthetic demo fixtures for WPBridge (`empty|demo|error|multisite`).
 */
final class DemoCliCommand {

	/**
	 * Seed synthetic demo fixtures.
	 *
	 * ## OPTIONS
	 *
	 * [--state=<state>]
	 * : Target state (`empty`, `demo`, `error`, `multisite`). Default `demo`.
	 *
	 * [--allow-prod]
	 * : Explicitly permit seeding in a `production` environment.
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Associative flags.
	 */
	public function seed( array $args, array $assoc_args ): void {
		unset( $args );
		$state      = isset( $assoc_args['state'] ) ? (string) $assoc_args['state'] : 'demo';
		$allow_prod = ! empty( $assoc_args['allow-prod'] );
		$res        = DemoFixtures::seed( $state, $allow_prod );
		if ( empty( $res['ok'] ) ) {
			\WP_CLI::error( isset( $res['message'] ) ? (string) $res['message'] : '演示数据注入失败。' );
			return;
		}
		\WP_CLI::success( (string) $res['message'] );
	}

	/**
	 * Reset synthetic demo fixtures and restore pre-demo snapshot.
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Associative flags.
	 */
	public function reset( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$res = DemoFixtures::reset();
		\WP_CLI::success( (string) $res['message'] );
	}

	/**
	 * Print current demo fixture status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (`json` or `table`). Default `json`.
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Associative flags.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$status = DemoFixtures::status();
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'json';
		if ( 'table' === $format && function_exists( '\WP_CLI\Utils\format_items' ) ) {
			\WP_CLI\Utils\format_items( 'table', [ $status ], [ 'active', 'state', 'seeded_at', 'has_backup', 'environment' ] );
			return;
		}
		\WP_CLI::log( (string) wp_json_encode( $status ) );
	}
}
