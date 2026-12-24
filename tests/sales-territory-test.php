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

// Time off booked ahead starts and ends on its own days.
$booked = array( 'status' => 'away', 'away_until' => '2027-01-10', 'settings' => array( 'away_from' => '2027-01-05' ) );
foreach ( array( '2027-01-04' => true, '2027-01-05' => false, '2027-01-10' => false, '2027-01-11' => true ) as $day => $free ) {
	check( 'booked time off on ' . $day, \ACE\AdaptiveCustomerEngagement\Sales\TerritoryResolver::is_available( $booked, $day ), $free );
}

// Holiday cover: someone away names a colleague, who takes the lead until the return date.
$covered                         = $people;
$covered[3]['settings']          = array( 'cover_id' => 2 );
$r = R::resolve( 'S65 1AA', 'bins', $territories, $covered, 'GB', '2027-01-04' );
check( 'cover takes the lead', $r['person']['id'] ?? null, 2 );
check( 'cover reason', $r['reason'], 'cover' );
check( 'cover names who is away', $r['covering_for']['id'] ?? null, 3 );
$r = R::resolve( 'S65 1AA', 'bins', $territories, $covered, 'GB', '2027-01-11' );
check( 'cover ends after the return date', array( $r['person']['id'] ?? null, $r['reason'] ), array( 3, 'matched' ) );
$covered[3]['settings']['cover_id'] = 4;
$r = R::resolve( 'S65 1AA', 'bins', $territories, $covered, 'GB', '2027-01-04' );
check( 'cover who is off is skipped', $r['person']['id'] ?? null, 1 );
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


// Brands: a brand's own rep beats the general one, and an unknown brand rules nobody out.
$bp = array(
	1 => array( 'id' => 1, 'name' => 'General machinery', 'product_groups' => array( 'machinery' ), 'brands' => array(), 'status' => 'available' ),
	2 => array( 'id' => 2, 'name' => 'Capital rep', 'product_groups' => array( 'machinery' ), 'brands' => array( 'capital' ), 'status' => 'available' ),
	3 => array( 'id' => 3, 'name' => 'Taylor bins rep', 'product_groups' => array( 'bins' ), 'brands' => array( 'taylor' ), 'status' => 'available' ),
);
$bt = array( array( 'id' => 20, 'country_code' => 'GB', 'enabled' => 1, 'priority' => 0, 'prefixes' => array( 'S*' ), 'assignments' => array( array( 'person_id' => 1 ), array( 'person_id' => 2 ), array( 'person_id' => 3 ) ) ) );
check( 'brand rep wins over general', R::resolve( 'S6 2AB', 'machinery', $bt, $bp, 'GB', '2027-01-04', 'capital' )['person']['id'] ?? null, 2 );
check( 'other brand goes to general', R::resolve( 'S6 2AB', 'machinery', $bt, $bp, 'GB', '2027-01-04', 'duraflex' )['person']['id'] ?? null, 1 );
check( 'unknown brand keeps list order', R::resolve( 'S6 2AB', 'machinery', $bt, $bp, 'GB', '2027-01-04', '' )['person']['id'] ?? null, 1 );
check( 'brand rep does not take another brand', R::resolve( 'S6 2AB', 'bins', $bt, $bp, 'GB', '2027-01-04', 'duraflex' )['reason'], 'nobody_for_product' );
check( 'brand and product both match', R::resolve( 'S6 2AB', 'bins', $bt, $bp, 'GB', '2027-01-04', 'taylor' )['person']['id'] ?? null, 3 );
$bt[0]['assignments'][0]['brands'] = array( 'duraflex' );
check( 'territory can narrow a person to a brand', R::resolve( 'S6 2AB', 'machinery', $bt, $bp, 'GB', '2027-01-04', 'capital' )['person']['id'] ?? null, 2 );

require dirname( __DIR__ ) . '/includes/Sales/LeadClassifier.php';
use ACE\AdaptiveCustomerEngagement\Sales\LeadClassifier as L;

$t = L::thresholds( array( 'hot_min_total' => 8000 ), array( 'settings' => array( 'hot_min_items' => 100, 'hot_min_total' => 0, 'notify' => 'digest' ) ) );
check( 'person items override', $t['hot_min_items'], 100 );
check( 'site total kept when person has none', $t['hot_min_total'], 8000 );
check( 'person notify', $t['notify'], 'digest' );
$d = L::thresholds( array() );
check( 'two bins is not a lead', L::classify_order( array( 'item_count' => 2, 'total' => 900, 'has_company' => true ), $d )['kind'], '' );
check( 'big basket is hot', L::classify_order( array( 'item_count' => 40, 'total' => 900 ), $d ), array( 'kind' => 'hot', 'reasons' => array( 'items' ) ) );
check( 'big value new business', L::classify_order( array( 'item_count' => 1, 'total' => 50000, 'has_company' => true ), $d )['reasons'], array( 'value', 'new_business' ) );
check( 'existing client not new business', L::classify_order( array( 'item_count' => 1, 'total' => 50000, 'has_company' => true, 'existing_client' => true ), $d )['reasons'], array( 'value' ) );
check( 'council small order is hot', L::classify_order( array( 'item_count' => 1, 'total' => 300, 'company_type' => 'government', 'has_company' => true ), $d )['reasons'], array( 'public_body', 'new_business' ) );
check( 'warm visit', L::is_warm_visit( array( 'product_views' => 4, 'confidence' => 'likely', 'company_type' => 'government' ), $d ), true );
check( 'broadband is never warm', L::is_warm_visit( array( 'product_views' => 9, 'confidence' => 'likely', 'company_type' => 'isp' ), $d ), false );
check( 'weak match is not warm', L::is_warm_visit( array( 'product_views' => 9, 'confidence' => 'weak' ), $d ), false );
check( 'postcode in text', L::find_postcode( 'We are at 3 High St, Norwich nr1 3ab thanks' ), 'NR1 3AB' );
$words = array( 'bins' => array( 'bin', 'container' ), 'machinery' => array( 'compactor', 'baler' ) );
check( 'machinery text', L::group_for_text( 'Quote for a static compactor and a baler', $words ), 'machinery' );
check( 'bins text', L::group_for_text( '12 x 1100 litre bins', $words ), 'bins' );
check( 'no group', L::group_for_text( 'hello', $words ), '' );
$c = L::contact_from_fields( array( 'first_name' => 'Sam', 'last_name' => 'Lee', 'your_email' => 'sam@norwich.gov.uk', 'organisation' => 'Norwich City Council', 'telephone' => '01603 000000', 'message' => 'Need 12 bins delivered to NR1 3AB' ) );
check( 'contact', array( $c['name'], $c['email'], $c['company'], $c['phone'], $c['postcode'] ), array( 'Sam Lee', 'sam@norwich.gov.uk', 'Norwich City Council', '01603 000000', 'NR1 3AB' ) );

echo $fails ? "$fails failed\n" : "sales territory tests passed\n";
exit( $fails ? 1 : 0 );
