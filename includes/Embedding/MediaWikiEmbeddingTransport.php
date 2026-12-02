<?php

namespace MediaWiki\Extension\VectorSearch\Embedding;

use MediaWiki\Http\HttpRequestFactory;

final class MediaWikiEmbeddingTransport {
	private const MAX_RESPONSE_BYTES = 524288;

	public function __construct( private readonly HttpRequestFactory $http ) {
	}

	/** @return array{int, string} */
	public function __invoke( string $url, string $apiKey, string $payload ): array {
		$request = $this->http->create( $url, [
			'method' => 'POST',
			'postData' => $payload,
			'connectTimeout' => 3,
			'timeout' => 15,
			'followRedirects' => false,
			'sslVerifyCert' => true,
			'sslVerifyHost' => true,
		], __METHOD__ );
		$request->setHeader( 'Content-Type', 'application/json' );
		$request->setHeader( 'Authorization', "Bearer $apiKey" );

		$body = '';
		$tooLarge = false;
		$request->setCallback( static function ( $resource, string $bytes ) use ( &$body, &$tooLarge ): int {
			if ( strlen( $body ) + strlen( $bytes ) > self::MAX_RESPONSE_BYTES ) {
				$tooLarge = true;
				return 0;
			}
			$body .= $bytes;
			return strlen( $bytes );
		} );
		$successful = $request->execute()->isOK();
		if ( $tooLarge ) {
			throw new ProviderException( 'Embedding response exceeds the size limit.', false );
		}
		$status = $request->getStatus();
		if ( !$successful && $status >= 200 && $status < 300 ) {
			$status = 0;
		}
		return [ $status, $body ];
	}
}
