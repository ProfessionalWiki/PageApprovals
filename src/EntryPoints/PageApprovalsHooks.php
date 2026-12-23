<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\PageApprovals\EntryPoints;

use ALItem;
use ALRow;
use ALTree;
use Article;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use ProfessionalWiki\PageApprovals\PageApprovals;
use ProfessionalWiki\PageApprovals\Presentation\OutputPageUiPresenter;
use WikiPage;

class PageApprovalsHooks {

	/**
	 * Pages that are or can be approved are shown with the legacy parser, since its HTML is what gets approved. MediaWiki
	 * caches the HTML of each parser separately, so that of Parsoid can have another version of a template or query result.
	 */
	public static function onArticleParserOptions( Article $article, ParserOptions $options ): void {
		if ( $options->getUseParsoid() && self::isOrCanBeApproved( $article->getPage() ) ) {
			$options->setOption( 'useParsoid', false );
		}
	}

	private static function isOrCanBeApproved( WikiPage $page ): bool {
		return self::isApproved( $page ) || self::hasApprovers( $page );
	}

	private static function isApproved( WikiPage $page ): bool {
		return PageApprovals::getInstance()->getApprovalLog()->getApprovalState( $page->getId() )?->isApproved === true;
	}

	private static function hasApprovers( WikiPage $page ): bool {
		$approverCategories = PageApprovals::getInstance()->getApproverRepository()->getAllCategories();

		foreach ( $page->getCategories() as $category ) {
			if ( in_array( $category->getText(), $approverCategories ) ) {
				return true;
			}
		}

		return false;
	}

	public static function onOutputPageParserOutput( OutputPage $out, ParserOutput $parserOutput ): void {
		// TODO: verify called only once when embedding other pages
		// FIXME: we want the evaluation to happen only on render. This hook is also getting called when using the cache.

		if ( self::isApprovablePage( $out ) && self::isApproved( $out->getWikiPage() ) ) {
			/** @psalm-suppress InternalMethod Public since MediaWiki 1.45 */
			PageApprovals::getInstance()->newEvaluateApprovalStateAction()->evaluate(
				pageId: $out->getWikiPage()->getId(),
				currentPageHtml: self::withoutPostProcessing( $parserOutput, $out )->getContentHolderText(),
			);
		}
	}

	/**
	 * Since MediaWiki 1.46, the output passed to hooks has edit links and other additions, unlike the approved HTML. The
	 * output that MediaWiki made these additions to is still in memory, under the parser options of the current reader.
	 */
	private static function withoutPostProcessing( ParserOutput $parserOutput, OutputPage $out ): ParserOutput {
		if ( !method_exists( $out, 'addPostProcessedParserOutput' ) ) {
			return $parserOutput;
		}

		$article = Article::newFromWikiPage( $out->getWikiPage(), $out->getContext() );

		return $article->getPage()->getParserOutput( $article->getParserOptions() ) ?: $parserOutput;
	}

	private static function isApprovablePage( OutputPage $out ): bool {
		return $out->isArticle()
			&& $out->getRevisionId() !== null // Exclude non-existing pages
			&& $out->isRevisionCurrent();
	}

	/**
	 * The HTML comparison misses slots that are rendered in the browser, such as NeoWiki's structured data.
	 */
	public static function onRevisionFromEditComplete( WikiPage $wikiPage, RevisionRecord $revision ): void {
		if ( self::changesSlotOtherThanMain( $revision ) ) {
			PageApprovals::getInstance()->newEvaluateApprovalStateAction()->unapproveIfApproved( $wikiPage->getId() );
		}
	}

	private static function changesSlotOtherThanMain( RevisionRecord $revision ): bool {
		$parent = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( (int)$revision->getParentId() );

		if ( $parent === null ) {
			return false;
		}

		$changedRoles = $revision->getSlots()->getRolesWithDifferentContent( $parent->getSlots() );

		return array_diff( $changedRoles, [ SlotRecord::MAIN ] ) !== [];
	}

	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		$updater->addExtensionTable(
			'approval_log',
			__DIR__ . '/../../sql/PageApprovals.sql'
		);
	}

	public static function onOutputPageBeforeHTML( OutputPage $out ): void {
		( new OutputPageUiPresenter( $out ) )->presentUi(
			PageApprovals::getInstance()->newApprovalUiQuery()->getUiState( $out )
		);
	}

	public static function onAdminLinks( ALTree &$adminLinks ): void {
		$generalSection = $adminLinks->getSection( wfMessage( 'adminlinks_general' )->text() );

		if ( $generalSection === null ) {
			return;
		}

		$extensionsRow = $generalSection->getRow( 'extensions' );

		if ( $extensionsRow === null ) {
			$extensionsRow = new ALRow( 'extensions' );
			$generalSection->addRow( $extensionsRow );
		}

		$extensionsRow->addItem( ALItem::newFromSpecialPage( 'PendingApprovals' ) );
		$extensionsRow->addItem( ALItem::newFromSpecialPage( 'ManageApprovers' ) );
	}

}
