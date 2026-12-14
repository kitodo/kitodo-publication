<?php
namespace EWW\Dpf\Tests\Unit\Services\ElasticSearch;

use Elasticsearch\Client;
use Elasticsearch\Namespaces\IndicesNamespace;
use EWW\Dpf\Services\ElasticSearch\ElasticSearch;
use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use PHPUnit\Framework\TestCase;

class IndexSettingsTest extends TestCase
{
    /**
     * A single node cluster can never assign a replica and stays yellow.
     *
     * @test
     * @dataProvider indexInitializers
     */
    public function newIndexExpandsReplicasWithTheNumberOfNodes(string $class, string $method)
    {
        $created = [];
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->method('exists')->willReturn(false);
        $indices->method('create')->willReturnCallback(function (array $params) use (&$created) {
            $created = $params;
            return [];
        });
        $client = $this->createMock(Client::class);
        $client->method('indices')->willReturn($indices);

        $search = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty($class, 'client');
        $property->setAccessible(true);
        $property->setValue($search, $client);
        $initialize = new \ReflectionMethod($class, $method);
        $initialize->setAccessible(true);
        $initialize->invoke($search, 'qucosa-test');

        $this->assertSame('0-1', $created['body']['settings']['auto_expand_replicas'] ?? null);
    }

    public function indexInitializers(): array
    {
        return [
            'backoffice index' => [ElasticSearch::class, 'initializeIndex'],
            'public index' => [PublicElasticSearch::class, 'initializePublicIndex'],
        ];
    }
}
