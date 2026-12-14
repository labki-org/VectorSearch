<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch\Search;

/**
 * Page vectors and starting positions for the semantic map. Positions lie on the first three
 * principal components of the page vectors (the 2D map uses the first two). The axes come
 * from at most SAMPLE pages, evenly spaced in page order, so finding them costs the same on
 * any wiki; every page is then projected onto them. The result depends only on its input, so
 * the same index always gives the same map.
 */
final class MapBuilder {
	/** Pages used to find the axes. A wiki with no more pages uses all of them. */
	public const SAMPLE = 500;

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
	 * A vector as little-endian 32-bit floats, the form MariaDB stores and the map keeps
	 * in memory: a quarter of the space of a PHP array.
	 * @param list<float> $vector
	 */
	public static function pack( array $vector ): string {
		return pack( 'g*', ...$vector );
	}

	/** @return list<float> */
	public static function unpack( string $packed ): array {
		return array_values( unpack( 'g*', $packed ) );
	}

	/**
	 * @param list<string> $vectors Packed page vectors, in page order.
	 * @param int $sample Pages used to find the axes.
	 * @return list<array{x:float,y:float,z:float}> One entry per page, in input order.
	 */
	public static function positions( array $vectors, int $sample = self::SAMPLE ): array {
		$count = count( $vectors );
		if ( $count === 0 ) {
			return [];
		}
		$axes = self::axes( self::sample( $vectors, $sample ) );
		$coordinates = [ [], [], [] ];
		foreach ( $vectors as $packed ) {
			$vector = self::unpack( $packed );
			foreach ( $axes['axes'] as $k => $axis ) {
				$value = 0.0;
				foreach ( $axis as $d => $weight ) {
					$value += ( $vector[$d] - $axes['mean'][$d] ) * $weight;
				}
				$coordinates[$k][] = $value;
			}
		}
		// Each axis is oriented so its largest-magnitude coordinate is positive.
		foreach ( $coordinates as $k => $values ) {
			$largest = 0;
			foreach ( $values as $i => $value ) {
				if ( abs( $value ) > abs( $values[$largest] ) ) {
					$largest = $i;
				}
			}
			if ( $values[$largest] < 0 ) {
				$coordinates[$k] = array_map( static fn ( float $value ): float => -$value, $values );
			}
		}
		$positions = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$positions[] = [
				'x' => round( $coordinates[0][$i], 6 ),
				'y' => round( $coordinates[1][$i], 6 ),
				'z' => round( $coordinates[2][$i], 6 ),
			];
		}
		return $positions;
	}

	/**
	 * @param list<string> $vectors
	 * @return list<list<float>> At most $size vectors, evenly spaced, unpacked.
	 */
	private static function sample( array $vectors, int $size ): array {
		$count = count( $vectors );
		$size = max( 1, min( $size, $count ) );
		$sample = [];
		for ( $k = 0; $k < $size; $k++ ) {
			$sample[] = self::unpack( $vectors[intdiv( $k * $count, $size )] );
		}
		return $sample;
	}

	/**
	 * The mean and the first three principal axes of these vectors, found by power iteration
	 * on the centred Gram matrix, which is small because the sample is. An axis with no
	 * spread is all zeros.
	 * @param list<list<float>> $vectors
	 * @return array{mean:list<float>,axes:list<list<float>>}
	 */
	private static function axes( array $vectors ): array {
		$count = count( $vectors );
		$dimensions = count( $vectors[0] );
		$mean = array_fill( 0, $dimensions, 0.0 );
		foreach ( $vectors as $vector ) {
			foreach ( $vector as $d => $value ) {
				$mean[$d] += $value / $count;
			}
		}
		$centred = [];
		foreach ( $vectors as $vector ) {
			$row = [];
			foreach ( $vector as $d => $value ) {
				$row[] = $value - $mean[$d];
			}
			$centred[] = $row;
		}
		$gram = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$row = [];
			for ( $j = 0; $j < $count; $j++ ) {
				if ( $j < $i ) {
					$row[] = $gram[$j][$i];
					continue;
				}
				$dot = 0.0;
				foreach ( $centred[$i] as $d => $value ) {
					$dot += $value * $centred[$j][$d];
				}
				$row[] = $dot;
			}
			$gram[] = $row;
		}
		$eigenvectors = [];
		$axes = [];
		for ( $component = 0; $component < 3; $component++ ) {
			// A fixed, non-constant start vector keeps the result deterministic.
			$v = [];
			for ( $i = 0; $i < $count; $i++ ) {
				$v[] = sin( 1.0 + $i * 0.7 + $component * 1.3 );
			}
			$eigenvalue = 0.0;
			for ( $iteration = 0; $iteration < 200; $iteration++ ) {
				foreach ( $eigenvectors as $previous ) {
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
			$eigenvectors[] = $v;
			// The unit axis in vector space: the sample's centred vectors weighted by the
			// eigenvector, over the square root of the eigenvalue. Projecting a sampled page
			// onto it gives that page's eigenvector entry times the square root of the eigenvalue.
			$axis = array_fill( 0, $dimensions, 0.0 );
			if ( $eigenvalue > 0.0 ) {
				$scale = 1.0 / sqrt( $eigenvalue );
				foreach ( $centred as $i => $row ) {
					$weight = $v[$i] * $scale;
					foreach ( $row as $d => $value ) {
						$axis[$d] += $value * $weight;
					}
				}
			}
			$axes[] = $axis;
		}
		return [ 'mean' => $mean, 'axes' => $axes ];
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
