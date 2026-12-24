/**
 * Rough outlines for UK postcode areas the downloaded outline set leaves out, so they can still
 * be coloured and carry lead markers. Each is one hand-drawn shape for the whole area, with no
 * district lines; it is only used when the downloaded set has nothing for that area.
 * Coordinates are [longitude, latitude].
 */
const shape = ( area, polygons ) => ( {
	type: 'Feature',
	properties: { district: area, area, rough: 1 },
	geometry: { type: 'MultiPolygon', coordinates: polygons.map( ( ring ) => [ [ ...ring, ring[ 0 ] ] ] ) },
} );

export const ROUGH_AREAS = [
	// Northern Ireland.
	shape( 'BT', [ [
		[ -7.25, 55.05 ], [ -6.95, 55.19 ], [ -6.48, 55.25 ], [ -6.05, 55.2 ], [ -5.97, 55.05 ], [ -5.8, 54.87 ], [ -5.69, 54.75 ],
		[ -5.53, 54.68 ], [ -5.43, 54.49 ], [ -5.47, 54.33 ], [ -5.6, 54.24 ], [ -5.87, 54.2 ], [ -6.05, 54.03 ], [ -6.27, 54.1 ],
		[ -6.62, 54.04 ], [ -6.85, 54.27 ], [ -7.15, 54.23 ], [ -7.55, 54.12 ], [ -8, 54.36 ], [ -8.17, 54.46 ], [ -7.85, 54.53 ],
		[ -7.7, 54.62 ], [ -7.92, 54.7 ], [ -7.55, 54.76 ], [ -7.4, 54.95 ],
	] ] ),
	// Isle of Man.
	shape( 'IM', [ [ [ -4.79, 54.06 ], [ -4.62, 54.07 ], [ -4.39, 54.19 ], [ -4.31, 54.3 ], [ -4.36, 54.41 ], [ -4.44, 54.41 ], [ -4.63, 54.27 ], [ -4.74, 54.19 ], [ -4.83, 54.09 ] ] ] ),
	// Jersey.
	shape( 'JE', [ [ [ -2.25, 49.26 ], [ -2.02, 49.26 ], [ -2.01, 49.17 ], [ -2.08, 49.16 ], [ -2.24, 49.18 ] ] ] ),
	// Guernsey and Alderney.
	shape( 'GY', [
		[ [ -2.67, 49.43 ], [ -2.6, 49.51 ], [ -2.5, 49.51 ], [ -2.51, 49.43 ], [ -2.59, 49.42 ] ],
		[ [ -2.24, 49.7 ], [ -2.16, 49.73 ], [ -2.16, 49.71 ], [ -2.23, 49.7 ] ],
	] ),
];

/** Add the rough shape for every area the given outline features do not cover. */
export function withRoughAreas( features ) {
	const have = new Set( features.map( ( feature ) => feature.properties.area ) );
	return features.concat( ROUGH_AREAS.filter( ( rough ) => ! have.has( rough.properties.area ) ) );
}
