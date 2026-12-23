<?php
/** Standalone resolver harness. Run: php tests/sales-territory-test.php. No WordPress needed. */
if ( 'cli' !== PHP_SAPI ) { http_response_code( 403 ); exit; }
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/includes/Sales/TerritoryResolver.php';
use ACE\AdaptiveCustomerEngagement\Sales\TerritoryResolver as R;

$fails = 0;
function check( string $label, $actual, $expected ): void {
	global $fails;
	if ( $actual !== $expected ) { $fails++; echo "FAIL $label: got " . var_export( $actual, true ) . ', wanted ' . var_export( $expected, true ) . "\n"; }
}

check( 'full postcode', R::outward( 's6 2ab' ), 'S6' );
check( 'london form', R::outward( 'EC1A 1BB' ), 'EC1A' );
check( 'outward kept', R::outward( 'S60' ), 'S60' );
check( 'area only S not SA', R::match_score( 'S*', 'SA1' ), 0 );
check( 'area S takes S6', R::match_score( 'S', 'S6' ) > 0, true );
check( 'wild B1 takes B14', R::match_score( 'B1*', 'B14' ) > 0, true );
check( 'exact B1 not B14', R::match_score( 'B1', 'B14' ), 0 );
check( 'exact beats wild', R::match_score( 'B1', 'B1' ) > R::match_score( 'B1*', 'B1' ), true );
check( 'bad prefix', R::normalise_prefix( '12*' ), '' );
check( 'tidy prefix', R::normalise_prefix( ' s6* ' ), 'S6*' );

$people = array(
	1 => array( 'id' => 1, 'name' => 'Bins North', 'product_groups' => array( 'bins' ), 'status' => 'available' ),
	2 => array( 'id' => 2, 'name' => 'Machinery North', 'product_groups' => array( 'machinery' ), 'status' => 'available' ),
	3 => array( 'id' => 3, 'name' => 'Rotherham Bins', 'product_groups' => array( 'bins' ), 'status' => 'away', 'away_until' => '2027-01-10' ),
	4 => array( 'id' => 4, 'name' => 'Opted out', 'product_groups' => array(), 'status' => 'off' ),
);
$territories = array(
	array( 'id' => 10, 'country_code' => 'GB', 'enabled' => 1, 'priority' => 0, 'prefixes' => array( 'S*', 'DN*', 'LS*' ), 'assignments' => array( array( 'person_id' => 1 ), array( 'person_id' => 2 ) ) ),
	array( 'id' => 11, 'country_code' => 'GB', 'enabled' => 1, 'priority' => 0, 'prefixes' => array( 'S60*', 'S61', 'S62', 'S63', 'S64', 'S65', 'S66' ), 'assignments' => array( array( 'person_id' => 3 ) ) ),
	array( 'id' => 12, 'country_code' => 'GB', 'enabled' => 0, 'priority' => 0, 'prefixes' => array( 'HU*' ), 'assignments' => array( array( 'person_id' => 1 ) ) ),
	array( 'id' => 13, 'country_code' => 'GB', 'enabled' => 1, 'priority' => 0, 'prefixes' => array( 'YO*' ), 'assignments' => array( array( 'person_id' => 4 ) ) ),
);

$r = R::resolve( 'S6 2AB', 'bins', $territories, $people, 'GB', '2027-01-04' );
check( 'sheffield bins', $r['person']['id'] ?? null, 1 );
check( 'no fallback', $r['fallback'], false );
$r = R::resolve( 'S6 2AB', 'machinery', $territories, $people, 'GB', '2027-01-04' );
check( 'sheffield machinery', $r['person']['id'] ?? null, 2 );
$r = R::resolve( 'S65 1AA', 'bins', $territories, $people, 'GB', '2027-01-04' );
check( 'rotherham away falls over', $r['person']['id'] ?? null, 1 );
check( 'marked fallback', $r['fallback'], true );
check( 'tried list', $r['tried'], array( 3 ) );
$r = R::resolve( 'S65 1AA', 'bins', $territories, $people, 'GB', '2027-01-11' );
check( 'rotherham back from holiday', $r['person']['id'] ?? null, 3 );
$r = R::resolve( 'S65 1AA', 'machinery', $territories, $people, 'GB', '2027-01-04' );
check( 'rotherham machinery uses wider area', $r['person']['id'] ?? null, 2 );
$r = R::resolve( 'HU1 1AA', 'bins', $territories, $people, 'GB', '2027-01-04' );
check( 'area off', array( $r['person'], $r['reason'] ), array( null, 'area_off' ) );
$r = R::resolve( 'YO1 1AA', 'bins', $territories, $people, 'GB', '2027-01-04' );
check( 'opted out person', array( $r['person'], $r['reason'] ), array( null, 'nobody_available' ) );
$r = R::resolve( 'SA1 1AA', 'bins', $territories, $people, 'GB', '2027-01-04' );
check( 'swansea not sheffield', $r['reason'], 'no_territory' );
$r = R::resolve( 'S6 2AB', 'bins', $territories, $people, 'US', '2027-01-04' );
check( 'other country', $r['reason'], 'no_territory' );

echo $fails ? "$fails failed\n" : "sales territory tests passed\n";
exit( $fails ? 1 : 0 );
