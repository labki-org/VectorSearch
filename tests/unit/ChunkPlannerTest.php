<?php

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
