<?php

use MediaWiki\Extension\VectorSearch\Indexing\ChunkPlanner;
use MediaWiki\Extension\VectorSearch\Indexing\IndexPageJob;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\Extension\VectorSearch\Storage\PageIndexState;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;

final class VectorSearchReconcileIndex extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'VectorSearch' );
		$this->addDescription( 'Inspect or queue wiki pages and existing VectorSearch entries in bounded batches.' );
		$this->addOption( 'queue', 'Enqueue work for pending pages. Default: inspect only.' );
		$this->addOption( 'all', 'Continue through every batch and print totals. Default: one batch.' );
		$this->addOption( 'after', 'Resume after this page ID.', false, true );
		$this->addOption( 'limit', 'Maximum page IDs per batch (1–1000, default 100).', false, true );
	}

	public function execute(): void {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if ( !$config->get( 'VectorSearchEnabled' ) ) {
			$this->fatalError( 'Enable the VectorSearch schema before inspecting the index.' );
		}
		$after = filter_var( $this->getOption( 'after', '0' ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => 0, 'max_range' => 0xFFFFFFFF ],
		] );
		$limit = filter_var( $this->getOption( 'limit', '100' ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => 1, 'max_range' => 1000 ],
		] );
		if ( $after === false || $limit === false ) {
			$this->fatalError( 'Use a valid page ID cursor and a limit of 1 through 1000.' );
		}

		$namespaces = $config->get( 'VectorSearchNamespaces' );
		$embeddingKey = ChunkPlanner::embeddingKey(
			$config->get( 'VectorSearchEmbeddingEndpoint' ), $config->get( 'VectorSearchEmbeddingModel' )
		);
		$totals = [ 'scanned' => 0, 'pending' => 0, 'queued' => 0 ];
		do {
			$batch = $this->reconcileBatch( $services, $namespaces, $embeddingKey, $after, $limit );
			foreach ( $totals as $key => $total ) {
				$totals[$key] = $total + $batch[$key];
			}
			$after = $batch['nextAfter'];
		} while ( $this->hasOption( 'all' ) && $after !== null );

		$this->output( json_encode( $totals + [ 'nextAfter' => $after ], JSON_THROW_ON_ERROR ) . "\n" );
	}

	private function reconcileBatch(
		MediaWikiServices $services, array $namespaces, string $embeddingKey, int $after, int $limit
	): array {
		$db = $this->getPrimaryDB();
		$current = $namespaces ? $db->newSelectQueryBuilder()
			->select( 'page_id' )
			->from( 'page' )
			->where( [ 'page_namespace' => $namespaces, 'page_is_redirect' => 0 ] )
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
		$store = $services->getService( 'VectorSearch.IndexStore' );
		$source = $services->getService( 'VectorSearch.PageSource' );
		$pending = 0;
		$queued = 0;
		foreach ( $pageIds as $pageId ) {
			$page = $source->getIdentity( $pageId );
			$state = $store->getState( $pageId );
			$dirty = $page !== null
				? !$this->matches( $page, $state, $embeddingKey )
				: $state !== null && ( $state->desiredRevision !== null || $store->hasChunks( $pageId ) );
			if ( $dirty ) {
				$pending++;
				if ( $this->hasOption( 'queue' ) ) {
					$services->getJobQueueGroup()->push( new IndexPageJob( [ 'pageId' => $pageId ] ) );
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

	private function matches( PageSourceIdentity $page, ?PageIndexState $state, string $embeddingKey ): bool {
		return $state !== null && $state->desiredRevision === $page->revisionId &&
			$state->indexedRevision === $page->revisionId && $state->namespace === $page->namespace &&
			$state->dbKey === $page->dbKey && $state->embeddingKey === $embeddingKey;
	}
}

$maintClass = VectorSearchReconcileIndex::class;
require_once RUN_MAINTENANCE_IF_MAIN;
