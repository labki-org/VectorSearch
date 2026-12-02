<?php

namespace MediaWiki\Extension\VectorSearch\Embedding;

interface EmbeddingProvider {
	/**
	 * @param list<string> $texts Non-empty batch of inputs
	 * @return list<list<float>> Vectors in input order
	 */
	public function embed( array $texts ): array;
}
