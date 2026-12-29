<?php
/**
 * Turns enquiries and orders from before leads were collected into leads, with their own dates.
 *
 * Recent ones wait for a reply; older ones are closed, so they show as history. Nobody is emailed,
 * and running it again adds only what is missing.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Tracking\FormCaptureService;

defined( 'ABSPATH' ) || exit;

final class History {
	/** Marks a lead made from an old record, which is never reminded about or sent in a digest. */
	public const REASON = 'past_record';
	public const PAID   = array( 'wc-processing', 'wc-completed' );
	private const MAP   = 'ace_sales_history_map';

	/** The main towns in each UK postcode area. London is left out, because it covers eight. */
	private const TOWNS = array(
		'AB' => 'aberdeen', 'AL' => 'st albans|harpenden|hatfield|welwyn garden city', 'B' => 'birmingham|solihull|sutton coldfield|redditch|bromsgrove|west bromwich|smethwick|oldbury|tamworth|halesowen', 'BA' => 'bath|yeovil|frome|trowbridge', 'BB' => 'blackburn|burnley|accrington|nelson|colne|darwen', 'BD' => 'bradford|keighley|shipley|skipton|bingley', 'BH' => 'bournemouth|poole|christchurch|ferndown|wimborne', 'BL' => 'bolton|bury', 'BN' => 'brighton|hove|worthing|eastbourne|lewes|shoreham-by-sea', 'BR' => 'bromley|orpington|beckenham', 'BS' => 'bristol|weston-super-mare|clevedon', 'BT' => 'belfast|lisburn|newry|craigavon|ballymena|antrim|bangor co down|londonderry|derry', 'CA' => 'carlisle|penrith|workington|whitehaven', 'CB' => 'cambridge|newmarket|ely|haverhill', 'CF' => 'cardiff|barry|bridgend|caerphilly|pontypridd|merthyr tydfil', 'CH' => 'chester|wirral|birkenhead|ellesmere port|wallasey', 'CM' => 'chelmsford|harlow|brentwood|braintree|billericay|witham', 'CO' => 'colchester|clacton-on-sea|sudbury|harwich', 'CR' => 'croydon|mitcham|coulsdon', 'CT' => 'canterbury|margate|ramsgate|dover|folkestone|whitstable', 'CV' => 'coventry|nuneaton|rugby|leamington spa|warwick|kenilworth|stratford-upon-avon', 'CW' => 'crewe|nantwich|northwich|winsford', 'DA' => 'dartford|gravesend|bexleyheath|sidcup|erith', 'DD' => 'dundee', 'DE' => 'derby|burton-on-trent|burton upon trent|matlock|ilkeston|ripley', 'DG' => 'dumfries', 'DH' => 'durham|chester le street', 'DL' => 'darlington|bishop auckland|northallerton', 'DN' => 'doncaster|grimsby|scunthorpe|goole|gainsborough', 'DT' => 'dorchester|weymouth', 'DY' => 'dudley|kidderminster|stourbridge|brierley hill|tipton', 'EH' => 'edinburgh|livingston|musselburgh|bathgate', 'EN' => 'enfield|barnet|waltham cross|potters bar|hoddesdon', 'EX' => 'exeter|exmouth|barnstaple|tiverton', 'FK' => 'falkirk|stirling|alloa|grangemouth', 'FY' => 'blackpool|lytham st annes|fleetwood', 'G' => 'glasgow', 'GL' => 'gloucester|cheltenham|stroud|cirencester|tewkesbury', 'GU' => 'guildford|woking|farnham|aldershot|farnborough|camberley|godalming', 'HA' => 'harrow|wembley|pinner|ruislip|edgware', 'HD' => 'huddersfield|brighouse|holmfirth', 'HG' => 'harrogate|ripon|knaresborough', 'HP' => 'hemel hempstead|high wycombe|aylesbury|amersham|beaconsfield|chesham|berkhamsted', 'HR' => 'hereford|leominster|ross-on-wye', 'HU' => 'hull|kingston upon hull|beverley', 'HX' => 'halifax|elland', 'IG' => 'ilford|barking|loughton|chigwell', 'IP' => 'ipswich|bury st edmunds|lowestoft suffolk|felixstowe|stowmarket|thetford', 'IV' => 'inverness', 'KA' => 'kilmarnock|ayr|irvine', 'KT' => 'kingston upon thames|epsom|surbiton|new malden|weybridge|leatherhead|esher|chessington', 'KY' => 'kirkcaldy|dunfermline|glenrothes', 'L' => 'liverpool|bootle|southport merseyside|prescot|ormskirk', 'LA' => 'lancaster|morecambe|barrow-in-furness|kendal', 'LD' => 'llandrindod wells|brecon', 'LE' => 'leicester|loughborough|hinckley|melton mowbray|market harborough|coalville', 'LL' => 'wrexham|llandudno|bangor gwynedd|rhyl|colwyn bay', 'LN' => 'lincoln|market rasen', 'LS' => 'leeds|wetherby|otley|ilkley', 'LU' => 'luton|dunstable|leighton buzzard', 'M' => 'manchester|salford|sale', 'ME' => 'maidstone|rochester|chatham|gillingham kent|sittingbourne|aylesford', 'MK' => 'milton keynes|bedford|buckingham|newport pagnell', 'ML' => 'motherwell|hamilton|coatbridge|airdrie|wishaw', 'NE' => 'newcastle upon tyne|newcastle|gateshead|north shields|south shields|whitley bay|cramlington|blyth', 'NG' => 'nottingham|mansfield|newark|grantham|sutton-in-ashfield', 'NN' => 'northampton|kettering|corby|wellingborough|daventry', 'NP' => 'newport gwent|cwmbran|ebbw vale|abergavenny', 'NR' => 'norwich|great yarmouth|lowestoft', 'OL' => 'oldham|rochdale|ashton-under-lyne', 'OX' => 'oxford|banbury|bicester|abingdon|witney|didcot', 'PA' => 'paisley|greenock|renfrew', 'PE' => 'peterborough|huntingdon|wisbech|boston|spalding|kings lynn|king\'s lynn|st ives cambridgeshire', 'PH' => 'perth', 'PL' => 'plymouth|st austell', 'PO' => 'portsmouth|southsea|chichester|havant|fareham|waterlooville|bognor regis', 'PR' => 'preston|chorley|southport|leyland', 'RG' => 'reading|basingstoke|bracknell|newbury|wokingham|thatcham|henley-on-thames', 'RH' => 'redhill|crawley|horsham|reigate|dorking|haywards heath|burgess hill|east grinstead', 'RM' => 'romford|dagenham|grays|hornchurch|rainham|tilbury|upminster', 'S' => 'sheffield|rotherham|barnsley|chesterfield|worksop', 'SA' => 'swansea|llanelli|carmarthen|neath|port talbot', 'SG' => 'stevenage|hertford|hitchin|letchworth garden city|letchworth|royston|ware|biggleswade', 'SK' => 'stockport|macclesfield|cheadle|hyde|buxton|wilmslow|glossop', 'SL' => 'slough|maidenhead|windsor|marlow', 'SM' => 'sutton|morden|carshalton', 'SN' => 'swindon|chippenham|devizes|marlborough|melksham', 'SO' => 'southampton|winchester|eastleigh|romsey', 'SP' => 'salisbury|andover', 'SR' => 'sunderland|seaham', 'SS' => 'southend-on-sea|southend|basildon|benfleet|rayleigh|wickford|canvey island', 'ST' => 'stoke-on-trent|stoke on trent|stafford|newcastle-under-lyme|newcastle under lyme|leek', 'SY' => 'shrewsbury|oswestry|aberystwyth', 'TA' => 'taunton|bridgwater|minehead', 'TF' => 'telford|newport shropshire', 'TN' => 'tonbridge|tunbridge wells|sevenoaks|ashford|hastings|bexhill-on-sea', 'TQ' => 'torquay|paignton|newton abbot|brixham', 'TR' => 'truro|penzance|falmouth|redruth|newquay', 'TS' => 'middlesbrough|stockton-on-tees|hartlepool|redcar', 'TW' => 'twickenham|hounslow|staines|richmond upon thames|feltham|egham|isleworth', 'UB' => 'uxbridge|hayes|southall|greenford|northolt', 'WA' => 'warrington|altrincham|widnes|runcorn|st helens|knutsford|leigh', 'WD' => 'watford|borehamwood|rickmansworth|bushey', 'WF' => 'wakefield|dewsbury|batley|pontefract|castleford', 'WN' => 'wigan', 'WR' => 'worcester|malvern|evesham|droitwich|pershore', 'WS' => 'walsall|cannock|lichfield|rugeley|wednesbury', 'WV' => 'wolverhampton|bilston|willenhall|bridgnorth', 'YO' => 'york|scarborough|selby|malton|whitby|bridlington|driffield',
	);

	/** @var SalesRepository */
	private $sales;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?: new SalesRepository();
	}

	/** The postcode area a UK town is in, or '' when unknown or spread over several, as London is. */
	public static function area_for_town( string $town ): string {
		// Some people type a whole address, so each part between commas is tried, last first.
		foreach ( array_reverse( explode( ',', strtolower( $town ) ) ) as $part ) {
			$part = trim( preg_replace( '/\s+/', ' ', str_replace( '.', ' ', $part ) ) );
			foreach ( '' === $part ? array() : self::TOWNS as $area => $names ) {
				if ( in_array( $part, explode( '|', $names ), true ) ) {
					return $area;
				}
			}
		}
		return '';
	}

	/**
	 * @param bool $apply       False only counts.
	 * @param int  $open_months Records newer than this wait for a reply; older ones are closed.
	 * @return array<string,int>
	 */
	public function run( bool $apply = false, int $open_months = 12 ): array {
		global $wpdb;
		$out     = array_fill_keys( array( 'enquiries', 'unpaid_orders', 'waiting', 'closed', 'already_there', 'left_out', 'new_companies' ), 0 );
		$leads   = Schema::table_name( 'sales_leads' );
		$cutoff  = gmdate( 'Y-m-d H:i:s', strtotime( "-{$open_months} months" ) );
		$buyers  = $this->buyers();
		$records = array_merge( $this->enquiries( $out ), $this->unpaid( $cutoff, $buyers ) );
		// Newest first, so that of several from one person only the latest waits for a reply.
		usort( $records, static function ( $a, $b ) { return strcmp( $b['created_at'], $a['created_at'] ); } );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$had  = array_flip( $wpdb->get_col( "SELECT CONCAT(source, ':', source_ref) FROM {$leads}" ) );
		$seen = array();
		foreach ( $wpdb->get_results( "SELECT contact_email, created_at FROM {$leads} WHERE contact_email <> ''", ARRAY_A ) ?: array() as $row ) {
			$seen[ strtolower( $row['contact_email'] ) ][] = strtotime( $row['created_at'] );
		}
		// phpcs:enable
		$accounts = new Accounts( $this->sales );
		$keywords = LeadRouter::group_keywords();
		foreach ( $records as $one ) {
			$email = strtolower( $one['contact_email'] );
			$time  = strtotime( $one['created_at'] );
			// The same enquiry may already be here under another number.
			$twin = '' !== $email && array_filter( $seen[ $email ] ?? array(), static function ( $at ) use ( $time ) { return abs( $at - $time ) < 10 * MINUTE_IN_SECONDS; } );
			if ( isset( $had[ $one['source'] . ':' . $one['source_ref'] ] ) || $twin ) {
				++$out['already_there'];
				continue;
			}
			$bought = $buyers[ $email ] ?? null;
			$open   = $one['created_at'] >= $cutoff && ! array_filter( $seen[ $email ] ?? array(), static function ( $at ) use ( $time ) { return $at > $time; } ) && ! ( $bought && $bought['last'] >= $one['created_at'] );
			if ( '' !== $email ) {
				$seen[ $email ][] = $time;
			}
			$reasons = array( 'form' === $one['source'] ? 'enquiry' : 'unpaid_order', self::REASON );
			if ( $bought && $bought['last'] >= $one['created_at'] ) {
				$reasons[] = 'ordered_since';
			}
			if ( ! empty( $one['link'] ) ) {
				$reasons[] = 'has_link';
			}
			$postcode = $one['postcode'];
			if ( '' === $postcode && $bought && '' !== $bought['postcode'] ) {
				$postcode  = $bought['postcode'];
				$reasons[] = 'place_order';
			}
			if ( '' === $postcode && $one['uk'] ) {
				$postcode = self::area_for_town( $one['town'] );
				if ( '' !== $postcode ) {
					$reasons[] = 'place_town';
				}
			}
			++$out[ 'form' === $one['source'] ? 'enquiries' : 'unpaid_orders' ];
			++$out[ $open ? 'waiting' : 'closed' ];
			if ( ! $apply ) {
				continue;
			}
			$company = $accounts->company_for( $one['contact_email'], $one['contact_company'] );
			if ( ! $company && '' !== $one['contact_company'] ) {
				$company = $this->add_company( $one );
				$out['new_companies'] += $company ? 1 : 0;
			}
			if ( $open && '' !== $email ) {
				// An earlier import may have left their older enquiry waiting. Leave it if anyone has worked on it.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'closed', updated_at = %s WHERE contact_email = %s AND status = 'new' AND created_at < %s AND person_id IS NULL AND contacted_at IS NULL AND COALESCE(notes, '') IN ('', '[]') AND reasons LIKE %s", $leads, current_time( 'mysql', true ), $one['contact_email'], $one['created_at'], '%' . self::REASON . '%' ) );
			}
			$group = LeadClassifier::group_for_text( $one['text'], $keywords );
			$route = $open ? $this->sales->resolve( $postcode, $group, 'GB', '' ) : array();
			$route = $open ? ( $accounts->route( $company, $route ) ?: $route ) : array();
			$now   = current_time( 'mysql', true );
			$wpdb->insert(
				$leads,
				array(
					'kind'                 => 'form' === $one['source'] ? 'hot' : 'warm',
					'source'               => $one['source'],
					'source_ref'           => $one['source_ref'],
					'status'               => $open ? 'new' : 'closed',
					'person_id'            => $route['person']['id'] ?? null,
					'territory_id'         => $route['territory']['id'] ?? null,
					'route_reason'         => $route['reason'] ?? '',
					'company_id'           => $company ?: null,
					'order_id'             => $one['order_id'] ?: null,
					'postcode'             => $postcode,
					'product_group'        => $group,
					'contact_name'         => mb_substr( $one['contact_name'], 0, 150 ),
					'contact_email'        => $one['contact_email'],
					'contact_phone'        => mb_substr( $one['contact_phone'], 0, 50 ),
					'contact_company'      => mb_substr( $one['contact_company'], 0, 190 ),
					'summary'              => $one['summary'],
					'reasons'              => wp_json_encode( $reasons ),
					'item_count'           => $one['items'],
					'order_total'          => $one['total'],
					'website_introduction' => 1,
					'existing_client'      => $bought ? 1 : 0,
					'digest_sent_at'       => $now,
					'created_at'           => $one['created_at'],
					'updated_at'           => $now,
				)
			);
		}
		delete_transient( self::MAP );
		return $out;
	}

	/** A company named on an old enquiry, dated by it rather than by today. */
	private function add_company( array $one ): int {
		global $wpdb;
		$domain = strtolower( (string) substr( strrchr( $one['contact_email'], '@' ) ?: '', 1 ) );
		$wpdb->insert(
			Schema::table_name( 'companies' ),
			array(
				'name'            => $one['contact_company'],
				'domain'          => in_array( $domain, FormCaptureService::GENERIC_EMAIL_DOMAINS, true ) ? '' : $domain,
				'source_provider' => 'form' === $one['source'] ? 'form_submission' : 'woocommerce_order',
				'confidence'      => 'confirmed',
				'first_seen'      => $one['created_at'],
				'last_seen'       => $one['created_at'],
				'created_at'      => $one['created_at'],
				'updated_at'      => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Gives leads with only a rough place, or none, the postcode of their company's registered office. @return int How many. */
	public function place_by_company(): int {
		global $wpdb;
		$leads = Schema::table_name( 'sales_leads' );
		$rows  = $wpdb->get_results( "SELECT l.id, l.postcode, l.reasons, c.profile FROM {$leads} l JOIN " . Schema::table_name( 'companies' ) . " c ON c.id = l.company_id WHERE c.profile IS NOT NULL AND l.reasons LIKE '%" . self::REASON . "%' AND l.postcode = ''", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL
		$done  = 0;
		foreach ( $rows as $row ) {
			$postcode = (string) ( json_decode( $row['profile'], true )['office']['postcode'] ?? '' );
			if ( '' !== $postcode ) {
				$reasons   = (array) json_decode( $row['reasons'], true );
				$reasons[] = 'place_company';
				$done     += (int) $wpdb->update( $leads, array( 'postcode' => $postcode, 'reasons' => wp_json_encode( array_values( $reasons ) ) ), array( 'id' => (int) $row['id'] ) );
			}
		}
		delete_transient( self::MAP );
		return $done;
	}

	private static function plain( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** @return array<int,array<string,mixed>> */
	private function enquiries( array &$out ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ace_form_entries';
		// Enquiries are kept here by this plugin, and in the forms plugin's own table from before that or while one is held.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT CONCAT(%s, id) AS id, '' AS status, fields AS data, contact_email, contact_name, created_at, form_key AS form FROM %i", LeadRouter::SUBMISSION, Schema::table_name( 'form_submissions' ) ), ARRAY_A ) ?: array();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = array_merge( $rows, $wpdb->get_results( "SELECT e.id, e.status, e.data, e.contact_email, e.contact_name, e.created_at, f.name AS form FROM {$table} e LEFT JOIN {$wpdb->prefix}ace_forms f ON f.form_id = e.form_id", ARRAY_A ) ?: array() );
		}
		$own  = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$list = array();
		foreach ( $rows as $row ) {
			$fields  = (array) json_decode( (string) $row['data'], true );
			// Older form plugins saved apostrophes and slashes as codes, such as &#039;.
			array_walk_recursive( $fields, static function ( &$value ) { $value = is_string( $value ) ? self::plain( $value ) : $value; } );
			$contact = LeadClassifier::contact_from_fields( $fields );
			$email   = sanitize_email( $row['contact_email'] ?: $contact['email'] );
			$name    = trim( self::plain( (string) $row['contact_name'] ) ?: $contact['name'] );
			$junk    = 'spam' === $row['status'] || preg_match( '#</?a\b|\p{Cyrillic}|\p{Han}#iu', $contact['text'] ) || preg_match( '/^test\b|\btest$/i', $name . ' ' . $contact['company'] ) || preg_grep( '/^\s*test(ing)?\b\W*(please ignore|ignore|only|message)?\W*($|please|checking|second)/i', array_filter( $fields, 'is_string' ) );
			if ( $junk || ( '' === $email && '' === $contact['phone'] ) || ( '' !== $own && $own === strtolower( substr( strrchr( $email, '@' ) ?: '', 1 ) ) ) ) {
				++$out['left_out'];
				continue;
			}
			$town    = '';
			$country = '';
			foreach ( $fields as $key => $value ) {
				$value = is_array( $value ) ? implode( ' ', array_filter( $value, 'is_scalar' ) ) : (string) $value;
				if ( preg_match( '/city|town/i', (string) $key ) ) {
					$town = $value;
				} elseif ( preg_match( '/country/i', (string) $key ) ) {
					$country = trim( $value );
				}
			}
			$uk     = '' === $country || (bool) preg_match( '/^(uk|u\.k|gb|united kingdom|england|scotland|wales|northern ireland|great britain)/i', $country );
			$form   = preg_replace( '/^Legacy .*$/', '', (string) $row['form'] );
			$list[] = array(
				'source'          => 'form',
				'source_ref'      => (string) $row['id'],
				'order_id'        => 0,
				'created_at'      => (string) $row['created_at'],
				'contact_name'    => sanitize_text_field( $name ),
				'contact_email'   => $email,
				'contact_phone'   => sanitize_text_field( $contact['phone'] ?: (string) ( is_scalar( $fields['number'] ?? '' ) ? $fields['number'] ?? '' : '' ) ),
				'contact_company' => sanitize_text_field( $contact['company'] ),
				'postcode'        => $uk && LeadClassifier::find_postcode( $contact['postcode'] ) ? LeadClassifier::find_postcode( $contact['postcode'] ) : '',
				'town'            => $town,
				'uk'              => $uk,
				'text'            => $contact['text'],
				'link'            => (bool) preg_match( '#https?://|www\.#i', $contact['text'] ),
				'summary'         => sanitize_textarea_field( trim( ( $form ? $form . ': ' : '' ) . wp_html_excerpt( $contact['text'], 400, '…' ) ) ),
				'items'           => 0,
				'total'           => 0,
			);
		}
		return $list;
	}

	/** Orders started and never paid for, by people who have not bought since. The latest for each person. */
	private function unpaid( string $cutoff, array $buyers ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$list = array();
		foreach ( wc_get_orders( array( 'type' => 'shop_order', 'status' => array( 'pending', 'cancelled', 'failed' ), 'date_created' => '>=' . strtotime( $cutoff ), 'limit' => 1000, 'orderby' => 'date', 'order' => 'DESC' ) ) as $order ) {
			$email = strtolower( (string) $order->get_billing_email() );
			$made  = $order->get_date_created();
			// Someone still at the checkout is not a lost sale.
			if ( '' === $email || ! $made || $made->getTimestamp() > time() - DAY_IN_SECONDS || isset( $list[ $email ] ) || ( isset( $buyers[ $email ] ) && strtotime( $buyers[ $email ]['last'] ) >= $made->getTimestamp() - MONTH_IN_SECONDS ) ) {
				continue;
			}
			$names          = array_unique( array_map( static function ( $item ) { return $item->get_name(); }, $order->get_items() ) );
			$list[ $email ] = array(
				'source'          => 'unpaid',
				'source_ref'      => (string) $order->get_id(),
				'order_id'        => $order->get_id(),
				'created_at'      => gmdate( 'Y-m-d H:i:s', $made->getTimestamp() ),
				'contact_name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'contact_email'   => $email,
				'contact_phone'   => (string) $order->get_billing_phone(),
				'contact_company' => (string) $order->get_billing_company(),
				'postcode'        => (string) ( $order->get_shipping_postcode() ?: $order->get_billing_postcode() ),
				'town'            => '',
				'uk'              => true,
				'text'            => implode( ' ', $names ),
				'summary'         => sprintf( 'Order %s was started but not paid for: %s', $order->get_order_number(), implode( ', ', array_slice( $names, 0, 6 ) ) ),
				'items'           => (int) $order->get_item_count(),
				'total'           => (float) $order->get_total(),
			);
		}
		return array_values( $list );
	}

	/** @return array<string,array{last:string,postcode:string}> Paying customers by email. */
	private function buyers(): array {
		$out = array();
		foreach ( $this->paid_orders() as $row ) {
			$email = strtolower( (string) $row['email'] );
			if ( '' !== $email && ( ! isset( $out[ $email ] ) || $row['made'] > $out[ $email ]['last'] ) ) {
				$out[ $email ] = array( 'last' => $row['made'], 'postcode' => (string) $row['postcode'] );
			}
		}
		return $out;
	}

	/** @return array<int,array{email:string,made:string,postcode:string,country:string}> */
	private function paid_orders(): array {
		global $wpdb;
		$orders = $wpdb->prefix . 'wc_orders';
		if ( ! class_exists( 'WooCommerce' ) || ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders ) ) ) {
			return array();
		}
		$paid = "'" . implode( "','", self::PAID ) . "'";
		// phpcs:ignore WordPress.DB.PreparedSQL
		return $wpdb->get_results( "SELECT o.billing_email AS email, o.date_created_gmt AS made, COALESCE(NULLIF(s.postcode, ''), b.postcode, '') AS postcode, COALESCE(NULLIF(s.country, ''), b.country, '') AS country FROM {$orders} o LEFT JOIN {$wpdb->prefix}wc_order_addresses b ON b.order_id = o.id AND b.address_type = 'billing' LEFT JOIN {$wpdb->prefix}wc_order_addresses s ON s.order_id = o.id AND s.address_type = 'shipping' WHERE o.type = 'shop_order' AND o.status IN ({$paid})", ARRAY_A ) ?: array();
	}

	/**
	 * What the map draws: every open lead, and how many past enquiries and customers each district has.
	 *
	 * @return array{leads:array<int,array<string,mixed>>,past:array<string,int>,customers:array<string,int>}
	 */
	public function map(): array {
		global $wpdb;
		$leads  = Schema::table_name( 'sales_leads' );
		$counts = get_transient( self::MAP );
		if ( ! is_array( $counts ) ) {
			$counts = array( 'past' => array(), 'customers' => array() );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $wpdb->get_col( "SELECT postcode FROM {$leads} WHERE status = 'closed' AND postcode <> ''" ) as $postcode ) {
				$at                    = TerritoryResolver::outward( $postcode );
				$counts['past'][ $at ] = ( $counts['past'][ $at ] ?? 0 ) + 1;
			}
			$people = array();
			foreach ( $this->paid_orders() as $row ) {
				if ( '' !== $row['postcode'] && in_array( $row['country'], array( 'GB', '' ), true ) ) {
					$people[ TerritoryResolver::outward( $row['postcode'] ) ][ strtolower( (string) $row['email'] ) ] = 1;
				}
			}
			$counts['customers'] = array_map( 'count', $people );
			set_transient( self::MAP, $counts, HOUR_IN_SECONDS );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $counts + array( 'leads' => $wpdb->get_results( "SELECT id, kind, status, postcode, product_group, person_id, contact_company, contact_name, reminded_at FROM {$leads} WHERE status <> 'closed' ORDER BY id DESC LIMIT 3000", ARRAY_A ) ?: array() );
	}

	/** WP-CLI: wp ace-engagement import-history [--apply] [--open-months=12] */
	public static function cli( array $args, array $assoc_args ): void {
		$apply   = isset( $assoc_args['apply'] );
		$history = new self();
		$report  = $history->run( $apply, max( 1, absint( $assoc_args['open-months'] ?? 12 ) ) );
		if ( $apply ) {
			$report['details_found']     = ( new BusinessData() )->refresh( 5000 );
			$report['placed_by_company'] = $history->place_by_company();
		}
		\WP_CLI::line( wp_json_encode( array( 'saved' => $apply ) + $report ) );
	}
}
