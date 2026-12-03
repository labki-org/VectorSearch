'use strict';

const assert = require( 'assert' );
const { createSimulation, layout } = require( '../../resources/ext.vectorsearch.map/layout.js' );

// Two groups linked internally; they start interleaved on a line.
const start = Array.from( { length: 8 }, ( _, i ) => ( { x: i, y: 0 } ) );
const edges = [];
for ( const group of [ [ 0, 2, 4, 6 ], [ 1, 3, 5, 7 ] ] ) {
	for ( let a = 0; a < group.length; a++ ) {
		for ( let b = a + 1; b < group.length; b++ ) {
			edges.push( { source: group[ a ], target: group[ b ], weight: 1 } );
		}
	}
}
const positions = layout( start, edges, { anchor: 0 } );
for ( const p of positions ) {
	assert.ok( Number.isFinite( p.x ) && Number.isFinite( p.y ), 'Positions are finite.' );
}
const distance = ( a, b ) => Math.hypot( positions[ a ].x - positions[ b ].x, positions[ a ].y - positions[ b ].y );
let within = 0, across = 0;
for ( let a = 0; a < 8; a++ ) {
	for ( let b = a + 1; b < 8; b++ ) {
		if ( a % 2 === b % 2 ) {
			within += distance( a, b ) / 12;
		} else {
			across += distance( a, b ) / 16;
		}
	}
}
assert.ok( within < across, 'Linked pages end closer together than unlinked pages.' );
assert.deepStrictEqual( layout( start, edges, { anchor: 0 } ), positions, 'The layout is deterministic.' );

const stepped = createSimulation( start, edges, { anchor: 0 } );
while ( stepped.step( 7 ) ) {
	// Advance in uneven batches, as animation frames do.
}
assert.deepStrictEqual( Array.from( stepped.x, ( x, i ) => ( { x, y: stepped.y[ i ] } ) ), positions,
	'Stepping in batches reaches the same layout.' );

const identical = layout( Array.from( { length: 5 }, () => ( { x: 1, y: 1 } ) ), [] );
for ( const p of identical ) {
	assert.ok( Number.isFinite( p.x ) && Number.isFinite( p.y ), 'Identical starts stay finite.' );
}
assert.ok( new Set( identical.map( ( p ) => p.x + ',' + p.y ) ).size === 5, 'Identical starts are spread apart.' );
assert.deepStrictEqual( layout( [], [] ), [], 'An empty map lays out to nothing.' );

console.log( 'Map layout tests passed.' );
