( function () {
	'use strict';

	const root = document.getElementById( 'vectorsearch-explore' );
	if ( !root ) {
		return;
	}

	const api = new mw.Api();
	const seedFields = [ 'pageid', 'revid', 'chunk' ];
	const slots = [
		[ 50, 50 ],
		[ 50, 12 ], [ 74, 12 ], [ 87, 31 ], [ 87, 50 ], [ 87, 69 ], [ 74, 88 ],
		[ 50, 88 ], [ 26, 88 ], [ 13, 69 ], [ 13, 50 ], [ 13, 31 ], [ 26, 12 ]
	];
	let positions = new Map();
	let request = 0;

	function element( tag, className, text ) {
		const node = document.createElement( tag );
		node.className = className;
		node.textContent = text ?? '';
		return node;
	}

	function message( key, ...params ) {
		return mw.msg( 'vectorsearch-explore-' + key, ...params );
	}

	const search = element( 'a', '', message( 'search' ) );
	search.href = mw.util.getUrl( 'Special:VectorSearch' );
	const back = element( 'button', 'vs-explore-back', message( 'back' ) );
	back.type = 'button';
	back.addEventListener( 'click', () => history.back() );

	const status = element( 'p', 'vs-explore-status' );
	status.setAttribute( 'role', 'status' );
	const content = element( 'div', 'vs-explore-content' );
	root.append( search, back, status, content );

	function detailLabel( hit ) {
		return hit.section ? hit.title + ' · ' + hit.section : hit.title;
	}

	function select( hit ) {
		const url = new URL( location.href );
		for ( const field of seedFields ) {
			url.searchParams.set( field, hit[ field ] );
		}
		history.pushState( { vectorSearchDepth: ( history.state?.vectorSearchDepth ?? 0 ) + 1 }, '', url );
		load( true );
	}

	async function getCategories( hits ) {
		const categories = new Map();
		let next;
		try {
			do {
				const response = await api.get( {
					action: 'query',
					prop: 'categories',
					pageids: hits.map( ( hit ) => hit.pageid ).join( '|' ),
					clshow: '!hidden',
					cllimit: 'max',
					formatversion: 2,
					...next
				} );
				for ( const page of response.query?.pages ?? [] ) {
					if ( !page.missing && !page.invalid ) {
						const title = page.categories?.[ 0 ]?.title;
						if ( !categories.get( page.pageid ) ) {
							categories.set( page.pageid, title ?? null );
						}
					}
				}
				next = response.continue;
			} while ( next && hits.some( ( hit ) => !categories.get( hit.pageid ) ) );
		} catch {
			// The search result remains usable if category metadata is unavailable.
			for ( const [ id, category ] of categories ) {
				if ( category === null ) {
					categories.delete( id );
				}
			}
		}
		return categories;
	}

	function categoryColor( category ) {
		if ( !category ) {
			return '#77818d';
		}
		let hash = 0;
		for ( const character of category ) {
			hash = Math.imul( 31, hash ) + character.codePointAt( 0 ) | 0;
		}
		return 'hsl(' + ( ( hash >>> 0 ) % 360 ) + ', 55%, 52%)';
	}

	function categoryLabel( category ) {
		if ( category === undefined ) {
			return message( 'category-unavailable' );
		}
		if ( category === null ) {
			return message( 'uncategorized' );
		}
		return category.slice( category.indexOf( ':' ) + 1 );
	}

	function allocatePositions( hits ) {
		const next = new Map();
		const used = new Set();
		for ( const hit of hits ) {
			const slot = positions.get( hit.pageid );
			if ( slot !== undefined ) {
				next.set( hit.pageid, slot );
				used.add( slot );
			}
		}
		for ( const hit of hits ) {
			if ( !next.has( hit.pageid ) ) {
				const slot = slots.findIndex( ( _, index ) => !used.has( index ) );
				next.set( hit.pageid, slot );
				used.add( slot );
			}
		}
		positions = next;
	}

	function pageLink( hit ) {
		const link = element( 'a', '', hit.title );
		link.href = mw.util.getUrl( hit.title );
		return link;
	}

	function renderGraph( anchor, hits, categories ) {
		allocatePositions( [ anchor, ...hits ] );
		const viewport = element( 'div', 'vs-explore-viewport' );
		const graph = element( 'div', 'vs-explore-graph' );
		graph.setAttribute( 'role', 'group' );
		graph.setAttribute( 'aria-label', message( 'neighbors' ) );
		viewport.append( graph );

		const canvas = element( 'canvas', 'vs-explore-edges' );
		canvas.width = 1000;
		canvas.height = 580;
		canvas.setAttribute( 'aria-hidden', 'true' );
		graph.append( canvas );
		const context = canvas.getContext( '2d' );
		if ( context ) {
			const [ x, y ] = slots[ positions.get( anchor.pageid ) ];
			context.strokeStyle = '#7c8999';
			context.lineWidth = 1.5;
			for ( const hit of hits ) {
				const [ targetX, targetY ] = slots[ positions.get( hit.pageid ) ];
				context.beginPath();
				context.moveTo( canvas.width * x / 100, canvas.height * y / 100 );
				context.lineTo( canvas.width * targetX / 100, canvas.height * targetY / 100 );
				context.stroke();
			}
		}

		for ( const hit of [ anchor, ...hits ] ) {
			const selected = hit === anchor;
			const node = element( selected ? 'span' : 'button', 'vs-explore-node', hit.title );
			const category = categories.get( hit.pageid );
			node.title = detailLabel( hit ) + ' · ' + categoryLabel( category );
			node.setAttribute( 'aria-label', node.title );
			node.style.setProperty( '--vs-category', categoryColor( category ) );
			const [ x, y ] = slots[ positions.get( hit.pageid ) ];
			node.style.left = x + '%';
			node.style.top = y + '%';
			if ( selected ) {
				node.setAttribute( 'aria-current', 'true' );
			} else {
				node.type = 'button';
				node.addEventListener( 'click', () => select( hit ) );
			}
			graph.append( node );
		}
		return viewport;
	}

	function renderLegend( categories ) {
		const legend = element( 'ul', 'vs-explore-legend' );
		legend.setAttribute( 'aria-label', message( 'category-legend' ) );
		const unique = Array.from( new Set( categories ) );
		unique.sort( ( a, b ) => categoryLabel( a ).localeCompare( categoryLabel( b ) ) );
		for ( const category of unique ) {
			const item = element( 'li', '', categoryLabel( category ) );
			item.style.setProperty( '--vs-category', categoryColor( category ) );
			legend.append( item );
		}
		return legend;
	}

	function renderMatch( hit, category ) {
		const item = element( 'li', 'vs-explore-match' );
		const explore = element( 'button', 'vs-explore-match-button', detailLabel( hit ) );
		explore.type = 'button';
		explore.addEventListener( 'click', () => select( hit ) );
		const distance = Number( hit.distance ).toFixed( 3 );
		item.append(
			explore,
			element( 'p', 'vs-explore-meta', categoryLabel( category ) + ' · ' + message( 'distance', distance ) ),
			element( 'p', 'vs-explore-excerpt', hit.excerpt ),
			pageLink( hit )
		);
		return item;
	}

	async function load( moveFocus = false ) {
		const id = ++request;
		back.hidden = !history.state?.vectorSearchDepth;
		const params = new URLSearchParams( location.search );
		const seed = {};
		for ( const field of seedFields ) {
			const value = params.get( field );
			if ( value === null || !/^\d+$/u.test( value ) ) {
				content.replaceChildren();
				status.textContent = message( 'missing' );
				return;
			}
			seed[ field ] = value;
		}
		status.textContent = mw.msg( 'vectorsearch-loading' );
		try {
			const response = await api.post( {
				action: 'vectorsearch', explore: true, ...seed, limit: slots.length - 1, formatversion: 2
			} );
			const anchor = response.vectorsearch.anchor;
			const hits = response.vectorsearch.results.filter( ( hit ) => hit.pageid !== anchor.pageid );
			if ( id !== request ) {
				return;
			}
			const categories = await getCategories( [ anchor, ...hits ] );
			if ( id !== request ) {
				return;
			}
			const selected = element( 'h2', '', message( 'current' ) );
			selected.tabIndex = -1;
			const selectedLink = element( 'p', 'vs-explore-selection' );
			selectedLink.append( pageLink( anchor ) );
			if ( anchor.section ) {
				selectedLink.append( ' · ' + anchor.section );
			}
			const nearest = element( 'ol', 'vs-explore-matches' );
			for ( const hit of hits ) {
				nearest.append( renderMatch( hit, categories.get( hit.pageid ) ) );
			}
			content.replaceChildren(
				selected,
				selectedLink,
				element( 'p', 'vs-explore-excerpt', anchor.excerpt ),
				element( 'p', '', message( 'intro' ) ),
				renderGraph( anchor, hits, categories ),
				renderLegend( [ anchor, ...hits ].map( ( hit ) => categories.get( hit.pageid ) ) ),
				element( 'h2', '', message( 'neighbors' ) ),
				hits.length ? nearest : element( 'p', '', message( 'empty' ) )
			);
			status.textContent = '';
			if ( moveFocus ) {
				selected.focus( { preventScroll: true } );
			}
		} catch ( error ) {
			if ( id === request ) {
				content.replaceChildren();
				status.textContent = mw.msg( error === 'vectorsearch-anchor' ?
					'apierror-vectorsearch-anchor' : 'vectorsearch-failed' );
			}
		}
	}

	window.addEventListener( 'popstate', () => load( true ) );
	load();
}() );
