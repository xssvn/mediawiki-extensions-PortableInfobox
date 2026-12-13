<?php

namespace PortableInfobox\Tests\Parsoid;

use DOMDocument;
use DOMXPath;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @group PortableInfobox
 * @group Database
 * @covers \PortableInfobox\Parsoid\PortableInfoboxHandler
 */
class PortableInfoboxParsoidTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->editPage( 'Template:Box', '<infobox>' .
			'<title source="name"><default>{{PAGENAME}}</default></title>' .
			'<data source="a"><label>A</label><format>[{{{a}}}]</format></data>' .
			'<group><header>Group</header><data source="b"><label>B</label></data></group>' .
			'</infobox>' );
		$this->editPage( 'Template:Outer', '{{Box|name={{{name|}}}|a={{{x|}}}}}' );
	}

	private function parse( string $wikitext ): DOMXPath {
		$output = $this->getServiceContainer()->getParsoidParserFactory()->create()->parse(
			$wikitext, Title::newFromText( 'Infobox page' ), ParserOptions::newFromAnon()
		);
		$doc = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $output->getRawText(), LIBXML_NOERROR );

		return new DOMXPath( $doc );
	}

	private function text( DOMXPath $xpath, string $query ): string {
		return trim( $xpath->query( $query )->item( 0 )?->textContent ?? '' );
	}

	public function testTemplateArguments() {
		$xpath = $this->parse( '{{Box|name=Named|a=1|b=2}}' );

		$this->assertSame( 1, $xpath->query( '//aside[contains(@class, "portable-infobox")]' )->length );
		$this->assertSame( 'Named', $this->text( $xpath, '//*[contains(@class, "pi-title")]' ) );
		$this->assertSame( '[1]', $this->text( $xpath, '//*[@data-source="a"]/*[contains(@class, "pi-data-value")]' ) );
		$this->assertSame( '2', $this->text( $xpath, '//*[@data-source="b"]/*[contains(@class, "pi-data-value")]' ) );
	}

	public function testDefaultsAndEmptyFields() {
		$xpath = $this->parse( '{{Box}}' );

		$this->assertSame( 'Infobox page', $this->text( $xpath, '//*[contains(@class, "pi-title")]' ) );
		$this->assertSame( 0, $xpath->query( '//*[@data-source="a"]' )->length );
	}

	public function testNestedTemplates() {
		$xpath = $this->parse( '{{Outer|name=Deep|x=3}}' );

		$this->assertSame( 'Deep', $this->text( $xpath, '//*[contains(@class, "pi-title")]' ) );
		$this->assertSame( '[3]', $this->text( $xpath, '//*[@data-source="a"]/*[contains(@class, "pi-data-value")]' ) );
	}

	public function testMultipleInfoboxes() {
		$xpath = $this->parse( "{{Box|name=First}}\n\n<infobox><title><default>Second</default></title></infobox>" );

		$titles = $xpath->query( '//*[contains(@class, "pi-title")]' );
		$this->assertSame( 2, $titles->length );
		$this->assertSame( 'First', trim( $titles->item( 0 )->textContent ) );
		$this->assertSame( 'Second', trim( $titles->item( 1 )->textContent ) );
	}

	public function testHeadingsAreNotSections() {
		$xpath = $this->parse( "== Before ==\n{{Box|name=Named|b=2}}" );

		$this->assertSame( 1, $xpath->query( '//aside//h2[contains(@class, "pi-header")]' )->length );
		$this->assertSame( 0, $xpath->query( '//aside//section' )->length );
	}

	public function testRefsBelongToParsoid() {
		$this->markTestSkippedIfExtensionNotLoaded( 'Cite' );
		$xpath = $this->parse( "{{Box|a=x<ref>Note</ref>}}\n<references />" );

		$this->assertSame( 1, $xpath->query( '//aside//sup[contains(@typeof, "mw:Extension/ref")]' )->length );
		$this->assertSame( 'Note', $this->text(
			$xpath, '//ol[contains(@class, "references")]/li//*[contains(@class, "reference-text")]'
		) );
	}
}
