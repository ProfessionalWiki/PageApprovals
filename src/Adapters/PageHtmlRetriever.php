<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\PageApprovals\Adapters;

use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Parser\ParserOptions;

class PageHtmlRetriever {

	public function __construct(
		private WikiPageFactory $pageFactory
	) {
	}

	public function getPageHtml( int $pageId ): ?string {
		$page = $this->pageFactory->newFromID( $pageId );

		if ( $page === null ) {
			return null;
		}

		$parserOutput = $page->getParserOutput( $this->newLegacyParserOptions() );

		if ( $parserOutput === false ) {
			return null;
		}

		/** @psalm-suppress InternalMethod Public since MediaWiki 1.45 */
		return $parserOutput->getContentHolderText();
	}

	/**
	 * MediaWiki 1.47 switched to Parsoid, which generates different HTML. Using that would unapprove all pages that got
	 * approved on an older version.
	 */
	private function newLegacyParserOptions(): ParserOptions {
		$options = ParserOptions::newFromAnon();
		$options->setOption( 'useParsoid', false ); // Before 1.45, setUseParsoid( false ) enables Parsoid
		return $options;
	}

}
