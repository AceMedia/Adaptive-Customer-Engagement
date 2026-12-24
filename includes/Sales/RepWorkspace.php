<?php
/**
 * The salesperson's own screen: their leads, and what else is happening in the areas they cover.
 *
 * A salesperson is any user linked to a salesperson record on this site. They get this one
 * screen and nothing else from the plugin; managers keep the full Sales Territories screen.
 * Everything is worked out on the server from the linked record, so a salesperson cannot ask
 * for somebody else's leads.
 *
 * @package AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class RepWorkspace {
	public const ROLE = 'ace_salesperson';
	public const SLUG = 'ace-my-leads';

	private SalesRepository $sales;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?? new SalesRepository();
	}

	public function register(): void {
		add_action( 'admin_init', array( self::class, 'add_role' ) );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_ace_rep_lead', array( $this, 'handle_lead' ) );
		add_action( 'admin_post_ace_rep_status', array( $this, 'handle_status' ) );
	}

	/**
	 * A role for salespeople who need nothing else in the dashboard. `view_admin_dashboard` is
	 * what lets WooCommerce allow a non-staff user into wp-admin.
	 */
	public static function add_role(): void {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, __( 'Salesperson', 'adaptive-customer-engagement' ), array( 'read' => true, 'view_admin_dashboard' => true ) );
		}
	}

	/**
	 * The salesperson record linked to a user on this site.
	 *
	 * @return array<string, mixed>|null
	 */
	public function person_for_user( int $user_id ): ?array {
		foreach ( $user_id ? $this->sales->people() : array() as $person ) {
			if ( (int) ( $person['user_id'] ?? 0 ) === $user_id ) {
				return $person;
			}
		}
		return null;
	}

	/**
	 * The territories a person is on, each with the product types they cover there
	 * (an empty list means every product).
	 *
	 * @param array<string, mixed> $person Person.
	 * @return array<int, array{territory: array<string, mixed>, groups: array<int, string>}>
	 */
	public function coverage( array $person ): array {
		$mine = array();
		foreach ( $this->sales->territories() as $territory ) {
			foreach ( (array) $territory['assignments'] as $assignment ) {
				if ( (int) ( $assignment['person_id'] ?? 0 ) !== (int) $person['id'] ) {
					continue;
				}
				$groups = array_filter( (array) ( $assignment['product_groups'] ?? array() ) ) ?: array_filter( (array) ( $person['product_groups'] ?? array() ) );
				$id     = (int) $territory['id'];
				$mine[ $id ] = array(
					'territory' => $territory,
					'groups'    => isset( $mine[ $id ] ) && ( ! $mine[ $id ]['groups'] || ! $groups ) ? array() : array_values( array_unique( array_merge( $mine[ $id ]['groups'] ?? array(), $groups ) ) ),
				);
			}
		}
		return $mine;
	}

	public function menu(): void {
		if ( ! $this->person_for_user( get_current_user_id() ) ) {
			return;
		}
		$hook = add_menu_page( __( 'My leads', 'adaptive-customer-engagement' ), __( 'My leads', 'adaptive-customer-engagement' ), 'read', self::SLUG, array( $this, 'render' ), 'dashicons-businessperson', 3 );
		add_action( 'admin_enqueue_scripts', function ( string $current ) use ( $hook ): void {
			if ( $current === $hook ) {
				$this->enqueue_map();
			}
		} );
	}

	/**
	 * Load the map for the logged-in salesperson, with only what they are allowed to see: their
	 * territories, colleagues' names on those territories, their own open leads in full and other
	 * leads in their areas by company name alone.
	 */
	private function enqueue_map(): void {
		global $wpdb;
		$person  = $this->person_for_user( get_current_user_id() );
		$file    = trailingslashit( wp_upload_dir()['basedir'] ) . 'ace-engagement/geo/uk-postcode-districts.geojson';
		$asset   = ACE_ADAPTIVE_CUSTOMER_ENGAGEMENT_PLUGIN_DIR . 'assets/build/rep.asset.php';
		if ( ! $person || ! file_exists( $file ) || ! file_exists( $asset ) ) {
			return;
		}
		$coverage = $this->coverage( $person );
		$groups   = SalesRepository::product_groups();
		// The map is told about this person alone, so it colours only what they cover, in one colour,
		// and for the product types they sell. Colleagues' cover is not drawn.
		$names = array( array( 'id' => (int) $person['id'], 'name' => $person['name'], 'product_groups' => array_values( (array) $person['product_groups'] ) ) );
		$sells = array();
		foreach ( $coverage as $entry ) {
			if ( ! $entry['groups'] ) {
				$sells = array_keys( $groups );
				break;
			}
			$sells = array_merge( $sells, $entry['groups'] );
		}
		$own_groups = array_intersect_key( $groups, array_flip( $sells ) );
		$leads = array();
		$mine  = $wpdb->get_results( $wpdb->prepare( 'SELECT kind, postcode, product_group, contact_company, contact_name FROM ' . Schema::table_name( 'sales_leads' ) . " WHERE person_id = %d AND status <> 'closed' ORDER BY created_at DESC LIMIT 200", (int) $person['id'] ), ARRAY_A ) ?: array();
		foreach ( $mine as $row ) {
			$leads[] = array( 'kind' => $row['kind'], 'postcode' => (string) $row['postcode'], 'title' => $row['contact_company'] ?: $row['contact_name'] ?: __( 'Unknown', 'adaptive-customer-engagement' ), 'sub' => trim( ( $groups[ $row['product_group'] ] ?? '' ) . ' · ' . __( 'yours', 'adaptive-customer-engagement' ), ' ·' ) );
		}
		foreach ( $this->area_leads( $person, $coverage ) as $row ) {
			if ( 'closed' !== $row['status'] ) {
				$leads[] = array( 'kind' => $row['kind'], 'postcode' => (string) $row['postcode'], 'title' => $row['contact_company'] ?: __( 'Not given', 'adaptive-customer-engagement' ), 'sub' => trim( ( $groups[ $row['product_group'] ] ?? '' ) . ' · ' . ( $this->sales->people()[ (int) $row['person_id'] ]['name'] ?? __( 'No one yet', 'adaptive-customer-engagement' ) ), ' ·' ) );
			}
		}
		$meta = require $asset;
		$base = ACE_ADAPTIVE_CUSTOMER_ENGAGEMENT_PLUGIN_URL . 'assets/build/';
		wp_enqueue_script( 'ace-rep-map', $base . 'rep.js', $meta['dependencies'], $meta['version'], true );
		foreach ( array( 'rep.css', 'style-admin.css' ) as $sheet ) {
			if ( file_exists( ACE_ADAPTIVE_CUSTOMER_ENGAGEMENT_PLUGIN_DIR . 'assets/build/' . $sheet ) ) {
				wp_enqueue_style( 'ace-' . sanitize_title( $sheet ), $base . $sheet, array( 'wp-components' ), $meta['version'] );
			}
		}
		wp_add_inline_script(
			'ace-rep-map',
			'window.ACERepMap = ' . wp_json_encode(
				array(
					'outlines'    => trailingslashit( wp_upload_dir()['baseurl'] ) . 'ace-engagement/geo/uk-postcode-districts.geojson?v=' . filemtime( $file ),
					'territories' => array_values( wp_list_pluck( $coverage, 'territory' ) ),
					'people'      => $names,
					'groups'      => $own_groups,
					'leads'       => $leads,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Leads in the person's areas that belong to someone else or to nobody, limited to the
	 * product types the person covers there.
	 *
	 * @param array<string, mixed> $person   Person.
	 * @param array<int, mixed>    $coverage From coverage().
	 * @return array<int, array<string, mixed>>
	 */
	public function area_leads( array $person, array $coverage ): array {
		global $wpdb;
		if ( ! $coverage ) {
			return array();
		}
		$ids  = implode( ',', array_map( 'absint', array_keys( $coverage ) ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, kind, source, status, person_id, territory_id, postcode, product_group, brand, contact_company, item_count, order_total, created_at FROM ' . Schema::table_name( 'sales_leads' ) . " WHERE territory_id IN ($ids) AND ( person_id IS NULL OR person_id <> %d ) AND created_at >= %s ORDER BY created_at DESC LIMIT 100", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $person['id'],
				gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS )
			),
			ARRAY_A
		) ?: array();
		return array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $coverage ): bool {
					$groups = $coverage[ (int) $row['territory_id'] ]['groups'];
					return ! $groups || '' === (string) $row['product_group'] || in_array( $row['product_group'], $groups, true );
				}
			)
		);
	}

	/**
	 * Recent shop orders delivered or billed into the person's areas, whoever dealt with them.
	 *
	 * @param array<int, mixed> $coverage From coverage().
	 * @return array<int, array<string, mixed>>
	 */
	public function area_orders( array $coverage, array $person = array() ): array {
		if ( ! $coverage || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$found = array();
		$orders = wc_get_orders( array( 'limit' => 150, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order', 'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ), 'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ) ) );
		foreach ( $orders as $order ) {
			$postcode = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
			$group    = LeadRouter::group_for_order( $order );
			$brand    = LeadRouter::brand_for_order( $order );
			$brands   = array_filter( (array) ( $person['brands'] ?? array() ) );
			if ( $brands && '' !== $brand && ! in_array( $brand, $brands, true ) ) {
				continue;
			}
			foreach ( $coverage as $entry ) {
				// Like leads: an order for a product type this person does not sell there is not theirs to see.
				if ( $entry['groups'] && '' !== $group && ! in_array( $group, $entry['groups'], true ) ) {
					continue;
				}
				foreach ( (array) $entry['territory']['prefixes'] as $prefix ) {
					if ( TerritoryResolver::match_score( (string) $prefix, TerritoryResolver::outward( (string) $postcode ) ) > 0 ) {
						$found[] = array(
							'number'   => $order->get_order_number(),
							'date'     => $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '',
							'company'  => $order->get_billing_company() ?: __( '(no company given)', 'adaptive-customer-engagement' ),
							'postcode' => TerritoryResolver::outward( (string) $postcode ),
							'area'     => $entry['territory']['name'],
							'items'    => $order->get_item_count(),
							'total'    => (float) $order->get_total(),
						);
						continue 3;
					}
				}
			}
		}
		return array_slice( $found, 0, 40 );
	}

	public function handle_lead(): void {
		global $wpdb;
		$id     = absint( $_POST['lead'] ?? 0 );
		$status = sanitize_key( $_POST['status'] ?? '' );
		check_admin_referer( 'ace_rep_lead_' . $id );
		$person = $this->person_for_user( get_current_user_id() );
		$table  = Schema::table_name( 'sales_leads' );
		// Checking the owner here is what stops anyone changing a lead that is not theirs.
		if ( $person && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d AND person_id = %d", $id, (int) $person['id'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$now     = current_time( 'mysql', true );
			$outcome = in_array( $status, array( 'won', 'lost' ), true ) ? $status : null;
			$status  = $outcome ? 'closed' : $status;
			if ( in_array( $status, array( 'new', 'contacted', 'closed' ), true ) ) {
				$wpdb->update( $table, array( 'status' => $status, 'outcome' => $outcome, 'contacted_at' => 'new' === $status ? null : $now, 'updated_at' => $now ), array( 'id' => $id ) );
			}
			LeadRouter::add_note( $id, wp_unslash( (string) ( $_POST['note'] ?? '' ) ), get_current_user_id() );
			LeadRouter::updated( $id );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	public function handle_status(): void {
		check_admin_referer( 'ace_rep_status' );
		$person = $this->person_for_user( get_current_user_id() );
		if ( $person ) {
			$away  = 'away' === sanitize_key( $_POST['status'] ?? '' );
			$until = sanitize_text_field( wp_unslash( $_POST['away_until'] ?? '' ) );
			$from  = sanitize_text_field( wp_unslash( $_POST['away_from'] ?? '' ) );
			if ( $from > $until ) {
				list( $from, $until ) = array( $until, $from );
			}
			$this->sales->save_person( array_merge( $person, array( 'status' => $away ? 'away' : 'available', 'away_until' => $away ? $until : '', 'settings' => array( 'away_from' => $away ? $from : '' ) + (array) $person['settings'] ) ), (int) $person['id'] );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	public function render(): void {
		global $wpdb;
		$person = $this->person_for_user( get_current_user_id() );
		if ( ! $person ) {
			wp_die( esc_html__( 'Your login is not linked to a salesperson on this site.', 'adaptive-customer-engagement' ) );
		}
		$coverage = $this->coverage( $person );
		$groups   = SalesRepository::product_groups();
		$brands   = SalesRepository::brands();
		$people   = $this->sales->people();
		$mine     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . " WHERE person_id = %d AND status <> 'closed' ORDER BY status = 'new' DESC, kind = 'hot' DESC, created_at DESC LIMIT 100", (int) $person['id'] ), ARRAY_A ) ?: array();
		$when     = static function ( string $utc ): string {
			return get_date_from_gmt( $utc, get_option( 'date_format' ) . ' H:i' );
		};
		$label    = static function ( array $row ) use ( $groups, $brands ): string {
			return implode( ' · ', array_filter( array( $row['postcode'] ?? '', $groups[ $row['product_group'] ?? '' ] ?? '', $brands[ $row['brand'] ?? '' ] ?? '' ) ) );
		};
		$today    = current_time( 'Y-m-d' );
		$from     = (string) ( $person['settings']['away_from'] ?? '' );
		// Finished time off is over, whatever the record still says.
		$away     = 'away' === $person['status'] && ( ! $person['away_until'] || $person['away_until'] >= $today );
		$later    = $away && $from > $today;
		$day      = static function ( string $date ): string { return mysql2date( get_option( 'date_format' ), $date ); };
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only narrows the person's own list.
		$find     = sanitize_text_field( wp_unslash( $_GET['find'] ?? '' ) );
		$show     = sanitize_key( $_GET['show'] ?? '' );
		// phpcs:enable
		$open     = count( $mine );
		$mine     = array_values( array_filter( $mine, static function ( array $row ) use ( $find, $show, $groups, $brands ): bool {
			$text = implode( ' ', array( $row['contact_company'], $row['contact_name'], $row['contact_email'], $row['contact_phone'], $row['postcode'], $groups[ (string) $row['product_group'] ] ?? '', $brands[ (string) $row['brand'] ] ?? '' ) );
			return ( '' === $find || false !== stripos( $text, $find ) ) && ( ! in_array( $show, array( 'new', 'contacted' ), true ) || $row['status'] === $show ) && ( ! in_array( $show, array( 'hot', 'warm' ), true ) || $row['kind'] === $show );
		} ) );
		// Only ever matched against this person's own leads below.
		$history_for = absint( $_GET['history'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$accounts    = ( new Accounts( $this->sales ) )->owned_by( (int) $person['id'] );
		?>
		<div class="wrap ace-rep">
			<h1><?php echo esc_html( sprintf( /* translators: %s: salesperson's name */ __( 'Leads for %s', 'adaptive-customer-engagement' ), $person['name'] ) ); ?></h1>

			<div id="ace-rep-map" style="margin:12px 0 4px"></div>

			<h2><?php esc_html_e( 'Your areas', 'adaptive-customer-engagement' ); ?></h2>
			<?php if ( ! $coverage ) : ?>
				<p><?php esc_html_e( 'You have not been given any areas yet.', 'adaptive-customer-engagement' ); ?></p>
			<?php else : ?>
				<ul style="list-style:disc;margin-left:1.5em">
				<?php foreach ( $coverage as $entry ) : ?>
					<li><strong><?php echo esc_html( $entry['territory']['name'] ); ?></strong>:
						<?php echo esc_html( $entry['groups'] ? implode( ', ', array_map( static function ( $slug ) use ( $groups ) { return $groups[ $slug ] ?? $slug; }, $entry['groups'] ) ) : __( 'all products', 'adaptive-customer-engagement' ) ); ?>
						<span class="description">(<?php echo esc_html( implode( ', ', (array) $entry['territory']['prefixes'] ) ); ?>)</span></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:1em 0">
				<input type="hidden" name="action" value="ace_rep_status" />
				<?php wp_nonce_field( 'ace_rep_status' ); ?>
				<?php if ( $later ) : ?>
					<p><strong><?php echo esc_html( sprintf( /* translators: 1: first day away, 2: last day away */ __( 'You are away from %1$s to %2$s. New leads go to your cover then.', 'adaptive-customer-engagement' ), $day( $from ), $day( $person['away_until'] ) ) ); ?></strong>
					<button class="button" name="status" value="available"><?php esc_html_e( 'Cancel', 'adaptive-customer-engagement' ); ?></button></p>
				<?php elseif ( $away ) : ?>
					<p><strong><?php echo esc_html( $person['away_until'] ? sprintf( /* translators: %s: date */ __( 'You are marked as away until %s. New leads go to your cover.', 'adaptive-customer-engagement' ), $day( $person['away_until'] ) ) : __( 'You are marked as away. New leads go to your cover.', 'adaptive-customer-engagement' ) ); ?></strong>
					<button class="button" name="status" value="available"><?php esc_html_e( 'I am back', 'adaptive-customer-engagement' ); ?></button></p>
				<?php else : ?>
					<p><label><?php esc_html_e( 'Going away? First day', 'adaptive-customer-engagement' ); ?> <input type="date" name="away_from" required min="<?php echo esc_attr( $today ); ?>" value="<?php echo esc_attr( $today ); ?>" /></label>
					<label><?php esc_html_e( 'Last day', 'adaptive-customer-engagement' ); ?> <input type="date" name="away_until" required min="<?php echo esc_attr( $today ); ?>" /></label>
					<button class="button" name="status" value="away"><?php esc_html_e( 'Mark me as away', 'adaptive-customer-engagement' ); ?></button></p>
				<?php endif; ?>
			</form>

			<?php $figures = ( new Report( $this->sales ) )->build( 30, (int) $person['id'] )['total']; ?>
			<p class="ace-rep-figures">
				<span><?php esc_html_e( 'Your last 30 days:', 'adaptive-customer-engagement' ); ?></span>
				<span><strong><?php echo (int) $figures['leads']; ?></strong> <?php echo esc_html( _n( 'lead', 'leads', (int) $figures['leads'], 'adaptive-customer-engagement' ) ); ?></span>
				<span><strong><?php echo (int) $figures['won']; ?></strong> <?php esc_html_e( 'won', 'adaptive-customer-engagement' ); ?></span>
				<span><strong><?php echo (int) $figures['lost']; ?></strong> <?php esc_html_e( 'lost', 'adaptive-customer-engagement' ); ?></span>
				<span><strong><?php echo (int) $figures['waiting']; ?></strong> <?php esc_html_e( 'waiting', 'adaptive-customer-engagement' ); ?></span>
				<?php if ( null !== $figures['reply_hours'] ) : ?><span><strong><?php echo esc_html( $figures['reply_hours'] ); ?></strong> <?php esc_html_e( 'hours to reply, on average', 'adaptive-customer-engagement' ); ?></span><?php endif; ?>
			</p>

			<h2><?php echo esc_html( sprintf( /* translators: %d: number of leads */ __( 'Your open leads (%d)', 'adaptive-customer-engagement' ), $open ) ); ?></h2>
			<?php if ( $open ) : ?>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="ace-rep-find" style="margin:0 0 12px">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
					<label><span class="screen-reader-text"><?php esc_html_e( 'Search your leads', 'adaptive-customer-engagement' ); ?></span><input type="search" name="find" value="<?php echo esc_attr( $find ); ?>" placeholder="<?php esc_attr_e( 'Company, name, postcode or product', 'adaptive-customer-engagement' ); ?>" /></label>
					<label><span class="screen-reader-text"><?php esc_html_e( 'Show', 'adaptive-customer-engagement' ); ?></span><select name="show">
						<?php foreach ( array( '' => __( 'All open', 'adaptive-customer-engagement' ), 'new' => __( 'Waiting for a reply', 'adaptive-customer-engagement' ), 'contacted' => __( 'Contacted', 'adaptive-customer-engagement' ), 'hot' => __( 'Hot', 'adaptive-customer-engagement' ), 'warm' => __( 'Warm', 'adaptive-customer-engagement' ) ) as $value => $name ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $show, $value ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select></label>
					<button class="button"><?php esc_html_e( 'Search', 'adaptive-customer-engagement' ); ?></button>
					<?php if ( '' !== $find || '' !== $show ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'Clear', 'adaptive-customer-engagement' ); ?></a><?php endif; ?>
				</form>
			<?php endif; ?>
			<?php if ( ! $mine ) : ?>
				<p><?php $open ? esc_html_e( 'None of your open leads match.', 'adaptive-customer-engagement' ) : esc_html_e( 'Nothing waiting for you.', 'adaptive-customer-engagement' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Received', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Who', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'About', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Details', 'adaptive-customer-engagement' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $mine as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $when( $row['created_at'] ) ); ?><br /><strong><?php echo esc_html( 'hot' === $row['kind'] ? __( 'Hot', 'adaptive-customer-engagement' ) : __( 'Warm', 'adaptive-customer-engagement' ) ); ?></strong><?php echo 'new' === $row['status'] && ! empty( $row['reminded_at'] ) ? ' · <strong style="color:#d63638">' . esc_html__( 'overdue', 'adaptive-customer-engagement' ) . '</strong>' : ''; ?><?php echo 'contacted' === $row['status'] ? ' · ' . esc_html__( 'contacted', 'adaptive-customer-engagement' ) : ''; ?></td>
							<td><strong><?php echo esc_html( $row['contact_company'] ?: $row['contact_name'] ?: __( 'Unknown', 'adaptive-customer-engagement' ) ); ?></strong><br /><?php echo esc_html( $row['contact_name'] ); ?>
								<?php if ( $row['contact_email'] ) : ?><br /><a href="mailto:<?php echo esc_attr( $row['contact_email'] ); ?>"><?php echo esc_html( $row['contact_email'] ); ?></a><?php endif; ?>
								<?php if ( $row['contact_phone'] ) : ?><br /><a href="tel:<?php echo esc_attr( $row['contact_phone'] ); ?>"><?php echo esc_html( $row['contact_phone'] ); ?></a><?php endif; ?></td>
							<td><?php echo esc_html( $label( $row ) ); ?><?php echo $row['item_count'] ? '<br />' . esc_html( sprintf( /* translators: 1: item count, 2: total */ __( '%1$d items, £%2$s', 'adaptive-customer-engagement' ), $row['item_count'], number_format_i18n( (float) $row['order_total'], 2 ) ) ) : ''; ?></td>
							<td><?php echo esc_html( wp_trim_words( (string) $row['summary'], 40 ) ); ?>
								<?php foreach ( LeadRouter::notes( $row ) as $note ) : ?>
									<br /><em><?php echo esc_html( $when( $note['at'] ) . ( $note['by'] ? ', ' . $note['by'] : '' ) ); ?>:</em> <?php echo esc_html( $note['text'] ); ?>
								<?php endforeach; ?>
								<?php if ( $history_for === (int) $row['id'] ) : ?>
									<ul id="ace-rep-history" style="list-style:disc;margin:8px 0 0 1.5em">
									<?php foreach ( ( new Timeline() )->for_lead( $row ) as $entry ) : ?>
										<li><strong><?php echo esc_html( $entry['title'] ); ?></strong>, <?php echo esc_html( $when( $entry['at'] ) ); ?><?php echo $entry['detail'] ? '<br />' . esc_html( implode( ' · ', $entry['detail'] ) ) : ''; ?></li>
									<?php endforeach; ?>
									</ul>
								<?php else : ?>
									<br /><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&history=' . (int) $row['id'] . '#ace-rep-history' ) ); ?>"><?php esc_html_e( 'What they did', 'adaptive-customer-engagement' ); ?></a>
								<?php endif; ?></td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="ace_rep_lead" /><input type="hidden" name="lead" value="<?php echo (int) $row['id']; ?>" />
									<?php wp_nonce_field( 'ace_rep_lead_' . (int) $row['id'] ); ?>
									<?php if ( 'new' === $row['status'] ) : ?><button class="button button-primary" name="status" value="contacted"><?php esc_html_e( 'Mark contacted', 'adaptive-customer-engagement' ); ?></button><?php endif; ?>
									<button class="button" name="status" value="won"><?php esc_html_e( 'Won', 'adaptive-customer-engagement' ); ?></button>
									<button class="button" name="status" value="lost"><?php esc_html_e( 'Lost', 'adaptive-customer-engagement' ); ?></button>
									<p><textarea name="note" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Add a note', 'adaptive-customer-engagement' ); ?>"></textarea>
									<button class="button" name="status" value="note"><?php esc_html_e( 'Save note', 'adaptive-customer-engagement' ); ?></button></p>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( $accounts ) : ?>
				<h2><?php esc_html_e( 'Your companies', 'adaptive-customer-engagement' ); ?></h2>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Company', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Next step', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'By', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Open leads', 'adaptive-customer-engagement' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $accounts as $account ) : ?>
						<tr><td><strong><?php echo esc_html( $account['name'] ); ?></strong></td><td><?php echo esc_html( $account['next_step'] ); ?></td><td><?php echo esc_html( $account['next_on'] ? mysql2date( get_option( 'date_format' ), $account['next_on'] ) . ( $account['next_on'] < current_time( 'Y-m-d' ) ? ' (' . __( 'overdue', 'adaptive-customer-engagement' ) . ')' : '' ) : '' ); ?></td><td><?php echo (int) $account['open_leads']; ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php $others = $this->area_leads( $person, $coverage ); ?>
			<h2><?php esc_html_e( 'Other leads in your areas', 'adaptive-customer-engagement' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Leads from the last 90 days in the areas and products you cover that went to someone else or have no owner yet. Shown so nothing is missed; contact details stay with the owner.', 'adaptive-customer-engagement' ); ?></p>
			<?php if ( ! $others ) : ?>
				<p><?php esc_html_e( 'None.', 'adaptive-customer-engagement' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Received', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Company', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'About', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'With', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Status', 'adaptive-customer-engagement' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $others as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $when( $row['created_at'] ) ); ?></td>
							<td><?php echo esc_html( $row['contact_company'] ?: __( 'Not given', 'adaptive-customer-engagement' ) ); ?></td>
							<td><?php echo esc_html( $label( $row ) ); ?><?php echo $row['item_count'] ? ' · ' . esc_html( sprintf( /* translators: 1: item count, 2: total */ __( '%1$d items, £%2$s', 'adaptive-customer-engagement' ), $row['item_count'], number_format_i18n( (float) $row['order_total'], 2 ) ) ) : ''; ?></td>
							<td><?php echo esc_html( $people[ (int) $row['person_id'] ]['name'] ?? __( 'No one yet', 'adaptive-customer-engagement' ) ); ?></td>
							<td><?php echo esc_html( array( 'new' => __( 'New', 'adaptive-customer-engagement' ), 'contacted' => __( 'Contacted', 'adaptive-customer-engagement' ), 'closed' => __( 'Closed', 'adaptive-customer-engagement' ) )[ $row['status'] ] ?? $row['status'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php $orders = $this->area_orders( $coverage, $person ); ?>
			<?php if ( function_exists( 'wc_get_orders' ) ) : ?>
				<h2><?php esc_html_e( 'Recent website orders in your areas', 'adaptive-customer-engagement' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Orders placed on the website in the last 60 days, whoever dealt with them.', 'adaptive-customer-engagement' ); ?></p>
				<?php if ( ! $orders ) : ?>
					<p><?php esc_html_e( 'None.', 'adaptive-customer-engagement' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Order', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Date', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Company', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Area', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Items', 'adaptive-customer-engagement' ); ?></th><th><?php esc_html_e( 'Total', 'adaptive-customer-engagement' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $orders as $order ) : ?>
							<tr><td>#<?php echo esc_html( $order['number'] ); ?></td><td><?php echo esc_html( $order['date'] ); ?></td><td><?php echo esc_html( $order['company'] ); ?></td><td><?php echo esc_html( $order['area'] . ' (' . $order['postcode'] . ')' ); ?></td><td><?php echo (int) $order['items']; ?></td><td>£<?php echo esc_html( number_format_i18n( $order['total'], 2 ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
