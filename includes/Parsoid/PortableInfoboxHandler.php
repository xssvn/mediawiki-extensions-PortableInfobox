<?php

namespace PortableInfobox\Parsoid;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\Parsoid\Config\PageConfig;
use MediaWiki\Title\Title;
use PortableInfobox\Controllers\PortableInfoboxParserTagController;
use PortableInfobox\Services\Helpers\PortableInfoboxDataBag;
use Wikimedia\Parsoid\Config\PageConfig as IPageConfig;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\Ext\DOMDataUtils;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\Parsoid\Ext\ExtensionTagHandler;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;

/**
 * parsoid expands templates with the legacy preprocessor, but hands <infobox>
 * its raw body without the template frame (T347507). so every template call
 * parsoid preprocesses is recorded, and once an infobox from one shows up,
 * that call is re-expanded by a legacy parser whose tag hook gets the real
 * frame at any nesting depth. the infobox body identifies which capture it is.
 */
class PortableInfoboxHandler extends ExtensionTagHandler {

	private static array $calls = [];
	private static ?IPageConfig $pageConfig = null;
	private static Parser $parser;
	private static array $captured = [];
	private static array $refs = [];

	public static function onParserBeforePreprocess( Parser $parser, string &$text ): void {
		if ( $parser->useParsoidFragments() ) {
			self::$calls[] = [ 'wt' => $text, 'boxes' => null ];
		}
	}

	public static function onParserClearState( Parser $parser ): void {
		if ( $parser->useParsoidFragments() ) {
			self::$calls = [];
		}
	}

	public function sourceToDom( ParsoidExtensionAPI $extApi, string $src, array $extArgs ) {
		$parser = self::getParser( $extApi );
		$html = $extApi->inTemplate() ? self::takeCaptured( $src ) : null;
		$html ??= PortableInfoboxParserTagController::getInstance()->renderInfobox(
			$src, $extApi->extArgsToArray( $extArgs ), $parser, $parser->getPreprocessor()->newFrame()
		)[0];
		PortableInfoboxDataBag::getInstance()->clear();
		$parser->getOutput()->collectMetadata( $extApi->getMetadata() );

		$fragment = $extApi->htmlToDom( preg_replace(
			'/<!--MW-PAGEIMAGES-CANDIDATE-(\d+)-->/', '<span data-pi-image="$1"></span>', trim( $html )
		) );
		self::markPageImages( $fragment, $parser->getOutput()->getExtensionData( 'pageImages' ) ?? [] );
		// marked as literal html, otherwise parsoid wraps the infobox headings into page sections.
		foreach ( DOMCompat::querySelectorAll( $fragment, 'h2, h3' ) as $heading ) {
			DOMDataUtils::getDataParsoid( $heading )->stx = 'html';
		}
		foreach ( DOMCompat::querySelectorAll( $fragment, 'span[data-pi-ref]' ) as $span ) {
			$span->parentNode->replaceChild( $extApi->wikitextToDOM(
				self::$refs[(int)DOMCompat::getAttribute( $span, 'data-pi-ref' )],
				[
					'processInNewFrame' => true,
					'clearDSROffsets' => true,
					'parseOpts' => [ 'extTag' => 'infobox', 'context' => 'inline' ],
				],
				false
			), $span );
		}

		return $fragment;
	}

	/**
	 * pageimages' comments only work in the legacy parser, under parsoid it looks for media elements
	 * with a resource, which neither infobox images nor legacy-parsed wikitext images are.
	 */
	private static function markPageImages( DocumentFragment $fragment, array $candidates ): void {
		foreach ( DOMCompat::querySelectorAll( $fragment, 'span[data-pi-image]' ) as $marker ) {
			$media = DOMCompat::getPreviousElementSibling( $marker );
			$candidate = $candidates[(int)DOMCompat::getAttribute( $marker, 'data-pi-image' )];
			if ( $media && DOMUtils::nodeName( $media ) === 'img' ) {
				DOMCompat::getClassList( $media )->add( 'mw-file-element' );
				// not on the figure, where core's media styles would hide the caption.
				$media->parentNode->setAttribute( 'typeof', 'mw:File' );
			} else {
				$media = $media ? DOMCompat::querySelector( $media, '.mw-file-element' ) : null;
			}
			if ( $media ) {
				$media->setAttribute( 'resource', './File:' . $candidate['filename'] );
				$media->setAttribute( 'data-file-width', (string)$candidate['fullwidth'] );
				$media->setAttribute( 'data-file-height', (string)$candidate['fullheight'] );
			}
			$marker->parentNode->removeChild( $marker );
		}
	}

	private static function takeCaptured( string $src ): ?string {
		for ( $i = count( self::$calls ) - 1; $i >= 0; $i-- ) {
			if ( self::$calls[$i]['boxes'] === null ) {
				self::$captured = [];
				self::$parser->replaceVariables( self::$calls[$i]['wt'] );
				self::$calls[$i]['boxes'] = self::$captured;
			}
			foreach ( self::$calls[$i]['boxes'] as $j => [ $body, $html ] ) {
				if ( $body === $src ) {
					unset( self::$calls[$i]['boxes'][$j] );
					return $html;
				}
			}
		}
		return null;
	}

	private static function getParser( ParsoidExtensionAPI $extApi ): Parser {
		$pageConfig = $extApi->getPageConfig();
		if ( self::$pageConfig === $pageConfig ) {
			return self::$parser;
		}
		'@phan-var PageConfig $pageConfig';
		self::$pageConfig = $pageConfig;
		self::$refs = [];
		self::$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
		// cloned, resetting the parser output would otherwise steal the parsoid parse's option watcher.
		self::$parser->startExternalParse(
			Title::newFromLinkTarget( $pageConfig->getLinkTarget() ),
			clone $pageConfig->getParserOptions(),
			Parser::OT_HTML,
			true,
			$pageConfig->getRevisionId()
		);

		self::$parser->setHook( 'infobox', static function ( $text, $params, $parser, $frame ) {
			self::$captured[] = [
				$text ?? '',
				PortableInfoboxParserTagController::getInstance()->renderInfobox( $text, $params, $parser, $frame )[0],
			];
			return '';
		} );
		// refs go back to parsoid, a legacy one would point at a note missing from parsoid's reference list.
		if ( in_array( 'ref', self::$parser->getTags(), true ) ) {
			self::$parser->setHook( 'ref', static function ( $content, $attrs ) {
				self::$refs[] = '<ref' . Html::expandAttributes( $attrs ) .
					( $content === null ? '/>' : ">$content</ref>" );
				return [
					Html::element( 'span', [ 'data-pi-ref' => count( self::$refs ) - 1 ] ),
					'markerType' => 'nowiki',
				];
			} );
		}

		return self::$parser;
	}
}
