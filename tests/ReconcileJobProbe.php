<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\VectorSearch\Indexing\ReconcileJob;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;

require_once '/var/www/html/maintenance/Maintenance.php';

final class VectorSearchReconcileJobProbe extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addArg( 'step', 'throttle or edit-trigger' );
	}

	public function execute(): void {
		$db = $this->getPrimaryDB();
		if ( $db->getDBname() !== 'vectorsearch_spike' || $db->tablePrefix() !== 'schema_' ) {
			$this->fatalError( 'Run this probe only in the disposable schema test wiki.' );
		}
		$services = MediaWikiServices::getInstance();
		$scheduler = $services->getService( 'VectorSearch.ReconcileScheduler' );
		$stash = $services->getMainObjectStash();
		$queue = $services->getJobQueueGroup()->get( ReconcileJob::NAME );
		$stash->delete( $scheduler->key() );

		switch ( $this->getArg( 0 ) ) {
			case 'throttle':
				if ( !$scheduler->maybeSchedule() || $scheduler->maybeSchedule() ) {
					$this->fatalError( 'Reconciliation must start exactly once per interval.' );
				}
				if ( $queue->getSize() < 1 ) {
					$this->fatalError( 'The scheduler did not queue a reconciliation pass.' );
				}
				break;
			case 'edit-trigger':
				$page = $services->getWikiPageFactory()->newFromTitle(
					$services->getTitleFactory()->makeTitle( NS_MAIN, 'VectorSearch reconcile trigger fixture' )
				);
				$updater = $page->newPageUpdater( $services->getUserFactory()->newFromName( 'Admin' ) );
				$updater->setContent( SlotRecord::MAIN, new WikitextContent( 'An edit that starts reconciliation.' ) );
				$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Synthetic reconcile fixture' ) );
				if ( $stash->get( $scheduler->key() ) === false ) {
					$this->fatalError( 'An eligible edit did not start a reconciliation pass.' );
				}
				break;
			default:
				$this->fatalError( 'Unknown fixture step.' );
		}
		$this->output( "VectorSearch reconcile scheduling fixture passed ({$this->getArg( 0 )}).\n" );
	}
}

$maintClass = VectorSearchReconcileJobProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
