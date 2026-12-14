<?php

namespace MediaWiki\Extension\VectorSearch\Search;

use InvalidArgumentException;
use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiResult;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\MediaWikiServices;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\DBError;

/**
 * The semantic map: every current indexed page the viewer can read, with its nearest pages
 * and a 3D starting position. The browser lays the map out from these.
 *
 * A viewer who can read every page gets the stored map of the whole wiki, which the job
 * queue rebuilds after the index changes; until then the viewer sees the previous map.
 * Any other viewer gets a map built from only the pages they can read.
 */
final class ApiVectorSearchMap extends ApiBase {
	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$authority = $this->getContext()->getAuthority();
		$this->checkUserRightsAny( 'read' );
		$this->checkUserRightsAny( 'vectorsearch' );
		$config = $this->getConfig();
		$allowed = $config->get( 'VectorSearchNamespaces' );
		if ( !$config->get( 'VectorSearchEnabled' ) || !$allowed ) {
			$this->dieWithError( 'apierror-vectorsearch-disabled', 'vectorsearch-disabled' );
		}
		$namespaces = $this->extractRequestParams()['namespace'] ?? $allowed;
		if ( array_diff( $namespaces, $allowed ) ) {
			$this->dieWithError( 'apierror-vectorsearch-namespace', 'vectorsearch-namespace' );
		}
		if ( $this->getUser()->pingLimiter( 'vectorsearch' ) ) {
			$this->dieWithError( 'apierror-ratelimited' );
		}

		$services = MediaWikiServices::getInstance();
		$titles = $services->getTitleFactory();
		$canRead = static fn ( int $namespace, string $dbKey ): bool =>
			$authority->authorizeRead( 'read', $titles->makeTitle( $namespace, $dbKey ) );
		$maxPages = (int)$config->get( 'VectorSearchMapMaxPages' );
		try {
			$engine = $services->getService( 'VectorSearch.SearchEngine' );
			$maps = $services->getService( 'VectorSearch.SemanticMap' );
			$whole = $maps->covers( $namespaces );
			$stored = $whole ? $maps->getStored() : null;
			$nodes = $stored === null ? null : $maps->visible( $stored['pages'], $canRead );
			if ( $nodes !== null ) {
				// Serve the stored map at once and let the job queue catch it up.
				if ( !$maps->isCurrent( $stored ) ) {
					$maps->queueBuild();
				}
			} else {
				$nodes = $this->buildNow( $engine, $maps, $namespaces, $maxPages, $whole && $stored === null, $canRead );
			}
			$indexLag = $engine->getIndexLag( $allowed );
		} catch ( DBError | InvalidArgumentException ) {
			$this->dieWithError( 'apierror-vectorsearch-storage', 'vectorsearch-storage' );
		}
		foreach ( $nodes as &$node ) {
			unset( $node['namespace'], $node['dbkey'] );
		}
		unset( $node );
		$result = $this->getResult();
		ApiResult::setIndexedTagNameRecursive( $nodes, 'v' );
		$result->setIndexedTagName( $nodes, 'page' );
		// A large wiki's map is larger than the default result size limit, and its size is
		// already bounded by the index.
		$result->addValue( null, $this->getModuleName(), [ 'pages' => $nodes, 'indexLag' => $indexLag ],
			ApiResult::NO_SIZE_CHECK );
	}

	/**
	 * Build a map in this request, within the page limit: the first map of the wiki, which
	 * is then stored, or the map of only the pages this viewer can read, which unreadable
	 * pages do not affect.
	 * @param list<int> $namespaces
	 * @param callable(int,string):bool $canRead
	 * @return list<array>
	 */
	private function buildNow(
		SearchEngine $engine, SemanticMap $maps, array $namespaces, int $maxPages, bool $first, callable $canRead
	): array {
		$signature = $first ? $maps->signature() : null;
		$listed = $engine->mapPages( $namespaces, $maxPages,
			static fn ( PageSourceIdentity $page ): bool => $canRead( $page->namespace, $page->dbKey ) );
		if ( $listed === null ) {
			if ( $first ) {
				$maps->queueBuild();
				$this->dieWithError( 'apierror-vectorsearch-map-building', 'vectorsearch-map-building' );
			}
			$this->dieWithError( [ 'apierror-vectorsearch-map-size', $maxPages ], 'vectorsearch-map-size' );
		}
		$pages = $listed['pages'];
		if ( $first && $listed['complete'] ) {
			$start = microtime( true );
			$nodes = $engine->map( $pages );
			$maps->store( $signature, $nodes, microtime( true ) - $start );
			return $nodes;
		}
		// The map depends only on these pages, so viewers who can read the same set share it.
		$cache = MediaWikiServices::getInstance()->getMainWANObjectCache();
		$fingerprint = hash( 'sha256', json_encode( [
			MediaWikiServices::getInstance()->getService( 'VectorSearch.EmbeddingKey' ),
			array_map( static fn ( PageSourceIdentity $page ): array => [
				$page->pageId, $page->revisionId, $page->displayTitle,
			], $pages ),
		], JSON_THROW_ON_ERROR ) );
		return $cache->getWithSetCallback(
			$cache->makeKey( 'vectorsearch-map', 4, $fingerprint ),
			WANObjectCache::TTL_DAY,
			static function ( $oldValue, &$ttl, array &$setOpts ) use ( $engine, $pages ): array {
				// The key names every page revision the map is built from, so a slow build is
				// not stale data. Without this, a build over seven seconds is cached for 30 s.
				$setOpts['since'] = microtime( true );
				return $engine->map( $pages );
			}
		);
	}

	public function isReadMode(): bool {
		return true;
	}

	protected function getAllowedParams(): array {
		return [
			'namespace' => [ self::PARAM_TYPE => 'namespace', self::PARAM_ISMULTI => true ],
		];
	}
}
