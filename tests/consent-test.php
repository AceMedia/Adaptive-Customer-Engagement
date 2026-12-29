<?php
/**
 * What the server does with and without consent. Everything is written in a transaction and rolled back.
 *
 *   wp --url=<site> eval-file tests/consent-test.php
 *
 * @package AdaptiveCustomerEngagement
 */

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Enrichment\EnrichmentResult;
use ACE\AdaptiveCustomerEngagement\Enrichment\ProviderInterface;
use ACE\AdaptiveCustomerEngagement\Settings;
use ACE\AdaptiveCustomerEngagement\Tracking\ConsentDisclosure;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	echo "Run with wp eval-file on a local development site (WP_LOCAL_DEV).\n";
	return;
}
if ( ! class_exists( Settings::class ) ) {
	echo "The plugin has to be active on this site, so its routes are registered.\n";
	return;
}
Schema::install();
global $wpdb;
$ok    = true;
$check = static function ( $label, $pass ) use ( &$ok ) {
	echo $pass ? 'ok   ' : 'FAIL ', $label, "\n";
	$ok = $ok && $pass;
};

$provider = new class() implements ProviderInterface {
	public $agreed = 0;
	public $alone  = 0;
	public $sure   = 'likely';
	public function get_name(): string { return 'consenttest'; }
	public function is_configured(): bool { return true; }
	private function answer(): EnrichmentResult {
		$r = new EnrichmentResult();
		$r->provider       = 'consenttest';
		$r->company_name   = 'Consent Test Skips Ltd';
		$r->company_domain = 'consent-test-skips.example';
		$r->confidence     = $this->sure;
		$r->raw            = array( 'ptr' => null );
		return $r;
	}
	public function lookup( string $ip ): EnrichmentResult { ++$this->agreed; return $this->answer(); }
	public function lookup_without_consent( string $ip ): EnrichmentResult { ++$this->alone; return $this->answer(); }
};
add_filter( 'ace_enrichment_providers', static function () use ( $provider ) { return array( 'consenttest' => array( 'label' => 'Test', 'provider' => $provider ) ); }, 99 );

$ip   = '81.2.69.160';
$mode = array( 'consent' => 'banner', 'without_consent' => 'off' );
$rule = 'optin';
add_filter( 'ace_engagement_visitor_rule', static function () use ( &$rule ) { return $rule; }, 99 );
$told = array();
remove_all_actions( 'ace_business_declared' );
add_action( 'ace_business_declared', static function ( $one ) use ( &$told ) { $told[] = $one; } );
$base = Settings::get();
add_filter( 'ace_client_ip', static function () use ( &$ip ) { return $ip; }, 99 );
$name = ( new ReflectionClass( Settings::class ) )->getConstant( 'OPTION_NAME' ) ?: 'ace_settings';
add_filter( 'pre_option_' . $name, static function () use ( $base, &$mode ) {
	$s = $base;
	$s['enabled'] = true;
	$s['tracking'] = array_merge( $s['tracking'], $mode );
	$s['enrichment']['provider'] = 'consenttest';
	return $s;
}, 99 );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';
unset( $_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC'] );
wp_set_current_user( 0 );

$sessions = Schema::table_name( 'sessions' );
$rows     = static function () use ( $wpdb, $sessions ) { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$sessions}" ); }; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$company  = static function () use ( $wpdb ) { return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE domain = %s', Schema::table_name( 'companies' ), 'consent-test-skips.example' ), ARRAY_A ); };
$post     = static function ( string $route, ?array $body = null ) {
	$r = new WP_REST_Request( 'POST', '/adaptive-customer-engagement/v1' . $route );
	if ( null !== $body ) {
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	}
	return rest_do_request( $r );
};
$visit = array( 'event_type' => 'pageview', 'session_uuid' => wp_generate_uuid4(), 'visitor_uuid' => wp_generate_uuid4(), 'url' => home_url( '/' ), 'path' => '/' );
$forget = static function () use ( &$ip ) { delete_transient( 'ace_lookup_' . substr( hash_hmac( 'sha256', $ip, (string) get_transient( 'ace_lookup_day' ) ), 0, 40 ) ); };

$wpdb->query( 'START TRANSACTION' );
try {
	$start = $rows();
	$reply = $post( '/track', $visit )->get_data();
	$check( 'a visit without consent is refused', 'no_consent' === ( $reply['reason'] ?? '' ) );
	$post( '/track', array( 'consent' => 'true' ) + $visit );
	$check( 'nothing is stored or looked up for it', $start === $rows() && 0 === $provider->agreed + $provider->alone );
	$status = $post( '/business-visit' )->get_status();
	$check( 'the lookup without cookies is off by default', 204 === $status && 0 === $provider->alone );

	$mode['without_consent'] = 'business';
	$post( '/business-visit' );
	$rule = 'optout';
	$post( '/business-visit' );
	$check( 'switched on, it still does nothing where the rules do not allow it', 0 === $provider->alone );
	$rule = 'business';
	$_SERVER['HTTP_SEC_GPC'] = '1';
	$post( '/business-visit' );
	unset( $_SERVER['HTTP_SEC_GPC'] );
	$_COOKIE['ace_no_lookup'] = '1';
	$post( '/business-visit' );
	unset( $_COOKIE['ace_no_lookup'] );
	$check( 'a browser refusal or an opt-out stops it', 0 === $provider->alone );
	$provider->sure = 'weak';
	$post( '/business-visit' );
	$check( 'a weak guess is not kept', 1 === $provider->alone && ! $company() );
	$forget();
	$provider->sure = 'likely';
	$reply = $post( '/business-visit' );
	$post( '/business-visit' );
	$row = $company();
	$check( 'a likely business is noted once a day', 2 === $provider->alone && $row && 1 === (int) $row['total_sessions'] );
	$check( 'the visitor is told nothing', null === $reply->get_data() );
	$check( 'no session is stored', $start === $rows() );
	$check( 'the address is nowhere in the business record', $row && false === strpos( wp_json_encode( $row ), $ip ) );
	$hash  = hash( 'sha256', Settings::get_hash_salt() . '|' . $ip );
	$cache = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ip_hash = %s', Schema::table_name( 'enrichment_cache' ), $hash ) );
	$check( 'no answer is cached against the address', 0 === $cache );

	$post( '/track', array( 'consent' => true ) + $visit );
	$check( 'with consent the visit is stored and looked up', $start + 1 === $rows() && 1 === $provider->agreed );
	$mode['consent'] = 'site';
	$post( '/track', array( 'session_uuid' => wp_generate_uuid4() ) + $visit );
	$check( 'a site that handles consent itself still records visits', $start + 2 === $rows() );

	$answer = null;
	add_filter( 'ace_engagement_visitor_answer', static function () use ( &$answer ) { return $answer; }, 99 );
	$cookie = class_exists( 'Ace_Consent_Settings' ) ? Ace_Consent_Settings::get()['cookie_name'] : 'ace_consent';
	unset( $_COOKIE[ $cookie ] );
	$rule    = 'optin';
	$declare = static function ( string $name, string $person = 'Jo Bloggs', string $from = '' ) use ( &$ip ) { ConsentDisclosure::declare_business( 'form', '1', '' !== $from ? $from : $ip, $name, 'example.test', $person ); };
	$declare( 'Test Skips Ltd' );
	$check( 'an existing visit is not an answer, so nothing is offered', ! $told );
	$answer = true;
	$declare( 'Test Skips Ltd' );
	$check( 'a business that names itself after an accept is offered, with nothing about the person', 1 === count( $told ) && false === strpos( wp_json_encode( $told ), 'Bloggs' ) );
	$declare( 'Jo  Bloggs.' );
	$declare( '' );
	$declare( 'Test Skips Ltd', 'Jo Bloggs', '10.0.0.1' );
	$_SERVER['HTTP_SEC_GPC'] = '1';
	$declare( 'Test Skips Ltd' );
	unset( $_SERVER['HTTP_SEC_GPC'] );
	$answer = null;
	$rule = 'optout';
	$declare( 'Test Skips Ltd' );
	$check( 'a person\'s own name, a private address, a browser refusal or no actual accept is not', 1 === count( $told ) );

	$listed = array_column( ConsentDisclosure::rows(), 'category', 'id' );
	$check( 'the cookie list files visits under analytics and the opt-out under necessary', 'analytics' === $listed['engagement-visits'] && 'necessary' === $listed['engagement-opt-out'] );
	$check( 'the opt-out button is available', false !== strpos( do_shortcode( '[ace_lookup_opt_out]' ), 'ace_no_lookup' ) );
} finally {
	$wpdb->query( 'ROLLBACK' );
	$forget();
}
echo $ok ? "All passed.\n" : "FAILED\n";
