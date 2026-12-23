/**
 * The salesperson's own map: the same map the managers use, opened on the territories this
 * person covers, with their leads marked. The data is prepared on the server for the logged-in
 * salesperson only (see Sales/RepWorkspace.php).
 */
import { CheckboxControl } from '@wordpress/components';
import { createRoot, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { TerritoryMap } from './sales';
import './style.scss';

const TD = 'adaptive-customer-engagement';

function RepMap( { config } ) {
	const [ kinds, setKinds ] = useState( [ 'hot', 'warm' ] );
	const products = Object.keys( config.groups ).length ? Object.keys( config.groups ) : [ '' ];
	const toggle = ( kind, on ) => setKinds( on ? [ ...kinds, kind ] : kinds.filter( ( one ) => one !== kind ) );
	return (
		<div className="ace-sales ace-sales--rep">
			<div className="ace-sales__mapwrap">
				<div className="ace-sales__legend">
					<div className="ace-sales__show">
						<strong>{ __( 'Leads on the map', TD ) }</strong>
						<div className="ace-sales__checks">
							{ [ [ 'hot', __( 'Hot (%d)', TD ) ], [ 'warm', __( 'Warm (%d)', TD ) ] ].map( ( [ kind, label ] ) => (
								<CheckboxControl key={ kind } __nextHasNoMarginBottom label={ sprintf( label, config.leads.filter( ( lead ) => lead.kind === kind ).length ) } checked={ kinds.includes( kind ) } onChange={ ( on ) => toggle( kind, on ) } />
							) ) }
						</div>
					</div>
				</div>
				<TerritoryMap outlines={ config.outlines } territories={ config.territories } people={ config.people } products={ products } groups={ config.groups } selectedId={ 0 } onPick={ () => {} } leads={ config.leads } leadKinds={ kinds } focus />
			</div>
		</div>
	);
}

const mount = document.getElementById( 'ace-rep-map' );
if ( mount && window.ACERepMap?.outlines ) {
	createRoot( mount ).render( <RepMap config={ window.ACERepMap } /> );
}
