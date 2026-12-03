<?php

namespace MediaWiki\Extension\VectorSearch\Search;

use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;

final class SpecialVectorSearch extends SpecialPage {
	public function __construct() {
		parent::__construct( 'VectorSearch', 'vectorsearch' );
	}

	protected function getGroupName(): string {
		return 'labki';
	}

	public function execute( $subPage ): void {
		$this->requireLogin();
		$this->checkPermissions();
		$this->setHeaders();
		$output = $this->getOutput();
		$output->enableClientCache( false );
		if ( !$this->getConfig()->get( 'VectorSearchEnabled' ) ||
			!$this->getConfig()->get( 'VectorSearchNamespaces' )
		) {
			$output->addWikiMsg( 'apierror-vectorsearch-disabled' );
			return;
		}

		if ( $subPage === 'Map' ) {
			$output->setPageTitle( $this->msg( 'vectorsearch-map-title' )->text() );
			$output->addModules( 'ext.vectorsearch.map' );
			$output->addHTML(
				Html::element( 'div', [ 'id' => 'vectorsearch-map' ] ) .
				Html::element( 'noscript', [], $this->msg( 'vectorsearch-map-noscript' )->text() )
			);
			return;
		}

		$output->addModules( 'ext.vectorsearch' );
		$output->addHTML(
			Html::openElement( 'form', [ 'id' => 'vectorsearch-form', 'method' => 'post' ] ) .
			Html::element( 'label', [ 'for' => 'vectorsearch-query' ], $this->msg( 'vectorsearch-query-label' )->text() ) .
			' ' .
			Html::element( 'input', [
				'id' => 'vectorsearch-query', 'type' => 'search', 'maxlength' => 1024, 'required' => true,
			] ) .
			' ' .
			Html::element( 'button', [ 'type' => 'submit', 'disabled' => true ], $this->msg( 'vectorsearch-submit' )->text() ) .
			Html::closeElement( 'form' ) .
			Html::element( 'p', [ 'id' => 'vectorsearch-status', 'role' => 'status' ] ) .
			Html::element( 'ol', [ 'id' => 'vectorsearch-results' ] ) .
			Html::element( 'noscript', [], $this->msg( 'vectorsearch-noscript' )->text() ) .
			Html::rawElement( 'p', [], Html::element( 'a', [
				'href' => $this->getPageTitle( 'Map' )->getLocalURL(),
			], $this->msg( 'vectorsearch-map-open-link' )->text() ) )
		);
	}
}
