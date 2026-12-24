<?php
/**
 * Match evidence, verdicts and the accuracy figures. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/match-evidence-test.php
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Database\Repositories\{ EnrichmentCacheRepository, SessionRepository };
use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Enrichment\{ EnrichmentResult, MatchEvidence };
use ACE\AdaptiveCustomerEngagement\REST\SalesController;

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
Schema::install();
wp_cache_delete( 'ace_schema_version', 'options' );
$t = array();
foreach ( array( 'sessions', 'events', 'companies', 'sales_leads', 'enrichment_cache', 'ip_company_memory', 'match_verdicts' ) as $name ) {
	$t[ $name ] = Schema::table_name( $name );
}
if ( array( 'InnoDB' ) !== $wpdb->get_col( "SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . implode( "','", $t ) . "')" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	echo "Needs InnoDB tables, so the test rows can be rolled back.\n";
	return;
}
$M = MatchEvidence::class;
$check( 'same company: legal ending, case and "the"', $M::same_company( array( 'name' => 'The Example & Sons Ltd.' ), array( 'name' => 'EXAMPLE AND SONS LIMITED' ) ) );
$check( 'same company: domain with www', $M::same_company( array( 'name' => 'A', 'domain' => 'www.a.example' ), array( 'name' => 'B', 'domain' => 'a.example' ) ) );
$check( 'different, and two blanks never match', ! $M::same_company( array( 'name' => 'Alpha' ), array( 'name' => 'Beta' ) ) && ! $M::same_company( array(), array() ) );

$told = array();
add_action( 'ace_company_match_verdict', static function ( ...$args ) use ( &$told ) { $told[] = $args; }, 10, 5 );
add_filter( 'ace_sales_lead_mail', '__return_true' );
$now = current_time( 'mysql', true );
$put = static function ( $table, $row ) use ( $wpdb, $t ) {
	if ( false === $wpdb->insert( $t[ $table ], $row ) ) {
		throw new RuntimeException( $table . ': ' . $wpdb->last_error );
	}
	return (int) $wpdb->insert_id;
};
$wpdb->query( 'START TRANSACTION' );
try {
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
	$company = static function ( $name, $provider = 'zzprov', $type = 'business', $confidence = 'likely' ) use ( $put, $now ) {
		return $put( 'companies', array( 'name' => $name, 'type' => $type, 'confidence' => $confidence, 'source_provider' => $provider, 'total_sessions' => 5, 'created_at' => $now, 'updated_at' => $now ) );
	};
	$visit = static function ( $hash, $company_id, $confidence = 'likely' ) use ( $put, $now ) {
		return $put( 'sessions', array( 'session_uuid' => wp_generate_uuid4(), 'ip_hash' => $hash, 'company_id' => $company_id, 'company_confidence' => $confidence, 'first_seen' => $now, 'last_seen' => $now, 'created_at' => $now, 'updated_at' => $now ) );
	};
	$answer = static function ( $hash, $name, $ttl = 3600 ) {
		$r = new EnrichmentResult();
		$r->provider     = 'zzprov';
		$r->company_name = $name;
		$r->confidence   = 'likely';
		$r->extra        = array( 'answer_id' => 'zz-answer', 'premises' => array( 'town' => 'Sheffield', 'postcode' => 'S1 2AB' ), 'attributions' => array( 'Example credit.' ) );
		( new EnrichmentCacheRepository() )->upsert( 'zzprov', $hash, $r, $ttl );
	};
	$lead = static function ( $ref, $company_id, $session_id, $name, $source = 'visit' ) use ( $put, $now ) {
		return $put( 'sales_leads', array( 'kind' => 'warm', 'source' => $source, 'source_ref' => $ref, 'status' => 'new', 'company_id' => $company_id, 'session_id' => $session_id, 'contact_company' => $name, 'reasons' => '["repeat_views","needs_review"]', 'created_at' => $now, 'updated_at' => $now ) );
	};
	$h1 = str_repeat( 'a1', 32 );
	$h2 = str_repeat( 'b2', 32 );
	$h3 = str_repeat( 'c3', 32 );
	$a  = $company( 'ZZ Alpha Ltd' );
	$s1 = $visit( $h1, $a );
	$s2 = $visit( $h1, $a );
	$s3 = $visit( $h2, $a );
	$answer( $h1, 'ZZ Alpha Limited' );
	$answer( $h2, 'ZZ Alpha Limited' );
	$put( 'ip_company_memory', array( 'ip_hash' => $h1, 'company_id' => $company( 'ZZ Other', 'form_submission' ), 'company_name' => 'ZZ Other', 'source' => 'form_submission', 'first_seen' => $now, 'last_seen' => $now, 'created_at' => $now, 'updated_at' => $now ) );
	$l1 = $lead( 'zz-m1', $a, $s1, 'ZZ Alpha Ltd' );
	$l2 = $lead( 'zz-m2', $a, $s3, 'ZZ Alpha Ltd' );
	$l3 = $lead( 'zz-m3', 0, 0, 'ZZ Form', 'form' );

	$c    = new SalesController();
	$list = static function () use ( $c ) { $r = new WP_REST_Request( 'GET' ); $r['search'] = 'ZZ '; return array_column( $c->leads( $r )->get_data()['leads'], null, 'source_ref' ); };
	$put_lead = static function ( $id, $body ) use ( $c ) { $r = new WP_REST_Request( 'PUT' ); $r['id'] = $id; $r->set_header( 'content-type', 'application/json' ); $r->set_body( wp_json_encode( $body ) ); return $c->update_lead( $r ); };
	$rows = $list();
	$m    = $rows['zz-m1']['match'];
	$check( 'evidence: provider, strength, expiry, premises, credit', 'zzprov' === $m['provider'] && 'likely' === $m['certainty'] && '' !== $m['expires_at'] && ! $m['expired'] && 'Sheffield, S1 2AB' === $m['premises'] && array( 'Example credit.' ) === $m['credits'] );
	$check( 'conflicting declaration flagged', 'ZZ Other' === $m['conflict'] && '' === $rows['zz-m2']['match']['conflict'] );
	$check( 'an enquiry has no match to judge', null === $rows['zz-m3']['match'] && is_wp_error( $put_lead( $l3, array( 'match' => 'right' ) ) ) );

	$put_lead( $l2, array( 'match' => 'right' ) );
	$row = $list()['zz-m2'];
	$check( 'right: kept, released from review, still waiting', 'right' === $row['match']['verdict'] && array( 'repeat_views' ) === $row['reasons'] && 'new' === $row['status'] && $a === (int) $row['company_id'] );
	$put_lead( $l1, array( 'match' => 'wrong', 'match_note' => 'is_isp' ) );
	$row = $wpdb->get_row( "SELECT * FROM {$t['sales_leads']} WHERE id = {$l1}", ARRAY_A );
	$check( 'wrong: closed, unlinked, noted', 'closed' === $row['status'] && ! $row['company_id'] && false !== strpos( $row['notes'], 'this was not ZZ Alpha' ) && false === strpos( $row['reasons'], 'needs_review' ) );
	$of  = static function ( $id ) use ( $wpdb, $t ) { return $wpdb->get_row( "SELECT company_id, company_confidence FROM {$t['sessions']} WHERE id = {$id}", ARRAY_A ); };
	$check( 'wrong: both visits on that connection unlinked, the other connection kept', null === $of( $s1 )['company_id'] && null === $of( $s2 )['company_id'] && $a === (int) $of( $s3 )['company_id'] );
	$check( 'wrong: totals follow', 3 === (int) $wpdb->get_var( "SELECT total_sessions FROM {$t['companies']} WHERE id = {$a}" ) );
	$held = ( new EnrichmentCacheRepository() )->find_valid( 'zzprov', $h1 );
	$check( 'wrong: the held answer no longer names it, the other still does', $held && ! $held->company_name && 'ZZ Alpha Limited' === ( new EnrichmentCacheRepository() )->find_valid( 'zzprov', $h2 )->company_name );
	$check( 'a different company remembered for that connection is kept', 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['ip_company_memory']} WHERE ip_hash = '{$h1}'" ) );
	$check( 'provider told, with its own reference and the reason', array( array( 'right', 'staff', 'zzprov', '' ), array( 'wrong', 'staff', 'zzprov', 'is_isp' ) ) === array_map( static function ( $x ) { return array( $x[0], $x[1], $x[2], $x[4] ); }, $told ) && 'zz-answer' === $told[1][3]['answer_id'] );
	$check( 'closed lead still shows the verdict', 'wrong' === ( new MatchEvidence() )->for_leads( array( $row ) )[ $l1 ]['verdict'] );

	// The visitor says who they are.
	$told = array();
	$repo = new SessionRepository();
	$b    = $company( 'ZZ Beta' );
	$isp  = $company( 'ZZ Broadband', 'zzprov', 'isp' );
	$answer( $h3, 'ZZ Beta' );
	$repo->assign_company( $visit( $h3, $b ), $company( 'ZZ Beta Limited', 'form_submission' ), 'confirmed' );
	$x = $visit( $h3, $b );
	$repo->assign_company( $x, $company( 'ZZ Gamma', 'form_submission' ), 'confirmed' );
	$repo->assign_company( $x, $company( 'ZZ Delta', 'form_submission' ), 'confirmed' );
	$repo->assign_company( $visit( $h3, $isp ), $b, 'confirmed' );
	$repo->assign_company( $visit( $h3, $b, 'ignore' ), $isp, 'confirmed' );
	$repo->assign_company( $visit( $h3, null, 'unknown' ), $b, 'confirmed' );
	$check( 'declared: one right, one wrong, nothing for networks, no-guess or already confirmed', array( 'right', 'wrong' ) === array_column( $told, 0 ) && array( 'declared', 'declared' ) === array_column( $told, 1 ) );

	$rows = array_values( array_filter( ( new MatchEvidence() )->accuracy( 30 ), static function ( $r ) { return 'zzprov' === $r['provider']; } ) );
	$check( 'accuracy adds up', 1 === count( $rows ) && array( 'likely', 2, 0, 1, 1, 1, 1 ) === array( $rows[0]['certainty'], $rows[0]['answers'], $rows[0]['expired'], $rows[0]['staff_right'], $rows[0]['staff_wrong'], $rows[0]['declared_right'], $rows[0]['declared_wrong'] ) );
	$check( 'no database errors', '' === $wpdb->last_error );
} catch ( Throwable $e ) {
	$check( get_class( $e ) . ': ' . $e->getMessage() . ' line ' . $e->getLine(), false );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
$check( 'nothing left behind', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['companies']} WHERE name LIKE 'ZZ %'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
echo $ok ? "\nAll passed.\n" : "\nFAILED\n";
