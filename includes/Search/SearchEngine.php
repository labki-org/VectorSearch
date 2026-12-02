<?php

namespace MediaWiki\Extension\VectorSearch\Search;

use MediaWiki\Extension\VectorSearch\Source\MediaWikiPageSource;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\Extension\VectorSearch\Storage\IndexStore;

final class SearchEngine {
	public function __construct(
		private readonly IndexStore $store,
		private readonly MediaWikiPageSource $source,
		private readonly string $embeddingKey
	) {
	}

	/** @param list<int> $namespaces */
	public function getIndexLag( array $namespaces ): array {
		return $this->store->getIndexLag( $namespaces, $this->embeddingKey );
	}

	/**
	 * @param list<float> $vector
	 * @param list<int> $namespaces
	 * @param callable(PageSourceIdentity):bool $canRead
	 */
	public function search( array $vector, array $namespaces, int $limit, bool $groupByPage, callable $canRead ): array {
		$candidates = $this->store->findNearest( $vector, $this->embeddingKey, $namespaces, $limit * 8 );
		$identities = [];
		$seen = [];
		$results = [];
		foreach ( $candidates as $row ) {
			$pageId = (int)$row->vsp_page;
			if ( $groupByPage && isset( $seen[$pageId] ) ) {
				continue;
			}
			if ( !array_key_exists( $pageId, $identities ) ) {
				$current = $this->source->getIdentity( $pageId );
				$identities[$pageId] = $current !== null && $canRead( $current ) ? $current : null;
			}
			$current = $identities[$pageId];
			if ( $current === null || $current->revisionId !== (int)$row->vsp_indexed_rev ||
				$current->namespace !== (int)$row->vsp_namespace || $current->dbKey !== $row->vsp_dbkey ||
				!is_numeric( $row->distance ) || !is_finite( (float)$row->distance )
			) {
				continue;
			}
			$seen[$pageId] = true;
			$results[] = [
				'pageid' => $current->pageId,
				'revid' => $current->revisionId,
				'timestamp' => wfTimestamp( TS_ISO_8601, $current->revisionTimestamp ),
				'title' => $current->displayTitle,
				'section' => $row->vsc_section,
				'excerpt' => mb_strcut( $row->vsc_text, 0, 512, 'UTF-8' ),
				'distance' => (float)$row->distance,
			];
			if ( count( $results ) === $limit ) {
				break;
			}
		}
		return $results;
	}
}
