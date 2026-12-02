<?php

use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingProvider;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;

require_once '/var/www/html/maintenance/Maintenance.php';

final class VectorSearchSchemaProbe extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption( 'absent', 'Verify the extension schema was not installed.' );
		$this->addOption( 'seed', 'Insert a page state and a native vector fixture.' );
	}

	public function execute(): void {
		$db = $this->getPrimaryDB();
		$absent = $this->hasOption( 'absent' );
		foreach ( [ 'vectorsearch_page', 'vectorsearch_chunk' ] as $name ) {
			if ( $db->tableExists( $name, __METHOD__ ) === $absent ) {
				$this->fatalError( "Unexpected presence of $name for this configuration." );
			}
		}
		if ( $absent ) {
			$this->output( "VectorSearch tables are absent.\n" );
			return;
		}
		$vector = array_fill( 0, 768, 0 );
		$vector[0] = 1;
		$literal = 'VEC_FromText(' . $db->addQuotes( json_encode( $vector, JSON_THROW_ON_ERROR ) ) . ')';
		$chunks = $db->tableName( 'vectorsearch_chunk' );
		if ( $this->hasOption( 'seed' ) ) {
			$provider = MediaWikiServices::getInstance()->getService( 'VectorSearch.EmbeddingProvider' );
			if ( !$provider instanceof EmbeddingProvider ) {
				$this->fatalError( 'The embedding provider did not load through MediaWiki services.' );
			}
			$db->newInsertQueryBuilder()
				->insertInto( 'vectorsearch_page' )
				->row( [
					'vsp_page' => 1,
					'vsp_generation' => 1,
					'vsp_desired_rev' => 2,
					'vsp_indexed_rev' => 2,
					'vsp_namespace' => 0,
					'vsp_dbkey' => 'Fixture',
				] )
				->caller( __METHOD__ )
				->execute();
			$db->query(
				"INSERT INTO $chunks (vsc_page, vsc_ordinal, vsc_input_hash, vsc_section, vsc_text, vsc_embedding)
				VALUES (1, 0, UNHEX(SHA2('sample', 256)), 'Section', 'Sample', $literal)",
				__METHOD__
			);
		}
		$pages = $db->tableName( 'vectorsearch_page' );
		$row = $db->query(
			"SELECT vsp_indexed_rev, vsc_text, VEC_DISTANCE_COSINE(vsc_embedding, $literal) AS distance
			FROM $chunks JOIN $pages ON vsp_page = vsc_page WHERE vsc_page = 1",
			__METHOD__
		)->fetchObject();
		if ( !$row || (int)$row->vsp_indexed_rev !== 2 || $row->vsc_text !== 'Sample' ||
			!is_numeric( $row->distance ) || (float)$row->distance !== 0.0
		) {
			$this->fatalError( 'The schema fixture did not preserve its revision, text and vector.' );
		}
		$this->output( "VectorSearch schema fixture passed.\n" );
	}
}

$maintClass = VectorSearchSchemaProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
