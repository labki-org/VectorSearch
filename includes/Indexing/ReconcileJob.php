<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\MediaWikiServices;

/**
 * Reconciles one batch of the index and queues the next batch until the pass is complete.
 */
final class ReconcileJob extends Job implements GenericParameterJob {
	public const NAME = 'vectorSearchReconcile';
	public const BATCH_SIZE = 500;

	public function __construct( array $params ) {
		parent::__construct( self::NAME, $params );
	}

	public function ignoreDuplicates(): bool {
		return true;
	}

	public function run(): bool {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if ( !$config->get( 'VectorSearchEnabled' ) || !$config->get( 'VectorSearchNamespaces' ) ) {
			return true;
		}

		$after = $this->params['after'] ?? null;
		if ( !is_int( $after ) || $after < 0 || $after > 0xFFFFFFFF ) {
			$this->setLastError( 'Invalid VectorSearch reconciliation cursor.' );
			return false;
		}

		$batch = $services->getService( 'VectorSearch.Reconciler' )->reconcileBatch( $after, self::BATCH_SIZE, true );
		if ( $batch['nextAfter'] !== null ) {
			$services->getJobQueueGroup()->push( new self( [ 'after' => $batch['nextAfter'] ] ) );
		}
		return true;
	}
}
