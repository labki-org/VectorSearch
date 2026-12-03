<?php

namespace MediaWiki\Extension\VectorSearch\Search;

use InvalidArgumentException;
use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\VectorSearch\Embedding\ProviderException;
use MediaWiki\Extension\VectorSearch\Indexing\LifecycleHooks;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\DBError;

final class ApiVectorSearch extends ApiBase {
	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$authority = $this->getContext()->getAuthority();
		if ( !$authority->isRegistered() ) {
			$this->dieWithError( 'apierror-mustbeloggedin', 'mustbeloggedin' );
		}
		$this->checkUserRightsAny( 'read' );
		$this->checkUserRightsAny( 'vectorsearch' );
		if ( !$this->getConfig()->get( 'VectorSearchEnabled' ) ) {
			$this->dieWithError( 'apierror-vectorsearch-disabled', 'vectorsearch-disabled' );
		}

		$allowed = $this->getConfig()->get( 'VectorSearchNamespaces' );
		if ( !$allowed ) {
			$this->dieWithError( 'apierror-vectorsearch-disabled', 'vectorsearch-disabled' );
		}
		$params = $this->extractRequestParams();
		$namespaces = $params['namespace'] ?? $allowed;
		if ( array_diff( $namespaces, $allowed ) ) {
			$this->dieWithError( 'apierror-vectorsearch-namespace', 'vectorsearch-namespace' );
		}
		$query = trim( $params['query'] ?? '' );
		$seed = array_filter(
			array_intersect_key( $params, array_flip( [ 'pageid', 'revid', 'chunk' ] ) ),
			static fn ( ?int $value ): bool => $value !== null
		);
		$isAnchorSearch = (bool)$seed;
		if ( $isAnchorSearch ) {
			if ( !$params['explore'] || count( $seed ) !== 3 || $query !== '' ) {
				$this->dieWithError( 'apierror-vectorsearch-anchor', 'vectorsearch-anchor' );
			}
		} elseif ( $query === '' || strlen( $query ) > 1024 || !preg_match( '//u', $query ) ) {
			$this->dieWithError( 'apierror-vectorsearch-query', 'vectorsearch-query' );
		}
		if ( $this->getUser()->pingLimiter( 'vectorsearch' ) ) {
			$this->dieWithError( 'apierror-ratelimited', 'ratelimited' );
		}

		$services = MediaWikiServices::getInstance();
		$titles = $services->getTitleFactory();
		$canRead = static fn ( PageSourceIdentity $page ): bool =>
			$authority->authorizeRead( 'read', $titles->makeTitle( $page->namespace, $page->dbKey ) );
		try {
			$engine = $services->getService( 'VectorSearch.SearchEngine' );
			if ( $isAnchorSearch ) {
				$data = $engine->explore(
					$seed['pageid'], $seed['revid'], $seed['chunk'], $namespaces, $params['limit'], $canRead
				);
				if ( $data === null ) {
					$this->dieWithError( 'apierror-vectorsearch-anchor', 'vectorsearch-anchor' );
				}
			} else {
				$data = [ 'results' => $engine->search(
					$this->embedQuery( $query ),
					$namespaces,
					$params['limit'],
					$params['mode'] === 'page',
					$canRead,
					(bool)$params['explore']
				) ];
			}
			$data['indexLag'] = $engine->getIndexLag( $allowed );
		} catch ( DBError | InvalidArgumentException ) {
			$this->dieWithError( 'apierror-vectorsearch-storage', 'vectorsearch-storage' );
		}
		LifecycleHooks::scheduleReconciliation( $services );
		$result = $this->getResult();
		$result->setIndexedTagName( $data['results'], 'hit' );
		$result->addValue( null, $this->getModuleName(), $data );
	}

	private function embedQuery( string $query ): array {
		try {
			$provider = MediaWikiServices::getInstance()->getService( 'VectorSearch.EmbeddingProvider' );
			$vector = $provider->embed( [ $query ] )[0] ?? null;
		} catch ( ProviderException | InvalidArgumentException ) {
			$this->dieWithError( 'apierror-vectorsearch-provider', 'vectorsearch-provider' );
		}
		if ( $vector === null ) {
			$this->dieWithError( 'apierror-vectorsearch-provider', 'vectorsearch-provider' );
		}
		return $vector;
	}

	public function isReadMode(): bool {
		return true;
	}

	public function mustBePosted(): bool {
		return true;
	}

	protected function getAllowedParams(): array {
		return [
			'query' => [ self::PARAM_TYPE => 'string' ],
			'explore' => [ self::PARAM_TYPE => 'boolean' ],
			'pageid' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 1 ],
			'revid' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 1 ],
			'chunk' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 0 ],
			'namespace' => [ self::PARAM_TYPE => 'namespace', self::PARAM_ISMULTI => true ],
			'limit' => [
				self::PARAM_TYPE => 'integer',
				self::PARAM_DFLT => 10,
				self::PARAM_MIN => 1,
				self::PARAM_MAX => 50,
				self::PARAM_MAX2 => 50,
			],
			'mode' => [ self::PARAM_TYPE => [ 'page', 'chunk' ], self::PARAM_DFLT => 'page' ],
		];
	}
}
