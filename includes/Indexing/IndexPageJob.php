<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use InvalidArgumentException;
use MediaWiki\Extension\VectorSearch\Embedding\ProviderException;
use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\MediaWikiServices;

final class IndexPageJob extends Job implements GenericParameterJob {
	public const NAME = 'vectorSearchIndexPage';

	private bool $retryable = true;

	public function __construct( array $params ) {
		parent::__construct( self::NAME, $params );
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	public function allowRetries(): bool {
		return $this->retryable;
	}

	public function ignoreDuplicates(): bool {
		return true;
	}

	public function run(): bool {
		$services = MediaWikiServices::getInstance();
		if ( !$services->getMainConfig()->get( 'VectorSearchEnabled' ) ) {
			return true;
		}

		$pageId = $this->params['pageId'] ?? null;
		if ( !is_int( $pageId ) || $pageId <= 0 ) {
			$this->retryable = false;
			$this->setLastError( 'Invalid VectorSearch page ID.' );
			return false;
		}

		try {
			if ( $services->getService( 'VectorSearch.Indexer' )->index( $pageId ) ) {
				$services->getService( 'VectorSearch.SemanticMap' )->refresh();
				return true;
			}
			$this->setLastError( 'The wiki page changed while indexing.' );
		} catch ( ProviderException $error ) {
			$this->retryable = $error->isRetryable;
			$this->setLastError( $error->getMessage() );
		} catch ( InvalidArgumentException ) {
			$this->retryable = false;
			$this->setLastError( 'Invalid VectorSearch provider or index configuration.' );
		}
		return false;
	}
}
