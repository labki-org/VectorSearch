<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Search;

use MediaWiki\Extension\VectorSearch\Storage\IndexStore;
use MediaWiki\JobQueue\JobQueueGroup;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * The stored map of every indexed page. The job queue builds it, so no viewer waits for a
 * build once it exists; viewers get the last map built while a newer one is queued.
 */
final class SemanticMap {
	private const VERSION = 1;

	/** @param list<int> $namespaces The configured namespaces, all of which the map covers. */
	public function __construct(
		private readonly SearchEngine $engine,
		private readonly IndexStore $store,
		private readonly BagOStuff $stash,
		private readonly JobQueueGroup $jobs,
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
		$value = $this->stash->get( $this->key() );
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

	/** Build the map of every indexed page and store it. */
	public function build(): void {
		$signature = $this->signature();
		$listed = $this->engine->mapPages( $this->namespaces, null, static fn (): bool => true );
		$this->store( $signature, $this->engine->map( $listed['pages'] ) );
	}

	/**
	 * Store a map of every indexed page, built from the index as $signature describes.
	 * @param list<array> $pages From SearchEngine::map().
	 */
	public function store( string $signature, array $pages ): void {
		$json = json_encode( [ 'signature' => $signature, 'pages' => $pages ], JSON_THROW_ON_ERROR );
		$this->stash->set( $this->key(), gzcompress( $json ), BagOStuff::TTL_MONTH );
	}

	/**
	 * Whether the viewer can read every page on a stored map.
	 * @param list<array> $pages
	 * @param callable(int,string):bool $canRead Namespace and DB key.
	 */
	public static function readsAll( array $pages, callable $canRead ): bool {
		foreach ( $pages as $page ) {
			if ( !$canRead( $page['namespace'], $page['dbkey'] ) ) {
				return false;
			}
		}
		return true;
	}

	private function key(): string {
		$namespaces = array_values( array_unique( $this->namespaces ) );
		sort( $namespaces );
		return $this->stash->makeKey(
			'vectorsearch-map', self::VERSION, hash( 'sha256', $this->embeddingKey . ':' . implode( ',', $namespaces ) )
		);
	}
}
