<?php

namespace PortableInfobox\Services\Parser\Nodes;

use DOMDocument;
use DOMXpath;
use MediaWiki\FileRepo\File\File;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use PortableInfobox\Services\Helpers\FileNamespaceSanitizeHelper;
use PortableInfobox\Services\Helpers\PortableInfoboxDataBag;
use PortableInfobox\Services\Helpers\PortableInfoboxImagesHelper;
use PortableInfobox\Services\PortableInfoboxRenderService;

class NodeMedia extends Node {
	private const GALLERY = 'GALLERY';
	private const TABBER = 'TABBER';

	private const ALLOWIMAGE_ATTR_NAME = 'image';
	private const ALLOWVIDEO_ATTR_NAME = 'video';
	private const ALLOWAUDIO_ATTR_NAME = 'audio';

	private const ALT_TAG_NAME = 'alt';
	private const CAPTION_TAG_NAME = 'caption';

	private $helper;

	public static function getMarkers( $value, $ext ) {
		$regex = '/' . Parser::MARKER_PREFIX . "-$ext-[A-F0-9]{8}" . Parser::MARKER_SUFFIX . '/i';
		if ( preg_match_all( $regex, $value ?? '', $out ) ) {
			return $out[0];
		} else {
			return [];
		}
	}

	public static function getGalleryData( $marker ) {
		$gallery = PortableInfoboxDataBag::getInstance()->getGallery( $marker );
		return $gallery ? array_map( static function ( $image ) {
			return [
				'label' => $image[1],
				'title' => $image[0],
			];
		}, $gallery->getimages() ) : [];
	}

	public static function getTabberData( $html ) {
		if ( !is_string( $html ) || $html === '' ) {
			return [];
		}

		$doc = new DOMDocument();
		$libXmlErrorSetting = libxml_use_internal_errors( true );

		// encode for correct load
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );

		libxml_clear_errors();
		libxml_use_internal_errors( $libXmlErrorSetting );

		$xpath = new DOMXpath( $doc );

		$oldDivs = $xpath->query(
			'//div[contains(concat(" ", normalize-space(@class), " "), " tabbertab ")]'
		);
		if ( $oldDivs !== false && $oldDivs->length > 0 ) {
			$data = [];
			foreach ( $oldDivs as $div ) {
				$title = self::extractFileTitleFromTabContent( $div );
				if ( $title !== null && $title !== '' ) {
					$data[] = [
						'label' => $div->getAttribute( 'title' ),
						'title' => $title,
					];
				}
			}
			return $data;
		}

		$data = [];
		foreach ( self::getRootTabbers( $xpath ) as $tabber ) {
			$data = array_merge( $data, self::getTabberNeueItems( $xpath, $tabber ) );
		}

		return $data;
	}

	private static function getRootTabbers( DOMXPath $xpath ) {
		$nodes = $xpath->query(
			'//div[contains(concat(" ", normalize-space(@class), " "), " tabber ")'
			. ' and not(ancestor::div[contains(concat(" ", normalize-space(@class), " "), " tabber ")])]'
		);

		return $nodes === false ? [] : iterator_to_array( $nodes );
	}

	private static function getTabberNeueItems( DOMXPath $xpath, \DOMElement $tabber ) {
		$labels = [];
		$tabs = $xpath->query(
			'.//a[contains(concat(" ", normalize-space(@class), " "), " tabber__tab ")]',
			$tabber
		);
		if ( $tabs !== false ) {
			foreach ( $tabs as $tab ) {
				if ( self::isTabberRootWithin( $tab, $tabber ) ) {
					$labels[] = trim( $tab->textContent );
				}
			}
		}

		$panels = $xpath->query(
			'.//div[contains(concat(" ", normalize-space(@class), " "), " tabber__panel ")]',
			$tabber
		);
		if ( $panels === false ) {
			return [];
		}

		$data = [];
		$index = 0;
		foreach ( $panels as $panel ) {
			if ( !self::isTabberRootWithin( $panel, $tabber ) ) {
				continue;
			}
			$children = [];
			$nestedTabbers = $xpath->query(
				'.//div[contains(concat(" ", normalize-space(@class), " "), " tabber ")]',
				$panel
			);
			if ( $nestedTabbers !== false ) {
				foreach ( $nestedTabbers as $nestedTabber ) {
					if ( !self::isTabberRootWithin( $nestedTabber, $tabber ) ) {
						continue;
					}
					$children = array_merge(
						$children,
						self::getTabberNeueItems( $xpath, $nestedTabber )
					);
				}
			}
			if ( $children ) {
				$data[] = [
					'label' => $labels[$index] ?? '',
					'tabs' => $children,
				];
				$index++;
				continue;
			}

			$title = self::extractFileTitleFromTabContent( $panel );
			if ( $title !== null && $title !== '' ) {
				$data[] = [
					'label' => $labels[$index] ?? '',
					'title' => $title,
				];
			}
			$index++;
		}
		return $data;
	}

	private static function isTabberRootWithin( \DOMNode $candidate, \DOMNode $boundary ) {
		for ( $node = $candidate->parentNode; $node && $node !== $boundary; $node = $node->parentNode ) {
			if ( $node instanceof \DOMElement
				&& str_contains( ' ' . $node->getAttribute( 'class' ) . ' ', ' tabber ' )
			) {
				return false;
			}
		}
		return true;
	}

	private static function extractFileTitleFromTabContent( $container ) {
		if ( !( $container instanceof \DOMElement ) ) {
			return null;
		}

		$all = $container->getElementsByTagName( 'img' );
		foreach ( $all as $img ) {
			if ( $img->hasAttribute( 'data-image-name' ) ) {
				$name = trim( $img->getAttribute( 'data-image-name' ) );
				if ( $name !== '' ) {
					return $name;
				}
			}
			if ( $img->hasAttribute( 'data-image-key' ) ) {
				$key = trim( $img->getAttribute( 'data-image-key' ) );
				if ( $key !== '' ) {
					return str_replace( '_', ' ', $key );
				}
			}
		}

		$links = $container->getElementsByTagName( 'a' );
		foreach ( $links as $link ) {
			$href = $link->getAttribute( 'href' );
			if ( $href === '' ) {
				continue;
			}
			if ( preg_match( '/(?:File|Image):([^?#\]]+)/i', $href, $m ) ) {
				$title = trim( urldecode( $m[1] ) );
				if ( $title !== '' ) {
					return $title;
				}
			}
		}

		foreach ( [ 'img', 'video', 'audio', 'source' ] as $tag ) {
			$elements = $container->getElementsByTagName( $tag );
			foreach ( $elements as $el ) {
				$src = $el->getAttribute( 'src' );
				// fandom lazy-loads with a placeholder gif in src
				if ( ( $src === '' || str_starts_with( $src, 'data:' ) ) &&
					$el->hasAttribute( 'data-src' )
				) {
					$src = $el->getAttribute( 'data-src' );
				}
				$title = self::extractFileTitleFromSrc( $src );
				if ( $title !== null ) {
					return $title;
				}
			}
		}

		return null;
	}

	// fandom urls continue after the file name: .../Name.png/revision/latest/...
	private static function extractFileTitleFromSrc( $src ) {
		$src = trim( html_entity_decode( (string)$src, ENT_QUOTES, 'UTF-8' ) );
		if ( $src === '' || str_starts_with( $src, 'data:' ) ) {
			return null;
		}
		$src = preg_split( '/[?#]/', $src, 2 )[0];
		$src = trim( urldecode( $src ) );
		if ( $src === '' ) {
			return null;
		}
		$revPos = stripos( $src, '/revision/' );
		if ( $revPos !== false ) {
			$src = substr( $src, 0, $revPos );
		}
		$slashPos = strrpos( $src, '/' );
		$base = $slashPos === false ? $src : substr( $src, $slashPos + 1 );
		$base = trim( $base );
		if ( $base === '' ) {
			return null;
		}
		$base = preg_replace( '/^\d+px-/i', '', $base );
		// purely numeric basenames are thumbnail sizes (e.g. scale-to-width-down/268),
		// not file names.
		if ( $base === '' || is_numeric( $base ) ) {
			return null;
		}
		return $base;
	}

	public static function getRawTabberData( $wikitext ) {
		if ( !is_string( $wikitext ) || $wikitext === '' ) {
			return [];
		}
		if ( stripos( $wikitext, '<tabber' ) === false ) {
			return [];
		}
		$data = [];
		foreach ( self::extractTabberBlocks( $wikitext ) as $block ) {
			$data = array_merge( $data, self::getRawTabberItems( $block ) );
		}
		return $data;
	}

	private static function getRawTabberItems( $content ) {
		$data = [];
		foreach ( self::splitRawTabberTabs( $content ) as $tab ) {
			$tab = trim( $tab );
			if ( $tab === '' ) {
				continue;
			}
			$eqPos = strpos( $tab, '=' );
			if ( $eqPos === false ) {
				$label = '';
				$tabContent = $tab;
			} else {
				$label = trim( substr( $tab, 0, $eqPos ) );
				$tabContent = trim( substr( $tab, $eqPos + 1 ) );
			}
			if ( $tabContent === '' ) {
				continue;
			}

			$children = [];
			if ( stripos( $tabContent, '<tabber' ) !== false ) {
				foreach ( self::extractTabberBlocks( $tabContent ) as $block ) {
					$children = array_merge( $children, self::getRawTabberItems( $block ) );
				}
			}
			if ( $children ) {
				$data[] = [
					'label' => $label,
					'tabs' => $children,
				];
				continue;
			}

			if ( preg_match(
				'/\[\[(?:File|Image)\s*:\s*([^\]|#]+)(?:\|[^\]]*)?\]\]/i',
				$tabContent, $m
			) ) {
				$title = trim( $m[1] );
				if ( $title !== '' ) {
					$data[] = [
						'label' => $label,
						'title' => $title,
					];
				}
			}
		}
		return $data;
	}

	private static function extractTabberBlocks( $wikitext ) {
		$blocks = [];
		$offset = 0;
		while ( preg_match( '#<tabber(?:\s[^>]*)?>#i', $wikitext, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $m[0][1] + strlen( $m[0][0] );
			$depth = 1;
			$pos = $start;
			$closed = false;
			while ( $depth > 0 && preg_match(
				'#<tabber(?:\s[^>]*)?>|</tabber\s*>#i', $wikitext, $t, PREG_OFFSET_CAPTURE, $pos
			) ) {
				$depth += str_starts_with( strtolower( $t[0][0] ), '</' ) ? -1 : 1;
				$pos = $t[0][1] + strlen( $t[0][0] );
				if ( $depth === 0 ) {
					$blocks[] = substr( $wikitext, $start, $t[0][1] - $start );
					$closed = true;
				}
			}
			if ( !$closed ) {
				break;
			}
			$offset = $pos;
		}
		return $blocks;
	}

	private static function splitRawTabberTabs( $content ) {
		$tabs = [];
		$start = 0;
		$depth = 0;
		if ( preg_match_all( '#<tabber(?:\s[^>]*)?>|</tabber\s*>|\|\-\|#i', $content, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as [ $token, $pos ] ) {
				if ( $token === '|-|' ) {
					if ( $depth === 0 ) {
						$tabs[] = substr( $content, $start, $pos - $start );
						$start = $pos + 3;
					}
				} elseif ( str_starts_with( $token, '</' ) ) {
					$depth--;
				} else {
					$depth++;
				}
			}
		}
		$tabs[] = substr( $content, $start );
		return $tabs;
	}

	public function getData() {
		if ( $this->data === null ) {
			$this->data = [];

			// value passed to source parameter (or default)
			$value = $this->getRawValueWithDefault( $this->xmlNode );
			if ( $this->containsTabberOrGallery( $value ) ) {
				$this->data = $this->getImagesData( $value );
			} else {
				$this->data = [ $this->getImageData(
					$value,
					$this->getValueWithDefault( $this->xmlNode->{self::ALT_TAG_NAME} ),
					$this->getValueWithDefault( $this->xmlNode->{self::CAPTION_TAG_NAME} )
				) ];
			}
		}
		return $this->data;
	}

	/**
	 * Checks if parser preprocessed string containg Tabber or Gallery extension
	 * @param string $str String to check
	 * @return bool
	 */
	private function containsTabberOrGallery( $str ) {
		return self::getMarkers( $str, self::TABBER ) ||
			self::getMarkers( $str, self::GALLERY ) ||
			self::containsRawTabber( $str );
	}

	// <tabber> stays unparsed when no tabber extension is installed
	private static function containsRawTabber( $str ) {
		return is_string( $str ) && stripos( $str, '<tabber' ) !== false;
	}

	private function getImagesData( $value ) {
		$helper = $this->getImageHelper();
		$items = array_merge( $this->getGalleryItems( $value ), $this->getTabberItems( $value ) );
		$data = $this->buildImagesData( $items );

		$hasGroups = false;
		foreach ( $data as $dataItem ) {
			if ( isset( $dataItem['tabs'] ) ) {
				$hasGroups = true;
				break;
			}
		}

		return ( count( $data ) > 1 || $hasGroups ) ? $helper->extendImageCollectionData( $data ) : $data;
	}

	private function buildImagesData( array $items ) {
		$data = [];
		foreach ( $items as $item ) {
			if ( !empty( $item['tabs'] ) ) {
				$children = $this->buildImagesData( $item['tabs'] );
				if ( $children ) {
					$data[] = [
						'label' => $item['label'],
						'tabs' => $children,
						'source' => $this->getPrimarySource(),
						'item-name' => $this->getItemName(),
					];
				}
				continue;
			}
			$mediaItem = $this->getImageData( $item['title'], $item['label'], $item['label'] );
			if ( (bool)$mediaItem ) {
				$data[] = $mediaItem;
			}
		}
		return $data;
	}

	private function getGalleryItems( $value ) {
		$galleryItems = [];
		$galleryMarkers = self::getMarkers( $value, self::GALLERY );
		foreach ( $galleryMarkers as $marker ) {
			$galleryItems = array_merge( $galleryItems, self::getGalleryData( $marker ) );
		}
		return $galleryItems;
	}

	private function getTabberItems( $value ) {
		$tabberItems = [];
		$tabberMarkers = self::getMarkers( $value, self::TABBER );
		foreach ( $tabberMarkers as $marker ) {
			$tabberHtml = $this->getExternalParser()->parseRecursive( $marker );
			// SimpleParser (tests) returns the marker unchanged, avoid parsing it as html
			if ( $tabberHtml !== $marker ) {
				$tabberItems = array_merge( $tabberItems, self::getTabberData( $tabberHtml ) );
			}
		}
		$tabberItems = array_merge( $tabberItems, self::getRawTabberData( $value ) );
		return $tabberItems;
	}

	/**
	 * Prepare infobox image node data.
	 *
	 * @param $title
	 * @param $alt
	 * @param $caption
	 * @return array
	 */
	private function getImageData( $title, $alt, $caption ) {
		$helper = $this->getImageHelper();
		$titleObj = $title instanceof Title ? $title : $this->getImageAsTitleObject( $title );
		$fileObj = $helper->getFile( $titleObj );

		if ( !$fileObj || !$this->isTypeAllowed( $fileObj->getMediaType() ) ) {
			return [];
		}

		$mediatype = $fileObj->getMediaType();
		$image = [
			'url' => $this->resolveImageUrl( $fileObj, $titleObj ),
			'name' => $titleObj ? $titleObj->getText() : '',
			'alt' => $alt ?? ( $titleObj ? $titleObj->getText() : null ),
			'caption' => $caption ?: null,
			'isImage' => in_array( $mediatype, [ MEDIATYPE_BITMAP, MEDIATYPE_DRAWING ] ),
			'isVideo' => $mediatype === MEDIATYPE_VIDEO,
			'isAudio' => $mediatype === MEDIATYPE_AUDIO,
			'source' => $this->getPrimarySource(),
			'item-name' => $this->getItemName(),
			'htmlAfter' => null,
		];

		if ( $image['isImage'] ) {
			$image = array_merge( $image, $helper->extendImageData(
				$fileObj,
				PortableInfoboxRenderService::DEFAULT_DESKTOP_THUMBNAIL_WIDTH,
				PortableInfoboxRenderService::DEFAULT_DESKTOP_INFOBOX_WIDTH
			) );
		}

		if ( $titleObj instanceof Title ) {
			// This call may produce extra HTML from, for example, the PageImages integration
			$image['htmlAfter'] = $this->getExternalParser()->addImage( $titleObj, [
				'width' => $image['width'] ?? null,
				'height' => $image['height'] ?? null,
			] );
		}

		return $image;
	}

	public function isEmpty() {
		$data = $this->getData();
		foreach ( $data as $dataItem ) {
			if ( !empty( $dataItem['url'] ) || !empty( $dataItem['tabs'] ) ) {
				return false;
			}
		}
		return true;
	}

	public function getSources() {
		$sources = $this->extractSourcesFromNode( $this->xmlNode );
		if ( $this->xmlNode->{self::ALT_TAG_NAME} ) {
			$sources = array_merge( $sources,
				$this->extractSourcesFromNode( $this->xmlNode->{self::ALT_TAG_NAME} ) );
		}
		if ( $this->xmlNode->{self::CAPTION_TAG_NAME} ) {
			$sources = array_merge( $sources,
				$this->extractSourcesFromNode( $this->xmlNode->{self::CAPTION_TAG_NAME} ) );
		}

		return array_unique( $sources );
	}

	private function getImageAsTitleObject( $imageName ) {
		$contLang = MediaWikiServices::getInstance()->getContentLanguage();

		$title = Title::makeTitleSafe(
			NS_FILE,
			FileNamespaceSanitizeHelper::getInstance()->sanitizeImageFileName( $imageName, $contLang )
		);

		return $title;
	}

	protected function getImageHelper() {
		$this->helper ??= new PortableInfoboxImagesHelper();
		return $this->helper;
	}

	/**
	 * Returns image url for given image title
	 * @param File|null $file
	 * @param Title|null $title
	 * @return string url or '' if image doesn't exist
	 */
	public function resolveImageUrl( $file, $title ) {
		global $wgPortableInfoboxUseFileDescriptionPage;

		if ( $wgPortableInfoboxUseFileDescriptionPage && $title ) {
			return $title->getLocalURL();
		}

		return $file ? $file->getUrl() : '';
	}

	/**
	 * Checks if file media type is allowed
	 * @param string $type
	 * @return bool
	 */
	private function isTypeAllowed( $type ) {
		switch ( $type ) {
			case MEDIATYPE_BITMAP:
			case MEDIATYPE_DRAWING:
				return $this->allowImage();
			case MEDIATYPE_VIDEO:
				return $this->allowVideo();
			case MEDIATYPE_AUDIO:
				return $this->allowAudio();
			default:
				return false;
		}
	}

	/**
	 * @return bool
	 */
	protected function allowImage() {
		$attr = $this->getXmlAttribute( $this->xmlNode, self::ALLOWIMAGE_ATTR_NAME );
		return !( $attr && strtolower( $attr ) === 'false' );
	}

	/**
	 * @return bool
	 */
	protected function allowVideo() {
		$attr = $this->getXmlAttribute( $this->xmlNode, self::ALLOWVIDEO_ATTR_NAME );
		return !( $attr && strtolower( $attr ) === 'false' );
	}

	/*
	 * @return bool
	 */
	protected function allowAudio() {
		$attr = $this->getXmlAttribute( $this->xmlNode, self::ALLOWAUDIO_ATTR_NAME );
		return !( $attr && strtolower( $attr ) === 'false' );
	}
}
