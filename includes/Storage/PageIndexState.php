<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Storage;

/** A snapshot of the index state for a single MediaWiki page ID. */
final readonly class PageIndexState {
	public function __construct(
		public int $pageId,
		public int $generation,
		public ?int $desiredRevision,
		public ?int $indexedRevision,
		public int $namespace,
		public string $dbKey,
		public ?string $embeddingKey
	) {
	}
}
