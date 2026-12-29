<?php
/**
 * Prospects: organisations worth contacting, suggested by an add-on and ranked by reasons the site chooses.
 *
 * The plugin holds no data of its own about them and names no trade. An add-on registers a source on the
 * `ace_prospect_sources` filter:
 *
 *     $sources['example'] = array(
 *         'label'   => 'Example source',
 *         'origin'  => 'public business registers', // optional: finishes "We found you through ..."
 *         'country' => 'GB', // optional: where its businesses are, when an item does not say
 *         'choices' => callable(): array|WP_Error   // types: string[]; reasons: id, label, help, within_days, limit (label, min, max, default) or null, words (label, help) or null
 *         'find'    => callable( array $ask ): array|WP_Error // items: ref, name, type, address, postcode, lat, lng, score, url, reasons (sentences); more; credits
 *     );
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Prospects {
	public const OPTION = 'ace_sales_prospects';
	public const SOURCE = 'prospect';
	/** Looks the first page up in the background, for the dashboard widget. */
	public const REFRESH = 'ace_prospects_refresh';
	private const PAGE  = 50;
	private const AREAS = 400;

	/** @var SalesRepository */
	private $sales;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?: new SalesRepository();
	}

	/** Set to "off" on a site that should show no suggested businesses, whatever add-ons it has. */
	public const SWITCH = 'ace_sales_prospects_switch';

	/** The first source an add-on offers, or null when there is none or the site has them switched off. */
	public static function source(): ?array {
		if ( 'off' === get_option( self::SWITCH ) ) {
			return null;
		}
		foreach ( (array) apply_filters( 'ace_prospect_sources', array() ) as $slug => $source ) {
			if ( is_array( $source ) && is_callable( $source['choices'] ?? null ) && is_callable( $source['find'] ?? null ) ) {
				return array( 'slug' => sanitize_key( (string) $slug ) ) + $source;
			}
		}
		return null;
	}

	/** @return array{reasons:array<string,array>,types:array<int,string>,where:string,areas:array<int,string>} */
	public static function settings(): array {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) ) {
			// Until someone chooses, start with what the source suggests, so there is something to look at.
			$saved = (array) ( self::source()['start'] ?? array() );
			if ( $saved && ! ( new SalesRepository() )->territories() ) {
				$saved['where'] = 'everywhere';
			}
		}
		return array_merge( array( 'reasons' => array(), 'types' => array(), 'where' => 'territories', 'areas' => array(), 'contact' => ContactGuide::clean( array() ) ), $saved );
	}

	public static function save_settings( array $data ): array {
		$reasons = array();
		foreach ( (array) ( $data['reasons'] ?? array() ) as $id => $one ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $one ) || count( $reasons ) >= 20 ) {
				continue;
			}
			$reasons[ $id ] = array(
				'within_days' => max( 1, min( 3650, absint( $one['within_days'] ?? 90 ) ) ),
				'weight'      => max( 1, min( 10, absint( $one['weight'] ?? 3 ) ) ),
				'limit'       => isset( $one['limit'] ) && is_numeric( $one['limit'] ) ? (float) $one['limit'] : null,
				'required'    => ! empty( $one['required'] ),
				'words'       => array_slice( array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_filter( is_array( $one['words'] ?? null ) ? $one['words'] : explode( ',', (string) ( $one['words'] ?? '' ) ), 'is_string' ) ), 'strlen' ) ) ), 0, 20 ),
			);
		}
		$areas = is_array( $data['areas'] ?? null ) ? $data['areas'] : preg_split( '/[\s,]+/', (string) ( $data['areas'] ?? '' ) );
		$clean = array(
			'reasons' => $reasons,
			'types'   => array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_filter( (array) ( $data['types'] ?? array() ), 'is_string' ) ) ) ) ),
			'where'   => in_array( $data['where'] ?? '', array( 'territories', 'areas', 'everywhere' ), true ) ? $data['where'] : 'territories',
			'areas'   => array_values( array_unique( array_filter( array_map( array( TerritoryResolver::class, 'normalise_prefix' ), array_map( 'strval', $areas ) ) ) ) ),
		);
		$clean['contact'] = ContactGuide::clean( $data['contact'] ?? self::settings()['contact'] );
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/** The postcode prefixes to look in. Empty means the whole country; null means there is nowhere to look yet. */
	public function prefixes( array $settings ): ?array {
		if ( 'everywhere' === $settings['where'] ) {
			return array();
		}
		if ( 'areas' === $settings['where'] ) {
			return $settings['areas'] ?: null;
		}
		$all = array();
		foreach ( $this->sales->territories() as $territory ) {
			if ( ! empty( $territory['enabled'] ) && 'GB' === ( $territory['country_code'] ?? 'GB' ) ) {
				$all = array_merge( $all, (array) $territory['prefixes'] );
			}
		}
		return array_values( array_unique( $all ) ) ?: null;
	}

	/** Prefixes as plain areas and districts: "S6*" is S6 and everything that starts S6. */
	private static function areas( array $prefixes ): array {
		$out = array();
		foreach ( $prefixes as $prefix ) {
			$base  = rtrim( $prefix, '*' );
			$out[] = $base;
			if ( $base !== $prefix && preg_match( '/^[A-Z]{1,2}\d$/', $base ) ) {
				foreach ( array_merge( range( 0, 9 ), range( 'A', 'Z' ) ) as $next ) {
					$out[] = $base . $next;
				}
			}
		}
		$out = array_values( array_unique( $out ) );
		if ( count( $out ) > self::AREAS ) {
			// Too many to list: ask for the whole postcode areas they sit in. page() drops what falls outside the territories.
			$out = array_values( array_unique( array_map( static function ( $area ) { return preg_replace( '/\d.*$/', '', $area ); }, $out ) ) );
		}
		return $out;
	}

	/**
	 * One page of suggestions, without the ones already dealt with.
	 *
	 * @param bool $wait False to use saved results only: a missing page is looked up in the background and reported as `pending`.
	 * @return array{state:string,message:string,items:array<int,array>,more:bool,next:int,credits:array<int,string>}
	 */
	public function page( int $offset = 0, bool $wait = true ): array {
		$out    = array( 'state' => 'ok', 'message' => '', 'items' => array(), 'more' => false, 'next' => $offset + self::PAGE, 'credits' => array() );
		$source = self::source();
		if ( ! $source ) {
			return array( 'state' => 'no_source' ) + $out;
		}
		$settings = self::settings();
		if ( ! $settings['reasons'] ) {
			return array( 'state' => 'not_set_up' ) + $out;
		}
		$prefixes = $this->prefixes( $settings );
		if ( null === $prefixes ) {
			return array( 'state' => 'no_area' ) + $out;
		}
		$ask  = array( 'areas' => self::areas( $prefixes ), 'types' => $settings['types'], 'reasons' => $settings['reasons'], 'limit' => self::PAGE, 'offset' => max( 0, $offset ) );
		$slot = 'ace_prospects_' . md5( $source['slug'] . wp_json_encode( $ask ) );
		$list = get_transient( $slot );
		if ( ! is_array( $list ) && ! $wait ) {
			if ( ! wp_next_scheduled( self::REFRESH ) ) {
				wp_schedule_single_event( time(), self::REFRESH );
			}
			return array( 'state' => 'pending' ) + $out;
		}
		if ( ! is_array( $list ) ) {
			$list = call_user_func( $source['find'], $ask );
			$list = is_wp_error( $list ) ? array( 'error' => $list->get_error_message() ) : (array) $list;
			set_transient( $slot, $list, isset( $list['error'] ) ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		}
		if ( isset( $list['error'] ) ) {
			return array( 'state' => 'error', 'message' => (string) $list['error'] ) + $out;
		}
		$items = array();
		foreach ( (array) ( $list['items'] ?? array() ) as $item ) {
			$outward = TerritoryResolver::outward( (string) ( $item['postcode'] ?? '' ) );
			foreach ( $prefixes ?: array( '' ) as $prefix ) {
				if ( '' === $prefix || TerritoryResolver::match_score( $prefix, $outward ) ) {
					$item['url'] = esc_url_raw( (string) ( $item['url'] ?? '' ), array( 'https', 'http' ) );
					$items[ (string) $item['ref'] ] = $item;
					break;
				}
			}
		}
		$items          = array_diff_key( $items, $this->marks( array_map( 'strval', array_keys( $items ) ) ) );
		$never          = $this->blocked();
		$items          = array_filter( $items, static function ( $item ) use ( $never ) { return ! isset( $never[ self::plain( (string) $item['name'] ) ] ); } );
		foreach ( $items as &$one ) {
			$one['contact'] = ContactGuide::for_business( (string) $one['name'], (string) ( $one['country'] ?? $source['country'] ?? '' ), $source );
		}
		unset( $one );
		$out['items']   = $this->with_known( array_values( $items ) );
		$out['more']    = ! empty( $list['more'] );
		$out['credits'] = array_values( array_filter( (array) ( $list['credits'] ?? array() ), 'is_string' ) );
		return $out;
	}

	/** Says which suggestions the site already has on record, by name. */
	private function with_known( array $items ): array {
		global $wpdb;
		$names = array_values( array_unique( array_column( $items, 'name' ) ) );
		if ( ! $names ) {
			return $items;
		}
		$in        = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$leads     = Schema::table_name( 'sales_leads' );
		$companies = Schema::table_name( 'companies' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$known = array(
			'lead'    => $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT contact_company FROM {$leads} WHERE contact_company IN ({$in})", $names ) ),
			'visited' => $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT name FROM {$companies} WHERE name IN ({$in}) AND ignored = 0", $names ) ),
		);
		// phpcs:enable
		$known = array_map( static function ( $list ) { return array_flip( array_map( 'strtolower', $list ) ); }, $known );
		foreach ( $items as &$item ) {
			$name          = strtolower( (string) $item['name'] );
			$item['known'] = isset( $known['lead'][ $name ] ) ? 'lead' : ( isset( $known['visited'][ $name ] ) ? 'visited' : '' );
		}
		return $items;
	}

	/** @return array<string,array> Keyed by ref. */
	private function marks( array $refs ): array {
		global $wpdb;
		if ( ! $refs ) {
			return array();
		}
		$table = Schema::table_name( 'prospect_marks' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		return array_column( $wpdb->get_results( $wpdb->prepare( "SELECT ref, status FROM {$table} WHERE ref IN (" . implode( ',', array_fill( 0, count( $refs ), '%s' ) ) . ')', $refs ), ARRAY_A ) ?: array(), null, 'ref' );
	}

	/** A name without its case, punctuation or company ending, so "Acme Ltd" and "ACME Limited" are one business. */
	private static function plain( string $name ): string {
		$name = trim( preg_replace( '/[^a-z0-9]+/', ' ', str_replace( '&', ' and ', strtolower( remove_accents( $name ) ) ) ) );
		return trim( preg_replace( '/\b(limited|ltd|plc|llp|llc|inc|incorporated|corp|corporation|co|company|the)\b\s*/', '', $name ) ) ?: $name;
	}

	/** @return array<string,int> Every business that asked not to be contacted, by plain name. */
	private function blocked(): array {
		global $wpdb;
		$table = Schema::table_name( 'prospect_marks' );
		return array_flip( array_map( array( self::class, 'plain' ), $wpdb->get_col( "SELECT name FROM {$table} WHERE status = 'blocked'" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function is_blocked( string $name ): bool {
		return isset( $this->blocked()[ self::plain( $name ) ] );
	}

	/** Suggestions someone set aside, newest first. */
	public function set_aside(): array {
		global $wpdb;
		$table = Schema::table_name( 'prospect_marks' );
		return $wpdb->get_results( "SELECT ref, name, marked_at FROM {$table} WHERE status = 'dismissed' ORDER BY marked_at DESC LIMIT 200", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Set a suggestion aside, put it back, turn it into a lead, or never suggest it again. Only setting aside can be undone.
	 *
	 * @param array<string,mixed> $item What was on screen: ref, name, type, address, postcode, reasons.
	 * @return int|WP_Error The lead's ID, or 0 when no lead was asked for.
	 */
	public function mark( array $item, string $status ) {
		global $wpdb;
		$table = Schema::table_name( 'prospect_marks' );
		$ref   = substr( sanitize_text_field( (string) ( $item['ref'] ?? '' ) ), 0, 80 );
		$name  = substr( sanitize_text_field( (string) ( $item['name'] ?? '' ) ), 0, 190 );
		if ( '' === $ref ) {
			return new WP_Error( 'ace_prospect_missing', __( 'That suggestion could not be found.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		if ( 'blocked' === ( $this->marks( array( $ref ) )[ $ref ]['status'] ?? '' ) ) {
			// Someone may have an older list open. Nothing undoes this.
			return 'lead' === $status ? new WP_Error( 'ace_prospect_blocked', __( 'This business asked not to be contacted.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) ) : 0;
		}
		if ( 'back' === $status ) {
			$wpdb->delete( $table, array( 'ref' => $ref, 'status' => 'dismissed' ) );
			return 0;
		}
		if ( '' === $name ) {
			return new WP_Error( 'ace_prospect_missing', __( 'That suggestion could not be found.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		$lead = 0;
		if ( 'lead' === $status && $this->is_blocked( $name ) ) {
			return new WP_Error( 'ace_prospect_blocked', __( 'This business asked not to be contacted.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) );
		}
		if ( 'lead' === $status ) {
			$text = static function ( $value ): string {
				return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			};
			$why  = array_filter( array_map( $text, array_slice( (array) ( $item['reasons'] ?? array() ), 0, 12 ) ) );
			$lead = ( new LeadRouter( $this->sales ) )->raise(
				array(
					// Warm: nobody at this organisation has asked to be contacted.
					'kind'            => 'warm',
					'source'          => self::SOURCE,
					'source_ref'      => $ref,
					'postcode'        => $text( $item['postcode'] ?? '' ),
					'contact_company' => $name,
					'summary'         => implode( "\n", array_filter( array( implode( ' · ', array_filter( array( $text( $item['type'] ?? '' ), $text( $item['address'] ?? '' ) ) ) ), implode( "\n", $why ) ) ) ),
					'reasons'         => array( 'prospect' ),
				)
			);
			if ( ! $lead ) {
				return new WP_Error( 'ace_prospect_lead', __( 'This is already a lead, or it could not be saved.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) );
			}
		}
		$wpdb->replace( $table, array( 'ref' => $ref, 'status' => $lead ? 'lead' : ( 'blocked' === $status ? 'blocked' : 'dismissed' ), 'name' => $name, 'lead_id' => $lead ?: null, 'marked_by' => get_current_user_id(), 'marked_at' => current_time( 'mysql', true ) ) );
		return $lead;
	}
}
