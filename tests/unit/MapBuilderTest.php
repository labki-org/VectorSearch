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
$packed = array_map( [ MapBuilder::class, 'pack' ], $pages );
checkMap( 'Packing keeps a vector to 32-bit precision.',
	max( array_map( static fn ( float $a, float $b ): float => abs( $a - $b ), MapBuilder::unpack( $packed[0] ), $pages[0] ) ) < 1e-6 );
$map = MapBuilder::positions( $packed );
checkMap( 'Every page has a position.', count( $map ) === 12 );
foreach ( $map as $entry ) {
	checkMap( 'Coordinates are finite.',
		is_finite( $entry['x'] ) && is_finite( $entry['y'] ) && is_finite( $entry['z'] ) );
}

/** Check that each page lies nearest its own cluster's centre in the plane. */
function separatesClusters( array $map ): bool {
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
		if ( array_search( min( $distances ), $distances, true ) !== intdiv( $i, 4 ) ) {
			return false;
		}
	}
	return true;
}
checkMap( 'The projection places each page nearest its own cluster.', separatesClusters( $map ) );
checkMap( 'The same input gives the same positions.', MapBuilder::positions( $packed ) === $map );

// Axes found from a sample still separate the clusters, and every page is projected.
$sampled = MapBuilder::positions( $packed, 6 );
checkMap( 'A sampled projection covers every page.', count( $sampled ) === 12 );
checkMap( 'Axes from a sample separate the clusters.', separatesClusters( $sampled ) );

// The third axis is a separate principal component: orthogonal to the first two across pages,
// and it carries no more spread than the second.
$axis = static fn ( string $name ): array => array_column( $map, $name );
$spread = static fn ( array $values ): float => array_sum( array_map( static fn ( float $v ): float => $v * $v, $values ) );
$dot = static fn ( array $a, array $b ): float => array_sum( array_map( static fn ( float $x, float $y ): float => $x * $y, $a, $b ) );
checkMap( 'The third axis is orthogonal to the first two.',
	abs( $dot( $axis( 'z' ), $axis( 'x' ) ) ) < 1e-4 && abs( $dot( $axis( 'z' ), $axis( 'y' ) ) ) < 1e-4 );
checkMap( 'The third axis spreads pages no more than the second.', $spread( $axis( 'z' ) ) <= $spread( $axis( 'y' ) ) + 1e-6 );
checkMap( 'The first axis spreads pages no less than the second.', $spread( $axis( 'x' ) ) >= $spread( $axis( 'y' ) ) - 1e-6 );
checkMap( 'An empty index gives an empty map.', MapBuilder::positions( [] ) === [] );

// Identical pages, as the integration fixture's embedding provider produces, have no
// variance to project. They must still yield finite coordinates.
$identical = array_fill( 0, 3, MapBuilder::pack( MapBuilder::pageVector( [ clusterVector( 0, 0 ) ] ) ) );
foreach ( MapBuilder::positions( $identical ) as $entry ) {
	checkMap( 'Identical pages have finite coordinates.',
		is_finite( $entry['x'] ) && is_finite( $entry['y'] ) && is_finite( $entry['z'] ) );
}
checkMap( 'A single page has a position.', count( MapBuilder::positions( [ $identical[0] ] ) ) === 1 );

echo "Map builder tests passed.\n";
