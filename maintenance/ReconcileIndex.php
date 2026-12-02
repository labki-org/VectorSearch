<?php

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;

final class VectorSearchReconcileIndex extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'VectorSearch' );
		$this->addDescription( 'Inspect or queue wiki pages and existing VectorSearch entries in bounded batches.' );
		$this->addOption( 'queue', 'Enqueue work for pending pages. Default: inspect only.' );
		$this->addOption( 'all', 'Continue through every batch and print totals. Default: one batch.' );
		$this->addOption( 'after', 'Resume after this page ID.', false, true );
		$this->addOption( 'limit', 'Maximum page IDs per batch (1–1000, default 100).', false, true );
	}

	public function execute(): void {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if ( !$config->get( 'VectorSearchEnabled' ) ) {
			$this->fatalError( 'Enable the VectorSearch schema before inspecting the index.' );
		}
		$after = filter_var( $this->getOption( 'after', '0' ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => 0, 'max_range' => 0xFFFFFFFF ],
		] );
		$limit = filter_var( $this->getOption( 'limit', '100' ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => 1, 'max_range' => 1000 ],
		] );
		if ( $after === false || $limit === false ) {
			$this->fatalError( 'Use a valid page ID cursor and a limit of 1 through 1000.' );
		}

		$reconciler = $services->getService( 'VectorSearch.Reconciler' );
		$totals = [ 'scanned' => 0, 'pending' => 0, 'queued' => 0 ];
		do {
			$batch = $reconciler->reconcileBatch( $after, $limit, $this->hasOption( 'queue' ) );
			foreach ( $totals as $key => $total ) {
				$totals[$key] = $total + $batch[$key];
			}
			$after = $batch['nextAfter'];
		} while ( $this->hasOption( 'all' ) && $after !== null );

		$this->output( json_encode( $totals + [ 'nextAfter' => $after ], JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = VectorSearchReconcileIndex::class;
require_once RUN_MAINTENANCE_IF_MAIN;
