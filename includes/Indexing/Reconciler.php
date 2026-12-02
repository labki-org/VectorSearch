<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use MediaWiki\Extension\VectorSearch\Source\MediaWikiPageSource;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\Extension\VectorSearch\Storage\IndexStore;
use MediaWiki\Extension\VectorSearch\Storage\PageIndexState;
use MediaWiki\JobQueue\JobQueueGroup;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Compares current eligible pages with index state in bounded page ID batches.
 */
final class Reconciler {
	/** @param list<int> $namespaces */
	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly MediaWikiPageSource $source,
		private readonly IndexStore $store,
		private readonly JobQueueGroup $jobs,
		private readonly array $namespaces,
		private readonly string $embeddingKey
	) {
	}

	/**
	 * @param int $after Exclusive page ID cursor
	 * @param int $limit Maximum page IDs to inspect
	 * @param bool $queue Whether to enqueue index work for pending pages
	 * @return array{scanned:int,pending:int,queued:int,nextAfter:?int}
	 */
	public function reconcileBatch( int $after, int $limit, bool $queue ): array {
		$db = $this->dbProvider->getPrimaryDatabase();
		$current = $this->namespaces ? $db->newSelectQueryBuilder()
			->select( 'page_id' )
			->from( 'page' )
			->where( [ 'page_namespace' => $this->namespaces, 'page_is_redirect' => 0 ] )
			->andWhere( $db->expr( 'page_id', '>', $after ) )
			->orderBy( 'page_id' )
			->limit( $limit + 1 )
			->caller( __METHOD__ )
			->fetchFieldValues() : [];
		$indexed = $db->newSelectQueryBuilder()
			->select( 'vsp_page' )
			->from( 'vectorsearch_page' )
			->where( $db->expr( 'vsp_page', '>', $after ) )
			->orderBy( 'vsp_page' )
			->limit( $limit + 1 )
			->caller( __METHOD__ )
			->fetchFieldValues();

		$pageIds = array_values( array_unique( array_map( 'intval', [ ...$current, ...$indexed ] ) ) );
		sort( $pageIds, SORT_NUMERIC );
		$hasMore = count( $pageIds ) > $limit;
		$pageIds = array_slice( $pageIds, 0, $limit );
		$pending = 0;
		$queued = 0;
		foreach ( $pageIds as $pageId ) {
			$page = $this->source->getIdentity( $pageId );
			$state = $this->store->getState( $pageId );
			$dirty = $page !== null
				? !$this->matches( $page, $state )
				: $state !== null && ( $state->desiredRevision !== null || $this->store->hasChunks( $pageId ) );
			if ( $dirty ) {
				$pending++;
				if ( $queue ) {
					$this->jobs->push( new IndexPageJob( [ 'pageId' => $pageId ] ) );
					$queued++;
				}
			}
		}

		return [
			'scanned' => count( $pageIds ),
			'pending' => $pending,
			'queued' => $queued,
			'nextAfter' => $hasMore ? end( $pageIds ) : null,
		];
	}

	private function matches( PageSourceIdentity $page, ?PageIndexState $state ): bool {
		return $state !== null && $state->desiredRevision === $page->revisionId &&
			$state->indexedRevision === $page->revisionId && $state->namespace === $page->namespace &&
			$state->dbKey === $page->dbKey && $state->embeddingKey === $this->embeddingKey;
	}
}
