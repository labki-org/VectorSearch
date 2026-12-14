<?php

namespace MediaWiki\Extension\VectorSearch\Search;

use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\MediaWikiServices;

/** Build and store the semantic map of every indexed page. */
final class MapBuildJob extends Job implements GenericParameterJob {
	public const NAME = 'vectorSearchMapBuild';

	public function __construct( array $params ) {
		parent::__construct( self::NAME, $params );
		$this->removeDuplicates = true;
		// The build reads for a long time and writes only its result; no transaction round.
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	public function run(): bool {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if ( !$config->get( 'VectorSearchEnabled' ) || !$config->get( 'VectorSearchNamespaces' ) ) {
			return true;
		}
		if ( $services->getService( 'VectorSearch.SemanticMap' )->build() ) {
			return true;
		}
		$this->setLastError( 'The semantic map could not be stored.' );
		return false;
	}
}
