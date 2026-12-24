<?php
/**
 * The built-in lookup: what kind of network a visit came through, and nothing more.
 *
 * It never names an organisation. Companies in the reports come from what visitors tell the site
 * themselves on a form, in a chat or with an order.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Enrichment;

defined( 'ABSPATH' ) || exit;

final class NetworkProvider implements ProviderInterface {
	public function get_name(): string {
		return 'network';
	}

	public function is_configured(): bool {
		return true;
	}

	public function lookup( string $ip ): EnrichmentResult {
		$result           = new EnrichmentResult();
		$result->provider = 'network';
		$origin           = DnsIntel::cymru_origin( $ip );
		$asn              = $origin['asn'] ?? null;
		$as_name          = $asn ? DnsIntel::cymru_as_name( $asn ) : null;

		$result->asn          = $asn ? 'AS' . $asn : null;
		// The network's own name is left out: a business with its own network would be named by it.
		$result->country_code = $origin['country'] ?? null;
		$result->is_hosting   = DnsIntel::is_hosting_asn( $asn );
		$result->company_type = $result->is_hosting ? 'hosting' : ( EnrichmentService::network_type( $asn ) ?: DnsIntel::network_kind( $as_name ) );
		$result->raw          = array_filter( array( 'network_kind' => $result->company_type ) );
		if ( null === $origin ) {
			return EnrichmentResult::error( 'network', 'NO_DATA' );
		}
		return $result;
	}
}
