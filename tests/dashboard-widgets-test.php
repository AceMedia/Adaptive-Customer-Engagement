<?php
/**
 * Dashboard widgets against a real database. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/dashboard-widgets-test.php [file to save the rendered widgets to]
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Admin\DashboardWidgets;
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

	$w    = new DashboardWidgets();
	$rows = $w->companies( $now );
	$check( 'only sure, visible organisations, busiest first', array( 'ZZ <b>Council</b> & Sons', 'ZZ Shop Ltd' ) === wp_list_pluck( $rows, 'name' ) );
	$check( 'bot views left out', $rows && 1 === (int) $rows[0]['visits'] );
	$check( 'pages counted', $rows && 3 === (int) $rows[0]['pages'] );
	$check( 'credit lines kept', $rows && array( 'Contains example register data.' ) === $rows[0]['credits'] );
	$interest = $w->interest( $now );
	$check( 'views now and before, old and bot views left out', array( array( $a, 3, 0 ), array( $b, 2, 3 ) ) === array_map( static function ( $r ) { return array( $r['id'], $r['views'], $r['before'] ); }, $interest ) );
	sort( $interest[0]['types'] );
	$check( 'kinds of organisation shown', array( 'business', 'government' ) === $interest[0]['types'] && array( 'government' ) === $interest[1]['types'] );

	$before = $w->leads();
	$lead   = static function ( $ref, $kind, $hours, $status = 'new', $extra = array() ) use ( $put ) {
		$when = gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
		$put( 'sales_leads', $extra + array( 'kind' => $kind, 'source' => 'form', 'source_ref' => $ref, 'status' => $status, 'reasons' => '[]', 'contact_company' => "ZZ {$ref} <script>", 'created_at' => $when, 'updated_at' => $when ) );
	};
	$lead( 'zz-w1', 'warm', 90 );
	$lead( 'zz-w2', 'hot', 2 );
	$lead( 'zz-w3', 'hot', 30, 'new', array( 'reminded_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	$lead( 'zz-w4', 'hot', 30, 'contacted' );
	$after = $w->leads();
	$check( 'lead totals', array( 3, 2, 3, 1 ) === array( $after['waiting'] - $before['waiting'], $after['hot'] - $before['hot'], $after['unassigned'] - $before['unassigned'], $after['overdue'] - $before['overdue'] ) );
	if ( ! $before['waiting'] ) {
		$check( 'hot first, longest wait first', array( 'ZZ zz-w3 <script>', 'ZZ zz-w2 <script>', 'ZZ zz-w1 <script>' ) === wp_list_pluck( $after['rows'], 'contact_company' ) );
	}

	// Render from the test rows without touching the real cached answers.
	add_filter( 'pre_transient_ace_widget_companies', static function () use ( $rows ) { return $rows; } );
	add_filter( 'pre_transient_ace_widget_interest', static function () use ( $interest ) { return $interest; } );
	$html = '';
	foreach ( array( 'render_leads' => 'Leads needing a reply', 'render_companies' => 'Organisations visiting', 'render_interest' => 'Product and service interest' ) as $method => $title ) {
		ob_start();
		$w->$method();
		$html .= '<div class="postbox"><div class="postbox-header"><h2 class="hndle">' . $title . '</h2></div><div class="inside">' . ob_get_clean() . '</div></div>';
	}
	$check( 'names are escaped', false === strpos( $html, '<script' ) && false === strpos( $html, '<b>Council' ) );
	if ( ! empty( $args[0] ) ) {
		file_put_contents( $args[0], $html );
	}
	add_filter( 'pre_transient_ace_widget_companies', '__return_empty_array', 20 );
	add_filter( 'pre_transient_ace_widget_interest', '__return_empty_array', 20 );
	ob_start();
	$w->render_companies();
	$w->render_interest();
	$check( 'empty states read as sentences', 2 === substr_count( $empty = ob_get_clean(), 'No ' ) && false === strpos( $empty, '<table' ) );
	$check( 'no database errors', '' === $wpdb->last_error );
} catch ( Throwable $e ) {
	$check( get_class( $e ) . ': ' . $e->getMessage() . ' line ' . $e->getLine(), false );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
$check( 'nothing left behind', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['companies']} WHERE name LIKE 'ZZ %'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
echo $ok ? "\nAll passed.\n" : "\nFAILED\n";
