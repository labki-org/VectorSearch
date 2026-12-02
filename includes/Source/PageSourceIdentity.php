<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Source;

/**
 * Identity and current revision of an eligible source page.
 */
readonly class PageSourceIdentity {
	public function __construct(
		public int $pageId,
		public int $revisionId,
		public string $revisionTimestamp,
		public int $namespace,
		public string $dbKey,
		public string $displayTitle
	) {
	}
}
