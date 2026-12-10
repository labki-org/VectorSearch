<?php

declare( strict_types = 1 );

use MediaWiki\Extension\VectorSearch\Search\MapBuilder;

require_once dirname( __DIR__, 2 ) . '/includes/Search/MapBuilder.php';

function checkMap( string $scenario, bool $condition ): void {
	if ( !$condition ) {
		fwrite( STDERR, "$scenario\n" );
		exit( 1 );
	}
}

/** A unit-ish vector near basis direction $axis, perturbed deterministically by $seed. */
function clusterVector( int $axis, int $seed, int $dimensions = 16 ): array {
	$vector = [];
	for ( $d = 0; $d < $dimensions; $d++ ) {
		$vector[] = ( $d === $axis ? 1.0 : 0.0 ) + 0.15 * sin( $seed * 12.9898 + $d * 78.233 );
	}
	return $vector;
}

// Three clusters of four pages; each page has two chunks.
$pages = [];
foreach ( [ 0, 5, 10 ] as $axis ) {
	for ( $i = 0; $i < 4; $i++ ) {
		$seed = $axis * 10 + $i;
		$pages[] = MapBuilder::pageVector( [ clusterVector( $axis, $seed ), clusterVector( $axis, $seed + 100 ) ] );
	}
}
$builder = new MapBuilder( 3 );
$map = $builder->build( $pages );
checkMap( 'Every page has a map entry.', count( $map ) === 12 );
foreach ( $map as $i => $entry ) {
	checkMap( 'Coordinates are finite.',
		is_finite( $entry['x'] ) && is_finite( $entry['y'] ) && is_finite( $entry['z'] ) );
	checkMap( 'Each page lists the requested number of neighbours.', count( $entry['neighbors'] ) === 3 );
	$previous = -1.0;
	foreach ( $entry['neighbors'] as [ $j, $distance ] ) {
		checkMap( 'A page is not its own neighbour.', $j !== $i );
		checkMap( 'Neighbours are nearest first.', $distance >= $previous );
		checkMap( 'Neighbours come from the same cluster.', intdiv( $j, 4 ) === intdiv( $i, 4 ) );
		$previous = $distance;
	}
}

// The projection separates the clusters: each page is closer to its own cluster's centre.
$centres = [];
foreach ( $map as $i => $entry ) {
	$centres[intdiv( $i, 4 )][] = [ $entry['x'], $entry['y'] ];
}
$centres = array_map( static fn ( array $points ): array => [
	array_sum( array_column( $points, 0 ) ) / count( $points ),
	array_sum( array_column( $points, 1 ) ) / count( $points ),
], $centres );
foreach ( $map as $i => $entry ) {
	$distances = array_map(
		static fn ( array $c ): float => hypot( $entry['x'] - $c[0], $entry['y'] - $c[1] ), $centres
	);
	checkMap( 'The projection places each page nearest its own cluster.',
		array_search( min( $distances ), $distances, true ) === intdiv( $i, 4 ) );
}

checkMap( 'The same input gives the same map.', $builder->build( $pages ) === $map );

// Projecting from known dot products gives the positions computed from the vectors alone.
$dots = [];
foreach ( $pages as $i => $a ) {
	foreach ( $pages as $j => $b ) {
		$dots[$i][$j] = array_sum( array_map( static fn ( float $x, float $y ): float => $x * $y, $a, $b ) );
	}
}
$fromVectors = MapBuilder::project( $pages );
$fromDots = MapBuilder::project( $pages, $dots );
foreach ( $pages as $i => $unused ) {
	foreach ( [ 0, 1, 2 ] as $axis ) {
		checkMap( 'Known dot products give the same projection.',
			abs( $fromVectors[$axis][$i] - $fromDots[$axis][$i] ) < 1e-9 );
	}
}

// The third axis is a separate principal component: orthogonal to the first two across pages,
// and it carries no more spread than the second.
$spread = static fn ( array $values ): float => array_sum( array_map( static fn ( float $v ): float => $v * $v, $values ) );
$dot = static fn ( array $a, array $b ): float => array_sum( array_map( static fn ( float $x, float $y ): float => $x * $y, $a, $b ) );
checkMap( 'The third axis is orthogonal to the first two.',
	abs( $dot( $fromVectors[2], $fromVectors[0] ) ) < 1e-6 && abs( $dot( $fromVectors[2], $fromVectors[1] ) ) < 1e-6 );
checkMap( 'The third axis spreads pages no more than the second.', $spread( $fromVectors[2] ) <= $spread( $fromVectors[1] ) + 1e-9 );
checkMap( 'An empty index gives an empty map.', $builder->build( [] ) === [] );

// Identical pages, as the integration fixture's embedding provider produces, have no
// variance to project. They must still yield finite coordinates and valid neighbours.
$identical = array_fill( 0, 3, MapBuilder::pageVector( [ clusterVector( 0, 0 ) ] ) );
$flat = $builder->build( $identical );
foreach ( $flat as $i => $entry ) {
	checkMap( 'Identical pages have finite coordinates.',
		is_finite( $entry['x'] ) && is_finite( $entry['y'] ) && is_finite( $entry['z'] ) );
	checkMap( 'Identical pages list each other at zero distance.', count( $entry['neighbors'] ) === 2 &&
		abs( $entry['neighbors'][0][1] ) < 1e-6 );
}
checkMap( 'A single page has no neighbours.', $builder->build( [ $identical[0] ] )[0]['neighbors'] === [] );

echo "Map builder tests passed.\n";
