<?php
/**
 * Prospects against a real database with a made-up source. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/prospects-test.php
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Admin\DashboardWidgets;
use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\Prospects;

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
foreach ( array( 'sales_leads', 'sales_territories', 'companies', 'prospect_marks' ) as $name ) {
	$t[ $name ] = Schema::table_name( $name );
}
$engines = $wpdb->get_col( "SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode( "','", $t ) . "')" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
if ( array( 'InnoDB' ) !== $engines ) {
	echo "Needs InnoDB tables, so the test rows can be rolled back.\n";
	return;
}
// Settings and saved lists live in this script only: nothing reaches the options table or the object cache.
$settings = array();
add_filter( 'pre_option_' . Prospects::OPTION, static function () use ( &$settings ) { return $settings; } );
add_filter( 'pre_update_option_' . Prospects::OPTION, static function ( $value, $old ) use ( &$settings ) { $settings = $value; return $old; }, 10, 2 );
$asked = array();
$reply = null;
remove_all_filters( 'ace_prospect_sources' );
$check( 'no add-on, no source', null === Prospects::source() && 'no_source' === ( new Prospects() )->page()['state'] );
add_filter(
	'ace_prospect_sources',
	static function () use ( &$asked, &$reply ) {
		return array(
			'broken' => array( 'label' => 'Broken' ),
			'zz'     => array(
				'label'   => 'ZZ source',
				'origin'  => 'a test list',
				'choices' => static function () { return array( 'types' => array( 'Shop' ), 'reasons' => array() ); },
				'find'    => static function ( $ask ) use ( &$asked, &$reply ) { $asked[] = $ask; return $reply; },
			),
		);
	}
);
$item   = static function ( $ref, $name, $postcode ) { return array( 'ref' => $ref, 'name' => $name, 'type' => 'Shop', 'address' => '1 Test Way', 'postcode' => $postcode, 'lat' => 53.4, 'lng' => -1.5, 'score' => 80, 'reasons' => array( 'A dated fact' ) ); };
$reply  = array( 'items' => array( $item( 'zz:1', 'ZZ One Ltd', 'S6 1AA' ), $item( 'zz:2', 'ZZ Two Ltd', 'S61 1AA' ), $item( 'zz:3', 'ZZ Far Ltd', 'M1 1AA' ) ), 'more' => true, 'credits' => array( 'ZZ credit line' ) );
$fresh  = static function () use ( $t ) { return ( new Prospects() )->page(); };
$pick   = static function ( $change = array() ) use ( &$settings ) { static $n = 0; return Prospects::save_settings( $change + array( 'reasons' => array( 'any' => array( 'within_days' => 30 + ( ++$n ), 'weight' => 3 ) ), 'where' => 'areas', 'areas' => 'S6*' ) ); };
$wpdb->query( 'START TRANSACTION' );
try {
	$check( 'a source without its two functions is passed over', 'zz' === Prospects::source()['slug'] );
	$off = static function () { return 'off'; };
	add_filter( 'pre_option_' . Prospects::SWITCH, $off );
	$check( 'switched off, there is no source at all', null === Prospects::source() );
	remove_filter( 'pre_option_' . Prospects::SWITCH, $off );
	$check( 'asks to be set up first', 'not_set_up' === $fresh()['state'] && ! $asked );
	$clean = Prospects::save_settings( array( 'reasons' => array( 'A b!' => array( 'within_days' => 99999, 'weight' => 50, 'limit' => '7', 'required' => 1, 'words' => 'bins, wheelie bin,, bins' ), 'x' => 'junk' ), 'areas' => 's6*, dn1 , nonsense', 'where' => 'moon' ) );
	$check( 'settings are tidied', array( 'ab' => array( 'within_days' => 3650, 'weight' => 10, 'limit' => 7.0, 'required' => true, 'words' => array( 'bins', 'wheelie bin' ) ) ) === $clean['reasons'] && array( 'S6*', 'DN1' ) === $clean['areas'] && 'territories' === $clean['where'] );
	$wpdb->query( "DELETE FROM {$t['sales_territories']}" ); // phpcs:ignore WordPress.DB.PreparedSQL
	$check( 'no territory means nowhere to look, not everywhere', 'no_area' === $fresh()['state'] && ! $asked );

	$pick();
	$page = $fresh();
	$check( 'S6* asks for S6 and S60 to S6Z', in_array( 'S6', $asked[0]['areas'], true ) && in_array( 'S61', $asked[0]['areas'], true ) && in_array( 'S6A', $asked[0]['areas'], true ) && 37 === count( $asked[0]['areas'] ) );
	$check( 'a place outside the area is dropped', array( 'zz:1', 'zz:2' ) === array_column( $page['items'], 'ref' ) );
	$check( 'credits and more come through', array( 'ZZ credit line' ) === $page['credits'] && $page['more'] && 50 === $page['next'] );
	$fresh();
	$check( 'the same question is not asked twice', 1 === count( $asked ) );

	$p = new Prospects();
	$check( 'set aside', 0 === $p->mark( $item( 'zz:1', 'ZZ One Ltd', 'S6 1AA' ), 'dismissed' ) && array( 'zz:2' ) === array_column( $fresh()['items'], 'ref' ) && 'ZZ One Ltd' === $p->set_aside()[0]['name'] );
	$p->mark( array( 'ref' => 'zz:1' ), 'back' );
	$check( 'and put back', 2 === count( $fresh()['items'] ) );
	$mail = 0;
	add_filter( 'pre_wp_mail', static function () use ( &$mail ) { ++$mail; return true; } );
	add_filter( 'ace_sales_lead_mail', static function () use ( &$mail ) { ++$mail; return true; } );
	$id   = $p->mark( $item( 'zz:2', 'ZZ Two Ltd', 'S61 1AA' ), 'lead' );
	$lead = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['sales_leads']} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'becomes a warm lead with its reasons', $lead && 'warm' === $lead['kind'] && 'prospect' === $lead['source'] && 'ZZ Two Ltd' === $lead['contact_company'] && false !== strpos( $lead['summary'], 'A dated fact' ) && array( 'prospect' ) === json_decode( $lead['reasons'], true ) );
	$check( 'nobody is emailed for it', 0 === $mail );
	$check( 'it leaves the list and cannot be added twice', array( 'zz:1' ) === array_column( $fresh()['items'], 'ref' ) && is_wp_error( $p->mark( $item( 'zz:2', 'ZZ Two Ltd', 'S61 1AA' ), 'lead' ) ) );
	$p->mark( array( 'ref' => 'zz:2' ), 'back' );
	$check( 'putting back never touches a lead', array( 'zz:1' ) === array_column( $fresh()['items'], 'ref' ) );
	$check( 'the contact guide is off until it is filled in', ! array_filter( array_column( $fresh()['items'], 'contact' ) ) );
	$pick( array( 'contact' => array( 'on' => 1, 'address' => '1 Test Way, Sheffield', 'privacy_url' => 'https://example.test/privacy' ) ) );
	$guide = $fresh()['items'][0]['contact'];
	$check( 'filled in, it says where we found them and how to stop us', false !== strpos( $guide['line'], 'We found ZZ One Ltd through a test list' ) && false !== strpos( $guide['line'], '1 Test Way, Sheffield' ) && false !== strpos( $guide['line'], 'not contact you again' ) );
	$check( 'an unknown country says to get permission first', false !== strpos( $guide['rules'][0], 'Get permission before' ) );
	$say = static function ( $country ) { return implode( ' ', \ACE\AdaptiveCustomerEngagement\Sales\ContactGuide::for_business( 'ZZ', $country, array( 'origin' => 'a test list' ) )['rules'] ); };
	$check( 'each region has its own rules', false !== strpos( $say( 'gb' ), 'sole trader' ) && false !== strpos( $say( 'US' ), '10 business days' ) && false !== strpos( $say( 'CA' ), 'narrow exception' ) && false !== strpos( $say( 'FR' ), 'let them say no' ) && false !== strpos( $say( 'AU' ), 'no checked rules' ) );
	$check( 'with no known origin it does not guess one', '' === \ACE\AdaptiveCustomerEngagement\Sales\ContactGuide::for_business( 'ZZ', 'GB', array() )['line'] );
	$pick();
	$check( 'changing what to look for keeps the guide', Prospects::settings()['contact']['on'] );
	$reply['items'][] = $item( 'zz:4', 'ZZ Never Ltd', 'S6 1AA' );
	$pick();
	$p->mark( $item( 'zz:4', 'ZZ Never Ltd', 'S6 1AA' ), 'blocked' );
	$p->mark( array( 'ref' => 'zz:4' ), 'back' );
	$p->mark( $item( 'zz:4', 'ZZ Never Ltd', 'S6 1AA' ), 'dismissed' );
	$p->mark( array( 'ref' => 'zz:4' ), 'back' );
	$reply['items'][3]['ref']  = 'zz:5';
	$reply['items'][3]['name'] = 'The ZZ Never Limited';
	$pick();
	$check( 'do not contact lasts, even under another reference, and cannot become a lead', array( 'zz:1' ) === array_column( $fresh()['items'], 'ref' ) && is_wp_error( $p->mark( $item( 'zz:5', 'ZZ Never Ltd', 'S6 1AA' ), 'lead' ) ) );
	$check( 'a missing name is refused', is_wp_error( $p->mark( array( 'ref' => 'zz:9' ), 'dismissed' ) ) );
	$wpdb->insert( $t['companies'], array( 'name' => 'ZZ ONE LTD', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	$check( 'says when the name has visited', 'visited' === $fresh()['items'][0]['known'] );

	$reply['items'][0]['name'] = 'ZZ <b>Bold</b> & Co';
	$pick();
	$before = count( $asked );
	add_filter( 'pre_schedule_event', static function ( $pre, $event ) use ( &$queued ) { $queued = $event->hook; return true; }, 10, 2 );
	ob_start();
	( new DashboardWidgets() )->render_prospects();
	$check( 'the widget never waits: it queues the look-up', false !== strpos( ob_get_clean(), 'being looked up' ) && Prospects::REFRESH === $queued && $before === count( $asked ) );
	$fresh();
	ob_start();
	( new DashboardWidgets() )->render_prospects();
	$html = ob_get_clean();
	$check( 'the widget escapes names, shows the reason and the credit', false === strpos( $html, '<b>' ) && false !== strpos( $html, 'A dated fact' ) && false !== strpos( $html, 'ZZ credit line' ) && false !== strpos( $html, 'adaptive-customer-engagement-prospects' ) );
	$reply = new WP_Error( 'x', 'The source is away.' );
	$pick();
	$page = $fresh();
	$check( 'a failure is said, and not asked again at once', 'error' === $page['state'] && 'The source is away.' === $page['message'] && ( $n = count( $asked ) ) && $fresh() && $n === count( $asked ) );
	$pick( array( 'where' => 'everywhere' ) );
	$fresh();
	$check( 'everywhere sends no areas', array() === end( $asked )['areas'] );
	$check( 'no database errors', '' === $wpdb->last_error );
} catch ( Throwable $e ) {
	$check( get_class( $e ) . ': ' . $e->getMessage() . ' line ' . $e->getLine(), false );
} finally {
	$wpdb->query( 'ROLLBACK' );
	foreach ( $asked as $ask ) {
		delete_transient( 'ace_prospects_' . md5( 'zz' . wp_json_encode( $ask ) ) );
	}
}
$check( 'nothing left behind', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['prospect_marks']} WHERE ref LIKE 'zz:%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
echo $ok ? "\nAll passed.\n" : "\nFAILED\n";
