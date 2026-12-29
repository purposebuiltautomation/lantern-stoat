<?php
/**
 * Plugin Name: Lantern Stoat
 * Description: Record a private reference for each successful submission on one WPForms quote form and track missed pickups in the paid team inbox.
 * Version: 0.2.4
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: wpforms-lite
 * Author: PurposeBuiltAutomation
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: lantern-stoat
 *
 * @package LanternStoat
 */

defined( 'ABSPATH' ) || exit;
define( 'LANTERN_STOAT_VERSION', '0.2.4' );
require_once __DIR__ . '/subscription.php';

/**
 * Activation and silent updates use the same storage check.
 */
function lantern_stoat_activate() {
	if ( is_multisite() ) {
		wp_die( esc_html__( 'Lantern Stoat requires a single-site WordPress installation.', 'lantern-stoat' ) );
	}
	if ( ! lantern_stoat_upgrade_storage() ) {
		wp_die( esc_html( lantern_stoat_storage_error() ) );
	}
}
register_activation_hook( __FILE__, 'lantern_stoat_activate' );

/**
 * Give administrators a recovery path without exposing database errors or keys.
 *
 * @return string
 */
function lantern_stoat_storage_error() {
	return __( 'Lantern Stoat could not verify local storage. Capture and sharing are paused. Check database permissions and restore any incomplete subscription details from a matching backup, then retry.', 'lantern-stoat' );
}

/**
 * The small, autoloaded marker is the only steady-state check. A linked
 * reinstall needs an empty table, without restoring deleted data or consent.
 *
 * @return bool Whether it is safe to start capture and subscription controls.
 */
function lantern_stoat_upgrade_storage() {
	global $wpdb;

	$wpdb->last_error = '';
	$version          = get_option( 'lantern_stoat_storage_version' );
	if ( '1' === $version ) {
		return true;
	}
	if ( $wpdb->last_error ) {
		return false;
	}

	$suppressed = $wpdb->suppress_errors();
	try {
		if ( ! lantern_stoat_prepare_receipts( 'reinstall' === $version ) ) {
			return false;
		}
		if ( 'reinstall' !== $version && ! lantern_stoat_migrate_options() ) {
			return false;
		}
		update_option( 'lantern_stoat_storage_version', '1', true );
		return '1' === get_option( 'lantern_stoat_storage_version' );
	} finally {
		$wpdb->suppress_errors( $suppressed );
	}
}

/**
 * Create the site-local store or check the table left by 0.2.3.
 *
 * @param string $table Site-prefixed receipts table.
 * @return bool Whether the store can record and deduplicate receipts.
 */
function lantern_stoat_ensure_table( $table ) {
	global $wpdb;

	$collate = $wpdb->get_charset_collate();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Create the plugin table only during installation or migration.
	$created = $wpdb->query(
		$wpdb->prepare(
			"CREATE TABLE IF NOT EXISTS %i (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reference char(36) NOT NULL,
			form_id bigint(20) unsigned NOT NULL,
			created_gmt datetime NOT NULL,
			handoff varchar(24) NOT NULL,
			native_mail varchar(24) NOT NULL DEFAULT 'unobserved',
			PRIMARY KEY  (id),
			UNIQUE KEY reference (reference)
			) $collate", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Charset and collation come from wpdb.
			$table
		)
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An existing table must expose all six columns, even when empty.
	if ( false === $created || false === $wpdb->query( $wpdb->prepare( 'SELECT id, reference, form_id, created_gmt, handoff, native_mail FROM %i LIMIT 0', $table ) ) ) {
		return false;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Replay protection relies on a unique, full UUID index.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ) );
	if ( ! is_array( $rows ) ) {
		return false;
	}
	$index = array_values(
		array_filter(
			$rows,
			static function ( $row ) {
				return isset( $row->Key_name ) && 'reference' === (string) $row->Key_name;
			}
		)
	);
	return 1 === count( $index )
		&& isset( $index[0]->Non_unique ) && '0' === (string) $index[0]->Non_unique
		&& isset( $index[0]->Column_name ) && 'reference' === (string) $index[0]->Column_name
		&& empty( $index[0]->Sub_part );
}

/**
 * Merge by immutable reference. Leave the source intact, even after success.
 *
 * @param bool $reinstall Whether uninstall already retired the legacy data.
 * @return bool Whether the table is ready and all legacy references are present.
 */
function lantern_stoat_prepare_receipts( $reinstall ) {
	global $wpdb;

	$table  = $wpdb->prefix . 'lantern_stoat_receipts';
	$legacy = $wpdb->prefix . 'leadflow_guard_receipts';
	if ( ! lantern_stoat_ensure_table( $table ) ) {
		return false;
	}
	if ( $reinstall ) {
		return true;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Probe just the previous site-specific table.
	$found = $wpdb->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legacy ) ) );
	if ( 0 === $found ) {
		return true;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read back the exact name from the preceding SHOW (case-insensitive for lower_case_table_names=1).
	if ( 1 !== $found || 0 !== strcasecmp( $legacy, (string) $wpdb->get_var() ) ) {
		return false;
	}

	// Reserve every available original ID before allocating IDs for collisions
	// with different submissions already recorded by 0.2.3.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-time merge of plugin tables.
	$copied = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (id, reference, form_id, created_gmt, handoff, native_mail)
			SELECT src.id, src.reference, src.form_id, src.created_gmt, src.handoff, src.native_mail
			FROM %i src LEFT JOIN %i dst ON dst.reference = src.reference OR dst.id = src.id
			WHERE dst.id IS NULL ORDER BY src.id',
			$table,
			$legacy,
			$table
		)
	);
	if ( false === $copied ) {
		return false;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only UUIDs still missing after the ID-preserving pass.
	$merged = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (reference, form_id, created_gmt, handoff, native_mail)
			SELECT src.reference, src.form_id, src.created_gmt, src.handoff, src.native_mail
			FROM %i src INNER JOIN %i occupied ON occupied.id = src.id
			LEFT JOIN %i dst ON dst.reference = src.reference
			WHERE dst.id IS NULL ORDER BY src.id',
			$table,
			$legacy,
			$table,
			$table
		)
	);
	if ( false === $merged ) {
		return false;
	}
	// Equal table sizes alone cannot prove coverage. A failed count must also fail closed.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify the merge before advancing the marker.
	$missing = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i src LEFT JOIN %i dst ON dst.reference = src.reference WHERE dst.id IS NULL', $legacy, $table ) );
	return '0' === (string) $missing;
}

/**
 * Copy only missing or empty values, before Settings API sanitizers are attached.
 *
 * @return bool Whether each available value was retained or copied.
 */
function lantern_stoat_migrate_options() {
	global $wpdb;

	$binding  = array( 'site_key', 'billing_site', 'session' );
	$pending  = array();
	$conflict = false;
	foreach ( array_merge( array( 'settings', 'last_overflow' ), $binding ) as $suffix ) {
		$name             = 'lantern_stoat_' . $suffix;
		$wpdb->last_error = '';
		$current          = get_option( $name );
		if ( $wpdb->last_error ) {
			return false;
		}
		if ( 'settings' !== $suffix && isset( wp_load_alloptions()[ $name ] ) && ! wp_set_option_autoload( $name, false ) ) {
			return false;
		}
		$wpdb->last_error = '';
		$legacy           = get_option( 'leadflow_guard_' . $suffix );
		if ( $wpdb->last_error ) {
			return false;
		}
		if ( false === $legacy || '' === $legacy || array() === $legacy ) {
			continue;
		}
		if ( false === $current || '' === $current || array() === $current ) {
			$pending[ $suffix ] = $legacy;
		} elseif ( $current !== $legacy && in_array( $suffix, $binding, true ) ) {
			$conflict = true;
		}
	}
	// An interrupted 0.2.3 checkout may have created an unrelated key. Never
	// attach a legacy session to it. A complete newer binding wins as a unit.
	if ( $conflict && array_intersect( $binding, array_keys( $pending ) ) ) {
		return false;
	}
	foreach ( $pending as $suffix => $legacy ) {
		$name     = 'lantern_stoat_' . $suffix;
		$autoload = 'settings' === $suffix;
		$current  = get_option( $name );
		if ( false === $current ) {
			add_option( $name, $legacy, '', $autoload );
		} elseif ( '' === $current || array() === $current ) {
			update_option( $name, $legacy, $autoload );
		}
		if ( $legacy !== get_option( $name ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Current per-site settings.
 *
 * @return array
 */
function lantern_stoat_settings() {
	return wp_parse_args(
		get_option( 'lantern_stoat_settings', array() ),
		array(
			'form_id' => 0,
			'sync'    => 0,
		)
	);
}

/**
 * Observe transport only for notification attempts labeled by WPForms during this submission.
 * Nothing from the message, including recipients and errors, is retained in WordPress.
 */
final class Lantern_Stoat_Mail_Observation {
	/** @var array Reference to per-address counts, held only until the submission completes. */
	private static $attempts = array();

	/**
	 * Register the addresses WPForms will attempt for this notification.
	 *
	 * @param string $reference Server-side submission UUID.
	 * @param array  $addresses WPForms notification recipients.
	 */
	public static function expect( $reference, $addresses ) {
		foreach ( (array) $addresses as $address ) {
			$key = strtolower( trim( $address ) );
			if ( ! isset( self::$attempts[ $reference ][ $key ] ) ) {
				self::$attempts[ $reference ][ $key ] = array( 'expected' => 0, 'accepted' => 0, 'failed' => 0 );
			}
			++self::$attempts[ $reference ][ $key ]['expected'];
		}
	}

	/**
	 * Observe a WordPress mail transport success.
	 *
	 * @param array $mail WordPress mail attributes.
	 */
	public static function accepted( $mail ) {
		self::observe( $mail, 'accepted' );
	}

	/**
	 * Observe a WordPress mail transport failure.
	 *
	 * @param WP_Error $error Mail failure.
	 */
	public static function failed( $error ) {
		self::observe( $error->get_error_data( 'wp_mail_failed' ), 'failed' );
	}

	/**
	 * Match the native notification subject and intended recipient before recording a count.
	 *
	 * @param array|null $mail Mail attributes.
	 * @param string     $outcome Accepted or failed.
	 */
	private static function observe( $mail, $outcome ) {
		if ( empty( $mail['subject'] ) || ! preg_match( '/^\[LF-([a-f0-9-]{36})\] /', $mail['subject'], $match )
			|| ! isset( self::$attempts[ $match[1] ] ) ) {
			return;
		}
		foreach ( (array) ( $mail['to'] ?? array() ) as $address ) {
			$key = strtolower( trim( $address ) );
			if ( isset( self::$attempts[ $match[1] ][ $key ] ) ) {
				++self::$attempts[ $match[1] ][ $key ][ $outcome ];
			}
		}
	}

	/**
	 * Consume outcomes. A known failure wins; incomplete observation remains unknown.
	 *
	 * @param string $reference Server-side submission UUID.
	 * @return string
	 */
	public static function finish( $reference ) {
		$attempts = self::$attempts[ $reference ] ?? array();
		unset( self::$attempts[ $reference ] );
		$complete = ! empty( $attempts );
		foreach ( $attempts as $counts ) {
			if ( $counts['failed'] ) {
				return 'failed';
			}
			if ( $counts['expected'] !== $counts['accepted'] ) {
				$complete = false;
			}
		}
		return $complete ? 'accepted' : 'unobserved';
	}
}

/**
 * Generate identity inside WPForms' server-side submission context, even without entry storage.
 *
 * @param array $form The form loaded by WPForms from its database.
 * @return array
 */
function lantern_stoat_identify( $form ) {
	$config = lantern_stoat_settings();
	if ( ! empty( $form['id'] ) && (int) $config['form_id'] === (int) $form['id'] ) {
		$form['lantern_stoat_reference'] = wp_generate_uuid4();
	}
	return $form;
}

/**
 * Label the original notification so the business can locate the inquiry from the reference.
 *
 * @param array $email Notification attributes.
 * @param array $fields Unused.
 * @param array $entry Unused.
 * @param array $form Server-side form context.
 * @return array
 */
function lantern_stoat_label_email( $email, $fields, $entry, $form ) {
	if ( ! empty( $form['lantern_stoat_reference'] ) && wp_is_uuid( $form['lantern_stoat_reference'], 4 ) ) {
		Lantern_Stoat_Mail_Observation::expect( $form['lantern_stoat_reference'], $email['address'] ?? array() );
		$email['subject'] = '[LF-' . $form['lantern_stoat_reference'] . '] ' . $email['subject'];
	}
	return $email;
}

/**
 * Keep up to 250 unresolved requests independently from the latest 100 diagnostic receipts.
 * A merged ID can be newer than the receipt it identifies. Use submission
 * time for retention and break ties by ID, just as on the admin screen.
 */
function lantern_stoat_trim() {
	global $wpdb;
	$table = $wpdb->prefix . 'lantern_stoat_receipts';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue limit in the plugin-owned table.
	$queue_end = $wpdb->get_row( $wpdb->prepare( "SELECT created_gmt, id FROM %i WHERE handoff IN ('unconfirmed','failed') ORDER BY created_gmt, id LIMIT 1 OFFSET 249", $table ) );
	if ( $queue_end ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only transition entries still waiting when the queue limit is exceeded.
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE %i SET handoff = 'overflow' WHERE handoff IN ('unconfirmed','failed') AND (created_gmt > %s OR (created_gmt = %s AND id > %d))", $table, $queue_end->created_gmt, $queue_end->created_gmt, $queue_end->id ) );
		if ( $moved > 0 ) {
			update_option( 'lantern_stoat_last_overflow', current_time( 'mysql', true ), false );
		}
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Retain diagnostic history separately from the retry queue.
	$oldest = $wpdb->get_row( $wpdb->prepare( "SELECT created_gmt, id FROM %i WHERE handoff NOT IN ('unconfirmed','failed') ORDER BY created_gmt DESC, id DESC LIMIT 1 OFFSET 99", $table ) );
	if ( $oldest ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete expired diagnostic history only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE handoff NOT IN ('unconfirmed','failed') AND (created_gmt < %s OR (created_gmt = %s AND id < %d))", $table, $oldest->created_gmt, $oldest->created_gmt, $oldest->id ) );
	}
}

/**
 * Record one successful submission and optionally sync its operational receipt.
 *
 * @param array $fields Unused.
 * @param array $entry Unused.
 * @param array $form Server-side form context.
 * @return bool Whether this call saved a new local receipt.
 */
function lantern_stoat_capture( $fields, $entry, $form ) {
	global $wpdb;
	$config = lantern_stoat_settings();
	if ( empty( $form['id'] ) || (int) $config['form_id'] !== (int) $form['id']
		|| empty( $form['lantern_stoat_reference'] ) || ! wp_is_uuid( $form['lantern_stoat_reference'], 4 ) ) {
		return false;
	}

	$reference   = $form['lantern_stoat_reference'];
	$table       = $wpdb->prefix . 'lantern_stoat_receipts';
	$native_mail = Lantern_Stoat_Mail_Observation::finish( $reference );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The unique index gates dispatch of this occurrence in the plugin-owned table.
	$inserted = $wpdb->insert(
		$table,
		array(
			'reference'   => $reference,
			'form_id'     => (int) $form['id'],
			'created_gmt' => current_time( 'mysql', true ),
			'native_mail' => $native_mail,
			'handoff'     => $config['sync'] ? 'unconfirmed' : 'local',
		),
		array( '%s', '%d', '%s', '%s', '%s' )
	);
	if ( ! $inserted ) {
		// A replay is already accounted for. Never dispatch an unrecorded submission.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Distinguish a duplicate from a storage failure.
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT reference FROM %i WHERE reference = %s', $table, $reference ) );
		if ( $reference !== $existing ) {
			update_option( 'lantern_stoat_last_insert_failure', current_time( 'mysql', true ), false );
		}
		return false;
	}
	if ( $config['sync'] ) {
		lantern_stoat_sync_receipt( $reference, (int) $form['id'], $native_mail );
	} else {
		lantern_stoat_trim();
	}
	return true;
}

/**
 * Send the original immutable reference and keep the local transport receipt.
 *
 * @param string $reference UUID.
 * @param int    $form_id Form ID.
 * @param string $native_mail Native notification outcome.
 * @return bool Whether the remote service confirmed the matching reference.
 */
function lantern_stoat_sync_receipt( $reference, $form_id, $native_mail ) {
	global $wpdb;
	$config = lantern_stoat_settings();
	if ( ! $config['sync'] || (int) $config['form_id'] !== $form_id ) {
		return false;
	}
	$result = lantern_stoat_site_request(
		'record',
		array(
			'reference'   => $reference,
			'form_id'     => $form_id,
			'native_mail' => $native_mail,
		)
	);
	$ok = true === ( $result['ok'] ?? false ) && $reference === ( $result['reference'] ?? '' );
	if ( $ok ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Update the plugin-owned transport receipt.
		$wpdb->update( $wpdb->prefix . 'lantern_stoat_receipts', array( 'handoff' => 'synced' ), array( 'reference' => $reference ), array( '%s' ), array( '%s' ) );
	} else {
		// A slower duplicate response must never overwrite a confirmed sync.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Update only a pending receipt.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET handoff = 'failed' WHERE reference = %s AND handoff <> 'synced'", $wpdb->prefix . 'lantern_stoat_receipts', $reference ) );
	}
	lantern_stoat_trim();
	return $ok;
}

/**
 * WordPress can replace the plugin files without running the activation hook.
 * Keep the rest of the site running and retry on the next load after failure.
 */
function lantern_stoat_load() {
	if ( ! lantern_stoat_upgrade_storage() ) {
		add_action(
			'admin_notices',
			static function () {
				if ( current_user_can( 'manage_options' ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html( lantern_stoat_storage_error() ) . '</p></div>';
				}
			}
		);
		return;
	}
	add_filter( 'wpforms_process_before_form_data', 'lantern_stoat_identify' );
	add_filter( 'wpforms_entry_email_atts', 'lantern_stoat_label_email', 10, 4 );
	add_action( 'wp_mail_succeeded', array( 'Lantern_Stoat_Mail_Observation', 'accepted' ) );
	add_action( 'wp_mail_failed', array( 'Lantern_Stoat_Mail_Observation', 'failed' ) );
	add_action( 'wpforms_process_complete', 'lantern_stoat_capture', 10, 3 );
	if ( is_admin() ) {
		add_action( 'admin_post_lantern_stoat_checkout', 'lantern_stoat_start_checkout' );
		require_once __DIR__ . '/admin.php';
	}
}
if ( ! is_multisite() ) {
	add_action( 'plugins_loaded', 'lantern_stoat_load', 0 );
}
