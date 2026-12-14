<?php

use MediaWiki\Extension\VectorSearch\Storage\IndexedChunk;
use MediaWiki\Extension\VectorSearch\Storage\IndexStore;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IDatabase;

require_once '/var/www/html/maintenance/Maintenance.php';

final class VectorSearchStoreProbe extends Maintenance {
	public function execute(): void {
		$db = $this->getPrimaryDB();
		if ( $db->getDBname() !== 'vectorsearch_spike' || $db->tablePrefix() !== 'schema_' ) {
			$this->fatalError( 'Run this probe only in the disposable schema test wiki.' );
		}
		$store = new IndexStore( $db );
		$fixtureId = 10001;
		$otherId = 10002;
		$hash = str_repeat( 'ff00275c', 8 );
		$key = str_repeat( '5c2700ff', 8 );
		$nextKey = hash( 'sha256', 'another model' );
		$unrelatedHash = hash( 'sha256', 'unrelated content' );
		$originalVector = array_fill( 0, 768, 0.0 );
		$originalVector[0] = 1.0;
		$changedVector = $originalVector;
		$changedVector[1] = 0.5;
		$originalText = "Original 'quoted' backslash \\ text. Café 猫";
		$replacement = new IndexedChunk( $hash, '', 'Replacement', $changedVector );

		$this->same( null, $store->getState( $fixtureId ), 'missing page' );
		$this->same( [], $store->getReusableVectors( $fixtureId, [] ), 'no requested hashes' );
		$first = $store->markDesired( $fixtureId, 200, 0, 'Original_title' );
		$this->same( [ $fixtureId, 1, 200, null, 0, 'Original_title', null ], array_values( get_object_vars( $first ) ), 'first target' );
		$retry = $store->markDesired( $fixtureId, 200, 0, 'Original_title' );
		$this->same( $first->generation, $retry->generation, 'identical target preserves generation' );

		$this->same( true, $store->replaceChunks( $first, [
			new IndexedChunk( $hash, 'Heading / Café', $originalText, $originalVector ),
			new IndexedChunk( $hash, 'Second heading', 'Duplicate hash', $changedVector ),
		], $key ), 'first publication' );
		$this->same( false, $store->replaceChunks( $retry, [ $replacement ], $key ), 'second pending job cannot publish' );
		$this->same( [ [ 0, 'Heading / Café', $originalText ], [ 1, 'Second heading', 'Duplicate hash' ] ],
			$this->readChunks( $db, $fixtureId ), 'chunk order and quoted text round trip' );
		$expected = [ $fixtureId => [ 200, 0, 'Original_title' ] ];
		$groups = iterator_to_array( $store->getPublishedChunkGroups( $expected, $key ) );
		$this->same( [ $fixtureId ], array_keys( $groups ), 'current publication supplies map vectors' );
		$this->same( 2, count( $groups[$fixtureId] ), 'map vectors retain both current chunks' );
		$this->same( [ $originalVector, $changedVector ], $groups[$fixtureId], 'map vectors decode from binary' );
		$published = $store->markDesired( $fixtureId, 200, 0, 'Original_title' );
		$this->same( [ $first->generation, 200, $key ],
			[ $published->generation, $published->indexedRevision, $published->embeddingKey ],
			'identical target preserves publication and binary embedding key' );

		$other = $store->markDesired( $otherId, 200, 0, 'Other_title' );
		$this->same( true, $store->replaceChunks( $other, [ $replacement ], $nextKey ), 'different page publication' );
		$this->same( [ $hash => $originalVector ], $store->getReusableVectors( $fixtureId, [ $hash, $unrelatedHash ] ),
			'reuse uses the first ordinal and ignores unrelated hashes and pages' );
		$this->same( [ $hash => $changedVector ], $store->getReusableVectors( $otherId, [ $hash ] ), 'reuse scoped to a page' );

		$moved = $store->markDesired( $fixtureId, 200, 3000, 'Renamed_title' );
		$this->same( [ 2, 200, null, 3000, 'Renamed_title', null ],
			[ $moved->generation, $moved->desiredRevision, $moved->indexedRevision, $moved->namespace, $moved->dbKey, $moved->embeddingKey ],
			'move with unchanged revision invalidates current publication' );
		$this->same( false, $store->replaceChunks( $published, [ $replacement ], $key ), 'stale job for previous title' );
		$this->same( [ $hash => $originalVector ], $store->getReusableVectors( $fixtureId, [ $hash ] ), 'move retains reuse candidates' );

		$this->checkRollbackOnError( $db, $store, $moved, $hash, $nextKey, $changedVector );
		$this->same( [ [ 0, 'Heading / Café', $originalText ], [ 1, 'Second heading', 'Duplicate hash' ] ],
			$this->readChunks( $db, $fixtureId ), 'failed insertion rolls back the chunk deletion' );
		$this->same( null, $store->getState( $fixtureId )->indexedRevision, 'failed insertion does not publish revision' );
		$this->same( null, $store->getState( $fixtureId )->embeddingKey, 'failed insertion does not publish model' );
		$this->same( true, $store->replaceChunks( $moved, [ $replacement ], $nextKey ), 'successful replacement' );
		$this->same( [ [ 0, '', 'Replacement' ] ], $this->readChunks( $db, $fixtureId ), 'replacement removes old ordinals' );
		$this->same( $nextKey, $store->getState( $fixtureId )->embeddingKey, 'replacement publishes its embedding key' );

		$this->same( [], iterator_to_array( $store->getPublishedChunkGroups( $expected, $nextKey ) ),
			'map rejects a same-revision publication under a moved title' );
		$beforeEdit = [ $fixtureId => [ 200, 3000, 'Renamed_title' ] ];
		$edited = $store->markDesired( $fixtureId, 201, 3000, 'Renamed_title' );
		$this->same( true, $store->replaceChunks( $edited, [ $replacement ], $nextKey ),
			'publish a newer map revision' );
		$this->same( [], iterator_to_array( $store->getPublishedChunkGroups( $beforeEdit, $nextKey ) ),
			'map rejects vectors published after the selected revision' );

		$oldTombstone = $store->markDesired( $fixtureId, null, 3000, 'Renamed_title' );
		$restored = $store->markDesired( $fixtureId, 201, 3000, 'Renamed_title' );
		$this->same( false, $store->purge( $oldTombstone ), 'old tombstone cannot purge a restored page' );
		$this->same( [ [ 0, '', 'Replacement' ] ], $this->readChunks( $db, $fixtureId ), 'stale purge preserves candidates' );
		$this->same( true, $store->replaceChunks( $restored, [], $key ), 'empty page publishes with no chunks' );
		$this->same( [], $this->readChunks( $db, $fixtureId ), 'empty replacement removes old chunks' );
		$this->same( [ 201, $key ],
			[ $store->getState( $fixtureId )->indexedRevision, $store->getState( $fixtureId )->embeddingKey ], 'empty page metadata' );

		$this->same( [], $store->findPublishedPages( $key, [ 3000 ], 10 ),
			'pages with no chunks do not count toward the map' );

		$pack = static fn ( array $vector ): string => pack( 'g*', ...$vector );
		$nearest = $store->findNearestPages( [
			1 => $pack( [ 1.0, 0.0, 0.0 ] ),
			2 => $pack( [ 0.8, 0.6, 0.0 ] ),
			3 => $pack( [ 0.6, 0.8, 0.0 ] ),
			4 => $pack( [ 0.8, 0.6, 0.0 ] ),
		], 2 );
		$round = static fn ( array $list ): array => array_map(
			static fn ( array $pair ): array => [ $pair[0], round( $pair[1], 4 ) ], $list );
		$this->same( [ [ 2, 0.2 ], [ 4, 0.2 ] ], $round( $nearest[1] ), 'map neighbours tie by page ID' );
		$this->same( [ [ 4, 0.0 ], [ 3, 0.04 ] ], $round( $nearest[2] ), 'map neighbours are nearest first' );
		$this->same( [], $store->findNearestPages( [], 2 ), 'no map vectors give no neighbours' );

		$signature = $store->getPublishedSignature( $nextKey, [ 0 ] );
		$this->same( $signature, $store->getPublishedSignature( $nextKey, [ 0 ] ), 'the published signature is stable' );
		$deleteOther = $store->markDesired( $otherId, null, 0, 'Other_title' );
		$this->same( true, $store->purge( $deleteOther ), 'current tombstone purges' );
		$this->same( true, $signature !== $store->getPublishedSignature( $nextKey, [ 0 ] ),
			'withdrawing a page changes the published signature' );
		$this->same( true, $store->purge( $deleteOther ), 'repeated purge is idempotent' );
		$this->same( [], $store->getReusableVectors( $otherId, [ $hash ] ), 'purge removes vectors' );
		$keptTombstone = $store->getState( $otherId );
		$this->same( [ $deleteOther->generation, null, null, null ],
			[ $keptTombstone->generation, $keptTombstone->desiredRevision, $keptTombstone->indexedRevision, $keptTombstone->embeddingKey ],
			'purge retains the generation fence' );
		$this->output( "VectorSearch transactional index store passed.\n" );
	}

	private function checkRollbackOnError(
		IDatabase $db, IndexStore $store,
		\MediaWiki\Extension\VectorSearch\Storage\PageIndexState $state,
		string $hash, string $embeddingKey, array $vector
	): void {
		$table = $db->tableName( 'vectorsearch_chunk' );
		$db->query( "ALTER TABLE $table ADD CONSTRAINT store_test_reject CHECK (vsc_text <> 'Rejected')", __METHOD__ );
		try {
			$store->replaceChunks( $state, [ new IndexedChunk( $hash, '', 'Rejected', $vector ) ], $embeddingKey );
			$this->fatalError( 'Database rejected no rows during the rollback test.' );
		} catch ( DBQueryError $exception ) {
			if ( !str_contains( $exception->getMessage(), 'store_test_reject' ) ) {
				throw $exception;
			}
		} finally {
			$db->query( "ALTER TABLE $table DROP CONSTRAINT store_test_reject", __METHOD__ );
		}
	}

	private function readChunks( IDatabase $db, int $pageId ): array {
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'vsc_ordinal', 'vsc_section', 'vsc_text' ] )
			->from( 'vectorsearch_chunk' )
			->where( [ 'vsc_page' => $pageId ] )
			->orderBy( 'vsc_ordinal' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$chunks = [];
		foreach ( $rows as $row ) {
			$chunks[] = [ (int)$row->vsc_ordinal, $row->vsc_section, $row->vsc_text ];
		}
		return $chunks;
	}

	private function same( mixed $expected, mixed $actual, string $case ): void {
		if ( $expected !== $actual ) {
			$this->fatalError( "Index store invariant failed: $case" );
		}
	}
}

$maintClass = VectorSearchStoreProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
