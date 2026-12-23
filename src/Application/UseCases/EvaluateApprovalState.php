<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\PageApprovals\Application\UseCases;

use ProfessionalWiki\PageApprovals\Application\ApprovalLog;
use ProfessionalWiki\PageApprovals\Application\HtmlRepository;

class EvaluateApprovalState {

	public function __construct(
		private readonly HtmlRepository $htmlRepository,
		private readonly ApprovalLog $approvalLog
	) {
	}

	public function evaluate( int $pageId, string $currentPageHtml ): void {
		if ( !$this->htmlIsTheSame( $currentPageHtml, $this->getApprovedHtmlForPage( $pageId ) ?? '' ) ) {
			$this->unapproveIfApproved( $pageId );
		}
	}

	/**
	 * Call directly for changes that the page's HTML does not show.
	 */
	public function unapproveIfApproved( int $pageId ): void {
		if ( $this->approvalLog->getApprovalState( $pageId )?->isApproved === true ) {
			$this->approvalLog->unapprovePage( pageId: $pageId, userId: null );
		}
	}

	private function htmlIsTheSame( string $html1, string $html2 ): bool {
		return $this->normalizeHtml( $html1 ) === $this->normalizeHtml( $html2 );
	}

	private function normalizeHtml( string $html ): string {
		return preg_replace(
			[
				'/id="smw-[^"]+"/', // Different on each parse
				'/ (?:data-mw-wikitext=""|loading="lazy")(?=[^<>]*>)/', // New in MediaWiki 1.47
				'/ srcset="(?:[^"]*, )?([^" ]+) [\d.]+x"(?=[^<>]*>)/', // MediaWiki 1.46 dropped all but the largest image
			],
			[ '', '', ' srcset="$1"' ],
			$html
		) ?? $html;
	}

	private function getApprovedHtmlForPage( int $pageId ): ?string {
		return $this->htmlRepository->getApprovedHtml( $pageId );
	}

}
