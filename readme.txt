=== WPBridge ===
Contributors: wenpai
Tags: updates, mirror, plugin updates, theme updates, bridge
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WPBridge lets administrators configure and prioritize external update sources for WordPress plugins and themes.

== Description ==

WPBridge provides source registration, per-plugin and per-theme routing, vendor connections, update caching, version locks, backups, rollback, an opt-in REST API, WP-CLI commands, and Site Health diagnostics.

The plugin uses an external Update URI and is distributed through WenPai infrastructure; it is not intended for the WordPress.org plugin directory in its current form.

== Installation ==

1. Upload the `wpbridge` directory to `/wp-content/plugins/`.
2. Activate WPBridge in WordPress.
3. Open WPBridge in the administrator menu and configure trusted update sources.

== Frequently Asked Questions ==

= Does WPBridge require a paid license for local update sources? =

No. All local update source management, routing, version locking, and rollback snapshot capabilities are free and unrestricted.

= How does WPBridge protect against broken or tampered updates? =

WPBridge verifies Ed25519 package signatures when configured, validates public DNS addresses to prevent SSRF, guards against Zip Slip archives, and creates atomic local snapshots before replacing plugin or theme directories.

= Can I assign different update sources to individual plugins or themes? =

Yes. You can configure global source priority and override the preferred update channel for any individual plugin or theme, with automatic fallback if a source is unavailable.

== Screenshots ==

1. Overview dashboard showing extension source distribution, update queue, and route priority.
2. Update Sources tab for connecting authorized commercial stores, WenPai open-source channel, and FAIR federated sources.
3. Settings tab for configuring package signature verification, pre-upgrade automatic backups, cache TTL, and timeouts.

== Changelog ==

= 1.4.0 =
* Adopt `wenpai-admin-ui` v0.18.8 and `wenpai-plugin-core` v0.4.5 dual-kernel architecture with a unified 4-tab + Help admin layout, pure design tokens, and a native WPCY unlock gate for FAIR sources.
* Merge authorized mall sources and open/custom update sources into a unified Sources tab while preserving WooCommerce API Manager (WC AM) and AutoMatcher compatibility.
* Remove legacy in-site Hub-Spoke package distribution, Bridge API key tab, and subscription tier gates so all local update management capabilities remain free and unrestricted.
* Register WordPress 6.9+ `wpbridge/status` Ability, `EcoServiceGuard` protection, Multisite M1 option storage, `SuiteRegistrar` telemetry hooks, demo fixtures, and contextual WPBee integration slots.
* Make rollback transitions atomic and symlink-safe, remediate auth/download/Zip Slip/circuit-breaker audit findings, and update `paragonie/sodium_compat` to resolve GHSA-w8p5-4444-rwh5.
* Defer routine `admin_init` update HTTP checks to async cron and use O(1) Redis/Memcached-safe cache generation keys for invalidation.
* Modularize `WPBridge_Updater` and `WooCommerceVendor` into focused traits, refresh `languages/wpbridge.pot`, align WordPress 6.2 to 7.2 compatibility, and fix release packaging.

= 1.3.0 =
* Promote the hub-spoke credential/authorization architecture, protected update grants, and artifact Ed25519 signing/keyring verification to a minor release (previously staged under 1.2.4).
* No functional change from the 1.2.4 candidate; version level corrected to reflect the feature-scope additions.

= 1.2.4 =
* Validate and pin public DNS addresses on every remote request and redirect hop.
* Replace backups atomically and restore the previous directory when a swap fails.
* Add multisite new-site initialization and deletion/uninstall cleanup.
* Support encryption-key rotation and fail closed when stored credentials cannot be decrypted.
* Harden migrations, administrator input handling, PHP 7.4 compatibility, and private-release checks.

= 1.2.3 =
* Keep the self-updater class unique to avoid collisions with other WenPai plugins.
* Harden updater response handling and source data migration.
* Improve uninstall cleanup and test coverage.
