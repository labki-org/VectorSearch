<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Search;

/**
 * Turn page embeddings into the data the semantic map needs: each page's nearest pages by
 * cosine distance between page vectors, and a 3D starting position from principal components
 * (the 2D map uses the first two).
 * The result depends only on its input, so the same index always gives the same map.
 */
final class MapBuilder {
	public function __construct( private readonly int $neighbors = 10 ) {
	}

	/**
	 * @param list<list<float>> $vectors Normalized page embeddings, in page order.
	 * @return list<array{x:float,y:float,z:float,neighbors:list<array{0:int,1:float}>}> One entry per page,
	 *   in input order. Neighbours are page indexes with cosine distance, nearest first.
	 */
	public function build( array $vectors ): array {
		$count = count( $vectors );
		if ( $count === 0 ) {
			return [];
		}
		$similarity = self::similarities( $vectors );
		[ $xs, $ys, $zs ] = self::project( $vectors, $similarity );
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
			$pages[] = [
				'x' => round( $xs[$i], 6 ),
				'y' => round( $ys[$i], 6 ),
				'z' => round( $zs[$i], 6 ),
				'neighbors' => $nearest,
			];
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
	 * Project centred vectors onto their first three principal components by power iteration
	 * on the Gram matrix, which is small when there are fewer pages than dimensions.
	 * @param list<list<float>> $vectors
	 * @param array<int,array<int,float>>|null $dots Pairwise dot products of the vectors, if
	 *   already known; the diagonal is not used.
	 * @return array{0:list<float>,1:list<float>,2:list<float>}
	 */
	public static function project( array $vectors, ?array $dots = null ): array {
		$count = count( $vectors );
		$dimensions = count( $vectors[0] );
		$mean = array_fill( 0, $dimensions, 0.0 );
		foreach ( $vectors as $vector ) {
			foreach ( $vector as $d => $value ) {
				$mean[$d] += $value / $count;
			}
		}
		// The centred Gram matrix follows from the plain dot products:
		// (a - m)·(b - m) = a·b - a·m - b·m + m·m.
		$alongMean = [];
		$self = [];
		foreach ( $vectors as $i => $vector ) {
			$withMean = 0.0;
			$withSelf = 0.0;
			foreach ( $vector as $d => $value ) {
				$withMean += $value * $mean[$d];
				$withSelf += $value * $value;
			}
			$alongMean[$i] = $withMean;
			$self[$i] = $withSelf;
		}
		$meanSquared = 0.0;
		foreach ( $mean as $value ) {
			$meanSquared += $value * $value;
		}
		$gram = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$row = [];
			for ( $j = 0; $j < $count; $j++ ) {
				if ( $j < $i ) {
					$row[] = $gram[$j][$i];
					continue;
				}
				if ( $i === $j ) {
					$dot = $self[$i];
				} elseif ( $dots !== null ) {
					$dot = $dots[$i][$j];
				} else {
					$dot = 0.0;
					foreach ( $vectors[$i] as $d => $value ) {
						$dot += $value * $vectors[$j][$d];
					}
				}
				$row[] = $dot - $alongMean[$i] - $alongMean[$j] + $meanSquared;
			}
			$gram[] = $row;
		}
		$axes = [];
		for ( $component = 0; $component < 3; $component++ ) {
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
				foreach ( $gram as $row ) {
					$value = 0.0;
					foreach ( $row as $j => $entry ) {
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
				$change = 0.0;
				foreach ( $next as $i => $value ) {
					$next[$i] = $value / $norm;
					$change = max( $change, abs( $next[$i] - $v[$i] ) );
				}
				$v = $next;
				// Stop once the axis has settled well below the six decimals the map keeps.
				if ( $change < 1e-9 ) {
					break;
				}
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
		return [ $coordinates[0], $coordinates[1], $coordinates[2] ];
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
