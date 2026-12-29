/**
 * Sales territories: who covers which postcodes, for which products.
 * Loaded on demand so the map library stays out of the main admin bundle.
 */
import { Button, CheckboxControl, Notice, SelectControl, Spinner, TextControl, TextareaControl, ToggleControl } from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import { LeadHistory } from './history';
import { withRoughAreas } from './rough-areas';

const config = window.ACEAdminConfig || {};
const TD = 'adaptive-customer-engagement';
const BASE_STYLE = 'https://tiles.openfreemap.org/styles/positron';
const PALETTE = [ '#1f77b4', '#e8590c', '#2f9e44', '#c2255c', '#7048e8', '#0c8599', '#f08c00', '#5c7cfa', '#74b816', '#d6336c', '#099268', '#ae3ec9', '#868e96', '#a61e4d', '#1864ab', '#5f3dc4' ];

async function api( route, method = 'GET', data ) {
	const response = await window.fetch( `${ config.root }${ config.namespace }${ route }`, {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': config.nonce, ...( data ? { 'Content-Type': 'application/json' } : {} ) },
		body: data ? JSON.stringify( data ) : undefined,
	} );
	const body = await response.json().catch( () => ( {} ) );
	if ( ! response.ok ) {
		throw new Error( body?.message || __( 'The request failed.', TD ) );
	}
	return body;
}

// Mirrors TerritoryResolver::match_score so the map shows what the server will decide.
export function matchScore( prefix, outward ) {
	const wild = prefix.endsWith( '*' );
	const base = prefix.replace( /\*$/, '' );
	if ( ! base || ! outward ) {
		return 0;
	}
	if ( /^[A-Z]+$/.test( base ) ) {
		return ( outward.match( /^[A-Z]+/ ) || [ '' ] )[ 0 ] === base ? base.length * 10 : 0;
	}
	if ( wild ) {
		return outward.startsWith( base ) ? base.length * 10 : 0;
	}
	return outward === base ? base.length * 10 + 5 : 0;
}

function owningTerritory( district, territories ) {
	let best = null;
	let bestScore = 0;
	territories.forEach( ( territory ) => {
		const score = Math.max( 0, ...territory.prefixes.map( ( prefix ) => matchScore( prefix, district ) ) );
		if ( score > bestScore || ( score === bestScore && score > 0 && best && territory.priority > best.priority ) ) {
			best = territory;
			bestScore = score;
		}
	} );
	return best;
}

const emptyPerson = { id: 0, name: '', user_id: 0, email: '', phone: '', product_groups: [], brands: [], status: 'available', away_until: '', settings: {} };
const emptyTerritory = { id: 0, name: '', country_code: 'GB', prefixes: [], assignments: [], enabled: 1, priority: 0 };

function GroupChecks( { groups, value, onChange } ) {
	return (
		<div className="ace-sales__checks">
			{ Object.entries( groups ).map( ( [ slug, label ] ) => (
				<CheckboxControl
					key={ slug }
					__nextHasNoMarginBottom
					label={ label }
					checked={ value.includes( slug ) }
					onChange={ ( on ) => onChange( on ? [ ...value, slug ] : value.filter( ( item ) => item !== slug ) ) }
				/>
			) ) }
		</div>
	);
}

// Who would get a lead for this product in this territory: the first person on it who sells it.
function repFor( territory, people, product ) {
	for ( const assignment of territory?.assignments || [] ) {
		const person = people.find( ( one ) => one.id === assignment.person_id );
		const sells = assignment.product_groups?.length ? assignment.product_groups : person?.product_groups || [];
		if ( person && ( ! product || ! sells.length || sells.includes( product ) ) ) {
			return person;
		}
	}
	return null;
}

// Time off can be booked ahead and ends by itself, so the status alone does not say who is away today.
const isAway = ( person ) => {
	const today = new Date( Date.now() - new Date().getTimezoneOffset() * 60000 ).toISOString().slice( 0, 10 );
	return person.status === 'away' && ( ! person.settings?.away_from || person.settings.away_from <= today ) && ( ! person.away_until || person.away_until >= today );
};

const repColour = ( person, people ) => PALETTE[ Math.max( 0, people.findIndex( ( one ) => one.id === person.id ) ) % PALETTE.length ];

// The outline of each territory: every district edge that does not have the same territory on both
// sides. Neighbouring districts share their boundary points exactly, so an edge seen twice with one
// owner is inside a territory and is dropped.
function territoryBorders( features, ownerOf ) {
	const edges = new Map();
	features.forEach( ( feature ) => {
		const owner = ownerOf[ feature.properties.district ] || 0;
		const polygons = feature.geometry.type === 'Polygon' ? [ feature.geometry.coordinates ] : feature.geometry.coordinates;
		polygons.forEach( ( polygon ) => polygon.forEach( ( ring ) => {
			for ( let at = 1; at < ring.length; at++ ) {
				const from = ring[ at - 1 ];
				const to = ring[ at ];
				const a = from[ 0 ] + ',' + from[ 1 ];
				const b = to[ 0 ] + ',' + to[ 1 ];
				const key = a < b ? a + '|' + b : b + '|' + a;
				const seen = edges.get( key );
				if ( ! seen ) {
					edges.set( key, { line: [ from, to ], owner, keep: true } );
				} else if ( seen.owner === owner ) {
					seen.keep = false;
				}
			}
		} ) );
	} );
	const lines = [];
	edges.forEach( ( edge ) => edge.keep && edge.owner && lines.push( edge.line ) );
	return { type: 'Feature', properties: {}, geometry: { type: 'MultiLineString', coordinates: lines } };
}

function hatchImage() {
	const size = 8;
	const data = new Uint8ClampedArray( size * size * 4 );
	for ( let y = 0; y < size; y++ ) {
		for ( let x = 0; x < size; x++ ) {
			if ( ( x + y ) % size < 2 ) {
				data.set( [ 201, 42, 42, 255 ], ( y * size + x ) * 4 );
			}
		}
	}
	return { width: size, height: size, data };
}

// Brand tick-boxes that are always there, with a way to add a brand on the spot.
function BrandChecks( { brands, value, onChange, onAdd, shopBrands = [], busy } ) {
	const [ name, setName ] = useState( '' );
	const missing = shopBrands.filter( ( label ) => ! Object.values( brands ).some( ( have ) => have.toLowerCase() === label.toLowerCase() ) );
	const add = ( labels ) => onAdd( labels ).then( () => setName( '' ) );
	return (
		<div className="ace-sales__brands">
			{ Object.keys( brands ).length ? <GroupChecks groups={ brands } value={ value } onChange={ onChange } /> : <p className="ace-sales__hint">{ __( 'No brands have been set up yet. Add the first one here.', TD ) }</p> }
			<div className="ace-sales__addbrand">
				<TextControl __nextHasNoMarginBottom label={ __( 'Add a brand', TD ) } hideLabelFromVision placeholder={ __( 'New brand name', TD ) } value={ name } onChange={ setName } />
				<Button variant="secondary" disabled={ busy || ! name.trim() } onClick={ () => add( [ name.trim() ] ) }>{ __( 'Add brand', TD ) }</Button>
				{ !! missing.length && <Button variant="tertiary" disabled={ busy } onClick={ () => add( missing ) }>{ sprintf( /* translators: %d: number of brands */ __( 'Add the %d from the shop', TD ), missing.length ) }</Button> }
			</div>
		</div>
	);
}

// A diagonal stripe tile in the given colours, for an area that different reps share.
function stripeImage( colours ) {
	const band = 11;
	const size = band * colours.length;
	const data = new Uint8ClampedArray( size * size * 4 );
	const rgb = colours.map( ( hex ) => [ 1, 3, 5 ].map( ( at ) => parseInt( hex.slice( at, at + 2 ), 16 ) ) );
	for ( let y = 0; y < size; y++ ) {
		for ( let x = 0; x < size; x++ ) {
			data.set( [ ...rgb[ Math.floor( ( ( x + y ) % size ) / band ) ], 255 ], ( y * size + x ) * 4 );
		}
	}
	return { width: size, height: size, data };
}

// The outward half of a postcode ("S6 2AB" and "s62ab" both give "S6").
const outwardOf = ( postcode ) => {
	const tidy = String( postcode || '' ).toUpperCase().replace( /[^A-Z0-9]/g, '' );
	return tidy.length > 4 ? tidy.slice( 0, -3 ) : tidy;
};

// Roughly the middle of a district: the centre of its bounding box. Good enough to place a marker.
function districtCentre( feature ) {
	let west = 180, east = -180, south = 90, north = -90;
	const polygons = feature.geometry.type === 'Polygon' ? [ feature.geometry.coordinates ] : feature.geometry.coordinates;
	polygons.forEach( ( polygon ) => polygon[ 0 ].forEach( ( [ lng, lat ] ) => {
		west = Math.min( west, lng );
		east = Math.max( east, lng );
		south = Math.min( south, lat );
		north = Math.max( north, lat );
	} ) );
	return { centre: [ ( west + east ) / 2, ( south + north ) / 2 ], box: [ west, south, east, north ] };
}

// Some leads are only known to a postcode area, such as "LS": they go in the middle of its districts.
function withAreaCentres( centres ) {
	const sums = {};
	Object.entries( centres ).forEach( ( [ district, [ lng, lat ] ] ) => {
		const area = ( district.match( /^[A-Z]+/ ) || [ '' ] )[ 0 ];
		const sum = ( sums[ area ] = sums[ area ] || [ 0, 0, 0 ] );
		sum[ 0 ] += lng;
		sum[ 1 ] += lat;
		sum[ 2 ]++;
	} );
	return { ...Object.fromEntries( Object.entries( sums ).map( ( [ area, [ lng, lat, n ] ] ) => [ area, [ lng / n, lat / n ] ] ) ), ...centres };
}

const NO_HISTORY = { past: {}, customers: {} };
const total = ( counts ) => Object.values( counts ).reduce( ( sum, n ) => sum + n, 0 );

const escapeHtml = ( text ) => String( text ?? '' ).replace( /[&<>"]/g, ( char ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ char ] ) );

const NO_PLACES = [];
const OWN_PAGE = [ 'leads', 'prospects' ];

/**
 * The territory map. `places` (each { ref, name, note, lat, lng }) are drawn as pins where they
 * are, and the map moves to show them. `leads` (each { kind, postcode, title, sub }) are drawn as markers on the
 * district they came from, limited to `leadKinds`. With `focus` the map opens on the territories
 * it was given, which is how a salesperson sees just their own patch; `showGaps` off leaves
 * out the red hatching for products nobody covers, which is a manager's concern.
 */
export function TerritoryMap( { outlines, territories, people, products, groups, selectedId, onPick, history = NO_HISTORY, leads = [], leadKinds = [ 'hot', 'warm' ], focus = false, showGaps = true, onUnplaced, places = NO_PLACES, onPlace } ) {
	const node = useRef( null );
	const map = useRef( null );
	const features = useRef( null );
	const centres = useRef( null );
	const fitted = useRef( false );
	const latest = useRef( {} );
	const [ ready, setReady ] = useState( false );
	latest.current = { onPick, onPlace, territories, people };

	useEffect( () => {
		if ( ! outlines || map.current ) {
			return undefined;
		}
		const instance = new maplibregl.Map( { container: node.current, style: BASE_STYLE, center: [ -2.6, 54.4 ], zoom: 5, attributionControl: false } );
		instance.addControl( new maplibregl.NavigationControl( { showCompass: false } ), 'top-right' );
		instance.addControl( new maplibregl.AttributionControl( { compact: true, customAttribution: __( 'Postcode outlines: Wikipedia contributors, CC BY-SA', TD ) } ) );
		map.current = instance;
		const popup = new maplibregl.Popup( { closeButton: false, closeOnClick: false } );

		instance.on( 'load', async () => {
			const data = await window.fetch( outlines ).then( ( response ) => response.json() );
			data.features = withRoughAreas( data.features );
			features.current = data.features;
			instance.addSource( 'districts', { type: 'geojson', data, promoteId: 'district' } );
			instance.addLayer( { id: 'district-fill', type: 'fill', source: 'districts', paint: { 'fill-color': [ 'coalesce', [ 'get', 'colour' ], '#ced4da' ], 'fill-opacity': [ 'coalesce', [ 'get', 'opacity' ], 0.15 ] } } );
			instance.addImage( 'no-rep', hatchImage() );
			instance.addLayer( { id: 'district-stripe', type: 'fill', source: 'districts', filter: [ 'has', 'pattern' ], paint: { 'fill-pattern': [ 'get', 'pattern' ], 'fill-opacity': 0.7 } } );
			instance.addLayer( { id: 'district-hatch', type: 'fill', source: 'districts', filter: [ '==', [ 'get', 'norep' ], 1 ], paint: { 'fill-pattern': 'no-rep', 'fill-opacity': 0.75 } } );
			instance.addLayer( { id: 'district-line', type: 'line', source: 'districts', paint: { 'line-color': '#495057', 'line-width': [ 'case', [ '==', [ 'get', 'selected' ], 1 ], 1.6, 0.25 ], 'line-opacity': [ 'case', [ '==', [ 'get', 'selected' ], 1 ], 0.9, 0.35 ] } } );
			instance.addSource( 'borders', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } } );
			instance.addLayer( { id: 'territory-border', type: 'line', source: 'borders', layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: { 'line-color': '#1d2327', 'line-width': [ 'interpolate', [ 'linear' ], [ 'zoom' ], 4, 1.4, 8, 3, 11, 4.5 ] } } );
			instance.addSource( 'history', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } } );
			instance.addLayer( { id: 'history-dots', type: 'circle', source: 'history', paint: {
				'circle-radius': [ 'interpolate', [ 'linear' ], [ 'get', 'count' ], 1, 4, 10, 8, 40, 14 ],
				'circle-color': [ 'case', [ '==', [ 'get', 'kind' ], 'customers' ], '#2b8a3e', '#495057' ],
				'circle-opacity': 0.55,
				'circle-stroke-color': '#ffffff',
				'circle-stroke-width': 1,
			} } );
			instance.addSource( 'leads', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } } );
			instance.addLayer( { id: 'lead-dots', type: 'circle', source: 'leads', paint: {
				'circle-radius': [ 'interpolate', [ 'linear' ], [ 'get', 'count' ], 1, 7, 5, 12, 20, 18 ],
				'circle-color': [ 'case', [ '==', [ 'get', 'kind' ], 'hot' ], '#e03131', '#f08c00' ],
				'circle-stroke-color': [ 'case', [ '>', [ 'get', 'overdue' ], 0 ], '#1d2327', '#ffffff' ],
				'circle-stroke-width': [ 'case', [ '>', [ 'get', 'overdue' ], 0 ], 4, 2.5 ],
			} } );
			instance.addSource( 'places', { type: 'geojson', data: { type: 'FeatureCollection', features: [] } } );
			instance.addLayer( { id: 'place-dots', type: 'circle', source: 'places', paint: { 'circle-radius': [ 'interpolate', [ 'linear' ], [ 'zoom' ], 5, 5, 12, 9 ], 'circle-color': '#0b7285', 'circle-stroke-color': '#ffffff', 'circle-stroke-width': 2 } } );
			const leadPopup = ( event ) => {
				const props = event.features[ 0 ].properties;
				instance.getCanvas().style.cursor = 'pointer';
				popup.setLngLat( event.features[ 0 ].geometry.coordinates ).setHTML( props.html ).addTo( instance );
			};
			instance.on( 'mousemove', 'lead-dots', leadPopup );
			instance.on( 'click', 'lead-dots', leadPopup );
			instance.on( 'mouseleave', 'lead-dots', () => popup.remove() );
			instance.on( 'mousemove', 'history-dots', ( event ) => ! instance.queryRenderedFeatures( event.point, { layers: [ 'lead-dots', 'place-dots' ] } ).length && leadPopup( event ) );
			instance.on( 'mouseleave', 'history-dots', () => popup.remove() );
			instance.on( 'mousemove', 'place-dots', leadPopup );
			instance.on( 'mouseleave', 'place-dots', () => popup.remove() );
			instance.on( 'click', 'place-dots', ( event ) => latest.current.onPlace?.( event.features[ 0 ].properties.ref ) );
			instance.on( 'mousemove', 'district-fill', ( event ) => {
				if ( instance.queryRenderedFeatures( event.point, { layers: [ 'lead-dots', 'place-dots' ] } ).length ) {
					return;
				}
				const props = event.features[ 0 ].properties;
				instance.getCanvas().style.cursor = 'pointer';
				popup.setLngLat( event.lngLat ).setHTML( `<strong>${ props.district }</strong><br>${ props.label || __( 'No territory', TD ) }` ).addTo( instance );
			} );
			instance.on( 'mouseleave', 'district-fill', () => {
				instance.getCanvas().style.cursor = '';
				popup.remove();
			} );
			instance.on( 'click', 'district-fill', ( event ) => {
				if ( instance.queryRenderedFeatures( event.point, { layers: [ 'lead-dots', 'place-dots' ] } ).length ) {
					return;
				}
				const props = event.features[ 0 ].properties;
				latest.current.onPick( props.district, props.area, event.originalEvent.shiftKey );
			} );
			setReady( true );
		} );

		// Keep the map filling its column when the side panel is dragged or the window changes.
		const watcher = new window.ResizeObserver( () => instance.resize() );
		watcher.observe( node.current );

		return () => {
			watcher.disconnect();
			instance.remove();
			map.current = null;
		};
	}, [ outlines ] );

	useEffect( () => {
		if ( ! ready || ! features.current ) {
			return;
		}
		const ownerOf = {};
		const reps = {};
		features.current.forEach( ( feature ) => {
			const owner = owningTerritory( feature.properties.district, territories );
			if ( owner && ! ( owner.id in reps ) ) {
				// One answer per ticked product, then the distinct reps among them.
				const each = products.map( ( slug ) => [ slug, owner.enabled ? repFor( owner, people, slug ) : null ] );
				const distinct = [ ...new Map( each.filter( ( pair ) => pair[ 1 ] ).map( ( pair ) => [ pair[ 1 ].id, pair[ 1 ] ] ) ).values() ];
				let pattern = '';
				if ( distinct.length > 1 ) {
					pattern = 'stripe-' + distinct.map( ( rep ) => rep.id ).join( '-' );
					if ( ! map.current.hasImage( pattern ) ) {
						map.current.addImage( pattern, stripeImage( distinct.map( ( rep ) => repColour( rep, people ) ) ) );
					}
				}
				reps[ owner.id ] = {
					distinct,
					pattern,
					missing: each.some( ( pair ) => ! pair[ 1 ] ),
					lines: each.map( ( pair ) => `${ groups[ pair[ 0 ] ] ? groups[ pair[ 0 ] ] + ': ' : '' }${ pair[ 1 ] ? pair[ 1 ].name : __( 'no rep yet', TD ) }` ).join( '<br>' ),
				};
			}
			const cover = owner ? reps[ owner.id ] : null;
			ownerOf[ feature.properties.district ] = owner ? owner.id : 0;
			feature.properties.colour = cover?.distinct.length ? repColour( cover.distinct[ 0 ], people ) : owner ? '#f1f3f5' : null;
			feature.properties.opacity = owner ? ( cover.distinct.length === 1 ? 0.62 : cover.distinct.length ? 0 : 0.5 ) : null;
			if ( cover?.pattern ) {
				feature.properties.pattern = cover.pattern;
			} else {
				delete feature.properties.pattern;
			}
			feature.properties.norep = showGaps && cover?.missing ? 1 : 0;
			feature.properties.selected = owner && owner.id === selectedId ? 1 : 0;
			feature.properties.label = owner ? `<em>${ owner.name }${ owner.enabled ? '' : ` (${ __( 'off', TD ) })` }</em><br>${ cover.lines }` : '';
		} );
		map.current.getSource( 'districts' ).setData( { type: 'FeatureCollection', features: features.current } );
		map.current.getSource( 'borders' ).setData( territoryBorders( features.current, ownerOf ) );
		if ( focus && ! fitted.current ) {
			const box = [ 180, 90, -180, -90 ];
			features.current.forEach( ( feature ) => {
				if ( ownerOf[ feature.properties.district ] ) {
					const own = districtCentre( feature ).box;
					box[ 0 ] = Math.min( box[ 0 ], own[ 0 ] );
					box[ 1 ] = Math.min( box[ 1 ], own[ 1 ] );
					box[ 2 ] = Math.max( box[ 2 ], own[ 2 ] );
					box[ 3 ] = Math.max( box[ 3 ], own[ 3 ] );
				}
			} );
			if ( box[ 0 ] < box[ 2 ] ) {
				map.current.fitBounds( [ [ box[ 0 ], box[ 1 ] ], [ box[ 2 ], box[ 3 ] ] ], { padding: 40, animate: false } );
				fitted.current = true;
			}
		}
	}, [ ready, territories, people, products.join( ',' ), selectedId ] );

	// Lead markers: one per district, coloured hot if any lead there is hot.
	useEffect( () => {
		if ( ! ready || ! features.current ) {
			return;
		}
		if ( ! centres.current ) {
			centres.current = withAreaCentres( Object.fromEntries( features.current.map( ( feature ) => [ feature.properties.district, districtCentre( feature ).centre ] ) ) );
		}
		const byDistrict = {};
		const unplaced = [];
		leads.filter( ( lead ) => leadKinds.includes( lead.kind ) ).forEach( ( lead ) => {
			// A district with no outline of its own falls back to its area's rough shape, if there is one.
			const exact = outwardOf( lead.postcode );
			const district = centres.current[ exact ] ? exact : ( exact.match( /^[A-Z]+/ ) || [ '' ] )[ 0 ];
			if ( centres.current[ district ] ) {
				( byDistrict[ district ] = byDistrict[ district ] || [] ).push( lead );
			} else {
				unplaced.push( exact );
			}
		} );
		if ( onUnplaced ) {
			const nowhere = unplaced.filter( ( one ) => ! one ).length;
			const unknown = [ ...new Set( unplaced.filter( Boolean ) ) ].sort().join( ', ' );
			onUnplaced( [
				nowhere > 0 && sprintf( /* translators: %d: number of leads */ _n( '%d lead has no UK postcode, so it is only in the list.', '%d leads have no UK postcode, so they are only in the list.', nowhere, TD ), nowhere ),
				unknown && sprintf( /* translators: %s: postcode districts */ __( 'Not on the map (no outline for the district): %s', TD ), unknown ),
			].filter( Boolean ).join( ' ' ) );
		}
		const points = Object.entries( byDistrict ).map( ( [ district, list ] ) => ( {
			type: 'Feature',
			geometry: { type: 'Point', coordinates: centres.current[ district ] },
			properties: {
				count: list.length,
				overdue: list.filter( ( lead ) => lead.overdue ).length,
				kind: list.some( ( lead ) => lead.kind === 'hot' ) ? 'hot' : 'warm',
				html: `<strong>${ escapeHtml( district ) }</strong>` + list.slice( 0, 6 ).map( ( lead ) => `<br><span style="color:${ lead.kind === 'hot' ? '#e03131' : '#b36b00' }">●</span> ${ escapeHtml( lead.title ) }${ lead.overdue ? ` <strong>(${ escapeHtml( __( 'overdue', TD ) ) })</strong>` : '' }${ lead.sub ? `<br><small>${ escapeHtml( lead.sub ) }</small>` : '' }` ).join( '' ) + ( list.length > 6 ? `<br>+${ list.length - 6 }` : '' ),
			},
		} ) );
		map.current.getSource( 'leads' ).setData( { type: 'FeatureCollection', features: points } );
	}, [ ready, leads, leadKinds.join( ',' ) ] );

	useEffect( () => {
		if ( ! ready || ! centres.current ) {
			return;
		}
		const points = [];
		[ 'past', 'customers' ].filter( ( kind ) => leadKinds.includes( kind ) ).forEach( ( kind ) => Object.entries( history[ kind ] ).forEach( ( [ district, count ] ) => {
			const at = centres.current[ district ] || centres.current[ ( district.match( /^[A-Z]+/ ) || [ '' ] )[ 0 ] ];
			if ( at ) {
				const said = kind === 'customers' ? sprintf( /* translators: %d: number of customers */ _n( '%d customer', '%d customers', count, TD ), count ) : sprintf( /* translators: %d: number of past enquiries */ _n( '%d past enquiry', '%d past enquiries', count, TD ), count );
				points.push( { type: 'Feature', geometry: { type: 'Point', coordinates: at }, properties: { kind, count, html: `<strong>${ escapeHtml( district ) }</strong><br>${ escapeHtml( said ) }` } } );
			}
		} ) );
		map.current.getSource( 'history' ).setData( { type: 'FeatureCollection', features: points } );
	}, [ ready, history, leadKinds.join( ',' ) ] );

	useEffect( () => {
		if ( ! ready ) {
			return;
		}
		const placed = places.filter( ( place ) => Number.isFinite( place.lat ) && Number.isFinite( place.lng ) );
		map.current.getSource( 'places' ).setData( { type: 'FeatureCollection', features: placed.map( ( place ) => ( {
			type: 'Feature',
			geometry: { type: 'Point', coordinates: [ place.lng, place.lat ] },
			properties: { ref: place.ref, html: `<strong>${ escapeHtml( place.name ) }</strong>${ place.note ? `<br><small>${ escapeHtml( place.note ) }</small>` : '' }` },
		} ) ) } );
		if ( placed.length ) {
			const lngs = placed.map( ( place ) => place.lng );
			const lats = placed.map( ( place ) => place.lat );
			map.current.fitBounds( [ [ Math.min( ...lngs ), Math.min( ...lats ) ], [ Math.max( ...lngs ), Math.max( ...lats ) ] ], { padding: 60, maxZoom: 12, animate: false } );
		}
	}, [ ready, places ] );

	return <div ref={ node } className="ace-sales__map" />;
}

const REASONS = {
	enquiry: __( 'Asked to be contacted', TD ),
	items: __( 'Large number of items', TD ),
	value: __( 'High order value', TD ),
	public_body: __( 'Council, government or education', TD ),
	new_business: __( 'Not an existing customer', TD ),
	repeat_views: __( 'Repeat product views', TD ),
	past_record: __( 'Added from past records', TD ),
	unpaid_order: __( 'Started an order but did not pay', TD ),
	has_link: __( 'Mentions a web address, so check it is not a sales pitch', TD ),
	ordered_since: __( 'Has ordered since', TD ),
	place_order: __( 'Postcode taken from their order', TD ),
	place_company: __( 'Postcode is the company’s registered office', TD ),
	place_town: __( 'Place estimated from the town', TD ),
	needs_review: __( 'Weak company match: check before contacting', TD ),
	prospect: __( 'Suggested: they have not been in touch', TD ),
	api: __( 'Sent in from another system', TD ),
};

function CatalogueList( { title, help, rows, onChange } ) {
	const update = ( index, change ) => onChange( rows.map( ( row, at ) => ( at === index ? { ...row, ...change } : row ) ) );
	return (
		<>
			<h4>{ title }</h4>
			<p className="ace-sales__hint">{ help }</p>
			{ rows.map( ( row, index ) => (
				<div key={ index } className="ace-sales__assignment">
					<TextControl __nextHasNoMarginBottom label={ __( 'Name', TD ) } value={ row.label } onChange={ ( label ) => update( index, { label } ) } />
					<TextControl __nextHasNoMarginBottom label={ __( 'Words that identify it', TD ) } help={ __( 'Separate with commas. Matched against product names, the page and the enquiry text.', TD ) } value={ Array.isArray( row.keywords ) ? row.keywords.join( ', ' ) : row.keywords } onChange={ ( keywords ) => update( index, { keywords } ) } />
					<Button variant="link" isDestructive onClick={ () => onChange( rows.filter( ( item, at ) => at !== index ) ) }>{ __( 'Remove', TD ) }</Button>
				</div>
			) ) }
			<Button variant="secondary" onClick={ () => onChange( [ ...rows, { slug: '', label: '', keywords: '' } ] ) }>{ __( 'Add', TD ) }</Button>
		</>
	);
}

function CataloguePanel( { catalogue, shopBrands, busy, onSave } ) {
	const [ form, setForm ] = useState( catalogue );
	const missing = shopBrands.filter( ( name ) => ! form.brands.some( ( row ) => row.label.toLowerCase() === name.toLowerCase() ) );
	return (
		<div className="ace-sales__form">
			<CatalogueList title={ __( 'Product types', TD ) } help={ __( 'The kinds of product a salesperson can be responsible for. Leave empty if everyone sells everything.', TD ) } rows={ form.groups } onChange={ ( groups ) => setForm( { ...form, groups } ) } />
			<CatalogueList title={ __( 'Brands', TD ) } help={ __( 'Add brands when different people look after different brands. Leave empty if they do not.', TD ) } rows={ form.brands } onChange={ ( brands ) => setForm( { ...form, brands } ) } />
			{ !! missing.length && (
				<Button variant="tertiary" onClick={ () => setForm( { ...form, brands: [ ...form.brands, ...missing.map( ( label ) => ( { slug: '', label, keywords: '' } ) ) ] } ) }>
					{ sprintf( /* translators: %d: number of brands */ __( 'Add the %d brands from the shop', TD ), missing.length ) }
				</Button>
			) }
			<SelectControl
				__nextHasNoMarginBottom
				label={ __( 'Brand to assume on this site', TD ) }
				help={ __( 'Used when a lead does not say which brand it is about. Set it on a site that sells one brand.', TD ) }
				value={ form.default_brand || '' }
				options={ [ { value: '', label: __( 'None', TD ) }, ...form.brands.filter( ( row ) => row.slug ).map( ( row ) => ( { value: row.slug, label: row.label } ) ) ] }
				onChange={ ( value ) => setForm( { ...form, default_brand: value } ) }
			/>
			<Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => onSave( form ).then( ( next ) => next?.catalogue && setForm( next.catalogue ) ) }>{ __( 'Save product types and brands', TD ) }</Button>
		</div>
	);
}

const NO_FILTERS = { status: 'new', kind: '', person: '', group: '', brand: '', territory: '', search: '' };

// Spreadsheets treat a leading =, +, - or @ as a formula, so those cells are quoted with a leading apostrophe.
const csvCell = ( value ) => {
	const text = String( value ?? '' );
	return `"${ ( /^[=+\-@]/.test( text ) ? `'${ text }` : text ).replace( /"/g, '""' ) }"`;
};

const WRONG_NOTES = [
	[ 'different_company', __( 'It was a different company', TD ) ],
	[ 'is_isp', __( 'It is an internet or hosting provider', TD ) ],
	[ 'is_personal', __( 'It was a private individual', TD ) ],
	[ 'moved', __( 'The company has moved', TD ) ],
	[ 'closed', __( 'The company has closed', TD ) ],
];

/** Why a visit was linked to a company, and the chance to say whether that is right. */
function MatchEvidence( { lead, review, label, busy, when, onVerdict } ) {
	const [ asking, setAsking ] = useState( false );
	const [ reason, setReason ] = useState( WRONG_NOTES[ 0 ][ 0 ] );
	const { match } = lead;
	const company = lead.contact_company || __( 'an unnamed company', TD );
	const facts = [
		match.provider && sprintf( /* translators: %s: where the match came from */ __( 'Matched by: %s', TD ), match.provider ),
		label && sprintf( /* translators: %s: how sure the match is */ __( 'Match strength: %s', TD ), label ),
		match.expires_at && sprintf( match.expired ? /* translators: %s: date */ __( 'Answer ran out: %s', TD ) : /* translators: %s: date */ __( 'Answer good until: %s', TD ), when( match.expires_at ) ),
		match.declared_at && sprintf( /* translators: %s: date */ __( 'Someone on this connection gave this company name: %s', TD ), when( match.declared_at ) ),
		match.premises && sprintf( /* translators: %s: address */ __( 'Premises: %s', TD ), match.premises ),
	].filter( Boolean );
	return (
		<div className={ `ace-sales__review${ review || match.conflict ? '' : ' is-quiet' }` } role="group" aria-label={ __( 'Company match', TD ) }>
			<strong>{ match.verdict === 'right' ? __( 'Marked as the right company', TD ) : match.verdict === 'wrong' ? __( 'Marked as the wrong company', TD ) : sprintf( /* translators: %s: company name */ __( 'Is %s the right company?', TD ), company ) }</strong>
			{ review && <span>{ __( 'Nobody has been alerted about this lead yet.', TD ) }</span> }
			<ul className="ace-sales__facts">{ facts.map( ( fact ) => <li key={ fact }>{ fact }</li> ) }</ul>
			{ match.conflict && <span className="ace-sales__conflict">{ sprintf( /* translators: %s: company name */ __( 'Does not agree: someone on this connection said they were from %s.', TD ), match.conflict ) }</span> }
			{ match.credits.length > 0 && <span className="ace-sales__hint">{ match.credits.join( ' ' ) }</span> }
			{ ! match.verdict && ! asking && (
				<div className="ace-sales__actions">
					<Button variant={ review ? 'primary' : 'secondary' } disabled={ busy } onClick={ () => onVerdict( { match: 'right' }, __( 'Marked as the right company.', TD ) ) }>{ __( 'Right company', TD ) }</Button>
					<Button variant="secondary" disabled={ busy } onClick={ () => setAsking( true ) }>{ __( 'Wrong company', TD ) }</Button>
				</div>
			) }
			{ ! match.verdict && asking && (
				<>
					<SelectControl __nextHasNoMarginBottom label={ __( 'What is wrong with it?', TD ) } help={ __( 'This closes the lead and takes the company off visits from the same connection.', TD ) } value={ reason } options={ WRONG_NOTES.map( ( [ value, text ] ) => ( { value, label: text } ) ) } onChange={ setReason } />
					<div className="ace-sales__actions">
						<Button variant="primary" isDestructive disabled={ busy } isBusy={ busy } onClick={ () => onVerdict( { match: 'wrong', match_note: reason }, __( 'Lead closed as the wrong company.', TD ) ) }>{ __( 'Remove the match', TD ) }</Button>
						<Button variant="tertiary" disabled={ busy } onClick={ () => setAsking( false ) }>{ __( 'Cancel', TD ) }</Button>
					</div>
				</>
			) }
		</div>
	);
}

/** The rules for contacting a business that has not been in touch, and a line saying where it was found. */
function ContactGuide( { guide } ) {
	const [ copied, setCopied ] = useState( false );
	const copy = async () => {
		try {
			await navigator.clipboard.writeText( guide.line );
			setCopied( true );
		} catch ( failure ) {
			setCopied( false );
		}
	};
	return (
		<details className="ace-sales__history">
			<summary>{ __( 'Before you contact them', TD ) }</summary>
			<ul className="ace-sales__facts">{ guide.rules.map( ( rule ) => <li key={ rule }>{ rule }</li> ) }</ul>
			<TextareaControl __nextHasNoMarginBottom hidden={ ! guide.line } readOnly rows={ 7 } label={ __( 'Put this in your first message', TD ) } value={ guide.line } onChange={ () => {} } />
			<Button variant="secondary" onClick={ copy }>{ copied ? __( 'Copied', TD ) : __( 'Copy', TD ) }</Button>
		</details>
	);
}

/** What to look for: where, which kinds of business, and what makes one worth contacting. */
function ProspectChoices( { setup, hasTerritories, busy, onSave, onCancel } ) {
	const { choices } = setup;
	const [ draft, setDraft ] = useState( () => ( {
		...setup.settings,
		where: setup.settings.where === 'territories' && ! hasTerritories ? ( setup.settings.areas.length ? 'areas' : 'everywhere' ) : setup.settings.where,
		areas: setup.settings.areas.join( ', ' ),
	} ) );
	const setReason = ( id, change ) => {
		const reasons = { ...draft.reasons };
		if ( change ) {
			reasons[ id ] = { ...reasons[ id ], ...change };
		} else {
			delete reasons[ id ];
		}
		setDraft( { ...draft, reasons } );
	};
	return (
		<div className="ace-sales__form">
			<h3>{ __( 'What to look for', TD ) }</h3>
			<SelectControl
				__nextHasNoMarginBottom
				label={ __( 'Where', TD ) }
				value={ draft.where }
				options={ [
					{ value: 'territories', label: __( 'Our sales territories', TD ), disabled: ! hasTerritories },
					{ value: 'areas', label: __( 'Postcodes I choose', TD ) },
					{ value: 'everywhere', label: __( 'The whole UK', TD ) },
				] }
				onChange={ ( where ) => setDraft( { ...draft, where } ) }
			/>
			{ draft.where === 'areas' && <TextControl __nextHasNoMarginBottom label={ __( 'Postcode areas or districts', TD ) } help={ __( 'For example: S, DN1, LS10', TD ) } value={ draft.areas } onChange={ ( areas ) => setDraft( { ...draft, areas } ) } /> }
			<fieldset>
				<legend>{ __( 'Worth contacting when', TD ) }</legend>
				{ choices.reasons.map( ( reason ) => {
					const picked = draft.reasons[ reason.id ];
					return (
						<div key={ reason.id } className="ace-sales__choice">
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ reason.label }
								help={ reason.help }
								checked={ !! picked }
								onChange={ ( on ) => setReason( reason.id, on ? { within_days: reason.within_days || 90, weight: reason.weight, limit: reason.limit?.default ?? null, required: false, words: [] } : null ) }
							/>
							{ picked && (
								<div className="ace-sales__choiceset">
									{ reason.words && <TextControl __nextHasNoMarginBottom className="ace-sales__words" label={ reason.words.label } help={ reason.words.help } value={ Array.isArray( picked.words ) ? picked.words.join( ', ' ) : picked.words || '' } onChange={ ( words ) => setReason( reason.id, { words } ) } /> }
									{ reason.limit && <TextControl __nextHasNoMarginBottom type="number" min={ reason.limit.min } max={ reason.limit.max } label={ reason.limit.label } value={ picked.limit ?? '' } onChange={ ( limit ) => setReason( reason.id, { limit } ) } /> }
									{ !! reason.within_days && <TextControl __nextHasNoMarginBottom type="number" min={ 1 } label={ __( 'In the last (days)', TD ) } value={ picked.within_days } onChange={ ( days ) => setReason( reason.id, { within_days: days } ) } /> }
									<SelectControl __nextHasNoMarginBottom label={ __( 'How much it matters', TD ) } value={ [ 2, 5 ].find( ( step ) => picked.weight <= step ) || 10 } options={ [ { value: 2, label: __( 'A little', TD ) }, { value: 5, label: __( 'Quite a lot', TD ) }, { value: 10, label: __( 'Most', TD ) } ] } onChange={ ( weight ) => setReason( reason.id, { weight: Number( weight ) } ) } />
									<CheckboxControl __nextHasNoMarginBottom label={ __( 'Only show businesses with this', TD ) } checked={ !! picked.required } onChange={ ( required ) => setReason( reason.id, { required } ) } />
								</div>
							) }
						</div>
					);
				} ) }
			</fieldset>
			{ choices.types.length > 0 && (
				<fieldset>
					<legend>{ __( 'Kinds of business (none ticked means all)', TD ) }</legend>
					<div className="ace-sales__kinds">
						{ choices.types.map( ( type ) => <CheckboxControl __nextHasNoMarginBottom key={ type } label={ type } checked={ draft.types.includes( type ) } onChange={ ( on ) => setDraft( { ...draft, types: on ? [ ...draft.types, type ] : draft.types.filter( ( one ) => one !== type ) } ) } /> ) }
					</div>
				</fieldset>
			) }
			<fieldset>
				<legend>{ __( 'Contacting them', TD ) }</legend>
				<CheckboxControl __nextHasNoMarginBottom label={ __( 'Show the contact rules and a line saying where we found them', TD ) } help={ __( 'Appears on each business once both boxes below are filled in. A guide for your team, not legal advice.', TD ) } checked={ !! draft.contact?.on } onChange={ ( on ) => setDraft( { ...draft, contact: { ...draft.contact, on } } ) } />
				{ draft.contact?.on && (
					<>
						<TextControl __nextHasNoMarginBottom label={ __( 'Your postal address', TD ) } value={ draft.contact.address || '' } onChange={ ( address ) => setDraft( { ...draft, contact: { ...draft.contact, address } } ) } />
						<TextControl __nextHasNoMarginBottom type="url" label={ __( 'Link to your privacy policy', TD ) } value={ draft.contact.privacy_url || '' } onChange={ ( url ) => setDraft( { ...draft, contact: { ...draft.contact, privacy_url: url } } ) } />
					</>
				) }
			</fieldset>
			{ setup.set_aside.length > 0 && (
				<details>
					<summary>{ sprintf( /* translators: %d: number of businesses */ __( 'Set aside (%d)', TD ), setup.set_aside.length ) }</summary>
					<ul className="ace-sales__facts">
						{ setup.set_aside.map( ( one ) => <li key={ one.ref }>{ one.name } <Button variant="link" disabled={ busy } onClick={ () => onSave( null, one ) }>{ __( 'Put back', TD ) }</Button></li> ) }
					</ul>
				</details>
			) }
			<div className="ace-sales__actions">
				<Button variant="primary" isBusy={ busy } disabled={ busy || ! Object.keys( draft.reasons ).length || choices.reasons.some( ( one ) => one.words && draft.reasons[ one.id ] && ! String( draft.reasons[ one.id ].words || '' ).trim() ) || ( draft.where === 'areas' && ! draft.areas.trim() ) } onClick={ () => onSave( draft ) }>{ __( 'Find businesses', TD ) }</Button>
				{ onCancel && <Button variant="tertiary" disabled={ busy } onClick={ onCancel }>{ __( 'Cancel', TD ) }</Button> }
			</div>
		</div>
	);
}

/** Businesses worth contacting, strongest case first, each with the facts that put it there. */
function ProspectsPanel( { hasTerritories, chosen, onPlaces } ) {
	const [ list, setList ] = useState( null );
	const [ setup, setSetup ] = useState( null );
	const [ choosing, setChoosing ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( null );
	const rows = useRef( {} );
	const items = list?.items;

	const work = async ( job ) => {
		setBusy( true );
		setError( '' );
		try {
			return await job();
		} catch ( failure ) {
			setError( failure.message || __( 'That did not work. Try again.', TD ) );
			return null;
		} finally {
			setBusy( false );
		}
	};
	const load = ( offset = 0 ) => work( async () => {
		const next = await api( `/admin/sales/prospects?offset=${ offset }` );
		setList( ( had ) => ( offset && had ? { ...next, items: [ ...had.items, ...next.items.filter( ( one ) => ! had.items.some( ( old ) => old.ref === one.ref ) ) ] } : next ) );
		return next;
	} );
	const choose = () => work( async () => {
		setSetup( await api( '/admin/sales/prospects/settings' ) );
		setChoosing( true );
	} );
	useEffect( () => {
		load().then( ( next ) => [ 'not_set_up', 'no_area' ].includes( next?.state ) && choose() );
	}, [] );
	useEffect( () => {
		onPlaces( ( items || [] ).map( ( one ) => ( { ref: one.ref, name: one.name, note: one.reasons[ 0 ], lat: one.lat, lng: one.lng } ) ) );
	}, [ items ] );
	useEffect( () => {
		rows.current[ chosen ]?.scrollIntoView( { block: 'center' } );
		rows.current[ chosen ]?.focus( { preventScroll: true } );
	}, [ chosen ] );

	const save = ( draft, back ) => work( async () => {
		if ( back ) {
			await api( '/admin/sales/prospects', 'PUT', { status: 'back', item: { ref: back.ref } } );
			setSetup( await api( '/admin/sales/prospects/settings' ) );
		} else {
			setSetup( await api( '/admin/sales/prospects/settings', 'POST', draft ) );
			setChoosing( false );
			setDone( null );
		}
		setList( await api( '/admin/sales/prospects' ) );
	} );
	const mark = ( item, status ) => work( async () => {
		await api( '/admin/sales/prospects', 'PUT', { status, item } );
		setList( ( had ) => ( { ...had, items: had.items.filter( ( one ) => one.ref !== item.ref ) } ) );
		setDone( { item, status } );
	} );
	const undo = () => work( async () => {
		await api( '/admin/sales/prospects', 'PUT', { status: 'back', item: { ref: done.item.ref } } );
		setList( ( had ) => ( { ...had, items: [ done.item, ...had.items ] } ) );
		setDone( null );
	} );
	const strength = ( score ) => ( score >= 70 ? __( 'Strong', TD ) : score >= 40 ? __( 'Good', TD ) : __( 'Possible', TD ) );

	if ( choosing && setup ) {
		return (
			<>
				{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
				<ProspectChoices key={ setup.set_aside.length } setup={ setup } hasTerritories={ hasTerritories } busy={ busy } onSave={ save } onCancel={ list?.state === 'ok' || list?.state === 'error' ? () => setChoosing( false ) : null } />
			</>
		);
	}
	return (
		<div className="ace-sales__prospects">
			<div className="ace-sales__actions">
				<h3>{ __( 'Businesses to contact', TD ) }</h3>
				<Button variant="secondary" disabled={ busy } onClick={ choose }>{ __( 'Change what to look for', TD ) }</Button>
			</div>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ list?.state === 'error' && <Notice status="warning" isDismissible={ false }>{ list.message }</Notice> }
			{ done && (
				<p role="status">
					{ sprintf( done.status === 'blocked' ? /* translators: %s: business name */ __( '%s will not be suggested again.', TD ) : done.status === 'lead' ? /* translators: %s: business name */ __( '%s is now in Leads.', TD ) : /* translators: %s: business name */ __( '%s has been set aside.', TD ), done.item.name ) }{ ' ' }
					{ done.status === 'dismissed' && <Button variant="link" disabled={ busy } onClick={ undo }>{ __( 'Undo', TD ) }</Button> }
				</p>
			) }
			{ ! list && ! error && <Spinner /> }
			{ list?.state === 'ok' && ! items.length && ! list.more && <p>{ __( 'Nothing matches. Try more reasons, a longer time or a wider area.', TD ) }</p> }
			{ items?.length > 0 && <p className="ace-sales__hint">{ __( 'These businesses have not been in touch. Check your phone and email marketing rules before contacting them.', TD ) }</p> }
			<ul className="ace-sales__prospectlist">
				{ ( items || [] ).map( ( item ) => (
					<li key={ item.ref } ref={ ( node ) => ( rows.current[ item.ref ] = node ) } tabIndex={ -1 } className={ chosen === item.ref ? 'is-chosen' : '' }>
						<strong>{ item.name }</strong> <span className="ace-sales__badge">{ strength( item.score ) }</span>
						{ item.known && <span className="ace-sales__badge">{ item.known === 'lead' ? __( 'Same name as a lead', TD ) : __( 'Same name as a visitor', TD ) }</span> }
						<span className="ace-sales__hint">{ [ item.type, item.address, item.postcode ].filter( Boolean ).join( ' · ' ) }</span>
						<ul className="ace-sales__facts">{ item.reasons.map( ( reason ) => <li key={ reason }>{ reason }</li> ) }</ul>
						{ item.contact && <ContactGuide guide={ item.contact } /> }
						<div className="ace-sales__actions">
							<Button variant="primary" disabled={ busy } onClick={ () => mark( item, 'lead' ) }>{ __( 'Add to leads', TD ) }</Button>
							<Button variant="secondary" disabled={ busy } onClick={ () => mark( item, 'dismissed' ) }>{ __( 'Set aside', TD ) }</Button>
							<Button variant="tertiary" isDestructive disabled={ busy } onClick={ () => window.confirm( sprintf( /* translators: %s: business name */ __( 'Never suggest %s again? This cannot be undone.', TD ), item.name ) ) && mark( item, 'blocked' ) }>{ __( 'Do not contact', TD ) }</Button>
							{ item.url && <Button variant="link" href={ item.url } target="_blank" rel="noreferrer noopener" aria-label={ sprintf( /* translators: %s: business name */ __( 'Read the notice from %s (opens in a new tab)', TD ), item.name ) }>{ __( 'Read the notice', TD ) }</Button> }
							<Button variant="link" href={ `https://www.google.com/search?q=${ encodeURIComponent( `${ item.name } ${ item.postcode }` ) }` } target="_blank" rel="noreferrer noopener" aria-label={ sprintf( /* translators: %s: business name */ __( 'Search the web for %s (opens in a new tab)', TD ), item.name ) }>{ __( 'Search the web', TD ) }</Button>
						</div>
					</li>
				) ) }
			</ul>
			{ list?.more && <Button variant="secondary" isBusy={ busy } disabled={ busy } onClick={ () => load( list.next ) }>{ __( 'Show more', TD ) }</Button> }
			{ list?.credits?.length > 0 && <p className="ace-sales__hint">{ list.credits.join( ' ' ) }</p> }
		</div>
	);
}

/** How often each source of company matches turns out right. */
function AccuracyPanel() {
	const [ days, setDays ] = useState( 90 );
	const [ rows, setRows ] = useState( null );
	const [ failed, setFailed ] = useState( '' );
	useEffect( () => {
		let current = true;
		setRows( null );
		setFailed( '' );
		api( `/admin/sales/accuracy?days=${ days }` ).then( ( next ) => current && setRows( next ) ).catch( ( failure ) => current && setFailed( failure.message || __( 'The figures could not be loaded.', TD ) ) );
		return () => {
			current = false;
		};
	}, [ days ] );
	const levels = { confirmed: __( 'Confirmed', TD ), likely: __( 'Likely', TD ), weak: __( 'Weak', TD ), unknown: __( 'Unknown', TD ) };
	return (
		<div className="ace-sales__form">
			<h3>{ __( 'How accurate company matches are', TD ) }</h3>
			<p className="ace-sales__hint">{ __( 'A match is checked when you mark it right or wrong, or when the visitor later says who they are. Answers counts named answers still held, including any that have run out. A share is shown once 10 matches have been checked.', TD ) }</p>
			<SelectControl __nextHasNoMarginBottom label={ __( 'Matches from', TD ) } value={ days } options={ [ { value: 30, label: __( 'The last 30 days', TD ) }, { value: 90, label: __( 'The last 90 days', TD ) }, { value: 365, label: __( 'The last year', TD ) } ] } onChange={ ( value ) => setDays( Number( value ) ) } />
			{ failed && <Notice status="error" isDismissible={ false }>{ failed }</Notice> }
			{ ! rows && ! failed && <Spinner /> }
			{ rows && ! rows.length && <p>{ __( 'No company matches in this time.', TD ) }</p> }
			{ rows && rows.length > 0 && (
				<div className="ace-sales__tablewrap" role="region" aria-label={ __( 'How accurate company matches are', TD ) } tabIndex={ 0 }>
					<table className="ace-sales__report">
						<thead><tr>{ [ __( 'Matched by', TD ), __( 'Strength', TD ), __( 'Share right', TD ), __( 'Checked', TD ), __( 'Right', TD ), __( 'Wrong', TD ), __( 'Answers', TD ), __( 'Run out', TD ) ].map( ( heading ) => <th key={ heading } scope="col">{ heading }</th> ) }</tr></thead>
						<tbody>
							{ rows.map( ( row ) => {
								const right = row.staff_right + row.declared_right;
								const checked = right + row.staff_wrong + row.declared_wrong;
								return (
									<tr key={ row.provider + row.certainty }>
										<th scope="row">{ row.provider }</th><td>{ levels[ row.certainty ] || row.certainty }</td>
										<td>{ checked >= 10 ? `${ Math.round( ( right / checked ) * 100 ) }%` : __( 'Too few', TD ) }</td>
										<td>{ checked }</td><td>{ right }</td><td>{ checked - right }</td>
										<td>{ row.answers }</td><td>{ row.expired }</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
				</div>
			) }
		</div>
	);
}

function ReportPanel() {
	const [ days, setDays ] = useState( 30 );
	const [ report, setReport ] = useState( null );
	const [ failed, setFailed ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	useEffect( () => {
		let current = true;
		setReport( null );
		setFailed( '' );
		api( `/admin/sales/report?days=${ days }` ).then( ( next ) => current && setReport( next ) ).catch( ( failure ) => current && setFailed( failure.message || __( 'The report could not be loaded.', TD ) ) );
		return () => {
			current = false;
		};
	}, [ days, attempt ] );
	const money = ( value ) => Number( value ).toLocaleString( undefined, { style: 'currency', currency: 'GBP', maximumFractionDigits: 0 } );
	const table = ( title, first, rows ) => (
		<>
			<h3>{ title }</h3>
			<div className="ace-sales__tablewrap" role="region" aria-label={ title } tabIndex={ 0 }>
				<table className="ace-sales__report" aria-label={ title }>
					<thead><tr>{ [ first, __( 'Leads', TD ), __( 'Hot', TD ), __( 'Replied', TD ), __( 'Reply time', TD ), __( 'Won', TD ), __( 'Lost', TD ), __( 'Waiting', TD ), __( 'Won value', TD ) ].map( ( heading ) => <th key={ heading } scope="col">{ heading }</th> ) }</tr></thead>
					<tbody>
						{ rows.map( ( row ) => (
							<tr key={ row.id }>
								<th scope="row">{ row.name }</th><td>{ row.leads }</td><td>{ row.hot }</td><td>{ row.replied }</td>
								<td>{ row.reply_hours === null ? '–' : sprintf( /* translators: %s: hours */ __( '%s h', TD ), row.reply_hours ) }</td>
								<td>{ row.won }</td><td>{ row.lost }</td>
								<td>{ row.waiting }{ row.overdue > 0 && <span className="ace-sales__badge is-overdue">{ sprintf( /* translators: %d: overdue leads */ __( '%d overdue', TD ), row.overdue ) }</span> }</td>
								<td>{ row.won_value > 0 ? money( row.won_value ) : '–' }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</>
	);
	return (
		<div className="ace-sales__form">
			<SelectControl __nextHasNoMarginBottom label={ __( 'Leads received in', TD ) } value={ days } options={ [ { value: 7, label: __( 'The last 7 days', TD ) }, { value: 30, label: __( 'The last 30 days', TD ) }, { value: 90, label: __( 'The last 90 days', TD ) }, { value: 365, label: __( 'The last year', TD ) } ] } onChange={ ( value ) => setDays( Number( value ) ) } />
			<p className="ace-sales__hint">{ __( 'Reply time is the average number of hours from a lead arriving to it being marked contacted, won or lost.', TD ) }</p>
			{ failed && <Notice status="error" isDismissible={ false } actions={ [ { label: __( 'Try again', TD ), onClick: () => setAttempt( attempt + 1 ) } ] }>{ failed }</Notice> }
			{ ! report && ! failed && <Spinner /> }
			{ report && (
				<>
					<div className="ace-sales__stats">
						{ [ [ __( 'Leads', TD ), report.total.leads, report.previous.leads ], [ __( 'Won', TD ), report.total.won, report.previous.won ], [ __( 'Lost', TD ), report.total.lost, report.previous.lost ], [ __( 'Still waiting', TD ), report.total.waiting, null ], [ __( 'Reply time', TD ), report.total.reply_hours === null ? '–' : `${ report.total.reply_hours } h`, report.previous.reply_hours === null ? null : `${ report.previous.reply_hours } h` ], [ __( 'Won value', TD ), money( report.total.won_value ), money( report.previous.won_value ) ] ].map( ( [ label, value, before ] ) => (
							<div key={ label }><span>{ label }</span><strong>{ value }</strong>{ before !== null && <small>{ sprintf( /* translators: %s: the figure for the period before */ __( 'before: %s', TD ), before ) }</small> }</div>
						) ) }
					</div>
					{ ! report.total.leads && <p>{ __( 'No leads in this period.', TD ) }</p> }
					{ report.total.leads > 0 && table( __( 'By salesperson', TD ), __( 'Salesperson', TD ), report.people ) }
					{ report.total.leads > 0 && table( __( 'By area', TD ), __( 'Area', TD ), report.areas ) }
					<p className="ace-sales__hint">{ __( '“Before” is the same length of time immediately before this period. The weekly email to the manager is switched on under Leads, Lead settings.', TD ) }</p>
				</>
			) }
		</div>
	);
}

function LeadsPanel( { people, groups, brands, territories = [], defaults, webhook, onSaveDefaults, busy, openAccount } ) {
	const [ hook, setHook ] = useState( webhook || { url: '', secret: '', log: [] } );
	const [ hookUrl, setHookUrl ] = useState( webhook?.url || '' );
	const [ hookBusy, setHookBusy ] = useState( false );
	const saveHook = ( path, body ) => {
		setHookBusy( true );
		return api( path, 'POST', body ).then( setHook ).catch( ( failure ) => setFailed( failure.message ) ).finally( () => setHookBusy( false ) );
	};
	const [ state, setState ] = useState( null );
	const [ filters, setFilters ] = useState( NO_FILTERS );
	const [ open, setOpen ] = useState( 0 );
	// Unsaved notes are kept per lead, so opening another card or a failed save never loses one.
	const [ drafts, setDrafts ] = useState( {} );
	const [ saving, setSaving ] = useState( 0 );
	const [ loading, setLoading ] = useState( false );
	const [ said, setSaid ] = useState( '' );
	const request = useRef( 0 );
	const [ form, setForm ] = useState( defaults );
	const [ showDefaults, setShowDefaults ] = useState( false );
	const [ failed, setFailed ] = useState( '' );
	const query = Object.entries( filters ).filter( ( [ , value ] ) => value !== '' ).map( ( [ key, value ] ) => ( [ 'won', 'lost' ].includes( value ) && key === 'status' ? `outcome=${ value }` : `${ key }=${ encodeURIComponent( value ) }` ) ).join( '&' );
	const load = () => {
		// A slow earlier search must not overwrite a later one.
		const mine = ++request.current;
		setLoading( true );
		return api( `/admin/sales/leads${ query ? `?${ query }` : '' }` )
			.then( ( next ) => {
				if ( mine === request.current ) {
					setFailed( '' );
					setStale( false );
					setState( next );
				}
			} )
			.catch( ( failure ) => {
				if ( mine === request.current ) {
					setFailed( failure.message || __( 'The leads could not be loaded.', TD ) );
					setStale( true );
					setState( ( had ) => had || { leads: [], counts: [] } );
				}
			} )
			.finally( () => mine === request.current && setLoading( false ) );
	};
	const [ stale, setStale ] = useState( false );
	useEffect( () => {
		// Wait for a pause in typing before searching.
		const timer = setTimeout( load, filters.search ? 300 : 0 );
		return () => clearTimeout( timer );
	}, [ query ] );
	const set = ( key ) => ( value ) => setFilters( { ...filters, [ key ]: value } );
	const draft = ( id ) => drafts[ id ] || '';
	const setDraft = ( id, text ) => setDrafts( ( had ) => ( { ...had, [ id ]: text } ) );
	// Saves a change; the note typed on that lead is cleared only once the save has worked.
	const update = async ( id, change, done = __( 'Saved.', TD ) ) => {
		setSaving( id );
		setSaid( '' );
		try {
			await api( `/admin/sales/leads/${ id }`, 'PUT', change );
			if ( change.note ) {
				setDraft( id, '' );
			}
			setSaid( done );
			await load();
		} catch ( failure ) {
			setFailed( failure.message || __( 'That change could not be saved. Nothing was lost, try again.', TD ) );
		}
		setSaving( 0 );
	};
	const [ historyFor, setHistoryFor ] = useState( 0 );
	const toAccount = async ( lead ) => {
		if ( Number( lead.company_id ) > 0 ) {
			openAccount( lead.company_id );
			return;
		}
		setSaving( lead.id );
		try {
			openAccount( ( await api( '/admin/accounts', 'POST', { lead_id: Number( lead.id ) } ) ).id );
		} catch ( failure ) {
			setFailed( failure.message );
		}
		setSaving( 0 );
	};
	const names = Object.fromEntries( people.map( ( one ) => [ one.id, one.name ] ) );
	const pick = ( map, any ) => [ { value: '', label: any }, ...Object.entries( map ).map( ( [ value, label ] ) => ( { value, label } ) ) ];
	const statusLabel = ( lead ) => {
		if ( lead.outcome === 'won' ) {
			return __( 'Won', TD );
		}
		if ( lead.outcome === 'lost' ) {
			return __( 'Lost', TD );
		}
		return { new: __( 'Waiting', TD ), contacted: __( 'Contacted', TD ), closed: __( 'Closed', TD ) }[ lead.status ] || lead.status;
	};
	const when = ( utc ) => {
		const at = new Date( `${ utc.replace( ' ', 'T' ) }Z` );
		return at.toLocaleString( undefined, { day: 'numeric', month: 'short', ...( at.getFullYear() === new Date().getFullYear() ? { hour: '2-digit', minute: '2-digit' } : { year: 'numeric' } ) } );
	};
	const downloadCsv = () => {
		const head = [ 'Received', 'Kind', 'Status', 'Salesperson', 'Company', 'Name', 'Email', 'Phone', 'Postcode', 'Product type', 'Brand', 'Items', 'Value', 'Summary', 'Notes' ];
		const rows = state.leads.map( ( lead ) => [ lead.created_at, lead.kind, lead.outcome || lead.status, names[ lead.person_id ] || '', lead.contact_company, lead.contact_name, lead.contact_email, lead.contact_phone, lead.postcode, groups[ lead.product_group ] || lead.product_group, brands[ lead.brand ] || lead.brand, lead.item_count, lead.order_total, lead.summary, lead.notes.map( ( one ) => one.text ).join( ' | ' ) ] );
		const link = document.createElement( 'a' );
		link.href = URL.createObjectURL( new Blob( [ '\ufeff' + [ head, ...rows ].map( ( row ) => row.map( csvCell ).join( ',' ) ).join( '\r\n' ) ], { type: 'text/csv' } ) );
		link.download = `leads-${ new Date().toISOString().slice( 0, 10 ) }.csv`;
		link.click();
		URL.revokeObjectURL( link.href );
	};
	if ( ! state ) {
		return <Spinner />;
	}
	const filtered = JSON.stringify( filters ) !== JSON.stringify( NO_FILTERS );
	return (
		<div className="ace-sales__form">
			<div className="ace-sales__filters">
				<TextControl __nextHasNoMarginBottom type="search" className="ace-sales__search" label={ __( 'Search', TD ) } placeholder={ __( 'Company, name, email or postcode', TD ) } value={ filters.search } onChange={ set( 'search' ) } />
				<SelectControl __nextHasNoMarginBottom label={ __( 'Status', TD ) } value={ filters.status } options={ [ { value: 'new', label: __( 'Waiting for a reply', TD ) }, { value: 'contacted', label: __( 'Contacted', TD ) }, { value: 'won', label: __( 'Won', TD ) }, { value: 'lost', label: __( 'Lost', TD ) }, { value: 'closed', label: __( 'All closed', TD ) }, { value: '', label: __( 'All', TD ) } ] } onChange={ set( 'status' ) } />
				<SelectControl __nextHasNoMarginBottom label={ __( 'Hot or warm', TD ) } value={ filters.kind } options={ [ { value: '', label: __( 'Both', TD ) }, { value: 'hot', label: __( 'Hot', TD ) }, { value: 'warm', label: __( 'Warm', TD ) } ] } onChange={ set( 'kind' ) } />
				<SelectControl __nextHasNoMarginBottom label={ __( 'Salesperson', TD ) } value={ filters.person } options={ [ { value: '', label: __( 'Anyone', TD ) }, { value: '0', label: __( 'Nobody yet', TD ) }, ...people.map( ( one ) => ( { value: String( one.id ), label: one.name } ) ) ] } onChange={ set( 'person' ) } />
				<SelectControl __nextHasNoMarginBottom label={ __( 'Area', TD ) } value={ filters.territory } options={ [ { value: '', label: __( 'Any area', TD ) }, ...territories.map( ( one ) => ( { value: String( one.id ), label: one.name } ) ) ] } onChange={ set( 'territory' ) } />
				{ Object.keys( groups ).length > 0 && <SelectControl __nextHasNoMarginBottom label={ __( 'Product type', TD ) } value={ filters.group } options={ pick( groups, __( 'Any type', TD ) ) } onChange={ set( 'group' ) } /> }
				{ Object.keys( brands ).length > 0 && <SelectControl __nextHasNoMarginBottom label={ __( 'Brand', TD ) } value={ filters.brand } options={ pick( brands, __( 'Any brand', TD ) ) } onChange={ set( 'brand' ) } /> }
			</div>
			<p className="ace-sales__hint" role="status">
				{ loading ? __( 'Loading…', TD ) : sprintf( /* translators: %d: number of leads */ _n( '%d lead shown', '%d leads shown', state.leads.length, TD ), state.leads.length ) }
				{ state.leads.length === 200 && ` ${ __( 'Only the first 200 are listed. Search or filter to find others.', TD ) }` }
				{ filtered && <> · <Button variant="link" onClick={ () => setFilters( NO_FILTERS ) }>{ __( 'Clear filters', TD ) }</Button></> }
				{ state.leads.length > 0 && <> · <Button variant="link" onClick={ downloadCsv }>{ __( 'Download as CSV', TD ) }</Button></> }
			</p>
			{ failed && <Notice status="error" isDismissible={ false } actions={ [ { label: __( 'Try again', TD ), onClick: load } ] }>{ failed }{ stale && state.leads.length > 0 ? ` ${ __( 'The list below may be out of date.', TD ) }` : '' }</Notice> }
			<span className="screen-reader-text" role="status">{ said }</span>
			{ ! failed && ! loading && ! state.leads.length && (
				<div className="ace-sales__empty">
					<strong>{ filtered ? __( 'No leads match these filters.', TD ) : __( 'Nothing is waiting for a reply.', TD ) }</strong>
					<span>{ filtered ? __( 'Try a wider search, or clear the filters to see the leads waiting for a reply.', TD ) : __( 'New enquiries, orders and repeat visits appear here as they arrive.', TD ) }</span>
					{ filtered && <Button variant="secondary" onClick={ () => setFilters( NO_FILTERS ) }>{ __( 'Clear filters', TD ) }</Button> }
				</div>
			) }
			<div className="ace-sales__leads" aria-busy={ loading }>
			{ state.leads.map( ( lead ) => {
				const review = lead.status === 'new' && lead.reasons.includes( 'needs_review' );
				const note = draft( lead.id );
				const isSaving = saving === lead.id;
				const matchLabel = lead.match ? ( { confirmed: __( 'Confirmed', TD ), likely: __( 'Likely', TD ), weak: __( 'Weak', TD ) }[ lead.match.certainty ] || __( 'Unknown', TD ) ) : '';
				return (
				<div key={ lead.id } className={ `ace-sales__lead is-${ lead.kind }${ open === lead.id ? ' is-open' : '' }` }>
					<button type="button" className="ace-sales__leadhead" aria-expanded={ open === lead.id } onClick={ () => setOpen( open === lead.id ? 0 : lead.id ) }>
						<strong>{ lead.contact_company || lead.contact_name || lead.postcode || __( 'Unknown', TD ) }</strong>
						<span className="ace-sales__leadmeta">
							<span className={ `ace-sales__badge is-${ lead.kind }` }>{ lead.kind === 'hot' ? __( 'Hot', TD ) : __( 'Warm', TD ) }</span>
							{ review && <span className="ace-sales__badge is-review">{ __( 'Check the match', TD ) }</span> }
							{ lead.status === 'new' && lead.reminded_at && <span className="ace-sales__badge is-overdue">{ lead.escalated_at ? __( 'Overdue, manager told', TD ) : __( 'Overdue', TD ) }</span> }
							{ [ statusLabel( lead ), names[ lead.person_id ] || __( 'Nobody yet', TD ), when( lead.created_at ) ].join( ' · ' ) }
						</span>
						<span className="ace-sales__leadfacts">{ [ lead.postcode, groups[ lead.product_group ], brands[ lead.brand ], lead.notes.length > 0 && sprintf( /* translators: %d: notes */ _n( '%d note', '%d notes', lead.notes.length, TD ), lead.notes.length ), open !== lead.id && draft( lead.id ).trim() && __( 'Unsaved note', TD ) ].filter( Boolean ).join( ' · ' ) }</span>
					</button>
					{ open === lead.id && (
						<>
							{ lead.match && <MatchEvidence lead={ lead } review={ review } label={ matchLabel } busy={ isSaving } when={ when } onVerdict={ ( change, done ) => update( lead.id, change, done ) } /> }
							<span>{ [ lead.contact_name, lead.contact_email, lead.contact_phone ].filter( Boolean ).join( ' · ' ) }</span>
							<span>{ [ lead.item_count > 0 && sprintf( /* translators: %d: items */ __( '%d items', TD ), lead.item_count ), Number( lead.order_total ) > 0 && Number( lead.order_total ).toLocaleString( undefined, { style: 'currency', currency: 'GBP' } ) ].filter( Boolean ).join( ' · ' ) }</span>
							{ lead.summary && <span>{ lead.summary }</span> }
							{ lead.contact_guide && <ContactGuide guide={ lead.contact_guide } /> }
							<span>{ lead.reasons.map( ( reason ) => REASONS[ reason ] || reason ).join( ', ' ) }{ Number( lead.website_introduction ) ? ` · ${ __( 'Website introduction', TD ) }` : '' }{ Number( lead.existing_client ) ? ` · ${ __( 'Existing customer', TD ) }` : '' }</span>
							<SelectControl
								__nextHasNoMarginBottom
								label={ __( 'Salesperson', TD ) }
								value={ lead.person_id || 0 }
								options={ [ { value: 0, label: __( 'Nobody yet', TD ) }, ...people.map( ( one ) => ( { value: one.id, label: one.name } ) ) ] }
								disabled={ isSaving }
								onChange={ ( id ) => update( lead.id, { person_id: Number( id ) } ) }
							/>
							{ lead.notes.length > 0 && (
								<ul className="ace-sales__notes">
									{ lead.notes.map( ( one, index ) => <li key={ index }><em>{ when( one.at ) }{ one.by ? `, ${ one.by }` : '' }</em> { one.text }</li> ) }
								</ul>
							) }
							<details className="ace-sales__history" onToggle={ ( event ) => event.target === event.currentTarget && event.currentTarget.open && setHistoryFor( lead.id ) }>
								<summary>{ __( 'What they did', TD ) }</summary>
								{ historyFor === lead.id && <LeadHistory id={ lead.id } api={ api } /> }
							</details>
							<TextareaControl __nextHasNoMarginBottom rows={ 2 } label={ __( 'Add a note', TD ) } value={ note } onChange={ ( text ) => setDraft( lead.id, text ) } />
							<div className="ace-sales__actions">
								{ lead.status === 'new' && <Button variant={ review ? 'secondary' : 'primary' } disabled={ isSaving } isBusy={ isSaving } onClick={ () => update( lead.id, { status: 'contacted', note }, __( 'Marked as contacted.', TD ) ) }>{ __( 'Mark contacted', TD ) }</Button> }
								<Button variant="secondary" disabled={ isSaving || ! note.trim() } onClick={ () => update( lead.id, { note }, __( 'Note saved.', TD ) ) }>{ __( 'Save note', TD ) }</Button>
								{ lead.outcome !== 'won' && <Button variant="secondary" disabled={ isSaving } onClick={ () => update( lead.id, { outcome: 'won', note }, __( 'Marked as won.', TD ) ) }>{ __( 'Won', TD ) }</Button> }
								{ lead.outcome !== 'lost' && <Button variant="secondary" disabled={ isSaving } onClick={ () => update( lead.id, { outcome: 'lost', note }, __( 'Marked as lost.', TD ) ) }>{ __( 'Lost', TD ) }</Button> }
								{ lead.source === 'prospect' && lead.outcome !== 'lost' && <Button variant="tertiary" isDestructive disabled={ isSaving } onClick={ () => window.confirm( sprintf( /* translators: %s: business name */ __( 'Never suggest %s again? This cannot be undone.', TD ), lead.contact_company ) ) && update( lead.id, { do_not_contact: true }, __( 'Closed. This business will not be suggested again.', TD ) ) }>{ __( 'Do not contact', TD ) }</Button> }
								{ lead.status === 'closed' && <Button variant="tertiary" disabled={ isSaving } onClick={ () => update( lead.id, { status: 'contacted' }, __( 'Lead reopened.', TD ) ) }>{ __( 'Reopen', TD ) }</Button> }
								{ openAccount && ( Number( lead.company_id ) > 0 || lead.contact_company ) && <Button variant="link" disabled={ isSaving } onClick={ () => toAccount( lead ) }>{ Number( lead.company_id ) > 0 ? __( 'Company account', TD ) : __( 'Start a company account', TD ) }</Button> }
								{ lead.order_url && <Button variant="link" href={ lead.order_url }>{ __( 'Open order', TD ) }</Button> }
							</div>
						</>
					) }
				</div>
				);
			} ) }
			</div>
			{ !! state.counts.length && (
				<p className="ace-sales__hint">
					{ state.counts.map( ( row ) => `${ names[ row.person_id ] || __( 'Unassigned', TD ) }: ${ row.leads } ${ __( 'leads', TD ) }, ${ row.introductions } ${ __( 'website introductions', TD ) }` ).join( ' · ' ) }
				</p>
			) }
			{ ! people.length && ! Number( defaults?.collect_unassigned ) && (
				<Notice status="warning" isDismissible={ false }>
					{ __( 'No leads are being collected, because there are no salespeople yet. Add one, or switch on collecting under Lead settings.', TD ) }
				</Notice>
			) }
			{ ! defaults?.unassigned_email && (
				<Notice status="warning" isDismissible={ false }>
					{ __( 'Leads that nobody covers are not emailed to anyone, straight away or in the daily digest. Add an address under Lead settings.', TD ) }
				</Notice>
			) }
			<Button variant="tertiary" onClick={ () => setShowDefaults( ! showDefaults ) }>{ __( 'Lead settings', TD ) }</Button>
			{ showDefaults && (
				<>
					<TextControl __nextHasNoMarginBottom type="number" min="0" label={ __( 'Hot when the basket has at least this many items', TD ) } value={ form.hot_min_items } onChange={ ( value ) => setForm( { ...form, hot_min_items: Number( value ) } ) } />
					<TextControl __nextHasNoMarginBottom type="number" min="0" label={ __( 'Hot when the basket is worth at least', TD ) } value={ form.hot_min_total } onChange={ ( value ) => setForm( { ...form, hot_min_total: Number( value ) } ) } />
					<TextControl __nextHasNoMarginBottom type="number" min="1" label={ __( 'Warm after this many product pages in a day', TD ) } value={ form.warm_min_views } onChange={ ( value ) => setForm( { ...form, warm_min_views: Number( value ) } ) } />
					<SelectControl __nextHasNoMarginBottom label={ __( 'A visit becomes a lead when the company match is at least', TD ) } value={ form.visit_min_certainty || 'likely' } options={ [ { value: 'confirmed', label: __( 'Confirmed', TD ) }, { value: 'likely', label: __( 'Likely', TD ) }, { value: 'weak', label: __( 'Weak', TD ) } ] } onChange={ ( value ) => setForm( { ...form, visit_min_certainty: value } ) } />
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Keep weaker matches in the inbox to check, without alerting anyone', TD ) } checked={ !! Number( form.visit_review ?? 1 ) } onChange={ ( on ) => setForm( { ...form, visit_review: on ? 1 : 0 } ) } />
					<TextControl __nextHasNoMarginBottom type="number" min="0" max="23" label={ __( 'Send the digest at this hour (0 to 23)', TD ) } value={ form.digest_hour } onChange={ ( value ) => setForm( { ...form, digest_hour: Number( value ) } ) } />
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Collect leads before any salespeople are set up', TD ) } help={ __( 'Enquiries, large orders and repeat visits wait in this inbox with nobody assigned, ready to be handed out later.', TD ) } checked={ !! Number( form.collect_unassigned ) } onChange={ ( on ) => setForm( { ...form, collect_unassigned: on ? 1 : 0 } ) } />
					<TextControl __nextHasNoMarginBottom type="email" label={ __( 'Send leads nobody covers to', TD ) } value={ form.unassigned_email } onChange={ ( value ) => setForm( { ...form, unassigned_email: value } ) } />
					<h3>{ __( 'Reminders', TD ) }</h3>
					<p className="ace-sales__hint">{ __( 'A lead still waiting for a reply is chased by email, on working days between 8am and 6pm. 0 switches a step off.', TD ) }</p>
					<TextControl __nextHasNoMarginBottom type="number" min="0" step="0.5" label={ __( 'Remind the salesperson about a hot lead after this many hours', TD ) } value={ form.remind_hot_hours } onChange={ ( value ) => setForm( { ...form, remind_hot_hours: Number( value ) } ) } />
					<TextControl __nextHasNoMarginBottom type="number" min="0" step="0.5" label={ __( 'Remind them about a warm lead after this many hours', TD ) } value={ form.remind_warm_hours } onChange={ ( value ) => setForm( { ...form, remind_warm_hours: Number( value ) } ) } />
					<TextControl __nextHasNoMarginBottom type="number" min="0" step="0.5" label={ __( 'Then tell the manager after this many more hours', TD ) } help={ __( 'Goes to the address for leads nobody covers.', TD ) } value={ form.escalate_hours } onChange={ ( value ) => setForm( { ...form, escalate_hours: Number( value ) } ) } />
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Email the manager a report every Monday morning', TD ) } help={ __( 'Goes to the address for leads nobody covers.', TD ) } checked={ !! Number( form.weekly_report ) } onChange={ ( on ) => setForm( { ...form, weekly_report: on ? 1 : 0 } ) } />
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Send reminders at weekends too', TD ) } checked={ !! Number( form.remind_weekends ) } onChange={ ( on ) => setForm( { ...form, remind_weekends: on ? 1 : 0 } ) } />
					<Button variant="primary" disabled={ busy } onClick={ () => onSaveDefaults( form ) }>{ __( 'Save lead settings', TD ) }</Button>
					<h3>{ __( 'Send leads to another system', TD ) }</h3>
					<p className="ace-sales__hint">{ __( 'Each new lead and each change is posted to this address as JSON, signed with the secret below. Leave it empty to send nothing. Other systems can also read and add leads through the API, signed in with a WordPress application password.', TD ) }</p>
					<TextControl __nextHasNoMarginBottom type="url" label={ __( 'Address to post to', TD ) } placeholder="https://" value={ hookUrl } onChange={ setHookUrl } />
					{ hook.secret && <TextControl __nextHasNoMarginBottom readOnly label={ __( 'Signing secret', TD ) } value={ hook.secret } onChange={ () => {} } onFocus={ ( event ) => event.target.select() } /> }
					<div className="ace-sales__actions">
						<Button variant="primary" disabled={ hookBusy } onClick={ () => saveHook( '/admin/sales/webhook', { url: hookUrl } ) }>{ __( 'Save address', TD ) }</Button>
						<Button variant="secondary" disabled={ hookBusy || ! hook.url } onClick={ () => saveHook( '/admin/sales/webhook/test' ) }>{ __( 'Send a test', TD ) }</Button>
						{ hook.secret && <Button variant="tertiary" isDestructive disabled={ hookBusy } onClick={ () => window.confirm( __( 'Make a new secret? The receiving system must be given the new one.', TD ) ) && saveHook( '/admin/sales/webhook', { url: hookUrl, new_secret: true } ) }>{ __( 'New secret', TD ) }</Button> }
					</div>
					{ hook.log.length > 0 && (
						<ul className="ace-sales__notes">
							{ hook.log.slice( 0, 8 ).map( ( one, index ) => <li key={ index }><em>{ when( one.at ) }</em> { one.event } · { one.ok ? __( 'delivered', TD ) : `${ __( 'failed', TD ) } (${ one.status || one.error })` }{ one.attempt > 1 ? ` · ${ sprintf( /* translators: %d: attempt number */ __( 'attempt %d', TD ), one.attempt ) }` : '' }</li> ) }
						</ul>
					) }
				</>
			) }
		</div>
	);
}

export default function SalesView( { active, page = 'sales', goTo, openAccount } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ tab, setTab ] = useState( OWN_PAGE.includes( page ) ? page : [ 'leads', 'report', 'prospects' ].includes( config.tab ) ? config.tab : 'territories' );
	// Leads and prospects have their own menu items; every other tab belongs to Sales territories.
	const openTab = ( key ) => {
		setTab( key );
		const home = OWN_PAGE.includes( key ) ? key : 'sales';
		if ( home !== page ) {
			goTo( home );
		}
	};
	const pageBefore = useRef( page );
	useEffect( () => {
		if ( OWN_PAGE.includes( page ) ) {
			setTab( page );
		} else if ( page === 'sales' && OWN_PAGE.includes( pageBefore.current ) ) {
			setTab( ( had ) => ( OWN_PAGE.includes( had ) ? 'territories' : had ) );
		}
		pageBefore.current = page;
	}, [ page ] );
	const [ history, setHistory ] = useState( NO_HISTORY );
	const [ territory, setTerritory ] = useState( null );
	const [ person, setPerson ] = useState( null );
	const [ progress, setProgress ] = useState( '' );
	const [ mapProducts, setMapProducts ] = useState( null );
	const [ openLeads, setOpenLeads ] = useState( [] );
	const [ leadKinds, setLeadKinds ] = useState( [ 'hot', 'warm', 'customers' ] );
	const [ unplaced, setUnplaced ] = useState( '' );
	const [ places, setPlaces ] = useState( NO_PLACES );
	const [ place, setPlace ] = useState( '' );
	const [ saved, setSaved ] = useState( 0 );
	useEffect( () => {
		const timer = saved ? setTimeout( () => setSaved( 0 ), 2500 ) : 0;
		return () => clearTimeout( timer );
	}, [ saved ] );
	const [ test, setTest ] = useState( { postcode: '', product: '', brand: '', result: null } );

	const run = async ( work ) => {
		setBusy( true );
		setError( '' );
		try {
			const next = await work();
			if ( next?.people ) {
				setData( next );
				// The first load is not a save.
				if ( data ) {
					setSaved( Date.now() );
				}
			}
			return next;
		} catch ( failure ) {
			setError( failure.message );
			return null;
		} finally {
			setBusy( false );
		}
	};

	useEffect( () => {
		if ( active && ! data ) {
			run( () => api( '/admin/sales' ) );
		}
	}, [ active ] );

	const groups = data?.product_groups || {};
	const brands = data?.brands || {};
	const hasBrands = Object.keys( brands ).length > 0;
	const gridColumns = Object.keys( groups ).length ? Object.entries( groups ) : [ [ '', __( 'Salesperson', TD ) ] ];
	const allProducts = Object.keys( groups ).length ? Object.keys( groups ) : [ '' ];
	const shownProducts = ( mapProducts || allProducts ).filter( ( slug ) => allProducts.includes( slug ) ).length ? ( mapProducts || allProducts ).filter( ( slug ) => allProducts.includes( slug ) ) : allProducts;
	const people = data?.people || [];
	const territories = useMemo( () => {
		const saved = data?.territories || [];
		// Show unsaved edits on the map straight away.
		return territory?.id ? saved.map( ( item ) => ( item.id === territory.id ? territory : item ) ) : saved;
	}, [ data, territory ] );

	const fetchOutlines = async () => {
		setBusy( true );
		setError( '' );
		try {
			let state = { complete: false };
			while ( ! state.complete ) {
				state = await api( '/admin/sales/outlines', 'POST' );
				setProgress( sprintf( /* translators: 1: done, 2: total */ __( 'Fetching postcode outlines: %1$d of %2$d areas', TD ), state.done, state.total ) );
			}
			setProgress( '' );
			setData( await api( '/admin/sales' ) );
		} catch ( failure ) {
			setError( failure.message );
		}
		setBusy( false );
	};

	const pickDistrict = ( district, area, wholeArea ) => {
		if ( ! territory ) {
			const owner = owningTerritory( district, territories );
			if ( owner ) {
				setTab( 'territories' );
				setTerritory( owner );
			}
			return;
		}
		const key = wholeArea ? area : district;
		const has = territory.prefixes.includes( key ) || ( wholeArea && territory.prefixes.includes( `${ area }*` ) );
		if ( ! has && ! wholeArea && owningTerritory( district, [ territory ] ) ) {
			setNotice( sprintf( /* translators: %s: postcode district */ __( '%s is already covered by a wider prefix in this territory. Edit the prefix list to narrow it.', TD ), district ) );
			return;
		}
		setNotice( '' );
		setTerritory( { ...territory, prefixes: has ? territory.prefixes.filter( ( item ) => item !== key && item !== `${ key }*` ) : [ ...territory.prefixes, key ] } );
	};

	// One cell of the grid: make this person the one for this product in this territory.
	const assignCell = ( item, group, personId ) => {
		if ( ! group ) {
			// No product types on this site: one person simply covers the territory.
			return run( () => api( `/admin/sales/territories/${ item.id }`, 'PUT', { ...item, assignments: personId ? [ { person_id: personId, product_groups: [], brands: [] } ] : [] } ) );
		}
		const all = Object.keys( groups );
		const kept = [];
		item.assignments.forEach( ( one ) => {
			const owner = people.find( ( who ) => who.id === one.person_id );
			const sells = one.product_groups?.length ? one.product_groups : owner?.product_groups?.length ? owner.product_groups : all;
			const rest = sells.filter( ( slug ) => slug !== group && all.includes( slug ) );
			if ( rest.length ) {
				kept.push( { ...one, product_groups: rest } );
			}
		} );
		if ( personId ) {
			const mine = kept.find( ( one ) => one.person_id === personId );
			if ( mine ) {
				mine.product_groups = [ ...mine.product_groups, group ];
			} else {
				kept.push( { person_id: personId, product_groups: [ group ], brands: [] } );
			}
		}
		return run( () => api( `/admin/sales/territories/${ item.id }`, 'PUT', { ...item, assignments: kept } ) );
	};

	// The side panel's width is the user's to set; it is remembered on this browser.
	const defaultPanel = () => Math.round( Math.min( 760, Math.max( 400, window.innerWidth * 0.34 ) ) );
	const [ panelWidth, setPanelWidth ] = useState( () => parseInt( window.localStorage.getItem( 'aceSalesPanel' ), 10 ) || defaultPanel() );
	const savePanelWidth = ( width ) => {
		const next = width ? Math.round( Math.min( window.innerWidth * 0.7, Math.max( 340, width ) ) ) : defaultPanel();
		setPanelWidth( next );
		if ( width ) {
			window.localStorage.setItem( 'aceSalesPanel', String( next ) );
		} else {
			window.localStorage.removeItem( 'aceSalesPanel' );
		}
	};
	const startResize = ( event ) => {
		event.preventDefault();
		const right = event.currentTarget.parentElement.getBoundingClientRect().right;
		const move = ( drag ) => savePanelWidth( right - drag.clientX );
		const stop = () => {
			window.removeEventListener( 'pointermove', move );
			window.removeEventListener( 'pointerup', stop );
			document.body.classList.remove( 'ace-sales-resizing' );
		};
		document.body.classList.add( 'ace-sales-resizing' );
		window.addEventListener( 'pointermove', move );
		window.addEventListener( 'pointerup', stop );
	};
	// Open leads for the map's markers; refreshed when the tab changes, which is when they move.
	useEffect( () => {
		if ( active ) {
			api( '/admin/sales/map' ).then( ( next ) => {
				setOpenLeads( next.leads || [] );
				// An empty PHP list arrives as [] rather than {}.
				setHistory( { past: { ...next.past }, customers: { ...next.customers } } );
			} ).catch( () => {} );
		}
	}, [ active, tab ] );
	const mapLeads = useMemo( () => openLeads.map( ( lead ) => ( {
		kind: lead.kind,
		overdue: lead.status === 'new' && !! lead.reminded_at,
		postcode: lead.postcode,
		title: lead.contact_company || lead.contact_name || __( 'Unknown', TD ),
		sub: [ groups[ lead.product_group ], people.find( ( one ) => one.id === Number( lead.person_id ) )?.name || __( 'No one yet', TD ) ].filter( Boolean ).join( ' · ' ),
	} ) ), [ openLeads, data ] );
	const addBrands = ( labels ) => run( () => api( '/admin/sales/catalogue', 'POST', { ...data.catalogue, brands: [ ...data.catalogue.brands, ...labels.map( ( label ) => ( { slug: '', label, keywords: '' } ) ) ] } ) );
	const saveTerritory = async () => {
		const next = await run( () => api( territory.id ? `/admin/sales/territories/${ territory.id }` : '/admin/sales/territories', territory.id ? 'PUT' : 'POST', territory ) );
		if ( next ) {
			setTerritory( null );
		}
	};
	const savePerson = async () => {
		const next = await run( () => api( person.id ? `/admin/sales/people/${ person.id }` : '/admin/sales/people', person.id ? 'PUT' : 'POST', person ) );
		if ( next ) {
			setPerson( null );
		}
	};
	const runTest = async () => {
		const result = await run( () => api( `/admin/sales/resolve?postcode=${ encodeURIComponent( test.postcode ) }&product=${ encodeURIComponent( test.product ) }&brand=${ encodeURIComponent( test.brand ) }` ) );
		setTest( { ...test, result } );
	};

	if ( ! data ) {
		return <div className="ace-sales">{ error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : <Spinner /> }</div>;
	}

	const reasons = {
		matched: __( 'Matched', TD ),
		no_territory: __( 'No territory covers this postcode.', TD ),
		area_off: __( 'This area is switched off for website leads.', TD ),
		nobody_for_product: __( 'Nobody covering this area sells that product.', TD ),
		nobody_available: __( 'Everyone covering this area is away or has leads switched off.', TD ),
	};
	const personOptions = [ { value: 0, label: __( 'Choose a salesperson', TD ) }, ...people.map( ( item ) => ( { value: item.id, label: item.name } ) ) ];

	return (
		<div className="ace-sales">
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ notice && <Notice status="warning" onRemove={ () => setNotice( '' ) }>{ notice }</Notice> }
			<div className="ace-sales__layout" style={ { '--ace-sales-panel': `${ panelWidth }px` } }>
				<div className="ace-sales__mapwrap">
					{ data.outlines ? (
						<>
							<div className="ace-sales__legend">
								<h2>{ page === 'leads' ? __( 'Leads map', TD ) : page === 'prospects' ? __( 'Prospects map', TD ) : __( 'Sales territories', TD ) }</h2>
								{ Object.keys( groups ).length > 1 && (
									<div className="ace-sales__show">
										<strong>{ __( 'Show reps for', TD ) }</strong>
										<GroupChecks groups={ groups } value={ shownProducts } onChange={ ( list ) => setMapProducts( list.length ? list : Object.keys( groups ) ) } />
									</div>
								) }
								<div className="ace-sales__show">
									<strong>{ __( 'Leads on the map', TD ) }</strong>
									<GroupChecks
										groups={ {
											hot: sprintf( /* translators: %d: number of leads */ __( 'Hot (%d)', TD ), openLeads.filter( ( lead ) => lead.kind === 'hot' ).length ),
											warm: sprintf( /* translators: %d: number of leads */ __( 'Warm (%d)', TD ), openLeads.filter( ( lead ) => lead.kind === 'warm' ).length ),
											customers: sprintf( /* translators: %d: number of customers */ __( 'Customers (%d)', TD ), total( history.customers ) ),
											past: sprintf( /* translators: %d: number of closed leads */ __( 'Past enquiries (%d)', TD ), total( history.past ) ),
										} }
										value={ leadKinds }
										onChange={ setLeadKinds }
									/>
									{ openLeads.some( ( lead ) => lead.status === 'new' && lead.reminded_at ) && <em className="ace-sales__unplaced">{ __( 'Dark ring: a lead is overdue for a reply', TD ) }</em> }
									{ !! unplaced && <em className="ace-sales__unplaced">{ unplaced }</em> }
								</div>
								<ul>
									{ people.filter( ( person ) => territories.some( ( item ) => item.enabled && shownProducts.some( ( slug ) => repFor( item, people, slug )?.id === person.id ) ) ).map( ( person ) => (
										<li key={ person.id }><span className="ace-sales__swatch" style={ { background: repColour( person, people ) } } />{ person.name }{ isAway( person ) && <em> · { people.some( ( one ) => one.id === Number( person.settings?.cover_id ) ) ? sprintf( /* translators: %s: a salesperson's name */ __( 'away, covered by %s', TD ), people.find( ( one ) => one.id === Number( person.settings.cover_id ) ).name ) : __( 'away', TD ) }</em> }</li>
									) ) }
									{ shownProducts.length > 1 && <li><span className="ace-sales__swatch is-striped" />{ __( 'Stripes: different reps for the ticked products', TD ) }</li> }
									{ territories.some( ( item ) => shownProducts.some( ( slug ) => ! repFor( item, people, slug ) ) ) && <li><span className="ace-sales__swatch is-hatched" />{ __( 'Red hatching: no rep for a ticked product', TD ) }</li> }
								</ul>
							</div>
							<TerritoryMap outlines={ data.outlines } territories={ territories } people={ people } products={ shownProducts } groups={ groups } selectedId={ territory?.id || 0 } onPick={ pickDistrict } history={ history } leads={ mapLeads } leadKinds={ leadKinds } onUnplaced={ setUnplaced } places={ tab === 'prospects' ? places : NO_PLACES } onPlace={ setPlace } />
						</>
					) : (
						<div className="ace-sales__empty">
							<p>{ __( 'The map needs UK postcode outlines. They are downloaded once and kept on this site.', TD ) }</p>
							<Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ fetchOutlines }>{ __( 'Download postcode outlines', TD ) }</Button>
							{ progress && <p>{ progress }</p> }
						</div>
					) }
					<p className="ace-sales__maphint">
						{ territory
							? __( 'Click a district to add or remove it. Hold Shift to add or remove the whole postcode area.', TD )
							: __( 'Click the map to open the territory that covers a district.', TD ) }
					</p>
				</div>

				<div
					className="ace-sales__resize"
					role="separator"
					aria-orientation="vertical"
					aria-label={ __( 'Resize the side panel', TD ) }
					tabIndex={ 0 }
					onPointerDown={ startResize }
					onDoubleClick={ () => savePanelWidth( 0 ) }
					onKeyDown={ ( event ) => {
						if ( event.key === 'ArrowLeft' || event.key === 'ArrowRight' ) {
							event.preventDefault();
							savePanelWidth( panelWidth + ( event.key === 'ArrowLeft' ? 40 : -40 ) );
						}
					} }
				/>

				<div className="ace-sales__panel">
					{ !! saved && <span className="ace-sales__saved" role="status">{ __( 'Saved', TD ) }</span> }
					<div
						className="ace-sales__tabs"
						role="tablist"
						aria-label={ __( 'Sales workspace', TD ) }
						onKeyDown={ ( event ) => {
							const buttons = Array.from( event.currentTarget.querySelectorAll( '[role="tab"]' ) );
							const at = buttons.indexOf( document.activeElement );
							const to = { ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: buttons.length - 1 }[ event.key ];
							if ( at < 0 || to === undefined ) {
								return;
							}
							event.preventDefault();
							const next = buttons[ ( to + buttons.length ) % buttons.length ];
							next.focus();
							next.click();
							next.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
						} }
					>
						{ [ [ 'leads', __( 'Leads', TD ) ], ...( data.prospects ? [ [ 'prospects', __( 'Prospects', TD ) ] ] : [] ), [ 'report', __( 'Report', TD ) ], [ 'territories', __( 'Territories', TD ) ], [ 'people', __( 'Salespeople', TD ) ], [ 'catalogue', __( 'Products and brands', TD ) ], [ 'test', __( 'Test a postcode', TD ) ] ].map( ( [ key, label ] ) => (
							<button key={ key } type="button" role="tab" id={ `ace-sales-tab-${ key }` } aria-selected={ tab === key } tabIndex={ tab === key ? 0 : -1 } className={ tab === key ? 'is-active' : '' } onClick={ () => openTab( key ) }>{ label }</button>
						) ) }
					</div>

					{ tab === 'prospects' && data.prospects && <ProspectsPanel hasTerritories={ territories.some( ( item ) => item.enabled && item.prefixes.length ) } chosen={ place } onPlaces={ setPlaces } /> }

					{ tab === 'territories' && ! territory && (
						<>
							{ !! territories.length && (
								<>
									<table className="ace-sales__grid">
										<thead>
											<tr>
												<th>{ __( 'Territory', TD ) }</th>
												{ gridColumns.map( ( [ slug, label ] ) => <th key={ slug }>{ label }</th> ) }
											</tr>
										</thead>
										<tbody>
											{ territories.map( ( item ) => (
												<tr key={ item.id } className={ item.enabled ? '' : 'is-off' }>
													<th scope="row">
														<button type="button" onClick={ () => setTerritory( item ) } title={ __( 'Edit postcodes, cover and brands', TD ) }>{ item.name }</button>
														{ ! item.enabled && <small>{ __( 'off', TD ) }</small> }
													</th>
													{ gridColumns.map( ( [ slug, columnLabel ] ) => {
														const rep = repFor( item, people, slug );
														const others = item.assignments.filter( ( one ) => one.person_id !== rep?.id && repFor( { assignments: [ one ] }, people, slug ) ).length;
														return (
															<td key={ slug } className={ rep ? '' : 'is-empty' }>
																<span className={ `ace-sales__swatch${ rep ? '' : ' is-hatched' }` } style={ { background: rep ? repColour( rep, people ) : undefined } } />
																<select aria-label={ `${ item.name }: ${ columnLabel }` } value={ rep?.id || 0 } disabled={ busy } onChange={ ( event ) => assignCell( item, slug, parseInt( event.target.value, 10 ) ) }>
																	<option value={ 0 }>{ __( 'No one yet', TD ) }</option>
																	{ people.map( ( one ) => <option key={ one.id } value={ one.id }>{ one.name }</option> ) }
																</select>
																{ others > 0 && <small>{ sprintf( /* translators: %d: number of people */ __( '+%d cover', TD ), others ) }</small> }
															</td>
														);
													} ) }
												</tr>
											) ) }
										</tbody>
									</table>
									<p className="ace-sales__hint">{ __( 'Pick who gets leads for each territory and product. Changes save straight away. Choosing a name replaces anyone else set for that product there; open a territory by its name to change postcodes, add cover or split by brand.', TD ) }</p>
								</>
							) }
							{ ! territories.length && <p>{ __( 'No territories yet.', TD ) }</p> }
							<div className="ace-sales__actions">
								<Button variant="primary" onClick={ () => setTerritory( { ...emptyTerritory } ) }>{ __( 'Add territory', TD ) }</Button>
								{ data.has_zones && (
									<Button variant="secondary" disabled={ busy } onClick={ () => run( () => api( '/admin/sales/seed-zones', 'POST' ) ) }>{ __( 'Import shipping zones', TD ) }</Button>
								) }
							</div>
						</>
					) }

					{ tab === 'territories' && territory && (
						<div className="ace-sales__form">
							<TextControl __nextHasNoMarginBottom label={ __( 'Name', TD ) } value={ territory.name } onChange={ ( name ) => setTerritory( { ...territory, name } ) } />
							<ToggleControl __nextHasNoMarginBottom label={ __( 'Takes website leads', TD ) } checked={ !! territory.enabled } onChange={ ( on ) => setTerritory( { ...territory, enabled: on ? 1 : 0 } ) } />
							<TextareaControl
								__nextHasNoMarginBottom
								label={ __( 'Postcode prefixes', TD ) }
								help={ __( 'S covers the whole S area. S6* covers S6 and S60 to S69. S6 covers that one district.', TD ) }
								value={ territory.prefixes.join( ', ' ) }
								onChange={ ( text ) => setTerritory( { ...territory, prefixes: text.toUpperCase().split( /[\s,;]+/ ).filter( Boolean ) } ) }
							/>
							<h4>{ __( 'Who covers it', TD ) }</h4>
							{ territory.assignments.map( ( assignment, index ) => {
								const update = ( change ) => setTerritory( { ...territory, assignments: territory.assignments.map( ( item, at ) => ( at === index ? { ...item, ...change } : item ) ) } );
								return (
									<div key={ index } className="ace-sales__assignment">
										<SelectControl __nextHasNoMarginBottom label={ __( 'Salesperson', TD ) } value={ assignment.person_id } options={ personOptions } onChange={ ( id ) => update( { person_id: Number( id ) } ) } />
										<GroupChecks groups={ groups } value={ assignment.product_groups || [] } onChange={ ( list ) => update( { product_groups: list } ) } />
										<h4>{ __( 'Only for these brands', TD ) }</h4>
										<BrandChecks brands={ brands } value={ assignment.brands || [] } onChange={ ( list ) => update( { brands: list } ) } onAdd={ addBrands } shopBrands={ data.shop_brands || [] } busy={ busy } />
										<Button variant="link" isDestructive onClick={ () => setTerritory( { ...territory, assignments: territory.assignments.filter( ( item, at ) => at !== index ) } ) }>{ __( 'Remove', TD ) }</Button>
									</div>
								);
							} ) }
							<p className="ace-sales__hint">{ __( 'Leave the boxes unticked to use what is set on the person. Someone listed for the exact product or brand is chosen before someone who covers everything.', TD ) }</p>
							<Button variant="secondary" onClick={ () => setTerritory( { ...territory, assignments: [ ...territory.assignments, { person_id: 0, product_groups: [], brands: [] } ] } ) }>{ __( 'Add a salesperson', TD ) }</Button>
							<div className="ace-sales__actions">
								<Button variant="primary" isBusy={ busy } disabled={ busy || ! territory.name } onClick={ saveTerritory }>{ __( 'Save territory', TD ) }</Button>
								<Button variant="tertiary" onClick={ () => setTerritory( null ) }>{ __( 'Cancel', TD ) }</Button>
								{ !! territory.id && (
									<Button variant="link" isDestructive onClick={ async () => {
										if ( window.confirm( __( 'Delete this territory?', TD ) ) ) {
											await run( () => api( `/admin/sales/territories/${ territory.id }`, 'DELETE' ) );
											setTerritory( null );
										}
									} }>{ __( 'Delete', TD ) }</Button>
								) }
							</div>
						</div>
					) }

					{ tab === 'people' && ! person && (
						<>
							<ul className="ace-sales__list">
								{ people.map( ( item ) => (
									<li key={ item.id }>
										<button type="button" onClick={ () => setPerson( { ...emptyPerson, ...item, away_until: item.away_until || '' } ) }>
											<strong>{ item.name }</strong>
											<span>
												{ item.product_groups.map( ( slug ) => groups[ slug ] || slug ).join( ', ' ) || __( 'All products', TD ) }
												{ !! ( item.brands || [] ).length && ` · ${ item.brands.map( ( slug ) => brands[ slug ] || slug ).join( ', ' ) }` }
												{ item.status === 'off' && ` · ${ __( 'leads off', TD ) }` }
												{ isAway( item ) && ` · ${ __( 'away', TD ) }` }
												{ isAway( item ) && people.some( ( one ) => one.id === Number( item.settings?.cover_id ) ) && ` · ${ sprintf( /* translators: %s: a salesperson's name */ __( 'covered by %s', TD ), people.find( ( one ) => one.id === Number( item.settings.cover_id ) ).name ) }` }
											</span>
										</button>
									</li>
								) ) }
							</ul>
							{ ! people.length && <p>{ __( 'No salespeople yet.', TD ) }</p> }
							<Button variant="primary" onClick={ () => setPerson( { ...emptyPerson } ) }>{ __( 'Add salesperson', TD ) }</Button>
						</>
					) }

					{ tab === 'people' && person && (
						<div className="ace-sales__form">
							<SelectControl
								__nextHasNoMarginBottom
								label={ __( 'Website user', TD ) }
								help={ __( 'Optional. Links the profile to their login.', TD ) }
								value={ person.user_id || 0 }
								options={ [ { value: 0, label: __( 'Not linked', TD ) }, ...data.users.map( ( user ) => ( { value: user.id, label: `${ user.name } (${ user.email })` } ) ) ] }
								onChange={ ( id ) => {
									const user = data.users.find( ( one ) => one.id === Number( id ) );
									setPerson( { ...person, user_id: Number( id ), name: person.name || user?.name || '', email: person.email || user?.email || '' } );
								} }
							/>
							<TextControl __nextHasNoMarginBottom label={ __( 'Name', TD ) } value={ person.name } onChange={ ( name ) => setPerson( { ...person, name } ) } />
							<TextControl __nextHasNoMarginBottom type="email" label={ __( 'Email', TD ) } value={ person.email || '' } onChange={ ( email ) => setPerson( { ...person, email } ) } />
							<TextControl __nextHasNoMarginBottom label={ __( 'Phone', TD ) } value={ person.phone || '' } onChange={ ( phone ) => setPerson( { ...person, phone } ) } />
							<h4>{ __( 'Sells', TD ) }</h4>
							<GroupChecks groups={ groups } value={ person.product_groups } onChange={ ( list ) => setPerson( { ...person, product_groups: list } ) } />
							<h4>{ __( 'Brands', TD ) }</h4>
							<BrandChecks brands={ brands } value={ person.brands || [] } onChange={ ( list ) => setPerson( { ...person, brands: list } ) } onAdd={ addBrands } shopBrands={ data.shop_brands || [] } busy={ busy } />
							<p className="ace-sales__hint">{ __( 'Leave unticked if they cover every brand.', TD ) }</p>
							<SelectControl
								__nextHasNoMarginBottom
								label={ __( 'Availability', TD ) }
								value={ person.status }
								options={ [ { value: 'available', label: __( 'Available', TD ) }, { value: 'away', label: __( 'Away or on holiday', TD ) }, { value: 'off', label: __( 'Does not take website leads', TD ) } ] }
								onChange={ ( status ) => setPerson( { ...person, status } ) }
							/>
							{ person.status === 'away' && (
								<>
									<TextControl __nextHasNoMarginBottom type="date" label={ __( 'Away from (leave empty to start now)', TD ) } value={ person.settings?.away_from || '' } onChange={ ( from ) => setPerson( { ...person, settings: { ...person.settings, away_from: from } } ) } />
									<TextControl __nextHasNoMarginBottom type="date" label={ __( 'Away until (last day off)', TD ) } value={ person.away_until || '' } onChange={ ( away ) => setPerson( { ...person, away_until: away } ) } />
									<SelectControl
										__nextHasNoMarginBottom
										label={ __( 'Who takes their leads while away', TD ) }
										help={ __( 'With nobody chosen, leads go to the next person who covers the area, or to the address for leads nobody covers.', TD ) }
										value={ person.settings?.cover_id || 0 }
										options={ [ { value: 0, label: __( 'Nobody in particular', TD ) }, ...people.filter( ( one ) => one.id !== person.id ).map( ( one ) => ( { value: one.id, label: one.name } ) ) ] }
										onChange={ ( value ) => setPerson( { ...person, settings: { ...person.settings, cover_id: Number( value ) } } ) }
									/>
								</>
							) }
							<h4>{ __( 'What counts as a hot lead for them', TD ) }</h4>
							<TextControl __nextHasNoMarginBottom type="number" min="0" label={ __( 'Items in basket, at least', TD ) } help={ __( '0 uses the site default.', TD ) } value={ person.settings?.hot_min_items || 0 } onChange={ ( value ) => setPerson( { ...person, settings: { ...person.settings, hot_min_items: Number( value ) } } ) } />
							<TextControl __nextHasNoMarginBottom type="number" min="0" label={ __( 'Basket value, at least', TD ) } help={ __( '0 uses the site default.', TD ) } value={ person.settings?.hot_min_total || 0 } onChange={ ( value ) => setPerson( { ...person, settings: { ...person.settings, hot_min_total: Number( value ) } } ) } />
							<SelectControl
								__nextHasNoMarginBottom
								label={ __( 'How to tell them', TD ) }
								value={ person.settings?.notify || '' }
								options={ [ { value: '', label: __( 'Site default', TD ) }, { value: 'immediate', label: __( 'Email hot leads straight away, plus the digest', TD ) }, { value: 'digest', label: __( 'Digest only', TD ) }, { value: 'none', label: __( 'No emails', TD ) } ] }
								onChange={ ( value ) => setPerson( { ...person, settings: { ...person.settings, notify: value } } ) }
							/>
							<div className="ace-sales__actions">
								<Button variant="primary" isBusy={ busy } disabled={ busy || ! person.name } onClick={ savePerson }>{ __( 'Save salesperson', TD ) }</Button>
								<Button variant="tertiary" onClick={ () => setPerson( null ) }>{ __( 'Cancel', TD ) }</Button>
								{ !! person.id && (
									<Button variant="link" isDestructive onClick={ async () => {
										if ( window.confirm( __( 'Delete this salesperson and take them off every territory?', TD ) ) ) {
											await run( () => api( `/admin/sales/people/${ person.id }`, 'DELETE' ) );
											setPerson( null );
										}
									} }>{ __( 'Delete', TD ) }</Button>
								) }
							</div>
						</div>
					) }

					{ tab === 'leads' && (
						<LeadsPanel openAccount={ openAccount } people={ people } groups={ groups } brands={ brands } territories={ territories } webhook={ data.webhook } defaults={ data.lead_defaults } busy={ busy } onSaveDefaults={ ( form ) => run( () => api( '/admin/sales/defaults', 'POST', form ) ) } />
					) }

					{ tab === 'report' && <><ReportPanel /><AccuracyPanel /></> }

					{ tab === 'catalogue' && (
						<CataloguePanel key={ JSON.stringify( data.catalogue ) } catalogue={ data.catalogue } shopBrands={ data.shop_brands || [] } busy={ busy } onSave={ ( form ) => run( () => api( '/admin/sales/catalogue', 'POST', form ) ) } />
					) }

					{ tab === 'test' && (
						<div className="ace-sales__form">
							<TextControl __nextHasNoMarginBottom label={ __( 'Postcode', TD ) } value={ test.postcode } onChange={ ( postcode ) => setTest( { ...test, postcode } ) } />
							<SelectControl __nextHasNoMarginBottom label={ __( 'Product', TD ) } value={ test.product } options={ [ { value: '', label: __( 'Any', TD ) }, ...Object.entries( groups ).map( ( [ value, label ] ) => ( { value, label } ) ) ] } onChange={ ( product ) => setTest( { ...test, product } ) } />
							{ hasBrands && <SelectControl __nextHasNoMarginBottom label={ __( 'Brand', TD ) } value={ test.brand } options={ [ { value: '', label: __( 'Not known', TD ) }, ...Object.entries( brands ).map( ( [ value, label ] ) => ( { value, label } ) ) ] } onChange={ ( brand ) => setTest( { ...test, brand } ) } /> }
							<Button variant="primary" disabled={ busy || ! test.postcode } onClick={ runTest }>{ __( 'Who gets this lead?', TD ) }</Button>
							{ test.result && (
								<Notice status={ test.result.person ? 'success' : 'warning' } isDismissible={ false }>
									{ test.result.person
										? `${ test.result.person.name } · ${ test.result.territory?.name }${ test.result.covering_for ? ` · ${ sprintf( /* translators: %s: a salesperson's name */ __( 'covering for %s, who is away', TD ), test.result.covering_for ) }` : test.result.fallback ? ` · ${ __( 'cover for someone unavailable', TD ) }` : '' }`
										: reasons[ test.result.reason ] || test.result.reason }
								</Notice>
							) }
						</div>
					) }
				</div>
			</div>
		</div>
	);
}
