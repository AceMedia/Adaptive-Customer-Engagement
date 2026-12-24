<?php
/**
 * Product and service insight: what people look at, who they are, and whether they then get in touch.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Admin;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class ProductInsight {
	public const PERIODS = array( 30, 90, 365 );
	private const ITEMS  = 50;
	private const NAMES  = 8;
	/** Matches sure enough to name. Providers word it either way. */
	private const SURE     = array( 'confirmed', 'likely', 'high', 'medium' );
	private const NETWORKS = array( 'isp', 'hosting', 'proxy', 'broadband', 'mobile' );
	/** Below these, a change or a silence is chance and nothing is said about it. */
	private const ENOUGH_VIEWS    = 10;
	private const ENOUGH_VISITORS = 20;

	/** The same report, kept for ten minutes. */
	public function cached( int $days ): array {
		$slot   = 'ace_product_insight_' . $days;
		$report = get_transient( $slot );
		if ( ! is_array( $report ) ) {
			$report = $this->report( $days );
			set_transient( $slot, $report, 10 * MINUTE_IN_SECONDS );
		}
		return $report;
	}

	/**
	 * @param int      $days Length of the period. It is compared with the same length before it.
	 * @param int|null $now  Unix time, for tests.
	 * @return array{days:int,basis:string,items:array<int,array>,kinds:array<int,array>}
	 */
	public function report( int $days, ?int $now = null ): array {
		$now = $now ?: time();
		/** This filter is documented in includes/Admin/DashboardWidgets.php */
		$types = array_filter( array_map( 'sanitize_key', (array) apply_filters( 'ace_dashboard_interest_post_types', array( 'product' ) ) ) );
		$basis = 'products';
		$items = $this->items( $types, $days, $now );
		if ( ! $items ) {
			// A service business describes what it does on its pages.
			$types = array( 'page' );
			$basis = 'pages';
			$items = $this->items( $types, $days, $now );
		}
		return array( 'days' => $days, 'basis' => $basis, 'items' => $items, 'kinds' => $items ? $this->kinds( $items ) : array() );
	}

	private function items( array $types, int $days, int $now ): array {
		global $wpdb;
		if ( ! $types ) {
			return array();
		}
		$sessions  = Schema::table_name( 'sessions' );
		$events    = Schema::table_name( 'events' );
		$companies = Schema::table_name( 'companies' );
		$leads     = Schema::table_name( 'sales_leads' );
		$marks     = static function ( array $list, string $kind = '%s' ): string { return implode( ',', array_fill( 0, count( $list ), $kind ) ); };
		$time      = static function ( int $ago ) use ( $now ): string { return gmdate( 'Y-m-d H:i:s', $now - $ago * DAY_IN_SECONDS ); };
		$middle    = $time( $days );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.post_id AS id, MAX(e.page_title) AS title, SUM(e.occurred_at > %s) AS views, SUM(e.occurred_at <= %s) AS earlier, COUNT(DISTINCT IF(e.occurred_at > %s, e.session_id, NULL)) AS visits
				FROM {$events} e
				JOIN {$sessions} s ON s.id = e.session_id AND s.is_bot = 0 AND s.ignored = 0
				WHERE e.event_type = 'pageview' AND e.occurred_at > %s AND e.occurred_at <= %s AND e.post_id > 0 AND e.post_id <> %d AND e.post_type IN ({$marks( $types )})
				GROUP BY e.post_id ORDER BY views DESC, earlier DESC LIMIT %d",
				array_merge( array( $middle, $middle, $middle, $time( 2 * $days ), $time( 0 ), (int) get_option( 'page_on_front' ) ), $types, array( self::ITEMS ) )
			),
			ARRAY_A
		) ?: array();
		if ( ! $rows ) {
			return array();
		}
		$ids  = array_map( 'intval', array_column( $rows, 'id' ) );
		$seen = "SELECT DISTINCT e.post_id, e.session_id FROM {$events} e JOIN {$sessions} s ON s.id = e.session_id AND s.is_bot = 0 AND s.ignored = 0 WHERE e.event_type = 'pageview' AND e.occurred_at > %s AND e.occurred_at <= %s AND e.post_id IN ({$marks( $ids, '%d' )})";
		$args = array_merge( array( $middle, $time( 0 ) ), $ids );
		// Got in touch: a form, a tap on a phone number, or a lead, in the same visit.
		$touch = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.post_id, COUNT(DISTINCT IF(t.session_id IS NOT NULL OR l.id IS NOT NULL, v.session_id, NULL)) AS contacts, COUNT(DISTINCT l.id) AS leads, COUNT(DISTINCT IF(l.outcome = 'won', l.id, NULL)) AS won
				FROM ({$seen}) v
				LEFT JOIN (SELECT DISTINCT session_id FROM {$events} WHERE event_type IN ('form_submit', 'click_to_call') AND occurred_at > %s AND occurred_at <= %s) t ON t.session_id = v.session_id
				LEFT JOIN {$leads} l ON l.session_id = v.session_id
				GROUP BY v.post_id",
				array_merge( $args, array( $middle, $time( 0 ) ) )
			),
			OBJECT_K
		) ?: array();
		$who = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.post_id, c.id, c.name, c.type, COUNT(*) AS visits FROM ({$seen}) v
				JOIN {$sessions} s ON s.id = v.session_id
				JOIN {$companies} c ON c.id = s.company_id AND c.ignored = 0
				WHERE c.confidence IN ({$marks( self::SURE )}) AND COALESCE(c.type, '') NOT IN ({$marks( self::NETWORKS )})
				GROUP BY v.post_id, c.id ORDER BY visits DESC, c.name",
				array_merge( $args, self::SURE, self::NETWORKS )
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable
		$by = array();
		foreach ( $who as $row ) {
			$by[ (int) $row['post_id'] ][] = $row;
		}
		return array_map(
			static function ( $row ) use ( $touch, $by ) {
				$id    = (int) $row['id'];
				$here  = $by[ $id ] ?? array();
				$kinds = array_count_values( array_filter( array_column( $here, 'type' ), static function ( $type ) { return $type && ! in_array( $type, array( 'unknown', 'other' ), true ); } ) );
				arsort( $kinds );
				$item = array(
					'id'            => $id,
					'title'         => html_entity_decode( get_the_title( $id ) ?: (string) $row['title'], ENT_QUOTES, 'UTF-8' ),
					'url'           => (string) get_permalink( $id ),
					'views'         => (int) $row['views'],
					'before'        => (int) $row['earlier'],
					'visits'        => (int) $row['visits'],
					'contacts'      => (int) ( $touch[ $id ]->contacts ?? 0 ),
					'leads'         => (int) ( $touch[ $id ]->leads ?? 0 ),
					'won'           => (int) ( $touch[ $id ]->won ?? 0 ),
					'organisations' => count( $here ),
					'names'         => array_map( static function ( $one ) { return array( 'id' => (int) $one['id'], 'name' => (string) $one['name'], 'visits' => (int) $one['visits'] ); }, array_slice( $here, 0, self::NAMES ) ),
					'kinds'         => $kinds,
				);
				$item['notes'] = self::notes( $item );
				return $item;
			},
			$rows
		);
	}

	/** What stands out, and only where the numbers are large enough to mean something. */
	private static function notes( array $item ): array {
		$notes = array();
		if ( max( $item['views'], $item['before'] ) >= self::ENOUGH_VIEWS ) {
			if ( $item['views'] >= 1.5 * $item['before'] ) {
				$notes[] = 'rising';
			} elseif ( $item['views'] <= 0.5 * $item['before'] ) {
				$notes[] = 'falling';
			}
		}
		if ( $item['visits'] >= self::ENOUGH_VISITORS && ! $item['contacts'] ) {
			$notes[] = 'silent';
		}
		return $notes;
	}

	/** The other way round: for each kind of organisation, what it looks at most. */
	private function kinds( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			foreach ( $item['kinds'] as $kind => $count ) {
				$out[ $kind ][] = array( 'id' => $item['id'], 'title' => $item['title'], 'organisations' => $count );
			}
		}
		foreach ( $out as $kind => $list ) {
			usort( $list, static function ( $a, $b ) { return $b['organisations'] <=> $a['organisations']; } );
			$out[ $kind ] = array( 'kind' => $kind, 'items' => array_slice( $list, 0, 5 ) );
		}
		usort( $out, static function ( $a, $b ) { return $b['items'][0]['organisations'] <=> $a['items'][0]['organisations']; } );
		return $out;
	}
}
