<?php

namespace MediaWiki\Extension\VectorSearch\Embedding;

use InvalidArgumentException;

final class EmbeddingVector {
	public const DIMENSIONS = 768;

	/** @return list<float> */
	public static function normalize( array $components ): array {
		if ( !array_is_list( $components ) || count( $components ) !== self::DIMENSIONS ) {
			throw new InvalidArgumentException( 'Unexpected embedding dimensions.' );
		}

		foreach ( $components as $value ) {
			if ( ( !is_int( $value ) && !is_float( $value ) ) || !is_finite( (float)$value ) ) {
				throw new InvalidArgumentException( 'Embedding components must be finite numbers.' );
			}
		}

		// MariaDB stores float32 values. Check this precision before storing a vector.
		$vector = array_values( unpack( 'g*', pack( 'g*', ...$components ) ) );
		$nonzero = false;
		foreach ( $vector as $value ) {
			if ( !is_finite( $value ) ) {
				throw new InvalidArgumentException( 'Embedding exceeds float32 precision.' );
			}
			$nonzero = $nonzero || $value != 0.0;
		}
		if ( !$nonzero ) {
			throw new InvalidArgumentException( 'Cosine distance requires a nonzero embedding.' );
		}
		return $vector;
	}
}
