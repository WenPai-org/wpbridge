<?php
/**
 * Hub link query, revocation, rate-limit, audit, and option persistence helpers.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\HubSpoke;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Hub-side query, revocation, audit, and state option helpers for HubSpokeStore. */
trait HubLinkQueriesTrait {

	/** @return array<int,array<string,mixed>> */
	public function public_links(): array {
		$output = [];
		foreach ( $this->links() as $row ) {
			$output[] = [
				'link_id'                 => $row['link_id'],
				'invitation_id'           => $row['invitation_id'] ?? '',
				'spoke_installation_uuid' => $row['spoke_installation_uuid'],
				'spoke_public_key_sha256' => $row['spoke_public_key_sha256'],
				'scopes'                  => $row['scopes'],
				'slug_allowlist'          => $row['slug_allowlist'],
				'status'                  => $row['status'],
				'created_at'              => gmdate( 'c', (int) $row['created_at'] ),
				'rotated_at'              => null === $row['rotated_at'] ? null : gmdate( 'c', (int) $row['rotated_at'] ),
				'revoked_at'              => null === $row['revoked_at'] ? null : gmdate( 'c', (int) $row['revoked_at'] ),
			];
		}
		return array_values( $output );
	}

	/** Cancel a pending invitation without disclosing its token. */
	public function cancel_invitation( string $id, int $now, string $reason = 'admin_cancel' ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = $this->invitations();
			if ( ! isset( $rows[ $id ] ) || 'pending' !== ( $rows[ $id ]['status'] ?? '' ) ) {
				return false;
			}
			$previous = $rows;
			$rows[ $id ]['status']       = 'expired';
			$rows[ $id ]['error']        = 'cancelled_by_admin';
			$rows[ $id ]['token_sha256'] = '';
			$rows[ $id ]['cancelled_at'] = $now;
			if ( ! $this->save( self::INVITATIONS, $rows ) || ! $this->audit( 'invitation.cancelled', $id, $now, $reason, 'admin' ) ) {
				if ( ! $this->save( self::INVITATIONS, $previous ) ) {
					$rows[ $id ]['status'] = 'expired';
					$rows[ $id ]['error']  = 'storage_inconsistent';
					$this->save( self::INVITATIONS, $rows );
				}
				return false;
			}
			return true;
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	public function revoke( string $id, int $now, string $reason = 'admin_revoke', string $actor = 'admin', string $presented_credential = '' ): bool {
		if ( ! self::identity_ready() ) {
			return false;
		}
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$links          = $this->links();
			$previous_links = $links;
			if ( ! isset( $links[ $id ] ) || 'active' !== $links[ $id ]['status'] ) {
				return false;
			}
			$links[ $id ]['status']                      = 'revoked';
			$links[ $id ]['credential_sha256']           = '';
			$receipt_hash                                = self::valid_link_credential( $presented_credential ) ? hash( 'sha256', $presented_credential ) : (string) $previous_links[ $id ]['credential_sha256'];
			$links[ $id ]['revoked_credential_receipts'] = [ [ 'sha256' => $receipt_hash ] ];
			$links[ $id ]['previous_credential_sha256']  = '';
			$links[ $id ]['previous_valid_until']        = 0;
			$links[ $id ]['revoked_at']                  = $now;
			if ( ! $this->save( self::LINKS, $links ) ) {
				return false;
			}
			if ( ! $this->audit( 'link.revoked', $id, $now, $reason, $actor ) ) {
				if ( ! $this->save( self::LINKS, $previous_links ) ) {
					$links[ $id ]['status']                     = 'revoked';
					$links[ $id ]['error']                      = 'storage_inconsistent';
					$links[ $id ]['credential_sha256']          = '';
					$links[ $id ]['previous_credential_sha256'] = '';
					$this->save( self::LINKS, $links );
				}
				return false;
			}
			return true;
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** @return array<string,mixed>|null */
	public function authorize( string $credential, int $now ): ?array {
		if ( ! self::valid_link_credential( $credential ) ) {
			return null;
		}
		$hash = hash( 'sha256', $credential );
		foreach ( $this->links() as $row ) {
			if ( 'active' !== $row['status'] ) {
				continue;
			}
			if ( hash_equals( (string) $row['credential_sha256'], $hash ) || ( $now < (int) $row['previous_valid_until'] && '' !== $row['previous_credential_sha256'] && hash_equals( (string) $row['previous_credential_sha256'], $hash ) ) ) {
				return $row;
			}
		}
		return null;
	}

	/** Idempotent compensation receipt: revoked credential may only confirm same-link cleanup. */
	public function compensation_receipt( string $credential, string $link_id ): bool {
		if ( ! self::valid_link_credential( $credential ) ) {
			return false;
		}
		$row = $this->links()[ $link_id ] ?? null;
		if ( ! is_array( $row ) || 'revoked' !== ( $row['status'] ?? '' ) ) {
			return false;
		}
		foreach ( (array) ( $row['revoked_credential_receipts'] ?? [] ) as $receipt ) {
			if ( is_array( $receipt ) && hash_equals( (string) ( $receipt['sha256'] ?? '' ), hash( 'sha256', $credential ) ) ) {
				return true;
			}
		}
		return false;
	}

	public function network_origin(): string {
		return (string) ( $this->state_option( self::ORIGIN )['origin'] ?? '' );
	}

	/** Persistent, lock-serialized per-link minute bucket. */
	public function consume_rate( string $link_id, int $minute, int $limit ): bool {
		$lock = $this->acquire_lock( 'rate-global' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = (array) $this->state_option( self::RATE );
			foreach ( $rows as $key => $row ) {
				if ( ! is_array( $row ) || (int) ( $row['minute'] ?? 0 ) < $minute - 2 ) {
					unset( $rows[ $key ] );
				}
			}
			$key   = hash( 'sha256', $link_id . ':' . $minute );
			$count = (int) ( $rows[ $key ]['count'] ?? 0 );
			if ( $count >= $limit ) {
				return false;
			}
			$rows[ $key ] = [ 'minute' => $minute, 'count' => $count + 1 ];
			return $this->save( self::RATE, $rows );
		} finally {
			$this->release_lock( 'rate-global' );
		}
	}

	public function sweep_expired_invitations( ?int $now = null ): void {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return;
		}
		try {
			$this->expire_invitations( $now ?? time() );
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** Whether this network already owns pending or active Hub lifecycle state. */
	public function has_active_hub_state( ?int $now = null ): bool {
		$now = $now ?? time();
		foreach ( $this->invitations() as $row ) {
			if ( is_array( $row ) && 'pending' === ( $row['status'] ?? '' ) && $now < (int) ( $row['expires_at'] ?? 0 ) ) {
				return true;
			}
		}
		foreach ( $this->links() as $row ) {
			if ( is_array( $row ) && 'active' === ( $row['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string,array<string,mixed>> */
	private function invitations(): array {
		return (array) $this->state_option( self::INVITATIONS );
	}

	/** @return array<string,array<string,mixed>> */
	private function links(): array {
		return (array) $this->state_option( self::LINKS );
	}

	private function save( string $option, array $value ): bool {
		if ( in_array( $option, [ self::INVITATIONS, self::LINKS, self::SPOKE_LINKS, self::AUDIT, self::RATE, self::RECONCILE, self::ROLE, self::ORIGIN, self::UNCERTAIN ], true ) ) {
			return is_multisite() ? update_site_option( $option, $value ) || $value === get_site_option( $option, [] ) : update_option( $option, $value, false ) || $value === get_option( $option, [] );
		}
		if ( in_array( $option, [ 'wpbridge_source_registry', 'wpbridge_defaults' ], true ) ) {
			return $this->save_runtime_option( $option, $value );
		}
		return update_option( $option, $value, false ) || $value === get_option( $option, [] );
	}

	/** Network-scoped installation state; single-site keeps the ordinary option table. */
	private function state_option( string $option ): array {
		return (array) ( is_multisite() ? get_site_option( $option, [] ) : get_option( $option, [] ) );
	}

	private function runtime_option( string $name ): array {
		return (array) get_option( $name, [] );
	}

	private function save_runtime_option( string $name, array $value ): bool {
		return update_option( $name, $value, false ) || $value === get_option( $name, [] );
	}

	private function cleanup_expired_role_locked( int $now ): void {
		$role = $this->state_option( self::ROLE );
		if ( 'spoke-reserved' === ( $role['role'] ?? '' ) && $now >= (int) ( $role['expires_at'] ?? 0 ) ) {
			$this->save( self::ROLE, [] );
		}
	}

	private function audit( string $action, string $resource, int $now, string $reason = '', string $actor = 'system', string $reason_hash = '' ): bool {
		$reason_code = in_array( $reason, [ 'spoke_storage_failed', 'spoke_unlink', 'admin_rotation', 'admin_revoke' ], true ) ? $reason : ( '' === $reason ? 'unspecified' : 'admin_supplied' );
		return $this->append_audits( [ [ 'action' => $action, 'resource_sha256' => hash( 'sha256', $resource ), 'reason_code' => $reason_code, 'reason_sha256' => '' !== $reason_hash ? $reason_hash : ( '' === $reason ? '' : hash( 'sha256', $reason ) ), 'actor' => in_array( $actor, [ 'admin', 'link', 'system' ], true ) ? $actor : 'system', 'occurred_at' => $now, 'user_id' => 'admin' === $actor ? get_current_user_id() : 0 ] ] );
	}

	/** Append one lifecycle batch without permitting another writer's audit rows to be overwritten. */
	private function append_audits( array $events ): bool {
		$lock = $this->acquire_lock( 'audit' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = (array) $this->state_option( self::AUDIT );
			foreach ( $events as $event ) {
				if ( is_array( $event ) ) {
					$rows[] = $event;
				}
			}
			return $this->save( self::AUDIT, array_slice( $rows, -500 ) );
		} finally {
			$this->release_lock( 'audit' );
		}
	}

	private function expire_invitations( int $now ): void {
		$rows        = $this->invitations();
		$previous    = $rows;
		$changed     = false;
		$expired_ids = [];
		foreach ( $rows as $expired_id => &$row ) {
			if ( is_array( $row ) && 'pending' === ( $row['status'] ?? '' ) && $now >= (int) ( $row['expires_at'] ?? 0 ) ) {
				$row['status']       = 'expired';
				$row['token_sha256'] = '';
				$row['expired_at']   = $now;
				$changed             = true;
				$expired_ids[]       = (string) $expired_id;
			}
		}
		unset( $row );
		$state_ok     = ! $changed || $this->save( self::INVITATIONS, $rows );
		$audit_events = [];
		foreach ( $expired_ids as $expired_id ) {
			$audit_events[] = [ 'action' => 'invitation.expired', 'resource_sha256' => hash( 'sha256', $expired_id ), 'reason_code' => 'unspecified', 'reason_sha256' => '', 'actor' => 'system', 'occurred_at' => $now, 'user_id' => 0 ];
		}
		$audit_ok = ! $state_ok || [] === $audit_events || $this->append_audits( $audit_events );
		if ( $changed && ( ! $state_ok || ! $audit_ok ) ) {
			if ( ! $this->save( self::INVITATIONS, $previous ) ) {
				foreach ( $rows as &$failed_row ) {
					if ( is_array( $failed_row ) && 'expired' === ( $failed_row['status'] ?? '' ) ) {
						$failed_row['error'] = 'storage_inconsistent';
					}
				}
				unset( $failed_row );
				$this->save( self::INVITATIONS, $rows );
			}
		}
	}
}
