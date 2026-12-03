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
 * and a 2D starting position. The browser lays the map out from these.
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
		$maxPages = (int)$config->get( 'VectorSearchMapMaxPages' );
		try {
			$engine = $services->getService( 'VectorSearch.SearchEngine' );
			$pages = $engine->mapPages(
				$namespaces,
				$maxPages,
				static fn ( PageSourceIdentity $page ): bool =>
					$authority->authorizeRead( 'read', $titles->makeTitle( $page->namespace, $page->dbKey ) )
			);
			if ( $pages === null ) {
				$this->dieWithError( [ 'apierror-vectorsearch-map-size', $maxPages ], 'vectorsearch-map-size' );
			}
			// The map depends only on these pages, so viewers who can read the same set share it.
			$cache = $services->getMainWANObjectCache();
			$fingerprint = hash( 'sha256', json_encode( [
				$services->getService( 'VectorSearch.EmbeddingKey' ),
				array_map( static fn ( PageSourceIdentity $page ): array => [
					$page->pageId, $page->revisionId, $page->displayTitle,
				], $pages ),
			], JSON_THROW_ON_ERROR ) );
			$nodes = $cache->getWithSetCallback(
				$cache->makeKey( 'vectorsearch-map', 2, $fingerprint ),
				WANObjectCache::TTL_DAY,
				static function ( $oldValue, &$ttl, array &$setOpts ) use ( $engine, $pages ): ?array {
					$map = $engine->map( $pages );
					if ( $map === null ) {
						$ttl = WANObjectCache::TTL_UNCACHEABLE;
					}
					// The key names every page revision the map is built from, and map() gives
					// null if any of them changed while it ran, so a slow build is not stale data.
					// Without this, a build over seven seconds is cached for only 30 seconds.
					$setOpts['since'] = microtime( true );
					return $map;
				}
			);
			if ( $nodes === null ) {
				$this->dieWithError( 'apierror-vectorsearch-map-changing', 'vectorsearch-map-changing' );
			}
			$indexLag = $engine->getIndexLag( $allowed );
		} catch ( DBError | InvalidArgumentException ) {
			$this->dieWithError( 'apierror-vectorsearch-storage', 'vectorsearch-storage' );
		}
		$result = $this->getResult();
		ApiResult::setIndexedTagNameRecursive( $nodes, 'v' );
		$result->setIndexedTagName( $nodes, 'page' );
		$result->addValue( null, $this->getModuleName(), [ 'pages' => $nodes, 'indexLag' => $indexLag ] );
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
