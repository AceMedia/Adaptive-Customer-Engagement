<?php
/**
 * Confirms UK companies on the public register, with the site's own Companies House key.
 *
 * Without a key it does nothing, and an add-on may answer instead.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Enrichment;

use ACE\AdaptiveCustomerEngagement\Settings;

defined( 'ABSPATH' ) || exit;

final class CompaniesHouseLookup {
	private const PAUSE  = 'ace_companies_house_pause';
	private const ENDING = '/\s(LTD|LIMITED|PLC|PUBLIC LIMITED COMPANY|LLP|LIMITED LIABILITY PARTNERSHIP|CIC|COMMUNITY INTEREST COMPANY|CYF|CYFYNGEDIG)$/';
	private const CREDIT = 'Contains public sector information licensed under the Open Government Licence v3.0 (Companies House).';

	public static function key(): string {
		return trim( (string) ( Settings::get()['enrichment']['companies_house_api_key'] ?? '' ) );
	}

	public function register(): void {
		if ( '' !== self::key() ) {
			add_filter( 'ace_company_profiles', array( $this, 'find' ), 5, 2 ); // Before any add-on, so the site's own answer stands.
		}
	}

	/** A name as compared: capitals, no punctuation and no legal ending. */
	public static function name_key( string $name ): string {
		$name = strtoupper( remove_accents( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) );
		$name = trim( (string) preg_replace( '/[^A-Z0-9]+/', ' ', str_replace( array( '&', "'", '.' ), array( ' AND ', '', '' ), $name ) ) );
		return (string) preg_replace( self::ENDING, '', $name );
	}

	/** The one live company with exactly this name. Two of them, or none, is no answer. */
	public static function pick( string $name, array $items ): ?array {
		$key  = self::name_key( $name );
		$same = array_values( array_filter( $items, static function ( $item ) use ( $key ): bool {
			return is_array( $item ) && ! empty( $item['company_number'] ) && 'dissolved' !== ( $item['company_status'] ?? '' ) && self::name_key( (string) ( $item['title'] ?? '' ) ) === $key;
		} ) );
		return '' !== $key && 1 === count( $same ) ? $same[0] : null;
	}

	/**
	 * @param mixed                                                  $found     Details by company ID, or null.
	 * @param array<int,array{id:string,name:string,domain:string}> $companies Companies to look up.
	 * @return mixed
	 */
	public function find( $found, $companies ) {
		if ( PlacesLookupService::is_staging() || get_transient( self::PAUSE ) ) {
			return $found;
		}
		$mine = array();
		foreach ( (array) $companies as $company ) {
			// Only a name with a legal ending is sent: it is a company, never a person.
			if ( ! preg_match( self::ENDING, strtoupper( rtrim( str_replace( '.', '', (string) $company['name'] ) ) ) ) ) {
				continue;
			}
			$reply = wp_remote_get( 'https://api.company-information.service.gov.uk/search/companies?items_per_page=20&q=' . rawurlencode( (string) $company['name'] ), array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 262144,
				'headers'             => array( 'Authorization' => 'Basic ' . base64_encode( self::key() . ':' ), 'Accept' => 'application/json' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			) );
			$code = is_wp_error( $reply ) ? 0 : (int) wp_remote_retrieve_response_code( $reply );
			if ( 200 !== $code ) {
				set_transient( self::PAUSE, 1, in_array( $code, array( 401, 403 ), true ) ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
				break;
			}
			$data = json_decode( (string) wp_remote_retrieve_body( $reply ), true );
			$one  = self::pick( (string) $company['name'], (array) ( $data['items'] ?? array() ) );
			if ( ! $one ) {
				continue;
			}
			$office = (array) ( $one['address'] ?? array() );
			$status = str_replace( '-', '_', sanitize_key( (string) ( $one['company_status'] ?? '' ) ) );
			$mine[ (int) $company['id'] ] = array_filter( array(
				'registered_name' => sanitize_text_field( (string) $one['title'] ),
				'register'        => 'Companies House',
				'number'          => sanitize_text_field( (string) $one['company_number'] ),
				'office'          => array_filter( array(
					'line_1'   => sanitize_text_field( trim( ( $office['premises'] ?? '' ) . ' ' . ( $office['address_line_1'] ?? '' ) ) ),
					'town'     => sanitize_text_field( (string) ( $office['locality'] ?? '' ) ),
					'region'   => sanitize_text_field( (string) ( $office['region'] ?? '' ) ),
					'postcode' => sanitize_text_field( (string) ( $office['postal_code'] ?? '' ) ),
				) ),
				'started_on'      => sanitize_text_field( (string) ( $one['date_of_creation'] ?? '' ) ),
				'status'          => array( 'voluntary_arrangement' => 'arrangement' )[ $status ] ?? $status,
				'credits'         => array( self::CREDIT ),
			) );
		}
		if ( ! $mine ) {
			return $found;
		}
		/** Companies this site has confirmed with its own keys: a list of name, number, place_id and postcode, where known. */
		do_action( 'ace_companies_confirmed', array_values( array_filter( array_map( static function ( $company ) use ( $mine ) {
			$one = $mine[ (int) $company['id'] ] ?? null;
			return $one ? array( 'name' => (string) $company['name'], 'number' => $one['number'] ) : null;
		}, (array) $companies ) ) ) );
		return $mine + (array) $found;
	}
}
