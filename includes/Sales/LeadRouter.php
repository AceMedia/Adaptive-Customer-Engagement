<?php
/**
 * Raises leads from enquiry forms, orders and identified visits, routes each to the salesperson
 * for its postcode and product, and tells them: straight away for a hot lead, in a daily digest otherwise.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class LeadRouter {
	public const DEFAULTS_OPTION = 'ace_sales_lead_defaults';
	public const DIGEST_HOOK     = 'ace_sales_lead_digest';

	/** @var SalesRepository */
	private $sales;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?: new SalesRepository();
	}

	public function register(): void {
		add_action( 'ace_form_submitted', array( $this, 'from_form' ), 30, 5 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'from_order' ), 30, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'from_order' ), 30, 1 );
		add_action( self::DIGEST_HOOK, array( $this, 'run_digest' ) );
		add_action( 'init', array( $this, 'schedule_digest' ), 30 );
	}

	/** Site-wide lead settings. */
	/** Marks a lead whose company match is too weak to alert anyone until it has been checked. */
	public const REVIEW = 'needs_review';

	/** Goes before the number of an enquiry this plugin stored itself. */
	public const SUBMISSION = 'submission-';

	public static function defaults(): array {
		$saved = get_option( self::DEFAULTS_OPTION );
		return LeadClassifier::thresholds( is_array( $saved ) ? $saved : array() );
	}

	/** Whether this site raises leads: it has salespeople, or is set to keep leads for an administrator to hand out. */
	public static function is_collecting( SalesRepository $sales ): bool {
		return ! empty( self::defaults()['collect_unassigned'] ) || (bool) $sales->people();
	}

	public static function save_defaults( array $data ): array {
		$notify = (string) ( $data['notify'] ?? '' );
		update_option(
			self::DEFAULTS_OPTION,
			array(
				'hot_min_items'    => absint( $data['hot_min_items'] ?? LeadClassifier::DEFAULTS['hot_min_items'] ),
				'hot_min_total'    => round( max( 0, (float) ( $data['hot_min_total'] ?? LeadClassifier::DEFAULTS['hot_min_total'] ) ), 2 ),
				'warm_min_views'   => max( 1, absint( $data['warm_min_views'] ?? LeadClassifier::DEFAULTS['warm_min_views'] ) ),
				'notify'           => in_array( $notify, array( 'immediate', 'digest', 'none' ), true ) ? $notify : 'immediate',
				'digest_hour'      => min( 23, absint( $data['digest_hour'] ?? LeadClassifier::DEFAULTS['digest_hour'] ) ),
				'unassigned_email' => sanitize_email( (string) ( $data['unassigned_email'] ?? '' ) ),
				'remind_hot_hours'  => round( max( 0, (float) ( $data['remind_hot_hours'] ?? LeadClassifier::DEFAULTS['remind_hot_hours'] ) ), 1 ),
				'remind_warm_hours' => round( max( 0, (float) ( $data['remind_warm_hours'] ?? LeadClassifier::DEFAULTS['remind_warm_hours'] ) ), 1 ),
				'escalate_hours'    => round( max( 0, (float) ( $data['escalate_hours'] ?? LeadClassifier::DEFAULTS['escalate_hours'] ) ), 1 ),
				'remind_weekends'   => empty( $data['remind_weekends'] ) ? 0 : 1,
				'weekly_report'     => empty( $data['weekly_report'] ) ? 0 : 1,
				'visit_min_certainty' => in_array( (string) ( $data['visit_min_certainty'] ?? '' ), array( 'confirmed', 'likely', 'weak' ), true ) ? (string) $data['visit_min_certainty'] : 'likely',
				'collect_unassigned'  => empty( $data['collect_unassigned'] ) ? 0 : 1,
				'visit_review'        => isset( $data['visit_review'] ) && empty( $data['visit_review'] ) ? 0 : 1,
			),
			false
		);
		wp_clear_scheduled_hook( self::DIGEST_HOOK );
		return self::defaults();
	}

	/** Words that tell the product groups apart. Sites adjust these with the filter. */
	public static function group_keywords(): array {
		return (array) apply_filters( 'ace_sales_product_group_keywords', wp_list_pluck( SalesRepository::catalogue()['groups'], 'keywords', 'slug' ) );
	}

	/**
	 * Work out which brand a lead is about: the shop brand on the products, then brand names or
	 * their keywords in the text, then the brand this site is set to assume.
	 *
	 * @param string          $text        Product names, page address, message.
	 * @param array<int, int> $product_ids Products in the basket or order.
	 * @return string Brand slug, or '' when unknown.
	 */
	public static function brand_for( string $text, array $product_ids = array() ): string {
		$catalogue = SalesRepository::catalogue();
		if ( ! $catalogue['brands'] ) {
			return '';
		}
		$words = array();
		foreach ( $catalogue['brands'] as $brand ) {
			$words[ $brand['slug'] ] = array_merge( array( $brand['label'], str_replace( '-', ' ', $brand['slug'] ) ), $brand['keywords'] );
		}
		$named = array();
		foreach ( $product_ids as $product_id ) {
			foreach ( array( 'product_brand', 'pa_brand' ) as $taxonomy ) {
				$terms = taxonomy_exists( $taxonomy ) ? get_the_terms( (int) $product_id, $taxonomy ) : array();
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$named[] = $term->name;
				}
			}
		}
		$brand = $named ? LeadClassifier::group_for_text( implode( ' ', $named ), $words ) : '';
		$brand = $brand ?: LeadClassifier::group_for_text( $text, $words );
		return (string) apply_filters( 'ace_sales_brand_for_lead', $brand ?: $catalogue['default_brand'], $text, $product_ids );
	}

	public function schedule_digest(): void {
		if ( wp_next_scheduled( self::DIGEST_HOOK ) || ! self::is_collecting( $this->sales ) ) {
			return;
		}
		$zone = wp_timezone();
		$next = new \DateTimeImmutable( 'today ' . (int) self::defaults()['digest_hour'] . ':00', $zone );
		if ( $next->getTimestamp() <= time() ) {
			$next = $next->modify( '+1 day' );
		}
		wp_schedule_event( $next->getTimestamp(), 'daily', self::DIGEST_HOOK );
	}

	/**
	 * An enquiry or quote form is a hot lead: the customer asked to be contacted.
	 *
	 * @param mixed $fields  Submitted fields.
	 * @param mixed $config  Form config.
	 * @param mixed $request Request.
	 * @param mixed $sent    Whether the site's own email went.
	 * @param mixed $details Extra details, including the stored entry ID.
	 * @return void
	 */
	public function from_form( $fields, $config = array(), $request = null, $sent = true, $details = array() ): void {
		if ( ! is_array( $fields ) || ! $fields || ! self::is_collecting( $this->sales ) ) {
			return;
		}
		$contact = LeadClassifier::contact_from_fields( $fields );
		if ( '' === $contact['email'] && '' === $contact['phone'] ) {
			return;
		}
		$config = is_array( $config ) ? $config : array();
		$page   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$title  = (string) ( $config['title'] ?? $config['formTitle'] ?? '' );
		$ref    = (string) ( $config['entryId'] ?? ( is_array( $details ) ? ( $details['entry_id'] ?? '' ) : '' ) );

		// This plugin and the forms plugin each number their own entries from 1, so say whose number it is.
		if ( '' !== $ref && 'customer-engagement' === ( $config['storage_provider'] ?? '' ) ) {
			$ref = self::SUBMISSION . $ref;
		}

		$this->raise(
			array(
				'kind'                 => 'hot',
				'source'               => 'form',
				'source_ref'           => '' !== $ref ? $ref : md5( $contact['email'] . $contact['phone'] . gmdate( 'Y-m-d H' ) ),
				'postcode'             => $contact['postcode'],
				'product_group'        => LeadClassifier::group_for_text( $title . ' ' . $page . ' ' . $contact['text'], self::group_keywords() ),
				'brand'                => self::brand_for( $title . ' ' . $page . ' ' . $contact['text'] ),
				'contact_name'         => $contact['name'],
				'contact_email'        => $contact['email'],
				'contact_phone'        => $contact['phone'],
				'contact_company'      => $contact['company'],
				'summary'              => trim( ( $title ? $title . ': ' : '' ) . wp_html_excerpt( $contact['text'], 400, '…' ) ),
				'reasons'              => array( 'enquiry' ),
				'website_introduction' => 1,
			)
		);
	}

	/**
	 * A large order, or one from a public body, is flagged for a courtesy follow-up.
	 *
	 * The customer found the site and paid without help, so it is not credited as a website introduction.
	 *
	 * @param mixed $order Order or order ID.
	 * @return void
	 */
	/**
	 * The words an order is classified from (item and category names) and its product ids.
	 *
	 * @return array{0: array<int, string>, 1: array<int, int>}
	 */
	private static function order_words( \WC_Order $order ): array {
		$names = array();
		$ids   = array();
		foreach ( $order->get_items() as $item ) {
			$names[] = $item->get_name();
			$ids[]   = (int) $item->get_product_id();
			$terms   = get_the_terms( $item->get_product_id(), 'product_cat' );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$names[] = $term->name;
			}
		}
		return array( $names, $ids );
	}

	/** The product type an order falls under, or '' when its items match none. */
	public static function group_for_order( \WC_Order $order ): string {
		return LeadClassifier::group_for_text( implode( ' ', self::order_words( $order )[0] ), self::group_keywords() );
	}

	/** The brand an order falls under, or '' when none is recognised. */
	public static function brand_for_order( \WC_Order $order ): string {
		list( $names, $ids ) = self::order_words( $order );
		return self::brand_for( implode( ' ', $names ), $ids );
	}

	public function from_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order ) : null;
		}
		if ( ! $order instanceof \WC_Order || ! self::is_collecting( $this->sales ) ) {
			return;
		}
		list( $names, $ids ) = self::order_words( $order );
		$postcode = (string) ( $order->get_shipping_postcode() ?: $order->get_billing_postcode() );
		$country  = (string) ( $order->get_shipping_country() ?: $order->get_billing_country() ?: 'GB' );
		$group    = LeadClassifier::group_for_text( implode( ' ', $names ), self::group_keywords() );
		$brand    = self::brand_for( implode( ' ', $names ), $ids );
		$route    = $this->sales->resolve( $postcode, $group, $country, $brand );
		$company  = $this->company_for_email( (string) $order->get_billing_email(), (string) $order->get_billing_company() );
		$email    = (string) $order->get_billing_email();
		$previous = $email ? wc_get_orders( array( 'billing_email' => $email, 'limit' => 2, 'return' => 'ids', 'exclude' => array( $order->get_id() ) ) ) : array();
		$facts    = array(
			'item_count'      => (int) $order->get_item_count(),
			'total'           => (float) $order->get_total(),
			'company_type'    => (string) ( $company['type'] ?? '' ),
			'has_company'     => '' !== (string) $order->get_billing_company(),
			'existing_client' => (bool) $previous,
		);
		$verdict  = LeadClassifier::classify_order( $facts, LeadClassifier::thresholds( self::defaults(), $route['person'] ?? array() ) );
		if ( 'hot' !== $verdict['kind'] ) {
			return;
		}
		$this->raise(
			array(
				'kind'            => 'hot',
				'source'          => 'order',
				'source_ref'      => (string) $order->get_id(),
				'order_id'        => $order->get_id(),
				'company_id'      => (int) ( $company['id'] ?? 0 ),
				'postcode'        => $postcode,
				'country'         => $country,
				'product_group'   => $group,
				'brand'           => $brand,
				'contact_name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'contact_email'   => $email,
				'contact_phone'   => (string) $order->get_billing_phone(),
				'contact_company' => (string) $order->get_billing_company(),
				'summary'         => sprintf( 'Order %s placed online: %s', $order->get_order_number(), implode( ', ', array_slice( array_unique( array_map( static function ( $item ) { return $item->get_name(); }, $order->get_items() ) ), 0, 6 ) ) ),
				'reasons'         => $verdict['reasons'],
				'item_count'      => $facts['item_count'],
				'order_total'     => $facts['total'],
				'existing_client' => $facts['existing_client'] ? 1 : 0,
			),
			$route
		);
	}

	/**
	 * Store a lead once, route it and send the immediate email if it is hot.
	 *
	 * @param array<string, mixed>      $lead  Lead fields.
	 * @param array<string, mixed>|null $route A route already worked out, to avoid resolving twice.
	 * @return int Lead ID, or 0 when it already existed or could not be stored.
	 */
	public function raise( array $lead, ?array $route = null ): int {
		global $wpdb;
		$table = Schema::table_name( 'sales_leads' );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE source = %s AND source_ref = %s", $lead['source'], $lead['source_ref'] ) ) ) {
			return 0;
		}
		$accounts = new Accounts( $this->sales );
		if ( empty( $lead['company_id'] ) ) {
			$lead['company_id'] = $accounts->company_for( (string) ( $lead['contact_email'] ?? '' ), (string) ( $lead['contact_company'] ?? '' ) );
		}
		$route = $route ?: $this->sales->resolve( (string) ( $lead['postcode'] ?? '' ), (string) ( $lead['product_group'] ?? '' ), (string) ( $lead['country'] ?? 'GB' ), (string) ( $lead['brand'] ?? '' ) );
		// A company's own salesperson comes before whoever covers the postcode.
		// Not for a match still to be checked, which might be a different company.
		if ( ! in_array( self::REVIEW, (array) ( $lead['reasons'] ?? array() ), true ) ) {
			$route = $accounts->route( (int) $lead['company_id'], $route ) ?: $route;
		}
		$now   = current_time( 'mysql', true );
		$row   = array(
			'kind'                 => 'warm' === ( $lead['kind'] ?? '' ) ? 'warm' : 'hot',
			'source'               => sanitize_key( $lead['source'] ),
			'source_ref'           => substr( sanitize_text_field( (string) $lead['source_ref'] ), 0, 100 ),
			'status'               => 'new',
			'person_id'            => $route['person']['id'] ?? null,
			'territory_id'         => $route['territory']['id'] ?? null,
			'route_reason'         => $route['reason'],
			'company_id'           => absint( $lead['company_id'] ?? 0 ) ?: null,
			'session_id'           => absint( $lead['session_id'] ?? 0 ) ?: null,
			'order_id'             => absint( $lead['order_id'] ?? 0 ) ?: null,
			'postcode'             => sanitize_text_field( (string) ( $lead['postcode'] ?? '' ) ),
			'product_group'        => sanitize_title( (string) ( $lead['product_group'] ?? '' ) ),
			'brand'                => sanitize_title( (string) ( $lead['brand'] ?? '' ) ),
			'contact_name'         => sanitize_text_field( (string) ( $lead['contact_name'] ?? '' ) ),
			'contact_email'        => sanitize_email( (string) ( $lead['contact_email'] ?? '' ) ),
			'contact_phone'        => sanitize_text_field( (string) ( $lead['contact_phone'] ?? '' ) ),
			'contact_company'      => sanitize_text_field( (string) ( $lead['contact_company'] ?? '' ) ),
			'summary'              => sanitize_textarea_field( (string) ( $lead['summary'] ?? '' ) ),
			'reasons'              => wp_json_encode( array_values( (array) ( $lead['reasons'] ?? array() ) ) ),
			'item_count'           => absint( $lead['item_count'] ?? 0 ),
			'order_total'          => (float) ( $lead['order_total'] ?? 0 ),
			'website_introduction' => empty( $lead['website_introduction'] ) ? 0 : 1,
			'existing_client'      => empty( $lead['existing_client'] ) ? 0 : 1,
			'created_at'           => $now,
			'updated_at'           => $now,
		);
		if ( 'cover' === $route['reason'] && ! empty( $route['covering_for'] ) ) {
			// Keeps a record of who the lead was meant for.
			$row['notes'] = wp_json_encode( array( array( 'at' => $now, 'by' => '', 'text' => sprintf( 'Sent to %1$s while %2$s is away.', $route['person']['name'], $route['covering_for']['name'] ) ) ) );
		}
		if ( ! $wpdb->insert( $table, $row ) ) {
			return 0;
		}
		$row['id'] = (int) $wpdb->insert_id;

		$settings = LeadClassifier::thresholds( self::defaults(), $route['person'] ?? array() );
		$to       = $route['person']['email'] ?? $settings['unassigned_email'];
		if ( 'hot' === $row['kind'] && 'immediate' === $settings['notify'] && $to ) {
			$name = $route['person']['name'] ?? '';
			if ( $this->send( $to, sprintf( 'Hot lead from the website: %s', $row['contact_company'] ?: $row['contact_name'] ?: $row['postcode'] ), ( $name ? "Hello {$name},\n\n" : "Nobody covers this postcode and product yet, so this has come to you.\n\n" ) . self::describe( $row ) . "\n\nOpen it: " . self::admin_url() ) ) {
				$wpdb->update( $table, array( 'notified_at' => $now ), array( 'id' => $row['id'] ) );
			}
		}
		do_action( 'ace_sales_lead_raised', $row, $route );
		return $row['id'];
	}

	/**
	 * Daily: raise warm leads from yesterday's identified visits, then send each salesperson one digest
	 * of warm leads and any hot lead nobody has followed up. A lead is only ever digested once.
	 *
	 * @return array{warm: int, sent: int}
	 */
	public function run_digest(): array {
		global $wpdb;
		$table  = Schema::table_name( 'sales_leads' );
		$result = array( 'warm' => $this->raise_warm_visits(), 'sent' => 0 );
		$people = $this->sales->people();
		$rows   = $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'new' AND digest_sent_at IS NULL AND reasons NOT LIKE '%needs_review%' ORDER BY kind ASC, created_at ASC LIMIT 500", ARRAY_A ) ?: array();
		$byto   = array();
		foreach ( $rows as $row ) {
			$person   = $people[ (int) $row['person_id'] ] ?? array();
			$settings = LeadClassifier::thresholds( self::defaults(), $person );
			$to       = $person['email'] ?? $settings['unassigned_email'];
			if ( $to && 'none' !== $settings['notify'] ) {
				$byto[ $to ]['name']   = $person['name'] ?? '';
				$byto[ $to ]['rows'][] = $row;
			}
		}
		foreach ( $byto as $to => $batch ) {
			$hot  = array_filter( $batch['rows'], static function ( $row ) { return 'hot' === $row['kind']; } );
			$warm = array_filter( $batch['rows'], static function ( $row ) { return 'warm' === $row['kind']; } );
			$body = ( $batch['name'] ? "Hello {$batch['name']},\n\n" : '' ) . "Here is what came through the website for your area.\n";
			if ( $hot ) {
				$body .= "\nHOT LEADS STILL WAITING FOR A REPLY\n\n" . implode( "\n\n", array_map( array( self::class, 'describe' ), $hot ) ) . "\n";
			}
			if ( $warm ) {
				$body .= "\nWARM: ORGANISATIONS LOOKING AT PRODUCTS\n\n" . implode( "\n\n", array_map( array( self::class, 'describe' ), $warm ) ) . "\n";
			}
			$body .= "\nMark a lead as contacted and it will not be sent again: " . self::admin_url();
			if ( $this->send( $to, sprintf( 'Website leads: %d hot, %d warm', count( $hot ), count( $warm ) ), $body ) ) {
				++$result['sent'];
				$ids = implode( ',', array_map( 'absint', wp_list_pluck( $batch['rows'], 'id' ) ) );
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET digest_sent_at = %s WHERE id IN ({$ids})", current_time( 'mysql', true ) ) );
			}
		}
		return $result;
	}

	/** Identified organisations that viewed several product pages in the last day. One lead per organisation per week. */
	private function raise_warm_visits(): int {
		global $wpdb;
		$sessions  = Schema::table_name( 'sessions' );
		$events    = Schema::table_name( 'events' );
		$companies = Schema::table_name( 'companies' );
		$addresses = Schema::table_name( 'business_addresses' );
		$since     = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.name, c.type, c.confidence, c.source_payload, MAX(s.id) AS session_id, COUNT(e.id) AS product_views,
					GROUP_CONCAT(DISTINCT e.page_title ORDER BY e.id DESC SEPARATOR ' | ') AS pages,
					(SELECT a.postcode FROM {$addresses} a WHERE a.company_id = c.id ORDER BY a.id DESC LIMIT 1) AS postcode
				FROM {$events} e
				JOIN {$sessions} s ON s.id = e.session_id AND s.is_bot = 0 AND s.ignored = 0
				JOIN {$companies} c ON c.id = s.company_id AND c.ignored = 0
				WHERE e.event_type = 'pageview' AND e.post_type = 'product' AND e.occurred_at >= %s
				GROUP BY c.id LIMIT 200",
				$since
			),
			ARRAY_A
		) ?: array();
		$raised    = 0;
		$defaults  = self::defaults();
		foreach ( $rows as $row ) {
			$verdict = LeadClassifier::visit_verdict( array( 'product_views' => $row['product_views'], 'company_type' => $row['type'], 'confidence' => $row['confidence'] ), $defaults );
			if ( '' === $verdict ) {
				continue;
			}
			// With no address on file, the area a lookup gave is enough to find the right salesperson.
			$payload = json_decode( (string) $row['source_payload'], true );
			$area    = is_array( $payload ) ? (string) ( $payload['extra']['postcode_area'] ?? '' ) : '';
			$raised += $this->raise(
				array(
					'kind'            => 'warm',
					'source'          => 'visit',
					'source_ref'      => $row['id'] . ':' . gmdate( 'o-W' ),
					'company_id'      => (int) $row['id'],
					'session_id'      => (int) $row['session_id'],
					'postcode'        => (string) $row['postcode'] ?: $area,
					'product_group'   => LeadClassifier::group_for_text( (string) $row['pages'], self::group_keywords() ),
					'brand'           => self::brand_for( (string) $row['pages'] ),
					'contact_company' => (string) $row['name'],
					'summary'         => sprintf( 'Viewed %d product pages: %s', $row['product_views'], wp_html_excerpt( (string) $row['pages'], 300, '…' ) ),
					'reasons'         => 'review' === $verdict ? array( 'repeat_views', self::REVIEW ) : array( 'repeat_views' ),
				)
			) ? 1 : 0;
		}
		return $raised;
	}

	private function company_for_email( string $email, string $name ): array {
		global $wpdb;
		$table  = Schema::table_name( 'companies' );
		$domain = strtolower( (string) substr( strrchr( $email, '@' ) ?: '', 1 ) );
		$row    = $domain ? $wpdb->get_row( $wpdb->prepare( "SELECT id, type FROM {$table} WHERE domain = %s ORDER BY id DESC LIMIT 1", $domain ), ARRAY_A ) : null;
		if ( ! $row && '' !== $name ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, type FROM {$table} WHERE name = %s ORDER BY id DESC LIMIT 1", $name ), ARRAY_A );
		}
		$row = is_array( $row ) ? $row : array();
		// Public bodies are recognisable from the address even before enrichment has typed them.
		if ( empty( $row['type'] ) && preg_match( '/(\.gov\.uk|\.gov|\.nhs\.uk|\.police\.uk|\.mod\.uk)$/', $domain ) ) {
			$row['type'] = 'government';
		} elseif ( empty( $row['type'] ) && preg_match( '/(\.ac\.uk|\.sch\.uk|\.edu)$/', $domain ) ) {
			$row['type'] = 'education';
		}
		return $row;
	}

	/** Plain-text summary of one lead, as used in both emails. */
	public static function describe( array $row ): string {
		$labels  = array(
			'enquiry'      => 'asked to be contacted',
			'items'        => 'large number of items',
			'value'        => 'high order value',
			'public_body'  => 'council, government or education',
			'new_business' => 'not an existing customer',
			'repeat_views' => 'repeat product views',
			'needs_review' => 'weak company match, check before contacting',
			'prospect'     => 'suggested, they have not been in touch',
		);
		$reasons = array_map(
			static function ( $reason ) use ( $labels ) {
				return $labels[ $reason ] ?? $reason;
			},
			(array) ( is_string( $row['reasons'] ?? null ) ? json_decode( $row['reasons'], true ) : ( $row['reasons'] ?? array() ) )
		);
		$lines   = array_filter(
			array(
				trim( ( $row['contact_company'] ?? '' ) . ( ! empty( $row['contact_name'] ) ? ' (' . $row['contact_name'] . ')' : '' ) ),
				trim( ( $row['contact_email'] ?? '' ) . '  ' . ( $row['contact_phone'] ?? '' ) ),
				trim( ( ! empty( $row['postcode'] ) ? 'Postcode ' . $row['postcode'] : '' ) . ( ! empty( $row['product_group'] ) ? '  Product: ' . $row['product_group'] : '' ) . ( ! empty( $row['brand'] ) ? '  Brand: ' . $row['brand'] : '' ) ),
				(string) ( $row['summary'] ?? '' ),
				$reasons ? 'Why: ' . implode( ', ', $reasons ) : '',
				! empty( $row['website_introduction'] ) ? 'Website introduction.' : ( 'order' === ( $row['source'] ?? '' ) ? 'They ordered online without help. Worth a courtesy call before it goes out.' : '' ),
			)
		);
		return implode( "\n", $lines );
	}

	private static function admin_url(): string {
		return admin_url( 'admin.php?page=adaptive-customer-engagement-leads' );
	}

	public function send( string $to, string $subject, string $body ): bool {
		$args   = array( 'to' => $to, 'subject' => $subject, 'body' => $body );
		/** Short-circuit the send (tests, other mailers). Return true or false to skip wp_mail(). */
		$result = apply_filters( 'ace_sales_lead_mail', null, $args );
		return null === $result ? (bool) wp_mail( $to, $subject, $body ) : (bool) $result;
	}

	/**
	 * Notes kept on a lead, oldest first.
	 *
	 * @param array<string,mixed> $row Lead row.
	 * @return array<int,array{at:string,by:string,text:string}>
	 */
	public static function notes( array $row ): array {
		$notes = json_decode( (string) ( $row['notes'] ?? '' ), true );
		return is_array( $notes ) ? array_values( $notes ) : array();
	}

	public static function add_note( int $lead_id, string $text, int $user_id ): void {
		global $wpdb;
		$text = trim( sanitize_textarea_field( $text ) );
		if ( '' === $text ) {
			return;
		}
		$table   = Schema::table_name( 'sales_leads' );
		$notes   = self::notes( array( 'notes' => $wpdb->get_var( $wpdb->prepare( "SELECT notes FROM {$table} WHERE id = %d", $lead_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$user    = get_userdata( $user_id );
		$notes[] = array(
			'at'   => current_time( 'mysql', true ),
			'by'   => $user ? $user->display_name : '',
			'text' => mb_substr( $text, 0, 2000 ),
		);
		$wpdb->update( $table, array( 'notes' => wp_json_encode( $notes ), 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $lead_id ) );
	}

	/**
	 * A lead as the open API and webhooks give it out. Times are UTC, ISO 8601.
	 *
	 * @param array<string,mixed>            $row    Lead row.
	 * @param array<int,array<string,mixed>> $people Salespeople by ID.
	 * @return array<string,mixed>
	 */
	public static function shape( array $row, array $people = array() ): array {
		$iso     = static function ( $utc ) {
			return $utc ? gmdate( 'c', (int) strtotime( $utc . ' UTC' ) ) : null;
		};
		$reasons = is_array( $row['reasons'] ?? null ) ? $row['reasons'] : ( json_decode( (string) ( $row['reasons'] ?? '' ), true ) ?: array() );
		$person  = $people[ (int) ( $row['person_id'] ?? 0 ) ] ?? null;
		return array(
			'id'              => (int) $row['id'],
			'kind'            => (string) $row['kind'],
			'status'          => (string) $row['status'],
			'outcome'         => $row['outcome'] ?? null ?: null,
			'source'          => (string) $row['source'],
			'source_ref'      => (string) $row['source_ref'],
			'postcode'        => (string) $row['postcode'],
			'product_type'    => (string) $row['product_group'],
			'brand'           => (string) $row['brand'],
			'contact'         => array(
				'name'    => (string) $row['contact_name'],
				'email'   => (string) $row['contact_email'],
				'phone'   => (string) $row['contact_phone'],
				'company' => (string) $row['contact_company'],
			),
			'summary'         => (string) $row['summary'],
			'reasons'         => array_values( $reasons ),
			'item_count'      => (int) $row['item_count'],
			'order_total'     => (float) $row['order_total'],
			'order_id'        => (int) $row['order_id'] ?: null,
			'existing_client' => (bool) $row['existing_client'],
			'salesperson'     => $person ? array( 'id' => (int) $person['id'], 'name' => (string) $person['name'], 'email' => (string) $person['email'] ) : null,
			'territory_id'    => (int) $row['territory_id'] ?: null,
			'notes'           => array_map(
				static function ( $note ) use ( $iso ) {
					return array( 'at' => $iso( $note['at'] ?? '' ), 'by' => (string) ( $note['by'] ?? '' ), 'text' => (string) ( $note['text'] ?? '' ) );
				},
				self::notes( $row )
			),
			'contacted_at'    => $iso( $row['contacted_at'] ?? '' ),
			'reminded_at'     => $iso( $row['reminded_at'] ?? '' ),
			'escalated_at'    => $iso( $row['escalated_at'] ?? '' ),
			'created_at'      => $iso( $row['created_at'] ),
			'updated_at'      => $iso( $row['updated_at'] ),
		);
	}

	/** Tell listeners a lead changed: its status, outcome, owner or notes. */
	public static function updated( int $lead_id ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE id = %d', $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $row ) {
			/**
			 * Fires after a lead is changed.
			 *
			 * @param array<string,mixed> $row The lead row as stored.
			 */
			do_action( 'ace_sales_lead_updated', $row );
		}
	}
}
