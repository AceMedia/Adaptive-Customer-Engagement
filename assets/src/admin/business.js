/** Business data: what is known about the companies that have been in touch or ordered, and where it came from. */
import { Button, Card, CardBody, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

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

const STATUS = {
	strike_off: __( 'About to be struck off the register', TD ),
	liquidation: __( 'In liquidation', TD ),
	administration: __( 'In administration', TD ),
	receivership: __( 'In receivership', TD ),
	arrangement: __( 'Has an arrangement with the people it owes', TD ),
	dissolved: __( 'Dissolved', TD ),
};
const SHARES = {
	25: __( 'holds over a quarter', TD ),
	50: __( 'holds over half', TD ),
	75: __( 'holds three quarters or more', TD ),
};
const day = ( date, options = { year: 'numeric', month: 'short', day: 'numeric' } ) => date ? new Date( `${ date }T12:00:00` ).toLocaleDateString( undefined, options ) : '';
const pounds = ( value ) => Number( value ).toLocaleString( undefined, { style: 'currency', currency: 'GBP', maximumFractionDigits: 0 } );
const more = ( shown, count ) => count > shown ? ' ' + sprintf( /* translators: %s: how many more */ __( 'and %s more', TD ), number( count - shown ) ) : '';

/** Things worth knowing before offering credit or a big order. */
function Warnings( { profile } ) {
	const filings = profile.filings || {};
	const list = [
		STATUS[ profile.status ],
		filings.accounts_late && sprintf( /* translators: %s: date */ __( 'Accounts were due on %s and had not been filed', TD ), day( filings.accounts_due ) ),
		filings.statement_late && __( 'Its yearly statement was overdue', TD ),
	].filter( Boolean );
	if ( ! list.length ) {
		return null;
	}
	return (
		<Notice status="warning" isDismissible={ false } className="ace-business__warning">
			{ list.join( '. ' ) }.{ filings.checked_on && ' ' + sprintf( /* translators: %s: date */ __( 'Checked %s.', TD ), day( filings.checked_on ) ) }
		</Notice>
	);
}

/** What the registers say about one company. */
export function Profile( { profile } ) {
	const office = profile.office || {};
	const filings = profile.filings || {};
	const owners = profile.owners || [];
	const owns = profile.owns || {};
	const won = profile.contracts || {};
	const sites = profile.sites || {};
	const facts = [
		[ __( 'Registered name', TD ), profile.registered_name ],
		[ profile.register ? sprintf( /* translators: %s: name of a company register */ __( '%s number', TD ), profile.register ) : __( 'Register number', TD ), profile.number ],
		[ __( 'Industry', TD ), ( profile.industries || [] ).join( '; ' ) ],
		[ __( 'Size, by the accounts it files', TD ), SIZES[ profile.size ] ],
		[ __( 'Type', TD ), profile.legal_form ],
		[ __( 'Started', TD ), profile.started_on && new Date( `${ profile.started_on }T12:00:00` ).toLocaleDateString( undefined, { year: 'numeric', month: 'long' } ) ],
		[ __( 'Registered office', TD ), [ office.line_1, office.town, office.region, office.postcode ].filter( Boolean ).join( ', ' ) ],
		[ __( 'Owned by', TD ), owners.map( ( one ) => SHARES[ one.share ] ? sprintf( /* translators: 1: company, 2: how much it holds */ __( '%1$s (%2$s)', TD ), one.name, SHARES[ one.share ] ) : one.name ).join( '; ' ) ],
		[ __( 'Top of the group', TD ), profile.group?.name ],
		[ __( 'Owns', TD ), owns.count > 0 && ( ( owns.names || [] ).join( '; ' ) || sprintf( /* translators: %s: number of companies */ _n( '%s company', '%s companies', owns.count, TD ), number( owns.count ) ) ) + ( owns.names?.length ? more( owns.names.length, owns.count ) : '' ) ],
		[ __( 'Last accounts', TD ), day( filings.accounts_to ) ],
		[ __( 'Loans secured on the business', TD ), filings.charges > 0 && number( filings.charges ) ],
	].filter( ( [ , value ] ) => value );
	if ( ! facts.length ) {
		return <p>{ __( 'This company is known, but no register details have been matched to it yet.', TD ) }</p>;
	}
	return (
		<>
			<Warnings profile={ profile } />
			<dl className="ace-business__facts">{ facts.map( ( [ label, value ] ) => <div key={ label }><dt>{ label }</dt><dd>{ value }</dd></div> ) }</dl>
			{ won.count > 0 && (
				<div className="ace-business__more">
					<h4>{ sprintf( /* translators: %s: number of contracts */ _n( '%s public contract won', '%s public contracts won', won.count, TD ), number( won.count ) ) }{ won.value > 0 && ', ' + sprintf( /* translators: %s: amount of money */ __( 'worth at least %s', TD ), pounds( won.value ) ) }</h4>
					<ul>{ won.latest.map( ( one, index ) => <li key={ index }>{ /^https:\/\//.test( one.url || '' ) ? <a href={ one.url } target="_blank" rel="noreferrer">{ one.title }</a> : one.title }<br /><small>{ [ one.buyer, one.value && pounds( one.value ), day( one.signed_on ), one.ends_on && sprintf( /* translators: %s: date */ __( 'runs to %s', TD ), day( one.ends_on ) ) ].filter( Boolean ).join( ' · ' ) }</small></li> ) }</ul>
				</div>
			) }
			{ sites.count > 0 && (
				<div className="ace-business__more">
					<h4>{ sprintf( /* translators: %s: number of places */ _n( '%s place listed under this name', '%s places listed under this name', sites.count, TD ), number( sites.count ) ) }</h4>
					<ul>{ sites.some.map( ( one, index ) => <li key={ index }>{ [ one.town, one.postcode ].filter( Boolean ).join( ', ' ) }{ one.type && <small> · { one.type }</small> }</li> ) }</ul>
					{ sites.count > sites.some.length && <small>{ more( sites.some.length, sites.count ) }</small> }
				</div>
			) }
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
