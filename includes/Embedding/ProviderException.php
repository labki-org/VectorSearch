<?php

namespace MediaWiki\Extension\VectorSearch\Embedding;

use RuntimeException;

final class ProviderException extends RuntimeException {
	public function __construct(
		string $message,
		public readonly bool $isRetryable
	) {
		parent::__construct( $message );
	}
}
