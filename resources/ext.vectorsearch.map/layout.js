/**
 * Deterministic force layout for the semantic map.
 *
 * Nodes start at their projected coordinates, which keep the global arrangement of the
 * embedding space. Springs along nearest-neighbour edges pull semantically close pages
 * together, repulsion keeps nodes apart, and a weak anchor holds each node near its
 * starting point so that distant regions stay where the projection put them.
 * The same input always produces the same output.
 *
 * With `dimensions: 3` the layout runs in three dimensions, starting from each node's `z`
 * (0 when missing). The two-dimensional layout is computed exactly as before.
 */
'use strict';

const DEFAULTS = {
	iterations: 300,
	linkDistance: 30,
	linkStrength: 0.7,
	charge: 120,
	anchor: 0.02,
	velocityDecay: 0.6,
	dimensions: 2,
	// Barnes–Hut accuracy: a group of nodes acts as one when its size is under this
	// fraction of its distance. Smaller is more exact and slower.
	theta: 0.9
};

/** Nodes per leaf; within a leaf, every pair is computed exactly. */
const LEAF_SIZE = 8;

/**
 * A quadtree (octree in 3D) over the current positions, with each cell's node count, centre
 * of mass, bounding box and size. Leaves hold node indexes.
 */
function buildTree( x, y, z, deep ) {
	const all = new Int32Array( x.length );
	for ( let i = 0; i < x.length; i++ ) {
		all[ i ] = i;
	}
	return buildCell( all, x, y, z, deep, 0 );
}

function buildCell( indexes, x, y, z, deep, depth ) {
	let minX = Infinity, minY = Infinity, minZ = Infinity, maxX = -Infinity, maxY = -Infinity, maxZ = -Infinity;
	let sx = 0, sy = 0, sz = 0;
	for ( const i of indexes ) {
		minX = Math.min( minX, x[ i ] );
		maxX = Math.max( maxX, x[ i ] );
		minY = Math.min( minY, y[ i ] );
		maxY = Math.max( maxY, y[ i ] );
		sx += x[ i ];
		sy += y[ i ];
		if ( deep ) {
			minZ = Math.min( minZ, z[ i ] );
			maxZ = Math.max( maxZ, z[ i ] );
			sz += z[ i ];
		}
	}
	const count = indexes.length;
	const size = Math.max( maxX - minX, maxY - minY, deep ? maxZ - minZ : 0 );
	const cell = {
		count, size, minX, maxX, minY, maxY, minZ, maxZ,
		x: sx / count, y: sy / count, z: deep ? sz / count : 0, points: null, children: null
	};
	if ( count <= LEAF_SIZE || size < 1e-9 || depth > 40 ) {
		cell.points = indexes;
		return cell;
	}
	const midX = ( minX + maxX ) / 2, midY = ( minY + maxY ) / 2, midZ = ( minZ + maxZ ) / 2;
	const quadrant = ( i ) => ( x[ i ] > midX ? 1 : 0 ) + ( y[ i ] > midY ? 2 : 0 ) + ( deep && z[ i ] > midZ ? 4 : 0 );
	const sizes = new Int32Array( deep ? 8 : 4 );
	for ( const i of indexes ) {
		sizes[ quadrant( i ) ]++;
	}
	const groups = Array.from( sizes, ( length ) => new Int32Array( length ) );
	const filled = new Int32Array( sizes.length );
	for ( const i of indexes ) {
		const q = quadrant( i );
		groups[ q ][ filled[ q ]++ ] = i;
	}
	cell.children = groups.filter( ( group ) => group.length ).map( ( group ) => buildCell( group, x, y, z, deep, depth + 1 ) );
	return cell;
}

/**
 * @param {Array<{x:number,y:number,z:number}>} start Starting coordinates, in any units;
 *   `z` is read only in three dimensions.
 * @param {Array<{source:number,target:number,weight:number}>} edges Node indexes and
 *   similarity in [0, 1]; higher pulls harder.
 * @param {Object} [options]
 * @return {{x:Float64Array,y:Float64Array,z:Float64Array,step:function(number):boolean}} Current
 *   positions (`z` stays 0 in two dimensions), and a function that advances up to the given
 *   number of iterations and returns whether any remain.
 */
function createSimulation( start, edges, options ) {
	const o = Object.assign( {}, DEFAULTS, options );
	const n = start.length;
	const deep = o.dimensions === 3;
	const startZ = ( p ) => deep ? p.z ?? 0 : 0;
	// Scale the projection so the layout's natural size does not depend on the input units:
	// the same space per node, as an area in two dimensions or a volume in three.
	const target = deep ? o.linkDistance * Math.cbrt( n ) * 0.9 : o.linkDistance * Math.sqrt( n ) / 2;
	let meanX = 0, meanY = 0, meanZ = 0;
	for ( const p of start ) {
		meanX += p.x / n;
		meanY += p.y / n;
		meanZ += startZ( p ) / n;
	}
	let spread = 0;
	for ( const p of start ) {
		spread += ( ( p.x - meanX ) ** 2 + ( p.y - meanY ) ** 2 + ( deep ? ( startZ( p ) - meanZ ) ** 2 : 0 ) ) / n;
	}
	spread = Math.sqrt( spread );
	const scale = spread > 1e-9 ? target / spread : 0;
	const anchorX = new Float64Array( n ), anchorY = new Float64Array( n ), anchorZ = new Float64Array( n );
	const x = new Float64Array( n ), y = new Float64Array( n ), z = new Float64Array( n );
	const vx = new Float64Array( n ), vy = new Float64Array( n ), vz = new Float64Array( n );
	for ( let i = 0; i < n; i++ ) {
		anchorX[ i ] = ( start[ i ].x - meanX ) * scale;
		anchorY[ i ] = ( start[ i ].y - meanY ) * scale;
		// Identical starting points (for example, identical embeddings) are spread on a
		// deterministic spiral so the forces have a direction to work with; in three
		// dimensions the spiral also rises and falls.
		const angle = i * 2.399963;
		const radius = o.linkDistance * 0.1 * Math.sqrt( i + 1 );
		x[ i ] = anchorX[ i ] + radius * Math.cos( angle );
		y[ i ] = anchorY[ i ] + radius * Math.sin( angle );
		if ( deep ) {
			anchorZ[ i ] = ( startZ( start[ i ] ) - meanZ ) * scale;
			z[ i ] = anchorZ[ i ] + radius * Math.sin( i * 1.3 );
		}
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
			let dz = deep ? z[ b ] + vz[ b ] - z[ a ] - vz[ a ] : 0;
			const d = ( deep ? Math.hypot( dx, dy, dz ) : Math.hypot( dx, dy ) ) || 1e-6;
			const rest = o.linkDistance * ( 1.5 - e.weight );
			const k = ( d - rest ) / d * alpha * o.linkStrength * e.weight;
			dx *= k;
			dy *= k;
			const bias = degree[ a ] / ( degree[ a ] + degree[ b ] );
			vx[ b ] -= dx * bias;
			vy[ b ] -= dy * bias;
			vx[ a ] += dx * ( 1 - bias );
			vy[ a ] += dy * ( 1 - bias );
			if ( deep ) {
				dz *= k;
				vz[ b ] -= dz * bias;
				vz[ a ] += dz * ( 1 - bias );
			}
		}
		const tree = buildTree( x, y, z, deep );
		const strength = o.charge * alpha;
		const theta2 = o.theta * o.theta;
		const stack = [];
		for ( let i = 0; i < n; i++ ) {
			// Repulsion from every other node. A distant group of nodes pushes as one body at
			// its centre (Barnes–Hut), so a step costs about n log n rather than n squared.
			stack.push( tree );
			while ( stack.length ) {
				const cell = stack.pop();
				if ( cell.points ) {
					for ( const j of cell.points ) {
						if ( j === i ) {
							continue;
						}
						let dx = x[ j ] - x[ i ], dy = y[ j ] - y[ i ];
						let dz = deep ? z[ j ] - z[ i ] : 0;
						let d2 = deep ? dx * dx + dy * dy + dz * dz : dx * dx + dy * dy;
						if ( d2 < 1e-6 ) {
							// Coincident nodes push apart in a direction fixed by the pair.
							const sign = ( i + j ) % 2 ? 1 : -1;
							dx = 1e-3 * ( j > i ? sign : -sign );
							dy = j > i ? 1e-3 : -1e-3;
							dz = 0;
							d2 = 2e-6;
						}
						const f = strength / d2;
						vx[ i ] -= dx * f;
						vy[ i ] -= dy * f;
						if ( deep ) {
							vz[ i ] -= dz * f;
						}
					}
					continue;
				}
				const dx = cell.x - x[ i ], dy = cell.y - y[ i ], dz = deep ? cell.z - z[ i ] : 0;
				const d2 = deep ? dx * dx + dy * dy + dz * dz : dx * dx + dy * dy;
				const outside = x[ i ] < cell.minX || x[ i ] > cell.maxX || y[ i ] < cell.minY || y[ i ] > cell.maxY ||
					( deep && ( z[ i ] < cell.minZ || z[ i ] > cell.maxZ ) );
				if ( outside && d2 > 1e-6 && cell.size * cell.size < theta2 * d2 ) {
					const f = strength * cell.count / d2;
					vx[ i ] -= dx * f;
					vy[ i ] -= dy * f;
					if ( deep ) {
						vz[ i ] -= dz * f;
					}
				} else {
					for ( const child of cell.children ) {
						stack.push( child );
					}
				}
			}
			vx[ i ] += ( anchorX[ i ] - x[ i ] ) * o.anchor * alpha;
			vy[ i ] += ( anchorY[ i ] - y[ i ] ) * o.anchor * alpha;
			if ( deep ) {
				vz[ i ] += ( anchorZ[ i ] - z[ i ] ) * o.anchor * alpha;
			}
		}
		for ( let i = 0; i < n; i++ ) {
			vx[ i ] *= o.velocityDecay;
			vy[ i ] *= o.velocityDecay;
			x[ i ] += vx[ i ];
			y[ i ] += vy[ i ];
			if ( deep ) {
				vz[ i ] *= o.velocityDecay;
				z[ i ] += vz[ i ];
			}
		}
		step++;
	}
	return {
		x,
		y,
		z,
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
 * @return {Array<{x:number,y:number,z:number}>} `z` only in three dimensions.
 */
function layout( start, edges, options ) {
	const simulation = createSimulation( start, edges, options );
	simulation.step( Infinity );
	const deep = options?.dimensions === 3;
	return Array.from( simulation.x, ( value, i ) => deep ?
		{ x: value, y: simulation.y[ i ], z: simulation.z[ i ] } :
		{ x: value, y: simulation.y[ i ] } );
}

module.exports = { createSimulation, layout, DEFAULTS };
