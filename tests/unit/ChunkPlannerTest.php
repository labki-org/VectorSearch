<?php

use MediaWiki\Extension\VectorSearch\Embedding\EmbeddingVector;
use MediaWiki\Extension\VectorSearch\Indexing\ChunkPlanner;
use MediaWiki\Extension\VectorSearch\WikitextChunker;

$root = dirname( __DIR__, 2 );
require_once "$root/includes/WikitextChunker.php";
require_once "$root/includes/WikitextExtractor.php";
require_once "$root/includes/Embedding/EmbeddingVector.php";
require_once "$root/includes/Indexing/ChunkInput.php";
require_once "$root/includes/Indexing/ChunkPlanner.php";

$planner = new ChunkPlanner( new WikitextChunker() );
$endpoint = 'embedding-endpoint';
$key = $planner->embeddingKey( $endpoint, 'model-a' );
$otherKey = $planner->embeddingKey( $endpoint, 'model-b' );
$structuredKey = $planner->embeddingKey( $endpoint, 'model-a', true );
$preFieldNamesKey = hash( 'sha256', json_encode( [
	'wikitext-source-structured-1', $endpoint, 'model-a', EmbeddingVector::DIMENSIONS,
], JSON_THROW_ON_ERROR ) );
$existingDefaultKey = hash( 'sha256', json_encode( [
	'wikitext-source-1', $endpoint, 'model-a', EmbeddingVector::DIMENSIONS,
], JSON_THROW_ON_ERROR ) );
if ( $structuredKey === $preFieldNamesKey || $key !== $existingDefaultKey ) {
	throw new RuntimeException( 'Field names must invalidate existing structured vectors while preserving the default key.' );
}
$source = "Lead.\n== Measurements ==\nRun 42 yielded 3.2 volts.\n{{Private|token=excluded}}";
$chunks = $planner->plan( 'Bench', $source, $key );
$expected = "Bench\nMeasurements\n\nRun 42 yielded 3.2 volts.";
if ( count( $chunks ) !== 2 || $chunks[1]->embeddingInput !== $expected ||
	$chunks[1]->section !== 'Measurements' || $chunks[1]->text !== 'Run 42 yielded 3.2 volts.'
) {
	throw new RuntimeException( 'The embedding payload did not preserve its title and section or emitted template data.' );
}
$edit = $planner->plan( 'Bench', str_replace( 'Lead.', 'Edited lead.', $source ), $key );
if ( $edit[0]->hash === $chunks[0]->hash || $edit[1]->hash !== $chunks[1]->hash ) {
	throw new RuntimeException( 'Editing one section unexpectedly preserves or invalidates a chunk hash.' );
}
$moved = $planner->plan( 'Bench archive', $source, $key );
$reconfigured = $planner->plan( 'Bench', $source, $otherKey );
if ( $moved[1]->hash === $chunks[1]->hash || $reconfigured[1]->hash === $chunks[1]->hash ) {
	throw new RuntimeException( 'A changed title or embedding configuration must invalidate vector reuse.' );
}
$structured = $planner->plan( 'Bench', $source, $structuredKey );
if ( $structured[1]->embeddingInput !== $chunks[1]->embeddingInput || $structured[1]->hash === $chunks[1]->hash ) {
	throw new RuntimeException( 'A changed extraction policy must invalidate reuse even for identical chunk text.' );
}

echo "Chunk input checks passed.\n";

$categoryPlanner = new ChunkPlanner( new WikitextChunker( new \MediaWiki\Extension\VectorSearch\WikitextExtractor( true ) ) );
$definition = "{{Category|has_description=An exchange format|has_display_template=Layout}}\n" .
	"{{Property field/subobject|for_property=Encoding|is_required=false}}\n[[Category:Artifact]]";
$chunks = $categoryPlanner->plan( 'Category:Format', $definition, $structuredKey, true );
if ( count( $chunks ) !== 1 || !str_contains( $chunks[0]->text, 'Field: Encoding' ) ||
	!str_contains( $chunks[0]->text, 'An exchange format' ) ||
	!str_contains( $chunks[0]->text, 'Parent category: Artifact' ) || str_contains( $chunks[0]->text, 'Layout' )
) {
	throw new RuntimeException( 'Category descriptions, fields and parents should share a searchable definition.' );
}
