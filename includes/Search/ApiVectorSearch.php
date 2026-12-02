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
		$query = trim( $params['query'] );
		if ( $query === '' || strlen( $query ) > 1024 || !preg_match( '//u', $query ) ) {
			$this->dieWithError( 'apierror-vectorsearch-query', 'vectorsearch-query' );
		}
		if ( $this->getUser()->pingLimiter( 'vectorsearch' ) ) {
			$this->dieWithError( 'apierror-ratelimited', 'ratelimited' );
		}

		$services = MediaWikiServices::getInstance();
		try {
			$vector = $services->getService( 'VectorSearch.EmbeddingProvider' )->embed( [ $query ] )[0] ?? null;
		} catch ( ProviderException | InvalidArgumentException ) {
			$this->dieWithError( 'apierror-vectorsearch-provider', 'vectorsearch-provider' );
		}
		if ( $vector === null ) {
			$this->dieWithError( 'apierror-vectorsearch-provider', 'vectorsearch-provider' );
		}
		$titles = $services->getTitleFactory();
		try {
			$engine = $services->getService( 'VectorSearch.SearchEngine' );
			$results = $engine->search(
				$vector,
				$namespaces,
				$params['limit'],
				$params['mode'] === 'page',
				static fn ( PageSourceIdentity $page ): bool =>
					$authority->authorizeRead( 'read', $titles->makeTitle( $page->namespace, $page->dbKey ) )
			);
			$indexLag = $engine->getIndexLag( $allowed );
		} catch ( DBError | InvalidArgumentException ) {
			$this->dieWithError( 'apierror-vectorsearch-storage', 'vectorsearch-storage' );
		}
		LifecycleHooks::scheduleReconciliation( $services );
		$result = $this->getResult();
		$result->setIndexedTagName( $results, 'hit' );
		$result->addValue( null, $this->getModuleName(), [ 'results' => $results, 'indexLag' => $indexLag ] );
	}

	public function isReadMode(): bool {
		return true;
	}

	public function mustBePosted(): bool {
		return true;
	}

	protected function getAllowedParams(): array {
		return [
			'query' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => true ],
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
