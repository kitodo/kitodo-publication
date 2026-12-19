<?php
namespace EWW\Dpf\Tests\Unit\Services\Sitemap;

use EWW\Dpf\Services\Sitemap\SitemapBuilder;
use PHPUnit\Framework\TestCase;

class SitemapBuilderTest extends TestCase
{
    public function testBuildsOneUrlPerIdentifier(): void
    {
        $xml = (new SitemapBuilder())->build(['qucosa-1', 'qucosa-2'], 'https://example.org');

        $doc = simplexml_load_string($xml);
        $doc->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $locs = array_map('strval', $doc->xpath('//s:url/s:loc'));

        $this->assertSame(
            ['https://example.org/landing-page/qucosa-1', 'https://example.org/landing-page/qucosa-2'],
            $locs
        );
    }

    public function testTrimsTrailingSlashFromBaseUrl(): void
    {
        $xml = (new SitemapBuilder())->build(['qucosa-1'], 'https://example.org/');

        $this->assertStringContainsString('<loc>https://example.org/landing-page/qucosa-1</loc>', $xml);
    }

    public function testEscapesXmlSpecialCharacters(): void
    {
        $xml = (new SitemapBuilder())->build(['qucosa-1'], 'https://example.org/x?a=1&b=2');

        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString('x?a=1&amp;b=2/landing-page/qucosa-1', $xml);
    }

    public function testEmptyListGivesEmptyUrlset(): void
    {
        $xml = (new SitemapBuilder())->build([], 'https://example.org');

        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringNotContainsString('<url>', $xml);
    }

    public function testRefusesMoreThanFiftyThousandUrls(): void
    {
        $this->expectException(\LengthException::class);

        (new SitemapBuilder())->build(array_fill(0, 50001, 'qucosa-1'), 'https://example.org');
    }

    public function testEncodesUnsafeCharacters(): void
    {
        $xml = (new SitemapBuilder())->build(['qucosa-1', 'a b#c?d%e', 'ä'], 'https://example.org');

        $this->assertStringContainsString('/landing-page/qucosa-1</loc>', $xml);
        $this->assertStringContainsString('/landing-page/a%20b%23c%3Fd%25e</loc>', $xml);
        $this->assertStringContainsString('/landing-page/%C3%A4</loc>', $xml);
    }

    public function testSingleChunkGivesOneUrlsetFile(): void
    {
        $files = (new SitemapBuilder())->buildFiles(['qucosa-1'], 'https://example.org', 'sitemap.xml');

        $this->assertSame(['sitemap.xml'], array_keys($files));
        $this->assertStringContainsString('<urlset', $files['sitemap.xml']);
    }

    public function testManyUrlsAreSplitIntoPartsAndAnIndexWrittenLast(): void
    {
        $ids = [];
        for ($i = 0; $i < SitemapBuilder::MAX_URLS + 1; $i++) {
            $ids[] = 'qucosa-' . $i;
        }

        $files = (new SitemapBuilder())->buildFiles($ids, 'https://example.org/', 'sitemap.xml');

        $this->assertSame(['sitemap-1.xml', 'sitemap-2.xml', 'sitemap.xml'], array_keys($files));
        $this->assertSame(SitemapBuilder::MAX_URLS, substr_count($files['sitemap-1.xml'], '<url>'));
        $this->assertSame(1, substr_count($files['sitemap-2.xml'], '<url>'));
        $this->assertStringContainsString('<sitemapindex', $files['sitemap.xml']);
        $this->assertStringContainsString('<loc>https://example.org/sitemap-1.xml</loc>', $files['sitemap.xml']);
        $this->assertStringContainsString('<loc>https://example.org/sitemap-2.xml</loc>', $files['sitemap.xml']);
    }

    public function testNoIdentifiersGivesNoFiles(): void
    {
        $this->assertSame([], (new SitemapBuilder())->buildFiles([], 'https://example.org', 'sitemap.xml'));
    }
}
