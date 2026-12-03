/**
 * Deterministic force layout for the semantic map.
 *
 * Nodes start at their projected coordinates, which keep the global arrangement of the
 * embedding space. Springs along nearest-neighbour edges pull semantically close pages
 * together, repulsion keeps nodes apart, and a weak anchor holds each node near its
 * starting point so that distant regions stay where the projection put them.
 * The same input always produces the same output.
 */
'use strict';

const DEFAULTS = {
	iterations: 300,
	linkDistance: 30,
	linkStrength: 0.7,
	charge: 120,
	anchor: 0.02,
	velocityDecay: 0.6
};

/**
 * @param {Array<{x:number,y:number}>} start Starting coordinates, in any units.
 * @param {Array<{source:number,target:number,weight:number}>} edges Node indexes and
 *   similarity in [0, 1]; higher pulls harder.
 * @param {Object} [options]
 * @return {{x:Float64Array,y:Float64Array,step:function(number):boolean}} Current positions,
 *   and a function that advances up to the given number of iterations and returns whether
 *   any remain.
 */
function createSimulation( start, edges, options ) {
	const o = Object.assign( {}, DEFAULTS, options );
	const n = start.length;
	// Scale the projection so the layout's natural size does not depend on the input units.
	const target = o.linkDistance * Math.sqrt( n ) / 2;
	let meanX = 0, meanY = 0;
	for ( const p of start ) {
		meanX += p.x / n;
		meanY += p.y / n;
	}
	let spread = 0;
	for ( const p of start ) {
		spread += ( ( p.x - meanX ) ** 2 + ( p.y - meanY ) ** 2 ) / n;
	}
	spread = Math.sqrt( spread );
	const scale = spread > 1e-9 ? target / spread : 0;
	const anchorX = new Float64Array( n ), anchorY = new Float64Array( n );
	const x = new Float64Array( n ), y = new Float64Array( n );
	const vx = new Float64Array( n ), vy = new Float64Array( n );
	for ( let i = 0; i < n; i++ ) {
		anchorX[ i ] = ( start[ i ].x - meanX ) * scale;
		anchorY[ i ] = ( start[ i ].y - meanY ) * scale;
		// Identical starting points (for example, identical embeddings) are spread on a
		// deterministic spiral so the forces have a direction to work with.
		const angle = i * 2.399963;
		const radius = o.linkDistance * 0.1 * Math.sqrt( i + 1 );
		x[ i ] = anchorX[ i ] + radius * Math.cos( angle );
		y[ i ] = anchorY[ i ] + radius * Math.sin( angle );
	}
	const degree = new Float64Array( n );
	for ( const e of edges ) {
		degree[ e.source ]++;
		degree[ e.target ]++;
	}

	let step = 0;
	function advance() {
		const alpha = Math.pow( 0.001, step / Math.max( 1, o.iterations - 1 ) );
		for ( const e of edges ) {
			const a = e.source, b = e.target;
			let dx = x[ b ] + vx[ b ] - x[ a ] - vx[ a ];
			let dy = y[ b ] + vy[ b ] - y[ a ] - vy[ a ];
			const d = Math.hypot( dx, dy ) || 1e-6;
			const rest = o.linkDistance * ( 1.5 - e.weight );
			const k = ( d - rest ) / d * alpha * o.linkStrength * e.weight;
			dx *= k;
			dy *= k;
			const bias = degree[ a ] / ( degree[ a ] + degree[ b ] );
			vx[ b ] -= dx * bias;
			vy[ b ] -= dy * bias;
			vx[ a ] += dx * ( 1 - bias );
			vy[ a ] += dy * ( 1 - bias );
		}
		for ( let i = 0; i < n; i++ ) {
			for ( let j = i + 1; j < n; j++ ) {
				let dx = x[ j ] - x[ i ], dy = y[ j ] - y[ i ];
				let d2 = dx * dx + dy * dy;
				if ( d2 < 1e-6 ) {
					dx = 1e-3 * ( ( i + j ) % 2 ? 1 : -1 );
					dy = 1e-3;
					d2 = 2e-6;
				}
				const f = o.charge * alpha / d2;
				vx[ i ] -= dx * f;
				vy[ i ] -= dy * f;
				vx[ j ] += dx * f;
				vy[ j ] += dy * f;
			}
			vx[ i ] += ( anchorX[ i ] - x[ i ] ) * o.anchor * alpha;
			vy[ i ] += ( anchorY[ i ] - y[ i ] ) * o.anchor * alpha;
		}
		for ( let i = 0; i < n; i++ ) {
			vx[ i ] *= o.velocityDecay;
			vy[ i ] *= o.velocityDecay;
			x[ i ] += vx[ i ];
			y[ i ] += vy[ i ];
		}
		step++;
	}
	return {
		x,
		y,
		step( count ) {
			for ( let i = 0; i < count && step < o.iterations; i++ ) {
				advance();
			}
			return step < o.iterations;
		}
	};
}

/**
 * Run the whole layout at once.
 * @param {Array<{x:number,y:number}>} start
 * @param {Array<{source:number,target:number,weight:number}>} edges
 * @param {Object} [options]
 * @return {Array<{x:number,y:number}>}
 */
function layout( start, edges, options ) {
	const simulation = createSimulation( start, edges, options );
	simulation.step( Infinity );
	return Array.from( simulation.x, ( value, i ) => ( { x: value, y: simulation.y[ i ] } ) );
}

module.exports = { createSimulation, layout, DEFAULTS };
