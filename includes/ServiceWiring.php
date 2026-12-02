<?php

use MediaWiki\Extension\VectorSearch\Embedding\MediaWikiEmbeddingTransport;
use MediaWiki\Extension\VectorSearch\Embedding\OpenAIEmbeddingProvider;
use MediaWiki\Extension\VectorSearch\Indexing\ChunkPlanner;
use MediaWiki\Extension\VectorSearch\Indexing\Indexer;
use MediaWiki\Extension\VectorSearch\Search\SearchEngine;
use MediaWiki\Extension\VectorSearch\Source\MediaWikiPageSource;
use MediaWiki\Extension\VectorSearch\Storage\IndexStore;
use MediaWiki\Extension\VectorSearch\WikitextChunker;
use MediaWiki\MediaWikiServices;

return [
	'VectorSearch.PageSource' => static function ( MediaWikiServices $services ): MediaWikiPageSource {
		return new MediaWikiPageSource(
			$services->getPageStore(),
			$services->getRevisionLookup(),
			$services->getTitleFactory(),
			$services->getMainConfig()->get( 'VectorSearchNamespaces' )
		);
	},
	'VectorSearch.IndexStore' => static function ( MediaWikiServices $services ): IndexStore {
		return new IndexStore( $services->getConnectionProvider()->getPrimaryDatabase() );
	},
	'VectorSearch.Indexer' => static function ( MediaWikiServices $services ): Indexer {
		$config = $services->getMainConfig();
		return new Indexer(
			$services->getService( 'VectorSearch.PageSource' ),
			$services->getService( 'VectorSearch.IndexStore' ),
			$services->getDBLoadBalancerFactory(),
			new ChunkPlanner( new WikitextChunker() ),
			ChunkPlanner::embeddingKey(
				$config->get( 'VectorSearchEmbeddingEndpoint' ),
				$config->get( 'VectorSearchEmbeddingModel' )
			),
			static fn () => $services->getService( 'VectorSearch.EmbeddingProvider' )
		);
	},
	'VectorSearch.SearchEngine' => static function ( MediaWikiServices $services ): SearchEngine {
		$config = $services->getMainConfig();
		return new SearchEngine(
			$services->getService( 'VectorSearch.IndexStore' ),
			$services->getService( 'VectorSearch.PageSource' ),
			ChunkPlanner::embeddingKey(
				$config->get( 'VectorSearchEmbeddingEndpoint' ),
				$config->get( 'VectorSearchEmbeddingModel' )
			)
		);
	},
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
