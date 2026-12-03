<?php

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use MediaWiki\ResourceLoader\Context;

require_once '/var/www/html/maintenance/Maintenance.php';

/**
 * Builds the special page's ResourceLoader module from an extension installed outside $IP.
 */
final class VectorSearchResourceModuleProbe extends Maintenance {
	public function execute(): void {
		$loader = MediaWikiServices::getInstance()->getResourceLoader();
		$context = new Context( $loader, new FauxRequest( [ 'lang' => 'en', 'skin' => 'fallback' ] ) );
		foreach ( [
			'ext.vectorsearch' => 'vectorsearch-form',
			'ext.vectorsearch.explore' => 'vectorsearch-explore',
		] as $module => $element ) {
			$script = $loader->getModule( $module )->getScript( $context );
			if ( !str_contains( json_encode( $script ), $element ) ) {
				$this->fatalError( "The $module module did not load its script." );
			}
		}
		$this->output( "VectorSearch resource module fixture passed.\n" );
	}
}

$maintClass = VectorSearchResourceModuleProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
