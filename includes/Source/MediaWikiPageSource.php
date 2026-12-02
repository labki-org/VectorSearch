<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Source;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Page\ExistingPageRecord;
use MediaWiki\Page\PageLookup;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Reads explicitly eligible current wikitext from the primary database.
 */
final class MediaWikiPageSource {
	/**
	 * @param list<int> $allowedNamespaces
	 */
	public function __construct(
		private readonly PageLookup $pages,
		private readonly RevisionLookup $revisions,
		private readonly TitleFactory $titles,
		private readonly array $allowedNamespaces
	) {
	}

	public function get( int $pageId ): ?PageSnapshot {
		$source = $this->findEligibleRevision( $pageId );
		if ( $source === null ) {
			return null;
		}

		[ $page, $revision ] = $source;
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent ) {
			return null;
		}

		return new PageSnapshot(
			$page->getId(),
			$page->getLatest(),
			$revision->getTimestamp(),
			$page->getNamespace(),
			$page->getDBkey(),
			$this->displayTitle( $page ),
			$content->getText()
		);
	}

	/**
	 * Recheck source identity and visibility before using a previously derived result.
	 *
	 * Callers must also verify that the viewer can read the returned title.
	 */
	public function getIdentity( int $pageId ): ?PageSourceIdentity {
		$source = $this->findEligibleRevision( $pageId );
		if ( $source === null ) {
			return null;
		}

		[ $page, $revision ] = $source;
		return new PageSourceIdentity(
			$page->getId(),
			$page->getLatest(),
			$revision->getTimestamp(),
			$page->getNamespace(),
			$page->getDBkey(),
			$this->displayTitle( $page )
		);
	}

	/**
	 * @return array{ExistingPageRecord, RevisionRecord}|null
	 */
	private function findEligibleRevision( int $pageId ): ?array {
		if ( $pageId <= 0 ) {
			return null;
		}
		$page = $this->pages->getPageById( $pageId, IDBAccessObject::READ_LATEST );
		if ( $page === null || $page->isRedirect() ||
			!in_array( $page->getNamespace(), $this->allowedNamespaces, true )
		) {
			return null;
		}

		// The current revision lookup joins the page row. Reject any edit or move
		// that occurred between this lookup and the earlier page-policy check.
		$revision = $this->revisions->getRevisionByPageId( $pageId, 0, IDBAccessObject::READ_LATEST );
		if ( $revision === null || $revision->getId() !== $page->getLatest() ||
			$revision->getPage()->getNamespace() !== $page->getNamespace() ||
			$revision->getPage()->getDBkey() !== $page->getDBkey()
		) {
			return null;
		}

		// Core optimizes isDeleted(DELETED_TEXT) for current revisions. Check the
		// persisted visibility bits explicitly before touching slot metadata or text.
		if ( ( $revision->getVisibility() & RevisionRecord::DELETED_TEXT ) !== 0 ||
			!$revision->hasSlot( SlotRecord::MAIN ) ||
			$revision->getMainContentModel() !== CONTENT_MODEL_WIKITEXT
		) {
			return null;
		}

		return [ $page, $revision ];
	}

	private function displayTitle( ExistingPageRecord $page ): string {
		return $this->titles->newFromPageIdentity( $page )->getPrefixedText();
	}
}
