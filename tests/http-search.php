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

function hasSearchForm( CurlHandle $curl ): bool {
	curl_setopt( $curl, CURLOPT_URL, 'http://127.0.0.1/index.php?title=Special:VectorSearch' );
	curl_setopt( $curl, CURLOPT_HTTPGET, true );
	$body = curl_exec( $curl );
	return $body !== false && str_contains( $body, 'id="vectorsearch-form"' ) &&
		str_contains( $body, 'ext.vectorsearch' );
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
login( $curl, 'Reader', 'disposable-reader' );
expect( isset( requestApi( $curl, $query, true )['error'] ), 'A reader without the search right received results.' );
expect( !hasSearchForm( $curl ), 'A reader without the search right received the form.' );
curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
login( $curl, 'ScopedReader', 'disposable-scoped' );
$restricted = requestApi( $curl, $query, true );
expect( isset( $restricted['vectorsearch']['results'] ) && $restricted['vectorsearch']['results'] === [],
	'Search disclosed a result that the caller cannot read.' );
curl_setopt( $curl, CURLOPT_COOKIELIST, 'ALL' );
login( $curl, 'Admin', 'disposable-admin' );
expect( hasSearchForm( $curl ), 'An authorized user could not use the search form.' );
expect( isset( requestApi( $curl, $query )['error'] ), 'Search accepted a GET request.' );
expect( isset( requestApi( $curl, array_replace( $query, [ 'namespace' => '1' ] ), true )['error'] ),
	'Search accepted a namespace that is not approved.' );

$chunks = requestApi( $curl, $query + [ 'mode' => 'chunk' ], true );
$excerpts = array_column( $chunks['vectorsearch']['results'] ?? [], 'excerpt' );
if ( ( $argv[1] ?? '' ) === 'stale' ) {
	expect( $excerpts === [], 'Search exposed an outdated excerpt before the next job ran.' );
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
}
echo "VectorSearch HTTP fixture passed.\n";
