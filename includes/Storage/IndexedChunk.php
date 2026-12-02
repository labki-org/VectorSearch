<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Storage;

use InvalidArgumentException;
use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingVector;

final readonly class IndexedChunk {
	public const MAX_SECTION_BYTES = 1024;

	/** @var list<float> */
	public array $embedding;

	/** @param list<int|float> $embedding */
	public function __construct(
		public string $inputHash,
		public string $section,
		public string $text,
		array $embedding
	) {
		if ( strlen( $section ) > self::MAX_SECTION_BYTES || !preg_match( '//u', $section ) ) {
			throw new InvalidArgumentException( 'The section path must fit in 1,024 bytes of UTF-8.' );
		}
		if ( $text === '' || strlen( $text ) > 0xFFFFFF || !preg_match( '//u', $text ) ) {
			throw new InvalidArgumentException( 'The chunk must contain UTF-8 text that fits in a MEDIUMBLOB.' );
		}
		$this->embedding = EmbeddingVector::normalize( $embedding );
	}
}
