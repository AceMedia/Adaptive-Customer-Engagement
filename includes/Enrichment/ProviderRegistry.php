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
	 * @return array<string, array{label:string, provider:ProviderInterface, needs_key:bool}>
	 */
	public static function extra_providers(): array {
		/**
		 * Add a lookup provider. Key each entry by a lower-case slug and give a label for the settings
		 * screen and an object implementing ProviderInterface. Set needs_key to true to use the API key
		 * field on the settings screen; otherwise the provider keeps its own settings.
		 *
		 * @param array<string, array{label:string, provider:ProviderInterface}> $providers Providers.
		 */
		$providers = apply_filters( 'ace_enrichment_providers', array() );
		$clean     = array();
		foreach ( is_array( $providers ) ? $providers : array() as $slug => $entry ) {
			if ( is_array( $entry ) && ( $entry['provider'] ?? null ) instanceof ProviderInterface && ! in_array( sanitize_key( (string) $slug ), array( '', 'none', 'network' ), true ) ) {
				$clean[ sanitize_key( (string) $slug ) ] = array( 'label' => sanitize_text_field( (string) ( $entry['label'] ?? $slug ) ), 'provider' => $entry['provider'], 'needs_key' => ! empty( $entry['needs_key'] ) );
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
			case 'none':
				return new NullProvider();
			case 'network':
				return new NetworkProvider();
			default:
				// A provider that is no longer installed falls back to the network type only.
				$extra = self::extra_providers()[ $provider ]['provider'] ?? null;
				return $extra instanceof ProviderInterface ? $extra : new NetworkProvider();
		}
	}
}
