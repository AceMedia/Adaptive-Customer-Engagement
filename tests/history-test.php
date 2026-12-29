<?php
/**
 * Past enquiries as leads, and company details. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/history-test.php
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\{ BusinessData, History, Reminders };
use ACE\AdaptiveCustomerEngagement\Tracking\Privacy;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	echo "Run with wp eval-file on a local development site (WP_LOCAL_DEV).\n";
	return;
}
require_once dirname( __DIR__ ) . '/adaptive-customer-engagement.php';
global $wpdb;
$entries = $wpdb->prefix . 'ace_form_entries';
if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $entries ) ) ) {
	echo "Needs a site with the ACE Forms entries table.\n";
	return;
}
$leads = Schema::table_name( 'sales_leads' );
$ok    = true;
$check = static function ( $label, $pass ) use ( &$ok ) {
	echo $pass ? 'ok   ' : 'FAIL ', $label, "\n";
	$ok = $ok && $pass;
};
$mail = 0;
add_filter( 'ace_sales_lead_mail', static function () use ( &$mail ) { ++$mail; return true; }, 10, 2 );
$check( 'towns: plain, in an address, and unknown', 'LS' === History::area_for_town( 'Leeds' ) && 'NE' === History::area_for_town( 'Heddon Way, South Shields' ) && 'BH' === History::area_for_town( 'Bournemouth, Dorset' ) && '' === History::area_for_town( 'London' ) && '' === History::area_for_town( '' ) );
$wpdb->query( 'START TRANSACTION' );
try {
	$now = time();
	$ago = static function ( int $days ) use ( $now ) { return gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS ); };
	$put = static function ( string $who, int $days, array $data, string $status = 'read' ) use ( $wpdb, $entries, $ago ) {
		$email = "zz-{$who}@zz-{$who}.example";
		if ( false === $wpdb->insert( $entries, array( 'form_id' => 'zz-form', 'status' => $status, 'data' => wp_json_encode( array( 'your-name' => 'ZZ ' . $who, 'email' => $email ) + $data ), 'contact_email' => $email, 'contact_name' => 'ZZ ' . $who, 'created_at' => $ago( $days ) ) ) ) {
			throw new RuntimeException( $wpdb->last_error );
		}
	};
	$put( 'recent', 20, array( 'company' => 'ZZ Recent Ltd', 'city' => 'Leeds', 'country' => 'UK', 'your-message' => 'Six bins to LS1 4AP please' ) );
	$put( 'recent', 50, array( 'company' => 'ZZ Recent Ltd', 'city' => 'Leeds', 'country' => 'UK', 'your-message' => 'Hello' ) );
	$put( 'old', 900, array( 'company' => 'ZZ Old Ltd', 'city' => 'York', 'country' => 'United Kingdom', 'your-message' => 'Hello' ) );
	$put( 'abroad', 30, array( 'company' => 'ZZ Abroad GmbH', 'city' => 'York', 'country' => 'Germany', 'your-message' => 'Hello' ) );
	$put( 'office', 30, array( 'company' => 'ZZ Office Ltd', 'city' => 'London', 'country' => 'UK', 'your-message' => 'Hello' ) );
	$put( 'junk', 30, array( 'company' => 'ZZ', 'your-message' => 'Buy now <a href="https://spam.example">here</a>' ) );
	$put( 'council', 40, array( 'company' => 'ZZ Bishop&#039;s Council', 'your-message' => 'Bins and&#047;or lids. See https://council.example' ) );
	$put( 'trial', 30, array( 'company' => 'ZZ Trial Ltd', 'your-message' => 'TEST, please ignore: checking the form' ) );
	$put( 'valley', 30, array( 'company' => 'Test Valley Example Council', 'your-message' => 'Testing our bins found cracks. Quote please' ) );
	$put( 'flagged', 30, array( 'company' => 'ZZ', 'your-message' => 'Hello' ), 'spam' );

	$history = new History();
	$get     = static function ( string $who ) use ( $wpdb, $leads ) { return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$leads} WHERE contact_email = %s ORDER BY created_at DESC", "zz-{$who}@zz-{$who}.example" ), ARRAY_A ); };
	$plan    = $history->run( false );
	$check( 'a trial run saves nothing', $plan['enquiries'] >= 5 && ! $get( 'recent' ) );
	$history->run( true );
	$recent = $get( 'recent' );
	$check( 'latest enquiry waits, their earlier one is closed', 2 === count( $recent ) && 'new' === $recent[0]['status'] && 'closed' === $recent[1]['status'] );
	$check( 'keeps its own date and postcode', $recent && $ago( 20 ) === $recent[0]['created_at'] && 'LS1 4AP' === $recent[0]['postcode'] && 'LS' === $recent[1]['postcode'] && false !== strpos( $recent[1]['reasons'], 'place_town' ) );
	$old = $get( 'old' );
	$check( 'an old enquiry is history', 1 === count( $old ) && 'closed' === $old[0]['status'] && 'YO' === $old[0]['postcode'] );
	$check( 'the company is on record, dated by the enquiry', $old && $ago( 900 ) === $wpdb->get_var( $wpdb->prepare( 'SELECT first_seen FROM ' . Schema::table_name( 'companies' ) . ' WHERE id = %d', $old[0]['company_id'] ) ) );
	$abroad = $get( 'abroad' );
	$check( 'an enquiry from abroad is not placed in a UK town', $abroad && '' === $abroad[0]['postcode'] );
	$check( 'spam is left out', ! $get( 'junk' ) && ! $get( 'flagged' ) );
	$check( 'a test message is left out, a real one with the word is not', ! $get( 'trial' ) && 1 === count( $get( 'valley' ) ) );
	$council = $get( 'council' );
	$check( 'one that mentions a web address comes in, labelled, with codes tidied', $council && false !== strpos( $council[0]['reasons'], 'has_link' ) && "ZZ Bishop's Council" === $council[0]['contact_company'] && false !== strpos( $council[0]['summary'], 'and/or' ) );
	// An enquiry stored by this plugin, whose number is also used by an older entry in the other table.
	$form = array( 'your-name' => 'ZZ recent', 'email' => 'zz-recent@zz-recent.example', 'number' => '0113 496 0000', 'your-message' => 'Any news?' );
	$used = (string) $wpdb->get_var( "SELECT MAX(id) FROM {$entries}" );
	$wpdb->insert( Schema::table_name( 'form_submissions' ), array( 'form_key' => 'ZZ form', 'contact_name' => 'ZZ recent', 'contact_email' => $form['email'], 'fields' => wp_json_encode( $form ), 'created_at' => $ago( 2 ) ) );
	$history->run( true );
	$recent = $get( 'recent' );
	$check( 'one kept by this plugin comes in, and takes over as the one waiting', 3 === count( $recent ) && array( 'new', 'closed', 'closed' ) === array_column( $recent, 'status' ) && '0113 496 0000' === $recent[0]['contact_phone'] );
	update_option( 'ace_sales_lead_defaults', array( 'collect_unassigned' => 1 ) + (array) get_option( 'ace_sales_lead_defaults', array() ) );
	$form['email'] = 'zz-live@zz-live.example';
	( new ACE\AdaptiveCustomerEngagement\Sales\LeadRouter() )->from_form( $form, array( 'entryId' => (int) $used, 'storage_provider' => 'customer-engagement' ) );
	$check( 'a new enquiry is kept even when an older one has the same number', 1 === count( $get( 'live' ) ) && 'new' === $get( 'live' )[0]['status'] );
	$again = $history->run( true );
	$check( 'running again adds nothing', 0 === $again['enquiries'] + $again['unpaid_orders'] );

	( new Reminders() )->run( time() + 30 * DAY_IN_SECONDS );
	$check( 'nobody is emailed, and none is marked overdue', 0 === $mail && null === $get( 'recent' )[0]['reminded_at'] );

	remove_all_filters( 'ace_company_profiles' );
	add_filter( 'ace_company_profiles', static function ( $found, $rows ) {
		$found = (array) $found;
		foreach ( $rows as $row ) {
			if ( 'ZZ Office Ltd' === $row['name'] ) {
				$found[ (int) $row['id'] ] = array( 'registered_name' => 'ZZ OFFICE LTD', 'number' => 'ZZ1', 'office' => array( 'postcode' => 'M1 1AA' ), 'industries' => array( 'Zz making' ), 'size' => 3, 'credits' => array( 'Zz credit.' ) );
			}
		}
		return $found;
	}, 10, 2 );
	$check( 'details found for the one company that has any', 1 === ( new BusinessData() )->refresh( 5000 ) );
	$history->place_by_company();
	$office = $get( 'office' );
	$check( 'a lead with no place gets the registered office, and says so', $office && 'M1 1AA' === $office[0]['postcode'] && false !== strpos( $office[0]['reasons'], 'place_company' ) );
	$sum = ( new BusinessData() )->summary();
	$check( 'summary counts it', $sum['with_details'] >= 1 && in_array( 'Zz making', array_column( $sum['industries'], 'name' ), true ) && $sum['leads']['place_company'] >= 1 );
	$map = $history->map();
	$check( 'map has open leads and past counts', in_array( 'M1 1AA', array_column( $map['leads'], 'postcode' ), true ) && ( $map['past']['YO'] ?? 0 ) >= 1 );

	$privacy = new Privacy();
	$check( 'a data request finds the leads', 3 === count( $privacy->export_leads( 'zz-recent@zz-recent.example' )['data'] ) );
	$privacy->erase_leads( 'zz-recent@zz-recent.example' );
	$check( 'an erase request removes them', ! $get( 'recent' ) );
} catch ( Throwable $e ) {
	$check( 'ran without an error: ' . $e->getMessage(), false );
} finally {
	$wpdb->query( 'ROLLBACK' );
	delete_transient( 'ace_sales_history_map' );
	delete_transient( 'ace_business_data' );
}
echo $ok ? "All passed.\n" : "Some checks failed.\n";
