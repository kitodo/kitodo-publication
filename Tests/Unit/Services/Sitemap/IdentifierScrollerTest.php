<?php
namespace EWW\Dpf\Tests\Unit\Services\Sitemap;

use Elasticsearch\Client;
use EWW\Dpf\Services\Sitemap\IdentifierScroller;
use PHPUnit\Framework\TestCase;

class IdentifierScrollerTest extends TestCase
{
    private function page(array $ids, string $scrollId = 's1'): array
    {
        $hits = [];
        foreach ($ids as $id) {
            $hits[] = ['_source' => ['objectIdentifier' => $id]];
        }
        return ['_scroll_id' => $scrollId, 'hits' => ['hits' => $hits]];
    }

    public function testCollectsAllPagesAndClearsTheScroll(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('search')->willReturn($this->page(['qucosa-1', 'qucosa-2']));
        $client->method('scroll')->willReturnOnConsecutiveCalls($this->page(['qucosa-3']), $this->page([]));
        $client->expects($this->once())->method('clearScroll')->with(['scroll_id' => 's1']);

        $this->assertSame(
            ['qucosa-1', 'qucosa-2', 'qucosa-3'],
            (new IdentifierScroller($client, 'idx_public'))->all()
        );
    }

    public function testEmptyIndexGivesEmptyListAndClearsTheScroll(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('search')->willReturn($this->page([]));
        $client->expects($this->once())->method('clearScroll');

        $this->assertSame([], (new IdentifierScroller($client, 'idx_public'))->all());
    }

    public function testMissingScrollIdThrowsClearly(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('search')->willReturn(['hits' => ['hits' => [['_source' => ['objectIdentifier' => 'qucosa-1']]]]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('_scroll_id');

        (new IdentifierScroller($client, 'idx_public'))->all();
    }

    public function testClearsTheScrollWhenALaterPageFails(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('search')->willReturn($this->page(['qucosa-1']));
        $client->method('scroll')->willThrowException(new \RuntimeException('boom'));
        $client->expects($this->once())->method('clearScroll');

        $this->expectException(\RuntimeException::class);

        (new IdentifierScroller($client, 'idx_public'))->all();
    }

    public function testFailingClearScrollDoesNotLoseTheResult(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('search')->willReturn($this->page(['qucosa-1']));
        $client->method('scroll')->willReturn($this->page([]));
        $client->method('clearScroll')->willThrowException(new \RuntimeException('404 scroll expired'));

        $this->assertSame(['qucosa-1'], (new IdentifierScroller($client, 'idx_public'))->all());
    }
}
