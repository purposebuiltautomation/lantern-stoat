<?php
/**
 * Delete Lantern Stoat's site-specific settings and source receipts.
 *
 * @package LanternStoat
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
global $wpdb;

$wpdb->last_error       = '';
$lantern_stoat_migrated = '1' === get_option( 'lantern_stoat_storage_version' );
if ( $wpdb->last_error ) {
	return;
}
$wpdb->last_error     = '';
$lantern_stoat_linked = get_option( 'lantern_stoat_session', '' );
if ( $wpdb->last_error ) {
	return;
}

// Recreate the canonical table on reinstall without reimporting a retained
// backup (in particular, its old sharing consent). Set this before deletion.
if ( $lantern_stoat_migrated && ! update_option( 'lantern_stoat_storage_version', 'reinstall', true ) ) {
	return;
}
delete_option( 'lantern_stoat_settings' );
delete_option( 'lantern_stoat_last_overflow' );
delete_option( 'lantern_stoat_last_insert_failure' );
// Keep only the binding for an existing checkout/subscription. The admin can permanently unlink before deleting.
if ( ! $lantern_stoat_linked ) {
	delete_option( 'lantern_stoat_session' );
	delete_option( 'lantern_stoat_site_key' );
	delete_option( 'lantern_stoat_billing_site' );
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall removes only the dedicated plugin table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'lantern_stoat_receipts' ) );

// Never discard the source of an incomplete migration or a separate billing link.
if ( $lantern_stoat_migrated && ! $lantern_stoat_linked && ! get_option( 'leadflow_guard_session', '' ) && ! $wpdb->last_error ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Unlinked, verified legacy copy on this site only.
	$lantern_stoat_removed = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'leadflow_guard_receipts' ) );
	if ( false !== $lantern_stoat_removed ) {
		foreach ( array( 'settings', 'last_overflow', 'site_key', 'session', 'billing_site' ) as $lantern_stoat_suffix ) {
			delete_option( 'leadflow_guard_' . $lantern_stoat_suffix );
			// A leftover option must never restore an old sharing choice on reinstall.
			if ( false !== get_option( 'leadflow_guard_' . $lantern_stoat_suffix ) || $wpdb->last_error ) {
				return;
			}
		}
		delete_option( 'lantern_stoat_storage_version' );
	}
}
