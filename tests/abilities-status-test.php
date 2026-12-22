<?php
/**
 * Offline unit tests for WPBridge WP 6.9+ Core Ability (`wpbridge/status`)
 * and EcoServiceGuard (`wpbridge_updates`).
 *
 * Run: php tests/abilities-status-test.php
 *
 * @package WPBridge
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'WENPAI_CORE_UNIT_TEST', true );
define( 'WPBRIDGE_VERSION', '1.4.0' );
define( 'WPBRIDGE_PATH', dirname( __DIR__ ) . '/' );
define( 'WPBRIDGE_URL', 'https://example.test/wp-content/plugins/wpbridge/' );
define( 'WPBRIDGE_BASENAME', 'wpbridge/wpbridge.php' );

$GLOBALS['wpbridge_test_options']    = [];
$GLOBALS['wpbridge_test_actions']    = [];
$GLOBALS['wpbridge_test_filters']    = [];
$GLOBALS['wpbridge_test_categories'] = [];
$GLOBALS['wpbridge_test_abilities']  = [];
$GLOBALS['wpbridge_test_is_admin']   = false;
$GLOBALS['wpbridge_test_api_url']    = null;

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public string $code;
		public string $message;
		/** @var mixed */
		public $data;
		/**
		 * @param string $code Error code.
		 * @param string $message Error message.
		 * @param mixed  $data Error data.
		 */
		public function __construct( string $code = '', string $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code(): string {
			return $this->code;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, $cb, int $prio = 10, int $args = 1 ): bool {
		$GLOBALS['wpbridge_test_actions'][ $hook ][] = [ $cb, $prio, $args ];
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );
		if ( 'wenpai_updater_api_url' === $hook && null !== $GLOBALS['wpbridge_test_api_url'] ) {
			return $GLOBALS['wpbridge_test_api_url'];
		}
		return $value;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['wpbridge_test_options'] ) ? $GLOBALS['wpbridge_test_options'][ $key ] : $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $key, $val, $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['wpbridge_test_options'][ $key ] = $val;
		return true;
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, array $defaults = [] ): array {
		return is_array( $args ) ? array_merge( $defaults, $args ) : $defaults;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $cap ): bool {
		return 'manage_options' === $cap && ! empty( $GLOBALS['wpbridge_test_is_admin'] );
	}
}
if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( string $slug, array $args ): bool {
		$GLOBALS['wpbridge_test_categories'][ $slug ] = $args;
		return true;
	}
}
if ( ! function_exists( 'wp_has_ability_category' ) ) {
	function wp_has_ability_category( string $slug ): bool {
		return isset( $GLOBALS['wpbridge_test_categories'][ $slug ] );
	}
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( string $name, array $args ): bool {
		$GLOBALS['wpbridge_test_abilities'][ $name ] = $args;
		return true;
	}
}
if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( string $name ): bool {
		return isset( $GLOBALS['wpbridge_test_abilities'][ $name ] );
	}
}

require_once WPBRIDGE_PATH . 'includes/Core/Loader.php';
require_once WPBRIDGE_PATH . 'includes/API/Abilities.php';

$failures = 0;
$assert   = static function ( bool $cond, string $label ) use ( &$failures ): void {
	echo ( $cond ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

// 1. Hook registration
\WPBridge\API\Abilities::register_hooks();
$assert( isset( $GLOBALS['wpbridge_test_actions']['wp_abilities_api_categories_init'] ), 'registers wp_abilities_api_categories_init hook' );
$assert( isset( $GLOBALS['wpbridge_test_actions']['wp_abilities_api_init'] ), 'registers wp_abilities_api_init hook' );

// 2. Category and ability registration
\WPBridge\API\Abilities::register_category();
\WPBridge\API\Abilities::register_abilities();
$assert( isset( $GLOBALS['wpbridge_test_categories']['wenpai'] ), 'registers wenpai ability category' );
$assert( isset( $GLOBALS['wpbridge_test_abilities']['wpbridge/status'] ), 'registers wpbridge/status ability' );

$ability = $GLOBALS['wpbridge_test_abilities']['wpbridge/status'];
$assert( 'wenpai' === $ability['category'], 'ability belongs to wenpai category' );
$assert( ! empty( $ability['meta']['annotations']['readonly'] ), 'ability is marked readonly' );
$assert( empty( $ability['meta']['annotations']['destructive'] ), 'ability is non-destructive' );

// 3. Permission callback
$GLOBALS['wpbridge_test_is_admin'] = false;
$assert( false === \WPBridge\API\Abilities::check_permission(), 'denies non-admin caller' );
$GLOBALS['wpbridge_test_is_admin'] = true;
$assert( true === \WPBridge\API\Abilities::check_permission(), 'allows manage_options caller' );

// 4. EcoServiceGuard for wpbridge_updates (Tier 0 required)
$guard = \WPBridge\API\Abilities::eco_service_guard( true );
$assert( null !== $guard, 'instantiates EcoServiceGuard via PluginCore' );
$assert( \WenPai\PluginCore\Registry\EcosystemCatalog::has( 'wpbridge_updates' ), 'wpbridge_updates exists in canonical EcosystemCatalog' );
$assert( true === \WPBridge\API\Abilities::is_eco_service_enabled( 'wpbridge_updates' ), 'wpbridge_updates is enabled by default' );
$disable_res = $guard->set_service_enabled( 'wpbridge_updates', false );
$assert( is_wp_error( $disable_res ) && 'wenpai_tier0_locked' === $disable_res->get_error_code(), 'Tier 0 wpbridge_updates cannot be disabled' );

// 5. Execute status payload & secret scrubbing
$GLOBALS['wpbridge_test_options']['wpbridge_source_registry'] = [
	[
		'source_key' => 'wenpai-open',
		'name'       => '文派开源更新源',
		'type'       => 'json',
		'api_url'    => 'https://user:secret_pass@updates.wenpai.net/api/v1/plugins?token=tok_leak',
		'auth_token' => 'super_secret_token_value',
		'enabled'    => true,
		'priority'   => 10,
	],
	[
		'source_key' => 'disabled-mirror',
		'name'       => 'Disabled Mirror',
		'type'       => 'mirror',
		'api_url'    => 'https://mirror.example.org/api',
		'enabled'    => false,
		'priority'   => 20,
	],
];
$GLOBALS['wpbridge_test_api_url'] = 'https://mirror.updates.wenpai.net/api/v1';

$status = \WPBridge\API\Abilities::execute_status();
$assert( 'wpbridge' === $status['plugin'], 'status reports plugin=wpbridge' );
$assert( '1.4.0' === $status['version'], 'status reports WPBRIDGE_VERSION' );
$assert( 'mirror.updates.wenpai.net' === $status['registry_endpoint_host'], 'status extracts filtered registry host only' );
$assert( 1 === $status['active_source_count'], 'status counts enabled update sources' );
$assert( 2 === $status['total_source_count'], 'status counts total update sources' );
$assert( 'updates.wenpai.net' === $status['active_update_sources'][0]['host'], 'active source exposes host without userinfo or query' );
$assert( true === $status['eco_services']['wpbridge_updates'], 'status reports eco_services.wpbridge_updates=true' );

$serialized = (string) json_encode( $status );
$assert( false === strpos( $serialized, 'super_secret_token_value' ), 'status never leaks auth_token' );
$assert( false === strpos( $serialized, 'secret_pass' ), 'status never leaks URL password' );
$assert( false === strpos( $serialized, 'tok_leak' ), 'status never leaks URL query token' );

exit( $failures > 0 ? 1 : 0 );
