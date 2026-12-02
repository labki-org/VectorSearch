<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use MediaWiki\JobQueue\JobQueueGroup;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * Starts at most one reconciliation pass per interval from ordinary wiki activity.
 *
 * MediaWiki's database job queue cannot delay jobs, so edits and searches start each pass.
 */
final class ReconcileScheduler {
	public function __construct(
		private readonly BagOStuff $stash,
		private readonly JobQueueGroup $jobs,
		private readonly int $intervalSeconds
	) {
	}

	/** @return bool Whether this call queued a new pass */
	public function maybeSchedule(): bool {
		if ( $this->intervalSeconds <= 0 ) {
			return false;
		}
		// add() succeeds for only one caller until the key expires.
		if ( !$this->stash->add( $this->key(), time(), $this->intervalSeconds ) ) {
			return false;
		}
		$this->jobs->push( new ReconcileJob( [ 'after' => 0 ] ) );
		return true;
	}

	public function key(): string {
		return $this->stash->makeKey( 'vectorsearch', 'reconcile-pass' );
	}
}
