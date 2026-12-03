<?php
/**
 * Spoke-side link lifecycle, source provisioning, and cleanup helpers.
 *
 * @package WPBridge
 */

declare(strict_types=1);

namespace WPBridge\HubSpoke;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Spoke-side encrypted link persistence, rotation, and unlink helpers for HubSpokeStore. */
trait SpokeLinkTrait {

	/** Persist the one reusable credential only on the Spoke, under AEAD. */
	public function save_spoke_link( string $hub_origin, array $response, int $now ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			if ( $this->has_active_hub_state() || CredentialBoundary::has_upstream_credentials() ) {
				return false;
			}
			$credential = (string) ( $response['link_credential'] ?? '' );
			if ( ! self::valid_link_credential( $credential ) ) {
				return false;
			}
			$ciphertext = CredentialEnvelope::encrypt( $credential, (string) $response['link_id'], $hub_origin );
			if ( '' === $ciphertext ) {
				return false;
			}
			$rows          = (array) $this->state_option( self::SPOKE_LINKS );
			$previous_rows = $rows;
			$rows[ (string) $response['link_id'] ] = [
				'link_id'                      => (string) $response['link_id'],
				'hub_origin'                   => $hub_origin,
				'credential_ciphertext'        => $ciphertext,
				'key_version'                  => CredentialEnvelope::version( $ciphertext ),
				'hub_public_key_fingerprint'   => (string) ( $response['hub_public_key_fingerprint'] ?? '' ),
				'spoke_public_key_fingerprint' => hash( 'sha256', (string) InstallationIdentity::base64url_decode( InstallationIdentity::public_key() ) ),
				'scopes'                       => $response['scopes'],
				'slug_allowlist'               => $response['slug_allowlist'],
				'runtime_blog_id'              => is_multisite() ? get_current_blog_id() : 0,
				'status'                       => 'active',
				'created_at'                   => $now,
			];
			if ( ! $this->save( self::SPOKE_LINKS, $rows ) ) {
				return false;
			}
			if ( ! $this->provision_spoke_sources( (string) $response['link_id'], $hub_origin, (array) $response['slug_allowlist'] ) ) {
				if ( ! $this->save( self::SPOKE_LINKS, $previous_rows ) ) {
					$this->mark_spoke_inconsistent( (string) $response['link_id'], $now );
				}
				return false;
			}
			if ( ! $this->save( self::ROLE, [ 'role' => 'spoke-active', 'link_id' => (string) $response['link_id'], 'updated_at' => $now ] ) ) {
				$this->save( self::SPOKE_LINKS, $previous_rows );
				$this->disable_spoke_sources( (string) $response['link_id'] );
				return false;
			}
			if ( ! $this->audit( 'spoke.link.saved', (string) $response['link_id'], $now ) ) {
				$this->unlink_spoke_state_locked( (string) $response['link_id'], $previous_rows, $now );
				return false;
			}
			return true;
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** Atomically reserve the installation role before contacting a Hub. */
	public function reserve_spoke_role( int $now ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$this->cleanup_expired_role_locked( $now );
			if ( [] !== $this->state_option( self::RECONCILE ) || [] !== $this->state_option( self::UNCERTAIN ) || [] !== $this->state_option( self::ROLE ) || $this->has_active_hub_state( $now ) || $this->has_active_spoke_link() ) {
				return false;
			}
			$role = $this->state_option( self::ROLE );
			if ( 'spoke-reserved' === ( $role['role'] ?? '' ) && $now < (int) ( $role['expires_at'] ?? 0 ) ) {
				return false;
			}
			return $this->save( self::ROLE, [ 'role' => 'spoke-reserved', 'expires_at' => $now + 300, 'updated_at' => $now ] );
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	public function release_spoke_reservation(): void {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return;
		}
		try {
			$role = $this->state_option( self::ROLE );
			if ( 'spoke-reserved' === ( $role['role'] ?? '' ) ) {
				$this->save( self::ROLE, [] );
			}
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	/** Whether this installation is already an active Spoke. */
	public function has_active_spoke_link(): bool {
		foreach ( (array) $this->state_option( self::SPOKE_LINKS ) as $row ) {
			if ( is_array( $row ) && 'active' === ( $row['status'] ?? '' ) && ! empty( $row['credential_ciphertext'] ) ) {
				return true;
			}
		}
		return false;
	}

	private function spoke_link_is_revoked( string $link_id ): bool {
		$row = $this->state_option( self::SPOKE_LINKS )[ $link_id ] ?? null;
		return is_array( $row ) && 'revoked' === ( $row['status'] ?? '' ) && '' === (string) ( $row['credential_ciphertext'] ?? '' );
	}

	/** @return array<string,mixed>|null */
	public function active_spoke_link( string $link_id = '' ): ?array {
		foreach ( (array) $this->state_option( self::SPOKE_LINKS ) as $id => $row ) {
			if ( is_array( $row ) && 'active' === ( $row['status'] ?? '' ) && ( '' === $link_id || hash_equals( $link_id, (string) $id ) ) ) {
				$row['credential'] = CredentialEnvelope::decrypt( (string) $row['credential_ciphertext'], (string) $row['link_id'], (string) $row['hub_origin'] );
				return '' === $row['credential'] ? null : $row;
			}
		}
		return null;
	}

	/** Apply a one-time rotated credential on the Spoke. */
	public function apply_spoke_rotation( string $link_id, string $credential, int $now ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) || ! self::valid_link_credential( $credential ) ) {
			return false;
		}
		try {
			$rows     = (array) $this->state_option( self::SPOKE_LINKS );
			$previous = $rows;
			$row      = $rows[ $link_id ] ?? null;
			if ( ! is_array( $row ) || 'active' !== $row['status'] ) {
				return false;
			}
			$ciphertext = CredentialEnvelope::encrypt( $credential, $link_id, (string) $row['hub_origin'] );
			if ( '' === $ciphertext ) {
				return false;
			}
			$row['credential_ciphertext'] = $ciphertext;
			$row['key_version']           = CredentialEnvelope::version( $ciphertext );
			$row['rotated_at']            = $now;
			$rows[ $link_id ]             = $row;
			if ( ! $this->save( self::SPOKE_LINKS, $rows ) || ! $this->audit( 'spoke.link.rotated', $link_id, $now ) ) {
				$this->save( self::SPOKE_LINKS, $previous );
				return false;
			}
			return true;
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	public function unlink_spoke( string $link_id, int $now ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			$rows             = (array) $this->state_option( self::SPOKE_LINKS );
			$previous_rows    = $rows;
			$previous_sources = $this->runtime_option( 'wpbridge_source_registry' );
			$previous_role    = $this->state_option( self::ROLE );
			if ( ! isset( $rows[ $link_id ] ) ) {
				return false;
			}
			$rows[ $link_id ]['credential_ciphertext'] = '';
			$rows[ $link_id ]['status']                = 'revoked';
			$rows[ $link_id ]['revoked_at']            = $now;
			if ( ! $this->save( self::SPOKE_LINKS, $rows ) ) {
				return false;
			}
			if ( ! $this->disable_spoke_sources( $link_id ) ) {
				$links_rolled_back   = $this->save( self::SPOKE_LINKS, $previous_rows );
				$sources_rolled_back = $this->save( 'wpbridge_source_registry', $previous_sources );
				$rolled_back         = $links_rolled_back && $sources_rolled_back;
				if ( ! $rolled_back ) {
					$this->mark_spoke_inconsistent( $link_id, $now );
				}
				return false;
			}
			if ( ! $this->save( self::ROLE, [] ) ) {
				$this->save( self::SPOKE_LINKS, $previous_rows );
				$this->save( 'wpbridge_source_registry', $previous_sources );
				return false;
			}
			if ( ! $this->audit( 'spoke.link.unlinked', $link_id, $now ) ) {
				$this->save( self::SPOKE_LINKS, $previous_rows );
				$this->save( 'wpbridge_source_registry', $previous_sources );
				$this->save( self::ROLE, $previous_role );
				return false;
			}
			return true;
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	private function mark_spoke_remote_revoked( string $link_id, int $now ): bool {
		$rows = $this->state_option( self::SPOKE_LINKS );
		if ( ! isset( $rows[ $link_id ] ) ) {
			return false;
		}
		$rows[ $link_id ]['credential_ciphertext'] = '';
		$rows[ $link_id ]['status']                = 'revoked';
		$rows[ $link_id ]['revoked_at']            = $now;
		return $this->save( self::SPOKE_LINKS, $rows );
	}

	/** Remote authority is gone: wipe first, then cleanup without restoring credential. */
	public function finalize_remote_revoke( string $link_id, int $now, string $admin_reason = '', string $admin_reason_hash = '' ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			if ( ! $this->mark_spoke_remote_revoked( $link_id, $now ) ) {
				return false;
			}
			return $this->cleanup_revoked_spoke_locked( $link_id, $now, $admin_reason, $admin_reason_hash );
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	private function cleanup_revoked_spoke( string $link_id, int $now, string $reason = '', string $reason_hash = '' ): bool {
		$lock = $this->acquire_lock( 'hub-lifecycle' );
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		try {
			return $this->cleanup_revoked_spoke_locked( $link_id, $now, $reason, $reason_hash );
		} finally {
			$this->release_lock( 'hub-lifecycle' );
		}
	}

	private function cleanup_revoked_spoke_locked( string $link_id, int $now, string $reason = '', string $reason_hash = '' ): bool {
		$previous_role = $this->state_option( self::ROLE );
		if ( ! $this->disable_spoke_sources( $link_id ) || ! $this->save( self::ROLE, [] ) ) {
			return false;
		}
		if ( ! $this->audit( 'spoke.link.unlinked', $link_id, $now, $reason, 'admin', $reason_hash ) ) {
			$this->save( self::ROLE, $previous_role );
			return false;
		}
		return true;
	}

	/** @return array<int,array<string,mixed>> */
	public function spoke_statuses(): array {
		$output = [];
		foreach ( (array) $this->state_option( self::SPOKE_LINKS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			unset( $row['credential_ciphertext'] );
			$output[] = $row;
		}
		return $output;
	}

	private function provision_spoke_sources( string $link_id, string $origin, array $slugs ): bool {
		$sources           = $this->runtime_option( 'wpbridge_source_registry' );
		$previous_sources  = $sources;
		$previous_defaults = $this->runtime_option( 'wpbridge_defaults' );
		$source_keys       = [];
		foreach ( $slugs as $slug ) {
			$id            = 'hub-spoke-' . substr( str_replace( '-', '', $link_id ), 0, 12 ) . '-' . $slug;
			$source_keys[] = $id;
			$found         = false;
			foreach ( $sources as &$source ) {
				if ( is_array( $source ) && ( $source['source_key'] ?? '' ) === $id ) {
					$source['enabled'] = true;
					$found             = true;
					break;
				}
			}
			unset( $source );
			if ( ! $found ) {
				$sources[] = [ 'source_key' => $id, 'name' => 'WPBridge Hub: ' . $slug, 'type' => 'hub_spoke', 'api_url' => $origin, 'slug' => $slug, 'enabled' => true, 'default_priority' => 5, 'auth_type' => 'none', 'auth_secret_ref' => '', 'signature_required' => true, 'artifact_public_keys' => [], 'metadata' => [ 'spoke_link_id' => $link_id ] ];
			}
		}
		$saved                       = $this->save_runtime_option( 'wpbridge_source_registry', $sources );
		$defaults                    = $previous_defaults;
		$plugin                      = is_array( $defaults['plugin'] ?? null ) ? $defaults['plugin'] : [];
		$order                       = array_values( array_unique( array_merge( $source_keys, (array) ( $plugin['source_order'] ?? [ 'wporg' ] ) ) ) );
		$plugin['source_order']      = $order;
		$plugin['fallback_to_wporg'] = true;
		$defaults['plugin']          = $plugin;
		if ( ! $saved ) {
			return false;
		}
		if ( ! $this->save( 'wpbridge_defaults', $defaults ) ) {
			$this->save( 'wpbridge_source_registry', $previous_sources );
			$this->save( 'wpbridge_defaults', $previous_defaults );
			return false;
		}
		return true;
	}

	private function disable_spoke_sources( string $link_id ): bool {
		$rows            = (array) $this->state_option( self::SPOKE_LINKS );
		$runtime_blog_id = (int) ( $rows[ $link_id ]['runtime_blog_id'] ?? 0 );
		$switched        = is_multisite() && $runtime_blog_id > 0 && get_current_blog_id() !== $runtime_blog_id;
		if ( $switched ) {
			switch_to_blog( $runtime_blog_id );
		}
		try {
			$sources = $this->runtime_option( 'wpbridge_source_registry' );
			foreach ( $sources as &$source ) {
				if ( is_array( $source ) && 'hub_spoke' === ( $source['type'] ?? '' ) && $link_id === ( $source['metadata']['spoke_link_id'] ?? '' ) ) {
					$source['enabled'] = false;
				}
			}
			unset( $source );
			return $this->save_runtime_option( 'wpbridge_source_registry', $sources );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	private function unlink_spoke_state_locked( string $link_id, array $previous_rows, int $now ): void {
		$this->save( self::SPOKE_LINKS, $previous_rows );
		$this->disable_spoke_sources( $link_id );
		$this->save( self::ROLE, [ 'role' => 'spoke-reserved', 'expires_at' => $now + 300, 'updated_at' => $now ] );
	}

	private function mark_spoke_inconsistent( string $link_id, int $now ): void {
		$rows = (array) $this->state_option( self::SPOKE_LINKS );
		if ( isset( $rows[ $link_id ] ) ) {
			$rows[ $link_id ]['status']                = 'revoked';
			$rows[ $link_id ]['error']                 = 'storage_inconsistent';
			$rows[ $link_id ]['credential_ciphertext'] = '';
			$rows[ $link_id ]['failed_at']             = $now;
			$this->save( self::SPOKE_LINKS, $rows );
		}
	}
}
