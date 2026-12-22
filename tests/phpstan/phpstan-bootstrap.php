<?php
/**
 * PHPStan-only constants normally defined by the plugin bootstrap.
 */

define( 'WPBRIDGE_PATH', dirname( __DIR__, 2 ) . '/' );
define( 'WPBRIDGE_URL', 'https://example.test/wp-content/plugins/wpbridge/' );
define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );
define( 'WPBRIDGE_VERSION', '1.0.0' );


if ( ! function_exists( 'wp_register_ability_category' ) ) {
	/**
	 * @param string               $slug Category slug.
	 * @param array<string, mixed> $args Category args.
	 * @return mixed
	 */
	function wp_register_ability_category( string $slug, array $args = [] ) {
		unset( $slug, $args );
		return true;
	}
}
if ( ! function_exists( 'wp_has_ability_category' ) ) {
	function wp_has_ability_category( string $slug ): bool {
		unset( $slug );
		return false;
	}
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	/**
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $args Ability args.
	 * @return mixed
	 */
	function wp_register_ability( string $name, array $args = [] ) {
		unset( $name, $args );
		return true;
	}
}
if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( string $name ): bool {
		unset( $name );
		return false;
	}
}
