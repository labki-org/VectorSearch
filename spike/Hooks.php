<?php

use MediaWiki\Installer\DatabaseUpdater;

final class VectorSearchSpikeHooks {
	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		$updater->addExtensionTable( 'vectorsearch_spike', __DIR__ . '/vector-table.sql' );
	}
}
