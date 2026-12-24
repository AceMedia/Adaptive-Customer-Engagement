<?php
/**
 * Product and service insight against a real database. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/product-insight-test.php [file to save the report to]
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Admin\ProductInsight;
use ACE\AdaptiveCustomerEngagement\Database\Schema;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	echo "Run with wp eval-file on a local development site (WP_LOCAL_DEV).\n";
	return;
}
require_once dirname( __DIR__ ) . '/adaptive-customer-engagement.php';
global $wpdb;
$ok    = true;
$check = static function ( $label, $pass ) use ( &$ok ) {
	echo $pass ? 'ok   ' : 'FAIL ', $label, "\n";
	$ok = $ok && $pass;
};
$t = array();
foreach ( array( 'sessions', 'events', 'companies', 'sales_leads' ) as $name ) {
	$t[ $name ] = Schema::table_name( $name );
}
$engines = $wpdb->get_col( "SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode( "','", $t ) . "')" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
if ( array( 'InnoDB' ) !== $engines ) {
	echo "Needs InnoDB tables, so the test rows can be rolled back.\n";
	return;
}
$now = strtotime( '2031-03-05 12:00 UTC' ); // Clear of any real rows.
$at  = static function ( $days ) use ( $now ) {
	return gmdate( 'Y-m-d H:i:s', $now - (int) ( $days * DAY_IN_SECONDS ) );
};
$put = static function ( $table, $row ) use ( $wpdb, $t ) {
	if ( false === $wpdb->insert( $t[ $table ], $row ) ) {
		throw new RuntimeException( $table . ': ' . $wpdb->last_error );
	}
	return (int) $wpdb->insert_id;
};
$wpdb->query( 'START TRANSACTION' );
try {
	$company = static function ( $name, $type, $confidence, $ignored = 0 ) use ( $put, $at ) {
		return $put( 'companies', array( 'name' => $name, 'type' => $type, 'confidence' => $confidence, 'ignored' => $ignored, 'source_payload' => wp_json_encode( array( 'extra' => array( 'attributions' => array( 'Contains example register data.' ) ) ) ), 'first_seen' => $at( 3 ), 'last_seen' => $at( 1 ), 'created_at' => $at( 3 ), 'updated_at' => $at( 1 ) ) );
	};
	$visit = static function ( $company_id, $days, $posts, $bot = 0 ) use ( $put, $at ) {
		$id = $put( 'sessions', array( 'session_uuid' => wp_generate_uuid4(), 'visitor_uuid' => wp_generate_uuid4(), 'first_seen' => $at( $days ), 'last_seen' => $at( $days ), 'company_id' => $company_id ?: null, 'is_bot' => $bot, 'ignored' => 0, 'created_at' => $at( $days ), 'updated_at' => $at( $days ) ) );
		foreach ( $posts as $post ) {
			$put( 'events', array( 'event_uuid' => wp_generate_uuid4(), 'session_id' => $id, 'event_type' => 'pageview', 'page_title' => "ZZ product {$post}", 'post_id' => $post, 'post_type' => 'product', 'occurred_at' => $at( $days ), 'created_at' => $at( $days ) ) );
		}
	};
	$a = 900000001;
	$b = 900000002;
	$council = $company( 'ZZ <b>Council</b> & Sons', 'government', 'confirmed' );
	$shop    = $company( 'ZZ Shop Ltd', 'business', 'high' );
	$visit( $council, 1, array( $a, $a, $b ) );
	$visit( $shop, 2, array( $a ) );
	$visit( $company( 'ZZ Weak', 'business', 'weak' ), 1, array( $b ) );
	$visit( $company( 'ZZ Broadband', 'isp', 'likely' ), 1, array() );
	$visit( $company( 'ZZ Hidden', 'business', 'confirmed', 1 ), 1, array() );
	$visit( $council, 1, array( $b, $b, $b, $b, $b ), 1 );
	$visit( 0, 40, array( $b, $b, $b ) );
	$visit( 0, 70, array( $a ) );

	$c       = 900000003;
	$talk    = static function ( $company_id, $post, $extra ) use ( $visit, $put, $wpdb, $at, $now ) {
		$visit( $company_id, 3, array( $post ) );
		$id = (int) $wpdb->get_var( 'SELECT MAX(session_id) FROM ' . Schema::table_name( 'events' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 'lead' === $extra ) {
			$put( 'sales_leads', array( 'kind' => 'hot', 'source' => 'form', 'source_ref' => 'zz-insight', 'status' => 'closed', 'outcome' => 'won', 'session_id' => $id, 'reasons' => '[]', 'created_at' => $at( 3 ), 'updated_at' => $at( 3 ) ) );
		} else {
			$put( 'events', array( 'event_uuid' => wp_generate_uuid4(), 'session_id' => $id, 'event_type' => $extra, 'occurred_at' => $at( 3 ), 'created_at' => $at( 3 ) ) );
		}
	};
	$talk( $shop, $a, 'click_to_call' );
	$talk( 0, $a, 'lead' );
	for ( $i = 0; $i < 20; ++$i ) {
		$visit( 0, 5, array( $c ) );
	}
	$report = ( new ProductInsight() )->report( 30, $now );
	$by     = array_column( $report['items'], null, 'id' );
	$check( 'products first, most viewed first', 'products' === $report['basis'] && array( $c, $a, $b ) === array_column( $report['items'], 'id' ) );
	$check( 'views, visits and the period before', array( 5, 4, 0 ) === array( $by[ $a ]['views'], $by[ $a ]['visits'], $by[ $a ]['before'] ) && array( 2, 3 ) === array( $by[ $b ]['views'], $by[ $b ]['before'] ) );
	$check( 'a call or a lead in the visit counts as getting in touch', array( 2, 1, 1 ) === array( $by[ $a ]['contacts'], $by[ $a ]['leads'], $by[ $a ]['won'] ) );
	$check( 'weak matches, networks and hidden organisations are not named', array( 'ZZ Shop Ltd', 'ZZ <b>Council</b> & Sons' ) === array_column( $by[ $a ]['names'], 'name' ) && 1 === $by[ $b ]['organisations'] );
	$check( 'said to be silent only with enough visits', array( 'rising', 'silent' ) === $by[ $c ]['notes'] && array() === $by[ $b ]['notes'] );
	$kinds = array_column( $report['kinds'], 'items', 'kind' );
	$check( 'what each kind looks at', array( 'business', 'government' ) === array_values( array_intersect( array( 'business', 'government' ), array_keys( $kinds ) ) ) && array( $a ) === array_column( $kinds['business'], 'id' ) );
	$none = static function () { return array( 'zz_nothing' ); };
	add_filter( 'ace_dashboard_interest_post_types', $none );
	$check( 'a site with no products uses its pages', 'pages' === ( new ProductInsight() )->report( 30, $now )['basis'] );
	remove_filter( 'ace_dashboard_interest_post_types', $none );
	if ( ! empty( $args[0] ) ) {
		file_put_contents( $args[0], wp_json_encode( $report ) );
	}
	$check( 'no database errors', '' === $wpdb->last_error );
} catch ( Throwable $e ) {
	$check( get_class( $e ) . ': ' . $e->getMessage() . ' line ' . $e->getLine(), false );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
$check( 'nothing left behind', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['companies']} WHERE name LIKE 'ZZ %'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
echo $ok ? "\nAll passed.\n" : "\nFAILED\n";
