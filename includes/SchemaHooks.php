<?php

namespace MediaWiki\Extension\VectorSearch;

use MediaWiki\Installer\DatabaseUpdater;
use RuntimeException;

final class SchemaHooks {
	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		global $wgVectorSearchEnabled;

		if ( !$wgVectorSearchEnabled ) {
			return;
		}

		$db = $updater->getDB();
		$driver = $db->getType();
		$serverVersion = $driver === 'mysql'
			? (string)$db->query( 'SELECT VERSION() AS version', __METHOD__ )->fetchObject()->version
			: '';

		if ( !DatabaseCompatibility::supports( $driver, $serverVersion ) ) {
			throw new RuntimeException(
				'VectorSearch requires MariaDB ' . DatabaseCompatibility::MINIMUM_MARIADB_VERSION .
				' or later. Disable $wgVectorSearchEnabled to update this wiki without VectorSearch.'
			);
		}

		$sqlDir = dirname( __DIR__ ) . '/sql/mariadb';
		$updater->addExtensionTable( 'vectorsearch_page', "$sqlDir/page.sql" );
		$updater->addExtensionTable( 'vectorsearch_chunk', "$sqlDir/chunk.sql" );
		$updater->addExtensionField( 'vectorsearch_page', 'vsp_embedding_key', "$sqlDir/patch-page-embedding-key.sql" );
	}
}
