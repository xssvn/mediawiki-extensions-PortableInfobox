<?php

namespace PortableInfobox\Tests\Parsoid;

use DOMDocument;
use DOMXPath;
use MediaWiki\MainConfigNames;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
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

	private function parseOutput( string $wikitext ): ParserOutput {
		return $this->getServiceContainer()->getParsoidParserFactory()->create()->parse(
			$wikitext, Title::newFromText( 'Infobox page' ), ParserOptions::newFromAnon()
		);
	}

	private function parse( string $wikitext ): DOMXPath {
		$output = $this->parseOutput( $wikitext );
		$doc = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $output->getContentHolderText(), LIBXML_NOERROR );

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
		$this->assertSame( 0, $xpath->query( '//aside//section[@data-mw-section-id]' )->length );
	}

	public function testRefsBelongToParsoid() {
		$this->markTestSkippedIfExtensionNotLoaded( 'Cite' );
		$xpath = $this->parse( "{{Box|a=x<ref>Note</ref>}}\n<references />" );

		$this->assertSame( 1, $xpath->query( '//aside//sup[contains(@typeof, "mw:Extension/ref")]' )->length );
		$this->assertSame( 'Note', $this->text(
			$xpath, '//ol[contains(@class, "references")]/li//*[contains(@class, "reference-text")]'
		) );
	}

	/** @dataProvider providePageImages */
	public function testPageImage( string $wikitext, ?string $expected ) {
		$this->markTestSkippedIfExtensionNotLoaded( 'PageImages' );
		$this->overrideConfigValue( MainConfigNames::LocalFileRepo, [ 'directory' => $this->getNewTempDirectory() ] +
			$this->getServiceContainer()->getMainConfig()->get( MainConfigNames::LocalFileRepo ) );
		$repo = $this->getServiceContainer()->getRepoGroup()->getLocalRepo();
		foreach ( [ 'Infobox.png', 'Body.png' ] as $name ) {
			$this->assertStatusGood( $repo->newFile( $name )->upload(
				MW_INSTALL_PATH . '/tests/phpunit/data/media/Png-native-test.png',
				'', '', 0, false, false, $this->getTestUser()->getAuthority()
			) );
		}

		$output = $this->parseOutput( $wikitext );

		$this->assertSame( $expected, $output->getPageProperty( 'page_image_free' ) );
		$this->assertStringNotContainsString( 'PAGEIMAGES-CANDIDATE', $output->getContentHolderText() );
	}

	public static function providePageImages(): array {
		$image = '<infobox><image><default>Infobox.png</default></image></infobox>';
		return [
			'image' => [ "$image\n[[File:Body.png|thumb]]", 'Infobox.png' ],
			'image collection' => [
				"<infobox><image><default><gallery>\nInfobox.png|A\nBody.png|B\n</gallery></default></image></infobox>",
				'Infobox.png',
			],
			'template' => [ '{{Box|b=[[File:Infobox.png|300px]]}}', 'Infobox.png' ],
			'linked field image' => [
				'<infobox><data><default>[[File:Infobox.png|300px|link=Main Page]]</default></data></infobox>',
				'Infobox.png',
			],
			'second infobox' => [
				"<infobox><data><default>x</default></data></infobox>\n$image",
				'Infobox.png',
			],
			'outside the lead' => [ "== Section ==\n$image", null ],
		];
	}
}
