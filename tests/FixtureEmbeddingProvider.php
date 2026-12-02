<?php

use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingProvider;
use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingVector;

final class VectorSearchFixtureEmbeddingProvider implements EmbeddingProvider {
	public function embed( array $texts ): array {
		file_put_contents( '/tmp/vectorsearch-fixture-inputs', count( $texts ) . "\n", FILE_APPEND );
		return array_map( static function ( string $text ): array {
			$vector = array_fill( 0, EmbeddingVector::DIMENSIONS, 0.0 );
			$vector[0] = 1.0;
			return $vector;
		}, $texts );
	}
}
