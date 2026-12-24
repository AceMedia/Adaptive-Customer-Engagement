<?php
/**
 * Admin REST routes for salespeople, territories and the postcode outlines behind the map.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\REST;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\LeadRouter;
use ACE\AdaptiveCustomerEngagement\Sales\SalesRepository;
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
			array( '/admin/sales/defaults', 'POST', 'save_defaults' ),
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
				'person'    => $result['person'] ? array( 'id' => $result['person']['id'], 'name' => $result['person']['name'] ) : null,
				'territory' => $result['territory'] ? array( 'id' => $result['territory']['id'], 'name' => $result['territory']['name'] ) : null,
				'tried'     => $result['tried'],
			)
		);
	}

	public function leads( WP_REST_Request $request ): WP_REST_Response {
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
		$values[] = 200;
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . " ORDER BY status = 'new' DESC, kind = 'hot' DESC, created_at DESC LIMIT %d", $values ), ARRAY_A ) ?: array();
		foreach ( $rows as &$row ) {
			$row['reasons']   = json_decode( (string) $row['reasons'], true ) ?: array();
			$row['notes']     = LeadRouter::notes( $row );
			$row['order_url'] = $row['order_id'] ? admin_url( 'post.php?action=edit&post=' . (int) $row['order_id'] ) : '';
		}
		$counts = $wpdb->get_results( "SELECT person_id, COUNT(*) AS leads, SUM(website_introduction) AS introductions, SUM(status = 'new') AS waiting FROM {$table} GROUP BY person_id", ARRAY_A ) ?: array();
		return rest_ensure_response( array( 'leads' => $rows, 'counts' => $counts ) );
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
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE id = %d', absint( $request['id'] ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return new WP_Error( 'ace_sales_lead_missing', __( 'That lead no longer exists.', 'adaptive-customer-engagement' ), array( 'status' => 404 ) );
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
		return $this->leads( new WP_REST_Request( 'GET' ) );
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
		);
	}
}
