<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Search;

use MediaWiki\Extension\VectorSearch\Storage\IndexStore;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Page\PageStore;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * The stored map of every indexed page. The job queue builds it, so no viewer waits for a
 * build once it exists; viewers get the last map built while a newer one is queued.
 */
final class SemanticMap {
	private const VERSION = 2;
	/** Fewest seconds between builds that index jobs queue. */
	private const MIN_INTERVAL = 60;

	/** @param list<int> $namespaces The configured namespaces, all of which the map covers. */
	public function __construct(
		private readonly SearchEngine $engine,
		private readonly IndexStore $store,
		private readonly BagOStuff $stash,
		private readonly JobQueueGroup $jobs,
		private readonly PageStore $pageStore,
		private readonly string $embeddingKey,
		private readonly array $namespaces
	) {
	}

	/** @param list<int> $namespaces */
	public function covers( array $namespaces ): bool {
		$requested = array_values( array_unique( $namespaces ) );
		$configured = array_values( array_unique( $this->namespaces ) );
		sort( $requested );
		sort( $configured );
		return $requested === $configured;
	}

	/** The index state a map built now would reflect. Read it before listing the pages. */
	public function signature(): string {
		return $this->store->getPublishedSignature( $this->embeddingKey, $this->namespaces );
	}

	/** @return array{signature:string,pages:list<array>}|null The last map stored, if any. */
	public function getStored(): ?array {
		$value = $this->stash->get( $this->key( 'pages' ) );
		if ( !is_string( $value ) ) {
			return null;
		}
		$json = gzuncompress( $value );
		$map = $json === false ? null : json_decode( $json, true );
		return is_array( $map ) && isset( $map['signature'], $map['pages'] ) ? $map : null;
	}

	/** @param array{signature:string,pages:list<array>} $map */
	public function isCurrent( array $map ): bool {
		return $map['signature'] === $this->signature();
	}

	/** Queue a build; a build already waiting in the queue absorbs this one. */
	public function queueBuild(): void {
		$this->jobs->lazyPush( new MapBuildJob( [] ) );
	}

	/**
	 * After the index changes, queue a build if a map has been stored and is now behind.
	 * A wiki whose map nobody has opened builds none. Builds are spaced at least ten times
	 * their own duration apart (and a minute), so a bulk reindex does not rebuild the map
	 * after every page; a viewer of a map that is behind still queues one.
	 */
	public function refresh(): void {
		$built = $this->stash->get( $this->key( 'built' ) );
		if ( !is_array( $built ) ||
			time() - $built['at'] < max( self::MIN_INTERVAL, (int)ceil( 10 * $built['seconds'] ) )
		) {
			return;
		}
		if ( $built['signature'] !== $this->signature() ) {
			$this->queueBuild();
		}
	}

	/**
	 * Build the map of every indexed page and store it, unless the stored map is current.
	 * @return bool Whether a current map is stored.
	 */
	public function build(): bool {
		$signature = $this->signature();
		if ( ( $this->getStored()['signature'] ?? null ) === $signature ) {
			return true;
		}
		$start = microtime( true );
		$listed = $this->engine->mapPages( $this->namespaces, null, static fn (): bool => true );
		return $this->store( $signature, $this->engine->map( $listed['pages'] ), microtime( true ) - $start );
	}

	/**
	 * Store a map of every indexed page, built from the index as $signature describes.
	 * @param list<array> $pages From SearchEngine::map().
	 * @param float $seconds How long the build took.
	 * @return bool Whether it was stored.
	 */
	public function store( string $signature, array $pages, float $seconds ): bool {
		$value = gzcompress( json_encode( [ 'signature' => $signature, 'pages' => $pages ], JSON_THROW_ON_ERROR ) );
		if ( !$this->stash->set( $this->key( 'pages' ), $value, BagOStuff::TTL_MONTH ) ) {
			LoggerFactory::getInstance( 'VectorSearch' )->warning(
				'Could not store the semantic map ({bytes} bytes compressed).', [ 'bytes' => strlen( $value ) ]
			);
			return false;
		}
		// Kept apart so that index jobs can tell whether the map is behind without reading it.
		return $this->stash->set( $this->key( 'built' ),
			[ 'signature' => $signature, 'at' => time(), 'seconds' => $seconds ], BagOStuff::TTL_MONTH );
	}

	/**
	 * The stored map's pages as this viewer may see them now. Pages deleted or moved since
	 * the build are left out and the neighbour indexes renumbered, so a stored map never
	 * shows a page under a title it no longer has.
	 * @param list<array> $pages From getStored().
	 * @param callable(int,string):bool $canRead Namespace and DB key.
	 * @return list<array>|null Null if the viewer cannot read every remaining page.
	 */
	public function visible( array $pages, callable $canRead ): ?array {
		$current = [];
		if ( $pages ) {
			$records = $this->pageStore->newSelectQueryBuilder()
				->wherePageIds( array_column( $pages, 'pageid' ) )
				->caller( __METHOD__ )
				->fetchPageRecords();
			foreach ( $records as $record ) {
				$current[$record->getId()] = [ $record->getNamespace(), $record->getDBkey() ];
			}
		}
		$index = [];
		$kept = [];
		foreach ( $pages as $i => $page ) {
			if ( ( $current[$page['pageid']] ?? null ) !== [ $page['namespace'], $page['dbkey'] ] ) {
				continue;
			}
			if ( !$canRead( $page['namespace'], $page['dbkey'] ) ) {
				return null;
			}
			$index[$i] = count( $kept );
			$kept[] = $page;
		}
		if ( count( $kept ) < count( $pages ) ) {
			foreach ( $kept as &$page ) {
				$neighbors = [];
				$distances = [];
				foreach ( $page['neighbors'] as $k => $j ) {
					if ( isset( $index[$j] ) ) {
						$neighbors[] = $index[$j];
						$distances[] = $page['distances'][$k];
					}
				}
				$page['neighbors'] = $neighbors;
				$page['distances'] = $distances;
			}
			unset( $page );
		}
		return $kept;
	}

	private function key( string $part ): string {
		$namespaces = array_values( array_unique( $this->namespaces ) );
		sort( $namespaces );
		return $this->stash->makeKey(
			'vectorsearch-map', $part, self::VERSION,
			hash( 'sha256', $this->embeddingKey . ':' . implode( ',', $namespaces ) )
		);
	}
}
