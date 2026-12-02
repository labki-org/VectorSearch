<?php

use MediaWiki\Extension\VectorSearch\Embedding\MediaWikiEmbeddingTransport;
use MediaWiki\Extension\VectorSearch\Embedding\OpenAIEmbeddingProvider;
use MediaWiki\MediaWikiServices;

return [
	'VectorSearch.EmbeddingProvider' => static function ( MediaWikiServices $services ): OpenAIEmbeddingProvider {
		$config = $services->getMainConfig();
		return new OpenAIEmbeddingProvider(
			$config->get( 'VectorSearchEmbeddingEndpoint' ),
			$config->get( 'VectorSearchEmbeddingModel' ),
			$config->get( 'VectorSearchEmbeddingApiKey' ),
			new MediaWikiEmbeddingTransport( $services->getHttpRequestFactory() )
		);
	},
];
