<?php

namespace MediaWiki\Extension\VectorSearch\Indexing;

use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDBAccessObject;

final class LifecycleHooks {
	public static function onPageSaveComplete( $wikiPage ): void {
		self::enqueue( $wikiPage->getId() );
	}

	public static function onPageMoveComplete( $old, $new, $user, $pageId ): void {
		self::enqueue( $pageId );
	}

	public static function onPageDeleteComplete( $page, $deleter, $reason, $pageId ): void {
		self::enqueue( $pageId );
	}

	public static function onPageUndeleteComplete(
		$page, $restorer, $reason, $revision, $log, $restoredRevisionCount, $created, $restoredPageIds
	): void {
		foreach ( array_unique( [ $page->getId(), ...$restoredPageIds ] ) as $pageId ) {
			self::enqueue( $pageId );
		}
	}

	public static function onAfterImportPage( $title, $foreignTitle, $revisionCount, $successfulRevisionCount ): void {
		if ( $successfulRevisionCount > 0 ) {
			self::enqueueTitle( $title );
		}
	}

	public static function onArticleRevisionVisibilitySet( $title ): void {
		self::enqueueTitle( $title );
	}

	private static function enqueueTitle( $title ): void {
		$services = MediaWikiServices::getInstance();
		if ( !self::isEnabled( $services ) ) {
			return;
		}
		$page = $services->getPageStore()->getPageByReference( $title, IDBAccessObject::READ_LATEST );
		if ( $page !== null ) {
			self::enqueue( $page->getId() );
		}
	}

	private static function enqueue( int $pageId ): void {
		$services = MediaWikiServices::getInstance();
		if ( $pageId <= 0 || !self::isEnabled( $services ) ) {
			return;
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$db->onTransactionCommitOrIdle( static function () use ( $services, $pageId ): void {
			try {
				$services->getJobQueueGroup()->push( new IndexPageJob( [ 'pageId' => $pageId ] ) );
			} catch ( \Exception ) {
				LoggerFactory::getInstance( 'VectorSearch' )->warning( 'Could not enqueue a page indexing job.' );
			}
			self::scheduleReconciliation( $services );
		}, __METHOD__ );
	}

	/** Start a periodic reconciliation pass if one is due. Never blocks the triggering request. */
	public static function scheduleReconciliation( MediaWikiServices $services ): void {
		try {
			$services->getService( 'VectorSearch.ReconcileScheduler' )->maybeSchedule();
		} catch ( \Exception ) {
			LoggerFactory::getInstance( 'VectorSearch' )->warning( 'Could not schedule index reconciliation.' );
		}
	}

	private static function isEnabled( MediaWikiServices $services ): bool {
		$config = $services->getMainConfig();
		return $config->get( 'VectorSearchEnabled' ) && $config->get( 'VectorSearchNamespaces' ) !== [];
	}
}
