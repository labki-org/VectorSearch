<?php

namespace MediaWiki\Extension\VectorSearch\Search;

use InvalidArgumentException;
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
	 * List the current indexed pages the viewer can read, in page order.
	 * @param list<int> $namespaces
	 * @param callable(PageSourceIdentity):bool $canRead
	 * @return list<PageSourceIdentity>|null Null when more than $maxPages pages are indexed.
	 */
	public function mapPages( array $namespaces, int $maxPages, callable $canRead ): ?array {
		$rows = $this->store->findPublishedPages( $this->embeddingKey, $namespaces, $maxPages + 1 );
		if ( count( $rows ) > $maxPages ) {
			return null;
		}
		$pages = [];
		foreach ( $rows as $row ) {
			$current = $this->source->getIdentity( (int)$row->vsp_page );
			if ( $current !== null && $this->matchesIdentity( $row, $current ) && $canRead( $current ) ) {
				$pages[] = $current;
			}
		}
		return $pages;
	}

	/**
	 * Build the semantic map for exactly these pages, so that no other page affects it.
	 * @param list<PageSourceIdentity> $pages From mapPages().
	 * @return list<array>|null Null if a publication changed while building the map.
	 */
	public function map( array $pages ): ?array {
		$expected = [];
		foreach ( $pages as $page ) {
			$expected[$page->pageId] = [ $page->revisionId, $page->namespace, $page->dbKey ];
		}
		$vectors = [];
		foreach ( $this->store->getPublishedChunkGroups( $expected, $this->embeddingKey ) as $id => $chunks ) {
			$vectors[$id] = MapBuilder::pageVector( $chunks );
		}
		if ( count( $vectors ) !== count( $pages ) ) {
			return null;
		}
		$layout = ( new MapBuilder() )->build(
			array_map( static fn ( PageSourceIdentity $page ): array => $vectors[$page->pageId], $pages )
		);
		$nodes = [];
		foreach ( $pages as $i => $page ) {
			$nodes[] = [
				'pageid' => $page->pageId,
				'revid' => $page->revisionId,
				'title' => $page->displayTitle,
			] + $layout[$i];
		}
		return $nodes;
	}

	/**
	 * @param list<int> $namespaces
	 * @param callable(PageSourceIdentity):bool $canRead
	 */
	public function explore(
		int $pageId, int $revisionId, int $ordinal, array $namespaces, int $limit, callable $canRead
	): ?array {
		$current = $this->source->getIdentity( $pageId );
		if ( $current === null || $current->revisionId !== $revisionId || !$canRead( $current ) ) {
			return null;
		}
		$row = $this->store->findAnchor( $pageId, $revisionId, $ordinal, $this->embeddingKey, $namespaces );
		if ( $row === null || !$this->matchesIdentity( $row, $current ) ) {
			return null;
		}
		$vector = json_decode( $row->vector_json, true );
		if ( !is_array( $vector ) ) {
			throw new InvalidArgumentException( 'Invalid stored vector' );
		}
		$row->distance = 0.0;
		return [
			'anchor' => $this->formatHit( $row, $current, true ),
			'results' => $this->search( $vector, $namespaces, $limit, true, $canRead, true, $pageId ),
		];
	}

	/**
	 * @param list<float> $vector
	 * @param list<int> $namespaces
	 * @param callable(PageSourceIdentity):bool $canRead
	 */
	public function search(
		array $vector, array $namespaces, int $limit, bool $groupByPage, callable $canRead,
		bool $includeChunk = false, ?int $excludePage = null
	): array {
		$candidates = $this->store->findNearest( $vector, $this->embeddingKey, $namespaces, $limit * 8, $excludePage );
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
			if ( $current === null || !$this->matchesIdentity( $row, $current ) ||
				!is_numeric( $row->distance ) || !is_finite( (float)$row->distance )
			) {
				continue;
			}
			$seen[$pageId] = true;
			$results[] = $this->formatHit( $row, $current, $includeChunk );
			if ( count( $results ) === $limit ) {
				break;
			}
		}
		return $results;
	}

	private function matchesIdentity( object $row, PageSourceIdentity $current ): bool {
		return $current->revisionId === (int)$row->vsp_indexed_rev &&
			$current->namespace === (int)$row->vsp_namespace && $current->dbKey === $row->vsp_dbkey;
	}

	private function formatHit( object $row, PageSourceIdentity $current, bool $includeChunk ): array {
		$hit = [
			'pageid' => $current->pageId,
			'revid' => $current->revisionId,
			'timestamp' => wfTimestamp( TS_ISO_8601, $current->revisionTimestamp ),
			'title' => $current->displayTitle,
			'section' => $row->vsc_section,
			'excerpt' => mb_strcut( $row->vsc_text, 0, 512, 'UTF-8' ),
			'distance' => (float)$row->distance,
		];
		if ( $includeChunk ) {
			$hit['chunk'] = (int)$row->vsc_ordinal;
		}
		return $hit;
	}
}
