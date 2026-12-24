<?php
/**
 * Enrichment provider registry.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Enrichment;

use ACE\AdaptiveCustomerEngagement\Settings;

defined( 'ABSPATH' ) || exit;

final class ProviderRegistry {
	/**
	 * Providers added by other plugins.
	 *
	 * @return array<string, array{label:string, provider:ProviderInterface}>
	 */
	public static function extra_providers(): array {
		/**
		 * Add a lookup provider. Key each entry by a lower-case slug and give a label for the settings
		 * screen and an object implementing ProviderInterface. The provider keeps its own settings.
		 *
		 * @param array<string, array{label:string, provider:ProviderInterface}> $providers Providers.
		 */
		$providers = apply_filters( 'ace_enrichment_providers', array() );
		$clean     = array();
		foreach ( is_array( $providers ) ? $providers : array() as $slug => $entry ) {
			if ( is_array( $entry ) && ( $entry['provider'] ?? null ) instanceof ProviderInterface && ! in_array( sanitize_key( (string) $slug ), array( '', 'none', 'keyless', 'ipregistry', 'ipinfo' ), true ) ) {
				$clean[ sanitize_key( (string) $slug ) ] = array( 'label' => sanitize_text_field( (string) ( $entry['label'] ?? $slug ) ), 'provider' => $entry['provider'] );
			}
		}
		return $clean;
	}

	/**
	 * Get the currently selected provider.
	 *
	 * @return ProviderInterface
	 */
	public function get_active_provider(): ProviderInterface {
		$settings = Settings::get();
		$provider = sanitize_key( (string) ( $settings['enrichment']['provider'] ?? 'none' ) );

		switch ( $provider ) {
			case 'ipregistry':
				return new IpregistryProvider();
			case 'ipinfo':
				return new IpinfoProvider();
			case 'keyless':
				return new KeylessProvider();
			case 'none':
				return new NullProvider();
			default:
				$extra = self::extra_providers()[ $provider ]['provider'] ?? null;
				return $extra instanceof ProviderInterface ? $extra : new NullProvider();
		}
	}
}
