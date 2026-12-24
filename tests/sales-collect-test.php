<?php
/**
 * Collecting leads with no salespeople set up. Run on a local site that has none:
 *
 *   wp --url=<site> eval-file tests/sales-collect-test.php
 *
 * It writes test leads, removes them, and restores the lead settings. No email leaves.
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\{ LeadRouter, SalesRepository };

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	echo "Run with wp eval-file on a local development site (WP_LOCAL_DEV).\n";
	return;
}
require_once dirname( __DIR__ ) . '/adaptive-customer-engagement.php';
global $wpdb;
$sales = new SalesRepository();
if ( $sales->people() ) {
	echo "Needs a site with no salespeople.\n";
	return;
}
$table = Schema::table_name( 'sales_leads' );
$ok    = true;
$check = static function ( $label, $pass ) use ( &$ok ) {
	echo $pass ? 'ok   ' : 'FAIL ', $label, "\n";
	$ok = $ok && $pass;
};
$mail = array();
add_filter( 'ace_sales_lead_mail', static function ( $sent, $args ) use ( &$mail ) {
	$mail[] = $args;
	return true;
}, 10, 2 );
$had    = get_option( LeadRouter::DEFAULTS_OPTION );
$router = new LeadRouter( $sales );
$count  = static function () use ( $wpdb, $table ) {
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source_ref LIKE 'zz-collect-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
};
$form = static function ( string $ref ) use ( $router ) {
	$router->from_form( array( 'name' => 'ZZ Test', 'email' => 'zz@example.com', 'company' => 'ZZ Collect Ltd', 'message' => 'A quote please' ), array( 'title' => 'Contact', 'entryId' => $ref ) );
};

LeadRouter::save_defaults( array() );
$check( 'off by default', 0 === (int) LeadRouter::defaults()['collect_unassigned'] && ! LeadRouter::is_collecting( $sales ) );
$form( 'zz-collect-1' );
$check( 'off: no lead raised', 0 === $count() );

LeadRouter::save_defaults( array( 'collect_unassigned' => 1 ) );
$form( 'zz-collect-2' );
$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE source_ref = 'zz-collect-2'", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$check( 'on: lead kept with nobody assigned', $row && null === $row['person_id'] && 'new' === $row['status'] && 'ZZ Collect Ltd' === $row['contact_company'] );
$check( 'no address set: no email', ! $mail );
$form( 'zz-collect-2' );
$check( 'same entry not raised twice', 1 === $count() );

LeadRouter::save_defaults( array( 'collect_unassigned' => 1, 'unassigned_email' => 'manager@example.com' ) );
$form( 'zz-collect-3' );
$check( 'address set: one email, to it', 1 === count( $mail ) && 'manager@example.com' === $mail[0]['to'] );

$wpdb->query( "DELETE FROM {$table} WHERE source_ref LIKE 'zz-collect-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
false === $had ? delete_option( LeadRouter::DEFAULTS_OPTION ) : update_option( LeadRouter::DEFAULTS_OPTION, $had, false );
echo $ok ? "\nAll passed.\n" : "\nFAILED\n";
