/** Company accounts: one page per company, with an owner, a next step and everything that has happened. */
import { Button, Card, CardBody, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Profile } from './business';
import { History, when } from './history';

const TD = 'adaptive-customer-engagement';
const ALL = { search: '', owner: '', show: '' };
const day = ( date ) => date ? when( `${ date } 12:00:00`, false ) : '';
const today = () => new Date( Date.now() - new Date().getTimezoneOffset() * 60000 ).toISOString().slice( 0, 10 );

function Account( { id, request, companyUrl, back } ) {
	const [ one, setOne ] = useState( null );
	const [ step, setStep ] = useState( { next_step: '', next_on: '' } );
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( '' );
	const [ said, setSaid ] = useState( '' );
	const show = ( next, keepStep = false ) => {
		setOne( next );
		if ( ! keepStep ) {
			setStep( { next_step: next.next_step, next_on: next.next_on || '' } );
		}
	};
	useEffect( () => {
		let current = true;
		setOne( null );
		setFailed( '' );
		setSaid( '' );
		request( `/admin/accounts/${ id }` ).then( ( next ) => current && show( next ) ).catch( ( failure ) => current && setFailed( failure.message ) );
		return () => {
			current = false;
		};
	}, [ id ] );
	const change = async ( data, done ) => {
		setBusy( true );
		setFailed( '' );
		setSaid( '' );
		try {
			// A next step being typed is kept when something else is saved.
			show( await request( `/admin/accounts/${ one.id }`, { method: 'PUT', body: JSON.stringify( data ) } ), ! ( 'next_step' in data ) );
			setSaid( done );
		} catch ( failure ) {
			setFailed( failure.message || __( 'That change could not be saved. Try again.', TD ) );
		}
		setBusy( false );
	};
	return (
		<div className="ace-accounts">
			<div><Button variant="secondary" onClick={ back }>{ __( 'All accounts', TD ) }</Button></div>
			{ failed && <Notice status="error" isDismissible={ false }>{ failed }</Notice> }
			{ ! one && ! failed && <Spinner /> }
			{ one && (
				<>
					<header>
						<h2>{ one.name }</h2>
						<p className="ace-accounts__hint">{ one.domain && <>{ one.domain } · </> }<a href={ companyUrl( one.id ) }>{ __( 'Visits and company details', TD ) }</a></p>
					</header>
					<span className="ace-accounts__said" role="status">{ said }</span>
					<div className="ace-accounts__columns">
						<Card><CardBody>
							<h3>{ __( 'Who looks after them', TD ) }</h3>
							<SelectControl __nextHasNoMarginBottom label={ __( 'Salesperson', TD ) } help={ one.people.length ? __( 'New leads from this company go to them, or to their cover while they are away. Open leads with nobody on them are passed to them too.', TD ) : __( 'Add salespeople under Sales territories first.', TD ) } value={ one.owner_id } disabled={ busy || ! one.people.length } options={ [ { value: 0, label: __( 'Nobody yet', TD ) }, ...one.people.map( ( person ) => ( { value: person.id, label: person.name } ) ) ] } onChange={ ( owner ) => change( { owner_id: Number( owner ) }, __( 'Salesperson saved.', TD ) ) } />
						</CardBody></Card>
						<Card><CardBody>
							<h3>{ __( 'Next step', TD ) }</h3>
							<form onSubmit={ ( event ) => { event.preventDefault(); change( step, __( 'Next step saved.', TD ) ); } }>
								<TextControl __nextHasNoMarginBottom label={ __( 'What needs doing', TD ) } maxLength={ 255 } value={ step.next_step } onChange={ ( next ) => setStep( { ...step, next_step: next } ) } />
								<TextControl __nextHasNoMarginBottom type="date" label={ __( 'By', TD ) } value={ step.next_on } onChange={ ( next ) => setStep( { ...step, next_on: next } ) } />
								<div className="ace-accounts__buttons">
									<Button type="submit" variant="primary" disabled={ busy }>{ __( 'Save', TD ) }</Button>
									{ ( one.next_step || one.next_on ) && <Button variant="secondary" disabled={ busy } onClick={ () => change( { next_step: '', next_on: '' }, __( 'Marked as done.', TD ) ) }>{ __( 'Done', TD ) }</Button> }
								</div>
							</form>
						</CardBody></Card>
					</div>
					{ one.joined.length > 0 && (
						<Card><CardBody>
							<h3>{ __( 'Also in this account', TD ) }</h3>
							<ul className="ace-accounts__list">
								{ one.joined.map( ( other ) => (
									<li key={ other.id }>
										<span><strong>{ other.name }</strong>{ other.domain && ` · ${ other.domain }` }<br /><small>{ other.by ? sprintf( /* translators: 1: staff member, 2: date */ __( 'Joined by %1$s, %2$s', TD ), other.by, when( other.at, false ) ) : sprintf( /* translators: %s: date */ __( 'Joined %s', TD ), when( other.at, false ) ) }</small></span>
										<Button variant="secondary" disabled={ busy } onClick={ () => change( { separate: other.id }, __( 'Separated. Each has its own history again.', TD ) ) }>{ __( 'Separate', TD ) }</Button>
									</li>
								) ) }
							</ul>
						</CardBody></Card>
					) }
					{ one.profile && (
						<Card><CardBody>
							<h3>{ __( 'Business details', TD ) }</h3>
							<Profile profile={ one.profile } />
						</CardBody></Card>
					) }
					{ one.contacts.length > 0 && (
						<Card><CardBody>
							<h3>{ __( 'People', TD ) }</h3>
							<ul className="ace-accounts__list">
								{ one.contacts.map( ( person, index ) => (
									<li key={ index }><span>{ person.name && <strong>{ person.name } </strong> }{ person.email && <a href={ `mailto:${ person.email }` }>{ person.email }</a> } { person.phone && <a href={ `tel:${ person.phone.replace( /[^\d+]/g, '' ) }` }>{ person.phone }</a> }</span><small>{ when( person.seen, false ) }</small></li>
								) ) }
							</ul>
						</CardBody></Card>
					) }
					<Card><CardBody>
						<h3>{ __( 'What has happened', TD ) }</h3>
						<History key={ one.id } items={ one.history } />
					</CardBody></Card>
				</>
			) }
		</div>
	);
}

export default function AccountsView( { active, account, request, Table, companyUrl, accountUrl, openAccount } ) {
	const [ filters, setFilters ] = useState( ALL );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ failed, setFailed ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const latest = useRef( 0 );
	const load = () => {
		const mine = ++latest.current;
		return request( `/admin/accounts?page=${ page }&search=${ encodeURIComponent( filters.search ) }&owner=${ filters.owner }&show=${ filters.show }` )
			.then( ( next ) => {
				if ( mine === latest.current ) {
					setData( next );
					setFailed( '' );
				}
			} )
			.catch( ( failure ) => mine === latest.current && setFailed( failure.message || __( 'The accounts could not be loaded.', TD ) ) );
	};
	useEffect( () => {
		if ( ! active || account ) {
			return undefined;
		}
		const timer = setTimeout( load, filters.search ? 300 : 0 );
		return () => clearTimeout( timer );
	}, [ active, account, page, filters ] );
	if ( account ) {
		return <Account id={ account } request={ request } companyUrl={ companyUrl } back={ () => openAccount( 0 ) } />;
	}
	const set = ( key ) => ( value ) => {
		setPage( 1 );
		setFilters( { ...filters, [ key ]: value } );
	};
	const decide = async ( pair, body ) => {
		setBusy( true );
		try {
			await request( `/admin/accounts/${ pair.keep.id }`, { method: 'PUT', body: JSON.stringify( body ) } );
			await load();
		} catch ( failure ) {
			setFailed( failure.message );
		}
		setBusy( false );
	};
	const filtered = JSON.stringify( filters ) !== JSON.stringify( ALL );
	const why = ( list ) => list.length > 1 ? __( 'Same web domain and same name', TD ) : list[ 0 ] === 'domain' ? __( 'Same web domain', TD ) : __( 'Same name only, so check first', TD );
	return (
		<div className="ace-accounts">
			<Card><CardBody>
				<div className="ace-accounts__filters">
					<TextControl __nextHasNoMarginBottom type="search" label={ __( 'Search', TD ) } placeholder={ __( 'Company or web domain', TD ) } value={ filters.search } onChange={ set( 'search' ) } />
					<SelectControl __nextHasNoMarginBottom label={ __( 'Salesperson', TD ) } value={ filters.owner } options={ [ { value: '', label: __( 'Anyone', TD ) }, { value: '0', label: __( 'Nobody yet', TD ) }, ...( data?.people || [] ).map( ( one ) => ( { value: String( one.id ), label: one.name } ) ) ] } onChange={ set( 'owner' ) } />
					<SelectControl __nextHasNoMarginBottom label={ __( 'Show', TD ) } value={ filters.show } options={ [ { value: '', label: __( 'All accounts', TD ) }, { value: 'due', label: __( 'Next step due', TD ) }, { value: 'open', label: __( 'With open leads', TD ) } ] } onChange={ set( 'show' ) } />
				</div>
				<p className="ace-accounts__hint">{ __( 'Companies that have been in touch, or that have a salesperson or next step. Those that have only visited are under Companies.', TD ) }</p>
			</CardBody></Card>
			{ failed && <Notice status="error" isDismissible={ false }>{ failed }</Notice> }
			{ ! data && ! failed && <Spinner /> }
			{ data && data.pairs.length > 0 && ! filtered && (
				<Card><CardBody>
					<details>
						<summary>{ sprintf( /* translators: %d: number of pairs */ _n( '%d possible duplicate to check', '%d possible duplicates to check', data.pairs.length, TD ), data.pairs.length ) }</summary>
						<p className="ace-accounts__hint">{ __( 'Joining shows both histories in one account. Nothing is deleted, and you can separate them again at any time.', TD ) }</p>
						<ul className="ace-accounts__list">
							{ data.pairs.map( ( pair ) => (
								<li key={ `${ pair.keep.id }-${ pair.join.id }` }>
									<span><a href={ accountUrl( pair.keep.id ) }>{ pair.keep.name }</a>{ pair.keep.domain && ` (${ pair.keep.domain })` } { __( 'and', TD ) } <a href={ accountUrl( pair.join.id ) }>{ pair.join.name }</a>{ pair.join.domain && ` (${ pair.join.domain })` }<br /><small>{ why( pair.why ) }</small></span>
									<span className="ace-accounts__buttons">
										<Button variant="secondary" disabled={ busy } onClick={ () => decide( pair, { join: pair.join.id } ) }>{ __( 'Join', TD ) }</Button>
										<Button variant="tertiary" disabled={ busy } onClick={ () => decide( pair, { apart: pair.join.id } ) }>{ __( 'Not the same', TD ) }</Button>
									</span>
								</li>
							) ) }
						</ul>
					</details>
				</CardBody></Card>
			) }
			{ data && ! data.items.length && <Notice status="info" isDismissible={ false }>{ filtered ? __( 'No accounts match these filters.', TD ) : __( 'No accounts yet. One appears when a company sends an enquiry, chats, calls or places an order that becomes a lead.', TD ) }</Notice> }
			{ data && data.items.length > 0 && (
				<>
					<p className="ace-accounts__hint" role="status">{ sprintf( /* translators: %s: number of accounts */ _n( '%s account', '%s accounts', data.total, TD ), data.total.toLocaleString() ) }</p>
					<Table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'Company', TD ) }</th><th scope="col">{ __( 'Salesperson', TD ) }</th><th scope="col">{ __( 'Next step', TD ) }</th><th scope="col">{ __( 'Leads', TD ) }</th><th scope="col">{ __( 'Last contact', TD ) }</th></tr></thead>
						<tbody>
							{ data.items.map( ( one ) => (
								<tr key={ one.id }>
									<td className="ace-accounts__name"><a href={ accountUrl( one.id ) }><strong>{ one.name }</strong></a>{ one.domain && <><br /><small>{ one.domain }</small></> }{ one.also.length > 0 && <><br /><small>{ sprintf( /* translators: %s: company names */ __( 'Also %s', TD ), one.also.join( ', ' ) ) }</small></> }</td>
									<td>{ data.people.find( ( person ) => person.id === one.owner_id )?.name || __( 'Nobody yet', TD ) }</td>
									<td className="ace-accounts__name">{ one.next_step }{ one.next_on && <><br /><small className={ one.due ? 'is-due' : '' }>{ one.next_on < today() ? sprintf( /* translators: %s: date */ __( 'Overdue, %s', TD ), day( one.next_on ) ) : day( one.next_on ) }</small></> }</td>
									<td>{ one.leads.toLocaleString() }{ one.open_leads > 0 && <><br /><small>{ sprintf( /* translators: %s: number of open leads */ __( '%s open', TD ), one.open_leads.toLocaleString() ) }</small></> }</td>
									<td>{ when( one.last_at, false ) }</td>
								</tr>
							) ) }
						</tbody>
					</Table>
					{ data.pages > 1 && (
						<div className="ace-accounts__buttons">
							<Button variant="secondary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>{ __( 'Previous', TD ) }</Button>
							<span>{ sprintf( /* translators: 1: page, 2: number of pages */ __( 'Page %1$d of %2$d', TD ), data.page, data.pages ) }</span>
							<Button variant="secondary" disabled={ page >= data.pages } onClick={ () => setPage( page + 1 ) }>{ __( 'Next', TD ) }</Button>
						</div>
					) }
				</>
			) }
		</div>
	);
}
