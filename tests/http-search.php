<?php

function requestApi( CurlHandle $curl, array $params, bool $post = false ): array {
	$params += [ 'format' => 'json', 'formatversion' => 2 ];
	$payload = http_build_query( $params );
	curl_setopt( $curl, CURLOPT_URL, 'http://127.0.0.1/api.php' . ( $post ? '' : "?$payload" ) );
	if ( $post ) {
		curl_setopt( $curl, CURLOPT_POSTFIELDS, $payload );
	} else {
		curl_setopt( $curl, CURLOPT_HTTPGET, true );
	}
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'Could not contact the local API fixture.' );
	}
	return json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
}

function expect( bool $condition, string $message ): void {
	if ( !$condition ) {
		throw new RuntimeException( $message );
	}
}

function getSpecialPage( CurlHandle $curl, string $title ): string {
	curl_setopt( $curl, CURLOPT_URL, 'http://127.0.0.1/index.php?title=' . rawurlencode( $title ) );
	curl_setopt( $curl, CURLOPT_HTTPGET, true );
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'Could not contact the local wiki fixture.' );
	}
	return $body;
}

function hasSearchForm( CurlHandle $curl ): bool {
	$body = getSpecialPage( $curl, 'Special:VectorSearch' );
	return str_contains( $body, 'id="vectorsearch-form"' ) &&
		str_contains( $body, 'ext.vectorsearch' );
}

function hasMap( CurlHandle $curl ): bool {
	$body = getSpecialPage( $curl, 'Special:VectorSearch/Map' );
	return str_contains( $body, 'id="vectorsearch-map"' ) &&
		str_contains( $body, 'ext.vectorsearch.map' );
}

/** Check the map's shape and return its page titles. */
function mapTitles( array $response ): array {
	$pages = $response['vectorsearchmap']['pages'] ?? null;
	expect( is_array( $pages ), 'The map request failed: ' . json_encode( $response ) );
	foreach ( $pages as $i => $page ) {
		expect( is_finite( (float)$page['x'] ) && is_finite( (float)$page['y'] ) && is_finite( (float)$page['z'] ),
			'A map position was not finite.' );
		expect( count( $page['neighbors'] ) === count( $page['distances'] ),
			'A map page did not give one distance per neighbour.' );
		foreach ( $page['neighbors'] as $k => $j ) {
			expect( is_int( $j ) && $j !== $i && isset( $pages[$j] ) && is_numeric( $page['distances'][$k] ),
				'A map neighbour did not refer to another page on the map.' );
		}
	}
	return array_column( $pages, 'title' );
}

function canLogIn( CurlHandle $curl, string $user, string $password ): bool {
	$token = requestApi( $curl, [ 'action' => 'query', 'meta' => 'tokens', 'type' => 'login' ] );
	$result = requestApi( $curl, [
		'action' => 'login',
		'lgname' => $user,
		'lgpassword' => $password,
		'lgtoken' => $token['query']['tokens']['logintoken'] ?? '',
	], true );
	return ( $result['login']['result'] ?? '' ) === 'Success';
}

function login( CurlHandle $curl, string $user, string $password ): void {
	expect( canLogIn( $curl, $user, $password ), 'Could not log into the synthetic wiki.' );
}

$curl = curl_init();
curl_setopt_array( $curl, [
	CURLOPT_COOKIEFILE => '',
	CURLOPT_RETURNTRANSFER => true,
	CURLOPT_TIMEOUT => 10,
] );
$query = [ 'action' => 'vectorsearch', 'query' => 'method', 'namespace' => '0' ];
$scenario = $argv[1] ?? '';
if ( $scenario === 'policy-change' ) {
	login( $curl, 'Admin', 'disposable-admin' );
	$result = requestApi( $curl, $query, true );
	expect( ( $result['vectorsearch']['results'] ?? null ) === [],
		'Search returned chunks published under the previous extraction policy.' );
	echo "VectorSearch policy change fixture passed.\n";
	exit;
}
if ( $scenario === 'bot-revoked' ) {
	expect( !canLogIn( $curl, 'Admin@VectorSearchFixture', str_repeat( 'e', 32 ) ),
		'An invalidated bot password still authenticated.' );
	echo "VectorSearch bot credential revocation passed.\n";
	exit;
}
if ( $scenario === 'bot-grants' ) {
	login( $curl, 'Admin@BasicFixture', str_repeat( 'b', 32 ) );
	expect( isset( requestApi( $curl, $query, true )['error'] ),
		'A bot without the vectorsearch grant received results.' );
	curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
	login( $curl, 'Admin@VectorSearchFixture', str_repeat( 'e', 32 ) );
	$result = requestApi( $curl, $query, true );
	expect( count( $result['vectorsearch']['results'] ?? [] ) === 1, 'The scoped bot received no result.' );
	echo "VectorSearch bot grant fixture passed.\n";
	exit;
}
if ( $scenario === 'explore-neighbors' ) {
	login( $curl, 'Admin', 'disposable-admin' );
	$search = requestApi( $curl, $query + [ 'explore' => 1 ], true );
	$results = array_column( $search['vectorsearch']['results'] ?? [], null, 'title' );
	$seed = $results['VectorSearch queue fixture'] ?? null;
	$neighbor = $results['VectorSearch untracked fixture'] ?? null;
	expect( $seed !== null && $neighbor !== null, 'The Explore fixture pages were not indexed.' );
	$response = requestApi( $curl, [
		'action' => 'vectorsearch',
		'explore' => 1,
		'pageid' => $seed['pageid'],
		'revid' => $seed['revid'],
		'chunk' => $seed['chunk'],
	], true );
	$hits = array_column( $response['vectorsearch']['results'] ?? [], null, 'pageid' );
	expect( isset( $hits[$neighbor['pageid']] ) && !isset( $hits[$seed['pageid']] ) &&
		(float)$hits[$neighbor['pageid']]['distance'] === 0.0,
		'Explore did not return the matching neighbor at its fixture cosine distance.' );
	echo "VectorSearch Explore neighbors fixture passed.\n";
	exit;
}
if ( $scenario === 'map' ) {
	$map = [ 'action' => 'vectorsearchmap', 'namespace' => '0' ];
	expect( isset( requestApi( $curl, $map )['error'] ), 'An anonymous visitor received the map.' );
	login( $curl, 'Reader', 'disposable-reader' );
	expect( isset( requestApi( $curl, $map )['error'] ), 'A reader without the search right received the map.' );
	curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
	login( $curl, 'Admin', 'disposable-admin' );
	$titles = mapTitles( requestApi( $curl, $map ) );
	expect( in_array( 'VectorSearch queue fixture', $titles, true ) &&
		in_array( 'VectorSearch untracked fixture', $titles, true ), 'The map lacked an indexed page.' );
	expect( mapTitles( requestApi( $curl, $map ) ) === $titles, 'A repeated map request changed.' );
	curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
	login( $curl, 'ScopedReader', 'disposable-scoped' );
	$scoped = mapTitles( requestApi( $curl, $map ) );
	expect( !in_array( 'VectorSearch queue fixture', $scoped, true ) &&
		count( $scoped ) === count( $titles ) - 1, 'The map disclosed a page that the caller cannot read.' );
	echo "VectorSearch map fixture passed.\n";
	exit;
}
if ( $scenario === 'public' ) {
	// Anonymous visitors on a wiki that grants them the search right.
	expect( hasSearchForm( $curl ), 'An anonymous visitor could not use the granted search form.' );
	expect( hasMap( $curl ), 'An anonymous visitor could not open the granted map.' );
	$titles = mapTitles( requestApi( $curl, [ 'action' => 'vectorsearchmap', 'namespace' => '0' ] ) );
	expect( in_array( 'VectorSearch untracked fixture', $titles, true ) &&
		!in_array( 'VectorSearch queue fixture', $titles, true ),
		'The anonymous map did not match the pages an anonymous visitor can read.' );
	$found = array_column( requestApi( $curl, $query + [ 'limit' => 50 ], true )['vectorsearch']['results'] ?? [], 'title' );
	expect( in_array( 'VectorSearch untracked fixture', $found, true ) &&
		!in_array( 'VectorSearch queue fixture', $found, true ),
		'Anonymous search failed or disclosed a page that anonymous visitors cannot read.' );
	$limited = false;
	for ( $attempt = 0; $attempt < 4 && !$limited; $attempt++ ) {
		$limited = ( requestApi( $curl, $query, true )['error']['code'] ?? '' ) === 'ratelimited';
	}
	expect( $limited, 'Anonymous search ignored the per-IP rate limit.' );
	echo "VectorSearch public access fixture passed.\n";
	exit;
}
if ( $scenario === 'map-building' ) {
	// Above the page limit, the first map is left to the job queue.
	login( $curl, 'Admin', 'disposable-admin' );
	$response = requestApi( $curl, [ 'action' => 'vectorsearchmap' ] );
	expect( ( $response['error']['code'] ?? '' ) === 'vectorsearch-map-building',
		'The first map of a wiki above the page limit was not left to the job queue.' );
	echo "VectorSearch map building fixture passed.\n";
	exit;
}
if ( $scenario === 'map-size' ) {
	// After the job has stored the map, a viewer who can read every page gets it at any size,
	// and a viewer who cannot gets a map of their own, within the page limit.
	login( $curl, 'Admin', 'disposable-admin' );
	$titles = mapTitles( requestApi( $curl, [ 'action' => 'vectorsearchmap' ] ) );
	expect( in_array( 'VectorSearch queue fixture', $titles, true ) && count( $titles ) > 1,
		'The stored map was not served above the page limit.' );
	curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
	login( $curl, 'ScopedReader', 'disposable-scoped' );
	$response = requestApi( $curl, [ 'action' => 'vectorsearchmap' ] );
	expect( ( $response['error']['code'] ?? '' ) === 'vectorsearch-map-size',
		'A viewer who cannot read every page received a map above the page limit.' );
	echo "VectorSearch map size fixture passed.\n";
	exit;
}
if ( $scenario === 'map-doomed' || $scenario === 'map-deleted' ) {
	login( $curl, 'Admin', 'disposable-admin' );
	$titles = mapTitles( requestApi( $curl, [ 'action' => 'vectorsearchmap' ] ) );
	expect( in_array( 'VectorSearch doomed fixture', $titles, true ) === ( $scenario === 'map-doomed' ),
		$scenario === 'map-doomed' ? 'The rebuilt map lacked a new page.' : 'The stored map showed a deleted page.' );
	echo "VectorSearch map fixture passed ($scenario).\n";
	exit;
}
if ( $scenario === 'map-stale' ) {
	// After the index changes, the stored map is still served while a rebuild is queued.
	login( $curl, 'Admin', 'disposable-admin' );
	mapTitles( requestApi( $curl, [ 'action' => 'vectorsearchmap' ] ) );
	echo "VectorSearch stale map fixture passed.\n";
	exit;
}
if ( in_array( $scenario, [ 'lag-current', 'lag-pending', 'lag-cap' ], true ) ) {
	login( $curl, 'Admin', 'disposable-admin' );
	$response = requestApi( $curl, $query, true );
	$expected = match ( $scenario ) {
		'lag-current' => 0,
		'lag-pending' => 2,
		'lag-cap' => 1,
	};
	expect( ( $response['vectorsearch']['indexLag'] ?? null ) === [
		'pending' => $expected,
		'isLowerBound' => $scenario === 'lag-cap',
	], 'The index lag count or lower-bound flag was incorrect.' );
	echo "VectorSearch index lag fixture passed ($scenario).\n";
	exit;
}
expect( isset( requestApi( $curl, $query, true )['error'] ), 'Anonymous search unexpectedly succeeded.' );
expect( !hasSearchForm( $curl ), 'Anonymous visitor received the search form.' );
expect( !hasMap( $curl ), 'Anonymous visitor received the map.' );
login( $curl, 'Reader', 'disposable-reader' );
expect( isset( requestApi( $curl, $query, true )['error'] ), 'A reader without the search right received results.' );
expect( !hasSearchForm( $curl ), 'A reader without the search right received the form.' );
expect( !hasMap( $curl ), 'A reader without the search right received the map.' );
curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
login( $curl, 'ScopedReader', 'disposable-scoped' );
$restricted = requestApi( $curl, $query, true );
expect( isset( $restricted['vectorsearch']['results'] ) && $restricted['vectorsearch']['results'] === [],
	'Search disclosed a result that the caller cannot read.' );
curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
login( $curl, 'Admin', 'disposable-admin' );
expect( hasSearchForm( $curl ), 'An authorized user could not use the search form.' );
expect( hasMap( $curl ), 'An authorized user could not open the map.' );
$specialPages = getSpecialPage( $curl, 'Special:SpecialPages' );
expect(
	preg_match( '/id="mw-specialpagesgroup-labki">Labki<\/h2>\s*<div[^>]*><ul>(.*?)<\/ul>/s', $specialPages, $labki ) === 1 &&
		str_contains( $labki[1], 'data-search-index-0="vectorsearch"' ),
	'Special:VectorSearch was not listed in the Labki group.'
);
expect( isset( requestApi( $curl, $query )['error'] ), 'Search accepted a GET request.' );
expect( isset( requestApi( $curl, array_replace( $query, [ 'namespace' => '1' ] ), true )['error'] ),
	'Search accepted a namespace that is not approved.' );

$chunks = requestApi( $curl, $query + [ 'mode' => 'chunk' ], true );
$excerpts = array_column( $chunks['vectorsearch']['results'] ?? [], 'excerpt' );
if ( ( $argv[1] ?? '' ) === 'stale' ) {
	expect( $excerpts === [], 'Search exposed an outdated excerpt before the next job ran.' );
	$page = requestApi( $curl, [
		'action' => 'query',
		'prop' => 'revisions',
		'titles' => 'VectorSearch queue fixture',
		'rvprop' => 'ids',
		'rvlimit' => 2,
	] )['query']['pages'][0];
	$stale = requestApi( $curl, [
		'action' => 'vectorsearch',
		'explore' => 1,
		'pageid' => $page['pageid'],
		'revid' => $page['revisions'][1]['revid'],
		'chunk' => 0,
	], true );
	expect( ( $stale['error']['code'] ?? '' ) === 'vectorsearch-anchor',
		'Explore accepted a seed from an outdated revision.' );
} else {
	expect( $excerpts === [ 'Revised text.', 'Stable method.' ], 'Chunk search did not return the current revision.' );
	$pages = requestApi( $curl, $query + [ 'mode' => 'page' ], true );
	$hits = $pages['vectorsearch']['results'] ?? [];
	expect( count( $hits ) === 1 && $hits[0]['title'] === 'VectorSearch queue fixture' &&
		$hits[0]['revid'] > 0 && is_numeric( $hits[0]['distance'] ) && (float)$hits[0]['distance'] === 0.0, 'Page grouping did not publish a usable match.' );
	$revisions = requestApi( $curl, [
		'action' => 'query',
		'prop' => 'revisions',
		'pageids' => $hits[0]['pageid'],
		'rvprop' => 'ids|timestamp',
	] );
	$latest = $revisions['query']['pages'][0]['revisions'][0] ?? [];
	foreach ( array_merge( $hits, $chunks['vectorsearch']['results'] ) as $hit ) {
		expect( isset( $latest['revid'], $latest['timestamp'] ) && $hit['revid'] === $latest['revid'] &&
			( $hit['timestamp'] ?? null ) === $latest['timestamp'],
			'Search did not return the ISO 8601 timestamp of the current revision.' );
	}
	$unavailable = requestApi( $curl, array_replace( $query, [ 'query' => 'fixture provider unavailable' ] ), true );
	expect( ( $unavailable['error']['code'] ?? '' ) === 'vectorsearch-provider',
		'Provider failure did not return the expected sanitized error.' );
	expect( !array_key_exists( 'chunk', $hits[0] ), 'Plain search unexpectedly returned Explore metadata.' );
	$explore = requestApi( $curl, $query + [ 'explore' => 1 ], true );
	$seed = $explore['vectorsearch']['results'][0] ?? [];
	expect( isset( $seed['chunk'] ) && is_int( $seed['chunk'] ) && $seed['pageid'] === $hits[0]['pageid'],
		'An Explore search result lacked a usable seed.' );
	$anchorRequest = [
		'action' => 'vectorsearch',
		'explore' => 1,
		'pageid' => $seed['pageid'],
		'revid' => $seed['revid'],
		'chunk' => $seed['chunk'],
	];
	$neighborhood = requestApi( $curl, $anchorRequest, true )['vectorsearch'] ?? [];
	$anchor = $neighborhood['anchor'] ?? [];
	foreach ( [ 'pageid', 'revid', 'chunk', 'section', 'excerpt' ] as $field ) {
		expect( array_key_exists( $field, $anchor ) && $anchor[$field] === $seed[$field],
			'Explore did not return the selected chunk as the anchor.' );
	}
	expect( ( $neighborhood['results'] ?? null ) === [], 'Explore included the seed page among neighbors.' );
	curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
	login( $curl, 'ScopedReader', 'disposable-scoped' );
	$restrictedAnchor = requestApi( $curl, $anchorRequest, true );
	expect( ( $restrictedAnchor['error']['code'] ?? '' ) === 'vectorsearch-anchor',
		'Explore disclosed an anchor the caller cannot read.' );
}
echo "VectorSearch HTTP fixture passed.\n";
