<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\PageApprovals\Tests\EntryPoints;

use Article;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\Output\OutputPage;
use MediaWiki\Rest\RequestData;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\User\User;
use ProfessionalWiki\PageApprovals\PageApprovals;
use ProfessionalWiki\PageApprovals\Tests\PageApprovalsIntegrationTest;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use WikiPage;

/**
 * Needs the database: the behaviour starts with approving a page and viewing it, and ends in the approval log.
 *
 * @group Database
 * @covers \ProfessionalWiki\PageApprovals\EntryPoints\PageApprovalsHooks
 * @covers \ProfessionalWiki\PageApprovals\Adapters\PageHtmlRetriever
 */
class UnapprovalOnPageViewTest extends PageApprovalsIntegrationTest {
	use HandlerTestTrait;

	private const APPROVER_CATEGORY = 'Company policies';

	private User $approver;

	protected function setUp(): void {
		parent::setUp();

		// The approval log orders entries by timestamp, in seconds.
		ConvertibleTimestamp::setFakeTime( '20240705000000', 1 );

		$this->approver = $this->getTestUser()->getUser();
		$this->setApproverCategories( [ self::APPROVER_CATEGORY ] );
	}

	private function setApproverCategories( array $categories ): void {
		PageApprovals::getInstance()->getApproverRepository()->setApproverCategories(
			$this->approver->getId(),
			$categories
		);
	}

	public function testViewingAnApprovedPageKeepsItApproved(): void {
		$page = $this->createApprovedPage( 'Applies to all staff' );

		$this->viewPage( $page );

		$this->assertTrue( $this->isApproved( $page ) );
	}

	private function createApprovedPage( string $text ): WikiPage {
		$page = $this->createPageWithApprover( $text );
		$this->approve( $page );

		return $page;
	}

	private function createPageWithApprover( string $text ): WikiPage {
		return $this->createPageWithText(
			$text . '[[Category:All pages]][[Category:' . self::APPROVER_CATEGORY . ']][[Category:Public pages]]'
		);
	}

	private function approve( WikiPage $page ): void {
		RequestContext::getMain()->setUser( $this->approver );

		$response = $this->executeHandler(
			PageApprovals::newApprovePageApi(),
			new RequestData( [
				'method' => 'POST',
				'pathParams' => [ 'revisionId' => $page->getLatest() ]
			] ),
			authority: $this->approver
		);

		$this->assertSame( 200, $response->getStatusCode() );
	}

	private function viewPage( WikiPage $page, string $readerLanguage = 'en' ): OutputPage {
		$this->resetServices(); // Each web request starts without the pages that earlier requests parsed

		$context = RequestContext::newExtraneousContext( $page->getTitle(), [ 'uselang' => $readerLanguage ] );
		$this->setUserLang( $readerLanguage );

		Article::newFromTitle( $page->getTitle(), $context )->view();

		return $context->getOutput();
	}

	private function isApproved( WikiPage $page ): bool {
		return PageApprovals::getInstance()->getApprovalLog()->getApprovalState( $page->getId() )->isApproved;
	}

	public function testEditingAnApprovedPageUnapprovesItOnTheNextView(): void {
		$page = $this->createApprovedPage( 'Applies to all staff' );

		$this->editPage( $page, 'Applies to managers' );
		$this->viewPage( $page );

		$this->assertFalse( $this->isApproved( $page ) );
	}

	public function testFirstReaderAfterATemplateChangedSeesThatThePageIsNotApproved(): void {
		$this->editPage( 'Template:Scope', 'Applies to all staff' );
		$page = $this->createApprovedPage( '{{Scope}}' );

		$this->editPage( 'Template:Scope', 'Applies to managers' );
		$output = $this->viewPage( $page );

		$this->assertStringContainsString( 'data-mw-page-approved="false"', implode( $output->getIndicators() ) );
	}

	public function testChangeThatTheApproverHasNotSeenIsNotApproved(): void {
		$this->editPage( 'Template:Scope', 'Applies to all staff' );
		$page = $this->createPageWithApprover( '{{Scope}}' );
		$this->viewPage( $page );

		$this->editPage( 'Template:Scope', 'Applies to managers' );
		$this->approve( $page ); // The approver sees the old text until MediaWiki has invalidated the cached page
		$this->viewPage( $page );

		$this->assertFalse( $this->isApproved( $page ) );
	}

	public function testReaderWhoIsShownAChangeBeforeOthersSeesThatThePageIsNotApproved(): void {
		$this->keepParserCacheBetweenRequests();
		$this->editPage( 'Template:Scope', 'Applies to all staff' );
		$page = $this->createApprovedPage( '{{Scope}}{{int:comma-separator}}' ); // {{int:}} splits the cache by language
		$this->viewPage( $page );

		$this->editPage( 'Template:Scope', 'Applies to managers' );
		$output = $this->viewPage( $page, readerLanguage: 'de' );

		$this->assertStringContainsString( 'data-mw-page-approved="false"', implode( $output->getIndicators() ) );
	}

	private function keepParserCacheBetweenRequests(): void {
		$cache = new HashBagOStuff();

		$this->overrideConfigValues( [
			MainConfigNames::ObjectCaches => [ 'kept' => [ 'factory' => static fn() => $cache ] ],
			MainConfigNames::ParserCacheType => 'kept',
			MainConfigNames::CacheEpoch => '20240101000000',
		] );
	}

	public function testPageStaysApprovedWhenItNoLongerHasAnApprover(): void {
		$page = $this->createApprovedPage( 'Applies to all staff' );

		$this->setApproverCategories( [] );
		$this->viewPage( $page );

		$this->assertTrue( $this->isApproved( $page ) );
	}

	public function testApprovedPageIsRenderedOnlyOncePerView(): void {
		$page = $this->createApprovedPage( 'Applies to all staff' );
		$timesRendered = 0;
		$this->setTemporaryHook( 'ContentAlterParserOutput', static function () use ( &$timesRendered ) {
			$timesRendered++;
		} );

		$this->viewPage( $page );

		$this->assertSame( 1, $timesRendered );
	}

	public function testSpecialPagesThatShowWikitextStillWork(): void {
		$context = RequestContext::newExtraneousContext( SpecialPage::getTitleFor( 'Blankpage' ) );

		$context->getOutput()->addWikiTextAsInterface( 'Introduction' );

		$this->assertStringContainsString( 'Introduction', $context->getOutput()->getHTML() );
	}

}
