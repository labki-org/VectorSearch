<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Storage;

use InvalidArgumentException;
use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingVector;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\RawSQLValue;
use Wikimedia\Rdbms\SelectQueryBuilder;

final class IndexStore {
	private const PAGE = 'vectorsearch_page';
	private const CHUNK = 'vectorsearch_chunk';
	private const MAX_PAGE_OR_REVISION_ID = 0xFFFFFFFF;
	private const LAG_SCAN_LIMIT = 1000;
	private const MAP_SCRATCH = 'vectorsearch_map_scratch';

	public function __construct( private readonly IDatabase $primaryDb ) {
	}

	/**
	 * Record the authoritative current target. The caller resolves it from the primary wiki
	 * database. A null revision marks a page whose searchable content must be purged.
	 */
	public function markDesired( int $pageId, ?int $revisionId, int $namespace, string $dbKey ): PageIndexState {
		self::validateId( $pageId );
		if ( $revisionId !== null ) {
			self::validateId( $revisionId );
		}
		if ( $namespace < -2147483648 || $namespace > 2147483647 ||
			$dbKey === '' || strlen( $dbKey ) > 255 || !preg_match( '//u', $dbKey )
		) {
			throw new InvalidArgumentException( 'Invalid page namespace or title key.' );
		}

		return $this->primaryDb->doAtomicSection( __METHOD__, function () use (
			$pageId, $revisionId, $namespace, $dbKey
		): PageIndexState {
			$target = [
				'vsp_desired_rev' => $revisionId,
				'vsp_namespace' => $namespace,
				'vsp_dbkey' => $dbKey,
			];
			// Ensure that even two creators contend on the same existing row.
			$this->primaryDb->newInsertQueryBuilder()
				->insertInto( self::PAGE )
				->row( $target + [
					'vsp_page' => $pageId,
					'vsp_generation' => 1,
					'vsp_indexed_rev' => null,
					'vsp_embedding_key' => null,
				] )
				->onDuplicateKeyUpdate()
				->uniqueIndexFields( 'vsp_page' )
				->set( [ 'vsp_page' => $pageId ] )
				->caller( __METHOD__ )
				->execute();

			$current = $this->readState( $pageId, true );
			if ( $current->desiredRevision === $revisionId &&
				$current->namespace === $namespace && $current->dbKey === $dbKey
			) {
				return $current;
			}

			$generation = $current->generation + 1;
			// Old chunks remain available for reuse, with no published revision or model key.
			$this->primaryDb->newUpdateQueryBuilder()
				->update( self::PAGE )
				->set( $target + [
					'vsp_generation' => $generation,
					'vsp_indexed_rev' => null,
					'vsp_embedding_key' => null,
				] )
				->where( [ 'vsp_page' => $pageId ] )
				->caller( __METHOD__ )
				->execute();
			return new PageIndexState( $pageId, $generation, $revisionId, null, $namespace, $dbKey, null );
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	public function getState( int $pageId ): ?PageIndexState {
		self::validateId( $pageId );
		return $this->readState( $pageId, false );
	}

	/**
	 * Count unpublished or stale revisions in a bounded sample of the configured corpus.
	 * @param list<int> $namespaces
	 * @return array{pending:int,isLowerBound:bool}
	 */
	public function getIndexLag( array $namespaces, string $embeddingKey ): array {
		$pageIds = $this->primaryDb->newSelectQueryBuilder()
			->select( 'page_id' )
			->from( 'page' )
			->where( [ 'page_namespace' => $namespaces, 'page_is_redirect' => 0 ] )
			->orderBy( 'page_latest', 'DESC' )
			->limit( self::LAG_SCAN_LIMIT + 1 )
			->caller( __METHOD__ )
			->fetchFieldValues();
		if ( !$pageIds ) {
			return [ 'pending' => 0, 'isLowerBound' => false ];
		}
		$isLowerBound = count( $pageIds ) > self::LAG_SCAN_LIMIT;
		if ( $isLowerBound ) {
			array_pop( $pageIds );
		}

		// Use the current page and revision metadata rather than the job's last recorded target.
		$rows = $this->primaryDb->newSelectQueryBuilder()
			->select( [
				'page_latest', 'page_namespace', 'page_title', 'vsp_desired_rev', 'vsp_indexed_rev',
				'vsp_namespace', 'vsp_dbkey', 'vsp_embedding_key',
			] )
			->from( 'page' )
			->join( 'revision', null, [ 'rev_id = page_latest', 'rev_page = page_id' ] )
			->join( 'slots', null, 'slot_revision_id = rev_id' )
			->join( 'slot_roles', null, 'role_id = slot_role_id' )
			->join( 'content', null, 'content_id = slot_content_id' )
			->join( 'content_models', null, 'model_id = content_model' )
			->leftJoin( self::PAGE, null, 'vsp_page = page_id' )
			->where( [
				'page_id' => $pageIds,
				'page_namespace' => $namespaces,
				'page_is_redirect' => 0,
				'role_name' => SlotRecord::MAIN,
				'model_name' => CONTENT_MODEL_WIKITEXT,
				'(rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0',
			] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$key = self::binaryHash( $embeddingKey );
		$pending = 0;
		foreach ( $rows as $row ) {
			if ( $row->vsp_indexed_rev === null || (int)$row->vsp_indexed_rev !== (int)$row->page_latest ||
				(int)$row->vsp_desired_rev !== (int)$row->page_latest ||
				(int)$row->vsp_namespace !== (int)$row->page_namespace || $row->vsp_dbkey !== $row->page_title ||
				$row->vsp_embedding_key !== $key
			) {
				$pending++;
			}
		}
		return [ 'pending' => $pending, 'isLowerBound' => $isLowerBound ];
	}

	/**
	 * The input hash must cover the embedding identity as well as the provider input.
	 * @param list<string> $inputHashes Lowercase hexadecimal SHA-256 digests
	 * @return array<string,list<float>> Vectors indexed by input hash
	 */
	public function getReusableVectors( int $pageId, array $inputHashes ): array {
		self::validateId( $pageId );
		if ( !$inputHashes ) {
			return [];
		}

		$hashes = array_map( fn ( string $hash ): string => self::binaryHash( $hash ), $inputHashes );
		$rows = $this->primaryDb->newSelectQueryBuilder()
			->select( [ 'vsc_input_hash', 'vector_json' => 'VEC_ToText(vsc_embedding)' ] )
			->from( self::CHUNK )
			->where( [ 'vsc_page' => $pageId, 'vsc_input_hash' => $hashes ] )
			->orderBy( 'vsc_ordinal' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$vectors = [];
		foreach ( $rows as $row ) {
			$hash = bin2hex( $row->vsc_input_hash );
			$vectors[$hash] ??= EmbeddingVector::normalize(
				json_decode( $row->vector_json, true, 512, JSON_THROW_ON_ERROR )
			);
		}
		return $vectors;
	}

	/**
	 * Replace a page's chunks and publish its revision and embedding key in one transaction.
	 * @param list<IndexedChunk> $chunks In display order; an empty list is a valid publication
	 * @param string $embeddingKey Lowercase hexadecimal SHA-256 embedding identity
	 * @return bool Whether this snapshot was still current at publication time
	 */
	public function replaceChunks( PageIndexState $expected, array $chunks, string $embeddingKey ): bool {
		if ( $expected->desiredRevision === null || !array_is_list( $chunks ) ) {
			throw new InvalidArgumentException( 'Publishing chunks requires a revision and a list of chunks.' );
		}

		$key = self::binaryHash( $embeddingKey );
		$rows = [];
		foreach ( $chunks as $ordinal => $chunk ) {
			$encodedVector = json_encode( $chunk->embedding, JSON_THROW_ON_ERROR );
			$rows[] = [
				'vsc_page' => $expected->pageId,
				'vsc_ordinal' => $ordinal,
				'vsc_input_hash' => self::binaryHash( $chunk->inputHash ),
				'vsc_section' => $chunk->section,
				'vsc_text' => $chunk->text,
				'vsc_embedding' => new RawSQLValue( 'VEC_FromText(' . $this->primaryDb->addQuotes( $encodedVector ) . ')' ),
			];
		}

		return $this->primaryDb->doAtomicSection( __METHOD__, function () use ( $expected, $key, $rows ): bool {
			if ( !$this->matchesExpected( $expected ) ) {
				return false;
			}
			$this->deleteChunks( $expected->pageId );
			if ( $rows ) {
				$this->primaryDb->newInsertQueryBuilder()
					->insertInto( self::CHUNK )
					->rows( $rows )
					->caller( __METHOD__ )
					->execute();
			}
			$this->primaryDb->newUpdateQueryBuilder()
				->update( self::PAGE )
				->set( [ 'vsp_indexed_rev' => $expected->desiredRevision, 'vsp_embedding_key' => $key ] )
				->where( [ 'vsp_page' => $expected->pageId ] )
				->caller( __METHOD__ )
				->execute();
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Delete chunks for the current tombstone. Retain its state row to preserve the fence.
	 * @return bool Whether the expected tombstone is still current
	 */
	public function purge( PageIndexState $expected ): bool {
		if ( $expected->desiredRevision !== null ) {
			throw new InvalidArgumentException( 'Purging requires a state with no desired revision.' );
		}
		return $this->primaryDb->doAtomicSection( __METHOD__, function () use ( $expected ): bool {
			if ( !$this->matchesExpected( $expected ) ) {
				return false;
			}
			$this->deleteChunks( $expected->pageId );
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	public function hasChunks( int $pageId ): bool {
		self::validateId( $pageId );
		return $this->primaryDb->newSelectQueryBuilder()
			->select( 'vsc_page' )
			->from( self::CHUNK )
			->where( [ 'vsc_page' => $pageId ] )
			->caller( __METHOD__ )
			->fetchField() !== false;
	}

	/** Look up a chunk of the requested published revision for use as a query. */
	public function findAnchor(
		int $pageId, int $revisionId, int $ordinal, string $embeddingKey, array $namespaces
	): ?object {
		$row = $this->primaryDb->newSelectQueryBuilder()
			->select( [
				'vsp_page', 'vsp_indexed_rev', 'vsp_namespace', 'vsp_dbkey',
				'vsc_ordinal', 'vsc_section', 'vsc_text', 'vector_json' => 'VEC_ToText(vsc_embedding)',
			] )
			->from( self::CHUNK )
			->join( self::PAGE, null, 'vsc_page = vsp_page' )
			->where( [
				'vsc_page' => $pageId,
				'vsc_ordinal' => $ordinal,
				'vsp_namespace' => $namespaces,
				'vsp_embedding_key' => self::binaryHash( $embeddingKey ),
				'vsp_indexed_rev' => $revisionId,
				'vsp_desired_rev' => $revisionId,
			] )
			->caller( __METHOD__ )
			->fetchRow();
		return $row ?: null;
	}

	/**
	 * List the pages whose published index matches the embedding configuration, in page order.
	 * The caller must revalidate page identity and viewer permissions before exposing a row.
	 * @param list<int> $namespaces
	 * @param int|null $limit At most this many rows; null for all.
	 * @return list<object> Rows with vsp_page, vsp_indexed_rev, vsp_namespace and vsp_dbkey.
	 */
	public function findPublishedPages( string $embeddingKey, array $namespaces, ?int $limit ): array {
		$query = $this->publishedPages( $embeddingKey, $namespaces )
			->select( [ 'vsp_page', 'vsp_indexed_rev', 'vsp_namespace', 'vsp_dbkey' ] )
			->orderBy( 'vsp_page' );
		if ( $limit !== null ) {
			$query->limit( $limit );
		}
		return iterator_to_array( $query->caller( __METHOD__ )->fetchResultSet(), false );
	}

	/**
	 * A short value that changes whenever a page is published, republished or withdrawn
	 * among those findPublishedPages() lists, so a stored map can tell that it is behind.
	 * @param list<int> $namespaces
	 */
	public function getPublishedSignature( string $embeddingKey, array $namespaces ): string {
		$row = $this->publishedPages( $embeddingKey, $namespaces )
			->select( [
				'pages' => 'COUNT(*)',
				'revisions' => 'COALESCE(SUM(vsp_indexed_rev), 0)',
				'mix' => "COALESCE(BIT_XOR(CRC32(CONCAT(vsp_page, ':', vsp_indexed_rev, ':', vsp_namespace, ':', vsp_dbkey))), 0)",
			] )
			->caller( __METHOD__ )
			->fetchRow();
		return "{$row->pages}:{$row->revisions}:{$row->mix}";
	}

	/** @param list<int> $namespaces */
	private function publishedPages( string $embeddingKey, array $namespaces ): SelectQueryBuilder {
		return $this->primaryDb->newSelectQueryBuilder()
			->from( self::PAGE )
			->join( self::CHUNK, null, 'vsc_page = vsp_page AND vsc_ordinal = 0' )
			->where( [
				'vsp_namespace' => $namespaces,
				'vsp_embedding_key' => self::binaryHash( $embeddingKey ),
				'vsp_indexed_rev = vsp_desired_rev',
			] );
	}

	/**
	 * Yield the chunks for one unchanged published page at a time.
	 * @param array<int,array{int,int,string}> $expected Revision, namespace and DB key by page ID.
	 * @return iterable<int,list<list<float>>>
	 */
	public function getPublishedChunkGroups( array $expected, string $embeddingKey ): iterable {
		foreach ( array_chunk( array_keys( $expected ), 64 ) as $batch ) {
			$rows = $this->primaryDb->newSelectQueryBuilder()
				->select( [
					'vsc_page', 'vsp_indexed_rev', 'vsp_namespace', 'vsp_dbkey',
					'vsc_embedding',
				] )
				->from( self::CHUNK )
				->join( self::PAGE, null, 'vsc_page = vsp_page' )
				->where( [
					'vsc_page' => $batch,
					'vsp_embedding_key' => self::binaryHash( $embeddingKey ),
					'vsp_indexed_rev = vsp_desired_rev',
				] )
				->orderBy( [ 'vsc_page', 'vsc_ordinal' ] )
				->caller( __METHOD__ )
				->fetchResultSet();
			$page = null;
			$chunks = [];
			foreach ( $rows as $row ) {
				$id = (int)$row->vsc_page;
				if ( $expected[$id] !== [ (int)$row->vsp_indexed_rev, (int)$row->vsp_namespace, $row->vsp_dbkey ] ) {
					continue;
				}
				if ( $page !== null && $page !== $id ) {
					yield $page => $chunks;
					$chunks = [];
				}
				$page = $id;
				// The column holds little-endian 32-bit floats; reading them directly is several
				// times faster than decoding VEC_ToText's JSON.
				$vector = unpack( 'g*', $row->vsc_embedding );
				if ( !$vector ) {
					throw new InvalidArgumentException( 'Invalid stored vector' );
				}
				$chunks[] = array_values( $vector );
			}
			if ( $page !== null ) {
				yield $page => $chunks;
			}
		}
	}

	/**
	 * Find each page's nearest pages by cosine distance, exactly, in the database. The
	 * vectors go into a temporary table for the duration of the call, so the comparison runs
	 * in MariaDB rather than PHP and needs no index on disk.
	 * @param array<int,string> $vectors Page vectors by page ID, as little-endian 32-bit floats
	 *   of the same length.
	 * @return array<int,list<array{0:int,1:float}>> For each page ID, up to $limit other page
	 *   IDs with their cosine distance, nearest first; equal distances are ordered by page ID.
	 */
	public function findNearestPages( array $vectors, int $limit ): array {
		if ( !$vectors ) {
			return [];
		}
		$db = $this->primaryDb;
		$dimensions = intdiv( strlen( reset( $vectors ) ), 4 );
		if ( $dimensions < 1 ) {
			throw new InvalidArgumentException( 'Invalid map vector' );
		}
		$table = $db->tableName( self::MAP_SCRATCH );
		$db->query( "DROP TEMPORARY TABLE IF EXISTS $table", __METHOD__ );
		$db->query( "CREATE TEMPORARY TABLE $table (vsm_page INT UNSIGNED NOT NULL PRIMARY KEY, " .
			"vsm_vector VECTOR($dimensions) NOT NULL) ENGINE=InnoDB", __METHOD__ );
		try {
			foreach ( array_chunk( $vectors, 200, true ) as $batch ) {
				$rows = [];
				foreach ( $batch as $pageId => $vector ) {
					self::validateId( $pageId );
					if ( strlen( $vector ) !== $dimensions * 4 ) {
						throw new InvalidArgumentException( 'Map vectors must have the same length.' );
					}
					$rows[] = [ 'vsm_page' => $pageId, 'vsm_vector' => $vector ];
				}
				$db->newInsertQueryBuilder()
					->insertInto( self::MAP_SCRATCH )
					->rows( $rows )
					->caller( __METHOD__ )
					->execute();
			}
			$nearest = [];
			foreach ( array_keys( $vectors ) as $pageId ) {
				$result = $db->query(
					"SELECT b.vsm_page AS page, VEC_DISTANCE_COSINE(b.vsm_vector, a.vsm_vector) AS distance " .
					"FROM $table b JOIN $table a ON a.vsm_page = $pageId WHERE b.vsm_page <> $pageId " .
					"ORDER BY distance, b.vsm_page LIMIT " . max( 0, $limit ),
					__METHOD__
				);
				$nearest[$pageId] = [];
				foreach ( $result as $row ) {
					$nearest[$pageId][] = [ (int)$row->page, (float)$row->distance ];
				}
			}
			return $nearest;
		} finally {
			$db->query( "DROP TEMPORARY TABLE IF EXISTS $table", __METHOD__ );
		}
	}

	/**
	 * Return a bounded set of exact matches for a single embedding configuration.
	 * The caller must revalidate page identity and viewer permissions before exposing a row.
	 *
	 * @param list<float> $vector
	 * @param list<int> $namespaces
	 * @return list<object>
	 */
	public function findNearest(
		array $vector, string $embeddingKey, array $namespaces, int $limit, ?int $excludePage = null
	): array {
		$encoded = json_encode( EmbeddingVector::normalize( $vector ), JSON_THROW_ON_ERROR );
		$literal = $this->primaryDb->addQuotes( $encoded );
		$query = $this->primaryDb->newSelectQueryBuilder()
			->select( [
				'vsp_page', 'vsp_indexed_rev', 'vsp_namespace', 'vsp_dbkey', 'vsc_ordinal', 'vsc_section', 'vsc_text',
				'distance' => "VEC_DISTANCE_COSINE(vsc_embedding, VEC_FromText($literal))",
			] )
			->from( self::CHUNK )
			->join( self::PAGE, null, 'vsc_page = vsp_page' )
			->where( [
				'vsp_namespace' => $namespaces,
				'vsp_embedding_key' => self::binaryHash( $embeddingKey ),
				'vsp_indexed_rev = vsp_desired_rev',
			] )
			->orderBy( [ 'distance', 'vsc_page', 'vsc_ordinal' ] )
			->limit( $limit );
		if ( $excludePage !== null ) {
			$query->andWhere( $this->primaryDb->expr( 'vsp_page', '!=', $excludePage ) );
		}
		$rows = $query
			->caller( __METHOD__ )
			->fetchResultSet();
		return iterator_to_array( $rows, false );
	}

	private function readState( int $pageId, bool $lock ): ?PageIndexState {
		$query = $this->primaryDb->newSelectQueryBuilder()
			->select( [
				'vsp_page', 'vsp_generation', 'vsp_desired_rev', 'vsp_indexed_rev',
				'vsp_namespace', 'vsp_dbkey', 'vsp_embedding_key',
			] )
			->from( self::PAGE )
			->where( [ 'vsp_page' => $pageId ] )
			->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		$row = $query->fetchRow();
		if ( !$row ) {
			return null;
		}
		return new PageIndexState(
			(int)$row->vsp_page,
			(int)$row->vsp_generation,
			$row->vsp_desired_rev === null ? null : (int)$row->vsp_desired_rev,
			$row->vsp_indexed_rev === null ? null : (int)$row->vsp_indexed_rev,
			(int)$row->vsp_namespace,
			$row->vsp_dbkey,
			$row->vsp_embedding_key === null ? null : bin2hex( $row->vsp_embedding_key )
		);
	}

	private function matchesExpected( PageIndexState $expected ): bool {
		$current = $this->readState( $expected->pageId, true );
		return $current !== null && $current->generation === $expected->generation &&
			$current->desiredRevision === $expected->desiredRevision &&
			$current->indexedRevision === $expected->indexedRevision &&
			$current->namespace === $expected->namespace && $current->dbKey === $expected->dbKey &&
			$current->embeddingKey === $expected->embeddingKey;
	}

	private function deleteChunks( int $pageId ): void {
		$this->primaryDb->newDeleteQueryBuilder()
			->deleteFrom( self::CHUNK )
			->where( [ 'vsc_page' => $pageId ] )
			->caller( __METHOD__ )
			->execute();
	}

	private static function validateId( int $id ): void {
		if ( $id < 1 || $id > self::MAX_PAGE_OR_REVISION_ID ) {
			throw new InvalidArgumentException( 'Page and revision IDs must be positive unsigned integers.' );
		}
	}

	private static function binaryHash( string $hash ): string {
		if ( !preg_match( '/\A[0-9a-f]{64}\z/', $hash ) ) {
			throw new InvalidArgumentException( 'Expected a lowercase hexadecimal SHA-256 digest.' );
		}
		return hex2bin( $hash );
	}
}
