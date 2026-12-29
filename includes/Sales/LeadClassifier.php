<?php
/**
 * Decides whether a form, order or visit is a lead worth passing to a salesperson.
 *
 * Pure logic, so it runs without WordPress.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

defined( 'ABSPATH' ) || exit;

final class LeadClassifier {
	public const DEFAULTS = array(
		'hot_min_items'    => 10,
		'hot_min_total'    => 5000,
		'warm_min_views'   => 3,
		'notify'           => 'immediate',
		'digest_hour'      => 17,
		'unassigned_email' => '',
		// Hours a lead may wait before its owner is reminded, then before the manager is told. 0 switches a step off.
		'remind_hot_hours'  => 4,
		'remind_warm_hours' => 48,
		'escalate_hours'    => 24,
		'remind_weekends'   => 0,
		'weekly_report'     => 0,
		'visit_min_certainty' => 'likely',
		'visit_review'        => 1,
		// Raise leads before any salesperson is set up. They wait in the inbox with nobody assigned.
		'collect_unassigned'  => 0,
	);

	private const PUBLIC_BODY_TYPES = array( 'government', 'education' );
	private const NETWORK_TYPES     = array( 'isp', 'hosting', 'proxy' );

	private const POSTCODE = '/\b([A-Z]{1,2}[0-9][A-Z0-9]?)\s*([0-9][A-Z]{2})\b/i';

	/**
	 * Thresholds for one salesperson: their own where set, otherwise the site's.
	 *
	 * @param array<string, mixed> $defaults Site defaults.
	 * @param array<string, mixed> $person   Person row, or empty.
	 * @return array<string, mixed>
	 */
	public static function thresholds( array $defaults, array $person = array() ): array {
		$merged = array_merge( self::DEFAULTS, array_intersect_key( $defaults, self::DEFAULTS ) );
		foreach ( array( 'hot_min_items', 'hot_min_total', 'notify' ) as $key ) {
			if ( ! empty( $person['settings'][ $key ] ) ) {
				$merged[ $key ] = $person['settings'][ $key ];
			}
		}
		return $merged;
	}

	/**
	 * Classify an order. Returns the kind ('hot' or '') and the reasons in plain words.
	 *
	 * A large organisation that is not yet a client is hot whatever the order size, because the
	 * relationship is worth more than the first order. Small orders from anyone else are left alone.
	 *
	 * @param array<string, mixed> $order      item_count, total, company_type, has_company, existing_client.
	 * @param array<string, mixed> $thresholds From thresholds().
	 * @return array{kind: string, reasons: array<int, string>}
	 */
	public static function classify_order( array $order, array $thresholds ): array {
		$reasons = array();
		$items   = (int) ( $order['item_count'] ?? 0 );
		$total   = (float) ( $order['total'] ?? 0 );
		$type    = strtolower( (string) ( $order['company_type'] ?? '' ) );

		if ( $thresholds['hot_min_items'] > 0 && $items >= (int) $thresholds['hot_min_items'] ) {
			$reasons[] = 'items';
		}
		if ( $thresholds['hot_min_total'] > 0 && $total >= (float) $thresholds['hot_min_total'] ) {
			$reasons[] = 'value';
		}
		if ( in_array( $type, self::PUBLIC_BODY_TYPES, true ) ) {
			$reasons[] = 'public_body';
		}
		if ( $reasons && ! empty( $order['has_company'] ) && empty( $order['existing_client'] ) ) {
			$reasons[] = 'new_business';
		}
		return array( 'kind' => $reasons ? 'hot' : '', 'reasons' => $reasons );
	}

	/**
	 * Whether an identified organisation's browsing counts as a warm lead.
	 *
	 * @param array<string, mixed> $visit      product_views, company_type, confidence.
	 * @param array<string, mixed> $thresholds From thresholds().
	 * @return bool
	 */
	public static function is_warm_visit( array $visit, array $thresholds ): bool {
		return 'warm' === self::visit_verdict( $visit, $thresholds );
	}

	/**
	 * How sure a company link is, as a number. Lookup providers and declarations use different words.
	 *
	 * @param string $certainty confirmed, high, likely, medium, weak, low or anything else.
	 * @return int 3 sure, 2 likely, 1 weak, 0 unknown.
	 */
	public static function certainty_level( string $certainty ): int {
		$levels = array( 'confirmed' => 3, 'high' => 3, 'likely' => 2, 'medium' => 2, 'weak' => 1, 'low' => 1 );
		return $levels[ strtolower( $certainty ) ] ?? 0;
	}

	/**
	 * What to do with an identified organisation's browsing: 'warm' raises a lead, 'review' raises one
	 * that alerts nobody until someone has checked it, '' leaves it alone.
	 *
	 * @param array<string, mixed> $visit      product_views, company_type, confidence.
	 * @param array<string, mixed> $thresholds From thresholds().
	 * @return string
	 */
	public static function visit_verdict( array $visit, array $thresholds ): string {
		if ( in_array( strtolower( (string) ( $visit['company_type'] ?? '' ) ), self::NETWORK_TYPES, true ) ) {
			return '';
		}
		if ( (int) ( $visit['product_views'] ?? 0 ) < max( 1, (int) ( $thresholds['warm_min_views'] ?? 1 ) ) ) {
			return '';
		}
		$level = self::certainty_level( (string) ( $visit['confidence'] ?? '' ) );
		$bar   = max( 1, self::certainty_level( (string) ( $thresholds['visit_min_certainty'] ?? 'likely' ) ) );
		if ( $level >= $bar ) {
			return 'warm';
		}
		return $level >= 1 && ! empty( $thresholds['visit_review'] ) ? 'review' : '';
	}

	/**
	 * Find the first UK postcode in free text.
	 *
	 * @param string $text Text.
	 * @return string Postcode as "S6 2AB", or ''.
	 */
	public static function find_postcode( string $text ): string {
		return preg_match( self::POSTCODE, $text, $match ) ? strtoupper( $match[1] . ' ' . $match[2] ) : '';
	}

	/**
	 * Pick the product group a piece of text is about.
	 *
	 * @param string                              $text     Page title, product names, message.
	 * @param array<string, array<int, string>>   $keywords Group slug => keywords.
	 * @return string Group slug, or '' when nothing matches.
	 */
	public static function group_for_text( string $text, array $keywords ): string {
		$text = strtolower( $text );
		$best = '';
		$hits = 0;
		foreach ( $keywords as $group => $words ) {
			$count = 0;
			foreach ( $words as $word ) {
				$count += substr_count( $text, strtolower( $word ) );
			}
			if ( $count > $hits ) {
				$best = (string) $group;
				$hits = $count;
			}
		}
		return $best;
	}

	/**
	 * Pull contact details out of submitted form fields by field name.
	 *
	 * @param array<string, mixed> $fields Field key => value.
	 * @return array{name: string, email: string, phone: string, company: string, postcode: string, text: string}
	 */
	public static function contact_from_fields( array $fields ): array {
		$found = array( 'name' => '', 'email' => '', 'phone' => '', 'company' => '', 'postcode' => '', 'text' => '' );
		$parts = array();
		foreach ( $fields as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ' ', array_filter( $value, 'is_scalar' ) );
			}
			$value = trim( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			$key     = strtolower( (string) $key );
			$parts[] = $value;
			if ( '' === $found['email'] && false !== strpos( $value, '@' ) && preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $value ) ) {
				$found['email'] = $value;
			} elseif ( '' === $found['postcode'] && preg_match( '/post.?code|zip/', $key ) ) {
				$found['postcode'] = self::find_postcode( $value ) ?: strtoupper( $value );
			} elseif ( '' === $found['company'] && preg_match( '/company|organi[sz]ation|business|council/', $key ) ) {
				$found['company'] = $value;
			} elseif ( '' === $found['phone'] && preg_match( '/phone|tel|mobile|^(your[-_])?number$/', $key ) ) {
				$found['phone'] = $value;
			} elseif ( preg_match( '/name/', $key ) && ! preg_match( '/user|file/', $key ) ) {
				$found['name'] = trim( $found['name'] . ' ' . $value );
			}
		}
		$found['text'] = implode( ' ', $parts );
		if ( '' === $found['postcode'] ) {
			$found['postcode'] = self::find_postcode( $found['text'] );
		}
		return $found;
	}
}
