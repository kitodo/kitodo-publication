<?php
namespace EWW\Dpf\Services\Sitemap;

use Elasticsearch\Client;

/**
 * Reads the object identifiers of all documents in an index.
 */
class IdentifierScroller
{
    const KEEP_ALIVE = '2m';

    /** @var Client */
    private $client;

    /** @var string */
    private $index;

    public function __construct(Client $client, string $index)
    {
        $this->client = $client;
        $this->index = $index;
    }

    /**
     * @return string[]
     * @throws \RuntimeException when Elasticsearch gives no scroll id
     */
    public function all(): array
    {
        $identifiers = [];
        $scrollId = null;
        try {
            $response = $this->client->search([
                'index' => $this->index,
                'scroll' => self::KEEP_ALIVE,
                'size' => 1000,
                'body' => [
                    '_source' => ['objectIdentifier'],
                    'query' => ['match_all' => new \stdClass()],
                    'sort' => ['objectIdentifier'],
                ],
            ]);
            while (true) {
                if (!isset($response['_scroll_id'])) {
                    throw new \RuntimeException('Elasticsearch response has no _scroll_id.');
                }
                $scrollId = $response['_scroll_id'];
                if (empty($response['hits']['hits'])) {
                    break;
                }
                foreach ($response['hits']['hits'] as $hit) {
                    if (!empty($hit['_source']['objectIdentifier'])) {
                        $identifiers[] = $hit['_source']['objectIdentifier'];
                    }
                }
                $response = $this->client->scroll(['scroll_id' => $scrollId, 'scroll' => self::KEEP_ALIVE]);
            }
        } finally {
            $this->clearScroll($scrollId);
        }
        return $identifiers;
    }

    /**
     * A failed cleanup must not hide the result or the original error.
     * The scroll context expires by itself after KEEP_ALIVE.
     */
    private function clearScroll(?string $scrollId): void
    {
        if ($scrollId === null) {
            return;
        }
        try {
            $this->client->clearScroll(['scroll_id' => $scrollId]);
        } catch (\Throwable $e) {
            error_log('dpf sitemap: could not clear scroll: ' . $e->getMessage());
        }
    }
}
