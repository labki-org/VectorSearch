<?php

namespace MediaWiki\Extension\VectorSearch\Embedding;

use Closure;
use InvalidArgumentException;
use JsonException;

final class OpenAIEmbeddingProvider implements EmbeddingProvider {
	public const MAX_BATCH_SIZE = 16;
	public const MAX_INPUT_BYTES = 4096;

	/** @var Closure(string, string, string): array{int, string} */
	private readonly Closure $transport;

	/** @param callable(string, string, string): array{int, string} $transport */
	public function __construct(
		private readonly string $endpoint,
		private readonly string $model,
		private readonly string $apiKey,
		callable $transport
	) {
		$url = parse_url( $endpoint );
		if ( !filter_var( $endpoint, FILTER_VALIDATE_URL ) || ( $url['scheme'] ?? '' ) !== 'https' ||
			isset( $url['user'] ) || isset( $url['pass'] ) || isset( $url['query'] ) || isset( $url['fragment'] )
		) {
			throw new InvalidArgumentException( 'Configure a valid HTTPS embedding endpoint.' );
		}
		if ( trim( $model ) === '' || $apiKey === '' || preg_match( '/[\x00-\x20\x7f]/', $apiKey ) ) {
			throw new InvalidArgumentException( 'Configure an embedding model and valid API key.' );
		}
		$this->transport = Closure::fromCallable( $transport );
	}

	public function embed( array $texts ): array {
		if ( !array_is_list( $texts ) || !$texts || count( $texts ) > self::MAX_BATCH_SIZE ) {
			throw new InvalidArgumentException( 'Invalid embedding batch size.' );
		}
		foreach ( $texts as $text ) {
			if ( !is_string( $text ) || trim( $text ) === '' || strlen( $text ) > self::MAX_INPUT_BYTES ||
				!preg_match( '//u', $text )
			) {
				throw new InvalidArgumentException( 'Embedding inputs must be nonempty and bounded UTF-8 text.' );
			}
		}

		$payload = json_encode( [
			'model' => $this->model,
			'input' => $texts,
			'dimensions' => EmbeddingVector::DIMENSIONS,
			'encoding_format' => 'float',
		], JSON_THROW_ON_ERROR );

		[ $status, $response ] = ( $this->transport )( $this->endpoint, $this->apiKey, $payload );
		if ( $status < 200 || $status >= 300 ) {
			throw new ProviderException(
				'Embedding request failed.',
				$status === 0 || $status === 408 || $status === 429 || $status >= 500
			);
		}

		try {
			return $this->decodeResponse( $response, count( $texts ) );
		} catch ( JsonException | InvalidArgumentException ) {
			throw new ProviderException( 'Invalid embedding response.', false );
		}
	}

	/** @return list<list<float>> */
	private function decodeResponse( string $body, int $count ): array {
		$response = json_decode( $body, true, 16, JSON_THROW_ON_ERROR );
		$records = $response['data'] ?? null;
		if ( !is_array( $records ) || !array_is_list( $records ) || count( $records ) !== $count ) {
			throw new InvalidArgumentException( 'Wrong number of embeddings.' );
		}

		$vectors = [];
		foreach ( $records as $record ) {
			$index = $record['index'] ?? null;
			$components = $record['embedding'] ?? null;
			if ( !is_int( $index ) || $index < 0 || $index >= $count || isset( $vectors[$index] )
				|| !is_array( $components )
			) {
				throw new InvalidArgumentException( 'Invalid embedding record.' );
			}
			$vectors[$index] = EmbeddingVector::normalize( $components );
		}
		ksort( $vectors, SORT_NUMERIC );
		return array_values( $vectors );
	}
}
