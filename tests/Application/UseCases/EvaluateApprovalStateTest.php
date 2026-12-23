<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\PageApprovals\Tests\Application\UseCases;

use PHPUnit\Framework\TestCase;
use ProfessionalWiki\PageApprovals\Adapters\InMemoryApprovalLog;
use ProfessionalWiki\PageApprovals\Adapters\InMemoryHtmlRepository;
use ProfessionalWiki\PageApprovals\Application\ApprovalLog;
use ProfessionalWiki\PageApprovals\Application\UseCases\EvaluateApprovalState;

/**
 * @covers \ProfessionalWiki\PageApprovals\Application\UseCases\EvaluateApprovalState
 */
class EvaluateApprovalStateTest extends TestCase {

	private const PAGE_ID = 42;

	public function testPageGetsUnapprovedUponNoPriorHtml(): void {
		$approvalLog = $this->newApprovalLogWithApprovedPage();

		$action = new EvaluateApprovalState(
			htmlRepository: new InMemoryHtmlRepository(),
			approvalLog: $approvalLog
		);

		$action->evaluate( self::PAGE_ID, 'whatever' );

		$this->assertFalse( $approvalLog->getApprovalState( self::PAGE_ID )->isApproved );
	}

	private function newApprovalLogWithApprovedPage(): ApprovalLog {
		$approvalLog = new InMemoryApprovalLog();
		$approvalLog->approvePage( self::PAGE_ID, 1 );
		return $approvalLog;
	}

	public function testApprovedPageGetsUnapprovedUponMismatchingHtml(): void {
		$approvalLog = $this->newApprovalLogWithApprovedPage();

		$htmlRepo = new InMemoryHtmlRepository();
		$htmlRepo->saveApprovedHtml( self::PAGE_ID, 'one' );

		$action = new EvaluateApprovalState(
			htmlRepository: $htmlRepo,
			approvalLog: $approvalLog
		);

		$action->evaluate( self::PAGE_ID, 'two' );

		$this->assertFalse( $approvalLog->getApprovalState( self::PAGE_ID )->isApproved );
	}

	public function testPageRemainsApprovedOnMatchingHtml(): void {
		$approvalLog = $this->newApprovalLogWithApprovedPage();

		$htmlRepo = new InMemoryHtmlRepository();
		$htmlRepo->saveApprovedHtml( self::PAGE_ID, 'same' );

		$action = new EvaluateApprovalState(
			htmlRepository: $htmlRepo,
			approvalLog: $approvalLog
		);

		$action->evaluate( self::PAGE_ID, 'same' );

		$this->assertTrue( $approvalLog->getApprovalState( self::PAGE_ID )->isApproved );
	}

	public function testUnapprovedPageRemainsUnapproved(): void {
		$approvalLog = new InMemoryApprovalLog();

		$action = new EvaluateApprovalState(
			htmlRepository: new InMemoryHtmlRepository(),
			approvalLog: $approvalLog
		);

		$action->evaluate( self::PAGE_ID, 'different' );

		// By asserting null, we verify that no additional "unapproved" record ended up in the log.
		$this->assertNull( $approvalLog->getApprovalState( self::PAGE_ID ) );
	}

	public function testSmwIdsAreIgnored(): void {
		$approvalLog = $this->newApprovalLogWithApprovedPage();

		$htmlRepo = new InMemoryHtmlRepository();
		$htmlRepo->saveApprovedHtml( self::PAGE_ID, '<div id="smw-123">content</div><div id="not-smw">content</div>' );

		$action = new EvaluateApprovalState(
			htmlRepository: $htmlRepo,
			approvalLog: $approvalLog
		);

		$action->evaluate( self::PAGE_ID, '<div id="smw-456">content</div><div id="not-smw">content</div>' );

		$this->assertTrue( $approvalLog->getApprovalState( self::PAGE_ID )->isApproved );
	}

	/**
	 * @dataProvider htmlFromOlderAndNewerMediaWikiProvider
	 */
	public function testUpgradingMediaWikiKeepsPageApproved( string $approvedHtml, string $currentHtml ): void {
		$this->assertTrue( $this->pageStaysApproved( $approvedHtml, $currentHtml ) );
	}

	private function pageStaysApproved( string $approvedHtml, string $currentHtml ): bool {
		$approvalLog = $this->newApprovalLogWithApprovedPage();

		$htmlRepo = new InMemoryHtmlRepository();
		$htmlRepo->saveApprovedHtml( self::PAGE_ID, $approvedHtml );

		$action = new EvaluateApprovalState(
			htmlRepository: $htmlRepo,
			approvalLog: $approvalLog
		);

		$action->evaluate( self::PAGE_ID, $currentHtml );

		return $approvalLog->getApprovalState( self::PAGE_ID )->isApproved;
	}

	public static function htmlFromOlderAndNewerMediaWikiProvider(): iterable {
		yield 'Heading' => [
			'<h2 data-mw-anchor="Scope">Scope</h2>',
			'<h2 data-mw-anchor="Scope" data-mw-wikitext="">Scope</h2>'
		];

		yield 'Image' => [
			'<img src="/200px-A.png" width="200" srcset="/300px-A.png 1.5x, /400px-A.png 2x" />',
			'<img src="/200px-A.png" loading="lazy" width="200" srcset="/400px-A.png 2x" />'
		];

		yield 'Image that is too small for the largest size' => [
			'<img src="/200px-A.png" srcset="/A.png 1.5x" />',
			'<img src="/200px-A.png" srcset="/A.png 2x" />'
		];
	}

	/**
	 * @dataProvider contentChangeProvider
	 */
	public function testContentChangeNextToIgnoredMarkupUnapprovesPage( string $approvedHtml, string $currentHtml ): void {
		$this->assertFalse( $this->pageStaysApproved( $approvedHtml, $currentHtml ) );
	}

	public static function contentChangeProvider(): iterable {
		yield 'Different image on high-density screens' => [
			'<img src="/200px-A.png" srcset="/300px-A.png 1.5x, /400px-A.png 2x" />',
			'<img src="/200px-A.png" srcset="/300px-A.png 1.5x, /400px-B.png 2x" />'
		];

		$image = '<img src="/200px-A.png" srcset="/300px-A.png 1.5x, /400px-A.png 2x" />';

		yield 'Different link between images' => [
			$image . '<a href="/Old">Policy</a>' . $image,
			$image . '<a href="/New">Policy</a>' . $image
		];

		yield 'Text that looks like markup' => [
			'<p>Text srcset="A 2x"</p>',
			'<p>Text srcset="An addition, A 2x"</p>'
		];

		$textThatExhaustsTheRegex = ' srcset="' . str_repeat( 'A, ', 500_000 ) . '"';

		yield 'Text before something that cannot be processed' => [
			'<p>Old</p>' . $textThatExhaustsTheRegex,
			'<p>New</p>' . $textThatExhaustsTheRegex
		];
	}

}
