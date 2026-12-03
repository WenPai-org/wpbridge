<?php
/**
 * Spoke compensation reconcile & uncertain-accept recovery helpers.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\HubSpoke;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Durable compensation retry and manual uncertain-accept recovery for HubSpokeStore. */
trait SpokeReconcileTrait {

	/** Persist a compensation retry without storing a plaintext link credential. */
	public function save_reconcile( string $hub_origin, string $link_id, string $credential, int $now, string $action = 'remote_revoke', string $admin_reason = '', int $not_before = 0 ): bool {
		$lock = $this->acquire_lock( 'reconcile' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = (array) $this->state_option( self::RECONCILE );
			if ( isset( $rows[ $link_id ] ) && is_array( $rows[ $link_id ] ) && 'processing' === ( $rows[ $link_id ]['reconcile_state'] ?? '' ) ) {
				return true;
			}
			if ( 'local_cleanup' === $action && 1 === preg_match( '/^[0-9a-f-]{36}$/', $link_id ) ) {
				$rows[ $link_id ] = [ 'link_id' => $link_id, 'hub_origin' => $hub_origin, 'credential_ciphertext' => '', 'reconcile_state' => 'pending', 'action' => 'local_cleanup', 'reason' => 'spoke_unlink', 'admin_reason_sha256' => '' === $admin_reason ? '' : hash( 'sha256', $admin_reason ), 'created_at' => $now, 'next_attempt_at' => $not_before ];
				return $this->save( self::RECONCILE, $rows );
			}
			if ( ! self::valid_link_credential( $credential ) || 1 !== preg_match( '/^[0-9a-f-]{36}$/', $link_id ) ) {
				return false;
			}
			$ciphertext = CredentialEnvelope::encrypt( $credential, $link_id, $hub_origin );
			if ( '' === $ciphertext ) {
				return false;
			}
			$reason           = 'unlink_local' === $action ? 'spoke_unlink' : 'spoke_storage_failed';
			$rows[ $link_id ] = [ 'link_id' => $link_id, 'hub_origin' => $hub_origin, 'credential_ciphertext' => $ciphertext, 'reconcile_state' => 'pending', 'action' => in_array( $action, [ 'remote_revoke', 'unlink_local', 'local_cleanup' ], true ) ? $action : 'remote_revoke', 'reason' => $reason, 'admin_reason_sha256' => '' === $admin_reason ? '' : hash( 'sha256', $admin_reason ), 'created_at' => $now, 'next_attempt_at' => $not_before ];
			return $this->save( self::RECONCILE, $rows );
		} finally {
			$this->release_lock( 'reconcile' );
		}
	}

	/** Remove a synchronous revoke marker only after all local cleanup and its audit are durable. */
	public function clear_reconcile( string $link_id, ?int $now = null ): bool {
		$lock = $this->acquire_lock( 'reconcile' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = (array) $this->state_option( self::RECONCILE );
			if ( isset( $rows[ $link_id ] ) && 'processing' === ( $rows[ $link_id ]['reconcile_state'] ?? '' ) ) {
				return false;
			}
			if ( isset( $rows[ $link_id ] ) && ! $this->audit( 'spoke.reconcile.resolved', $link_id, $now ?? time() ) ) {
				return false;
			}
			unset( $rows[ $link_id ] );
			return $this->save( self::RECONCILE, $rows );
		} finally {
			$this->release_lock( 'reconcile' );
		}
	}

	/** Persist an unlink intent by reference; the only credential copy remains in the active link envelope. */
	public function save_unlink_marker( string $hub_origin, string $link_id, int $now, string $admin_reason = '' ): bool {
		$lock = $this->acquire_lock( 'reconcile' );
		if ( is_wp_error( $lock ) || 1 !== preg_match( '/^[0-9a-f-]{36}$/', $link_id ) ) {
			return false;
		}
		try {
			$rows             = (array) $this->state_option( self::RECONCILE );
			$rows[ $link_id ] = [ 'link_id' => $link_id, 'hub_origin' => $hub_origin, 'credential_ciphertext' => '', 'reconcile_state' => 'pending', 'action' => 'unlink_local', 'reason' => 'spoke_unlink', 'admin_reason_sha256' => '' === $admin_reason ? '' : hash( 'sha256', $admin_reason ), 'created_at' => $now, 'next_attempt_at' => $now + 60 ];
			return $this->save( self::RECONCILE, $rows );
		} finally {
			$this->release_lock( 'reconcile' );
		}
	}

	/** Retry all durable remote-revoke compensations. */
	public function process_reconciles( ?callable $transport = null, ?int $now = null ): array {
		$transport = $transport ?? [ \WPBridge\Security\SafeHttpClient::class, 'request' ];
		$now       = $now ?? time();
		$claims    = $this->claim_reconciles( $now );
		if ( is_wp_error( $claims ) ) {
			return 'wpbridge_reconcile_claim_failed' === $claims->get_error_code()
				? [ 'processed' => 0, 'resolved' => 0, 'failed' => 0, 'storage_error' => 1 ]
				: [ 'processed' => 0, 'resolved' => 0, 'failed' => 0, 'busy' => 1 ];
		}
		$result = [ 'processed' => 0, 'resolved' => 0, 'failed' => 0 ];
		foreach ( $claims as $id => $row ) {
			++$result['processed'];
			if ( 'local_cleanup' === ( $row['action'] ?? '' ) ) {
				$success = $this->cleanup_revoked_spoke( (string) $row['link_id'], $now, '', (string) ( $row['admin_reason_sha256'] ?? '' ) );
				$audited = $success && $this->audit( 'spoke.reconcile.resolved', (string) $row['link_id'], $now );
				$stored  = $this->finish_reconcile_claim( (string) $id, (string) $row['claim_id'], $now, $audited ? 'resolved' : 'local_cleanup_failed' );
				if ( $stored && $audited ) {
					++$result['resolved'];
				} else {
					if ( ! $stored ) {
						$result['storage_error'] = 1;
					}
					++$result['failed'];
				}
				continue;
			}
			$credential = CredentialEnvelope::decrypt( (string) $row['credential_ciphertext'], (string) $row['link_id'], (string) $row['hub_origin'] );
			if ( '' === $credential && 'unlink_local' === ( $row['action'] ?? '' ) ) {
				$active = $this->active_spoke_link( (string) $row['link_id'] );
				if ( is_array( $active ) ) {
					$credential = (string) $active['credential'];
				} elseif ( $this->spoke_link_is_revoked( (string) $row['link_id'] ) ) {
					$success = $this->cleanup_revoked_spoke( (string) $row['link_id'], $now, '', (string) ( $row['admin_reason_sha256'] ?? '' ) );
					$audited = $success && $this->audit( 'spoke.reconcile.resolved', (string) $row['link_id'], $now );
					$stored  = $this->finish_reconcile_claim( (string) $id, (string) $row['claim_id'], $now, $audited ? 'resolved' : 'local_cleanup_failed' );
					$result[ $stored && $audited ? 'resolved' : 'failed' ]++;
					if ( ! $stored ) {
						$result['storage_error'] = 1;
					}
					continue;
				}
			}
			$response = '' === $credential ? self::reconcile_key_unavailable_error() : call_user_func( $transport, (string) $row['hub_origin'] . '/wp-json/wpbridge/v2/hub-links/' . rawurlencode( (string) $row['link_id'] ) . '/acceptance-compensations', [ 'method' => 'POST', 'timeout' => 15, 'redirection' => 0, 'headers' => [ 'Accept' => 'application/json', 'Content-Type' => 'application/json', 'Authorization' => 'WPBridge-Link ' . $credential ], 'body' => wp_json_encode( [ 'reason' => (string) ( $row['reason'] ?? 'spoke_storage_failed' ) ] ) ] );
			if ( ! is_wp_error( $response ) && 204 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$local_failed = 'unlink_local' === ( $row['action'] ?? '' ) && ! $this->finalize_remote_revoke( (string) $row['link_id'], $now, '', (string) ( $row['admin_reason_sha256'] ?? '' ) );
				$audited      = ! $local_failed && $this->audit( 'spoke.reconcile.resolved', (string) $row['link_id'], $now );
				$outcome      = $audited ? 'resolved' : ( 'unlink_local' === ( $row['action'] ?? '' ) ? 'local_cleanup_failed' : 'reconcile_audit_failed' );
				if ( ! $this->finish_reconcile_claim( (string) $id, (string) $row['claim_id'], $now, $outcome ) ) {
					$result['storage_error'] = 1;
					++$result['failed'];
					continue;
				}
				if ( ! $audited ) {
					++$result['failed'];
				} else {
					++$result['resolved'];
				}
				continue;
			}
			if ( ! $this->finish_reconcile_claim( (string) $id, (string) $row['claim_id'], $now, 'remote_revoke_failed' ) ) {
				$result['storage_error'] = 1;
			}
			++$result['failed'];
		}
		if ( [] === $this->state_option( self::RECONCILE ) ) {
			$this->release_spoke_reservation();
		}
		return $result;
	}

	/** Claim due rows under the network lock, then release it before outbound I/O. @return array<string,array<string,mixed>>|\WP_Error */
	private function claim_reconciles( int $now ) {
		$lock = $this->acquire_lock( 'reconcile' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$rows   = (array) $this->state_option( self::RECONCILE );
			$claims = [];
			foreach ( $rows as $id => &$row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( 'processing' === ( $row['reconcile_state'] ?? '' ) && $now >= (int) ( $row['claim_until'] ?? 0 ) ) {
					$row['reconcile_state'] = 'pending';
					unset( $row['claim_id'], $row['claim_until'] );
				}
				if ( 'pending' !== ( $row['reconcile_state'] ?? '' ) || $now < (int) ( $row['next_attempt_at'] ?? 0 ) ) {
					continue;
				}
				$row['reconcile_state'] = 'processing';
				$row['claim_id']        = InstallationIdentity::base64url( random_bytes( 18 ) );
				$row['claim_until']     = $now + 300;
				$claims[ (string) $id ] = $row;
			}
			unset( $row );
			if ( [] !== $claims && ! $this->save( self::RECONCILE, $rows ) ) {
				return self::reconcile_claim_failed_error();
			}
			return $claims;
		} finally {
			$this->release_lock( 'reconcile' );
		}
	}

	/** Persist one claimed row outcome without overwriting rows enqueued by another worker. */
	private function finish_reconcile_claim( string $id, string $claim_id, int $now, string $outcome ): bool {
		$lock = $this->acquire_lock( 'reconcile' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = (array) $this->state_option( self::RECONCILE );
			if ( ! isset( $rows[ $id ] ) || ! is_array( $rows[ $id ] ) || ! hash_equals( $claim_id, (string) ( $rows[ $id ]['claim_id'] ?? '' ) ) ) {
				return false;
			}
			if ( 'resolved' === $outcome ) {
				unset( $rows[ $id ] );
				return $this->save( self::RECONCILE, $rows );
			}
			$row                    = $rows[ $id ];
			$row['reconcile_state'] = 'pending';
			$row['attempts']        = (int) ( $row['attempts'] ?? 0 ) + 1;
			$row['last_attempt_at'] = $now;
			$row['error']           = $outcome;
			if ( 'local_cleanup_failed' === $outcome ) {
				$row['action']                = 'local_cleanup';
				$row['credential_ciphertext'] = '';
				$row['next_attempt_at']       = $now + 120;
			} else {
				$row['next_attempt_at'] = $now + min( 3600, 60 * ( 2 ** min( 6, $row['attempts'] ) ) );
			}
			unset( $row['claim_id'], $row['claim_until'] );
			$rows[ $id ] = $row;
			return $this->save( self::RECONCILE, $rows );
		} finally {
			$this->release_lock( 'reconcile' );
		}
	}

	public function reconcile_statuses(): array {
		$output = [];
		foreach ( $this->state_option( self::RECONCILE ) as $row ) {
			if ( is_array( $row ) ) {
				unset( $row['credential_ciphertext'] );
				unset( $row['admin_reason_sha256'] );
				unset( $row['claim_id'], $row['claim_until'] );
				if ( 'processing' === ( $row['reconcile_state'] ?? '' ) ) {
					$row['reconcile_state'] = 'pending';
				}
				$output[] = $row;
			}
		}
		foreach ( $this->state_option( self::UNCERTAIN ) as $row ) {
			if ( is_array( $row ) ) {
				unset( $row['invitation_token_sha256'] );
				$row['kind'] = 'uncertain_accept';
				$output[]    = $row;
			}
		}
		return $output;
	}

	public function save_uncertain_accept( string $origin, string $invitation_id, string $token, int $now ): bool {
		$rows                   = $this->state_option( self::UNCERTAIN );
		$rows[ $invitation_id ] = [ 'invitation_id' => $invitation_id, 'hub_origin' => $origin, 'invitation_token_sha256' => hash( 'sha256', $token ), 'spoke_installation_uuid' => InstallationIdentity::uuid(), 'reconcile_state' => 'manual_recovery', 'created_at' => $now ];
		return $this->save( self::UNCERTAIN, $rows );
	}

	public function clear_uncertain_accept( string $invitation_id ): bool {
		$rows = $this->state_option( self::UNCERTAIN );
		unset( $rows[ $invitation_id ] );
		return $this->save( self::UNCERTAIN, $rows );
	}

	/** Clear only after an administrator has confirmed that the Hub orphan is revoked. */
	public function resolve_uncertain_accept( string $invitation_id, int $now, string $reason, string $resolution = 'hub_link_revoked' ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows = $this->state_option( self::UNCERTAIN );
			if ( ! isset( $rows[ $invitation_id ] ) ) {
				return false;
			}
			if ( ! in_array( $resolution, [ 'hub_link_revoked', 'local_link_active' ], true ) || ( 'local_link_active' === $resolution && ! $this->has_active_spoke_link() ) ) {
				return false;
			}
			$previous      = $rows;
			$previous_role = $this->state_option( self::ROLE );
			unset( $rows[ $invitation_id ] );
			if ( ! $this->save( self::UNCERTAIN, $rows ) ) {
				return false;
			}
			if ( 'spoke-reserved' === ( $previous_role['role'] ?? '' ) && ! $this->save( self::ROLE, [] ) ) {
				$this->save( self::UNCERTAIN, $previous );
				return false;
			}
			if ( ! $this->audit( 'spoke.uncertain_accept.resolved', $invitation_id, $now, $reason, 'admin' ) ) {
				$this->save( self::UNCERTAIN, $previous );
				$this->save( self::ROLE, $previous_role );
				return false;
			}
			return true;
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}
}
