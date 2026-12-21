<?php
namespace EWW\Dpf\Tests\Unit\Services\ElasticSearch;

use Elasticsearch\Client;
use Elasticsearch\Common\Exceptions\Missing404Exception;
use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use PHPUnit\Framework\TestCase;

/**
 * A document that leaves the public set (collection or state) must leave the
 * public index too. The mapper only returns null for it, so the index
 * writers have to delete the old entry themselves.
 */
class PublicElasticSearchSyncTest extends TestCase
{
    private function makeSearch(Client $client): PublicElasticSearch
    {
        $search = (new \ReflectionClass(PublicElasticSearch::class))->newInstanceWithoutConstructor();
        $clientProperty = new \ReflectionProperty(PublicElasticSearch::class, 'client');
        $clientProperty->setAccessible(true);
        $clientProperty->setValue($search, $client);
        $indexProperty = new \ReflectionProperty(PublicElasticSearch::class, 'indexName');
        $indexProperty->setAccessible(true);
        $indexProperty->setValue($search, 'qucosa-ubl_public');
        return $search;
    }

    private function call(PublicElasticSearch $search, string $method, array $arguments)
    {
        $reflection = new \ReflectionMethod(PublicElasticSearch::class, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs($search, $arguments);
    }

    /**
     * @test
     */
    public function deleteIfPresentRemovesTheEntryFromThePublicIndex()
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('delete')->with([
            'refresh' => 'wait_for',
            'index' => 'qucosa-ubl_public',
            'id' => 'ubl-26-1',
        ]);

        $this->call($this->makeSearch($client), 'deleteIfPresent', ['ubl-26-1', 'wait_for']);
    }

    /**
     * @test
     */
    public function deleteIfPresentIgnoresADocumentThatIsNotInTheIndex()
    {
        $client = $this->createMock(Client::class);
        $client->method('delete')->willThrowException(new Missing404Exception('not found'));

        $this->call($this->makeSearch($client), 'deleteIfPresent', ['ubl-26-1', 'wait_for']);

        $this->addToAssertionCount(1);
    }

    /**
     * @test
     */
    public function deleteIfPresentDoesNotHideOtherFailures()
    {
        $client = $this->createMock(Client::class);
        $client->method('delete')->willThrowException(new \RuntimeException('cluster down'));

        $this->expectException(\RuntimeException::class);
        $this->call($this->makeSearch($client), 'deleteIfPresent', ['ubl-26-1', 'wait_for']);
    }

    /**
     * @test
     */
    public function bulkLinesIndexAMappedDocument()
    {
        $lines = $this->call($this->makeSearch($this->createMock(Client::class)), 'bulkLines', [
            'ubl-26-1',
            ['title' => ['A']],
        ]);

        $this->assertSame([
            ['index' => ['_index' => 'qucosa-ubl_public', '_id' => 'ubl-26-1']],
            ['title' => ['A']],
        ], $lines);
    }

    /**
     * @test
     */
    public function bulkLinesDeleteAnUnmappedDocument()
    {
        $lines = $this->call($this->makeSearch($this->createMock(Client::class)), 'bulkLines', [
            'ubl-26-1',
            null,
        ]);

        $this->assertSame([
            ['delete' => ['_index' => 'qucosa-ubl_public', '_id' => 'ubl-26-1']],
        ], $lines);
    }

    /**
     * @test
     */
    public function deleteIfPresentReportsARemovedEntry()
    {
        $client = $this->createMock(Client::class);
        $client->method('delete')->willReturn(['result' => 'deleted']);

        $this->assertTrue($this->call($this->makeSearch($client), 'deleteIfPresent', ['ubl-26-1', 'wait_for']));
    }

    /**
     * @test
     */
    public function deleteIfPresentReportsNoChangeForAMissingEntry()
    {
        $client = $this->createMock(Client::class);
        $client->method('delete')->willThrowException(new Missing404Exception('not found'));

        $this->assertFalse($this->call($this->makeSearch($client), 'deleteIfPresent', ['ubl-26-1', 'wait_for']));
    }
}
