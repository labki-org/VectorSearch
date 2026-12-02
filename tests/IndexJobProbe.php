<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;

require_once '/var/www/html/maintenance/Maintenance.php';

final class VectorSearchIndexJobProbe extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addArg( 'step', 'create, edit, stale, untracked, initial, updated, or lag-cap' );
	}

	public function execute(): void {
		$db = $this->getPrimaryDB();
		if ( $db->getDBname() !== 'vectorsearch_spike' || $db->tablePrefix() !== 'schema_' ) {
			$this->fatalError( 'Run this probe only in the disposable schema test wiki.' );
		}
		$step = $this->getArg( 0 );
		$services = MediaWikiServices::getInstance();
		$title = $services->getTitleFactory()->makeTitle(
			NS_MAIN, $step === 'untracked' ? 'VectorSearch untracked fixture' : 'VectorSearch queue fixture'
		);
		$page = $services->getWikiPageFactory()->newFromTitle( $title );
		if ( $step === 'lag-cap' ) {
			$this->seedLagCandidates( $page->getId(), $page->getLatest() );
			return;
		}
		if ( in_array( $step, [ 'create', 'edit', 'stale', 'untracked' ], true ) ) {
			$admin = $services->getUserFactory()->newFromName( 'Admin' );
			$updater = $page->newPageUpdater( $admin );
			$text = match ( $step ) {
				'create' => 'Starting text.',
				'edit' => 'Revised text.',
				'stale' => 'A change waiting for indexing.',
				'untracked' => 'A page without any index state.',
			};
			$updater->setContent( SlotRecord::MAIN, new WikitextContent( "$text\n== Protocol ==\nStable method." ) );
			$revision = $updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Synthetic index fixture' ) );
			if ( !$revision || ( $step === 'create' && file_exists( '/tmp/vectorsearch-fixture-inputs' ) ) ) {
				$this->fatalError( 'The fixture must save without synchronous embedding.' );
			}
			return;
		}
		if ( $step !== 'initial' && $step !== 'updated' ) {
			$this->fatalError( 'Unknown fixture step.' );
		}
		$store = $services->getService( 'VectorSearch.IndexStore' );
		$state = $store->getState( $page->getId() );
		if ( !$state || $state->indexedRevision !== $page->getLatest() || $state->embeddingKey === null ) {
			$this->fatalError( 'The job did not publish the current page revision.' );
		}
		$texts = $db->newSelectQueryBuilder()
			->select( 'vsc_text' )
			->from( 'vectorsearch_chunk' )
			->where( [ 'vsc_page' => $page->getId() ] )
			->orderBy( 'vsc_ordinal' )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$expectedText = $step === 'initial' ? 'Starting text.' : 'Revised text.';
		$counts = file( '/tmp/vectorsearch-fixture-inputs', FILE_IGNORE_NEW_LINES );
		$expectedCounts = $step === 'initial' ? [ '2' ] : [ '2', '1' ];
		if ( $texts !== [ $expectedText, 'Stable method.' ] || $counts !== $expectedCounts ) {
			$this->fatalError( 'The job did not preserve chunk order and reuse the unchanged embedding.' );
		}
		$this->output( "VectorSearch queued indexing fixture passed ($step).\n" );
	}

	private function seedLagCandidates( int $fixturePage, int $fixtureRevision ): void {
		$db = $this->getPrimaryDB();
		$caller = __METHOD__;
		$page = (array)$db->newSelectQueryBuilder()->select( '*' )->from( 'page' )
			->where( [ 'page_id' => $fixturePage ] )->caller( $caller )->fetchRow();
		$revision = (array)$db->newSelectQueryBuilder()->select( '*' )->from( 'revision' )
			->where( [ 'rev_id' => $fixtureRevision ] )->caller( $caller )->fetchRow();
		$slot = (array)$db->newSelectQueryBuilder()->select( '*' )->from( 'slots' )
			->where( [ 'slot_revision_id' => $fixtureRevision ] )->caller( $caller )->fetchRow();
		$state = (array)$db->newSelectQueryBuilder()->select( '*' )->from( 'vectorsearch_page' )
			->where( [ 'vsp_page' => $fixturePage ] )->caller( $caller )->fetchRow();
		$maxPage = $db->newSelectQueryBuilder()->select( 'MAX(page_id)' )->from( 'page' )->caller( $caller )->fetchField();
		$maxRevision = $db->newSelectQueryBuilder()->select( 'MAX(rev_id)' )->from( 'revision' )->caller( $caller )->fetchField();
		$rows = [ 'page' => [], 'revision' => [], 'slots' => [], 'vectorsearch_page' => [] ];
		for ( $i = 1; $i <= 1001; $i++ ) {
			$pageId = (int)$maxPage + $i;
			$revisionId = (int)$maxRevision + $i;
			$title = 'VectorSearch_Lag_Candidate_' . $i;
			$rows['page'][] = [ 'page_id' => $pageId, 'page_latest' => $revisionId, 'page_title' => $title ] + $page;
			$rows['revision'][] = [ 'rev_id' => $revisionId, 'rev_page' => $pageId ] + $revision;
			$rows['slots'][] = [ 'slot_revision_id' => $revisionId, 'slot_origin' => $revisionId ] + $slot;
			// A publication may have zero chunks. Leave only the newest page without index state.
			if ( $i <= 1000 ) {
				$rows['vectorsearch_page'][] = [
					'vsp_page' => $pageId, 'vsp_desired_rev' => $revisionId,
					'vsp_indexed_rev' => $revisionId, 'vsp_dbkey' => $title,
				] + $state;
			}
		}
		foreach ( $rows as $table => $tableRows ) {
			$db->newInsertQueryBuilder()->insertInto( $table )->rows( $tableRows )->caller( $caller )->execute();
		}
	}
}

$maintClass = VectorSearchIndexJobProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
