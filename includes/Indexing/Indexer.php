<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use Closure;
use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingProvider;
use MediaWiki\Extension\VectorSearch\Embedding\OpenAIEmbeddingProvider;
use MediaWiki\Extension\VectorSearch\Embedding\ProviderException;
use MediaWiki\Extension\VectorSearch\Source\MediaWikiPageSource;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\Extension\VectorSearch\Storage\IndexedChunk;
use MediaWiki\Extension\VectorSearch\Storage\IndexStore;
use Wikimedia\Rdbms\LBFactory;

final class Indexer {
	/** @param Closure():EmbeddingProvider $provider */
	public function __construct(
		private readonly MediaWikiPageSource $source,
		private readonly IndexStore $store,
		private readonly LBFactory $dbFactory,
		private readonly ChunkPlanner $planner,
		private readonly string $embeddingKey,
		private readonly Closure $provider
	) {
	}

	/** Returns false when a concurrent wiki change requires a retry. */
	public function index( int $pageId ): bool {
		$page = $this->source->get( $pageId );
		if ( $page === null ) {
			$state = $this->store->getState( $pageId );
			if ( $state === null ) {
				return true;
			}
			$expected = $this->store->markDesired( $pageId, null, $state->namespace, $state->dbKey );
			return $this->source->getIdentity( $pageId ) === null && $this->store->purge( $expected );
		}

		$expected = $this->store->markDesired( $pageId, $page->revisionId, $page->namespace, $page->dbKey );
		if ( $expected->indexedRevision === $page->revisionId && $expected->embeddingKey === $this->embeddingKey ) {
			return true;
		}

		$inputs = $this->planner->plan( $page->displayTitle, $page->text, $this->embeddingKey, $page->namespace === NS_CATEGORY );
		$hashes = array_values( array_unique( array_map( static fn ( ChunkInput $chunk ) => $chunk->hash, $inputs ) ) );
		$vectors = $this->store->getReusableVectors( $pageId, $hashes );
		$missing = [];
		foreach ( $inputs as $input ) {
			if ( !isset( $vectors[$input->hash] ) ) {
				$missing[$input->hash] = $input->embeddingInput;
			}
		}

		foreach ( array_chunk( $missing, OpenAIEmbeddingProvider::MAX_BATCH_SIZE, true ) as $batch ) {
			if ( !$this->isCurrent( $page ) ) {
				return false;
			}
			// Commit desired state and release database locks before waiting on the provider.
			$this->dbFactory->commitPrimaryChanges( __METHOD__ );
			$embedded = ( $this->provider )()->embed( array_values( $batch ) );
			if ( count( $embedded ) !== count( $batch ) ) {
				throw new ProviderException( 'Embedding provider returned the wrong number of vectors.', false );
			}
			$vectors += array_combine( array_keys( $batch ), $embedded );
		}

		$chunks = [];
		foreach ( $inputs as $input ) {
			$chunks[] = new IndexedChunk( $input->hash, $input->section, $input->text, $vectors[$input->hash] );
		}
		return $this->isCurrent( $page ) &&
			$this->store->replaceChunks( $expected, $chunks, $this->embeddingKey );
	}

	private function isCurrent( PageSourceIdentity $expected ): bool {
		$current = $this->source->getIdentity( $expected->pageId );
		return $current !== null &&
			$current->revisionId === $expected->revisionId &&
			$current->namespace === $expected->namespace &&
			$current->dbKey === $expected->dbKey;
	}
}
