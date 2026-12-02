<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\Content;
use MediaWiki\Content\JsonContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\VectorSearch\Source\MediaWikiPageSource;
use MediaWiki\Extension\VectorSearch\Source\PageSourceIdentity;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

require_once '/var/www/html/maintenance/Maintenance.php';

/**
 * Exercise the source through real MediaWiki writes and reads on a disposable wiki.
 */
final class VectorSearchPageSourceProbe extends Maintenance {
	public function execute(): void {
		$db = $this->getPrimaryDB();
		if ( $db->getDBname() !== 'vectorsearch_spike' || $db->tablePrefix() !== 'schema_' ) {
			$this->fatalError( 'Run the page source probe only in the disposable schema test wiki.' );
		}

		$services = MediaWikiServices::getInstance();
		$titles = $services->getTitleFactory();
		$admin = $services->getUserFactory()->newFromName( 'Admin' );
		$source = new MediaWikiPageSource( $services->getPageStore(), $services->getRevisionLookup(), $titles, [ NS_MAIN ] );
		$talkSource = new MediaWikiPageSource( $services->getPageStore(), $services->getRevisionLookup(), $titles, [ NS_TALK ] );

		$originalTitle = $titles->makeTitle( NS_MAIN, 'Snapshot source fixture' );
		$originalText = "''Literal wikitext''\n{{Unexpanded fixture}}";
		$first = $this->save( $originalTitle, new WikitextContent( $originalText ), $admin );
		$id = $first->getPageId();

		$initial = $source->get( $id );
		$this->checkIdentity( $initial, $first, $originalTitle );
		if ( $initial->text !== $originalText ) {
			$this->fatalError( 'The initial snapshot did not contain the original wikitext source.' );
		}
		$this->checkIdentity( $source->getIdentity( $id ), $first, $originalTitle );
		$this->checkExcluded( $talkSource, $id, 'Namespace outside the configured allowlist' );
		$this->checkExcluded( $source, 0, 'Unavailable page ID' );
		$this->checkExcluded( $source, $id + 1000000, 'Missing page' );

		$second = $this->save( $originalTitle, new WikitextContent( 'A new visible revision.' ), $admin );
		$edited = $source->get( $id );
		$this->checkIdentity( $edited, $second, $originalTitle );
		if ( $edited->revisionId === $initial->revisionId || $edited->text !== 'A new visible revision.' ) {
			$this->fatalError( 'An edit left stale source visible to indexing.' );
		}

		$movedTitle = $titles->makeTitle( NS_MAIN, 'Renamed source fixture' );
		$move = $services->getMovePageFactory()->newMovePage( $originalTitle, $movedTitle )->move( $admin );
		if ( !$move->isGood() ) {
			$this->fatalError( 'Could not move the test page: ' . $move->getWikiText() );
		}
		$moved = $source->get( $id );
		if ( !$moved || $moved->pageId !== $id || $moved->dbKey !== $movedTitle->getDBkey() ||
			$moved->displayTitle !== $movedTitle->getPrefixedText() || $moved->text !== $edited->text
		) {
			$this->fatalError( 'A move failed to preserve the page identity and update its title.' );
		}
		$redirect = $services->getWikiPageFactory()->newFromTitle( $originalTitle );
		if ( !$redirect->exists() || !$redirect->isRedirect() ) {
			$this->fatalError( 'The test page move did not leave a redirect fixture.' );
		}
		$this->checkExcluded( $source, $redirect->getId(), 'Redirect' );

		// The standard revision deletion UI prohibits hiding the current text. Set
		// the stored flag on this synthetic fixture to exercise the fail-closed guard.
		$db->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::SUPPRESSED_ALL ] )
			->where( [ 'rev_id' => $moved->revisionId, 'rev_page' => $id ] )
			->caller( __METHOD__ )
			->execute();
		$this->checkExcluded( $source, $id, 'Suppressed current text' );
		$db->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_deleted' => 0 ] )
			->where( [ 'rev_id' => $moved->revisionId, 'rev_page' => $id ] )
			->caller( __METHOD__ )
			->execute();
		if ( !$source->getIdentity( $id ) ) {
			$this->fatalError( 'Clearing the test suppression did not restore eligibility.' );
		}

		$talkTitle = $titles->makeTitle( NS_TALK, 'Moved outside source policy' );
		$move = $services->getMovePageFactory()->newMovePage( $movedTitle, $talkTitle )->move( $admin );
		if ( !$move->isGood() ) {
			$this->fatalError( 'Could not move the test page to another namespace: ' . $move->getWikiText() );
		}
		$this->checkExcluded( $source, $id, 'Moved outside the allowed namespace' );
		$talkIdentity = $talkSource->getIdentity( $id );
		if ( !$talkIdentity || $talkIdentity->pageId !== $id ||
			$talkIdentity->namespace !== NS_TALK || $talkIdentity->dbKey !== $talkTitle->getDBkey()
		) {
			$this->fatalError( 'The moved page was missing under the new namespace policy.' );
		}

		$json = $this->save(
			$titles->makeTitle( NS_MAIN, 'Non-wikitext source fixture.json' ),
			new JsonContent( '{"private":"not wikitext"}' ),
			$admin
		);
		$this->checkExcluded( $source, $json->getPageId(), 'Non-wikitext main slot' );

		$this->output( "VectorSearch page source fixture passed.\n" );
	}

	private function checkIdentity(
		?PageSourceIdentity $actual,
		RevisionRecord $revision,
		Title $title
	): void {
		if ( !$actual || $actual->pageId !== $revision->getPageId() ||
			$actual->revisionId !== $revision->getId() ||
			$actual->revisionTimestamp !== $revision->getTimestamp() ||
			$actual->namespace !== $title->getNamespace() ||
			$actual->dbKey !== $title->getDBkey() ||
			$actual->displayTitle !== $title->getPrefixedText()
		) {
			$this->fatalError( 'Unexpected page source identity.' );
		}
	}

	private function checkExcluded( MediaWikiPageSource $source, int $pageId, string $scenario ): void {
		if ( $source->get( $pageId ) !== null || $source->getIdentity( $pageId ) !== null ) {
			$this->fatalError( "$scenario was unexpectedly eligible." );
		}
	}

	private function save( Title $title, Content $content, User $admin ): RevisionRecord {
		$page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
		$updater = $page->newPageUpdater( $admin )->setContent( SlotRecord::MAIN, $content );
		$revision = $updater->saveRevision(
			CommentStoreComment::newUnsavedComment( 'VectorSearch integration fixture' )
		);
		if ( $revision === null ) {
			$this->fatalError( 'Could not save the test revision: ' . $updater->getStatus()->getWikiText() );
		}
		return $revision;
	}
}

$maintClass = VectorSearchPageSourceProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
