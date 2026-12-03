( function () {
	'use strict';

	const form = document.getElementById( 'vectorsearch-form' );
	if ( !form ) {
		return;
	}
	const input = document.getElementById( 'vectorsearch-query' );
	const status = document.getElementById( 'vectorsearch-status' );
	const results = document.getElementById( 'vectorsearch-results' );
	const submit = form.querySelector( 'button' );
	const api = new mw.Api();

	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		const query = input.value.trim();
		if ( !query ) {
			return;
		}

		submit.disabled = true;
		results.replaceChildren();
		status.textContent = mw.msg( 'vectorsearch-loading' );
		try {
			const response = await api.post( { action: 'vectorsearch', query, explore: true, formatversion: 2 } );
			const hits = response.vectorsearch.results;
			for ( const hit of hits ) {
				const item = document.createElement( 'li' );
				const link = document.createElement( 'a' );
				link.href = mw.util.getUrl( hit.title );
				link.textContent = hit.title;
				item.append( link );
				if ( hit.section ) {
					item.append( ' · ', hit.section );
				}
				const explore = document.createElement( 'a' );
				explore.href = mw.util.getUrl( 'Special:VectorSearch/Explore', {
					pageid: hit.pageid,
					revid: hit.revid,
					chunk: hit.chunk
				} );
				explore.textContent = mw.msg( 'vectorsearch-explore-link' );
				item.append( ' · ', explore );
				const excerpt = document.createElement( 'p' );
				excerpt.textContent = hit.excerpt;
				item.append( excerpt );
				results.append( item );
			}
			status.textContent = hits.length ? '' : mw.msg( 'vectorsearch-empty' );
		} catch ( error ) {
			status.textContent = mw.msg( 'vectorsearch-failed' );
		} finally {
			submit.disabled = false;
		}
	} );
	submit.disabled = false;
}() );
