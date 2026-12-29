<?php
/**
 * Admin REST routes for salespeople, territories and the postcode outlines behind the map.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\REST;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\Accounts;
use ACE\AdaptiveCustomerEngagement\Sales\Contacts;
use ACE\AdaptiveCustomerEngagement\Sales\LeadRouter;
use ACE\AdaptiveCustomerEngagement\Sales\Prospects;
use ACE\AdaptiveCustomerEngagement\Sales\Report;
use ACE\AdaptiveCustomerEngagement\Sales\SalesRepository;
use ACE\AdaptiveCustomerEngagement\Sales\Timeline;
use ACE\AdaptiveCustomerEngagement\Sales\Webhooks;
use ACE\AdaptiveCustomerEngagement\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class SalesController {
	private const OUTLINE_SOURCE = 'https://raw.githubusercontent.com/missinglink/uk-postcode-polygons/master/geojson/';
	private const OUTLINE_INDEX  = 'https://api.github.com/repos/missinglink/uk-postcode-polygons/contents/geojson';
	private const OUTLINE_STATE  = 'ace_sales_outline_state';
	private const OUTLINE_BATCH  = 12;

	/** @var string */
	private $namespace = 'adaptive-customer-engagement/v1';

	/** @var SalesRepository */
	private $sales;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?: new SalesRepository();
	}

	public function register_routes(): void {
		$manage = array( $this, 'can_manage' );
		$routes = array(
			array( '/admin/sales', 'GET', 'overview' ),
			array( '/admin/sales/people', 'POST', 'save_person' ),
			array( '/admin/sales/people/(?P<id>\d+)', 'PUT', 'save_person' ),
			array( '/admin/sales/people/(?P<id>\d+)', 'DELETE', 'delete_person' ),
			array( '/admin/sales/territories', 'POST', 'save_territory' ),
			array( '/admin/sales/territories/(?P<id>\d+)', 'PUT', 'save_territory' ),
			array( '/admin/sales/territories/(?P<id>\d+)', 'DELETE', 'delete_territory' ),
			array( '/admin/sales/catalogue', 'POST', 'save_catalogue' ),
			array( '/admin/sales/seed-zones', 'POST', 'seed_zones' ),
			array( '/admin/sales/resolve', 'GET', 'resolve' ),
			array( '/admin/sales/outlines', 'POST', 'fetch_outlines' ),
			array( '/admin/sales/leads', 'GET', 'leads' ),
			array( '/admin/sales/leads/(?P<id>\d+)', 'PUT', 'update_lead' ),
			array( '/admin/sales/map', 'GET', 'map' ),
			array( '/admin/business-data', 'GET', 'business_data' ),
			array( '/admin/sales/defaults', 'POST', 'save_defaults' ),
			array( '/admin/sales/webhook', 'POST', 'save_webhook' ),
			array( '/admin/sales/webhook/test', 'POST', 'test_webhook' ),
			array( '/leads', 'GET', 'api_leads' ),
			array( '/leads', 'POST', 'api_create' ),
			array( '/leads/(?P<id>\d+)', 'GET', 'api_lead' ),
			array( '/leads/(?P<id>\d+)', 'PUT', 'api_update' ),
			array( '/salespeople', 'GET', 'api_salespeople' ),
			array( '/territories', 'GET', 'api_territories' ),
			array( '/route', 'GET', 'resolve' ),
			array( '/report', 'GET', 'report' ),
			array( '/admin/sales/report', 'GET', 'report' ),
			array( '/admin/sales/accuracy', 'GET', 'accuracy' ),
			array( '/admin/sales/leads/(?P<id>\d+)/timeline', 'GET', 'lead_timeline' ),
			array( '/admin/accounts', 'GET', 'accounts' ),
			array( '/admin/accounts', 'POST', 'open_account' ),
			array( '/admin/accounts/(?P<id>\d+)', 'GET', 'account' ),
			array( '/admin/accounts/(?P<id>\d+)', 'PUT', 'save_account' ),
			array( '/admin/sales/prospects', 'GET', 'prospects' ),
			array( '/admin/sales/prospects', 'PUT', 'mark_prospect' ),
			array( '/admin/sales/prospects/settings', 'GET', 'prospect_settings' ),
			array( '/admin/sales/prospects/settings', 'POST', 'save_prospect_settings' ),
		);
		foreach ( $routes as $route ) {
			register_rest_route(
				$this->namespace,
				$route[0],
				array(
					'methods'             => $route[1],
					'permission_callback' => $manage,
					'callback'            => array( $this, $route[2] ),
				)
			);
		}
	}

	public function can_manage(): bool {
		return current_user_can( Capabilities::MANAGE );
	}

	public function overview(): WP_REST_Response {
		return rest_ensure_response( $this->payload() );
	}

	public function save_person( WP_REST_Request $request ) {
		$data = (array) $request->get_json_params();
		if ( '' === trim( (string) ( $data['name'] ?? '' ) ) ) {
			return new WP_Error( 'ace_sales_person_invalid', __( 'A salesperson needs a name.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		if ( ! empty( $data['email'] ) && ! is_email( (string) $data['email'] ) ) {
			return new WP_Error( 'ace_sales_person_email', __( 'That email address does not look right.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		return $this->sales->save_person( $data, absint( $request['id'] ) ) ? rest_ensure_response( $this->payload() ) : $this->not_saved();
	}

	public function delete_person( WP_REST_Request $request ): WP_REST_Response {
		$this->sales->delete_person( absint( $request['id'] ) );
		return rest_ensure_response( $this->payload() );
	}

	public function save_territory( WP_REST_Request $request ) {
		$data = (array) $request->get_json_params();
		if ( '' === trim( (string) ( $data['name'] ?? '' ) ) ) {
			return new WP_Error( 'ace_sales_territory_invalid', __( 'A territory needs a name.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		return $this->sales->save_territory( $data, absint( $request['id'] ) ) ? rest_ensure_response( $this->payload() ) : $this->not_saved();
	}

	public function delete_territory( WP_REST_Request $request ): WP_REST_Response {
		$this->sales->delete_territory( absint( $request['id'] ) );
		return rest_ensure_response( $this->payload() );
	}

	private function not_saved(): WP_Error {
		return new WP_Error( 'ace_sales_not_saved', __( 'That could not be saved. It may have been deleted in another window; reload and try again.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) );
	}

	public function save_catalogue( WP_REST_Request $request ) {
		SalesRepository::save_catalogue( (array) $request->get_json_params() );
		return rest_ensure_response( $this->payload() );
	}

	public function seed_zones(): WP_REST_Response {
		$result = $this->sales->seed_from_shipping_zones();
		return rest_ensure_response( array_merge( $this->payload(), array( 'seeded' => $result ) ) );
	}

	public function resolve( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->sales->resolve(
			sanitize_text_field( (string) $request['postcode'] ),
			sanitize_title( (string) $request['product'] ),
			strtoupper( sanitize_key( (string) ( $request['country'] ?: 'GB' ) ) ),
			sanitize_title( (string) $request['brand'] )
		);
		return rest_ensure_response(
			array(
				'reason'    => $result['reason'],
				'fallback'  => $result['fallback'],
				'covering_for' => $result['covering_for']['name'] ?? null,
				'person'    => $result['person'] ? array( 'id' => $result['person']['id'], 'name' => $result['person']['name'] ) : null,
				'territory' => $result['territory'] ? array( 'id' => $result['territory']['id'], 'name' => $result['territory']['name'] ) : null,
				'tried'     => $result['tried'],
			)
		);
	}

	/**
	 * Lead rows matching the request's filters, most urgent first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function lead_rows( WP_REST_Request $request, int $limit = 200, int $offset = 0 ): array {
		global $wpdb;
		$table  = Schema::table_name( 'sales_leads' );
		$where  = array( '1=1' );
		$values = array();
		if ( in_array( $request['status'], array( 'new', 'contacted', 'closed' ), true ) ) {
			$where[]  = 'status = %s';
			$values[] = $request['status'];
		}
		if ( in_array( $request['kind'], array( 'hot', 'warm' ), true ) ) {
			$where[]  = 'kind = %s';
			$values[] = $request['kind'];
		}
		if ( '' !== (string) $request['person'] ) {
			$where[]  = absint( $request['person'] ) ? 'person_id = %d' : 'person_id IS NULL AND %d = 0';
			$values[] = absint( $request['person'] );
		}
		if ( in_array( $request['outcome'], array( 'won', 'lost' ), true ) ) {
			$where[]  = 'outcome = %s';
			$values[] = $request['outcome'];
		}
		foreach ( array( 'group' => 'product_group', 'brand' => 'brand' ) as $param => $column ) {
			if ( '' !== (string) $request[ $param ] ) {
				$where[]  = "{$column} = %s";
				$values[] = sanitize_key( $request[ $param ] );
			}
		}
		if ( absint( $request['territory'] ) ) {
			$where[]  = 'territory_id = %d';
			$values[] = absint( $request['territory'] );
		}
		$search = trim( sanitize_text_field( (string) $request['search'] ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '( contact_company LIKE %s OR contact_name LIKE %s OR contact_email LIKE %s OR postcode LIKE %s )';
			array_push( $values, $like, $like, $like, $like );
		}
		$since = strtotime( (string) $request['since'] );
		if ( $since ) {
			$where[]  = 'updated_at >= %s';
			$values[] = gmdate( 'Y-m-d H:i:s', $since );
		}
		array_push( $values, $limit, $offset );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . " ORDER BY status = 'new' DESC, kind = 'hot' DESC, created_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A ) ?: array();
	}

	public function leads( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$table = Schema::table_name( 'sales_leads' );
		$rows  = $this->lead_rows( $request );
		$match = ( new \ACE\AdaptiveCustomerEngagement\Enrichment\MatchEvidence() )->for_leads( $rows );
		$from  = Prospects::source();
		foreach ( $rows as &$row ) {
			$row['contact_guide'] = $from && Prospects::SOURCE === $row['source'] && 'closed' !== $row['status'] ? \ACE\AdaptiveCustomerEngagement\Sales\ContactGuide::for_business( (string) $row['contact_company'], (string) ( $from['country'] ?? '' ), $from ) : null;
			$row['match']     = $match[ (int) $row['id'] ] ?? null;
			$row['reasons']   = json_decode( (string) $row['reasons'], true ) ?: array();
			$row['notes']     = LeadRouter::notes( $row );
			$row['order_url'] = $row['order_id'] ? admin_url( 'post.php?action=edit&post=' . (int) $row['order_id'] ) : '';
		}
		$counts = $wpdb->get_results( "SELECT person_id, COUNT(*) AS leads, SUM(website_introduction) AS introductions, SUM(status = 'new') AS waiting FROM {$table} GROUP BY person_id", ARRAY_A ) ?: array();
		return rest_ensure_response( array( 'leads' => $rows, 'counts' => $counts ) );
	}

	/** Open leads, past enquiries and customers, for the map. */
	public function map(): WP_REST_Response {
		return rest_ensure_response( ( new \ACE\AdaptiveCustomerEngagement\Sales\History( $this->sales ) )->map() );
	}

	public function business_data(): WP_REST_Response {
		return rest_ensure_response( ( new \ACE\AdaptiveCustomerEngagement\Sales\BusinessData() )->summary() );
	}

	/** How often each source of company matches is right. */
	public function accuracy( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( ( new \ACE\AdaptiveCustomerEngagement\Enrichment\MatchEvidence() )->accuracy( absint( $request['days'] ) ?: 90 ) );
	}

	public function lead_timeline( WP_REST_Request $request ) {
		global $wpdb;
		$lead = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE id = %d', absint( $request['id'] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $lead ? rest_ensure_response( array( 'items' => ( new Timeline() )->for_lead( $lead ) ) ) : new WP_Error( 'ace_sales_lead_missing', __( 'That lead no longer exists.', 'adaptive-customer-engagement' ), array( 'status' => 404 ) );
	}

	public function accounts( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( ( new Accounts( $this->sales ) )->listing( array( 'search' => sanitize_text_field( (string) $request['search'] ), 'owner' => preg_replace( '/\D/', '', (string) $request['owner'] ), 'show' => sanitize_key( (string) $request['show'] ), 'page' => absint( $request['page'] ) ) ) );
	}

	public function account( WP_REST_Request $request ) {
		return rest_ensure_response( ( new Accounts( $this->sales ) )->detail( absint( $request['id'] ) ) );
	}

	/** Open an account for a lead with none, or by company name. */
	public function open_account( WP_REST_Request $request ) {
		$accounts = new Accounts( $this->sales );
		$id       = $accounts->open( absint( $request['lead_id'] ), (string) $request['name'] );
		return is_wp_error( $id ) ? $id : rest_ensure_response( $accounts->detail( $id ) );
	}

	/** Change the owner, next step or people, or join, separate or keep two accounts apart. */
	public function save_account( WP_REST_Request $request ) {
		$accounts = new Accounts( $this->sales );
		$id       = absint( $request['id'] );
		$data     = (array) $request->get_json_params();
		if ( isset( $data['join'] ) ) {
			$id = $accounts->join( absint( $data['join'] ), $id );
		} elseif ( isset( $data['separate'] ) ) {
			$id = $accounts->separate( absint( $data['separate'] ) );
		} elseif ( isset( $data['apart'] ) ) {
			$accounts->keep_apart( $id, absint( $data['apart'] ) );
		} elseif ( isset( $data['contact'] ) || isset( $data['remove_contact'] ) ) {
			$members = $accounts->members( $id );
			$known   = $accounts->save( $id, array() );
			$saved   = is_wp_error( $known ) ? $known : ( isset( $data['contact'] ) ? ( new Contacts() )->save( $members, (array) $data['contact'] ) : ( new Contacts() )->remove( $members, absint( $data['remove_contact'] ) ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		} else {
			$id = $accounts->save( $id, $data );
		}
		return is_wp_error( $id ) ? $id : rest_ensure_response( $accounts->detail( $id ) );
	}

	public function prospects( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( ( new Prospects( $this->sales ) )->page( absint( $request['offset'] ) ) );
	}

	public function mark_prospect( WP_REST_Request $request ) {
		$data   = (array) $request->get_json_params();
		$status = (string) ( $data['status'] ?? '' );
		if ( ! in_array( $status, array( 'dismissed', 'back', 'lead', 'blocked' ), true ) ) {
			return new WP_Error( 'ace_prospect_status', __( 'Say whether to add it as a lead, set it aside or put it back.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		$lead = ( new Prospects( $this->sales ) )->mark( (array) ( $data['item'] ?? array() ), $status );
		return is_wp_error( $lead ) ? $lead : rest_ensure_response( array( 'lead_id' => $lead ) );
	}

	/** The choices a source offers, what this site picked, and what has been set aside. */
	public function prospect_settings() {
		$source  = Prospects::source();
		$choices = $source ? call_user_func( $source['choices'] ) : array();
		return is_wp_error( $choices ) ? $choices : rest_ensure_response(
			array(
				'label'     => (string) ( $source['label'] ?? '' ),
				'choices'   => $choices + array( 'types' => array(), 'reasons' => array() ),
				'settings'  => array( 'reasons' => (object) Prospects::settings()['reasons'] ) + Prospects::settings(),
				'set_aside' => ( new Prospects( $this->sales ) )->set_aside(),
			)
		);
	}

	public function save_prospect_settings( WP_REST_Request $request ) {
		Prospects::save_settings( (array) $request->get_json_params() );
		return $this->prospect_settings();
	}

	public function update_lead( WP_REST_Request $request ) {
		global $wpdb;
		$data   = (array) $request->get_json_params();
		$change = array( 'updated_at' => current_time( 'mysql', true ) );
		if ( in_array( $data['status'] ?? '', array( 'new', 'contacted', 'closed' ), true ) ) {
			$change['status']       = $data['status'];
			$change['contacted_at'] = 'new' === $data['status'] ? null : $change['updated_at'];
		}
		if ( in_array( $data['outcome'] ?? '', array( 'won', 'lost' ), true ) ) {
			$change['status']       = 'closed';
			$change['outcome']      = $data['outcome'];
			$change['contacted_at'] = $change['updated_at'];
		} elseif ( isset( $change['status'] ) && 'closed' !== $change['status'] ) {
			$change['outcome'] = null;
		}
		$lead = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE id = %d', absint( $request['id'] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $lead ) {
			return new WP_Error( 'ace_sales_lead_missing', __( 'That lead no longer exists.', 'adaptive-customer-engagement' ), array( 'status' => 404 ) );
		}
		if ( ! empty( $data['do_not_contact'] ) ) {
			$done = Prospects::SOURCE === $lead['source'] ? ( new Prospects( $this->sales ) )->mark( array( 'ref' => $lead['source_ref'], 'name' => $lead['contact_company'] ), 'blocked' ) : new WP_Error( 'ace_sales_lead_block', __( 'Only a suggested business can be marked this way.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$change = array( 'status' => 'closed', 'outcome' => 'lost', 'contacted_at' => $lead['contacted_at'] ?: $change['updated_at'] ) + $change;
			LeadRouter::add_note( (int) $lead['id'], __( 'Closed: they asked not to be contacted. This business will not be suggested again.', 'adaptive-customer-engagement' ), get_current_user_id() );
		}
		if ( Prospects::SOURCE === $lead['source'] && 'closed' === $lead['status'] && 'closed' !== ( $change['status'] ?? 'closed' ) && ( new Prospects( $this->sales ) )->is_blocked( (string) $lead['contact_company'] ) ) {
			return new WP_Error( 'ace_prospect_blocked', __( 'This business asked not to be contacted.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) );
		}
		$verdict = in_array( $data['match'] ?? '', array( 'right', 'wrong' ), true ) ? $data['match'] : '';
		if ( $verdict ) {
			if ( ! ( new \ACE\AdaptiveCustomerEngagement\Enrichment\MatchEvidence() )->judge( $lead, $verdict, sanitize_key( (string) ( $data['match_note'] ?? '' ) ) ) ) {
				return new WP_Error( 'ace_sales_lead_match', __( 'This lead has no company match to mark.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
			}
			// Checked either way, so the lead is no longer held for review.
			$reasons           = json_decode( (string) $lead['reasons'], true ) ?: array();
			$change['reasons'] = wp_json_encode( array_values( array_diff( $reasons, array( LeadRouter::REVIEW ) ) ) );
			if ( 'wrong' === $verdict ) {
				$change['status']       = 'closed';
				$change['contacted_at'] = $lead['contacted_at'] ?: $change['updated_at'];
				LeadRouter::add_note( (int) $lead['id'], sprintf( /* translators: %s: company name */ __( 'Closed: this was not %s.', 'adaptive-customer-engagement' ), $lead['contact_company'] ), get_current_user_id() );
			}
		}
		if ( array_key_exists( 'person_id', $data ) ) {
			if ( absint( $data['person_id'] ) && ! isset( $this->sales->people()[ absint( $data['person_id'] ) ] ) ) {
				return new WP_Error( 'ace_sales_lead_person', __( 'That salesperson no longer exists.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
			}
			$change['person_id']    = absint( $data['person_id'] ) ?: null;
			$change['route_reason'] = 'reassigned';
		}
		$wpdb->update( Schema::table_name( 'sales_leads' ), $change, array( 'id' => absint( $request['id'] ) ) );
		if ( '' !== trim( (string) ( $data['note'] ?? '' ) ) ) {
			LeadRouter::add_note( absint( $request['id'] ), (string) $data['note'], get_current_user_id() );
		}
		LeadRouter::updated( absint( $request['id'] ) );
		return $this->leads( new WP_REST_Request( 'GET' ) );
	}

	/* The open API: the same data in a stable shape for other systems. See docs/API.md. */

	public function api_leads( WP_REST_Request $request ): WP_REST_Response {
		$per    = min( 100, max( 1, absint( $request['per_page'] ) ?: 50 ) );
		$page   = max( 1, absint( $request['page'] ) );
		$people = $this->sales->people();
		$rows   = $this->lead_rows( $request, $per + 1, ( $page - 1 ) * $per );
		$more   = count( $rows ) > $per;
		return rest_ensure_response(
			array(
				'leads'     => array_map(
					static function ( $row ) use ( $people ) {
						return LeadRouter::shape( $row, $people );
					},
					array_slice( $rows, 0, $per )
				),
				'page'      => $page,
				'per_page'  => $per,
				'next_page' => $more ? $page + 1 : null,
			)
		);
	}

	/** @return array<string,mixed>|WP_Error */
	private function api_shape( int $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? LeadRouter::shape( $row, $this->sales->people() ) : new WP_Error( 'ace_sales_lead_missing', __( 'That lead does not exist.', 'adaptive-customer-engagement' ), array( 'status' => 404 ) );
	}

	public function api_lead( WP_REST_Request $request ) {
		return rest_ensure_response( $this->api_shape( absint( $request['id'] ) ) );
	}

	public function api_update( WP_REST_Request $request ) {
		$done = $this->update_lead( $request );
		return is_wp_error( $done ) ? $done : rest_ensure_response( $this->api_shape( absint( $request['id'] ) ) );
	}

	/** Raise a lead from another system. It is routed and emailed exactly like one from the website. */
	public function api_create( WP_REST_Request $request ) {
		$data    = (array) $request->get_json_params();
		$contact = (array) ( $data['contact'] ?? array() );
		if ( '' === trim( (string) ( $contact['email'] ?? '' ) . ( $contact['phone'] ?? '' ) . ( $contact['company'] ?? '' ) . ( $contact['name'] ?? '' ) ) ) {
			return new WP_Error( 'ace_sales_lead_contact', __( 'Give at least one contact detail: name, company, email or phone.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		$ref = sanitize_text_field( (string) ( $data['source_ref'] ?? '' ) ) ?: wp_generate_uuid4();
		$id  = ( new LeadRouter( $this->sales ) )->raise(
			array(
				'kind'            => $data['kind'] ?? 'hot',
				'source'          => 'api',
				'source_ref'      => $ref,
				'postcode'        => $data['postcode'] ?? '',
				'country'         => $data['country'] ?? 'GB',
				'product_group'   => $data['product_type'] ?? '',
				'brand'           => $data['brand'] ?? '',
				'contact_name'    => $contact['name'] ?? '',
				'contact_email'   => $contact['email'] ?? '',
				'contact_phone'   => $contact['phone'] ?? '',
				'contact_company' => $contact['company'] ?? '',
				'summary'         => $data['summary'] ?? '',
				'reasons'         => array( 'api' ),
				'item_count'      => $data['item_count'] ?? 0,
				'order_total'     => $data['order_total'] ?? 0,
				'existing_client' => ! empty( $data['existing_client'] ),
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'ace_sales_lead_exists', __( 'A lead with that source_ref already exists, or it could not be stored.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) );
		}
		$response = rest_ensure_response( $this->api_shape( $id ) );
		$response->set_status( 201 );
		return $response;
	}

	public function api_salespeople(): WP_REST_Response {
		return rest_ensure_response(
			array_values(
				array_map(
					static function ( $person ) {
						return array( 'id' => (int) $person['id'], 'name' => (string) $person['name'], 'email' => (string) $person['email'], 'phone' => (string) $person['phone'], 'status' => (string) $person['status'], 'away_until' => (string) $person['away_until'] ?: null, 'product_types' => array_values( (array) $person['product_groups'] ), 'brands' => array_values( (array) $person['brands'] ) );
					},
					$this->sales->people()
				)
			)
		);
	}

	public function api_territories(): WP_REST_Response {
		return rest_ensure_response( $this->sales->territories() );
	}

	public function report( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( ( new Report( $this->sales ) )->build( absint( $request['days'] ) ?: 30, '' === (string) $request['person'] ? null : absint( $request['person'] ) ) );
	}

	private function webhook_payload(): array {
		$settings = Webhooks::settings();
		return array( 'url' => $settings['url'], 'secret' => $settings['secret'], 'log' => Webhooks::log() );
	}

	public function save_webhook( WP_REST_Request $request ): WP_REST_Response {
		Webhooks::save( (array) $request->get_json_params() );
		return rest_ensure_response( $this->webhook_payload() );
	}

	public function test_webhook(): WP_REST_Response {
		$now = current_time( 'mysql', true );
		Webhooks::send( 'test', LeadRouter::shape( array( 'id' => 0, 'kind' => 'hot', 'status' => 'new', 'source' => 'test', 'source_ref' => 'test', 'postcode' => 'AB1 2CD', 'product_group' => '', 'brand' => '', 'contact_name' => 'Test Person', 'contact_email' => 'test@example.com', 'contact_phone' => '', 'contact_company' => 'Test Company', 'summary' => 'A test event. No lead was created.', 'reasons' => '[]', 'item_count' => 0, 'order_total' => 0, 'order_id' => 0, 'existing_client' => 0, 'territory_id' => 0, 'created_at' => $now, 'updated_at' => $now ) ) );
		return rest_ensure_response( $this->webhook_payload() );
	}

	public function save_defaults( WP_REST_Request $request ): WP_REST_Response {
		LeadRouter::save_defaults( (array) $request->get_json_params() );
		return rest_ensure_response( $this->payload() );
	}

	/**
	 * Download UK postcode district outlines in batches and keep one trimmed copy in uploads.
	 *
	 * The outlines are an export of Wikipedia's postcode maps (CC BY-SA), so they are fetched on
	 * request and credited on the map, not shipped inside the plugin.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function fetch_outlines() {
		$file  = $this->outline_path();
		$state = get_option( self::OUTLINE_STATE );
		if ( ! is_array( $state ) || empty( $state['pending'] ) && empty( $state['done'] ) ) {
			$index = wp_remote_get( self::OUTLINE_INDEX, array( 'timeout' => 20, 'headers' => array( 'Accept' => 'application/vnd.github+json' ) ) );
			$names = is_wp_error( $index ) ? null : json_decode( (string) wp_remote_retrieve_body( $index ), true );
			if ( ! is_array( $names ) || ! isset( $names[0]['name'] ) ) {
				return new WP_Error( 'ace_sales_outline_index', __( 'The list of postcode outlines could not be fetched. Try again shortly.', 'adaptive-customer-engagement' ), array( 'status' => 502 ) );
			}
			$pending = array();
			foreach ( $names as $entry ) {
				if ( preg_match( '/^([A-Z]{1,2})\.geojson$/', (string) $entry['name'], $match ) ) {
					$pending[] = $match[1];
				}
			}
			$state = array( 'pending' => $pending, 'done' => 0, 'total' => count( $pending ) );
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file . '.part', '' );
		}

		$batch = array_splice( $state['pending'], 0, self::OUTLINE_BATCH );
		$lines = '';
		foreach ( $batch as $area ) {
			$response = wp_remote_get( self::OUTLINE_SOURCE . $area . '.geojson', array( 'timeout' => 20 ) );
			$data     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
			foreach ( (array) ( $data['features'] ?? array() ) as $feature ) {
				$geometry = $feature['geometry'] ?? null;
				$name     = strtoupper( (string) ( $feature['properties']['name'] ?? '' ) );
				if ( ! is_array( $geometry ) || '' === $name ) {
					continue;
				}
				$geometry['coordinates'] = self::trim_coordinates( $geometry['coordinates'] ?? array() );
				$lines                  .= wp_json_encode(
					array(
						'type'       => 'Feature',
						'properties' => array( 'district' => $name, 'area' => $area ),
						'geometry'   => $geometry,
					)
				) . "\n";
			}
			++$state['done'];
		}
		file_put_contents( $file . '.part', $lines, FILE_APPEND );

		if ( ! $state['pending'] ) {
			$features = array_filter( explode( "\n", (string) file_get_contents( $file . '.part' ) ) );
			file_put_contents( $file, '{"type":"FeatureCollection","features":[' . implode( ',', $features ) . ']}' );
			unlink( $file . '.part' );
			delete_option( self::OUTLINE_STATE );
			return rest_ensure_response( array( 'complete' => true, 'done' => $state['done'], 'total' => $state['total'], 'outlines' => $this->outline_url() ) );
		}

		update_option( self::OUTLINE_STATE, $state, false );
		return rest_ensure_response( array( 'complete' => false, 'done' => $state['done'], 'total' => $state['total'] ) );
	}

	/** Round to four decimal places (about ten metres) and drop any height value. */
	private static function trim_coordinates( $coordinates ) {
		if ( is_array( $coordinates ) && isset( $coordinates[0] ) && is_numeric( $coordinates[0] ) ) {
			return array( round( (float) $coordinates[0], 4 ), round( (float) ( $coordinates[1] ?? 0 ), 4 ) );
		}
		return is_array( $coordinates ) ? array_map( array( self::class, 'trim_coordinates' ), $coordinates ) : array();
	}

	private function outline_path(): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . 'ace-engagement/geo/uk-postcode-districts.geojson';
	}

	private function outline_url(): string {
		$path = $this->outline_path();
		return file_exists( $path ) ? trailingslashit( wp_upload_dir()['baseurl'] ) . 'ace-engagement/geo/uk-postcode-districts.geojson?v=' . filemtime( $path ) : '';
	}

	/** Brand names already on the shop's products, offered as a starting list. */
	private function shop_brands(): array {
		foreach ( array( 'product_brand', 'pa_brand' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				$names = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'names', 'number' => 100 ) );
				if ( is_array( $names ) && $names ) {
					return array_values( $names );
				}
			}
		}
		return array();
	}

	private function payload(): array {
		$users = array();
		foreach ( get_users( array( 'fields' => array( 'ID', 'display_name', 'user_email' ), 'number' => 200, 'orderby' => 'display_name', 'capability__in' => array( 'edit_posts', 'manage_woocommerce', Capabilities::VIEW ) ) ) as $user ) {
			$users[] = array( 'id' => (int) $user->ID, 'name' => $user->display_name, 'email' => $user->user_email );
		}
		return array(
			'people'         => array_values( $this->sales->people() ),
			'territories'    => $this->sales->territories(),
			'product_groups' => SalesRepository::product_groups(),
			'brands'         => SalesRepository::brands(),
			'catalogue'      => SalesRepository::catalogue(),
			'shop_brands'    => $this->shop_brands(),
			'users'          => $users,
			'has_zones'      => class_exists( '\WC_Shipping_Zones' ),
			'outlines'       => $this->outline_url(),
			'lead_defaults'  => LeadRouter::defaults(),
			'webhook'        => $this->webhook_payload(),
			'prospects'      => null !== Prospects::source(),
		);
	}
}
