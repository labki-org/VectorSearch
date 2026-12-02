<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

final class ChunkInput {
	public function __construct(
		public readonly string $hash,
		public readonly string $section,
		public readonly string $text,
		public readonly string $embeddingInput
	) {
	}
}
