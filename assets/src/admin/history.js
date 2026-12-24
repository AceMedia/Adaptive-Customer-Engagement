/** What happened, newest first. Used on company accounts and on open leads. */
import { Button, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const TD = 'adaptive-customer-engagement';

export const when = ( utc, time = true ) => utc ? new Date( `${ utc.replace( ' ', 'T' ) }Z` ).toLocaleString( undefined, { day: 'numeric', month: 'short', year: 'numeric', ...( time ? { hour: '2-digit', minute: '2-digit' } : {} ) } ) : '';

export function History( { items } ) {
	const [ all, setAll ] = useState( false );
	if ( ! items.length ) {
		return <p className="ace-accounts__hint">{ __( 'Nothing is recorded yet. Visits and forms older than the period set under Privacy are removed.', TD ) }</p>;
	}
	return (
		<>
			<ol className="ace-history">
				{ ( all ? items : items.slice( 0, 12 ) ).map( ( one, index ) => (
					<li key={ index } className={ `is-${ one.kind }` }>
						<strong>{ one.title }</strong> <time>{ when( one.at ) }</time>
						{ one.kind === 'visit' && one.detail.length > 0
							? <details><summary>{ __( 'Pages', TD ) }</summary><ul>{ one.detail.map( ( line, at ) => <li key={ at }>{ line }</li> ) }</ul></details>
							: one.detail.map( ( line, at ) => <span key={ at }>{ line }</span> ) }
					</li>
				) ) }
			</ol>
			{ ! all && items.length > 12 && <Button variant="link" onClick={ () => setAll( true ) }>{ __( 'Show more', TD ) }</Button> }
		</>
	);
}

export function LeadHistory( { id, api } ) {
	const [ items, setItems ] = useState( null );
	const [ failed, setFailed ] = useState( '' );
	useEffect( () => {
		let current = true;
		api( `/admin/sales/leads/${ id }/timeline` ).then( ( next ) => current && setItems( next.items ) ).catch( ( failure ) => current && setFailed( failure.message ) );
		return () => {
			current = false;
		};
	}, [ id ] );
	if ( failed ) {
		return <Notice status="error" isDismissible={ false }>{ failed }</Notice>;
	}
	return items ? <History items={ items } /> : <Spinner />;
}
