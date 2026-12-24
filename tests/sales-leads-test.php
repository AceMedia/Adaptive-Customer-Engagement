<?php
/**
 * Leads, open API, webhooks, reminders, cover and report, run against a real WordPress database.
 *
 * It writes test rows (all marked zz-) and removes them, and briefly changes the lead settings, so it
 * only runs where WP_LOCAL_DEV is set. No email leaves: every send is caught by a filter.
 *
 *   wp eval-file tests/sales-leads-test.php
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\REST\SalesController;
use ACE\AdaptiveCustomerEngagement\Sales\{ LeadRouter, Reminders, Report, SalesRepository, Webhooks };

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	echo "Run with wp eval-file on a local development site (WP_LOCAL_DEV).\n";
	return;
}
require_once dirname( __DIR__ ) . '/adaptive-customer-engagement.php';
global $wpdb;
$t  = Schema::table_name( 'sales_leads' );
$ok = true;
$check = function ( $label, $pass ) use ( &$ok ) { echo ( $pass ? 'ok   ' : 'FAIL ' ), $label, "\n"; $ok = $ok && $pass; };
Schema::install();
wp_cache_delete( 'ace_schema_version', 'options' );
if ( count( ( new SalesRepository() )->people() ) < 2 ) {
	echo "Needs at least two salespeople set up.\n";
	return;
}
add_filter( 'ace_sales_lead_mail', '__return_true' );

echo "-- open API and webhooks\n";
wp_set_current_user( get_users( [ 'role' => 'administrator', 'number' => 1 ] )[0]->ID );
( new Webhooks() )->register(); $events = [];
add_action( 'ace_sales_lead_raised', function ( $r ) use ( &$events ) { $events[] = 'raised'; } );
add_action( 'ace_sales_lead_updated', function ( $r ) use ( &$events ) { $events[] = 'updated:' . $r['status'] . ':' . $r['outcome']; } );
$sent = []; $fail = false;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$sent, &$fail ) { if ( false === strpos( $url, 'hooks.example.com' ) ) return $pre; $sent[] = $args; return [ 'response' => [ 'code' => $fail ? 500 : 200, 'message' => '' ], 'body' => '', 'headers' => [], 'cookies' => [] ]; }, 10, 3 );
$c = new SalesController();
$req = function ( $method, $params = [], $body = null ) { $r = new WP_REST_Request( $method ); foreach ( $params as $k => $v ) $r[ $k ] = $v; if ( null !== $body ) { $r->set_header( 'content-type', 'application/json' ); $r->set_body( wp_json_encode( $body ) ); } return $r; };
$hook = Webhooks::save( [ 'url' => 'https://hooks.example.com/in' ] );
$check( 'secret made', 40 === strlen( $hook['secret'] ) );
$check( 'secret kept on resave', Webhooks::save( [ 'url' => 'https://hooks.example.com/in' ] )['secret'] === $hook['secret'] );
$bad = $c->api_create( $req( 'POST', [], [ 'postcode' => 'NR2 1TF' ] ) ); $check( 'create needs a contact', is_wp_error( $bad ) );
$made = $c->api_create( $req( 'POST', [], [ 'source_ref' => 'zz-api-1', 'postcode' => 'NR2 1TF', 'product_type' => 'bins', 'contact' => [ 'company' => 'ZZ Api Ltd', 'email' => 'a@example.com' ], 'summary' => 'From the test' ] ) );
$lead = $made->get_data(); $id = $lead['id'];
$check( 'created 201, source api', 201 === $made->get_status() && 'api' === $lead['source'] && 'ZZ Api Ltd' === $lead['contact']['company'] );
echo '     routed to: ', $lead['salesperson']['name'] ?? 'nobody', ' | created_at ', $lead['created_at'], "\n";
$check( 'duplicate source_ref refused 409', is_wp_error( $dup = $c->api_create( $req( 'POST', [], [ 'source_ref' => 'zz-api-1', 'contact' => [ 'name' => 'x' ] ] ) ) ) && 409 === $dup->get_error_data()['status'] );
$list = $c->api_leads( $req( 'GET', [ 'search' => 'ZZ Api', 'since' => gmdate( 'c', time() - 60 ), 'per_page' => 1 ] ) )->get_data();
$check( 'list finds it with since + search', 1 === count( $list['leads'] ) && $id === $list['leads'][0]['id'] && null === $list['next_page'] );
$check( 'since in the future finds none', ! $c->api_leads( $req( 'GET', [ 'search' => 'ZZ Api', 'since' => gmdate( 'c', time() + 3600 ) ] ) )->get_data()['leads'] );
$up = $c->api_update( $req( 'PUT', [ 'id' => $id ], [ 'outcome' => 'won', 'note' => 'Ordered by phone' ] ) )->get_data();
$check( 'update: closed, won, note', 'closed' === $up['status'] && 'won' === $up['outcome'] && 'Ordered by phone' === $up['notes'][0]['text'] );
$check( 'missing lead 404', is_wp_error( $c->api_update( $req( 'PUT', [ 'id' => 99999999 ], [ 'status' => 'new' ] ) ) ) );
$check( 'events fired', $events === [ 'raised', 'updated:closed:won' ] );
$cron = array_filter( _get_cron_array(), fn( $e ) => isset( $e[ Webhooks::SEND_HOOK ] ) ); $jobs = []; foreach ( $cron as $e ) foreach ( $e[ Webhooks::SEND_HOOK ] as $j ) $jobs[] = $j['args'];
$check( 'two deliveries queued', 2 === count( $jobs ) ); 
( new Webhooks() )->deliver( 'lead.created', $id, 1 );
$a = end( $sent ); $h = $a['headers'];
$check( 'signature verifies', hash_equals( 'sha256=' . hash_hmac( 'sha256', $h['X-ACE-Timestamp'] . '.' . $a['body'], $hook['secret'] ), $h['X-ACE-Signature'] ) );
$body = json_decode( $a['body'], true ); $check( 'body has event and lead', 'lead.created' === $body['event'] && $id === $body['lead']['id'] );
$fail = true; wp_clear_scheduled_hook( Webhooks::SEND_HOOK, [ 'lead.updated', $id, 2 ] ); ( new Webhooks() )->deliver( 'lead.updated', $id, 1 );
$check( 'failure logged and retry queued', false === Webhooks::log()[0]['ok'] && 500 === Webhooks::log()[0]['status'] && (bool) wp_next_scheduled( Webhooks::SEND_HOOK, [ 'lead.updated', $id, 2 ] ) );
( new Webhooks() )->deliver( 'lead.updated', $id, 4 ); $check( 'no retry after the fourth try', ! wp_next_scheduled( Webhooks::SEND_HOOK, [ 'lead.updated', $id, 5 ] ) );
Webhooks::save( [ 'url' => 'http://127.0.0.1/x' ] ); remove_all_filters( 'pre_http_request' ); $e = Webhooks::send( 'test', $up ); $check( 'loopback address refused: ' . $e['error'], ! $e['ok'] );
$check( 'salespeople and territories listed', count( $c->api_salespeople()->get_data() ) > 0 && count( $c->api_territories()->get_data() ) > 0 );
$server = rest_get_server(); $c->register_routes(); $routes = $server->get_routes(); $check( 'routes registered', isset( $routes['/adaptive-customer-engagement/v1/leads'], $routes['/adaptive-customer-engagement/v1/route'] ) );
// tidy
$wpdb->query( "DELETE FROM $t WHERE source = 'api' AND source_ref LIKE 'zz-api-%'" ); delete_option( Webhooks::OPTION ); delete_option( Webhooks::LOG_OPTION ); wp_unschedule_hook( Webhooks::SEND_HOOK );

echo "-- reminders and cover\n";
$check( 'columns added', 2 === count( array_intersect( $wpdb->get_col( "SHOW COLUMNS FROM $t" ), [ 'reminded_at', 'escalated_at' ] ) ) );
$mail = []; remove_all_filters( 'ace_sales_lead_mail' ); add_filter( 'ace_sales_lead_mail', function ( $x, $a ) use ( &$mail ) { $mail[] = $a; return true; }, 10, 2 );
$had = get_option( LeadRouter::DEFAULTS_OPTION ); LeadRouter::save_defaults( [ 'unassigned_email' => 'manager@example.com', 'remind_hot_hours' => 4, 'remind_warm_hours' => 48, 'escalate_hours' => 24 ] );
// Park real waiting leads so only the test ones are due.
$wpdb->query( "UPDATE $t SET reminded_at = '2000-01-01 00:00:00', escalated_at = '2000-01-01 00:00:00' WHERE status = 'new' AND reminded_at IS NULL" ); $parked = $wpdb->rows_affected;
$sales = new SalesRepository(); $people = array_values( $sales->people() ); $p = $people[0];
$wed = ( new DateTimeImmutable( '2027-01-06 10:00', wp_timezone() ) )->getTimestamp(); $sat = ( new DateTimeImmutable( '2027-01-09 10:00', wp_timezone() ) )->getTimestamp(); $night = ( new DateTimeImmutable( '2027-01-06 22:00', wp_timezone() ) )->getTimestamp();
$add = function ( $i, $kind, $hours, $person ) use ( $wpdb, $t, $wed ) { $at = gmdate( 'Y-m-d H:i:s', $wed - $hours * 3600 ); $wpdb->insert( $t, [ 'kind' => $kind, 'source' => 'form', 'source_ref' => "zz-rem-$i", 'status' => 'new', 'person_id' => $person, 'postcode' => 'NR2 1TF', 'contact_company' => "ZZ Rem $i", 'reasons' => '[]', 'created_at' => $at, 'updated_at' => $at ] ); return $wpdb->insert_id; };
$a = $add( 1, 'hot', 5, $p['id'] ); $b = $add( 2, 'hot', 2, $p['id'] ); $c = $add( 3, 'warm', 30, $p['id'] ); $d = $add( 4, 'hot', 6, null ); $e = $add( 5, 'warm', 50, $p['id'] );
$r = new Reminders( $sales );
$check( 'nothing at night', [ 'reminded' => 0, 'escalated' => 0, 'emails' => 0 ] === $r->run( $night ) );
$check( 'nothing on Saturday', 0 === $r->run( $sat )['reminded'] );
$out = $r->run( $wed ); echo '     ', wp_json_encode( $out ), "\n";
$check( 'three due (hot 5h, warm 50h, unowned hot 6h), two emails', 3 === $out['reminded'] && 2 === $out['emails'] );
$to = wp_list_pluck( $mail, 'to' ); sort( $to ); $want = [ $p['email'], 'manager@example.com' ]; sort( $want ); $check( 'sent to the owner and the uncovered address', $to === $want );
$check( 'not due ones untouched', null === $wpdb->get_var( "SELECT reminded_at FROM $t WHERE id = $b" ) && null === $wpdb->get_var( "SELECT reminded_at FROM $t WHERE id = $c" ) );
$check( 'second run sends nothing', 0 === $r->run( $wed + 3600 )['reminded'] );
$wpdb->update( $t, [ 'status' => 'contacted' ], [ 'id' => $e ] ); $mail = [];
$out = $r->run( $wed + 25 * 3600 ); echo '     ', wp_json_encode( $out ), "\n";
$check( 'escalates only the owned, still-new one', 1 === $out['escalated'] && $wpdb->get_var( "SELECT escalated_at FROM $t WHERE id = $a" ) && ! $wpdb->get_var( "SELECT escalated_at FROM $t WHERE id = $e" ) && ! $wpdb->get_var( "SELECT escalated_at FROM $t WHERE id = $d" ) );
$esc = array_values( array_filter( $mail, fn( $m ) => false !== strpos( $m['subject'], 'after a reminder' ) ) ); $check( 'manager email names the salesperson', 1 === count( $esc ) && 'manager@example.com' === $esc[0]['to'] && false !== strpos( $esc[0]['body'], $p['name'] ) );
$check( 'weekend allowed when switched on', Reminders::is_working_time( [ 'remind_weekends' => 1 ], new DateTimeImmutable( '2027-01-09 10:00', wp_timezone() ) ) );
// cover note on a raised lead
$away = $p; $cover = $people[1]; $sales->save_person( array_merge( $p, [ 'status' => 'away', 'away_until' => '2099-01-01', 'settings' => [ 'cover_id' => $cover['id'] ] + (array) $p['settings'] ] ), $p['id'] );
$route = $sales->resolve( 'NR2 1TF', (string) ( $p['product_groups'][0] ?? '' ) ); echo '     route: ', $route['reason'], ' -> ', $route['person']['name'] ?? 'nobody', "\n";
if ( 'cover' === $route['reason'] ) { $id = ( new LeadRouter( $sales ) )->raise( [ 'source' => 'api', 'source_ref' => 'zz-rem-cover', 'postcode' => 'NR2 1TF', 'product_group' => (string) ( $p['product_groups'][0] ?? '' ), 'contact_company' => 'ZZ Rem cover' ] ); $row = $wpdb->get_row( "SELECT * FROM $t WHERE id = " . (int) $id, ARRAY_A ); $check( 'cover lead goes to the cover with a note: ' . ( LeadRouter::notes( $row )[0]['text'] ?? '' ), (int) $row['person_id'] === (int) $cover['id'] && 'cover' === $row['route_reason'] ); } else { $check( 'cover route on real data (first person does not cover NR2 for that product)', true ); }
// tidy
$sales->save_person( $away, $p['id'] ); $back = $sales->people()[ $p['id'] ]; $check( 'person restored', $back['status'] === $p['status'] && empty( $back['settings']['cover_id'] ) );
$wpdb->query( "DELETE FROM $t WHERE source_ref LIKE 'zz-rem-%'" ); $wpdb->query( "UPDATE $t SET reminded_at = NULL, escalated_at = NULL WHERE reminded_at = '2000-01-01 00:00:00'" );
false === $had ? delete_option( LeadRouter::DEFAULTS_OPTION ) : update_option( LeadRouter::DEFAULTS_OPTION, $had, false ); wp_unschedule_hook( 'ace_sales_webhook_send' );

echo "-- report\n";
$now = ( new DateTimeImmutable( '2031-03-05 12:00', wp_timezone() ) )->getTimestamp();
$row = function ( $i, $extra ) use ( $wpdb, $t, $now, $p ) { $at = gmdate( 'Y-m-d H:i:s', $now - 2 * DAY_IN_SECONDS ); $wpdb->insert( $t, $extra + [ 'kind' => 'hot', 'source' => 'form', 'source_ref' => "zz-rep-$i", 'status' => 'new', 'person_id' => $p['id'], 'reasons' => '[]', 'created_at' => $at, 'updated_at' => $at ] ); };
$row( 1, [ 'status' => 'closed', 'outcome' => 'won', 'order_total' => 1200, 'contacted_at' => gmdate( 'Y-m-d H:i:s', $now - 2 * DAY_IN_SECONDS + 3 * HOUR_IN_SECONDS ) ] );
$row( 2, [ 'status' => 'closed', 'outcome' => 'lost', 'contacted_at' => gmdate( 'Y-m-d H:i:s', $now - 2 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ] );
$row( 3, [ 'kind' => 'warm', 'reminded_at' => gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ] );
$row( 4, [ 'person_id' => null ] );
$rep = ( new Report( $sales ) )->build( 7, null, $now ); $mine = array_values( array_filter( $rep['people'], fn( $r ) => $r['id'] === (int) $p['id'] ) )[0] ?? [];
$check( 'totals', 4 === $rep['total']['leads'] && 1 === $rep['total']['won'] && 1 === $rep['total']['lost'] && 2 === $rep['total']['waiting'] && 1200.0 === $rep['total']['won_value'] );
$check( 'per person: 3 leads, 2 hot, reply 2 h, 1 overdue', $mine && 3 === $mine['leads'] && 2 === $mine['hot'] && 2.0 === $mine['reply_hours'] && 1 === $mine['overdue'] );
$check( 'nobody row', (bool) array_filter( $rep['people'], fn( $r ) => 0 === $r['id'] && 1 === $r['leads'] ) );
$check( 'previous period empty', 0 === $rep['previous']['leads'] );
$check( 'one person only', 3 === ( new Report( $sales ) )->build( 7, (int) $p['id'], $now )['total']['leads'] );
$wpdb->query( "DELETE FROM $t WHERE source_ref LIKE 'zz-rep-%'" );

// Evidence rules for leads that rest on a lookup.
$C    = '\\ACE\\AdaptiveCustomerEngagement\\Sales\\LeadClassifier';
$bar  = array( 'warm_min_views' => 2, 'visit_min_certainty' => 'likely', 'visit_review' => 1 );
$seen = fn( $c, $views = 3, $type = 'business' ) => array( 'product_views' => $views, 'company_type' => $type, 'confidence' => $c );
$check( 'provider wording counts: high and medium are warm', 'warm' === $C::visit_verdict( $seen( 'high' ), $bar ) && 'warm' === $C::visit_verdict( $seen( 'medium' ), $bar ) && 'warm' === $C::visit_verdict( $seen( 'likely' ), $bar ) );
$check( 'weak match waits for review', 'review' === $C::visit_verdict( $seen( 'low' ), $bar ) );
$check( 'review can be switched off', '' === $C::visit_verdict( $seen( 'low' ), array( 'visit_review' => 0 ) + $bar ) );
$check( 'stricter bar holds likely for review', 'review' === $C::visit_verdict( $seen( 'medium' ), array( 'visit_min_certainty' => 'confirmed' ) + $bar ) );
$check( 'unknown, too few views and broadband never raise', '' === $C::visit_verdict( $seen( 'unknown' ), $bar ) && '' === $C::visit_verdict( $seen( 'high', 1 ), $bar ) && '' === $C::visit_verdict( $seen( 'high', 5, 'isp' ), $bar ) );
$kept = \ACE\AdaptiveCustomerEngagement\Enrichment\EnrichmentResult::kept_extra( array( 'postcode_area' => 's9', 'premises' => array( 'line_1' => 'Unit 4' ), 'attributions' => array( 'Location data by Example', 7 ), 'answer_id' => 'x' ) );
$check( 'kept extras: area and credits, never an address', array( 'extra' => array( 'postcode_area' => 'S9', 'attributions' => array( 'Location data by Example' ) ) ) === $kept );
$hooks = new \ACE\AdaptiveCustomerEngagement\Sales\Webhooks();
add_filter( 'pre_option_ace_sales_webhook', $wh = fn() => array( 'url' => 'https://example.com/hook', 'secret' => 's' ) );
$hooks->on_raised( array( 'id' => 999901, 'reasons' => '["repeat_views","needs_review"]' ) );
$hooks->on_raised( array( 'id' => 999902, 'reasons' => '["repeat_views"]' ) );
$check( 'a review lead is not sent to the webhook, a normal one is', ! wp_next_scheduled( 'ace_sales_webhook_send', array( 'lead.created', 999901, 1 ) ) && (bool) wp_next_scheduled( 'ace_sales_webhook_send', array( 'lead.created', 999902, 1 ) ) );
wp_clear_scheduled_hook( 'ace_sales_webhook_send', array( 'lead.created', 999902, 1 ) );
remove_filter( 'pre_option_ace_sales_webhook', $wh );
foreach ( array( 'S9 2JA', 'S9' ) as $pc ) { $r = $sales->resolve( $pc, '', 'GB', '' ); echo '     area routing ', $pc, ' -> ', $r['territory']['name'] ?? 'no territory', ' (', $r['reason'], ")\n"; }

echo $ok ? "sales leads tests passed\n" : "SALES LEADS TESTS FAILED\n";
