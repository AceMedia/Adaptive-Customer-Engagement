/** Product and service insight: what people look at, who they are, and whether they then get in touch. */
import { Card, CardBody, Notice, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

const TD = 'adaptive-customer-engagement';
const NOTES = {
	rising: __( 'Rising', TD ),
	falling: __( 'Falling', TD ),
	silent: __( 'Viewed often, nobody got in touch', TD ),
};
const SORTS = {
	views: ( a, b ) => b.views - a.views,
	rising: ( a, b ) => b.views - b.before - ( a.views - a.before ),
	falling: ( a, b ) => a.views - a.before - ( b.views - b.before ),
	organisations: ( a, b ) => b.organisations - a.organisations || b.views - a.views,
	silent: ( a, b ) => b.notes.includes( 'silent' ) - a.notes.includes( 'silent' ) || b.visits - a.visits,
};
const kindName = ( kind ) => kind.charAt( 0 ).toUpperCase() + kind.slice( 1 ).replace( /_/g, ' ' );

export default function InsightView( { active, companyUrl, request, Table } ) {
	const [ days, setDays ] = useState( '30' );
	const [ sort, setSort ] = useState( 'views' );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		let current = true;
		setError( '' );
		setData( null );
		request( `/admin/insight?days=${ days }` )
			.then( ( next ) => current && setData( next ) )
			.catch( ( failure ) => current && setError( failure.message || __( 'That did not load. Try again.', TD ) ) );
		return () => {
			current = false;
		};
	}, [ active, days ] );

	const items = data ? [ ...data.items ].sort( SORTS[ sort ] ) : [];
	return (
		<div className="ace-insight">
			<Card>
				<CardBody>
					<div className="ace-insight__choices">
						<SelectControl __nextHasNoMarginBottom label={ __( 'Period', TD ) } value={ days } options={ [ { value: '30', label: __( 'Last 30 days', TD ) }, { value: '90', label: __( 'Last 90 days', TD ) }, { value: '365', label: __( 'Last 12 months', TD ) } ] } onChange={ setDays } />
						<SelectControl __nextHasNoMarginBottom label={ __( 'Show first', TD ) } value={ sort } options={ [ { value: 'views', label: __( 'Most viewed', TD ) }, { value: 'rising', label: __( 'Gaining the most views', TD ) }, { value: 'falling', label: __( 'Losing the most views', TD ) }, { value: 'organisations', label: __( 'Most organisations', TD ) }, { value: 'silent', label: __( 'Viewed often, nobody got in touch', TD ) } ] } onChange={ setSort } />
					</div>
					<p className="ace-insight__hint">{ __( 'Organisations are only counted when the match is good enough to name them, so the real number is higher. "Got in touch" means a form, a tap on a phone number or a lead in the same visit.', TD ) }</p>
				</CardBody>
			</Card>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! data && ! error && <Spinner /> }
			{ data && ! items.length && <Notice status="info" isDismissible={ false }>{ __( 'No product or page views were recorded in this period.', TD ) }</Notice> }
			{ items.length > 0 && (
				<>
					<h2>{ data.basis === 'pages' ? __( 'Pages', TD ) : __( 'Products and services', TD ) }</h2>
					<Table className="widefat striped">
						<thead>
							<tr>
								<th scope="col">{ data.basis === 'pages' ? __( 'Page', TD ) : __( 'Product or service', TD ) }</th>
								<th scope="col">{ __( 'Views', TD ) }</th>
								<th scope="col">{ __( 'Visits', TD ) }</th>
								<th scope="col">{ __( 'Got in touch', TD ) }</th>
								<th scope="col">{ __( 'Leads', TD ) }</th>
								<th scope="col">{ __( 'Organisations', TD ) }</th>
							</tr>
						</thead>
						<tbody>
							{ items.map( ( item ) => (
								<tr key={ item.id }>
									<td className="ace-insight__name">
										{ item.url ? <a href={ item.url } target="_blank" rel="noreferrer noopener">{ item.title }</a> : item.title }
										{ item.notes.map( ( note ) => <span key={ note } className={ `ace-insight__note is-${ note }` }>{ NOTES[ note ] }</span> ) }
									</td>
									<td>{ item.views.toLocaleString() }<br /><small>{ sprintf( /* translators: %s: number of views */ __( '%s before', TD ), item.before.toLocaleString() ) }</small></td>
									<td>{ item.visits.toLocaleString() }</td>
									<td>{ item.contacts.toLocaleString() }</td>
									<td>{ item.leads.toLocaleString() }{ item.won > 0 && <><br /><small>{ sprintf( /* translators: %s: number of leads won */ __( '%s won', TD ), item.won.toLocaleString() ) }</small></> }</td>
									<td>
										{ ! item.organisations && '0' }
										{ item.organisations > 0 && (
											<details>
												<summary>{ sprintf( /* translators: %s: number of organisations */ _n( '%s organisation', '%s organisations', item.organisations, TD ), item.organisations.toLocaleString() ) }</summary>
												<ul>
													{ item.names.map( ( one ) => <li key={ one.id }><a href={ companyUrl( one.id ) }>{ one.name }</a></li> ) }
													{ item.organisations > item.names.length && <li>{ sprintf( /* translators: %d: number of organisations */ __( 'and %d more', TD ), item.organisations - item.names.length ) }</li> }
												</ul>
											</details>
										) }
									</td>
								</tr>
							) ) }
						</tbody>
					</Table>
				</>
			) }
			{ data?.kinds.length > 0 && (
				<>
					<h2>{ __( 'What each kind of organisation looks at', TD ) }</h2>
					<div className="ace-insight__kinds">
						{ data.kinds.map( ( one ) => (
							<Card key={ one.kind }>
								<CardBody>
									<h3>{ kindName( one.kind ) }</h3>
									<ol>{ one.items.map( ( item ) => <li key={ item.id }>{ item.title } <small>{ sprintf( /* translators: %s: number of organisations */ _n( '%s organisation', '%s organisations', item.organisations, TD ), item.organisations ) }</small></li> ) }</ol>
								</CardBody>
							</Card>
						) ) }
					</div>
				</>
			) }
		</div>
	);
}
