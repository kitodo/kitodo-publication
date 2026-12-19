<?php
namespace EWW\Dpf\Tests\Unit\Services\Sitemap;

use EWW\Dpf\Services\Sitemap\SitemapFileWriter;
use PHPUnit\Framework\TestCase;

class SitemapFileWriterTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sitemap-writer-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testReplacesExistingFileAndLeavesNoTempFile(): void
    {
        file_put_contents($this->dir . '/sitemap.xml', 'old');

        (new SitemapFileWriter())->write($this->dir . '/sitemap.xml', 'new');

        $this->assertSame('new', file_get_contents($this->dir . '/sitemap.xml'));
        $this->assertSame([$this->dir . '/sitemap.xml'], glob($this->dir . '/*'));
    }

    public function testWrittenFileIsWorldReadable(): void
    {
        (new SitemapFileWriter())->write($this->dir . '/sitemap.xml', 'x');

        $this->assertSame('0644', substr(sprintf('%o', fileperms($this->dir . '/sitemap.xml')), -4));
    }

    public function testMissingDirectoryThrowsAndLeavesNothingBehind(): void
    {
        try {
            (new SitemapFileWriter())->write($this->dir . '/missing/sitemap.xml', 'new');
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame([], glob($this->dir . '/*'));
        }
    }

    public function testRemoveStalePartsKeepsOnlyListedFiles(): void
    {
        foreach (['sitemap.xml', 'sitemap-1.xml', 'sitemap-2.xml', 'sitemap-3.xml', 'sitemap-extra.xml', 'other.xml'] as $name) {
            file_put_contents($this->dir . '/' . $name, 'x');
        }

        (new SitemapFileWriter())->removeStaleParts($this->dir, 'sitemap.xml', ['sitemap-1.xml', 'sitemap.xml']);

        $left = array_map('basename', glob($this->dir . '/*'));
        sort($left);
        $this->assertSame(['other.xml', 'sitemap-1.xml', 'sitemap-extra.xml', 'sitemap.xml'], $left);
    }
}
