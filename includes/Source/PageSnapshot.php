<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Source;

/**
 * Current main-slot source text and the identity under which it was read.
 */
final readonly class PageSnapshot extends PageSourceIdentity {
	public function __construct(
		int $pageId,
		int $revisionId,
		string $revisionTimestamp,
		int $namespace,
		string $dbKey,
		string $displayTitle,
		public string $text
	) {
		parent::__construct( $pageId, $revisionId, $revisionTimestamp, $namespace, $dbKey, $displayTitle );
	}
}
