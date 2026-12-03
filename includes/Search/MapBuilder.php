<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Search;

/**
 * Turn chunk embeddings into the data the semantic map needs: each page's nearest pages by
 * cosine distance between page vectors, and a 2D starting position from principal components.
 * The result depends only on its input, so the same index always gives the same map.
 */
final class MapBuilder {
	public function __construct( private readonly int $neighbors = 10 ) {
	}

	/**
	 * @param list<list<list<float>>> $chunkVectors Each page's chunk embeddings, in page order.
	 * @return list<array{x:float,y:float,neighbors:list<array{0:int,1:float}>}> One entry per page,
	 *   in input order. Neighbours are page indexes with cosine distance, nearest first.
	 */
	public function build( array $chunkVectors ): array {
		$vectors = array_map( [ self::class, 'pageVector' ], $chunkVectors );
		$count = count( $vectors );
		if ( $count === 0 ) {
			return [];
		}
		$similarity = self::similarities( $vectors );
		[ $xs, $ys ] = self::project( $vectors );
		$pages = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$row = $similarity[$i];
			unset( $row[$i] );
			// Sort by similarity, then by index, so ties do not depend on the sort algorithm.
			uksort( $row, static fn ( int $a, int $b ): int => $row[$b] <=> $row[$a] ?: $a <=> $b );
			$nearest = [];
			foreach ( array_slice( $row, 0, $this->neighbors, true ) as $j => $value ) {
				$nearest[] = [ $j, round( max( 0.0, 1.0 - $value ), 6 ) ];
			}
			$pages[] = [ 'x' => round( $xs[$i], 6 ), 'y' => round( $ys[$i], 6 ), 'neighbors' => $nearest ];
		}
		return $pages;
	}

	/**
	 * The normalized mean of a page's normalized chunk vectors.
	 * @param list<list<float>> $chunks
	 * @return list<float>
	 */
	public static function pageVector( array $chunks ): array {
		$sum = [];
		foreach ( $chunks as $chunk ) {
			$unit = self::normalize( $chunk );
			foreach ( $unit as $d => $value ) {
				$sum[$d] = ( $sum[$d] ?? 0.0 ) + $value;
			}
		}
		return self::normalize( $sum );
	}

	/**
	 * @param list<float> $vector
	 * @return list<float>
	 */
	private static function normalize( array $vector ): array {
		$norm = 0.0;
		foreach ( $vector as $value ) {
			$norm += $value * $value;
		}
		$norm = sqrt( $norm );
		if ( $norm <= 0.0 ) {
			return $vector;
		}
		return array_map( static fn ( float $value ): float => $value / $norm, $vector );
	}

	/**
	 * @param list<list<float>> $vectors Unit vectors.
	 * @return list<list<float>>
	 */
	private static function similarities( array $vectors ): array {
		$count = count( $vectors );
		$similarity = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$a = $vectors[$i];
			$similarity[$i][$i] = 1.0;
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$b = $vectors[$j];
				$dot = 0.0;
				foreach ( $a as $d => $value ) {
					$dot += $value * $b[$d];
				}
				$similarity[$i][$j] = $dot;
				$similarity[$j][$i] = $dot;
			}
		}
		return $similarity;
	}

	/**
	 * Project centred vectors onto their first two principal components by power iteration
	 * on the Gram matrix, which is small when there are fewer pages than dimensions.
	 * @param list<list<float>> $vectors
	 * @return array{0:list<float>,1:list<float>}
	 */
	public static function project( array $vectors ): array {
		$count = count( $vectors );
		$dimensions = count( $vectors[0] );
		$mean = array_fill( 0, $dimensions, 0.0 );
		foreach ( $vectors as $vector ) {
			foreach ( $vector as $d => $value ) {
				$mean[$d] += $value / $count;
			}
		}
		$centred = array_map(
			static fn ( array $vector ): array => array_map(
				static fn ( float $value, float $centre ): float => $value - $centre, $vector, $mean
			),
			$vectors
		);
		$gram = [];
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i; $j < $count; $j++ ) {
				$dot = 0.0;
				foreach ( $centred[$i] as $d => $value ) {
					$dot += $value * $centred[$j][$d];
				}
				$gram[$i][$j] = $dot;
				$gram[$j][$i] = $dot;
			}
		}
		$axes = [];
		for ( $component = 0; $component < 2; $component++ ) {
			// A fixed, non-constant start vector keeps the result deterministic.
			$v = [];
			for ( $i = 0; $i < $count; $i++ ) {
				$v[] = sin( 1.0 + $i * 0.7 + $component * 1.3 );
			}
			$eigenvalue = 0.0;
			for ( $iteration = 0; $iteration < 200; $iteration++ ) {
				foreach ( $axes as [ $previous ] ) {
					$v = self::removeComponent( $v, $previous );
				}
				$next = [];
				for ( $i = 0; $i < $count; $i++ ) {
					$value = 0.0;
					foreach ( $gram[$i] as $j => $entry ) {
						$value += $entry * $v[$j];
					}
					$next[] = $value;
				}
				$norm = sqrt( array_sum( array_map( static fn ( float $value ): float => $value * $value, $next ) ) );
				if ( $norm < 1e-12 ) {
					$eigenvalue = 0.0;
					break;
				}
				$eigenvalue = $norm;
				$v = array_map( static fn ( float $value ): float => $value / $norm, $next );
			}
			$axes[] = [ $v, $eigenvalue ];
		}
		// Coordinates are the eigenvectors scaled by the square root of their eigenvalues.
		// Each axis is oriented so its largest-magnitude coordinate is positive.
		$coordinates = [];
		foreach ( $axes as [ $v, $eigenvalue ] ) {
			if ( $eigenvalue <= 0.0 ) {
				$coordinates[] = array_fill( 0, $count, 0.0 );
				continue;
			}
			$largest = 0;
			foreach ( $v as $i => $value ) {
				if ( abs( $value ) > abs( $v[$largest] ) ) {
					$largest = $i;
				}
			}
			$sign = $v[$largest] < 0 ? -1.0 : 1.0;
			$scale = $sign * sqrt( $eigenvalue );
			$coordinates[] = array_map( static fn ( float $value ): float => $value * $scale, $v );
		}
		return [ $coordinates[0], $coordinates[1] ];
	}

	/**
	 * @param list<float> $v
	 * @param list<float> $axis Unit vector.
	 * @return list<float>
	 */
	private static function removeComponent( array $v, array $axis ): array {
		$dot = 0.0;
		foreach ( $v as $i => $value ) {
			$dot += $value * $axis[$i];
		}
		return array_map( static fn ( float $value, float $unit ): float => $value - $dot * $unit, $v, $axis );
	}
}
