<?php
/**
 * Local Hub-Spoke state store.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\HubSpoke;

use WPBridge\Security\SodiumSafe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/HubLinkQueriesTrait.php';
require_once __DIR__ . '/SpokeLinkTrait.php';
require_once __DIR__ . '/SpokeReconcileTrait.php';

/** Stores only hashed Hub credentials and AEAD-encrypted Spoke credentials. */
final class HubSpokeStore {
	use HubLinkQueriesTrait;
	use SpokeLinkTrait;
	use SpokeReconcileTrait;

	private const INVITATIONS = 'wpbridge_hub_invitations_v1';
	private const LINKS       = 'wpbridge_hub_links_v1';
	private const SPOKE_LINKS = 'wpbridge_spoke_links_v1';
	private const AUDIT       = 'wpbridge_hub_audit_v1';
	private const RATE        = 'wpbridge_hub_rate_v1';
	private const RECONCILE   = 'wpbridge_spoke_reconcile_v1';
	private const ROLE        = 'wpbridge_hub_spoke_role_v1';
	private const ORIGIN      = 'wpbridge_hub_network_origin_v1';
	private const UNCERTAIN   = 'wpbridge_spoke_uncertain_accept_v1';

	/** Frozen scopes. */
	public const SCOPES = [ 'packages:read', 'sources:read', 'updates:read' ];

	/** Serialize every credential mutation with installation role transitions. */
	public function guarded_credential_write( bool $authority_increasing, callable $writer ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			if ( $authority_increasing && ( [] !== $this->state_option( self::ROLE ) || [] !== $this->state_option( self::UNCERTAIN ) || [] !== $this->state_option( self::RECONCILE ) || $this->has_active_spoke_link() ) ) {
				return false;
			}
			return (bool) call_user_func( $writer );
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/**
	 * Execute a composite credential read under the installation lifecycle lock.
	 *
	 * @return mixed
	 */
	public function guarded_lifecycle_read( callable $reader ) {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			return call_user_func( $reader );
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** @return array<string,mixed>|\WP_Error */
	public function create_invitation( array $scopes, array $slugs, int $now, string $hub_origin = '' ) {
		if ( ! self::identity_ready() ) {
			return self::identity_error();
		}
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$this->cleanup_expired_role_locked( $now );
			$role = $this->state_option( self::ROLE );
			if ( [] !== $this->state_option( self::RECONCILE ) || [] !== $this->state_option( self::UNCERTAIN ) || [] !== $role || $this->has_active_spoke_link() ) {
				return new \WP_Error( 'wpbridge_spoke_cannot_be_hub', __( 'Active Spoke 不能创建 Hub link。', 'wpbridge' ), [ 'status' => 409 ] );
			}
			$frozen_origin = (string) ( $this->state_option( self::ORIGIN )['origin'] ?? '' );
			if ( '' === $hub_origin || ( '' !== $frozen_origin && ! hash_equals( $frozen_origin, $hub_origin ) ) ) {
				return new \WP_Error( 'wpbridge_hub_origin_mismatch', __( 'Hub network origin 与冻结值不一致。', 'wpbridge' ), [ 'status' => 409 ] );
			}
			if ( '' === $frozen_origin && ! $this->save( self::ORIGIN, [ 'origin' => $hub_origin, 'created_at' => $now ] ) ) {
				return new \WP_Error( 'wpbridge_hub_store_failed', __( 'Hub network origin 无法持久保存。', 'wpbridge' ), [ 'status' => 503 ] );
			}
			$this->expire_invitations( $now );
			$normalized = self::normalize_policy( $scopes, $slugs );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$id            = strtolower( wp_generate_uuid4() );
			$token         = 'WPBI1-' . InstallationIdentity::base64url( random_bytes( 32 ) );
			$rows          = $this->invitations();
			$previous_rows = $rows;
			$rows[ $id ]   = [
				'invitation_id'         => $id,
				'token_sha256'          => hash( 'sha256', $token ),
				'hub_installation_uuid' => InstallationIdentity::uuid(),
				'hub_origin'            => $hub_origin,
				'scopes'                => $normalized['scopes'],
				'slug_allowlist'        => $normalized['slug_allowlist'],
				'status'                => 'pending',
				'expires_at'            => $now + 600,
				'created_at'            => $now,
				'nonces'                => [],
			];
			if ( ! $this->save( self::INVITATIONS, $rows ) || ! $this->audit( 'invitation.created', $id, $now ) ) {
				$rolled_back = $this->save( self::INVITATIONS, $previous_rows );
				if ( ! $rolled_back ) {
					$rows[ $id ]['status']       = 'expired';
					$rows[ $id ]['error']        = 'storage_inconsistent';
					$rows[ $id ]['token_sha256'] = '';
					$this->save( self::INVITATIONS, $rows );
				}
				return new \WP_Error( $rolled_back ? 'wpbridge_hub_store_failed' : 'wpbridge_hub_store_inconsistent', __( 'Hub invitation 无法持久保存。', 'wpbridge' ), [ 'status' => 503 ] );
			}
			return [
				'invitation_id'         => $id,
				'invitation_token'      => $token,
				'hub_installation_uuid' => InstallationIdentity::uuid(),
				'hub_origin'            => $hub_origin,
				'scopes'                => $normalized['scopes'],
				'slug_allowlist'        => $normalized['slug_allowlist'],
				'expires_at'            => gmdate( 'c', $now + 600 ),
			];
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** @return array<string,mixed>|\WP_Error */
	public function challenge( string $id, string $token, int $now ) {
		if ( ! self::identity_ready() ) {
			return self::identity_error();
		}
		$rows = $this->invitations();
		$row  = $rows[ $id ] ?? null;
		if ( ! is_array( $row ) || ! hash_equals( $this->network_origin(), (string) ( $row['hub_origin'] ?? '' ) ) || ! self::valid_invitation_token( $token ) || ! hash_equals( (string) $row['token_sha256'], hash( 'sha256', $token ) ) || 'pending' !== $row['status'] || $now >= (int) $row['expires_at'] ) {
			return new \WP_Error( 'wpbridge_invitation_invalid', __( '邀请无效或已过期。', 'wpbridge' ), [ 'status' => 401 ] );
		}
		return [
			'invitation_id'              => $id,
			'hub_installation_uuid'      => (string) $row['hub_installation_uuid'],
			'hub_public_key_fingerprint' => hash( 'sha256', (string) InstallationIdentity::base64url_decode( InstallationIdentity::public_key() ) ),
			'scopes'                     => $row['scopes'],
			'slug_allowlist'             => $row['slug_allowlist'],
			'expires_at'                 => gmdate( 'c', (int) $row['expires_at'] ),
		];
	}

	/** @return array<string,mixed>|\WP_Error */
	public function accept( string $id, array $request, int $now ) {
		if ( ! self::identity_ready() ) {
			return self::identity_error();
		}
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			if ( [] !== $this->state_option( self::RECONCILE ) || [] !== $this->state_option( self::UNCERTAIN ) || [] !== $this->state_option( self::ROLE ) || $this->has_active_spoke_link() ) {
				return new \WP_Error( 'wpbridge_hub_role_conflict', __( '当前 installation lifecycle 尚未完成清理。', 'wpbridge' ), [ 'status' => 409 ] );
			}
			$rows  = $this->invitations();
			$row   = $rows[ $id ] ?? null;
			$token = (string) ( $request['invitation_token'] ?? '' );
			if ( ! is_array( $row ) || ! hash_equals( $this->network_origin(), (string) ( $row['hub_origin'] ?? '' ) ) || ! self::valid_invitation_token( $token ) || ! hash_equals( (string) $row['token_sha256'], hash( 'sha256', $token ) ) || 'pending' !== $row['status'] || $now >= (int) $row['expires_at'] ) {
				return new \WP_Error( 'wpbridge_invitation_invalid', __( '邀请无效或已过期。', 'wpbridge' ), [ 'status' => 401 ] );
			}
			$nonce = (string) ( $request['nonce'] ?? '' );
			if ( isset( $row['nonces'][ hash( 'sha256', $nonce ) ] ) ) {
				return new \WP_Error( 'wpbridge_acceptance_replay', __( '接受证明已使用。', 'wpbridge' ), [ 'status' => 409 ] );
			}
			$canonical = self::acceptance_canonical( $id, $row, $request, $now );
			if ( is_wp_error( $canonical ) ) {
				return $canonical;
			}
			$public_key = InstallationIdentity::base64url_decode( (string) $request['spoke_public_key'] );
			$signature  = InstallationIdentity::base64url_decode( (string) $request['signature'] );
			if ( ! is_string( $public_key ) || ! is_string( $signature ) || ! SodiumSafe::verify_detached( $signature, $canonical, $public_key ) ) {
				return new \WP_Error( 'wpbridge_acceptance_proof_invalid', __( 'Spoke 持钥证明无效。', 'wpbridge' ), [ 'status' => 401 ] );
			}

			$link_id              = strtolower( wp_generate_uuid4() );
			$credential           = 'WPBL1-' . InstallationIdentity::base64url( random_bytes( 32 ) );
			$links                = $this->links();
			$previous_links       = $links;
			$previous_invitations = $rows;
			$links[ $link_id ]    = [
				'link_id'                    => $link_id,
				'invitation_id'              => $id,
				'hub_installation_uuid'      => (string) $row['hub_installation_uuid'],
				'hub_origin'                 => (string) $row['hub_origin'],
				'spoke_installation_uuid'    => strtolower( (string) $request['spoke_installation_uuid'] ),
				'spoke_public_key_sha256'    => hash( 'sha256', $public_key ),
				'credential_sha256'          => hash( 'sha256', $credential ),
				'previous_credential_sha256' => '',
				'previous_valid_until'       => 0,
				'scopes'                     => $row['scopes'],
				'slug_allowlist'             => $row['slug_allowlist'],
				'status'                     => 'active',
				'created_at'                 => $now,
				'rotated_at'                 => null,
				'revoked_at'                 => null,
			];
			$row['status']                             = 'active';
			$row['nonces'][ hash( 'sha256', $nonce ) ] = $now;
			$row['consumed_at']                        = $now;
			$rows[ $id ]                               = $row;
			if ( ! $this->save( self::LINKS, $links ) ) {
				return new \WP_Error( 'wpbridge_hub_store_failed', __( 'Hub link 无法持久保存。', 'wpbridge' ), [ 'status' => 503 ] );
			}
			if ( ! $this->save( self::INVITATIONS, $rows ) || ! $this->audit( 'link.accepted', $link_id, $now ) ) {
				$links_rolled_back       = $this->save( self::LINKS, $previous_links );
				$invitations_rolled_back = $this->save( self::INVITATIONS, $previous_invitations );
				$rolled_back             = $links_rolled_back && $invitations_rolled_back;
				return new \WP_Error( $rolled_back ? 'wpbridge_hub_store_failed' : 'wpbridge_hub_store_inconsistent', __( 'Hub link 持久化失败，未签发凭据。', 'wpbridge' ), [ 'status' => 503 ] );
			}
			return [
				'link_id'         => $link_id,
				'link_credential' => $credential,
				'scopes'          => $row['scopes'],
				'slug_allowlist'  => $row['slug_allowlist'],
				'expires_at'      => null,
			];
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** @return array<string,mixed>|\WP_Error */
	public function rotate( string $id, int $now, string $reason = 'admin_rotation' ) {
		if ( ! self::identity_ready() ) {
			return self::identity_error();
		}
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$links          = $this->links();
			$previous_links = $links;
			$row            = $links[ $id ] ?? null;
			if ( ! is_array( $row ) || 'active' !== $row['status'] ) {
				return new \WP_Error( 'wpbridge_link_not_found', __( 'Hub link 不存在。', 'wpbridge' ), [ 'status' => 404 ] );
			}
			$credential                        = 'WPBL1-' . InstallationIdentity::base64url( random_bytes( 32 ) );
			$row['previous_credential_sha256'] = $row['credential_sha256'];
			$row['previous_valid_until']       = $now + 300;
			$row['credential_sha256']          = hash( 'sha256', $credential );
			$row['rotated_at']                 = $now;
			$links[ $id ]                      = $row;
			if ( ! $this->save( self::LINKS, $links ) ) {
				return new \WP_Error( 'wpbridge_hub_store_failed', __( 'Hub link rotation 无法持久保存。', 'wpbridge' ), [ 'status' => 503 ] );
			}
			if ( ! $this->audit( 'link.rotated', $id, $now, $reason, 'admin' ) ) {
				$rolled_back = $this->save( self::LINKS, $previous_links );
				if ( ! $rolled_back ) {
					$links[ $id ]['status']                     = 'revoked';
					$links[ $id ]['error']                      = 'storage_inconsistent';
					$links[ $id ]['credential_sha256']          = '';
					$links[ $id ]['previous_credential_sha256'] = '';
					$this->save( self::LINKS, $links );
				}
				return new \WP_Error( $rolled_back ? 'wpbridge_hub_store_failed' : 'wpbridge_hub_store_inconsistent', __( 'Hub link rotation 审计失败，未签发凭据。', 'wpbridge' ), [ 'status' => 503 ] );
			}
			return [
				'link_id'              => $id,
				'link_credential'      => $credential,
				'previous_valid_until' => gmdate( 'c', $now + 300 ),
				'scopes'               => $row['scopes'],
				'slug_allowlist'       => $row['slug_allowlist'],
			];
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** @return true|\WP_Error */
	private function acquire_lock( string $domain ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return new \WP_Error( 'wpbridge_hub_store_lock_unavailable', __( 'Hub link 持久锁不可用。', 'wpbridge' ), [ 'status' => 503 ] );
		}
		$name = 'wpbridge:' . substr( hash( 'sha256', $domain . ':' . InstallationIdentity::uuid() ), 0, 48 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepare is required and performed immediately above.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) );
		return '1' === (string) $result ? true : new \WP_Error( 'wpbridge_hub_store_busy', __( 'Hub link 状态正在更新。', 'wpbridge' ), [ 'status' => 503 ] );
	}

	private function release_lock( string $domain ): void {
		global $wpdb;
		$name = 'wpbridge:' . substr( hash( 'sha256', $domain . ':' . InstallationIdentity::uuid() ), 0, 48 );
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared advisory lock release.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/** @return array<string,array<int,string>>|\WP_Error */
	public static function normalize_policy( array $scopes, array $slugs ) {
		if ( [] === $scopes || [] === $slugs || count( $scopes ) > 3 || count( $slugs ) > 200 ) {
			return new \WP_Error( 'wpbridge_link_policy_invalid', __( 'Hub link 权限策略无效。', 'wpbridge' ), [ 'status' => 400 ] );
		}
		foreach ( $scopes as $scope ) {
			if ( ! is_string( $scope ) || ! in_array( $scope, self::SCOPES, true ) ) {
				return new \WP_Error( 'wpbridge_link_policy_invalid', __( 'Hub link scope 无效。', 'wpbridge' ), [ 'status' => 400 ] );
			}
		}
		foreach ( $slugs as $slug ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9-]{1,99}$/', $slug ) ) {
				return new \WP_Error( 'wpbridge_link_policy_invalid', __( 'Hub link slug 无效。', 'wpbridge' ), [ 'status' => 400 ] );
			}
		}
		$scopes = array_values( array_unique( $scopes ) );
		$slugs  = array_values( array_unique( $slugs ) );
		sort( $scopes, SORT_STRING );
		sort( $slugs, SORT_STRING );
		return [ 'scopes' => $scopes, 'slug_allowlist' => $slugs ];
	}

	/** @return string|\WP_Error */
	private static function acceptance_canonical( string $id, array $row, array $request, int $now ) {
		$expected = [ 'invitation_token', 'spoke_installation_uuid', 'spoke_public_key', 'nonce', 'timestamp', 'signature' ];
		$actual   = array_keys( $request );
		sort( $expected, SORT_STRING );
		sort( $actual, SORT_STRING );
		if ( $actual !== $expected || ! is_string( $request['timestamp'] ) || 1 !== preg_match( '/^[0-9]{10}$/', $request['timestamp'] ) || abs( $now - (int) $request['timestamp'] ) > 120 || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', strtolower( (string) $request['spoke_installation_uuid'] ) ) ) {
			return new \WP_Error( 'wpbridge_acceptance_invalid', __( '接受请求无效。', 'wpbridge' ), [ 'status' => 400 ] );
		}
		$nonce = InstallationIdentity::base64url_decode( (string) $request['nonce'] );
		$key   = InstallationIdentity::base64url_decode( (string) $request['spoke_public_key'] );
		if ( ! is_string( $nonce ) || 32 !== strlen( $nonce ) || ! is_string( $key ) || ! defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
			return new \WP_Error( 'wpbridge_acceptance_invalid', __( '接受请求无效。', 'wpbridge' ), [ 'status' => 400 ] );
		}
		return "WPBRIDGE-HUB-LINK-ACCEPT-V1\n"
			. 'invitation_id:' . $id . "\n"
			. 'invitation_token_sha256:' . hash( 'sha256', (string) $request['invitation_token'] ) . "\n"
			. 'hub_installation_uuid:' . $row['hub_installation_uuid'] . "\n"
			. 'spoke_installation_uuid:' . strtolower( (string) $request['spoke_installation_uuid'] ) . "\n"
			. 'spoke_public_key_sha256:' . hash( 'sha256', $key ) . "\n"
			. 'nonce:' . $request['nonce'] . "\n"
			. 'timestamp:' . $request['timestamp'] . "\n";
	}

	public static function valid_invitation_token( string $value ): bool {
		return 1 === preg_match( '/^WPBI1-[A-Za-z0-9_-]{43}$/', $value );
	}

	public static function valid_link_credential( string $value ): bool {
		return 1 === preg_match( '/^WPBL1-[A-Za-z0-9_-]{43}$/', $value );
	}

	private static function identity_ready(): bool {
		if ( ! InstallationIdentity::ensure() || '' === InstallationIdentity::uuid() ) {
			return false;
		}
		$key = InstallationIdentity::base64url_decode( InstallationIdentity::public_key() );
		return is_string( $key ) && defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $key );
	}

	private static function identity_error(): \WP_Error {
		return new \WP_Error( 'wpbridge_hub_identity_unavailable', __( 'Hub installation identity 无法持久保存。', 'wpbridge' ), [ 'status' => 503 ] );
	}

	private static function reconcile_key_unavailable_error(): \WP_Error {
		return new \WP_Error( 'wpbridge_reconcile_key_unavailable' );
	}

	private static function reconcile_claim_failed_error(): \WP_Error {
		return new \WP_Error( 'wpbridge_reconcile_claim_failed' );
	}
}
