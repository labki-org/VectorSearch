<?php

use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingVector;
use MediaWiki\Extension\VectorSearch\Embedding\OpenAIEmbeddingProvider;
use MediaWiki\Extension\VectorSearch\Embedding\ProviderException;

require_once __DIR__ . '/../../includes/Embedding/EmbeddingProvider.php';
require_once __DIR__ . '/../../includes/Embedding/EmbeddingVector.php';
require_once __DIR__ . '/../../includes/Embedding/OpenAIEmbeddingProvider.php';
require_once __DIR__ . '/../../includes/Embedding/ProviderException.php';

function expectProvider( bool $condition, string $message ): void {
	if ( !$condition ) {
		throw new RuntimeException( $message );
	}
}

$first = array_fill( 0, 768, 0 );
$first[0] = 0.5;
$second = $first;
$second[1] = -0.25;
$response = [
	'data' => [
		[ 'index' => 1, 'embedding' => $second ],
		[ 'index' => 0, 'embedding' => $first ],
	],
];
$status = 200;
$body = json_encode( $response, JSON_THROW_ON_ERROR );
$calls = 0;
$transport = static function ( string $url, string $key, string $payload ) use ( &$calls, &$status, &$body ): array {
	$calls++;
	expectProvider( $url === 'https://fixture.invalid/v1/embeddings', 'Incorrect destination.' );
	expectProvider( $key === 'test-only-secret', 'Incorrect fixture credential.' );
	expectProvider( json_decode( $payload, true, 8, JSON_THROW_ON_ERROR ) === [
		'model' => 'test-model',
		'input' => [ 'First', 'Second' ],
		'dimensions' => 768,
		'encoding_format' => 'float',
	], 'Incorrect embedding request payload.' );
	return [ $status, $body ];
};
$provider = new OpenAIEmbeddingProvider( 'https://fixture.invalid/v1/embeddings', 'test-model', 'test-only-secret', $transport );
$vectors = $provider->embed( [ 'First', 'Second' ] );
expectProvider( $vectors === [ EmbeddingVector::normalize( $first ), EmbeddingVector::normalize( $second ) ],
	'Provider reordered vectors incorrectly.' );

foreach ( [ [], [ '' ], [ "\xff" ], [ str_repeat( 'x', 4097 ) ], array_fill( 0, 17, 'item' ) ] as $texts ) {
	try {
		$provider->embed( $texts );
		throw new RuntimeException( 'Invalid input was accepted.' );
	} catch ( InvalidArgumentException ) {
		expectProvider( $calls === 1, 'Invalid input reached the embedding endpoint.' );
	}
}
foreach ( [ 0 => true, 301 => false, 401 => false, 408 => true, 429 => true, 503 => true ] as $http => $retryable ) {
	$status = $http;
	$body = 'sensitive fixture response';
	try {
		$provider->embed( [ 'First', 'Second' ] );
		throw new RuntimeException( "Unexpected success for HTTP $status." );
	} catch ( ProviderException $error ) {
		expectProvider( $error->isRetryable === $retryable, "Wrong retry classification for HTTP $status." );
		expectProvider( $error->getMessage() === 'Embedding request failed.', 'Provider failure exposed response data.' );
	}
}

$status = 200;
$duplicate = $response;
$duplicate['data'][0]['index'] = 0;
$short = $response;
array_pop( $short['data'][0]['embedding'] );
$missing = [ 'data' => [ $response['data'][0] ] ];
foreach ( [ '{', '123', '{"data":[false,false]}', json_encode( $duplicate ), json_encode( $short ), json_encode( $missing ) ] as $body ) {
	try {
		$provider->embed( [ 'First', 'Second' ] );
		throw new RuntimeException( 'Invalid response was accepted.' );
	} catch ( ProviderException $error ) {
		expectProvider( !$error->isRetryable, 'Malformed responses are permanent failures.' );
	}
}

foreach ( [ 0, 1.0e-200, 1.0e200, NAN, INF, '1' ] as $bad ) {
	$badVector = array_fill( 0, 768, 0 );
	$badVector[0] = $bad;
	try {
		EmbeddingVector::normalize( $badVector );
		throw new RuntimeException( 'Invalid float32 vector was accepted.' );
	} catch ( InvalidArgumentException ) {
	}
}

foreach ( [ 'http://fixture.invalid', 'https://secret@fixture.invalid', 'https://fixture.invalid/?key=secret' ] as $url ) {
	try {
		new OpenAIEmbeddingProvider( $url, 'test-model', 'test-only-secret', $transport );
		throw new RuntimeException( 'Insecure endpoint configuration was accepted.' );
	} catch ( InvalidArgumentException ) {
	}
}
echo "Embedding provider checks passed.\n";
