<?php
/**
 * Stores salespeople and the territories they cover.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class SalesRepository {
	public const GROUPS_OPTION    = 'ace_sales_product_groups';
	public const CATALOGUE_OPTION = 'ace_sales_catalogue';

	/**
	 * Product groups a salesperson can cover, as slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function product_groups(): array {
		return (array) apply_filters( 'ace_sales_product_groups', wp_list_pluck( self::catalogue()['groups'], 'label', 'slug' ) );
	}

	/**
	 * Brands a salesperson can cover, as slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function brands(): array {
		return (array) apply_filters( 'ace_sales_brands', wp_list_pluck( self::catalogue()['brands'], 'label', 'slug' ) );
	}

	/**
	 * The product types and brands this site routes by, each with the words that identify it in
	 * an enquiry or a product name, plus the brand to assume when nothing else says.
	 *
	 * @return array{groups: array<int, array{slug: string, label: string, keywords: array<int, string>}>, brands: array<int, array{slug: string, label: string, keywords: array<int, string>}>, default_brand: string}
	 */
	public static function catalogue(): array {
		$saved = get_option( self::CATALOGUE_OPTION );
		if ( is_array( $saved ) && ! empty( $saved['groups'] ) ) {
			return array(
				'groups'        => array_values( (array) $saved['groups'] ),
				'brands'        => array_values( (array) ( $saved['brands'] ?? array() ) ),
				'default_brand' => (string) ( $saved['default_brand'] ?? '' ),
			);
		}
		return array(
			'groups'        => array(
				array( 'slug' => 'bins', 'label' => __( 'Bins', 'adaptive-customer-engagement' ), 'keywords' => array( 'bin', 'container', 'lid', 'dumpster', 'litre' ) ),
				array( 'slug' => 'machinery', 'label' => __( 'Machinery', 'adaptive-customer-engagement' ), 'keywords' => array( 'compactor', 'baler', 'machinery', 'machine', 'crusher', 'press' ) ),
			),
			'brands'        => array(),
			'default_brand' => '',
		);
	}

	/**
	 * Save the product types and brands. A row keeps its slug when its label is edited, so
	 * people and territories that point at it are not orphaned.
	 *
	 * @param array<string, mixed> $data groups, brands, default_brand.
	 * @return array<string, mixed>
	 */
	public static function save_catalogue( array $data ): array {
		$clean = static function ( $rows ): array {
			$out = array();
			foreach ( (array) $rows as $row ) {
				$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
				$slug  = sanitize_title( (string) ( $row['slug'] ?? '' ) ) ?: sanitize_title( $label );
				if ( '' === $label || '' === $slug || isset( $out[ $slug ] ) ) {
					continue;
				}
				$words = $row['keywords'] ?? array();
				$words = is_string( $words ) ? explode( ',', $words ) : (array) $words;
				$out[ $slug ] = array(
					'slug'     => $slug,
					'label'    => $label,
					'keywords' => array_values( array_unique( array_filter( array_map( static function ( $word ) { return strtolower( sanitize_text_field( (string) $word ) ); }, $words ) ) ) ),
				);
			}
			return array_values( $out );
		};
		$groups = $clean( $data['groups'] ?? array() );
		if ( ! $groups ) {
			return self::catalogue();
		}
		$brands  = $clean( $data['brands'] ?? array() );
		$default = sanitize_title( (string) ( $data['default_brand'] ?? '' ) );
		( new self() )->forget_removed( wp_list_pluck( $groups, 'slug' ), wp_list_pluck( $brands, 'slug' ) );
		update_option(
			self::CATALOGUE_OPTION,
			array(
				'groups'        => $groups,
				'brands'        => $brands,
				'default_brand' => in_array( $default, wp_list_pluck( $brands, 'slug' ), true ) ? $default : '',
			),
			false
		);
		return self::catalogue();
	}

	/**
	 * All salespeople, keyed by ID.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function people(): array {
		global $wpdb;
		$rows   = $wpdb->get_results( 'SELECT * FROM ' . Schema::table_name( 'sales_people' ) . ' ORDER BY name ASC', ARRAY_A ) ?: array();
		$people = array();
		foreach ( $rows as $row ) {
			$people[ (int) $row['id'] ] = self::hydrate_person( $row );
		}
		return $people;
	}

	/**
	 * All territories with prefixes and assignments decoded.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function territories(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Schema::table_name( 'sales_territories' ) . ' ORDER BY name ASC', ARRAY_A ) ?: array();
		return array_map( array( self::class, 'hydrate_territory' ), $rows );
	}

	/**
	 * Create or update a salesperson.
	 *
	 * @param array<string, mixed> $data Fields.
	 * @param int                  $id   Existing ID, or 0 to create.
	 * @return int Row ID, or 0 on failure.
	 */
	public function save_person( array $data, int $id = 0 ): int {
		global $wpdb;
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return 0;
		}
		$status = in_array( $data['status'] ?? '', array( 'available', 'away', 'off' ), true ) ? $data['status'] : 'available';
		$until  = (string) ( $data['away_until'] ?? '' );
		$groups = array_values( array_intersect( array_map( 'sanitize_title', (array) ( $data['product_groups'] ?? array() ) ), array_keys( self::product_groups() ) ) );
		$row    = array(
			'user_id'        => absint( $data['user_id'] ?? 0 ) ?: null,
			'name'           => $name,
			'email'          => sanitize_email( (string) ( $data['email'] ?? '' ) ) ?: null,
			'phone'          => sanitize_text_field( (string) ( $data['phone'] ?? '' ) ) ?: null,
			'product_groups' => wp_json_encode( $groups ),
			'brands'         => wp_json_encode( array_values( array_intersect( array_map( 'sanitize_title', (array) ( $data['brands'] ?? array() ) ), array_keys( self::brands() ) ) ) ),
			'status'         => $status,
			'away_until'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ? $until : null,
			'settings'       => wp_json_encode( self::clean_settings( (array) ( $data['settings'] ?? array() ) ) ),
			'updated_at'     => current_time( 'mysql', true ),
		);
		return $this->write( 'sales_people', $row, $id );
	}

	/**
	 * Create or update a territory.
	 *
	 * @param array<string, mixed> $data Fields.
	 * @param int                  $id   Existing ID, or 0 to create.
	 * @return int Row ID, or 0 on failure.
	 */
	public function save_territory( array $data, int $id = 0 ): int {
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return 0;
		}
		$prefixes = $data['prefixes'] ?? array();
		if ( is_string( $prefixes ) ) {
			$prefixes = preg_split( '/[\s,;]+/', $prefixes );
		}
		$prefixes    = array_values( array_unique( array_filter( array_map( array( TerritoryResolver::class, 'normalise_prefix' ), array_map( 'strval', (array) $prefixes ) ) ) ) );
		$group_slugs = array_keys( self::product_groups() );
		$brand_slugs = array_keys( self::brands() );
		$assignments = array();
		foreach ( (array) ( $data['assignments'] ?? array() ) as $assignment ) {
			$person_id = absint( $assignment['person_id'] ?? 0 );
			if ( $person_id ) {
				$assignments[] = array(
					'person_id'      => $person_id,
					'product_groups' => array_values( array_intersect( array_map( 'sanitize_title', (array) ( $assignment['product_groups'] ?? array() ) ), $group_slugs ) ),
					'brands'         => array_values( array_intersect( array_map( 'sanitize_title', (array) ( $assignment['brands'] ?? array() ) ), $brand_slugs ) ),
				);
			}
		}
		$geometry = $data['geometry'] ?? null;
		$row      = array(
			'name'         => $name,
			'country_code' => strtoupper( substr( sanitize_key( (string) ( $data['country_code'] ?? 'GB' ) ), 0, 2 ) ) ?: 'GB',
			'prefixes'     => wp_json_encode( $prefixes ),
			'geometry'     => is_array( $geometry ) && $geometry ? wp_json_encode( $geometry ) : null,
			'assignments'  => wp_json_encode( $assignments ),
			'priority'     => (int) ( $data['priority'] ?? 0 ),
			'enabled'      => isset( $data['enabled'] ) && ! rest_sanitize_boolean( $data['enabled'] ) ? 0 : 1,
			'source'       => sanitize_key( (string) ( $data['source'] ?? 'manual' ) ) ?: 'manual',
			'source_ref'   => isset( $data['source_ref'] ) ? sanitize_text_field( (string) $data['source_ref'] ) : null,
			'updated_at'   => current_time( 'mysql', true ),
		);
		return $this->write( 'sales_territories', $row, $id );
	}

	/**
	 * Take product types and brands that no longer exist off every salesperson and territory.
	 *
	 * Without this, someone left holding only a removed brand would look brand-specific for ever
	 * and never be offered a lead for a brand that does exist.
	 *
	 * @param array<int, string> $groups Product type slugs that remain.
	 * @param array<int, string> $brands Brand slugs that remain.
	 * @return void
	 */
	private function forget_removed( array $groups, array $brands ): void {
		global $wpdb;
		$keep = static function ( $list, array $allowed ): array {
			return array_values( array_intersect( (array) $list, $allowed ) );
		};
		foreach ( $this->people() as $person ) {
			$next = array( 'product_groups' => $keep( $person['product_groups'], $groups ), 'brands' => $keep( $person['brands'], $brands ) );
			if ( $next['product_groups'] !== array_values( (array) $person['product_groups'] ) || $next['brands'] !== array_values( (array) $person['brands'] ) ) {
				$wpdb->update( Schema::table_name( 'sales_people' ), array_map( 'wp_json_encode', $next ), array( 'id' => $person['id'] ) );
			}
		}
		foreach ( $this->territories() as $territory ) {
			$next = array();
			foreach ( (array) $territory['assignments'] as $assignment ) {
				$had = array_filter( (array) ( $assignment['product_groups'] ?? array() ) );
				$now = $keep( $had, $groups );
				if ( $had && ! $now ) {
					continue; // They were on this territory only for a product type that has gone.
				}
				$next[] = array_merge( $assignment, array( 'product_groups' => $now, 'brands' => $keep( $assignment['brands'] ?? array(), $brands ) ) );
			}
			if ( wp_json_encode( $next ) !== wp_json_encode( array_values( (array) $territory['assignments'] ) ) ) {
				$wpdb->update( Schema::table_name( 'sales_territories' ), array( 'assignments' => wp_json_encode( $next ) ), array( 'id' => $territory['id'] ) );
			}
		}
	}

	/**
	 * Delete a salesperson and take them off every territory.
	 *
	 * @param int $id Person ID.
	 * @return void
	 */
	public function delete_person( int $id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table_name( 'sales_people' ), array( 'id' => $id ) );
		foreach ( $this->territories() as $territory ) {
			$kept = array_values(
				array_filter(
					$territory['assignments'],
					static function ( array $assignment ) use ( $id ): bool {
						return (int) $assignment['person_id'] !== $id;
					}
				)
			);
			if ( count( $kept ) !== count( $territory['assignments'] ) ) {
				$wpdb->update( Schema::table_name( 'sales_territories' ), array( 'assignments' => wp_json_encode( $kept ) ), array( 'id' => $territory['id'] ) );
			}
		}
	}

	/**
	 * Delete a territory.
	 *
	 * @param int $id Territory ID.
	 * @return void
	 */
	public function delete_territory( int $id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table_name( 'sales_territories' ), array( 'id' => $id ) );
	}

	/**
	 * Create one unassigned territory per WooCommerce shipping zone that has postcodes.
	 *
	 * Zones already imported are left alone, so hand edits survive a second run.
	 *
	 * @return array{created: int, skipped: int}
	 */
	public function seed_from_shipping_zones(): array {
		$result = array( 'created' => 0, 'skipped' => 0 );
		if ( ! class_exists( '\WC_Shipping_Zones' ) ) {
			return $result;
		}
		$existing = array();
		foreach ( $this->territories() as $territory ) {
			if ( 'shipping_zone' === $territory['source'] ) {
				$existing[ (string) $territory['source_ref'] ] = true;
			}
		}
		foreach ( \WC_Shipping_Zones::get_zones() as $zone ) {
			$prefixes = array();
			$country  = 'GB';
			foreach ( (array) ( $zone['zone_locations'] ?? array() ) as $location ) {
				if ( 'postcode' === $location->type ) {
					$prefixes[] = (string) $location->code;
				} elseif ( 'country' === $location->type ) {
					$country = (string) $location->code;
				}
			}
			$ref = (string) ( $zone['zone_id'] ?? $zone['id'] ?? '' );
			if ( ! $prefixes || isset( $existing[ $ref ] ) ) {
				++$result['skipped'];
				continue;
			}
			$saved = $this->save_territory(
				array(
					'name'         => (string) $zone['zone_name'],
					'country_code' => $country,
					'prefixes'     => $prefixes,
					'source'       => 'shipping_zone',
					'source_ref'   => $ref,
				)
			);
			$result[ $saved ? 'created' : 'skipped' ]++;
		}
		return $result;
	}

	/**
	 * Resolve a postcode and product group against the stored map.
	 *
	 * @param string $postcode Postcode.
	 * @param string $product  Product group slug.
	 * @param string $country  Country code.
	 * @param string $brand    Brand slug.
	 * @return array<string, mixed>
	 */
	public function resolve( string $postcode, string $product = '', string $country = 'GB', string $brand = '' ): array {
		return TerritoryResolver::resolve( $postcode, $product, $this->territories(), $this->people(), $country, current_time( 'Y-m-d' ), $brand );
	}

	/**
	 * Lead settings a salesperson may override. Empty values fall back to the site defaults.
	 *
	 * @param array<string, mixed> $settings Raw settings.
	 * @return array<string, mixed>
	 */
	private static function clean_settings( array $settings ): array {
		$notify = (string) ( $settings['notify'] ?? '' );
		return array(
			'hot_min_items' => absint( $settings['hot_min_items'] ?? 0 ),
			'hot_min_total' => round( max( 0, (float) ( $settings['hot_min_total'] ?? 0 ) ), 2 ),
			'notify'        => in_array( $notify, array( 'immediate', 'digest', 'none' ), true ) ? $notify : '',
		);
	}

	private function write( string $table, array $row, int $id ): int {
		global $wpdb;
		if ( $id ) {
			// An update that matches no row reports success, so check the row is there first.
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table_name( $table ) . ' WHERE id = %d', $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				return 0;
			}
			return false === $wpdb->update( Schema::table_name( $table ), $row, array( 'id' => $id ) ) ? 0 : $id;
		}
		$row['created_at'] = $row['updated_at'];
		return $wpdb->insert( Schema::table_name( $table ), $row ) ? (int) $wpdb->insert_id : 0;
	}

	private static function hydrate_person( array $row ): array {
		$row['id']             = (int) $row['id'];
		$row['user_id']        = (int) $row['user_id'];
		$row['product_groups'] = self::decode( $row['product_groups'] );
		$row['brands']         = self::decode( $row['brands'] ?? '' );
		$row['settings']       = self::decode( $row['settings'] );
		return $row;
	}

	private static function hydrate_territory( array $row ): array {
		$row['id']          = (int) $row['id'];
		$row['priority']    = (int) $row['priority'];
		$row['enabled']     = (int) $row['enabled'];
		$row['prefixes']    = self::decode( $row['prefixes'] );
		$row['assignments'] = self::decode( $row['assignments'] );
		$row['geometry']    = self::decode( $row['geometry'] ) ?: null;
		return $row;
	}

	private static function decode( $json ): array {
		$value = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : array();
		return is_array( $value ) ? $value : array();
	}
}
