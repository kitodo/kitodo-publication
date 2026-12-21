<?php
namespace EWW\Dpf\Tests\Unit\Services\Sitemap;

use EWW\Dpf\Services\Sitemap\SitemapRefresher;
use PHPUnit\Framework\TestCase;

class SitemapRefresherTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sitemap-refresher-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testWritesAllIdentifiersAsLandingPageUrls(): void
    {
        $files = (new SitemapRefresher())->write(['ubl-1', 'ubl-2'], 'https://example.org', $this->dir . '/sitemap.xml');

        $this->assertSame(['sitemap.xml'], array_keys($files));
        $xml = file_get_contents($this->dir . '/sitemap.xml');
        $this->assertSame(2, substr_count($xml, '<loc>'));
        $this->assertStringContainsString('https://example.org/landing-page/ubl-2', $xml);
    }

    public function testAnEmptyListReplacesTheOldFileWithAnEmptyUrlset(): void
    {
        file_put_contents($this->dir . '/sitemap.xml', '<urlset><url><loc>old</loc></url></urlset>');

        (new SitemapRefresher())->write([], 'https://example.org', $this->dir . '/sitemap.xml');

        $xml = file_get_contents($this->dir . '/sitemap.xml');
        $this->assertSame(0, substr_count($xml, '<loc>'));
        $this->assertStringContainsString('<urlset', $xml);
    }

    public function testRemovesPartFilesOfAnEarlierRun(): void
    {
        file_put_contents($this->dir . '/sitemap-2.xml', 'stale');

        (new SitemapRefresher())->write(['ubl-1'], 'https://example.org', $this->dir . '/sitemap.xml');

        $this->assertFileNotExists($this->dir . '/sitemap-2.xml');
    }
}
