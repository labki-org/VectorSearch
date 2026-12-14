/**
 * Special:VectorSearch/Map: every indexed page as a dot, laid out from its nearest pages.
 * Selecting a page, searching, or arriving from a search result highlights the matching
 * pages in place. Highlights use the server's cosine distances, never closeness on screen.
 * The map can also be laid out and drawn in three dimensions, which gives the layout more
 * room but needs turning to read; `?view=3d` opens it that way.
 */
( function () {
	'use strict';

	const { createSimulation } = require( './layout.js' );
	const config = require( './config.json' );
	const root = document.getElementById( 'vectorsearch-map' );
	if ( !root ) {
		return;
	}

	const api = new mw.Api();
	const EDGE_NEIGHBORS = 5;
	// Five colours, validated to stay distinguishable on a scatter for common colour-vision
	// deficiencies in both themes (two of them differ mainly in lightness). Categories take
	// the next colour, then the next shape, then a hollow fill once solid markers run out,
	// so forty categories each get their own marker.
	const HUES = 5;
	const SHAPES = [ 'circle', 'square', 'triangle', 'diamond' ];
	const MARKERS = HUES * SHAPES.length * 2;
	const SVG = 'http://www.w3.org/2000/svg';
	// In three dimensions: how fast the map turns on its own, in radians per frame (it stops
	// after one turn, so labels come back), and how far the eye is from the centre, in
	// multiples of the map's radius.
	const SPIN = 0.005;
	const EYE = 3;
	const reducedMotion = window.matchMedia( '(prefers-reduced-motion: reduce)' );

	function element( tag, className, text ) {
		const node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	}

	function button( className, text, onClick ) {
		const node = element( 'button', className, text );
		node.type = 'button';
		node.addEventListener( 'click', onClick );
		return node;
	}

	// Page structure. Controls carry Bootstrap's class names, so skins built on Bootstrap
	// (such as Tweeki) draw them like the rest of the wiki; map.css styles them elsewhere.
	const toolbar = element( 'div', 'vs-map-toolbar' );
	const form = element( 'form', 'vs-map-search input-group' );
	form.setAttribute( 'role', 'search' );
	const input = element( 'input', 'form-control' );
	input.type = 'search';
	input.maxLength = 1024;
	input.setAttribute( 'aria-label', mw.msg( 'vectorsearch-map-search-label' ) );
	input.placeholder = mw.msg( 'vectorsearch-map-search-label' );
	const submit = element( 'button', 'btn btn-primary', mw.msg( 'vectorsearch-map-search' ) );
	submit.type = 'submit';
	submit.disabled = true;
	form.append( input, submit );
	const picker = element( 'select', 'form-select vs-map-picker' );
	picker.setAttribute( 'aria-label', mw.msg( 'vectorsearch-map-pick-page' ) );
	picker.append( element( 'option', '', mw.msg( 'vectorsearch-map-pick-placeholder' ) ) );
	picker.options[ 0 ].value = '';
	picker.hidden = true;
	const clear = button( 'btn btn-outline-secondary vs-map-clear', mw.msg( 'vectorsearch-map-clear' ),
		() => setSelection( null, true ) );
	clear.disabled = true;
	const back = element( 'a', 'vs-map-back', mw.msg( 'vectorsearch-map-back' ) );
	back.href = mw.util.getUrl( 'Special:VectorSearch' );
	// Status sits in the toolbar row so the map does not move while a search runs.
	const status = element( 'span', 'vs-map-status' );
	status.setAttribute( 'role', 'status' );
	toolbar.append( form, picker, clear, status, back );
	const stage = element( 'div', 'vs-map-stage' );
	const canvas = element( 'canvas' );
	canvas.setAttribute( 'aria-hidden', 'true' );
	const tooltip = element( 'div', 'vs-map-tooltip' );
	tooltip.hidden = true;
	const controls = element( 'div', 'vs-map-controls btn-group-vertical' );
	controls.append(
		button( 'btn btn-light', '+', () => zoomBy( 1.4 ) ),
		button( 'btn btn-light', '−', () => zoomBy( 1 / 1.4 ) ),
		button( 'btn btn-light', '⤢', () => {
			userMoved = false;
			fitTo = null;
			fit();
		} )
	);
	[ 'zoom-in', 'zoom-out', 'fit' ].forEach( ( key, i ) => {
		controls.children[ i ].title = mw.msg( 'vectorsearch-map-' + key );
		controls.children[ i ].setAttribute( 'aria-label', mw.msg( 'vectorsearch-map-' + key ) );
	} );
	// Switches between the flat and the three-dimensional map. It names the view it opens.
	const dimension = button( 'btn btn-light vs-map-dimension', '', () => setDeep( !deep, true ) );
	dimension.disabled = true;
	controls.append( dimension );
	// How to move the map, shown while it is three-dimensional.
	const hint = element( 'p', 'vs-map-hint', mw.msg( 'vectorsearch-map-3d-hint' ) );
	hint.hidden = true;
	// Shown in the middle of the map while it loads, or when it cannot be drawn.
	const note = element( 'p', 'vs-map-note', mw.msg( 'vectorsearch-map-loading' ) );
	note.setAttribute( 'role', 'status' );
	stage.append( canvas, note, tooltip, controls, hint );
	// The side panel: what is selected, then the categories, which double as the legend.
	const panel = element( 'aside', 'vs-map-panel' );
	const details = element( 'div', 'vs-map-details' );
	details.setAttribute( 'aria-live', 'polite' );
	const legend = element( 'ul', 'vs-map-legend' );
	legend.setAttribute( 'aria-label', mw.msg( 'vectorsearch-map-legend' ) );
	const key = element( 'ul', 'vs-map-key' );
	for ( const [ className, message ] of [
		[ 'vs-map-key-size', 'vectorsearch-map-key-size' ],
		[ 'vs-map-key-width', 'vectorsearch-map-key-width' ],
		[ 'vs-map-key-linked', 'vectorsearch-map-key-linked' ],
		[ 'vs-map-key-unlinked', 'vectorsearch-map-key-unlinked' ],
		[ 'vs-map-key-relation', 'vectorsearch-map-key-relation' ]
	] ) {
		key.append( element( 'li', className, mw.msg( message ) ) );
	}
	const categories = element( 'section', 'vs-map-categories' );
	categories.hidden = true;
	categories.append( element( 'h2', '', mw.msg( 'vectorsearch-map-categories' ) ), legend );
	panel.append( details, categories, key );
	const body = element( 'div', 'vs-map-body' );
	body.append( stage, panel );
	root.append(
		element( 'p', 'vs-map-intro', mw.msg( 'vectorsearch-map-intro' ) ),
		toolbar, body
	);

	// State.
	let nodes = [];
	let edges = [];
	let byPageId = new Map();
	// Map nodes by namespace and DB key, to place a page named in a typed relation.
	let byLocation = new Map();
	// Typed relations by page ID, as loaded; false once the wiki turns out to have none.
	const relationCache = new Map();
	let relationsAvailable = true;
	let simulation = null;
	// The pointer drag in progress, if any.
	let drag = null;
	let view = { scale: 1, x: 0, y: 0 };
	// Until the user pans or zooms, the view follows the layout as it settles, fitted to
	// the highlighted pages or, with none, to the whole map.
	let userMoved = false;
	let fitTo = null;
	let baseScale = 1;
	let hover = -1;
	// { kind, focus: index or -1, ranks: Map(index -> distance or null), category }
	let selection = null;
	let request = 0;
	let colors = {};
	// For each page, the set of map pages it links to; null until wiki links have loaded.
	let linksOut = null;
	// Three dimensions: the camera's turn about the vertical axis and tilt, the point it turns
	// around (the framed pages' centre), and whether it is turning on its own.
	let deep = new URLSearchParams( location.search ).get( 'view' ) === '3d';
	let yaw = 0.6, pitch = 0.3;
	let pivot = [ 0, 0, 0 ];
	let spinning = false;
	let spun = 0;
	// Each page projected for the current camera: plane coordinates before pan and zoom, depth
	// (larger is farther) and perspective scale. In two dimensions these are the layout itself.
	let px = new Float64Array( 0 ), py = new Float64Array( 0 );
	let depth = new Float64Array( 0 ), persp = new Float64Array( 0 );
	let extent = 1;

	function readColors() {
		const style = getComputedStyle( root );
		const get = ( name ) => style.getPropertyValue( name ).trim();
		colors = {
			series: [ 1, 2, 3, 4, 5 ].map( ( i ) => get( '--vs-map-series-' + i ) ),
			other: get( '--vs-map-other' ),
			edge: get( '--vs-map-edge' ),
			relation: get( '--vs-map-relation' ),
			strong: get( '--vs-map-edge-strong' ),
			text: get( '--vs-map-text' ),
			surface: get( '--vs-map-surface' )
		};
	}

	function shortLabel( title ) {
		const last = title.slice( title.lastIndexOf( '/' ) + 1 ) || title;
		return last.length > 40 ? last.slice( 0, 39 ) + '…' : last;
	}

	// Categories: prefer configured topics, then use the category most common on the map so rare
	// maintenance or tracking categories do not decide a page's colour.
	/**
	 * Run a task for each item, a few at a time, so a large map does not send hundreds of
	 * requests at once.
	 * @param {Array} items
	 * @param {function(*):Promise} task
	 * @return {Promise}
	 */
	async function inParallel( items, task ) {
		let next = 0;
		const worker = async () => {
			while ( next < items.length ) {
				await task( items[ next++ ] );
			}
		};
		await Promise.all( Array.from( { length: Math.min( 4, items.length ) }, worker ) );
	}

	async function loadCategories() {
		const lists = new Map();
		const ids = nodes.map( ( node ) => node.pageid );
		// The map waits for colours, so the batches load four at a time rather than in turn.
		const batches = [];
		for ( let i = 0; i < ids.length; i += 50 ) {
			batches.push( ids.slice( i, i + 50 ) );
		}
		await inParallel( batches, async ( batch ) => {
			let next = {};
			do {
				const response = await api.get( Object.assign( {
					action: 'query',
					prop: 'categories',
					pageids: batch.join( '|' ),
					clshow: '!hidden',
					cllimit: 'max',
					formatversion: 2
				}, next ) );
				for ( const page of response.query?.pages ?? [] ) {
					const list = lists.get( page.pageid ) ?? [];
					for ( const category of page.categories ?? [] ) {
						list.push( category.title.slice( category.title.indexOf( ':' ) + 1 ) );
					}
					lists.set( page.pageid, list );
				}
				next = response.continue ?? null;
			} while ( next );
		} );
		const counts = new Map();
		for ( const list of lists.values() ) {
			for ( const category of list ) {
				counts.set( category, ( counts.get( category ) ?? 0 ) + 1 );
			}
		}
		const byCount = ( a, b ) => counts.get( b ) - counts.get( a ) || a.localeCompare( b );
		const preferred = Array.from( new Set( config.VectorSearchMapCategories || [] ) );
		for ( const node of nodes ) {
			const list = lists.get( node.pageid ) ?? [];
			node.category = preferred.find( ( category ) => list.includes( category ) ) ??
				list.slice().sort( byCount )[ 0 ] ?? null;
		}
		const used = new Map();
		for ( const node of nodes ) {
			used.set( node.category, ( used.get( node.category ) ?? 0 ) + 1 );
		}
		// Markers go first to the categories the wiki lists in $wgVectorSearchMapCategories,
		// in that order, then to the most common others, so a configured category keeps its
		// marker as page counts change.
		const ranked = preferred.concat( Array.from( used.keys() )
			.filter( ( c ) => c !== null && !preferred.includes( c ) )
			.sort( ( a, b ) => used.get( b ) - used.get( a ) || a.localeCompare( b ) ) );
		const slot = new Map( ranked.slice( 0, MARKERS ).map( ( c, i ) => [ c, i ] ) );
		for ( const node of nodes ) {
			node.slot = slot.has( node.category ) ? slot.get( node.category ) : -1;
		}
		renderLegend( ranked.filter( ( category ) => used.has( category ) ), used );
	}

	function colorOf( node ) {
		return node.slot >= 0 ? colors.series[ node.slot % HUES ] : colors.other;
	}

	function shapeOf( node ) {
		return node.slot >= 0 ? SHAPES[ Math.floor( node.slot / HUES ) % SHAPES.length ] : 'circle';
	}

	function isHollow( node ) {
		return node.slot >= HUES * SHAPES.length;
	}

	// A legend swatch drawn with the same geometry as the map's markers.
	function swatch( node ) {
		const svg = document.createElementNS( SVG, 'svg' );
		svg.setAttribute( 'viewBox', '-8 -8 16 16' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.classList.add( 'vs-map-swatch' );
		const shape = shapeOf( node );
		let mark;
		if ( shape === 'square' ) {
			mark = document.createElementNS( SVG, 'rect' );
			for ( const [ name, value ] of [ [ 'x', -5 ], [ 'y', -5 ], [ 'width', 10 ], [ 'height', 10 ] ] ) {
				mark.setAttribute( name, value );
			}
		} else if ( shape === 'triangle' ) {
			mark = document.createElementNS( SVG, 'polygon' );
			mark.setAttribute( 'points', '0,-7 6.5,4.5 -6.5,4.5' );
		} else if ( shape === 'diamond' ) {
			mark = document.createElementNS( SVG, 'polygon' );
			mark.setAttribute( 'points', '0,-7 7,0 0,7 -7,0' );
		} else {
			mark = document.createElementNS( SVG, 'circle' );
			mark.setAttribute( 'r', 5.5 );
		}
		const color = node.slot >= 0 ? 'var(--vs-map-series-' + ( node.slot % HUES + 1 ) + ')' : 'var(--vs-map-other)';
		mark.setAttribute( 'style', isHollow( node ) ?
			'fill: none; stroke: ' + color + '; stroke-width: 2.2' : 'fill: ' + color );
		svg.append( mark );
		return svg;
	}

	function renderLegend( ranked, used ) {
		legend.replaceChildren();
		const entries = ranked.concat( used.has( null ) ? [ null ] : [] );
		for ( const category of entries ) {
			const sample = nodes.find( ( node ) => node.category === category );
			const item = element( 'li' );
			const entry = button( '', '', () => {
				if ( selection?.kind === 'category' && selection.category === category ) {
					setSelection( null, true );
					return;
				}
				const ranks = new Map();
				nodes.forEach( ( node, i ) => node.category === category && ranks.set( i, null ) );
				setSelection( { kind: 'category', focus: -1, ranks, category } );
			} );
			entry.append(
				swatch( sample ),
				element( 'span', 'vs-map-legend-name', category ?? mw.msg( 'vectorsearch-map-uncategorized' ) ),
				element( 'span', 'vs-map-legend-count', String( used.get( category ) ) )
			);
			entry.setAttribute( 'aria-pressed', 'false' );
			entry.dataset.category = category ?? '';
			item.append( entry );
			legend.append( item );
		}
		categories.hidden = !entries.length;
	}

	// Geometry.
	function project() {
		const n = nodes.length;
		if ( px.length !== n ) {
			px = new Float64Array( n );
			py = new Float64Array( n );
			depth = new Float64Array( n );
			persp = new Float64Array( n );
		}
		if ( !deep ) {
			px.set( simulation.x );
			py.set( simulation.y );
			depth.fill( 0 );
			persp.fill( 1 );
			return;
		}
		// The eye stays the same distance from the pivot whatever the rotation, so turning
		// the map does not zoom it.
		let meanX = 0, meanY = 0, meanZ = 0;
		for ( let i = 0; i < n; i++ ) {
			meanX += simulation.x[ i ] / n;
			meanY += simulation.y[ i ] / n;
			meanZ += simulation.z[ i ] / n;
		}
		extent = 1;
		for ( let i = 0; i < n; i++ ) {
			extent = Math.max( extent, Math.hypot( simulation.x[ i ] - meanX,
				simulation.y[ i ] - meanY, simulation.z[ i ] - meanZ ) );
		}
		const eye = EYE * extent;
		const cy = Math.cos( yaw ), sy = Math.sin( yaw ), cp = Math.cos( pitch ), sp = Math.sin( pitch );
		for ( let i = 0; i < n; i++ ) {
			const dx = simulation.x[ i ] - pivot[ 0 ];
			const dy = simulation.y[ i ] - pivot[ 1 ];
			const dz = simulation.z[ i ] - pivot[ 2 ];
			const x1 = dx * cy + dz * sy, z1 = -dx * sy + dz * cy;
			const y2 = dy * cp - z1 * sp, z2 = dy * sp + z1 * cp;
			persp[ i ] = eye / Math.max( eye + z2, eye * 0.2 );
			px[ i ] = x1 * persp[ i ];
			py[ i ] = y2 * persp[ i ];
			depth[ i ] = z2;
		}
	}

	function toScreen( i ) {
		return [ px[ i ] * view.scale + view.x, py[ i ] * view.scale + view.y ];
	}

	// Farther pages fade, so the front of the map reads first.
	function fade( i ) {
		return deep ? Math.max( 0.3, Math.min( 1, 0.65 - 0.45 * depth[ i ] / extent ) ) : 1;
	}

	// Dot area grows with the number of pages that count this page among their closest,
	// which marks the pages a topic gathers around.
	// With an index, the size on screen, which perspective scales in three dimensions.
	function radius( node, i ) {
		// Hollow markers need a little more room to read as their shape.
		const base = Math.min( 13, ( isHollow( node ) ? 5 : 4 ) * Math.sqrt( 1 + node.closeness / 3 ) );
		return i === undefined ? base : base * persp[ i ];
	}

	// Draw a marker with the same area as a circle of radius r.
	function marker( context, shape, x, y, r ) {
		context.beginPath();
		if ( shape === 'square' ) {
			const half = r * Math.sqrt( Math.PI ) / 2;
			context.rect( x - half, y - half, 2 * half, 2 * half );
		} else if ( shape === 'diamond' ) {
			const half = r * Math.sqrt( Math.PI / 2 );
			context.moveTo( x, y - half );
			context.lineTo( x + half, y );
			context.lineTo( x, y + half );
			context.lineTo( x - half, y );
			context.closePath();
		} else if ( shape === 'triangle' ) {
			const outer = r * Math.sqrt( 4 * Math.PI / ( 3 * Math.sqrt( 3 ) ) );
			for ( let k = 0; k < 3; k++ ) {
				const angle = -Math.PI / 2 + k * 2 * Math.PI / 3;
				context[ k ? 'lineTo' : 'moveTo' ]( x + outer * Math.cos( angle ), y + outer * Math.sin( angle ) );
			}
			context.closePath();
		} else {
			context.arc( x, y, r, 0, 2 * Math.PI );
		}
	}

	function linked( a, b ) {
		return linksOut !== null && ( linksOut[ a ].has( b ) || linksOut[ b ].has( a ) );
	}

	// Similar pages that do not link to each other get a dashed line, once links are known.
	function setLineStyle( context, a, b ) {
		context.setLineDash( linksOut !== null && !linked( a, b ) ? [ 4, 3 ] : [] );
	}

	function viewFor( indexes ) {
		const list = indexes && indexes.length ? indexes : nodes.map( ( _, i ) => i );
		const width = canvas.clientWidth, height = canvas.clientHeight, pad = 40;
		if ( deep ) {
			// Frame a sphere around the pivot, so the frame holds while the map turns. The
			// whole map is framed to hold most pages, so a few outlying ones do not shrink it;
			// highlighted pages all fit.
			const reaches = list.map( ( i ) => Math.hypot( simulation.x[ i ] - pivot[ 0 ],
				simulation.y[ i ] - pivot[ 1 ], simulation.z[ i ] - pivot[ 2 ] ) ).sort( ( a, b ) => a - b );
			const reach = Math.max( 1, list.length < nodes.length ? reaches[ reaches.length - 1 ] :
				reaches[ Math.floor( 0.95 * ( reaches.length - 1 ) ) ] );
			const eye = EYE * extent;
			const scale = Math.min(
				// A page at the edge of the view lies beside the pivot, where perspective
				// enlarges it by at most eye / sqrt( eye² − reach² ).
				( Math.min( width, height ) / 2 - pad ) /
					( reach * eye / Math.sqrt( Math.max( eye * eye - reach * reach, eye * eye * 0.04 ) ) ),
				list.length < nodes.length ? 4 : Infinity
			);
			return { scale, x: width / 2, y: height / 2 };
		}
		let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
		for ( const i of list ) {
			minX = Math.min( minX, px[ i ] );
			maxX = Math.max( maxX, px[ i ] );
			minY = Math.min( minY, py[ i ] );
			maxY = Math.max( maxY, py[ i ] );
		}
		const scale = Math.min(
			( width - 2 * pad ) / Math.max( maxX - minX, 1 ),
			( height - 2 * pad ) / Math.max( maxY - minY, 1 ),
			list.length < nodes.length ? 4 : Infinity
		);
		return {
			scale,
			x: width / 2 - ( minX + maxX ) / 2 * scale,
			y: height / 2 - ( minY + maxY ) / 2 * scale
		};
	}

	function fit( indexes ) {
		if ( !nodes.length ) {
			return;
		}
		if ( deep ) {
			// Turn around the framed pages, so they stay in view while the map turns.
			const list = indexes && indexes.length ? indexes : nodes.map( ( _, i ) => i );
			pivot = [ 0, 0, 0 ];
			for ( const i of list ) {
				pivot[ 0 ] += simulation.x[ i ] / list.length;
				pivot[ 1 ] += simulation.y[ i ] / list.length;
				pivot[ 2 ] += simulation.z[ i ] / list.length;
			}
		}
		project();
		baseScale = viewFor( null ).scale;
		view = viewFor( indexes );
		draw();
	}

	function zoomBy( factor, cx = canvas.clientWidth / 2, cy = canvas.clientHeight / 2 ) {
		userMoved = true;
		view.x = cx - ( cx - view.x ) * factor;
		view.y = cy - ( cy - view.y ) * factor;
		view.scale *= factor;
		draw();
	}

	// The page under the pointer: the nearest one on screen, or in three dimensions the
	// frontmost of those under it.
	function nodeAt( pointerX, pointerY ) {
		let best = -1, bestScore = Infinity;
		nodes.forEach( ( node, i ) => {
			const [ x, y ] = toScreen( i );
			const d = Math.hypot( x - pointerX, y - pointerY );
			const score = deep ? depth[ i ] : d;
			if ( d < Math.max( 10, radius( node, i ) + 4 ) && score < bestScore ) {
				best = i;
				bestScore = score;
			}
		} );
		return best;
	}

	// Drawing.
	function draw() {
		if ( !simulation ) {
			return;
		}
		const ratio = window.devicePixelRatio || 1;
		const width = canvas.clientWidth, height = canvas.clientHeight;
		if ( canvas.width !== Math.round( width * ratio ) || canvas.height !== Math.round( height * ratio ) ) {
			canvas.width = Math.round( width * ratio );
			canvas.height = Math.round( height * ratio );
		}
		const context = canvas.getContext( '2d' );
		context.setTransform( ratio, 0, 0, ratio, 0, 0 );
		context.clearRect( 0, 0, width, height );
		project();
		const active = selection !== null;
		const lit = ( i ) => !active || i === selection.focus || selection.ranks.has( i ) ||
			( selection.related?.has( i ) ?? false );

		for ( const edge of edges ) {
			const strong = active && lit( edge.source ) && lit( edge.target );
			context.strokeStyle = strong ? colors.strong : colors.edge;
			context.globalAlpha = ( active && !strong ? 0.25 : 1 ) *
				( strong ? 1 : Math.min( fade( edge.source ), fade( edge.target ) ) );
			// Line width follows similarity.
			context.lineWidth = 0.5 + 1.6 * edge.weight;
			setLineStyle( context, edge.source, edge.target );
			const [ ax, ay ] = toScreen( edge.source );
			const [ bx, by ] = toScreen( edge.target );
			context.beginPath();
			context.moveTo( ax, ay );
			context.lineTo( bx, by );
			context.stroke();
		}
		// A selected page's lines go to its true nearest pages, even where the layout put
		// them far apart.
		if ( active && selection.focus >= 0 ) {
			const [ fx, fy ] = toScreen( selection.focus );
			context.globalAlpha = 1;
			context.strokeStyle = colors.strong;
			context.lineWidth = 2;
			for ( const i of selection.ranks.keys() ) {
				const [ x, y ] = toScreen( i );
				setLineStyle( context, selection.focus, i );
				context.beginPath();
				context.moveTo( fx, fy );
				context.lineTo( x, y );
				context.stroke();
			}
		}

		// Typed relations of the selected page: dotted lines to the related pages on the map.
		if ( active && selection.focus >= 0 && selection.related ) {
			const [ fx, fy ] = toScreen( selection.focus );
			context.globalAlpha = 1;
			context.strokeStyle = colors.relation;
			context.lineWidth = 2;
			context.setLineDash( [ 1, 4 ] );
			context.lineCap = 'round';
			for ( const i of selection.related ) {
				const [ x, y ] = toScreen( i );
				context.beginPath();
				context.moveTo( fx, fy );
				context.lineTo( x, y );
				context.stroke();
			}
			context.lineCap = 'butt';
		}

		context.setLineDash( [] );
		// Far pages first, so near ones are drawn over them.
		const order = nodes.map( ( _, i ) => i );
		if ( deep ) {
			order.sort( ( a, b ) => depth[ b ] - depth[ a ] || a - b );
		}
		for ( const i of order ) {
			const node = nodes[ i ];
			const [ x, y ] = toScreen( i );
			// Highlighted pages stay solid at any depth.
			context.globalAlpha = lit( i ) ? ( active ? 1 : fade( i ) ) : 0.18 * fade( i );
			marker( context, shapeOf( node ), x, y, radius( node, i ) );
			if ( isHollow( node ) ) {
				// Hollow: an outline in the category colour around a surface-coloured centre.
				context.fillStyle = colors.surface;
				context.fill();
				context.lineWidth = 2.2;
				context.strokeStyle = colorOf( node );
				context.stroke();
			} else {
				context.fillStyle = colorOf( node );
				context.fill();
				context.lineWidth = 2;
				context.strokeStyle = colors.surface;
				context.stroke();
			}
			if ( active && ( i === selection.focus || selection.ranks.has( i ) ) ) {
				context.beginPath();
				context.arc( x, y, radius( node, i ) * ( shapeOf( node ) === 'triangle' ? 1.3 : 1.1 ) +
					( i === selection.focus ? 5 : 3 ), 0, 2 * Math.PI );
				context.lineWidth = i === selection.focus ? 2.5 : 1.5;
				context.strokeStyle = colors.text;
				context.stroke();
			}
		}

		drawLabels( context, lit, active );
	}

	// Labels go on in priority order: the selected page, highlighted pages, the hovered
	// page, then the best-connected pages. A label that would overlap one already placed is
	// skipped, so zooming in reveals more of them.
	function drawLabels( context, lit, active ) {
		context.globalAlpha = 1;
		context.font = '12px ' + getComputedStyle( root ).fontFamily;
		context.textAlign = 'center';
		context.lineJoin = 'round';
		const priority = ( i ) => {
			if ( active && i === selection.focus ) {
				return 4;
			}
			if ( active && selection.ranks.has( i ) ) {
				return 3;
			}
			return i === hover ? 2 : ( lit( i ) ? 1 : 0 );
		};
		// In three dimensions, pages at the front of the map win ties for a label.
		const weight = ( i ) => nodes[ i ].closeness * persp[ i ];
		const order = nodes.map( ( _, i ) => i ).filter( ( i ) => priority( i ) > 0 )
			.sort( ( a, b ) => priority( b ) - priority( a ) || weight( b ) - weight( a ) || a - b );
		const placed = [];
		const width = canvas.clientWidth, height = canvas.clientHeight;
		// While the map turns, labels of other pages would come and go every frame, so only
		// the selection and the page under the pointer keep theirs.
		const turning = deep && ( spinning || ( drag !== null && drag.orbit && drag.moved ) );
		const limit = turning ? 0 : Math.max( 8, Math.round( 8 * view.scale / baseScale ) );
		let general = 0;
		for ( const i of order ) {
			const important = priority( i ) >= 2;
			if ( !important && general >= limit ) {
				break;
			}
			const [ x, y ] = toScreen( i );
			if ( x < -50 || y < -20 || x > width + 50 || y > height + 20 ) {
				continue;
			}
			const label = shortLabel( nodes[ i ].title );
			const labelWidth = context.measureText( label ).width;
			const r = radius( nodes[ i ], i );
			const box = {
				left: x - labelWidth / 2 - 2,
				right: x + labelWidth / 2 + 2,
				top: y - r - 20,
				bottom: y - r - 3
			};
			const overlaps = placed.some( ( other ) => box.left < other.right && box.right > other.left &&
				box.top < other.bottom && box.bottom > other.top );
			if ( overlaps && i !== hover && !( active && i === selection.focus ) ) {
				continue;
			}
			placed.push( box );
			if ( !important ) {
				general++;
			}
			context.lineWidth = 3;
			context.strokeStyle = colors.surface;
			context.strokeText( label, x, y - r - 6 );
			context.fillStyle = colors.text;
			context.fillText( label, x, y - r - 6 );
		}
	}

	// Selection and the side panel.
	/**
	 * @param {number} index
	 * @param {number|null} distance
	 * @param {number} [from] The selected page, to say whether the two pages link.
	 */
	function pageItem( index, distance, from = -1 ) {
		const node = nodes[ index ];
		const item = element( 'li' );
		item.append( button( 'vs-map-item', node.title, () => selectPage( index, true ) ) );
		const facts = [];
		if ( distance !== null && distance !== undefined ) {
			facts.push( mw.msg( 'vectorsearch-map-distance', Number( distance ).toFixed( 3 ) ) );
		}
		if ( from >= 0 && linksOut !== null ) {
			const out = linksOut[ from ].has( index ), inbound = linksOut[ index ].has( from );
			const state = out && inbound ? 'both' : out ? 'out' : inbound ? 'in' : 'none';
			facts.push( mw.msg( 'vectorsearch-map-link-' + state ) );
		}
		if ( facts.length ) {
			item.append( element( 'span', 'vs-map-meta vs-map-facts', facts.join( ' · ' ) ) );
		}
		return item;
	}

	/** How many pages of one relation the panel lists before a button shows the rest. */
	const RELATION_ROWS = 8;

	function relationGroup( group ) {
		const section = element( 'section', 'vs-map-relation' );
		section.append( element( 'h4', '', mw.msg(
			group.inverse ? 'vectorsearch-map-relation-in' : 'vectorsearch-map-relation-out', group.label ) ) );
		const list = element( 'ul' );
		const add = ( page ) => {
			if ( page.index >= 0 ) {
				const item = pageItem( page.index, null );
				const distance = nodes[ selection.focus ].neighbors.find( ( [ j ] ) => j === page.index );
				if ( distance ) {
					item.append( element( 'span', 'vs-map-meta vs-map-facts', mw.msg( 'vectorsearch-map-nearest-too' ) ) );
				}
				list.append( item );
			} else {
				const item = element( 'li' );
				const link = element( 'a', '', page.title );
				link.href = mw.util.getUrl( page.title );
				item.append( link, element( 'span', 'vs-map-meta vs-map-facts', mw.msg( 'vectorsearch-map-not-on-map' ) ) );
				list.append( item );
			}
		};
		group.pages.slice( 0, RELATION_ROWS ).forEach( add );
		section.append( list );
		if ( group.pages.length > RELATION_ROWS ) {
			const more = button( 'vs-map-more', mw.msg( 'vectorsearch-map-relation-more', group.pages.length - RELATION_ROWS ), () => {
				group.pages.slice( RELATION_ROWS ).forEach( add );
				more.remove();
			} );
			section.append( more );
		}
		return section;
	}

	/**
	 * Load a page's typed relations from Semantic MediaWiki, both directions, as groups of
	 * pages by property. Wikis without Semantic MediaWiki show none.
	 * @param {number} index
	 * @return {Promise<Array|null>}
	 */
	async function loadRelations( index ) {
		const node = nodes[ index ];
		if ( relationCache.has( node.pageid ) || !relationsAvailable ) {
			return relationCache.get( node.pageid ) ?? null;
		}
		let response;
		try {
			response = await api.get( {
				action: 'smwbrowse',
				browse: 'subject',
				params: JSON.stringify( {
					subject: node.dbkey, ns: node.namespace, iw: '', subobject: '',
					options: { dir: 'both', incoming: true }
				} )
			} );
		} catch ( error ) {
			if ( error === 'badvalue' || error === 'unknown_action' ) {
				relationsAvailable = false;
			}
			return null;
		}
		const groups = [];
		for ( const entry of response.query?.data ?? [] ) {
			// Properties whose names start with an underscore are Semantic MediaWiki's own.
			if ( entry.property.startsWith( '_' ) ) {
				continue;
			}
			const pages = [];
			for ( const value of entry.dataitem ?? [] ) {
				// Type 9 is a page; its item reads "DB key#namespace#interwiki#subobject".
				const [ dbkey, ns, iw, sub ] = String( value.item ).split( '#' );
				if ( value.type !== 9 || iw || sub ) {
					continue;
				}
				const title = mw.Title.makeTitle( Number( ns ), dbkey );
				pages.push( {
					title: title ? title.getPrefixedText() : dbkey.replace( /_/g, ' ' ),
					index: byLocation.get( ns + ':' + dbkey ) ?? -1
				} );
			}
			if ( pages.length ) {
				// Pages on the map first, then by title.
				pages.sort( ( a, b ) => ( b.index >= 0 ) - ( a.index >= 0 ) || a.title.localeCompare( b.title ) );
				groups.push( { label: entry.property.replace( /_/g, ' ' ), inverse: entry.direction === 'inverse', pages } );
			}
		}
		groups.sort( ( a, b ) => a.inverse - b.inverse || a.label.localeCompare( b.label ) );
		relationCache.set( node.pageid, groups );
		root.classList.add( 'vs-map-has-relations' );
		return groups;
	}

	function openLink( title ) {
		const link = element( 'a', '', mw.msg( 'vectorsearch-map-open' ) );
		link.href = mw.util.getUrl( title );
		return link;
	}

	function setSelection( next, updateUrl ) {
		// A new selection takes ownership of the view, including while a search is pending.
		request++;
		status.textContent = nodes.length ? '' : mw.msg( 'vectorsearch-empty' );
		selection = next;
		clear.disabled = next === null;
		picker.value = next?.focus >= 0 ? String( nodes[ next.focus ].pageid ) : '';
		if ( next === null ) {
			fitTo = null;
		}
		for ( const entry of legend.querySelectorAll( 'button' ) ) {
			entry.setAttribute( 'aria-pressed', String( next?.kind === 'category' &&
				entry.dataset.category === ( next.category ?? '' ) ) );
		}
		if ( updateUrl ) {
			const url = new URL( location.href );
			for ( const key of [ 'page', 'pageid', 'revid', 'chunk', 'q' ] ) {
				url.searchParams.delete( key );
			}
			if ( next?.kind === 'page' ) {
				url.searchParams.set( 'page', nodes[ next.focus ].pageid );
			} else if ( next?.kind === 'search' ) {
				url.searchParams.set( 'q', next.query );
			}
			history.pushState( null, '', url );
		}
		renderPanel();
		draw();
	}

	function renderPanel() {
		details.replaceChildren();
		const panel = details;
		if ( !selection ) {
			panel.append( element( 'p', 'vs-map-meta', mw.msg( 'vectorsearch-map-pages', nodes.length ) ) );
			return;
		}
		if ( selection.kind === 'page' ) {
			const node = nodes[ selection.focus ];
			panel.append(
				element( 'h2', '', node.title ),
				element( 'p', 'vs-map-meta', ( node.category ?? mw.msg( 'vectorsearch-map-uncategorized' ) ) +
					' · ' + mw.msg( 'vectorsearch-map-closeness', node.closeness ) ),
				openLink( node.title ),
				element( 'h3', '', mw.msg( 'vectorsearch-map-nearest' ) )
			);
			const list = element( 'ol' );
			for ( const [ index, distance ] of selection.ranks ) {
				list.append( pageItem( index, distance, selection.focus ) );
			}
			panel.append( list );
			const groups = relationCache.get( node.pageid );
			if ( groups && groups.length ) {
				panel.append( element( 'h3', '', mw.msg( 'vectorsearch-map-relations' ) ) );
				for ( const group of groups ) {
					panel.append( relationGroup( group ) );
				}
			}
		} else if ( selection.kind === 'category' ) {
			panel.append( element( 'h2', '', selection.category ?? mw.msg( 'vectorsearch-map-uncategorized' ) ) );
			const list = element( 'ul' );
			for ( const index of selection.ranks.keys() ) {
				list.append( pageItem( index, null ) );
			}
			panel.append( list );
		} else {
			if ( selection.anchor ) {
				panel.append(
					element( 'h2', '', selection.anchor.title ),
					element( 'p', 'vs-map-meta', selection.anchor.section || '' ),
					element( 'p', 'vs-map-excerpt', selection.anchor.excerpt ),
					openLink( selection.anchor.title )
				);
			}
			panel.append( element( 'h3', '', mw.msg( selection.anchor ?
				'vectorsearch-map-section-nearest' : 'vectorsearch-map-hits' ) ) );
			if ( !selection.hits.length ) {
				panel.append( element( 'p', '', mw.msg( 'vectorsearch-empty' ) ) );
			}
			const list = element( 'ol' );
			for ( const hit of selection.hits ) {
				const index = byPageId.get( hit.pageid );
				let item;
				if ( index === undefined ) {
					item = element( 'li', '', hit.title + ' · ' + mw.msg( 'vectorsearch-map-not-on-map' ) );
				} else {
					item = pageItem( index, hit.distance, selection.focus );
				}
				if ( hit.section ) {
					item.append( element( 'span', 'vs-map-meta vs-map-facts', hit.section ) );
				}
				list.append( item );
			}
			panel.append( list );
		}
	}

	/**
	 * @param {number} index
	 * @param {boolean} updateUrl
	 * @param {boolean} [frame] Zoom to the page and its nearest pages. A click on the map
	 *   leaves the view where the user put it.
	 */
	function selectPage( index, updateUrl, frame = true ) {
		const ranks = new Map( nodes[ index ].neighbors.map( ( [ j, distance ] ) => [ j, distance ] ) );
		setSelection( { kind: 'page', focus: index, ranks }, updateUrl );
		loadRelations( index ).then( ( groups ) => {
			// Show them only if the page is still the one selected.
			if ( groups && selection?.kind === 'page' && selection.focus === index ) {
				selection.related = new Set( groups.flatMap( ( group ) =>
					group.pages.map( ( page ) => page.index ).filter( ( i ) => i >= 0 && i !== index ) ) );
				renderPanel();
				draw();
			}
		} );
		if ( frame ) {
			userMoved = false;
			fitTo = [ index ].concat( Array.from( ranks.keys() ) );
			fit( fitTo );
		}
	}

	function showHits( kind, hits, extra ) {
		const ranks = new Map();
		let focus = -1;
		for ( const hit of hits ) {
			const index = byPageId.get( hit.pageid );
			if ( index !== undefined ) {
				ranks.set( index, hit.distance );
			}
		}
		if ( extra.anchor ) {
			focus = byPageId.get( extra.anchor.pageid ) ?? -1;
		}
		setSelection( Object.assign( { kind, focus, ranks, hits }, extra ), extra.updateUrl );
		const visible = Array.from( ranks.keys() ).concat( focus >= 0 ? [ focus ] : [] );
		if ( visible.length ) {
			userMoved = false;
			fitTo = visible;
			fit( fitTo );
		}
	}

	async function search( query, updateUrl ) {
		const id = ++request;
		status.textContent = mw.msg( 'vectorsearch-loading' );
		try {
			const response = await api.post( {
				action: 'vectorsearch', query, mode: 'page', limit: 20, formatversion: 2
			} );
			if ( id === request ) {
				status.textContent = '';
				showHits( 'search', response.vectorsearch.results, { query, updateUrl } );
			}
		} catch ( error ) {
			if ( id === request ) {
				status.textContent = mw.msg( 'vectorsearch-failed' );
			}
		}
	}

	async function fromSection( seed ) {
		const id = ++request;
		status.textContent = mw.msg( 'vectorsearch-loading' );
		try {
			const response = await api.post( Object.assign( {
				action: 'vectorsearch', explore: true, limit: 20, formatversion: 2
			}, seed ) );
			if ( id === request ) {
				status.textContent = '';
				showHits( 'section', response.vectorsearch.results, { anchor: response.vectorsearch.anchor } );
			}
		} catch ( error ) {
			if ( id === request ) {
				status.textContent = mw.msg( error === 'vectorsearch-anchor' ?
					'apierror-vectorsearch-anchor' : 'vectorsearch-failed' );
			}
		}
	}

	function applyUrl() {
		const current = new URLSearchParams( location.search );
		const page = Number( current.get( 'page' ) );
		const seed = {};
		for ( const key of [ 'pageid', 'revid', 'chunk' ] ) {
			if ( /^\d+$/.test( current.get( key ) ?? '' ) ) {
				seed[ key ] = current.get( key );
			}
		}
		if ( Object.keys( seed ).length === 3 ) {
			fromSection( seed );
		} else if ( current.get( 'q' ) ) {
			input.value = current.get( 'q' );
			search( current.get( 'q' ), false );
		} else if ( byPageId.has( page ) ) {
			selectPage( byPageId.get( page ), false );
		} else {
			setSelection( null, false );
		}
	}

	// Pointer input: drag to pan (in three dimensions, drag to turn and shift-drag to pan),
	// wheel to zoom, click a dot to select it. Any of these stops the map turning on its own.
	canvas.addEventListener( 'pointerdown', ( event ) => {
		spinning = false;
		drag = {
			x: event.offsetX, y: event.offsetY, viewX: view.x, viewY: view.y, yaw, pitch,
			orbit: deep && !event.shiftKey, moved: false
		};
		canvas.setPointerCapture( event.pointerId );
	} );
	canvas.addEventListener( 'pointermove', ( event ) => {
		if ( drag ) {
			const dx = event.offsetX - drag.x, dy = event.offsetY - drag.y;
			if ( drag.moved || Math.hypot( dx, dy ) > 4 ) {
				drag.moved = true;
				if ( drag.orbit ) {
					// Turning keeps the frame, so it does not count as moving the view.
					yaw = drag.yaw + dx * 0.008;
					pitch = Math.max( -1.4, Math.min( 1.4, drag.pitch + dy * 0.008 ) );
				} else {
					userMoved = true;
					view.x = drag.viewX + dx;
					view.y = drag.viewY + dy;
				}
				draw();
			}
			return;
		}
		const index = nodeAt( event.offsetX, event.offsetY );
		if ( index !== hover ) {
			hover = index;
			canvas.style.cursor = index >= 0 ? 'pointer' : '';
			if ( index >= 0 ) {
				const node = nodes[ index ];
				tooltip.textContent = node.title + ' · ' +
					( node.category ?? mw.msg( 'vectorsearch-map-uncategorized' ) ) + ' · ' +
					mw.msg( 'vectorsearch-map-closeness', node.closeness );
				tooltip.hidden = false;
				// Keep the tooltip inside the map, clear of the zoom buttons.
				const [ x, y ] = toScreen( index );
				const half = tooltip.offsetWidth / 2;
				const right = canvas.clientWidth - controls.offsetWidth - 16;
				tooltip.style.left = Math.max( half + 4, Math.min( x, right - half ) ) + 'px';
				tooltip.style.top = Math.max( tooltip.offsetHeight + 18, y ) + 'px';
			}
			tooltip.hidden = index < 0;
			draw();
		}
	} );
	canvas.addEventListener( 'pointerup', ( event ) => {
		if ( drag && !drag.moved ) {
			const index = nodeAt( event.offsetX, event.offsetY );
			if ( index >= 0 ) {
				selectPage( index, true, false );
			} else if ( selection ) {
				setSelection( null, true );
			}
		}
		const turned = drag !== null && drag.orbit && drag.moved;
		drag = null;
		if ( turned ) {
			// Labels return once the map stops turning.
			draw();
		}
	} );
	canvas.addEventListener( 'pointerleave', () => {
		hover = -1;
		tooltip.hidden = true;
		draw();
	} );
	canvas.addEventListener( 'wheel', ( event ) => {
		event.preventDefault();
		spinning = false;
		zoomBy( Math.exp( -event.deltaY * 0.0015 ), event.offsetX, event.offsetY );
	}, { passive: false } );
	picker.addEventListener( 'change', () => {
		const index = byPageId.get( Number( picker.value ) );
		if ( index !== undefined ) {
			selectPage( index, true );
		} else {
			setSelection( null, true );
		}
	} );
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		const query = input.value.trim();
		if ( query ) {
			search( query, true );
		}
	} );
	window.addEventListener( 'popstate', () => {
		const wanted = new URLSearchParams( location.search ).get( 'view' ) === '3d';
		if ( simulation && wanted !== deep ) {
			setDeep( wanted, false );
		}
		applyUrl();
	} );
	new ResizeObserver( () => ( userMoved ? draw() : fit( fitTo ) ) ).observe( canvas );
	// Follow theme changes from the operating system and from the skin's own setting.
	const recolor = () => {
		readColors();
		draw();
	};
	window.matchMedia( '(prefers-color-scheme: dark)' ).addEventListener( 'change', recolor );
	new MutationObserver( recolor ).observe( document.documentElement, { attributeFilter: [ 'class', 'data-bs-theme' ] } );

	// Wiki links between map pages, loaded after the map is drawn. A failure leaves the map
	// without link styles.
	async function loadLinks() {
		const index = new Map( nodes.map( ( node, i ) => [ node.title, i ] ) );
		const out = nodes.map( () => new Set() );
		const ids = nodes.map( ( node ) => node.pageid );
		const batches = [];
		for ( let i = 0; i < ids.length; i += 50 ) {
			batches.push( ids.slice( i, i + 50 ) );
		}
		await inParallel( batches, async ( batch ) => {
			let next = {};
			do {
				const response = await api.get( Object.assign( {
					action: 'query',
					prop: 'links',
					pageids: batch.join( '|' ),
					plnamespace: ( config.VectorSearchNamespaces || [] ).join( '|' ),
					pllimit: 'max',
					formatversion: 2
				}, next ) );
				for ( const page of response.query?.pages ?? [] ) {
					const from = byPageId.get( page.pageid );
					for ( const link of page.links ?? [] ) {
						const to = index.get( link.title );
						if ( from !== undefined && to !== undefined && to !== from ) {
							out[ from ].add( to );
						}
					}
				}
				next = response.continue ?? null;
			} while ( next );
		} );
		linksOut = out;
		root.classList.add( 'vs-map-has-links' );
		renderPanel();
		draw();
	}

	// One animation loop runs while the layout settles or the map turns on its own.
	// The loop waits until colours and the starting selection are known, as the map did
	// before it could be three-dimensional.
	let settling = false, looping = false, ready = false;
	function animate() {
		settling = settling && simulation.step( 6 );
		if ( spinning ) {
			yaw += SPIN;
			spun += SPIN;
			spinning = spun < 2 * Math.PI;
		}
		if ( userMoved ) {
			draw();
		} else {
			fit( fitTo );
		}
		looping = settling || spinning;
		if ( looping ) {
			requestAnimationFrame( animate );
		}
	}

	function startLoop() {
		if ( ready && !looping ) {
			looping = true;
			requestAnimationFrame( animate );
		}
	}

	// Switch between the flat and the three-dimensional map, laying it out again.
	function setDeep( next, updateUrl ) {
		deep = next;
		spinning = deep && !reducedMotion.matches;
		spun = 0;
		dimension.textContent = mw.msg( deep ? 'vectorsearch-map-2d' : 'vectorsearch-map-3d' );
		dimension.title = mw.msg( deep ? 'vectorsearch-map-view-2d' : 'vectorsearch-map-view-3d' );
		dimension.setAttribute( 'aria-label', dimension.title );
		hint.hidden = !deep;
		root.classList.toggle( 'vs-map-deep', deep );
		if ( updateUrl ) {
			const url = new URL( location.href );
			if ( deep ) {
				url.searchParams.set( 'view', '3d' );
			} else {
				url.searchParams.delete( 'view' );
			}
			history.pushState( null, '', url );
		}
		userMoved = false;
		simulation = createSimulation( nodes, edges, { dimensions: deep ? 3 : 2 } );
		settling = true;
		startLoop();
	}

	async function start() {
		readColors();
		let response;
		for ( let attempt = 0; ; attempt++ ) {
			try {
				response = await api.get( { action: 'vectorsearchmap', formatversion: 2 } );
				break;
			} catch ( error ) {
				// Wait up to about half an hour for a first build before giving up.
				if ( error === 'vectorsearch-map-building' && attempt < 120 ) {
					// The job queue is building the first map of a large wiki; ask again shortly.
					note.textContent = mw.msg( 'vectorsearch-map-building' );
					await new Promise( ( resolve ) => setTimeout( resolve, 15000 ) );
					continue;
				}
				note.textContent = mw.msg( error === 'vectorsearch-map-size' ? 'vectorsearch-map-size' : 'vectorsearch-failed' );
				return;
			}
		}
		note.hidden = true;
		nodes = response.vectorsearchmap.pages.map( ( page ) => Object.assign( { closeness: 0, slot: -1, category: null }, page, {
			// The API sends neighbours and their distances as two lists; pair them up.
			neighbors: page.neighbors.map( ( j, k ) => [ j, page.distances[ k ] ] )
		} ) );
		byPageId = new Map( nodes.map( ( node, i ) => [ node.pageid, i ] ) );
		byLocation = new Map( nodes.map( ( node, i ) => [ node.namespace + ':' + node.dbkey, i ] ) );
		// Edges join each page to its closest pages, once per pair. Closer pairs pull harder.
		const seen = new Map();
		nodes.forEach( ( node, i ) => {
			for ( const [ j, distance ] of node.neighbors.slice( 0, EDGE_NEIGHBORS ) ) {
				const key = Math.min( i, j ) + ':' + Math.max( i, j );
				if ( !seen.has( key ) ) {
					seen.set( key, { source: Math.min( i, j ), target: Math.max( i, j ), distance } );
				}
			}
		} );
		edges = Array.from( seen.values() );
		// A loop rather than Math.min( ...list ), which overflows the call stack on a large map.
		let low = Infinity, high = -Infinity;
		for ( const edge of edges ) {
			low = Math.min( low, edge.distance );
			high = Math.max( high, edge.distance );
		}
		for ( const edge of edges ) {
			edge.weight = 0.2 + 0.8 * ( high > low ? ( high - edge.distance ) / ( high - low ) : 1 );
		}
		for ( const node of nodes ) {
			for ( const [ j ] of node.neighbors.slice( 0, EDGE_NEIGHBORS ) ) {
				nodes[ j ].closeness++;
			}
		}
		setDeep( deep, false );
		dimension.disabled = false;
		status.textContent = nodes.length ? '' : mw.msg( 'vectorsearch-empty' );
		try {
			await loadCategories();
		} catch ( error ) {
			// The map stays usable without category colours.
		}
		for ( const node of [ ...nodes ].sort( ( a, b ) => a.title.localeCompare( b.title ) ) ) {
			const option = element( 'option', '', node.title );
			option.value = String( node.pageid );
			picker.append( option );
		}
		picker.hidden = !nodes.length;
		submit.disabled = false;
		applyUrl();
		ready = true;
		startLoop();
		loadLinks().catch( () => {} );
	}

	start();
}() );
