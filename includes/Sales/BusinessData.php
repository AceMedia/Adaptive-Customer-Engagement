<?php
/**
 * Company details from an add-on (industry, size, registered office), kept on each company record.
 *
 * An add-on answers the `ace_company_profiles` filter. With none, the screens say so and nothing is asked for.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class BusinessData {
	public const HOOK    = 'ace_company_profiles_refresh';
	private const BATCH  = 100;
	private const KEEP   = 30;
	private const RETRY  = 7;

	public function register(): void {
		add_action( self::HOOK, array( $this, 'daily' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
	}

	public function schedule(): void {
		if ( has_filter( 'ace_company_profiles' ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public function daily(): void {
		$this->refresh( 500 );
		( new History() )->place_by_company();
	}

	/** Companies someone told us about, by a form, an order or a chat. A company guessed from a connection is not asked about. */
	private static function named(): string {
		return "c.ignored = 0 AND c.confidence = 'confirmed' AND c.source_provider IN ('form_submission', 'woocommerce_order', 'local_chat_memory') AND c.name <> ''";
	}

	/** Asks for details of companies that have none yet, or whose details are old. @return int How many were found. */
	public function refresh( int $limit ): int {
		global $wpdb;
		$table = Schema::table_name( 'companies' );
		$found = 0;
		for ( $asked = 0; $asked < $limit && has_filter( 'ace_company_profiles' ); $asked += self::BATCH ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.id, c.name, c.domain FROM {$table} c WHERE " . self::named() . ' AND (c.profiled_at IS NULL OR c.profiled_at < IF(c.profile IS NULL, %s, %s)) ORDER BY c.profiled_at IS NULL DESC, c.id DESC LIMIT %d', gmdate( 'Y-m-d H:i:s', time() - self::RETRY * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - self::KEEP * DAY_IN_SECONDS ), self::BATCH ), ARRAY_A ) ?: array();
			/**
			 * Company details, keyed by company ID. Each may have registered_name, register, number, office
			 * (line_1, town, region, postcode), industries, size (1 unknown to 5 large), started_on and credits.
			 * Also, when known: status (active, strike_off, liquidation, administration, receivership, arrangement, dissolved),
			 * legal_form, filings (accounts_to, accounts_due, accounts_late, statement_late, charges, checked_on),
			 * owners (name, number, share, since), group (name, number), owns (count, names), contracts (count, value,
			 * latest: title, buyer, value, signed_on, ends_on, url) and sites (count, some: name, type, town, postcode).
			 * Null means the add-on could not answer now.
			 */
			$got = $rows ? apply_filters( 'ace_company_profiles', null, $rows ) : null;
			if ( ! is_array( $got ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				$one    = $got[ (int) $row['id'] ] ?? null;
				$change = array( 'profiled_at' => current_time( 'mysql', true ) );
				if ( is_array( $one ) ) {
					$change['profile'] = wp_json_encode( $one );
					++$found;
				}
				$wpdb->update( $table, $change, array( 'id' => (int) $row['id'] ) );
			}
		}
		delete_transient( 'ace_business_data' );
		return $found;
	}

	/** The details for the first of these companies that has any. */
	public static function for_companies( array $ids ): ?array {
		global $wpdb;
		$ids = implode( ',', array_filter( array_map( 'absint', $ids ) ) );
		$one = $ids ? $wpdb->get_var( 'SELECT profile FROM ' . Schema::table_name( 'companies' ) . " WHERE id IN ({$ids}) AND profile IS NOT NULL ORDER BY FIELD(id, {$ids}) LIMIT 1" ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		return $one ? json_decode( $one, true ) : null;
	}

	/** Totals for the Business Data screen and its widget. */
	public function summary(): array {
		global $wpdb;
		$out = get_transient( 'ace_business_data' );
		if ( is_array( $out ) ) {
			return $out;
		}
		$table = Schema::table_name( 'companies' );
		$leads = Schema::table_name( 'sales_leads' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT c.id, c.name, c.profile FROM {$table} c WHERE " . self::named(), ARRAY_A ) ?: array();
		$out  = array( 'available' => has_filter( 'ace_company_profiles' ), 'companies' => count( $rows ), 'with_details' => 0, 'registered' => 0, 'industries' => array(), 'sizes' => array(), 'areas' => array(), 'credits' => array(), 'recent' => array() );
		foreach ( $rows as $row ) {
			$one = $row['profile'] ? json_decode( $row['profile'], true ) : null;
			if ( ! is_array( $one ) ) {
				continue;
			}
			++$out['with_details'];
			$out['registered'] += empty( $one['number'] ) ? 0 : 1;
			foreach ( array_unique( (array) ( $one['industries'] ?? array() ) ) as $name ) {
				$out['industries'][ $name ] = ( $out['industries'][ $name ] ?? 0 ) + 1;
			}
			if ( ! empty( $one['size'] ) ) {
				$out['sizes'][ (int) $one['size'] ] = ( $out['sizes'][ (int) $one['size'] ] ?? 0 ) + 1;
			}
			if ( preg_match( '/^[A-Z]{1,2}(?=\d)/', strtoupper( (string) ( $one['office']['postcode'] ?? '' ) ), $area ) ) {
				$out['areas'][ $area[0] ] = ( $out['areas'][ $area[0] ] ?? 0 ) + 1;
			}
			$out['credits'] = array_values( array_unique( array_merge( $out['credits'], (array) ( $one['credits'] ?? array() ) ) ) );
		}
		$list = static function ( array $counts, int $most ): array {
			arsort( $counts );
			$some = array();
			foreach ( array_slice( $counts, 0, $most, true ) as $name => $n ) {
				$some[] = array( 'name' => (string) $name, 'count' => $n );
			}
			return $some;
		};
		$out['industries'] = $list( $out['industries'], 15 );
		$out['areas']      = $list( $out['areas'], 15 );
		krsort( $out['sizes'] );
		$out['leads'] = array_map( 'intval', $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(status = 'new') AS waiting, SUM(postcode <> '') AS placed, SUM(reasons LIKE '%" . History::REASON . "%') AS past, SUM(reasons LIKE '%\"place_order\"%') AS place_order, SUM(reasons LIKE '%\"place_company\"%') AS place_company, SUM(reasons LIKE '%\"place_town\"%') AS place_town, SUM(company_id IS NOT NULL) AS linked FROM {$leads}", ARRAY_A ) ?: array() );
		$out['years'] = $wpdb->get_results( "SELECT YEAR(created_at) AS year, COUNT(*) AS total FROM {$leads} GROUP BY 1 ORDER BY 1", ARRAY_A ) ?: array();
		// phpcs:enable
		set_transient( 'ace_business_data', $out, HOUR_IN_SECONDS );
		return $out;
	}
}
