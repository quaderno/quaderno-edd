<?php
/**
 * Audit and clean up order meta polluted by the "edd_user_profile_updated" bug
 * (Quaderno for EDD 1.36.0 - 1.38.1).
 *
 * THE BUG
 * When a logged-in customer saved their EDD profile, their Tax ID and Business
 * Name were written as order meta of the order whose ID equals the customer's
 * WordPress USER ID, even if that order did not exist yet. When another
 * customer later got that order ID, the invoice was issued with the first
 * customer's data. Because edd_quaderno_get_payment_meta() reads the FIRST
 * meta row, the polluted row won over the real one stored at checkout.
 *
 * WHAT THIS SCRIPT DOES
 * - Default (dry run): read-only. Prints a CSV report to stdout; summary to stderr.
 * - "fix": deletes the polluted order meta rows (after saving them to a backup
 *   CSV) and restores the order's customer meta if it still holds the polluted
 *   value.
 * - It NEVER talks to Quaderno. Invoices already issued must be corrected
 *   separately (credit note + new invoice).
 * - The report contains customer data: keep it private.
 *
 * HOW A POLLUTED ROW IS RECOGNISED
 * For order N it looks at the WordPress user with ID N (the one who triggered
 * the bug). A row is polluted when:
 *   - the order does not belong to that user, and
 *   - the row's value equals what that user's EDD customer record holds, and
 *   - the order has another row with a different value (the real one).
 * Anything less certain is reported as "review" and is never changed.
 *
 * USAGE (requires WP-CLI; run a database backup first)
 *   wp eval-file tools/cleanup-business-meta.php > report.csv
 *   wp eval-file tools/cleanup-business-meta.php fix /safe/path/backup.csv
 *
 * Note: "fix" flushes the object cache once when it finishes.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Classify the meta rows of one key of one order.
 *
 * @param array       $rows         Rows ordered by meta_id: [ ['meta_id' => int, 'value' => string], ... ]
 * @param string|null $source_value Value held by the customer of user ID = order ID (null if unknown)
 * @return array|null null when the order looks fine, otherwise
 *                    [ 'status' => 'fixable'|'review', 'bogus' => rows, 'kept' => rows ]
 */
function quaderno_edd_classify_meta_rows( $rows, $source_value ) {
	$values = array_map( 'strval', array_column( $rows, 'value' ) );

	// A single row: only suspicious if it carries the other user's (non-empty) data
	if ( count( $rows ) === 1 ) {
		if ( $source_value !== null && $values[0] !== '' && $values[0] === (string) $source_value ) {
			return array( 'status' => 'review', 'bogus' => $rows, 'kept' => array() );
		}
		return null;
	}

	// Several rows that all agree: nothing to fix
	if ( count( array_unique( $values ) ) === 1 ) {
		return null;
	}

	// We cannot tell which row is wrong without the other user's data
	if ( $source_value === null ) {
		return array( 'status' => 'review', 'bogus' => array(), 'kept' => $rows );
	}

	$bogus = array();
	$kept  = array();
	foreach ( $rows as $row ) {
		if ( (string) $row['value'] === (string) $source_value ) {
			$bogus[] = $row;
		} else {
			$kept[] = $row;
		}
	}

	if ( empty( $bogus ) || empty( $kept ) ) {
		return array( 'status' => 'review', 'bogus' => $bogus, 'kept' => $kept );
	}

	return array( 'status' => 'fixable', 'bogus' => $bogus, 'kept' => $kept );
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

global $wpdb, $args;

if ( ! function_exists( 'edd_get_order' ) || ! function_exists( 'edd_get_customer_by' ) ) {
	WP_CLI::error( 'Easy Digital Downloads 3.x is required.' );
}

$apply       = isset( $args[0] ) && $args[0] === 'fix';
$backup_path = $apply ? ( isset( $args[1] ) ? $args[1] : '' ) : '';
$keys        = array( 'tax_id', 'business_name' );

if ( $apply && empty( $backup_path ) ) {
	WP_CLI::error( 'Usage: wp eval-file tools/cleanup-business-meta.php fix /path/to/backup.csv' );
}
if ( $apply && file_exists( $backup_path ) ) {
	WP_CLI::error( "Backup file already exists, refusing to overwrite: $backup_path" );
}

// Load every tax_id / business_name row, oldest first
$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
$meta_rows    = $wpdb->get_results( $wpdb->prepare(
	"SELECT meta_id, edd_order_id, meta_key, meta_value
	 FROM {$wpdb->edd_ordermeta}
	 WHERE meta_key IN ($placeholders)
	 ORDER BY edd_order_id ASC, meta_id ASC",
	$keys
) );

$by_order = array();
foreach ( $meta_rows as $r ) {
	$by_order[ (int) $r->edd_order_id ][ $r->meta_key ][] = array(
		'meta_id' => (int) $r->meta_id,
		'value'   => (string) $r->meta_value,
	);
}

$report  = array();
$backup  = array();
$actions = array();

foreach ( $by_order as $order_id => $by_key ) {
	// The bug needs a WordPress user whose ID equals the order ID
	$user = get_userdata( $order_id );
	if ( ! $user ) {
		continue;
	}

	$order = edd_get_order( $order_id );
	if ( ! $order ) {
		continue;
	}

	// An order placed by that very user is legitimate
	$order_customer = edd_get_customer( $order->customer_id );
	if ( $order_customer && (int) $order_customer->user_id === $order_id ) {
		continue;
	}

	$source = edd_get_customer_by( 'user_id', $order_id );

	foreach ( $by_key as $key => $rows ) {
		$source_value = $source ? (string) $source->get_meta( $key ) : null;
		$result       = quaderno_edd_classify_meta_rows( $rows, $source_value );
		if ( ! $result ) {
			continue;
		}

		$kept      = $result['kept'];
		$kept_row  = ! empty( $kept ) ? end( $kept ) : null;
		$kept_val  = $kept_row ? $kept_row['value'] : '';
		$bogus_val = ! empty( $result['bogus'] ) ? $result['bogus'][0]['value'] : '';

		$report[] = array(
			'order_id'            => $order_id,
			'order_date'          => $order->date_created,
			'order_customer'      => $order_customer ? $order_customer->email : '',
			'data_owner_user_id'  => $order_id,
			'data_owner_email'    => $user->user_email,
			'field'               => $key,
			'status'              => $result['status'],
			'polluted_value'      => $bogus_val,
			'correct_value'       => $result['status'] === 'fixable' ? $kept_val : '',
			'quaderno_invoice_id' => edd_get_order_meta( $order_id, '_quaderno_invoice_id', true ),
			'quaderno_url'        => edd_get_order_meta( $order_id, '_quaderno_url', true ),
		);

		if ( $apply && $result['status'] === 'fixable' ) {
			foreach ( $result['bogus'] as $row ) {
				$backup[] = array( $row['meta_id'], $order_id, $key, $row['value'] );
			}
			$actions[] = array(
				'order_id'   => $order_id,
				'customer'   => $order_customer,
				'key'        => $key,
				'bogus_ids'  => array_column( $result['bogus'], 'meta_id' ),
				'bogus_val'  => $bogus_val,
				'kept_val'   => $kept_val,
			);
		}
	}
}

// ---- CSV report to stdout ----
$out = fopen( 'php://stdout', 'w' );
fputcsv( $out, array( 'order_id', 'order_date', 'order_customer', 'data_owner_user_id', 'data_owner_email', 'field', 'status', 'polluted_value', 'correct_value', 'quaderno_invoice_id', 'quaderno_url' ) );
foreach ( $report as $line ) {
	fputcsv( $out, $line );
}
fclose( $out );

$fixable = count( array_filter( $report, function ( $l ) { return $l['status'] === 'fixable'; } ) );
$review  = count( $report ) - $fixable;
fwrite( STDERR, sprintf( "Checked %d orders with tax_id/business_name meta. fixable: %d, needs manual review: %d\n", count( $by_order ), $fixable, $review ) );

if ( ! $apply ) {
	fwrite( STDERR, "Dry run: nothing was changed. Re-run with: fix /path/to/backup.csv\n" );
	return;
}

// ---- Apply: back up first, then delete ----
$fh = fopen( $backup_path, 'x' );
if ( ! $fh ) {
	WP_CLI::error( "Cannot create backup file: $backup_path" );
}
fputcsv( $fh, array( 'meta_id', 'edd_order_id', 'meta_key', 'meta_value' ) );
foreach ( $backup as $line ) {
	fputcsv( $fh, $line );
}
fclose( $fh );

$deleted = 0;
$restored = 0;
foreach ( $actions as $a ) {
	foreach ( $a['bogus_ids'] as $meta_id ) {
		$deleted += (int) $wpdb->delete( $wpdb->edd_ordermeta, array( 'meta_id' => $meta_id ), array( '%d' ) );
	}

	// The invoice step copied the polluted value to the customer: restore it
	if ( $a['customer'] && (string) $a['customer']->get_meta( $a['key'] ) === (string) $a['bogus_val'] ) {
		$a['customer']->update_meta( $a['key'], $a['kept_val'] );
		$restored++;
	}
}

wp_cache_flush();

fwrite( STDERR, sprintf( "Deleted %d polluted order meta rows (backup: %s). Restored %d customer meta values.\n", $deleted, $backup_path, $restored ) );
fwrite( STDERR, "Reminder: invoices already issued in Quaderno are NOT changed by this script.\n" );
