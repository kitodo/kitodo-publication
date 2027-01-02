<?php

namespace EWW\Dpf\Tests\Unit\Services\LandingPage;

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

use EWW\Dpf\Common\MetsDocument;
use EWW\Dpf\Services\LandingPage\DocumentTitleProvider;
use EWW\Dpf\Services\LandingPage\LandingPageAssembler;
use Nimut\TestingFramework\TestCase\UnitTestCase;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class LandingPageAssemblerTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // ContentObjectRenderer::__construct() reads this directly; getRelatedItems()/getParentItems()
        // instantiates one even when the null-url branch never calls typoLink_URL().
        $GLOBALS['TYPO3_CONF_VARS']['FE']['ContentObjects'] = [];
        $GLOBALS['TYPO3_CONF_VARS']['LOG'] = [];
    }

    /**
     * @test
     */
    public function nameListFieldsAreJoinedWithSemicolons()
    {
        $this->assertSame('; ', LandingPageAssembler::separatorFor('host_editors_all', ', '));
        $this->assertSame('; ', LandingPageAssembler::separatorFor('host_authors_all', ', '));
        $this->assertSame(', ', LandingPageAssembler::separatorFor('keywords', ', '));
    }

    /**
     * Empty MODS elements (e.g. <mods:subTitle/>) extract as empty strings;
     * joining them verbatim yields stray separators like "Das Lexikon : ,Jetzt
     * auch mit Untertitel" (seen live on ubl-26-5002). The join must skip
     * empty and whitespace-only values.
     */
    public function testJoinValuesSkipsEmptyAndWhitespaceOnlyValues()
    {
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'joinValues');
        $method->setAccessible(true);

        $this->assertSame(
            'Jetzt auch mit Untertitel',
            $method->invoke(null, ['', 'Jetzt auch mit Untertitel'], ', ')
        );
        $this->assertSame(
            'a, b',
            $method->invoke(null, ['a', ' ', 'b', ''], ', ')
        );
        $this->assertSame('', $method->invoke(null, ['', '  '], ', '));
    }

    /**
     * "original_date" (Erscheinungsjahr) is extracted via an unanchored xpath
     * matching every mods:relatedItem[@type="host"] block in a document
     * (tx_dpf_metadata uid 299); when two host blocks legitimately share the
     * same dateIssued (e.g. qucosa-14455, qucosa-15470), the join must not
     * render the value twice as "2016,2016". Distinct values must still both
     * appear (a doc can have genuinely different host years).
     */
    public function testJoinValuesSkipsDuplicateNonEmptyValues()
    {
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'joinValues');
        $method->setAccessible(true);

        $this->assertSame(
            '2016',
            $method->invoke(null, ['2016', '2016'], ', ')
        );
        $this->assertSame(
            '2016, 2020',
            $method->invoke(null, ['2016', '2020', '2016'], ', ')
        );
    }

    /**
     * Identifier type deliberately not "local"/"urn" so getParentItems()
     * takes the null-url branch and never calls typoLink_URL() (needs TSFE).
     */
    public function testGetParentItemsIncludesHostAndSeries()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:article">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="host">
                        <mods:titleInfo><mods:title>Journal</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                    </mods:relatedItem>
                    <mods:relatedItem type="series">
                        <mods:titleInfo><mods:title>Series</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">8765-4321</mods:identifier>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="article"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $items = $assembler->getParentItems($doc, []);

        $this->assertCount(2, $items);
        $titles = array_column($items, 'title');
        $this->assertContains('Journal', $titles);
        $this->assertContains('Series', $titles);

        $byTitle = array_column($items, 'relationLabel', 'title');
        $this->assertSame('Erschienen in', $byTitle['Journal']);
        $this->assertSame('Schriftenreihe', $byTitle['Series']);
    }

    private function issueXml(string $structType): string
    {
        return <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:issue">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="host">
                        <mods:titleInfo><mods:title>Journal</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                        <mods:part type="volume"><mods:detail><mods:number>1 (2021)</mods:number></mods:detail></mods:part>
                    </mods:relatedItem>
                    <mods:relatedItem type="constituent">
                        <mods:titleInfo><mods:title>Article</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">8765-4321</mods:identifier>
                        <mods:part type="issue"><mods:detail><mods:number>1</mods:number></mods:detail></mods:part>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="{$structType}"/>
    </mets:structMap>
</mets:mets>
XML;
    }

    /** Names with an affiliation box get a tab stop, so keyboard users reach the box too. */
    public function testAffiliationHoldersBecomeFocusable()
    {
        $assembler = new LandingPageAssembler();
        $html = '<dd class="author">Ann <span class="affiliation" style="display:none;">Uni A</span></dd>'
            . '<ul class="editor-list"><li>Ed <span class="affiliation" style="display:none;">Uni E</span></li></ul>'
            . '<dd class="author"><span class="has-ids">Org<span class="affiliation" style="display:none;">GND-ID: 1</span></span></dd>';

        $this->assertSame(
            '<dd class="author" tabindex="0">Ann <span class="affiliation" style="display:none;">Uni A</span></dd>'
            . '<ul class="editor-list"><li tabindex="0">Ed <span class="affiliation" style="display:none;">Uni E</span></li></ul>'
            . '<dd class="author"><span class="has-ids" tabindex="0">Org<span class="affiliation" style="display:none;">GND-ID: 1</span></span></dd>',
            $assembler->makeAffiliationsFocusable($html)
        );
    }

    /** Names without affiliation text stay out of the tab order. */
    public function testEmptyAffiliationStaysUnfocusable()
    {
        $assembler = new LandingPageAssembler();
        $html = '<dd class="author">Ann <span class="affiliation" style="display:none;"></span></dd>'
            . '<ul><li>Plain item</li></ul>';

        $this->assertSame($html, $assembler->makeAffiliationsFocusable($html));
    }

    /** The main title is the page heading: one h1 inside the title row, subtitle untouched. */
    public function testMainTitleBecomesPageHeading()
    {
        $assembler = new LandingPageAssembler();
        $html = '<dl><dt class="title">Titel</dt><dd class="title">Main &amp; title</dd>'
            . '<dt class="subtitle">Untertitel</dt><dd class="subtitle">Sub</dd></dl>';

        $this->assertSame(
            '<dl><dt class="title">Titel</dt><dd class="title"><h1>Main &amp; title</h1></dd>'
            . '<dt class="subtitle">Untertitel</dt><dd class="subtitle">Sub</dd></dl>',
            $assembler->markTitleAsHeading($html)
        );
    }

    /** Without a title row the markup stays as it is. */
    public function testMarkTitleAsHeadingIgnoresHtmlWithoutTitle()
    {
        $assembler = new LandingPageAssembler();
        $html = '<dl><dd class="author">A</dd></dl>';

        $this->assertSame($html, $assembler->markTitleAsHeading($html));
    }

    /** #2051: "Zweitveröffentlichung" sits right behind the doctype pill, in the same list. */
    public function testSecondaryPublicationPillFollowsDoctypePill()
    {
        $assembler = new LandingPageAssembler();
        $html = '<div><dl><dt class="doctype">Publikationstyp</dt><dd class="doctype">Monographie</dd>'
            . '<dt class="author">AutorIn</dt><dd class="author">A</dd></dl></div>';

        $this->assertSame(
            '<div><dl><dt class="doctype">Publikationstyp</dt><dd class="doctype">Monographie</dd>'
            . '<dd class="doctype">Zweitveröffentlichung</dd>'
            . '<dt class="author">AutorIn</dt><dd class="author">A</dd></dl></div>',
            $assembler->addSecondaryPublicationPill($html, ['isSecondaryPublication' => true])
        );
    }

    /** #2051: documents that are no secondary publication stay unchanged. */
    public function testSecondaryPublicationPillIsSkippedForOtherDocuments()
    {
        $assembler = new LandingPageAssembler();
        $html = '<div><dl><dd class="doctype">Monographie</dd></dl></div>';

        $this->assertSame($html, $assembler->addSecondaryPublicationPill($html, ['isSecondaryPublication' => false]));
    }

    /** #2051: without a doctype pill the secondary pill still shows, in front of the metadata. */
    public function testSecondaryPublicationPillIsPrependedWithoutDoctypePill()
    {
        $assembler = new LandingPageAssembler();

        $result = $assembler->addSecondaryPublicationPill('<div><dl></dl></div>', ['isSecondaryPublication' => true]);

        $this->assertStringStartsWith('<div class="tx-dpf-metadata tx-dlf-metadata">', $result);
        $this->assertStringContainsString('<dd class="doctype">Zweitveröffentlichung</dd>', $result);
        $this->assertStringEndsWith('<div><dl></dl></div>', $result);
    }

    /** #2051: an issue's host is the journal, so the row reads "Zeitschrift / Ausgabe". */
    public function testHostLabelOfAnIssueIsZeitschriftAusgabe()
    {
        $assembler = new LandingPageAssembler();

        $issue = $assembler->getParentItems(MetsDocument::fromXmlString($this->issueXml('issue')), []);
        $article = $assembler->getParentItems(MetsDocument::fromXmlString($this->issueXml('article')), []);

        $this->assertSame('Zeitschrift / Ausgabe', $issue[0]['relationLabel']);
        $this->assertSame('Erschienen in', $article[0]['relationLabel']);
    }

    /** #2051: contributions listed under an issue must not repeat the issue number. */
    public function testConstituentsOfAnIssueCarryNoVolume()
    {
        $assembler = new LandingPageAssembler();

        $issue = $assembler->getRelatedItems(MetsDocument::fromXmlString($this->issueXml('issue')), []);
        $journal = $assembler->getRelatedItems(MetsDocument::fromXmlString($this->issueXml('journal')), []);

        $this->assertNull($issue[0]['volume']);
        $this->assertSame('1', $journal[0]['volume']);
    }

    /** #2051: the journal row of an issue keeps the issue designation ("Zeitschrift, 1 (2021)"). */
    public function testHostOfAnIssueKeepsItsVolume()
    {
        $assembler = new LandingPageAssembler();

        $issue = $assembler->getParentItems(MetsDocument::fromXmlString($this->issueXml('issue')), []);

        $this->assertSame('1 (2021)', $issue[0]['volume']);
    }

    /**
     * #1985: only a genuinely future embargo date counts as "currently
     * embargoed" - an expired date, an unparseable value, or none at all
     * must all render nothing.
     */
    public function testIsFutureDate()
    {
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'isFutureDate');
        $method->setAccessible(true);
        $assembler = new LandingPageAssembler();

        $farFuture = date('Y-m-d', strtotime('+5 years'));
        $pastDate = '2000-01-01';

        $this->assertTrue($method->invoke($assembler, $farFuture));
        $this->assertFalse($method->invoke($assembler, $pastDate));
        $this->assertFalse($method->invoke($assembler, ''));
        $this->assertFalse($method->invoke($assembler, 'not-a-date'));
    }

    /**
     * #2047: an incomplete embargo date (e.g. bare year "2031") must not be
     * fed to strtotime() for the future/past decision - strtotime("2031")
     * silently misparses it as a time-of-day (20:31 today), not a year,
     * making isEmbargoed flip on/off depending on when the page happens to
     * render. A clean "yyyy-mm-dd"/"yyyy-mm" date still drives the normal
     * future/past gate; anything else is treated as still-embargoed (status
     * shown, no end date) since we genuinely don't know.
     */
    private function stubEmbargoDate(?string $embargoDate, array $collections = []): void
    {
        $es = $this->createMock(\EWW\Dpf\Services\ElasticSearch\PublicElasticSearch::class);
        $document = $embargoDate === null
            ? []
            : ['_source' => ['embargoDate' => $embargoDate, 'collections' => $collections]];
        $es->method('getDocument')->willReturn($document);
        \TYPO3\CMS\Core\Utility\GeneralUtility::addInstance(
            \EWW\Dpf\Services\ElasticSearch\PublicElasticSearch::class,
            $es
        );
    }

    /**
     * A file saved without a label (mext:LABEL="") must not surface its datastream
     * ID ("ATT-0") as the download link text; it falls back to "Volltext (PDF)".
     * A label set by the editor stays untouched.
     */
    public function testGetDownloadsFallsBackToVolltextPdfWhenLabelIsEmpty()
    {
        $cObj = $this->createMock(\TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer::class);
        $cObj->method('typoLink_URL')->willReturn('https://example.org/dl');
        \TYPO3\CMS\Core\Utility\GeneralUtility::addInstance(
            \TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer::class,
            $cObj
        );
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mext="http://slub-dresden.de/mets"
           OBJID="ubl-26-5150">
    <mets:fileSec>
        <mets:fileGrp USE="DOWNLOAD">
            <mets:file ID="ATT-0" MIMETYPE="application/pdf" mext:LABEL=""/>
            <mets:file ID="ATT-1" MIMETYPE="application/pdf" mext:LABEL="Anhang"/>
        </mets:fileGrp>
    </mets:fileSec>
</mets:mets>
XML;
        $assembler = new LandingPageAssembler();

        $downloads = $assembler->getDownloads(
            MetsDocument::fromXmlString($xml),
            ['fileGrpDownload' => 'DOWNLOAD', 'apiPid' => 1]
        );

        $this->assertSame(['Volltext (PDF)', 'Anhang'], array_column($downloads, 'label'));
    }

    public function testGetPublicIndexInfoShowsStatusWithoutDateWhenDateIsIncomplete()
    {
        $this->stubEmbargoDate('2031');
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertTrue($info['isEmbargoed']);
        $this->assertSame('', $info['embargoDate']);
    }

    public function testGetPublicIndexInfoShowsFormattedDateWhenDateIsCleanAndFuture()
    {
        $this->stubEmbargoDate(date('Y-m-d', strtotime('+5 years')));
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertTrue($info['isEmbargoed']);
        $this->assertNotSame('', $info['embargoDate']);
    }

    public function testGetPublicIndexInfoHidesStatusWhenCleanDateIsPast()
    {
        $this->stubEmbargoDate('2000-01-01');
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertFalse($info['isEmbargoed']);
    }

    public function testGetPublicIndexInfoHidesStatusWhenDateIsEmpty()
    {
        $this->stubEmbargoDate('');
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertFalse($info['isEmbargoed']);
    }

    /**
     * #2047: "collections" is populated by PublicDocumentMapper straight
     * from the METS built for the current publish request - no Fedora
     * RELS-EXT round trip, no indexing-order race (confirmed via recon).
     */
    public function testGetPublicIndexInfoDetectsSecondaryPublication()
    {
        $this->stubEmbargoDate('', ['fulltext', 'secondary']);
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertTrue($info['isSecondaryPublication']);
    }

    public function testGetPublicIndexInfoIsNotSecondaryPublicationWhenCollectionAbsent()
    {
        $this->stubEmbargoDate('', ['fulltext']);
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertFalse($info['isSecondaryPublication']);
    }

    public function testGetPublicIndexInfoCombinesEmbargoAndSecondaryPublicationFromOneLookup()
    {
        $this->stubEmbargoDate(date('Y-m-d', strtotime('+5 years')), ['secondary']);
        $assembler = new LandingPageAssembler();

        $info = $assembler->getPublicIndexInfo('ubl-26-5064');

        $this->assertTrue($info['isEmbargoed']);
        $this->assertTrue($info['isSecondaryPublication']);
    }

    /**
     * #2039/#2046: Vorgänger/Nachfolger are a sequence relation, not a
     * parent/container one - getParentItems() must not pick them up, and
     * getSequenceItems() must, with the correct German labels.
     */
    public function testGetSequenceItemsIncludesPrecedingAndSucceeding()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:12742">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="preceding">
                        <mods:titleInfo><mods:title>Bericht des Rektoratskollegiums</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1111-1111</mods:identifier>
                    </mods:relatedItem>
                    <mods:relatedItem type="succeeding">
                        <mods:titleInfo><mods:title>Jahresspiegel</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">2222-2222</mods:identifier>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="report"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $this->assertCount(0, $assembler->getParentItems($doc, []));

        $items = $assembler->getSequenceItems($doc, []);
        $this->assertCount(2, $items);

        $byTitle = array_column($items, 'relationLabel', 'title');
        $this->assertSame('Vorgänger', $byTitle['Bericht des Rektoratskollegiums']);
        $this->assertSame('Nachfolger', $byTitle['Jahresspiegel']);
    }

    /**
     * Reproduces the qucosa-15470 migration artifact: 3 relatedItem[type=host]
     * blocks for the same journal (shared identifier), only one carries a title.
     */
    public function testGetParentItemsDedupesDuplicateHostByIdentifier()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:article">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="host">
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                    </mods:relatedItem>
                    <mods:relatedItem type="host">
                        <mods:titleInfo><mods:title>Journal</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                    </mods:relatedItem>
                    <mods:relatedItem type="host">
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="article"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $items = $assembler->getParentItems($doc, []);

        $this->assertCount(1, $items);
        $this->assertEquals('Journal', $items[0]['title']);
    }

    private function collectionsXml(string $collectionsInner): string
    {
        $extension = $collectionsInner === ''
            ? ''
            : '<mods:extension><slub:info><slub:collections>' . $collectionsInner . '</slub:collections></slub:info></mods:extension>';
        return <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="ubl-pubman-1">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    {$extension}
                    <mods:relatedItem type="host">
                        <mods:extension><slub:info><slub:collections><slub:collection>fulltext</slub:collection></slub:collections></slub:info></mods:extension>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="article"/>
    </mets:structMap>
</mets:mets>
XML;
    }

    public function testDocumentInFulltextCollectionIsIndexable()
    {
        $doc = MetsDocument::fromXmlString($this->collectionsXml(
            '<slub:collection>fis_extern</slub:collection><slub:collection>fulltext</slub:collection>'
        ));

        $this->assertFalse((new LandingPageAssembler())->shouldNoindex($doc));
    }

    public function testDocumentOutsideFulltextCollectionIsNoindex()
    {
        $doc = MetsDocument::fromXmlString($this->collectionsXml('<slub:collection>fis_ULaffiliated</slub:collection>'));

        $this->assertTrue((new LandingPageAssembler())->shouldNoindex($doc));
    }

    private function titleXml(string $titleInfos): string
    {
        return <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3" OBJID="x">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS"><mets:xmlData><mods:mods>
            {$titleInfos}
            <mods:relatedItem type="host"><mods:titleInfo><mods:title>Host title</mods:title></mods:titleInfo></mods:relatedItem>
        </mods:mods></mets:xmlData></mets:mdWrap>
    </mets:dmdSec>
</mets:mets>
XML;
    }

    public function testMetaTagsTakeMainTitleFromModsAndSetPageTitle()
    {
        $titleProvider = new DocumentTitleProvider();
        GeneralUtility::setSingletonInstance(DocumentTitleProvider::class, $titleProvider);
        $doc = MetsDocument::fromXmlString($this->titleXml(
            '<mods:titleInfo type="translated"><mods:title>Translated</mods:title></mods:titleInfo>'
            . '<mods:titleInfo><mods:nonSort>Die</mods:nonSort><mods:title>Wundinfektion</mods:title></mods:titleInfo>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertSame(['Die Wundinfektion'], $tags['citation_title']);
        $this->assertSame('Die Wundinfektion', $titleProvider->getTitle());
    }

    public function testMetaTagsWithoutMainTitleKeepPageTitle()
    {
        $titleProvider = new DocumentTitleProvider();
        GeneralUtility::setSingletonInstance(DocumentTitleProvider::class, $titleProvider);
        $doc = MetsDocument::fromXmlString($this->titleXml(''));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertArrayNotHasKey('citation_title', $tags);
        $this->assertSame('', $titleProvider->getTitle());
    }

    public function testCanonicalRecordIdIsLowerCase()
    {
        $this->assertSame('ubl-pubman-672628', LandingPageAssembler::canonicalRecordId(' UBL-PUBMAN-672628 '));
        $this->assertSame('qucosa-71397', LandingPageAssembler::canonicalRecordId('qucosa-71397'));
    }

    public function testAlternateLinkTagsListEachLanguageAndXDefault()
    {
        $tags = LandingPageAssembler::buildAlternateLinkTags(
            ['de-DE' => 'https://x.test/landing-page/a', 'en-GB' => 'https://x.test/en/landing-page/a'],
            'https://x.test/landing-page/a'
        );

        $this->assertSame([
            '<link rel="alternate" hreflang="de-DE" href="https://x.test/landing-page/a">',
            '<link rel="alternate" hreflang="en-GB" href="https://x.test/en/landing-page/a">',
            '<link rel="alternate" hreflang="x-default" href="https://x.test/landing-page/a">',
        ], $tags);
    }

    public function testAlternateLinkTagsAreEmptyForASingleLanguage()
    {
        $this->assertSame([], LandingPageAssembler::buildAlternateLinkTags(['de-DE' => 'https://x.test/a'], 'https://x.test/a'));
    }

    private function modsXml(string $modsInner): string
    {
        return <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3" OBJID="x">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS"><mets:xmlData><mods:mods>
            {$modsInner}
            <mods:relatedItem type="host">
                <mods:originInfo><mods:dateIssued>1999</mods:dateIssued></mods:originInfo>
                <mods:abstract type="summary" lang="ger">Host abstract</mods:abstract>
            </mods:relatedItem>
        </mods:mods></mets:xmlData></mets:mdWrap>
    </mets:dmdSec>
</mets:mets>
XML;
    }

    public function testPublicationDateFallsBackToModsDateIssued()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $doc = MetsDocument::fromXmlString($this->modsXml(
            '<mods:originInfo><mods:dateIssued encoding="iso8601">2020-07-03</mods:dateIssued></mods:originInfo>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertSame(['2020'], $tags['citation_publication_date']);
    }

    public function testPublicationDateKeyWinsOverMods()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $doc = MetsDocument::fromXmlString($this->modsXml(
            '<mods:originInfo><mods:dateIssued>2020-07-03</mods:dateIssued></mods:originInfo>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, ['publication_date' => ['2018-01-01']], []);

        $this->assertSame(['2018'], $tags['citation_publication_date']);
    }

    public function testAuthorsFallBackToEditorsWhenThereIsNoAuthor()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $doc = MetsDocument::fromXmlString($this->modsXml(
            '<mods:name type="personal"><mods:role><mods:roleTerm type="code" authority="marcrelator">edt</mods:roleTerm></mods:role>'
            . '<mods:namePart type="given">Martin</mods:namePart><mods:namePart type="family">Wieser</mods:namePart></mods:name>'
            . '<mods:name type="corporate"><mods:namePart>Some Library</mods:namePart>'
            . '<mods:role><mods:roleTerm type="code" authority="marcrelator">pbl</mods:roleTerm></mods:role></mods:name>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertSame(['Martin Wieser'], $tags['citation_author']);
    }

    public function testAuthorKeysWinOverModsEditors()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $doc = MetsDocument::fromXmlString($this->modsXml(
            '<mods:name type="personal"><mods:role><mods:roleTerm type="code" authority="marcrelator">edt</mods:roleTerm></mods:role>'
            . '<mods:namePart type="given">Martin</mods:namePart><mods:namePart type="family">Wieser</mods:namePart></mods:name>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, ['author1' => ['Stefanie Kade']], []);

        $this->assertSame(['Stefanie Kade'], $tags['citation_author']);
    }

    public function testDescriptionComesFromModsAbstractInPageLanguage()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $GLOBALS['TSFE']->lang = 'en';
        $doc = MetsDocument::fromXmlString($this->modsXml(
            '<mods:abstract type="summary" lang="ger">Deutsche <b>Zusammenfassung</b></mods:abstract>'
            . '<mods:abstract type="summary" lang="eng">English   summary</mods:abstract>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertSame(['English summary'], $tags['description']);
    }

    public function testDescriptionFallsBackToTheOtherLanguage()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $GLOBALS['TSFE']->lang = 'en';
        $doc = MetsDocument::fromXmlString($this->modsXml(
            '<mods:abstract type="summary" lang="ger">Nur deutsch</mods:abstract>'
        ));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertSame(['Nur deutsch'], $tags['description']);
    }

    public function testNoDescriptionWithoutAbstractOnTheDocument()
    {
        $GLOBALS['TSFE'] = new \stdClass();
        $GLOBALS['TSFE']->page = [];
        $GLOBALS['TSFE']->lang = 'de';
        $doc = MetsDocument::fromXmlString($this->modsXml(''));

        $tags = (new LandingPageAssembler())->getMetaTags($doc, [], []);

        $this->assertArrayNotHasKey('description', $tags);
    }

    /**
     * Migrated qucosa-* documents keep their collections in the techMD
     * section, not in the MODS extension (seen on qucosa-71397).
     */
    public function testMigratedDocumentWithFulltextInTechMdIsIndexable()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           OBJID="qucosa-71397">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS"><mets:xmlData><mods:mods/></mets:xmlData></mets:mdWrap>
    </mets:dmdSec>
    <mets:amdSec ID="AMD_000">
        <mets:techMD ID="TECH_000">
            <mets:mdWrap MDTYPE="OTHER">
                <mets:xmlData>
                    <info xmlns="http://slub-dresden.de/">
                        <documentType>doctoral_thesis</documentType>
                        <collections><collection>fulltext</collection></collections>
                    </info>
                </mets:xmlData>
            </mets:mdWrap>
        </mets:techMD>
    </mets:amdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="doctoral_thesis"/>
    </mets:structMap>
</mets:mets>
XML;

        $this->assertFalse((new LandingPageAssembler())->shouldNoindex(MetsDocument::fromXmlString($xml)));
    }

    /**
     * A host relatedItem in the fulltext collection must not make the
     * document itself indexable: only the document's own collections count.
     */
    public function testDocumentWithoutOwnCollectionsIsNoindexEvenIfHostHasFulltext()
    {
        $doc = MetsDocument::fromXmlString($this->collectionsXml(''));

        $this->assertTrue((new LandingPageAssembler())->shouldNoindex($doc));
    }

    /**
     * Reproduces ubl-pubman-671957: the METS disseminator adds a Fedora URL as
     * "local" identifier to a series that has only an ISSN. A URL cannot be a
     * landing page id (the route rejects "/" in qid and the page shows an
     * error), so the item keeps its title and gets no link.
     */
    public function testGetParentItemsDoesNotLinkLocalIdentifierThatIsAUrl()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:article">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="series">
                        <mods:titleInfo><mods:title>Jahrbuch</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1863-1185</mods:identifier>
                        <mods:identifier type="local">http://fedora.example:8080/fcrepo/rest/qucosa/1863-1185</mods:identifier>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="article"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $items = $assembler->getParentItems($doc, []);

        $this->assertCount(1, $items);
        $this->assertSame('Jahrbuch', $items[0]['title']);
        $this->assertNull($items[0]['url']);
    }

    /**
     * Reproduces qucosa-14455: a relatedItem carrying neither a title nor any
     * identifier rendered as a visible empty <li> in the relations list.
     */
    public function testGetParentItemsSkipsItemsWithoutTitleAndIdentifier()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:article">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="host">
                        <mods:part type="issue"><mods:detail><mods:number>4</mods:number></mods:detail></mods:part>
                    </mods:relatedItem>
                    <mods:relatedItem type="host">
                        <mods:titleInfo><mods:title>Journal</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="article"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $items = $assembler->getParentItems($doc, []);

        $this->assertCount(1, $items);
        $this->assertEquals('Journal', $items[0]['title']);
    }

    /**
     * Reproduces #2039: slub:sortingKey is meant only to order relatedItems
     * (via usort() above), but was also being appended to the visible label
     * as " - <sortingKey>" — leaking the internal sort key into the public
     * landing page (seen live on qucosa-33168's "Erschienen in" link).
     */
    public function testGetParentItemsDoesNotAppendSortingKeyToTitle()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:book">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="series">
                        <mods:titleInfo><mods:title>Schriftenreihe</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                        <mods:extension><slub:info><slub:sortingKey>042</slub:sortingKey></slub:info></mods:extension>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="book"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $items = $assembler->getParentItems($doc, []);

        $this->assertCount(1, $items);
        $this->assertEquals('Schriftenreihe', $items[0]['title']);
    }

    /**
     * Reproduces #2039: parent (host/series) and child (constituent) links
     * were rendered mixed into one list at the bottom of the page. They must
     * now come from two distinct methods so the template can place the
     * parent link separately near the top.
     */
    public function testGetRelatedItemsAndGetParentItemsAreDisjoint()
    {
        $xml = <<<XML
<?xml version="1.0"?>
<mets:mets xmlns:mets="http://www.loc.gov/METS/"
           xmlns:mods="http://www.loc.gov/mods/v3"
           xmlns:slub="http://slub-dresden.de/"
           OBJID="qucosa:issue">
    <mets:dmdSec ID="DMD_000">
        <mets:mdWrap MDTYPE="MODS">
            <mets:xmlData>
                <mods:mods>
                    <mods:relatedItem type="host">
                        <mods:titleInfo><mods:title>Journal</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1234-5678</mods:identifier>
                    </mods:relatedItem>
                    <mods:relatedItem type="constituent">
                        <mods:titleInfo><mods:title>Article One</mods:title></mods:titleInfo>
                        <mods:identifier type="issn">1111-1111</mods:identifier>
                    </mods:relatedItem>
                </mods:mods>
            </mets:xmlData>
        </mets:mdWrap>
    </mets:dmdSec>
    <mets:structMap TYPE="LOGICAL">
        <mets:div ID="LOG_0000" DMDID="DMD_000" TYPE="periodical_issue"/>
    </mets:structMap>
</mets:mets>
XML;
        $doc = MetsDocument::fromXmlString($xml);
        $assembler = new LandingPageAssembler();

        $children = $assembler->getRelatedItems($doc, []);
        $parents  = $assembler->getParentItems($doc, []);

        $this->assertCount(1, $children);
        $this->assertEquals('Article One', $children[0]['title']);
        $this->assertCount(1, $parents);
        $this->assertEquals('Journal', $parents[0]['title']);
    }

    /**
     * Reproduces #2039 / qucosa-80960: a host relatedItem's URN
     * ("urn:...-752899", the journal "Archiv für Epigraphik") is also
     * present in every issue of that journal in the public index, because
     * getSearchIdentifiers() flattens inherited host links into the same
     * field. Only the journal's own record carries that URN exactly once;
     * the 7 issue siblings each carry it twice (their own URN + the
     * inherited one). Fixture is a trimmed copy of the real ES response.
     */
    public function testPickOwnTitleFromSearchHitsSkipsSiblingsWithInheritedUrn()
    {
        $assembler = new LandingPageAssembler();
        $urn = 'urn:nbn:de:bsz:15-qucosa2-752899';

        $hits = [
            [
                '_source' => [
                    'title' => ['Archiv für Epigraphik'],
                    'identifier' => ['qucosa-75222', 'UBL-21-863', $urn, 'urn:nbn:de:bsz:15-qucosa2-752220'],
                ],
            ],
            [
                '_source' => [
                    'title' => ['Archiv für Epigraphik', 'AfE'],
                    'identifier' => ['qucosa-75289', 'UBL-21-880', '2748-8489', $urn],
                ],
            ],
            [
                '_source' => [
                    'title' => ['Archiv für Epigraphik'],
                    'identifier' => ['qucosa-80960', 'UBL-22-875', $urn, 'urn:nbn:de:bsz:15-qucosa2-809604'],
                ],
            ],
        ];

        $this->assertSame('Archiv für Epigraphik', $assembler->pickOwnTitleFromSearchHits($hits, $urn));
    }

    public function testPickOwnTitleFromSearchHitsReturnsEmptyWhenNoOwnMatch()
    {
        $assembler = new LandingPageAssembler();
        $urn = 'urn:nbn:de:bsz:15-qucosa2-752899';

        // Two hits sharing the URN, neither an exact single-URN owner nor a
        // container doctype: genuinely ambiguous, no candidate to prefer.
        $hits = [
            [
                '_source' => [
                    'title' => ['Issue A'],
                    'identifier' => ['qucosa-75222', $urn, 'urn:nbn:de:bsz:15-qucosa2-752220'],
                ],
            ],
            [
                '_source' => [
                    'title' => ['Issue B'],
                    'identifier' => ['qucosa-75223', $urn, 'urn:nbn:de:bsz:15-qucosa2-752230'],
                ],
            ],
        ];

        $this->assertSame('', $assembler->pickOwnTitleFromSearchHits($hits, $urn));
    }

    /**
     * Reproduces qucosa-11225's "Vorgänger" link (#2041): the predecessor
     * (qucosa-11116, doctype "issue") carries two URNs itself - its own plus
     * one inherited from its own host relation - so it matches neither the
     * urn-count-1 rule nor the container-doctype fallback. But the ES search
     * for this URN returns exactly one hit, so there's no ambiguity to
     * resolve: it must be the target.
     */
    public function testPickOwnTitleFromSearchHitsReturnsSoleHitsTitleWithNoDisambiguationNeeded()
    {
        $assembler = new LandingPageAssembler();
        $urn = 'urn:nbn:de:bsz:15-qucosa-64507';

        $hits = [
            [
                '_source' => [
                    'title' => ['GAIR-Mitteilungen'],
                    'identifier' => ['qucosa-11116', 'UBL-MIG-11116', 'urn:nbn:de:bsz:15-qucosa-154766', $urn],
                    'doctype' => 'issue',
                ],
            ],
        ];

        $this->assertSame('GAIR-Mitteilungen', $assembler->pickOwnTitleFromSearchHits($hits, $urn));
    }

    /**
     * Reproduces qucosa-35005: the multivolume_work container carries its own
     * distinct URN *and* the shared/inherited one, so the urn-count-1 rule
     * never matches it. doctype must be used as the fallback discriminator (#2039).
     */
    public function testPickOwnTitleFromSearchHitsFallsBackToDoctypeForMultivolumeWork()
    {
        $assembler = new LandingPageAssembler();
        $urn = 'urn:nbn:de:bsz:15-qucosa2-334170';

        $hits = [
            [
                '_source' => [
                    'title' => ['Tagungsband'],
                    'identifier' => ['qucosa-33421', 'UBL-19-595', $urn, 'urn:nbn:de:bsz:15-qucosa2-334215'],
                    'doctype' => 'proceeding',
                ],
            ],
            [
                '_source' => [
                    'title' => ['9. Leipziger Tierärztekongress', '[18. bis 20. Januar 2018]'],
                    'identifier' => ['qucosa-33417', 'UBL-19-591', 'urn:nbn:de:bsz:15-qucosa2-342569', $urn],
                    'doctype' => 'multivolume_work',
                ],
            ],
        ];

        $this->assertSame('9. Leipziger Tierärztekongress', $assembler->pickOwnTitleFromSearchHits($hits, $urn));
    }

    /**
     * getHostUrl() picks the host relatedItem's URL for embedding into the
     * "Quellenangabe" prose row (#2039); a series entry must not be picked
     * even if it happens to precede the host entry.
     */
    public function testGetHostUrlPicksHostOverSeries()
    {
        $assembler = new LandingPageAssembler();

        $url = $assembler->getHostUrl([
            ['relation' => 'series', 'url' => 'https://example.org/series'],
            ['relation' => 'host', 'url' => 'https://example.org/host'],
        ]);

        $this->assertSame('https://example.org/host', $url);
    }

    public function testGetHostUrlReturnsEmptyStringWhenNoLinkableHost()
    {
        $assembler = new LandingPageAssembler();

        $this->assertSame('', $assembler->getHostUrl([]));
        $this->assertSame('', $assembler->getHostUrl([['relation' => 'host', 'url' => null]]));
        $this->assertSame('', $assembler->getHostUrl([['relation' => 'series', 'url' => 'https://example.org/series']]));
    }

    /**
     * filterEmbeddedRelations() drops exactly the relations getMetadataHtml()
     * reports as embedded — no doctype guessing, since getMetadataHtml() now
     * knows precisely what it rendered (#2039 follow-up: field-order parity
     * with legacy replaced the old doctype-heuristic filter).
     */
    public function testFilterEmbeddedRelationsDropsOnlyReportedRelations()
    {
        $assembler = new LandingPageAssembler();
        $items = [
            ['relation' => 'host', 'url' => 'https://example.org/host', 'title' => 'Journal'],
            ['relation' => 'series', 'url' => 'https://example.org/series', 'title' => 'Series'],
        ];

        $this->assertSame(
            [['relation' => 'series', 'url' => 'https://example.org/series', 'title' => 'Series']],
            $assembler->filterEmbeddedRelations($items, ['host' => true, 'series' => false])
        );
        $this->assertSame($items, $assembler->filterEmbeddedRelations($items, ['host' => false, 'series' => false]));
        $this->assertSame([], $assembler->filterEmbeddedRelations($items, ['host' => true, 'series' => true]));
    }

    /**
     * firstByRelation() picks the first entry of the requested relation and
     * ignores others — used by getMetadataHtml() to find the one host/series
     * entry to splice into the <dl> at the legacy field-order position.
     */
    public function testFirstByRelationPicksMatchingEntry()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'firstByRelation');
        $method->setAccessible(true);

        $items = [
            ['relation' => 'series', 'title' => 'Series'],
            ['relation' => 'host', 'title' => 'Journal'],
        ];

        $this->assertSame(['relation' => 'host', 'title' => 'Journal'], $method->invoke($assembler, $items, 'host'));
        $this->assertSame(['relation' => 'series', 'title' => 'Series'], $method->invoke($assembler, $items, 'series'));
        $this->assertNull($method->invoke($assembler, $items, 'constituent'));
        $this->assertNull($method->invoke($assembler, [], 'host'));
    }

    /**
     * renderEmbeddedParentItemRow() must produce the same <dt>/<dd> shape the
     * standalone parent-link partial used to, so splicing it into the <dl>
     * (#2039 order-parity fix) is visually identical to the block it replaces.
     */
    public function testRenderEmbeddedParentItemRowLinksWhenUrlPresent()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'renderEmbeddedParentItemRow');
        $method->setAccessible(true);

        $html = $method->invoke($assembler, [
            'relationLabel' => 'Erschienen in',
            'title' => 'Archiv für Epigraphik',
            'url' => 'https://nbn-resolving.de/urn:nbn:de:bsz:15-qucosa2-809604',
        ]);

        $this->assertSame(
            '<dt>Erschienen in</dt><dd><a href="https://nbn-resolving.de/urn:nbn:de:bsz:15-qucosa2-809604">'
                . 'Archiv für Epigraphik</a></dd>',
            $html
        );
    }

    public function testRenderEmbeddedParentItemRowUnlinkedWhenNoUrl()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'renderEmbeddedParentItemRow');
        $method->setAccessible(true);

        $html = $method->invoke($assembler, [
            'relationLabel' => 'Schriftenreihe',
            'title' => 'Series Title',
            'url' => null,
        ]);

        $this->assertSame('<dt>Schriftenreihe</dt><dd>Series Title</dd>', $html);
    }

    /**
     * htmlspecialchars() must be applied to attacker-controlled title/url
     * (sourced from public MODS/ES data) so the embedded row can't break out
     * of its <dd> into markup.
     */
    public function testRenderEmbeddedParentItemRowEscapesTitleAndUrl()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'renderEmbeddedParentItemRow');
        $method->setAccessible(true);

        $html = $method->invoke($assembler, [
            'relationLabel' => 'Erschienen in',
            'title' => '<script>alert(1)</script>',
            'url' => 'https://example.org/?a=1&b=2',
        ]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('https://example.org/?a=1&amp;b=2', $html);
    }

    /**
     * #2047 (UBL-26-5088): the target's volume/Bandzählung must render inline
     * after the title, and any given $detailLines must be appended after the
     * title <dd>, matching the ticket's "Soll" shape.
     */
    public function testRenderEmbeddedParentItemRowAppendsVolumeAndDetailLines()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'renderEmbeddedParentItemRow');
        $method->setAccessible(true);

        $html = $method->invoke(
            $assembler,
            [
                'relationLabel' => 'Erschienen in',
                'title' => 'Überordnung Titel',
                'url' => 'https://nbn-resolving.de/Überordnung',
                'volume' => 'Überordnung Band',
            ],
            '<dd>ÜberordnungBemerkung 1</dd><dd>DOI:&nbsp;Überordnung DOI</dd>'
        );

        $this->assertSame(
            '<dt>Erschienen in</dt>'
                . '<dd><a href="https://nbn-resolving.de/Überordnung">Überordnung Titel</a>, Überordnung Band</dd>'
                . '<dd>ÜberordnungBemerkung 1</dd><dd>DOI:&nbsp;Überordnung DOI</dd>',
            $html
        );
    }

    /**
     * relationDetailLines() (#2047, UBL-26-5088) must render "note" unprefixed
     * but every other sub-field prefixed with its label, skip empty/missing
     * values, and read repeatable fields (multiple URLs) as one <dd> each -
     * matching the ticket's "Soll" example verbatim.
     */
    public function testRelationDetailLinesRendersNoteUnprefixedAndOthersLabelled()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'relationDetailLines');
        $method->setAccessible(true);

        $metadata = [
            'multivolume_note' => ['ÜberordnungBemerkung 1', 'ÜberordnungBemerkung 2'],
            'multivolume_url' => ['Überordnung URL 1', 'Überordnung URL 2'],
            'multivolume_doi' => ['Überordnung DOI'],
            'multivolume_handle' => ['Überordnung Handle'],
            'multivolume_isbn' => ['Überordnung ISBN'],
            'multivolume_issn' => ['Überordnung ISSN'],
            'multivolume_zdb' => ['Überordnung ZDB'],
        ];

        $this->assertSame(
            '<dd>ÜberordnungBemerkung 1</dd><dd>ÜberordnungBemerkung 2</dd>'
                . '<dd>URL:&nbsp;Überordnung URL 1</dd><dd>URL:&nbsp;Überordnung URL 2</dd>'
                . '<dd>DOI:&nbsp;Überordnung DOI</dd>'
                . '<dd>Handle:&nbsp;Überordnung Handle</dd>'
                . '<dd>ISBN:&nbsp;Überordnung ISBN</dd>'
                . '<dd>ISSN:&nbsp;Überordnung ISSN</dd>'
                . '<dd>ZDB-ID:&nbsp;Überordnung ZDB</dd>',
            $method->invoke($assembler, $metadata, 'multivolume_')
        );
    }

    public function testRelationDetailLinesReturnsEmptyStringWhenNoFieldsPresent()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'relationDetailLines');
        $method->setAccessible(true);

        $this->assertSame('', $method->invoke($assembler, [], 'series_'));
    }

    /**
     * resolveEmbeddableParentItems() must only pre-embed 'host' for the
     * doctypes whose Quellenangabe wrap row actually consumes {field:host_url}
     * (article, in_proceeding, contained_work — EmbedHostLinkInQuellenangabeUpdate
     * / FixSammelbandHostLinkAndFieldOrderUpdate, #2040 item 5). Every other
     * doctype's host relatedItem is not consumed by any wrap row, so it must
     * still come back as a splice candidate — reproduces a bug where doctype
     * was dropped from the guard and e.g. a monograph's host link was
     * silently discarded (not spliced, not in prose, filtered from the
     * bottom block).
     */
    public function testResolveEmbeddableParentItemsEmbedsHostOnlyForWrapConsumingDoctypes()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'resolveEmbeddableParentItems');
        $method->setAccessible(true);

        $parentItems = [['relation' => 'host', 'url' => 'https://example.org/host', 'title' => 'Journal']];
        $metadata = ['original_title' => ['Article Title'], 'type' => ['article']];

        [$hostItem, , $embedded] = $method->invoke($assembler, $parentItems, 'https://example.org/host', $metadata);
        $this->assertNull($hostItem);
        $this->assertTrue($embedded['host']);

        $metadata['type'] = ['contained_work'];
        [$hostItem, , $embedded] = $method->invoke($assembler, $parentItems, 'https://example.org/host', $metadata);
        $this->assertNull($hostItem);
        $this->assertTrue($embedded['host']);

        $metadata['type'] = ['monograph'];
        [$hostItem, , $embedded] = $method->invoke($assembler, $parentItems, 'https://example.org/host', $metadata);
        $this->assertSame($parentItems[0], $hostItem);
        $this->assertFalse($embedded['host']);
    }

    /**
     * #2041: blog and interview contributions show their host only in the
     * "Blog"/"Erschienen in" citation row, so the separate embedded
     * "Erschienen in" group must go - even when the host has no link.
     * A conference contribution likewise cites its series inside the
     * "Konferenzband" row, so the separate "Schriftenreihe" group must go.
     */
    public function testResolveEmbeddableParentItemsSuppressesGroupsAlreadyInCitationRow()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'resolveEmbeddableParentItems');
        $method->setAccessible(true);

        $parentItems = [
            ['relation' => 'host', 'url' => '', 'title' => 'Blog'],
            ['relation' => 'series', 'url' => '', 'title' => 'Reihe'],
        ];

        foreach (['partOfADynamicWebResource', 'contributionToPeriodical'] as $type) {
            [$hostItem, $seriesItem, $embedded] = $method->invoke($assembler, $parentItems, '', ['type' => [$type]]);
            $this->assertNull($hostItem, $type);
            $this->assertTrue($embedded['host'], $type);
            $this->assertSame($parentItems[1], $seriesItem, $type);
        }

        [$hostItem, $seriesItem, $embedded] = $method->invoke($assembler, $parentItems, '', ['type' => ['in_proceeding']]);
        $this->assertNull($seriesItem);
        $this->assertTrue($embedded['series']);
        $this->assertSame($parentItems[0], $hostItem);

        [, $seriesItem, $embedded] = $method->invoke($assembler, $parentItems, '', ['type' => ['monograph']]);
        $this->assertSame($parentItems[1], $seriesItem);
        $this->assertFalse($embedded['series']);
    }

    public function testResolveEmbeddableParentItemsKeepsHostWhenProseGuardsUnmet()
    {
        $assembler = new LandingPageAssembler();
        $method = new \ReflectionMethod(LandingPageAssembler::class, 'resolveEmbeddableParentItems');
        $method->setAccessible(true);

        $parentItems = [['relation' => 'host', 'url' => 'https://example.org/host', 'title' => 'Journal']];

        [$hostItem] = $method->invoke($assembler, $parentItems, '', ['type' => ['article']]);
        $this->assertSame($parentItems[0], $hostItem);

        [$hostItem] = $method->invoke(
            $assembler,
            $parentItems,
            'https://example.org/host',
            ['type' => ['article'], 'original_title' => ['']]
        );
        $this->assertSame($parentItems[0], $hostItem);
    }

    /**
     * #2041: qucosa-11116's own METS (the "Vorgänger" target for
     * qucosa-11225) carries its issue designation as a top-level mods:part,
     * not inside any relatedItem.
     */
    public function testExtractIssueDesignationReadsTopLevelPart()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture(
            '<mods:part type="issue"><mods:detail><mods:number>2.2010</mods:number></mods:detail></mods:part>'
        );

        $this->assertSame('2.2010', $assembler->extractIssueDesignation($mets));
    }

    public function testExtractIssueDesignationReturnsEmptyWhenAbsent()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture('');

        $this->assertSame('', $assembler->extractIssueDesignation($mets));
    }

    /**
     * A mods:part[@type="issue"] nested inside a relatedItem (e.g. the
     * current document's own host relation) must not be picked up - only
     * the target document's own top-level designation is wanted.
     */
    public function testExtractIssueDesignationIgnoresPartNestedInRelatedItem()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture(
            '<mods:relatedItem type="host">'
            . '<mods:part type="issue"><mods:detail><mods:number>5,1 (2025)</mods:number></mods:detail></mods:part>'
            . '</mods:relatedItem>'
        );

        $this->assertSame('', $assembler->extractIssueDesignation($mets));
    }

    /**
     * #2051: after #2043 the issue designation of a repaired issue sits in its
     * host relation as part[@type="volume"], not as a top-level part.
     */
    public function testExtractIssueDesignationReadsHostVolumePart()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture(
            '<mods:relatedItem type="host">'
            . '<mods:part type="volume"><mods:detail><mods:number>5,1 (2025)</mods:number></mods:detail></mods:part>'
            . '</mods:relatedItem>'
        );

        $this->assertSame('5,1 (2025)', $assembler->extractIssueDesignation($mets));
    }

    public function testExtractIssueDesignationIgnoresVolumePartOfOtherRelations()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture(
            '<mods:relatedItem type="series">'
            . '<mods:part type="volume"><mods:detail><mods:number>7</mods:number></mods:detail></mods:part>'
            . '</mods:relatedItem>'
        );

        $this->assertSame('', $assembler->extractIssueDesignation($mets));
    }

    /**
     * #2051: a person's hover box lists every affiliation, not just the first,
     * followed by the identifiers.
     */
    public function testPersonTooltipListsAllAffiliationsAndIdentifiers()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture(
            '<mods:name type="personal"><mods:role><mods:roleTerm>aut</mods:roleTerm></mods:role>'
            . '<mods:affiliation>Uni A</mods:affiliation><mods:affiliation>Uni B</mods:affiliation>'
            . '<mods:nameIdentifier type="ORCID">0000-0001</mods:nameIdentifier>'
            . '<mods:nameIdentifier type="gnd">GND1</mods:nameIdentifier></mods:name>'
        );

        $tooltips = $assembler->buildNameIdentifierTooltips(
            $mets,
            '//mods:mods/mods:name[@type="personal"][mods:role/mods:roleTerm="aut"]',
            [
                'Institutionszugehörigkeit' => 'mods:affiliation',
                'ORCID' => 'mods:nameIdentifier[@type="ORCID"]',
                'GND-ID' => 'mods:nameIdentifier[@type="gnd"]',
            ]
        );

        $this->assertSame(['Institutionszugehörigkeit: Uni A, Uni B; ORCID: 0000-0001; GND-ID: GND1'], $tooltips);
    }

    public function testTooltipIsEmptyForNameWithoutData()
    {
        $assembler = new LandingPageAssembler();
        $mets = $this->metsFixture(
            '<mods:name type="corporate"><mods:role><mods:roleTerm>aut</mods:roleTerm></mods:role></mods:name>'
        );

        $tooltips = $assembler->buildNameIdentifierTooltips(
            $mets,
            '//mods:mods/mods:name[@type="corporate"]',
            ['GND-ID' => 'mods:nameIdentifier[@type="gnd"]']
        );

        $this->assertSame([''], $tooltips);
    }

    /**
     * #2051: an institution shows its identifiers in the same hover box as a
     * person, not in a native title="" tooltip.
     */
    public function testWrapWithTooltipPutsTextInHoverBoxSpan()
    {
        $assembler = new LandingPageAssembler();

        $this->assertSame(
            '<span class="has-ids">Uni<span class="affiliation" style="display:none;">GND-ID: 1</span></span>',
            $assembler->wrapWithTooltip('Uni', 'GND-ID: 1')
        );
    }

    public function testWrapWithTooltipKeepsValueWithoutTooltip()
    {
        $assembler = new LandingPageAssembler();

        $this->assertSame('Uni', $assembler->wrapWithTooltip('Uni', ''));
        $this->assertSame('Uni', $assembler->wrapWithTooltip('Uni', null));
        $this->assertSame('', $assembler->wrapWithTooltip('', 'GND-ID: 1'));
    }

    /**
     * Builds a minimal namespaced METS root wrapping the given mods:mods
     * inner content, matching what MetsDocument::getInstance() leaves on
     * ->mets (namespaces registered, mods:mods reachable via //mods:mods).
     */
    private function metsFixture(string $modsInner): \SimpleXMLElement
    {
        $xml = new \SimpleXMLElement(
            '<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3">'
            . '<mets:dmdSec><mets:mdWrap><mets:xmlData>'
            . '<mods:mods>' . $modsInner . '</mods:mods>'
            . '</mets:xmlData></mets:mdWrap></mets:dmdSec>'
            . '</mets:mets>'
        );
        MetsDocument::registerNamespaces($xml);
        return $xml;
    }

    /**
     * Migrated documents often bind the MODS namespace to "v3" or to no
     * prefix. xpath() results do not inherit the registration of their parent.
     *
     * @test
     * @dataProvider modsPrefixes
     */
    public function readsValuesOfAnyModsPrefix(string $open, string $close, string $xmlns)
    {
        $xml = simplexml_load_string(
            "<{$open}mods {$xmlns}=\"http://www.loc.gov/mods/v3\"><{$open}titleInfo>"
            . "<{$open}title>Titel</{$close}title></{$close}titleInfo></{$close}mods>"
        );
        $xml->registerXPathNamespace('mods', 'http://www.loc.gov/mods/v3');
        $nodes = $xml->xpath('//mods:titleInfo');

        $method = new \ReflectionMethod(LandingPageAssembler::class, 'firstXPathValue');
        $method->setAccessible(true);
        $assembler = (new \ReflectionClass(LandingPageAssembler::class))->newInstanceWithoutConstructor();

        $this->assertSame('Titel', $method->invoke($assembler, $nodes[0], 'mods:title'));
    }

    public function modsPrefixes(): array
    {
        return [
            'mods' => ['mods:', 'mods:', 'xmlns:mods'],
            'v3' => ['v3:', 'v3:', 'xmlns:v3'],
            'no prefix' => ['', '', 'xmlns'],
        ];
    }

    /**
     * A collected volume without a title starts its entry with the line break
     * that follows the title.
     */
    public function testLineBreaksAtTheStartOfAnEntryAreDropped()
    {
        $this->assertSame(
            '<dd>Verlag: Akad.-Verl. <br />Erscheinungsort: Berlin <br /></dd>',
            LandingPageAssembler::dropLeadingLineBreaks(
                '<dd><br />Verlag: Akad.-Verl. <br />Erscheinungsort: Berlin <br /></dd>'
            )
        );
        $this->assertSame(
            '<dd class="a">ISSN: 1</dd><dd>ISSN: 2</dd>',
            LandingPageAssembler::dropLeadingLineBreaks('<dd class="a"> <br /><br>ISSN: 1</dd><dd><br/>ISSN: 2</dd>')
        );

        $titled = '<dd><a href="/x">Titel</a><br />Verlag: V <br /></dd>';
        $this->assertSame($titled, LandingPageAssembler::dropLeadingLineBreaks($titled));
    }
}
