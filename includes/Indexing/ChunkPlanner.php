<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingVector;
use MediaWiki\Extension\VectorSearch\WikitextChunker;

final class ChunkPlanner {
	private const EXTRACTION_VERSION = 'wikitext-source-1';
	private const STRUCTURED_EXTRACTION_VERSION = 'wikitext-source-structured-4';

	public function __construct( private readonly WikitextChunker $chunker ) {
	}

	public static function embeddingKey( string $endpoint, string $model, bool $indexStructuredValues = false ): string {
		return hash( 'sha256', json_encode( [
			$indexStructuredValues ? self::STRUCTURED_EXTRACTION_VERSION : self::EXTRACTION_VERSION,
			$endpoint,
			$model,
			EmbeddingVector::DIMENSIONS,
		], JSON_THROW_ON_ERROR ) );
	}

	/** @return list<ChunkInput> */
	public function plan( string $title, string $source, string $embeddingKey, bool $category = false ): array {
		$chunks = [];
		foreach ( $this->chunker->chunk( $source, category: $category ) as $chunk ) {
			$section = implode( ' > ', $chunk['section'] );
			$input = $section === ''
				? "$title\n\n" . $chunk['text']
				: "$title\n$section\n\n" . $chunk['text'];
			$chunks[] = new ChunkInput(
				hash( 'sha256', "$embeddingKey\0$input" ),
				$section,
				$chunk['text'],
				$input
			);
		}
		return $chunks;
	}
}
