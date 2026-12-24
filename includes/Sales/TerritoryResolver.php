<?php
/**
 * Works out which salesperson covers a postcode and product group.
 *
 * Pure logic: it is handed the territories and people, so it runs without a database.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

defined( 'ABSPATH' ) || exit;

final class TerritoryResolver {
	/**
	 * Reduce a postcode to its outward code, such as "S6" from "s6 2ab".
	 *
	 * @param string $postcode Postcode or outward code.
	 * @return string
	 */
	public static function outward( string $postcode ): string {
		$code = preg_replace( '/[^A-Z0-9]/', '', strtoupper( $postcode ) );
		if ( preg_match( '/^([A-Z]{1,2}[0-9][A-Z0-9]?)[0-9][A-Z]{2}$/', $code, $match ) ) {
			return $match[1];
		}
		return (string) $code;
	}

	/**
	 * Tidy a prefix as stored: "s6*" becomes "S6*".
	 *
	 * @param string $prefix Raw prefix.
	 * @return string Empty when the prefix is not usable.
	 */
	public static function normalise_prefix( string $prefix ): string {
		$prefix = preg_replace( '/[^A-Z0-9*]/', '', strtoupper( $prefix ) );
		return preg_match( '/^[A-Z]{1,2}([0-9][A-Z0-9]?)?\*?$/', (string) $prefix ) ? $prefix : '';
	}

	/**
	 * How closely a prefix matches an outward code. 0 means no match.
	 *
	 * Letters alone ("S", "S*") mean that postcode area only, so "S" never takes "SA" or "SK".
	 * "S6*" takes every district starting S6. "S6" takes district S6 alone and outranks "S6*".
	 *
	 * @param string $prefix  Stored prefix.
	 * @param string $outward Outward code.
	 * @return int
	 */
	public static function match_score( string $prefix, string $outward ): int {
		$wild = '*' === substr( $prefix, -1 );
		$base = rtrim( $prefix, '*' );
		if ( '' === $base || '' === $outward ) {
			return 0;
		}
		if ( ctype_alpha( $base ) ) {
			preg_match( '/^[A-Z]+/', $outward, $area );
			return ( $area[0] ?? '' ) === $base ? strlen( $base ) * 10 : 0;
		}
		if ( $wild ) {
			return 0 === strpos( $outward, $base ) ? strlen( $base ) * 10 : 0;
		}
		return $outward === $base ? strlen( $base ) * 10 + 5 : 0;
	}

	/**
	 * Whether a person can take a lead today.
	 *
	 * @param array<string, mixed> $person Person row.
	 * @param string               $today  Date as Y-m-d.
	 * @return bool
	 */
	public static function is_available( array $person, string $today ): bool {
		$status = (string) ( $person['status'] ?? 'available' );
		if ( 'off' === $status ) {
			return false;
		}
		if ( 'away' === $status ) {
			// Time off can be booked ahead, and ends by itself after the last day.
			$from  = (string) ( $person['settings']['away_from'] ?? '' );
			$until = (string) ( $person['away_until'] ?? '' );
			return ( '' !== $until && $until < $today ) || ( '' !== $from && $from > $today );
		}
		return true;
	}

	/**
	 * The people on a territory who sell this product and brand, most specific first.
	 *
	 * Someone listed for the brand or product by name comes before someone who covers everything,
	 * so a brand's own rep wins over the general one. Ties keep the order set on the territory.
	 * An unknown product or brand ('') rules nobody out.
	 *
	 * @param array<string, mixed>             $territory Territory row.
	 * @param array<int, array<string, mixed>> $people    People keyed by ID.
	 * @param string                           $product   Product group slug, or ''.
	 * @param string                           $brand     Brand slug, or ''.
	 * @return array<int, array<string, mixed>>
	 */
	public static function candidates( array $territory, array $people, string $product, string $brand ): array {
		$ranked = array();
		foreach ( array_values( (array) ( $territory['assignments'] ?? array() ) ) as $order => $assignment ) {
			$person = $people[ (int) ( $assignment['person_id'] ?? 0 ) ] ?? null;
			if ( ! $person ) {
				continue;
			}
			$score = 0;
			foreach ( array( 'product_groups' => $product, 'brands' => $brand ) as $key => $wanted ) {
				$listed = array_filter( (array) ( $assignment[ $key ] ?? array() ) ) ?: array_filter( (array) ( $person[ $key ] ?? array() ) );
				if ( '' === $wanted || ! $listed ) {
					continue;
				}
				if ( ! in_array( $wanted, $listed, true ) ) {
					continue 2;
				}
				++$score;
			}
			$ranked[] = array( -$score, $order, $person );
		}
		sort( $ranked );
		return array_column( $ranked, 2 );
	}

	/**
	 * Find the salesperson for a postcode and product group.
	 *
	 * The closest matching territory is tried first. If nobody there sells the product or is
	 * available, the next overlapping territory is tried. A closest territory that is switched
	 * off stops the search: that area takes no website leads.
	 *
	 * @param string                           $postcode    Postcode or outward code.
	 * @param string                           $product     Product group slug, or '' for any.
	 * @param array<int, array<string, mixed>> $territories Territory rows with decoded prefixes and assignments.
	 * @param array<int, array<string, mixed>> $people      People keyed by ID.
	 * @param string                           $country     Country code.
	 * @param string                           $today       Date as Y-m-d.
	 * @param string                           $brand       Brand slug, or '' when unknown.
	 * @return array{person: ?array, territory: ?array, reason: string, fallback: bool, tried: array, covering_for?: array}
	 */
	public static function resolve( string $postcode, string $product, array $territories, array $people, string $country = 'GB', string $today = '', string $brand = '' ): array {
		$today   = $today ?: gmdate( 'Y-m-d' );
		$outward = self::outward( $postcode );
		$matches = array();

		foreach ( $territories as $territory ) {
			if ( strtoupper( (string) ( $territory['country_code'] ?? 'GB' ) ) !== strtoupper( $country ) ) {
				continue;
			}
			$best = 0;
			foreach ( (array) ( $territory['prefixes'] ?? array() ) as $prefix ) {
				$best = max( $best, self::match_score( (string) $prefix, $outward ) );
			}
			if ( $best > 0 ) {
				$matches[] = array( $best, (int) ( $territory['priority'] ?? 0 ), $territory );
			}
		}

		$empty = array( 'person' => null, 'territory' => null, 'reason' => 'no_territory', 'fallback' => false, 'tried' => array() );
		if ( ! $matches ) {
			return $empty;
		}

		usort(
			$matches,
			static function ( array $a, array $b ): int {
				return array( $b[0], $b[1] ) <=> array( $a[0], $a[1] );
			}
		);

		if ( empty( $matches[0][2]['enabled'] ) ) {
			return array_merge( $empty, array( 'territory' => $matches[0][2], 'reason' => 'area_off' ) );
		}

		$tried  = array();
		$reason = 'nobody_for_product';
		foreach ( $matches as $index => $match ) {
			$territory = $match[2];
			if ( empty( $territory['enabled'] ) ) {
				continue;
			}
			foreach ( self::candidates( $territory, $people, $product, $brand ) as $person ) {
				if ( ! self::is_available( $person, $today ) ) {
					$tried[] = (int) $person['id'];
					// Someone away can name a colleague to take their leads until they are back.
					$cover = $people[ (int) ( $person['settings']['cover_id'] ?? 0 ) ] ?? null;
					if ( 'away' === ( $person['status'] ?? '' ) && $cover && self::is_available( $cover, $today ) ) {
						return array(
							'person'       => $cover,
							'territory'    => $territory,
							'reason'       => 'cover',
							'fallback'     => true,
							'tried'        => $tried,
							'covering_for' => $person,
						);
					}
					$reason  = 'nobody_available';
					continue;
				}
				return array(
					'person'    => $person,
					'territory' => $territory,
					'reason'    => 'matched',
					'fallback'  => $index > 0 || (bool) $tried,
					'tried'     => $tried,
				);
			}
		}

		return array_merge( $empty, array( 'territory' => $matches[0][2], 'reason' => $reason, 'tried' => $tried ) );
	}
}
