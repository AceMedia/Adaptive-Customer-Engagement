<?php
/**
 * Company accounts and lead history against a real database. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/accounts-test.php
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\Accounts;
use ACE\AdaptiveCustomerEngagement\Sales\Contacts;
use ACE\AdaptiveCustomerEngagement\Sales\LeadRouter;
use ACE\AdaptiveCustomerEngagement\Sales\SalesRepository;
use ACE\AdaptiveCustomerEngagement\Sales\Timeline;
use ACE\AdaptiveCustomerEngagement\Tracking\Privacy;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	echo "Run with wp eval-file on a local development site (WP_LOCAL_DEV).\n";
	return;
}
require_once dirname( __DIR__ ) . '/adaptive-customer-engagement.php';
Schema::install();
global $wpdb;
$ok    = true;
$check = static function ( $label, $pass ) use ( &$ok ) {
	echo $pass ? 'ok   ' : 'FAIL ', $label, "\n";
	$ok = $ok && $pass;
};
$t = array();
foreach ( array( 'accounts', 'account_pairs', 'contacts', 'companies', 'sales_leads', 'sales_people', 'sessions', 'events', 'form_submissions', 'chat_conversations', 'basket_recovery' ) as $name ) {
	$t[ $name ] = Schema::table_name( $name );
}
if ( array( 'InnoDB' ) !== $wpdb->get_col( "SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode( "','", $t ) . "')" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	echo "Needs InnoDB tables, so the test rows can be rolled back.\n";
	return;
}
add_filter( 'pre_wp_mail', '__return_true' );
remove_all_actions( 'ace_sales_lead_raised' );
remove_all_actions( 'ace_sales_lead_updated' );
$now    = current_time( 'mysql', true );
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['companies']}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$add    = static function ( string $table, array $row ) use ( $wpdb, $t ): int {
	if ( ! $wpdb->insert( $t[ $table ], $row ) ) {
		echo 'FAIL insert ', $table, ' ', $wpdb->last_error, "\n";
	}
	return (int) $wpdb->insert_id;
};
$company = static function ( string $name, string $domain = '', string $type = '' ) use ( $add, $now ): int {
	return $add( 'companies', array( 'name' => $name, 'domain' => $domain, 'type' => $type, 'source_provider' => 'test', 'first_seen' => $now, 'last_seen' => $now, 'created_at' => $now, 'updated_at' => $now ) );
};
$lead = static function ( int $company_id, array $more = array() ) use ( $add, $now ): int {
	return $add( 'sales_leads', $more + array( 'kind' => 'hot', 'source' => 'test', 'source_ref' => wp_generate_uuid4(), 'status' => 'new', 'company_id' => $company_id ?: null, 'created_at' => $now, 'updated_at' => $now ) );
};
$wpdb->query( 'START TRANSACTION' );
try {
	$sales = new SalesRepository();
	$ann   = $sales->save_person( array( 'name' => 'Zz Ann', 'email' => 'ann@zz.test', 'status' => 'available' ) );
	$bob   = $sales->save_person( array( 'name' => 'Zz Bob', 'email' => 'bob@zz.test', 'status' => 'available' ) );
	$ann   = is_array( $ann ) ? (int) $ann['id'] : (int) $ann;
	$bob   = is_array( $bob ) ? (int) $bob['id'] : (int) $bob;
	$make  = static function (): Accounts { return new Accounts( new SalesRepository() ); };

	$a = $company( 'Zz Widgets Ltd', 'zzwidgets.test' );
	$b = $company( 'Zz Widgets Limited', '' );
	$c = $company( 'Zz Widgets Depot', 'www.zzwidgets.test' );
	$d = $company( 'Zz Broadband', '', 'isp' );
	$e = $company( 'Zz Only Looked', 'zzlooked.test' );
	$x = $company( 'Zz Mail One', 'gmail.com' );
	$y = $company( 'Zz Mail Two', 'gmail.com' );
	$session = $add( 'sessions', array( 'session_uuid' => wp_generate_uuid4(), 'visitor_uuid' => 'zz-visitor', 'first_seen' => '2026-12-01 09:00:00', 'last_seen' => $now, 'company_id' => $a, 'company_confidence' => 'confirmed', 'created_at' => $now, 'updated_at' => $now ) );
	$first   = $add( 'sessions', array( 'session_uuid' => wp_generate_uuid4(), 'visitor_uuid' => 'zz-visitor', 'first_seen' => '2026-11-01 09:00:00', 'last_seen' => $now, 'created_at' => $now, 'updated_at' => $now ) );
	$weak    = $add( 'sessions', array( 'session_uuid' => wp_generate_uuid4(), 'visitor_uuid' => 'zz-other', 'first_seen' => '2026-11-02 09:00:00', 'last_seen' => $now, 'company_id' => $a, 'company_confidence' => 'weak', 'created_at' => $now, 'updated_at' => $now ) );
	foreach ( array( $session => 'Zz red widget', $first => 'Zz first page', $weak => 'Zz weak page' ) as $sid => $title ) {
		$add( 'events', array( 'event_uuid' => wp_generate_uuid4(), 'session_id' => $sid, 'event_type' => 'pageview', 'page_title' => $title, 'occurred_at' => $now, 'created_at' => $now ) );
	}
	$la = $lead( $a, array( 'session_id' => $session, 'contact_name' => 'Zz Jo', 'contact_email' => 'jo@zzwidgets.test' ) );
	$lb = $lead( $b, array( 'person_id' => $bob ) );
	$lc = $lead( $c );
	foreach ( array( $d, $x, $y ) as $one ) {
		$lead( $one );
	}

	$list  = $make()->listing( array( 'search' => 'zz ' ) );
	$names = wp_list_pluck( $list['items'], 'name' );
	$check( 'a company with a lead is listed', in_array( 'Zz Widgets Ltd', $names, true ) );
	$check( 'networks and companies that only visited are not', ! array_intersect( array( 'Zz Broadband', 'Zz Only Looked' ), $names ) );

	// Needs PHP 8.1 or later, where private methods can be called this way.
	$all   = new ReflectionMethod( Accounts::class, 'all' );
	$pairs = new ReflectionMethod( Accounts::class, 'pairs' );
	$mine  = array( $a, $b, $c, $x, $y );
	$found = static function () use ( $make, $all, $pairs, $mine ): array {
		$accounts = $make();
		$out      = array();
		foreach ( $pairs->invoke( $accounts, array_intersect_key( $all->invoke( $accounts ), array_flip( $mine ) ) ) as $pair ) {
			$out[ min( $pair['keep']['id'], $pair['join']['id'] ) . '-' . max( $pair['keep']['id'], $pair['join']['id'] ) ] = implode( ',', $pair['why'] );
		}
		return $out;
	};
	$check( 'same domain and same name are suggested, a shared mail provider is not', array( "$a-$b" => 'name', "$a-$c" => 'domain' ) == $found() ); // phpcs:ignore Universal.Operators.StrictComparisons

	$snapshot = $wpdb->get_results( "SELECT * FROM {$t['sales_leads']} WHERE id IN ($la,$lb,$lc)", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$make()->join( $c, $b );
	$check( 'joining returns the account kept', $a === $make()->join( $b, $a ) );
	$check( 'a joined record brings those joined to it', array( $a, $b, $c ) === $make()->members( $c ) );
	$check( 'joining twice is refused', is_wp_error( $make()->join( $a, $c ) ) );
	$row = array_values( array_filter( $make()->listing( array( 'search' => 'zz widgets' ) )['items'], static function ( $one ) use ( $a ) { return $one['id'] === $a; } ) );
	$check( 'one row for the three, with all their leads', 1 === count( $row ) && 3 === $row[0]['leads'] && 2 === count( $row[0]['also'] ) );
	$check( 'joining changed no lead', $snapshot === $wpdb->get_results( "SELECT * FROM {$t['sales_leads']} WHERE id IN ($la,$lb,$lc)", ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$make()->separate( $b );
	$check( 'separating restores both', array( $a ) === $make()->members( $a ) && array( $b, $c ) === $make()->members( $b ) );
	$check( 'and is not suggested again', ! isset( $found()[ "$a-$b" ] ) );
	$make()->separate( $c );

	$make()->save( $a, array( 'owner_id' => $ann, 'next_step' => 'Ring Jo', 'next_on' => '2020-01-02' ) );
	$owner = static function ( int $id ) use ( $wpdb, $t ): int { return (int) $wpdb->get_var( $wpdb->prepare( "SELECT person_id FROM {$t['sales_leads']} WHERE id = %d", $id ) ); }; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'open leads with nobody go to the new owner', $ann === $owner( $la ) );
	$check( 'leads elsewhere are left alone', $bob === $owner( $lb ) && 0 === $owner( $lc ) );
	$check( 'an unknown salesperson is refused', is_wp_error( $make()->save( $a, array( 'owner_id' => 99999999 ) ) ) );
	$make()->save( $a, array( 'next_step' => 'Ring Jo', 'next_on' => '2020-02-31' ) );
	$check( 'an impossible date is dropped', null === $make()->detail( $a )['next_on'] );
	$make()->save( $a, array( 'next_step' => 'Ring Jo', 'next_on' => '2020-01-02' ) );
	$due = $make()->listing( array( 'show' => 'due', 'owner' => (string) $ann ) )['items'];
	$check( 'a passed date shows as due', 1 === count( $due ) && $due[0]['due'] );
	$check( 'the salesperson sees their own companies only', array( $a ) === wp_list_pluck( $make()->owned_by( $ann ), 'id' ) && ! in_array( $a, wp_list_pluck( $make()->owned_by( $bob ), 'id' ), true ) );

	$raise = static function ( array $more ) use ( $wpdb, $t ): array {
		$id = ( new LeadRouter( new SalesRepository() ) )->raise( $more + array( 'kind' => 'hot', 'source' => 'test', 'source_ref' => wp_generate_uuid4(), 'postcode' => 'ZZ99 9ZZ' ) );
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT person_id, company_id, route_reason FROM {$t['sales_leads']} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	};
	$new = $raise( array( 'contact_email' => 'sam@zzwidgets.test' ) );
	$check( 'a new enquiry from the same domain goes to the owner', $ann === (int) $new['person_id'] && 'account' === $new['route_reason'] );
	$new = $raise( array( 'company_id' => $a, 'reasons' => array( LeadRouter::REVIEW ) ) );
	$check( 'a match still to be checked does not', 0 === (int) $new['person_id'] );
	$new = $raise( array( 'contact_email' => 'someone@gmail.com' ) );
	$check( 'a gmail address is not taken for a company', 0 === (int) $new['company_id'] );
	$sales->save_person( array_merge( ( new SalesRepository() )->people()[ $ann ], array( 'status' => 'away', 'settings' => array( 'cover_id' => $bob ) ) ), $ann );
	$new = $raise( array( 'company_id' => $a ) );
	$check( 'while the owner is away it goes to their cover', $bob === (int) $new['person_id'] && 'cover' === $new['route_reason'] );

	$loose = $lead( 0, array( 'contact_company' => 'Zz Brand New', 'contact_email' => 'hi@zznew.test' ) );
	$opened = $make()->open( $loose );
	$check( 'a lead with no company can start an account', $opened > 0 && 'zznew.test' === $make()->detail( $opened )['domain'] && $opened === $make()->open( $loose ) );

	foreach ( array( 'pending' => 'Zz left behind', 'ordered' => 'Zz bought' ) as $status => $item ) {
		$add( 'basket_recovery', array( 'token' => md5( wp_generate_uuid4() ), 'session_key' => wp_generate_uuid4(), 'email' => 'jo@zzwidgets.test', 'email_hash' => str_repeat( 'z', 64 ), 'cart' => wp_json_encode( array( array( 'name' => $item, 'quantity' => 4 ) ) ), 'status' => $status, 'created_at' => $now, 'updated_at' => $now ) );
	}
	$detail = $make()->detail( $a );
	$text   = wp_json_encode( $detail['history'] );
	$check( 'history has the visit and the lead, newest first', false !== strpos( $text, 'Zz red widget' ) && in_array( 'lead', wp_list_pluck( $detail['history'], 'kind' ), true ) && $detail['history'][0]['at'] >= end( $detail['history'] )['at'] );
	$check( 'a weak match is not shown as the company visiting', false === strpos( $text, 'Zz weak page' ) );
	$check( 'an unfinished basket shows, an ordered one does not', false !== strpos( $text, 'Zz left behind' ) && false === strpos( $text, 'Zz bought' ) );
	$check( 'people are gathered', in_array( 'jo@zzwidgets.test', wp_list_pluck( $detail['contacts'], 'email' ), true ) );
	$add( 'form_submissions', array( 'company_id' => $a, 'contact_name' => 'Zz Jo', 'contact_email' => 'JO@zzwidgets.test', 'fields' => wp_json_encode( array( 'Job title' => 'Zz Buyer', 'job_history' => 'no' ) ), 'created_at' => '2025-01-02 09:00:00' ) );
	$contacts = new Contacts();
	$who      = static function ( string $by, string $value ) use ( $contacts, $a ): array { return array_values( array_filter( $contacts->for_companies( array( $a ), array( 'zzwidgets.test' ) ), static function ( $one ) use ( $by, $value ) { return $one[ $by ] === $value; } ) ); };
	$jo       = $who( 'email', 'jo@zzwidgets.test' );
	$check( 'one person from a lead and a form, with role, first date and both sources', 1 === count( $jo ) && 'Zz Buyer' === $jo[0]['role'] && '2025-01-02 09:00:00' === $jo[0]['first'] && in_array( 'form', $jo[0]['sources'], true ) && in_array( 'lead', $jo[0]['sources'], true ) );
	$id = $contacts->save( array( $a ), array( 'email' => 'jo@zzwidgets.test', 'role' => 'Zz Director' ) );
	$jo = $who( 'email', 'jo@zzwidgets.test' );
	$check( 'a typed role wins, and the name from the lead stays', 1 === count( $jo ) && 'Zz Director' === $jo[0]['role'] && 'Zz Jo' === $jo[0]['name'] );
	$check( 'saving the same person again changes one row', $id === $contacts->save( array( $a ), array( 'email' => 'Jo@zzwidgets.test', 'role' => 'Zz Owner' ) ) );
	$sam = $contacts->save( array( $a ), array( 'name' => 'Zz Sam', 'role' => 'Site manager' ) );
	$check( 'someone can be added with only a name', array( 'added' ) === ( $who( 'name', 'Zz Sam' )[0]['sources'] ?? null ) );
	$check( 'a bad email or an empty person is refused', is_wp_error( $contacts->save( array( $a ), array( 'name' => 'x', 'email' => 'nope' ) ) ) && is_wp_error( $contacts->save( array( $a ), array( 'role' => 'x' ) ) ) );
	$check( 'another account cannot remove them', ! $contacts->remove( array( $e ), (int) $sam ) && $contacts->remove( array( $a ), (int) $sam ) && ! $who( 'name', 'Zz Sam' ) );
	$privacy = new Privacy();
	$check( 'the export and erase tools cover them', 1 === count( $privacy->export_contacts( 'jo@zzwidgets.test' )['data'] ) && $privacy->erase_contacts( 'jo@zzwidgets.test' )['items_removed'] && ! $privacy->export_contacts( 'jo@zzwidgets.test' )['data'] );
	$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['sales_leads']} WHERE id = %d", $la ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$text = wp_json_encode( ( new Timeline() )->for_lead( $row ) );
	$check( 'a lead goes back to the same browser\'s first visit, and no one else\'s', false !== strpos( $text, 'Zz first page' ) && false === strpos( $text, 'Zz weak page' ) );
	$check( 'no database errors', '' === $wpdb->last_error );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
$check( 'nothing left behind', $before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['companies']}" ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['sales_people']} WHERE name LIKE 'Zz %'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
echo $ok ? "All passed\n" : "FAILED\n";
