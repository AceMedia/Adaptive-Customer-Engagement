<?php
/** The site's own Companies House key. Run: wp eval-file tests/companies-house-test.php on a local site. Nothing is saved or sent. */
use ACE\AdaptiveCustomerEngagement\Enrichment\CompaniesHouseLookup as Lookup;
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_LOCAL_DEV' ) || ! WP_LOCAL_DEV ) {
	return;
}
require_once dirname( __DIR__ ) . '/adaptive-customer-engagement.php';
$ok    = true;
$check = static function ( $label, $pass ) use ( &$ok ) {
	echo $pass ? 'ok   ' : 'FAIL ', $label, "\n";
	$ok = $ok && $pass;
};
$item = static function ( string $title, string $number, string $status = 'active' ): array { return array( 'title' => $title, 'company_number' => $number, 'company_status' => $status ); };
$check( 'legal endings and punctuation do not matter', Lookup::name_key( "Zz Smith & Son's Ltd." ) === Lookup::name_key( 'ZZ SMITH AND SONS LIMITED' ) );
$check( 'one live company is the answer', '1' === Lookup::pick( 'Zz Foods Ltd', array( $item( 'ZZ FOODS LIMITED', '1' ), $item( 'ZZ FOODS (NORTH) LIMITED', '2' ), $item( 'ZZ FOODS LTD', '3', 'dissolved' ) ) )['company_number'] );
$check( 'two live companies is no answer', null === Lookup::pick( 'Zz Foods Ltd', array( $item( 'ZZ FOODS LIMITED', '1' ), $item( 'ZZ FOODS PLC', '2' ) ) ) );
$calls = 0;
add_filter( 'pre_http_request', static function () use ( &$calls ) { ++$calls; return new WP_Error( 'blocked' ); }, 1 );
$check( 'a staging or local site sends nothing', array( 7 => 'kept' ) === ( new Lookup() )->find( array( 7 => 'kept' ), array( array( 'id' => '1', 'name' => 'Zz Foods Ltd', 'domain' => '' ) ) ) && 0 === $calls );
echo $ok ? "All passed.\n" : "FAILED\n";
