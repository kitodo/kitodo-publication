<?php

namespace EWW\Dpf\Tests\Unit\Services\LandingPage;

use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use EWW\Dpf\Services\LandingPage\LandingPageAssembler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Every search client keeps its connections open until the end of the request. A page with 269
 * related documents reached the limit of 1024 open files and answered 500.
 */
class LandingPageAssemblerIndexClientTest extends TestCase
{
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        parent::tearDown();
    }

    public function testAllLookupsOfAPageShareOneSearchClient(): void
    {
        $index = $this->createMock(PublicElasticSearch::class);
        $index->expects($this->exactly(3))->method('getDocument')
            ->willReturn(['_source' => ['title' => ['Title'], 'volume' => '5']]);
        // Only the first request for an instance gets this client
        GeneralUtility::addInstance(PublicElasticSearch::class, $index);
        $assembler = (new ReflectionClass(LandingPageAssembler::class))->newInstanceWithoutConstructor();

        $this->assertSame('Title', $this->call($assembler, 'resolveTitleFromPublicIndex', 'local', 'qucosa-1')['title']);
        $this->assertSame('Title', $this->call($assembler, 'resolveTitleFromPublicIndex', 'local', 'qucosa-2')['title']);
        $this->assertSame('5', $this->call($assembler, 'resolveVolumeFromPublicIndex', 'qucosa-2'));
    }

    private function call(LandingPageAssembler $assembler, string $name, string ...$arguments)
    {
        $method = new \ReflectionMethod(LandingPageAssembler::class, $name);
        $method->setAccessible(true);
        return $method->invoke($assembler, ...$arguments);
    }
}
