<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\PageApprovals\Tests\EntryPoints;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Storage\PageUpdater;
use ProfessionalWiki\PageApprovals\PageApprovals;
use ProfessionalWiki\PageApprovals\Tests\PageApprovalsIntegrationTest;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use WikiPage;

/**
 * Needs the database: the behaviour starts with saving a page and ends in the approval log.
 *
 * @group Database
 * @covers \ProfessionalWiki\PageApprovals\EntryPoints\PageApprovalsHooks
 */
class UnapprovalOnSlotEditTest extends PageApprovalsIntegrationTest {

	private const OTHER_SLOT = 'page-approvals-test';

	protected function setUp(): void {
		parent::setUp();

		// The approval log orders entries by timestamp, in seconds.
		ConvertibleTimestamp::setFakeTime( '20240705000000', 1 );

		$this->getServiceContainer()->getSlotRoleRegistry()->defineRoleWithModel( self::OTHER_SLOT, CONTENT_MODEL_TEXT );
	}

	public function testChangingAnotherSlotUnapprovesThePage(): void {
		$page = $this->createApprovedPageWithOtherSlot( 'Status: in force' );

		$this->editOtherSlot( $page, 'Status: withdrawn' );

		$this->assertFalse( $this->isApproved( $page ) );
	}

	private function createApprovedPageWithOtherSlot( string $text ): WikiPage {
		$page = $this->createPageWithText();
		$this->editOtherSlot( $page, $text );
		$this->approve( $page );

		return $page;
	}

	private function editOtherSlot( WikiPage $page, string $text ): void {
		$updater = $this->newPageUpdater( $page );
		$updater->setContent( self::OTHER_SLOT, new TextContent( $text ) );
		$this->save( $updater );
	}

	private function newPageUpdater( WikiPage $page ): PageUpdater {
		return $page->newPageUpdater( $this->getTestUser()->getUserIdentity() );
	}

	private function save( PageUpdater $updater ): void {
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( '' ) );

		$this->assertStatusOK( $updater->getStatus() );
	}

	private function approve( WikiPage $page ): void {
		PageApprovals::getInstance()->getApprovalLog()->approvePage( $page->getId(), 1 );
	}

	private function isApproved( WikiPage $page ): bool {
		return PageApprovals::getInstance()->getApprovalLog()->getApprovalState( $page->getId() )->isApproved;
	}

	public function testAddingAnotherSlotUnapprovesThePage(): void {
		$page = $this->createPageWithText();
		$this->approve( $page );

		$this->editOtherSlot( $page, 'Status: in force' );

		$this->assertFalse( $this->isApproved( $page ) );
	}

	public function testRemovingAnotherSlotUnapprovesThePage(): void {
		$page = $this->createApprovedPageWithOtherSlot( 'Status: in force' );

		$updater = $this->newPageUpdater( $page );
		$updater->removeSlot( self::OTHER_SLOT );
		$this->save( $updater );

		$this->assertFalse( $this->isApproved( $page ) );
	}

	public function testEditingOnlyTheWikitextLeavesUnapprovalToTheNextPageView(): void {
		$page = $this->createApprovedPageWithOtherSlot( 'Status: in force' );

		$this->editPage( $page, 'New text' );

		$this->assertTrue( $this->isApproved( $page ) );
	}

	public function testSavingWithoutChangesKeepsThePageApproved(): void {
		$page = $this->createApprovedPageWithOtherSlot( 'Status: in force' );

		$this->editOtherSlot( $page, 'Status: in force' );

		$this->assertTrue( $this->isApproved( $page ) );
	}

	public function testMovingThePageKeepsItApproved(): void {
		$page = $this->createApprovedPageWithOtherSlot( 'Status: in force' );

		$status = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $page->getTitle(), $this->getNonexistingTestPage()->getTitle() )
			->move( $this->getTestUser()->getUser() );

		$this->assertStatusOK( $status );
		$this->assertTrue( $this->isApproved( $page ) );
	}

}
