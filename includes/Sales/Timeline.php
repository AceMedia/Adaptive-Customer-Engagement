<?php
/**
 * What happened, in order: visits, forms, chats, calls, leads, baskets and orders.
 *
 * It only reads what the site still holds, so it goes no further back than the retention period.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Timeline {
	private const LIMIT = 60;
	private const PAGES = 12;
	/** Matches sure enough to say who a visit was. Providers word it either way. */
	private const SURE  = array( 'confirmed', 'likely', 'high', 'medium' );

	/** What one person did before and since they became a lead. */
	public function for_lead( array $lead ): array {
		global $wpdb;
		$table = Schema::table_name( 'sessions' );
		$ids   = array();
		if ( ! empty( $lead['session_id'] ) ) {
			// The same browser's other visits, so the first one is there too.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT s.id FROM {$table} s JOIN {$table} m ON m.id = %d AND (s.id = m.id OR (m.visitor_uuid <> '' AND s.visitor_uuid = m.visitor_uuid)) WHERE s.is_bot = 0 AND s.ignored = 0 ORDER BY s.id DESC LIMIT 30", (int) $lead['session_id'] ) ) );
		}
		$in    = $ids ? implode( ',', $ids ) : '0';
		$email = (string) ( $lead['contact_email'] ?? '' );
		return $this->sorted(
			array_merge(
				$this->visits( "s.id IN ({$in})" ),
				$this->forms( "session_id IN ({$in})" . ( '' !== $email ? $wpdb->prepare( ' OR contact_email = %s', $email ) : '' ) ),
				$this->chats( "session_id IN ({$in})" ),
				$this->calls( "matched_session_id IN ({$in})" ),
				$this->leads( 'id = ' . (int) $lead['id'] ),
				$this->baskets( '' !== $email ? array( $email ) : array() ),
				$this->orders( '' !== $email ? array( $email ) : array() )
			)
		);
	}

	/** Everything on an account. */
	public function for_companies( array $ids, array $emails = array() ): array {
		$in = implode( ',', array_map( 'absint', $ids ) ) ?: '0';
		return $this->sorted(
			array_merge(
				$this->visits( "s.company_id IN ({$in}) AND s.company_confidence IN ('" . implode( "','", self::SURE ) . "')" ),
				$this->forms( "company_id IN ({$in})" ),
				$this->chats( "company_id IN ({$in})" ),
				$this->calls( "matched_company_id IN ({$in})" ),
				$this->leads( "company_id IN ({$in})" ),
				$this->baskets( $emails ),
				$this->orders( $emails )
			)
		);
	}

	private function sorted( array $entries ): array {
		usort( $entries, static function ( array $a, array $b ): int { return strcmp( $b['at'], $a['at'] ); } );
		return array_slice( $entries, 0, self::LIMIT );
	}

	/** $where parts below are built from integers and prepared values only. */
	private function rows( string $sql ): array {
		global $wpdb;
		return $wpdb->get_results( $sql, ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function entry( string $kind, $at, string $title, array $detail = array(), array $more = array() ): array {
		return array( 'kind' => $kind, 'at' => (string) $at, 'title' => $title, 'detail' => array_values( array_filter( array_map( 'strval', $detail ), 'strlen' ) ) ) + $more;
	}

	private function visits( string $where ): array {
		$sessions = array_column( $this->rows( 'SELECT s.id, s.first_seen, s.referrer, s.utm_source, s.utm_campaign FROM ' . Schema::table_name( 'sessions' ) . " s WHERE ({$where}) AND s.is_bot = 0 AND s.ignored = 0 ORDER BY s.first_seen DESC LIMIT " . self::LIMIT ), null, 'id' );
		if ( ! $sessions ) {
			return array();
		}
		$seen = array();
		foreach ( $this->rows( 'SELECT session_id, event_type, page_title, path FROM ' . Schema::table_name( 'events' ) . ' WHERE session_id IN (' . implode( ',', array_keys( $sessions ) ) . ") AND event_type IN ('pageview', 'click_to_call', 'download') ORDER BY id LIMIT 3000" ) as $event ) {
			$title = html_entity_decode( (string) ( $event['page_title'] ?: $event['path'] ), ENT_QUOTES, 'UTF-8' );
			$seen[ $event['session_id'] ][] = 'click_to_call' === $event['event_type'] ? __( 'Tapped the phone number', 'adaptive-customer-engagement' ) : ( 'download' === $event['event_type'] ? sprintf( /* translators: %s: page title */ __( 'Downloaded a file from %s', 'adaptive-customer-engagement' ), $title ) : $title );
		}
		$out = array();
		foreach ( $sessions as $id => $row ) {
			$pages = array_values( array_unique( $seen[ $id ] ?? array() ) );
			$extra = count( $pages ) - self::PAGES;
			$from  = $row['utm_campaign'] ?: ( $row['utm_source'] ?: (string) wp_parse_url( (string) $row['referrer'], PHP_URL_HOST ) );
			$from  = $from === wp_parse_url( home_url(), PHP_URL_HOST ) ? '' : $from;
			$title = sprintf( /* translators: %d: number of pages */ _n( 'Visited %d page', 'Visited %d pages', count( $pages ), 'adaptive-customer-engagement' ), count( $pages ) );
			$out[] = self::entry( 'visit', $row['first_seen'], $from ? sprintf( /* translators: 1: "Visited 3 pages", 2: where from */ __( '%1$s, from %2$s', 'adaptive-customer-engagement' ), $title, $from ) : $title, array_merge( array_slice( $pages, 0, self::PAGES ), $extra > 0 ? array( sprintf( /* translators: %d: number of pages */ __( 'and %d more', 'adaptive-customer-engagement' ), $extra ) ) : array() ) );
		}
		return $out;
	}

	private function forms( string $where ): array {
		return array_map(
			static function ( array $row ): array {
				return self::entry( 'form', $row['created_at'], $row['contact_name'] ? sprintf( /* translators: %s: person's name */ __( '%s sent a form', 'adaptive-customer-engagement' ), $row['contact_name'] ) : __( 'Sent a form', 'adaptive-customer-engagement' ), array( (string) wp_parse_url( (string) $row['page_url'], PHP_URL_PATH ) ) );
			},
			$this->rows( 'SELECT contact_name, page_url, created_at FROM ' . Schema::table_name( 'form_submissions' ) . " WHERE {$where} ORDER BY id DESC LIMIT " . self::LIMIT )
		);
	}

	private function chats( string $where ): array {
		return array_map(
			static function ( array $row ): array {
				return self::entry( 'chat', $row['started_at'], sprintf( /* translators: %d: number of messages */ _n( 'Chatted with the assistant, %d message', 'Chatted with the assistant, %d messages', (int) $row['user_message_count'], 'adaptive-customer-engagement' ), (int) $row['user_message_count'] ), array( wp_html_excerpt( (string) $row['lead_summary'], 300, '…' ) ), array( 'chat_id' => (int) $row['id'] ) );
			},
			$this->rows( 'SELECT id, started_at, user_message_count, lead_summary FROM ' . Schema::table_name( 'chat_conversations' ) . " WHERE ({$where}) AND user_message_count > 0 ORDER BY id DESC LIMIT " . self::LIMIT )
		);
	}

	private function calls( string $where ): array {
		return array_map(
			static function ( array $row ): array {
				$minutes = (int) ceil( (int) $row['duration_seconds'] / 60 );
				return self::entry( 'call', $row['started_at'], 'outbound' === $row['direction'] ? __( 'We called them', 'adaptive-customer-engagement' ) : __( 'Called us', 'adaptive-customer-engagement' ), array( $minutes ? sprintf( /* translators: %d: minutes */ _n( '%d minute', '%d minutes', $minutes, 'adaptive-customer-engagement' ), $minutes ) : '', $row['agent_name'] ? sprintf( /* translators: %s: staff member's name */ __( 'With %s', 'adaptive-customer-engagement' ), $row['agent_name'] ) : '' ) );
			},
			$this->rows( 'SELECT started_at, direction, duration_seconds, agent_name FROM ' . Schema::table_name( 'calls' ) . " WHERE {$where} ORDER BY id DESC LIMIT " . self::LIMIT )
		);
	}

	private function leads( string $where ): array {
		$out    = array();
		$people = ( new SalesRepository() )->people();
		foreach ( $this->rows( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . " WHERE {$where} ORDER BY id DESC LIMIT " . self::LIMIT ) as $row ) {
			$who   = $people[ (int) $row['person_id'] ]['name'] ?? '';
			$out[] = self::entry( 'lead', $row['created_at'], $who ? sprintf( /* translators: %s: salesperson's name */ __( 'Became a lead for %s', 'adaptive-customer-engagement' ), $who ) : __( 'Became a lead', 'adaptive-customer-engagement' ), array( wp_html_excerpt( (string) $row['summary'], 300, '…' ) ), array( 'lead_id' => (int) $row['id'] ) );
			foreach ( LeadRouter::notes( $row ) as $note ) {
				$out[] = self::entry( 'note', $note['at'] ?? '', ! empty( $note['by'] ) ? sprintf( /* translators: %s: staff member's name */ __( 'Note from %s', 'adaptive-customer-engagement' ), $note['by'] ) : __( 'Note', 'adaptive-customer-engagement' ), array( (string) ( $note['text'] ?? '' ) ) );
			}
			if ( $row['outcome'] ) {
				$out[] = self::entry( $row['outcome'], $row['contacted_at'] ?: $row['updated_at'], 'won' === $row['outcome'] ? __( 'Won', 'adaptive-customer-engagement' ) : __( 'Lost', 'adaptive-customer-engagement' ) );
			}
		}
		return $out;
	}

	/** Baskets saved with one of these addresses and not ordered. An ordered one shows as the order. */
	private function baskets( array $emails ): array {
		global $wpdb;
		$emails = array_slice( array_values( array_unique( $emails ) ), 0, 20 );
		if ( ! $emails ) {
			return array();
		}
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
		foreach ( $this->rows( $wpdb->prepare( 'SELECT cart, updated_at FROM ' . Schema::table_name( 'basket_recovery' ) . ' WHERE email IN (' . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . ") AND status NOT IN ('ordered', 'optout') ORDER BY id DESC LIMIT 20", $emails ) ) as $row ) {
			$lines = array_filter( (array) json_decode( (string) $row['cart'], true ), 'is_array' );
			$names = array_map( static function ( array $line ): string { return ( $line['name'] ?? '' ) . ' × ' . (int) ( $line['quantity'] ?? 0 ); }, array_values( $lines ) );
			if ( $names ) {
				$out[] = self::entry( 'basket', $row['updated_at'], __( 'Left items in the basket', 'adaptive-customer-engagement' ), array_slice( $names, 0, 6 ) );
			}
		}
		return $out;
	}

	private function orders( array $emails ): array {
		if ( ! $emails || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		return array_map(
			static function ( $order ): array {
				$names = array_map( static function ( $item ) { return $item->get_name() . ' × ' . $item->get_quantity(); }, array_values( $order->get_items() ) );
				return self::entry( 'order', $order->get_date_created() ? gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ) : '', sprintf( /* translators: 1: order number, 2: order total */ __( 'Order %1$s, %2$s', 'adaptive-customer-engagement' ), $order->get_order_number(), html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) ), array_slice( $names, 0, 6 ), array( 'order_id' => $order->get_id() ) );
			},
			wc_get_orders( array( 'customer' => array_slice( array_values( array_unique( $emails ) ), 0, 20 ), 'type' => 'shop_order', 'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ), 'limit' => 20, 'orderby' => 'date', 'order' => 'DESC' ) )
		);
	}
}
