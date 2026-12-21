<?php
/**
 * Site-local bridge/v1 REST route, manage_options auth, rate-limit, health-shape and error-code contracts.
 *
 * WordPress-independent. Verifies v1.4.0 Hub-Spoke wpbridge/v2 purge and site-local bridge/v1 hardening.
 */

declare(strict_types=1);

require __DIR__ . '/rest-contract-bootstrap.php';

use WPBridge\API\RestController;

$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . $message . PHP_EOL;
	if ( ! $condition ) {
		++$failures;
	}
};
$root = dirname( __DIR__ );

// ---------------------------------------------------------------------------
// 1. Architectural purge & bridge/v1 route table + args validation.
// ---------------------------------------------------------------------------
$assert( ! is_dir( $root . '/includes/HubSpoke' ), 'Hub-Spoke distribution server directory is purged in v1.4.0' );
$assert( ! is_file( $root . '/includes/API/ApiKeyManager.php' ), 'ApiKeyManager is purged in v1.4.0' );

$GLOBALS['ct_routes'] = [];
$rest                 = ct_rest_controller( [] );
$rest->register_routes();
$expected_rest = [
	'GET /sources'                                                                  => 'get_sources|check_api_permission',
	'GET /sources/(?P<id>[a-zA-Z0-9_-]+)'                                           => 'get_source|check_api_permission',
	'GET /check/(?P<source_id>[a-zA-Z0-9_-]+)'                                      => 'check_source|check_api_permission',
	'GET /plugins/(?P<slug>[a-z0-9-]+)/info'                                        => 'get_plugin_info|check_api_permission',
	'GET /themes/(?P<slug>[a-z0-9-]+)/info'                                         => 'get_theme_info|check_api_permission',
	'GET /wenpai-git/(?P<repo>[a-zA-Z0-9_-]+/(?!\.{1,2}/)[a-zA-Z0-9_.-]+)/releases' => 'get_wenpai_git_releases|check_api_permission',
	'GET /status'                                                                   => 'get_status|__return_true',
];
ksort( $expected_rest );
$actual_rest = ct_route_table( RestController::NAMESPACE );
$assert( 'bridge/v1' === RestController::NAMESPACE, 'Plugin REST namespace is bridge/v1' );
$assert( $expected_rest === $actual_rest, 'bridge/v1 exposes 6 GET data routes behind check_api_permission plus public GET /status' );

$args = [];
foreach ( $GLOBALS['ct_routes'] as [ , $route, $route_args ] ) {
	foreach ( (array) ( $route_args['args'] ?? [] ) as $arg => $spec ) {
		$args[ $route ][ $arg ] = [ $spec['required'] ?? false, $spec['sanitize_callback'] ?? null ];
		if ( isset( $spec['validate_callback'] ) ) {
			$args[ $route ]['__validate'] = $spec['validate_callback'];
		}
	}
}
$assert( [ true, 'sanitize_text_field' ] === ( $args['/sources/(?P<id>[a-zA-Z0-9_-]+)']['id'] ?? null ), 'GET /sources/{id}: id is required and sanitize_text_field' );
$assert( [ true, 'sanitize_text_field' ] === ( $args['/check/(?P<source_id>[a-zA-Z0-9_-]+)']['source_id'] ?? null ), 'GET /check/{source_id}: source_id is required and sanitize_text_field' );
$assert( [ true, 'sanitize_title' ] === ( $args['/plugins/(?P<slug>[a-z0-9-]+)/info']['slug'] ?? null ), 'GET /plugins/{slug}/info: slug is required and sanitize_title' );
$assert( [ true, 'sanitize_title' ] === ( $args['/themes/(?P<slug>[a-z0-9-]+)/info']['slug'] ?? null ), 'GET /themes/{slug}/info: slug is required and sanitize_title' );
$repo_route = '/wenpai-git/(?P<repo>[a-zA-Z0-9_-]+/(?!\.{1,2}/)[a-zA-Z0-9_.-]+)/releases';
$assert( [ true, 'sanitize_text_field' ] === ( $args[ $repo_route ]['repo'] ?? null ), 'GET /wenpai-git/{repo}/releases: repo is required and sanitize_text_field' );
$validate = $args[ $repo_route ]['__validate'] ?? null;
$assert( is_callable( $validate ), 'GET /wenpai-git/{repo}/releases: repo has a validate_callback' );
if ( is_callable( $validate ) ) {
	foreach ( [ 'WenPai-org/wpbridge', 'org_1/repo.name-2' ] as $ok ) {
		$assert( true === $validate( $ok ), "repo validate_callback accepts {$ok}" );
	}
	foreach ( [ 'wpbridge', 'a/b/c', 'org/repo?x=1', 'org /repo', '../repo', 'org/repo#x' ] as $bad ) {
		$assert( false === $validate( $bad ), "repo validate_callback rejects {$bad}" );
	}
}
$assert( [] === array_filter( $actual_rest, static fn( string $v ): bool => false !== strpos( $v, 'MISSING' ) ), 'Every bridge/v1 endpoint declares a permission_callback' );

// ---------------------------------------------------------------------------
// 2. bridge/v1 check_api_permission: site-local manage_options + rate_limit matrix.
// ---------------------------------------------------------------------------
$GLOBALS['ct_user'] = [ 'logged_in' => false, 'caps' => [], 'super' => false, 'id' => 0, 'pass' => '' ];
$assert( [ 'wpbridge_rest_forbidden', 401 ] === ct_error( ct_rest_controller( [] )->check_api_permission( new WP_REST_Request() ) ), 'bridge/v1: anonymous caller gets wpbridge_rest_forbidden 401' );

$GLOBALS['ct_user'] = [ 'logged_in' => true, 'caps' => [ 'edit_posts' ], 'super' => false, 'id' => 5, 'pass' => '' ];
$assert( [ 'wpbridge_rest_forbidden', 403 ] === ct_error( ct_rest_controller( [] )->check_api_permission( new WP_REST_Request() ) ), 'bridge/v1: logged-in non-admin gets wpbridge_rest_forbidden 403' );

$GLOBALS['ct_user'] = [ 'logged_in' => true, 'caps' => [ 'manage_options' ], 'super' => false, 'id' => 7, 'pass' => '' ];
$assert( true === ct_rest_controller( [] )->check_api_permission( new WP_REST_Request() ), 'bridge/v1: site administrator with manage_options passes' );

$limited = ct_rest_controller( [ 'rate_limit' => 2 ] );
$lreq    = new WP_REST_Request();
$results = [ $limited->check_api_permission( $lreq ), $limited->check_api_permission( $lreq ), $limited->check_api_permission( $lreq ) ];
$third   = $results[2];
$assert( true === $results[0] && true === $results[1] && [ 'rate_limit_exceeded', 429 ] === ct_error( $third ), 'bridge/v1: request over rate_limit gets rate_limit_exceeded 429' );
$assert( $third instanceof WP_Error && 60 === ( $third->get_error_data()['retry_after'] ?? null ) && 2 === ( $third->get_error_data()['x-ratelimit-limit'] ?? null ), 'bridge/v1: 429 carries retry_after=60 and x-ratelimit-limit' );

// ---------------------------------------------------------------------------
// 3. Health/status response structure.
// ---------------------------------------------------------------------------
$status = $rest->get_status( new WP_REST_Request() );
$sdata  = $status->get_data();
$assert( 200 === $status->get_status() && true === ( $sdata['success'] ?? null ), 'GET /status returns 200 {success:true}' );
$assert( [ 'api_version', 'endpoints', 'timestamp', 'version' ] === ( static function ( array $d ): array { $k = array_keys( $d ); sort( $k ); return $k; } )( (array) ( $sdata['data'] ?? [] ) ), 'GET /status data has exactly version, api_version, endpoints, timestamp' );
$assert( 'v1' === ( $sdata['data']['api_version'] ?? '' ) && WPBRIDGE_VERSION === ( $sdata['data']['version'] ?? '' ), 'GET /status reports api_version v1 and the plugin version' );
$endpoints = (array) ( $sdata['data']['endpoints'] ?? [] );
$assert( [ 'sources', 'check', 'plugins', 'themes', 'wenpai_git' ] === array_keys( $endpoints ), 'GET /status lists endpoints sources, check, plugins, themes, wenpai_git' );
$assert( [] === array_filter( $endpoints, static fn( string $u ): bool => 0 !== strpos( $u, 'https://site.example/wp-json/bridge/v1/' ) ), 'GET /status endpoint URLs all live under bridge/v1' );
$assert( false === strpos( (string) json_encode( $sdata ), 'key' ), 'GET /status (public) leaks no key material or key names' );

$source  = (object) [ 'id' => 's1', 'name' => 'S1', 'type' => 'json', 'api_url' => 'https://updates.wenpai.net', 'item_type' => 'plugin', 'enabled' => true, 'priority' => 1, 'slug' => '' ];
$withsrc = ct_rest_controller( [], [ 's1' => $source ] );
$assert( [ 'source_not_found', 404 ] === ct_error( $withsrc->check_source( new WP_REST_Request( [], [ 'source_id' => 'nope' ] ) ) ), 'GET /check/{id}: unknown source gets source_not_found 404' );
$assert( [ 'source_not_found', 404 ] === ct_error( $withsrc->get_source( new WP_REST_Request( [], [ 'id' => 'nope' ] ) ) ), 'GET /sources/{id}: unknown source gets source_not_found 404' );
$check = $withsrc->check_source( new WP_REST_Request( [], [ 'source_id' => 's1' ] ) );
$cdata = $check instanceof WP_REST_Response ? $check->get_data() : [];
$assert( true === ( $cdata['success'] ?? null ) && [ 'source_id', 'status', 'response_time', 'error', 'checked_at' ] === array_keys( (array) ( $cdata['data'] ?? [] ) ), 'GET /check/{id}: health response is {success, data:{source_id,status,response_time,error,checked_at}}' );
$assert( 's1' === ( $cdata['data']['source_id'] ?? '' ) && 'healthy' === ( $cdata['data']['status'] ?? '' ) && 12 === ( $cdata['data']['response_time'] ?? null ), 'GET /check/{id}: health fields are copied from HealthChecker' );

$assert( [ 'plugin_not_found', 404 ] === ct_error( $rest->get_plugin_info( new WP_REST_Request( [], [ 'slug' => 'nope' ] ) ) ), 'GET /plugins/{slug}/info: unknown plugin gets plugin_not_found 404' );
$assert( [ 'theme_not_found', 404 ] === ct_error( $rest->get_theme_info( new WP_REST_Request( [], [ 'slug' => 'nope' ] ) ) ), 'GET /themes/{slug}/info: unknown theme gets theme_not_found 404' );

// ---------------------------------------------------------------------------
// 4. Error-code -> HTTP status snapshot for site-local RestController.
// ---------------------------------------------------------------------------
$snapshot = [];
preg_match_all( "/new \\\\?WP_Error\\(\\s*'([a-z0-9_]+)'([^;]*?)\\);/s", (string) file_get_contents( $root . '/includes/API/RestController.php' ), $found, PREG_SET_ORDER );
foreach ( $found as $hit ) {
	preg_match_all( '/\b(401|403|404|429|500|502)\b/', $hit[2], $statuses );
	if ( ! empty( $statuses[1] ) ) {
		foreach ( $statuses[1] as $st_raw ) {
			$st                         = (int) $st_raw;
			$snapshot[ $hit[1] ][ $st ] = $st;
		}
	} else {
		$snapshot[ $hit[1] ][0] = 0;
	}
}
ksort( $snapshot );
foreach ( $snapshot as $code => $list ) {
	sort( $list );
	$snapshot[ $code ] = array_values( $list );
}
$expected_snapshot = [
	'api_error'               => [ 0, 502 ],
	'json_error'              => [ 500 ],
	'rate_limit_exceeded'     => [ 429 ],
	'source_not_found'        => [ 404 ],
	'wpbridge_rest_forbidden' => [ 401, 403 ],
];
ksort( $expected_snapshot );
$assert( $expected_snapshot === $snapshot, 'RestController WP_Error code -> HTTP status snapshot matches v1.4.0 site-local contract (' . count( $expected_snapshot ) . ' codes)' );

if ( $failures > 0 ) {
	echo "{$failures} REST contract assertion(s) failed." . PHP_EOL;
	exit( 1 );
}
echo 'REST contract tests passed.' . PHP_EOL;
