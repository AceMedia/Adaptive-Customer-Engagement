/** Business data: what is known about the companies that have been in touch or ordered, and where it came from. */
import { Button, Card, CardBody, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const TD = 'adaptive-customer-engagement';
export const SIZES = {
	1: __( 'Size not on record', TD ),
	2: __( 'Very small', TD ),
	3: __( 'Small', TD ),
	4: __( 'Medium', TD ),
	5: __( 'Large', TD ),
};
const number = ( value ) => Number( value || 0 ).toLocaleString();

function Bars( { title, note, rows } ) {
	const most = Math.max( 1, ...rows.map( ( row ) => row.count ) );
	return (
		<Card><CardBody>
			<h3>{ title }</h3>
			{ note && <p className="ace-insight__hint">{ note }</p> }
			{ ! rows.length && <p>{ __( 'Nothing yet.', TD ) }</p> }
			<ul className="ace-business__bars">
				{ rows.map( ( row ) => (
					<li key={ row.name }>
						<span>{ row.name }</span><strong>{ number( row.count ) }</strong>
						<i aria-hidden="true" style={ { width: `${ ( row.count / most ) * 100 }%` } } />
					</li>
				) ) }
			</ul>
		</CardBody></Card>
	);
}

/** What the registers say about one company. */
export function Profile( { profile } ) {
	const office = profile.office || {};
	const facts = [
		[ __( 'Registered name', TD ), profile.registered_name ],
		[ profile.register ? sprintf( /* translators: %s: name of a company register */ __( '%s number', TD ), profile.register ) : __( 'Register number', TD ), profile.number ],
		[ __( 'Industry', TD ), ( profile.industries || [] ).join( '; ' ) ],
		[ __( 'Size, by the accounts it files', TD ), SIZES[ profile.size ] ],
		[ __( 'Started', TD ), profile.started_on && new Date( `${ profile.started_on }T12:00:00` ).toLocaleDateString( undefined, { year: 'numeric', month: 'long' } ) ],
		[ __( 'Registered office', TD ), [ office.line_1, office.town, office.region, office.postcode ].filter( Boolean ).join( ', ' ) ],
	].filter( ( [ , value ] ) => value );
	if ( ! facts.length ) {
		return <p>{ __( 'This company is known, but no register details have been matched to it yet.', TD ) }</p>;
	}
	return (
		<>
			<dl className="ace-business__facts">{ facts.map( ( [ label, value ] ) => <div key={ label }><dt>{ label }</dt><dd>{ value }</dd></div> ) }</dl>
			{ ( profile.credits || [] ).length > 0 && <p className="ace-insight__hint">{ profile.credits.join( ' ' ) }</p> }
		</>
	);
}

export default function BusinessView( { active, request, pageUrl, canProspect } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		if ( active ) {
			request( '/admin/business-data' ).then( setData ).catch( ( failure ) => setError( failure.message || __( 'That did not load. Try again.', TD ) ) );
		}
	}, [ active ] );
	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! data ) {
		return <Spinner />;
	}
	const leads = data.leads || {};
	const exact = leads.placed - leads.place_order - leads.place_company - leads.place_town;
	const tiles = [
		[ data.companies, __( 'companies that have been in touch or ordered', TD ) ],
		[ data.with_details, __( 'recognised, with details added', TD ) ],
		[ data.registered, __( 'matched to a company register', TD ) ],
		[ leads.total, __( 'leads on record', TD ) ],
		[ leads.waiting, __( 'waiting for a reply', TD ) ],
	];
	return (
		<div className="ace-insight ace-business">
			{ ! data.available && <Notice status="info" isDismissible={ false }>{ __( 'No add-on is supplying company details, so only your own records are shown.', TD ) }</Notice> }
			<div className="ace-business__tiles">{ tiles.map( ( [ value, label ] ) => <Card key={ label }><CardBody><strong>{ number( value ) }</strong><span>{ label }</span></CardBody></Card> ) }</div>
			<div className="ace-business__go">
				<Button variant="primary" href={ pageUrl( 'leads' ) }>{ __( 'Leads and map', TD ) }</Button>
				{ canProspect && <Button variant="secondary" href={ pageUrl( 'prospects' ) }>{ __( 'Businesses to contact', TD ) }</Button> }
				<Button variant="secondary" href={ pageUrl( 'accounts' ) }>{ __( 'Company accounts', TD ) }</Button>
			</div>
			<div className="ace-business__grid">
				<Bars title={ __( 'Industries your customers are in', TD ) } note={ __( 'A company can list up to four.', TD ) } rows={ data.industries } />
				<Bars title={ __( 'Size of company', TD ) } note={ __( 'Worked out from the kind of accounts each one files.', TD ) } rows={ Object.entries( data.sizes ).map( ( [ size, count ] ) => ( { name: SIZES[ size ], count } ) ).reverse() } />
				<Bars title={ __( 'Where they are registered', TD ) } note={ __( 'Postcode area of the registered office, which may not be where they trade.', TD ) } rows={ data.areas } />
				<Bars title={ __( 'Leads by year', TD ) } rows={ ( data.years || [] ).map( ( row ) => ( { name: String( row.year ), count: Number( row.total ) } ) ) } />
				<Bars
					title={ __( 'How leads were placed on the map', TD ) }
					note={ __( 'Only the first is what the person told you. The rest are worked out, and each lead says which was used.', TD ) }
					rows={ [
						{ name: __( 'Postcode given by the person', TD ), count: exact },
						{ name: __( 'From an order by the same person', TD ), count: leads.place_order },
						{ name: __( 'From the company’s registered office', TD ), count: leads.place_company },
						{ name: __( 'From the town, so only roughly right', TD ), count: leads.place_town },
						{ name: __( 'Not on the map: no UK place known', TD ), count: leads.total - leads.placed },
					] }
				/>
			</div>
			{ data.credits.length > 0 && <p className="ace-insight__hint">{ data.credits.join( ' ' ) }</p> }
		</div>
	);
}
