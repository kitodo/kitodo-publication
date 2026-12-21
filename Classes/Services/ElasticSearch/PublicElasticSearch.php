<?php
namespace EWW\Dpf\Services\ElasticSearch;

use Elasticsearch\Common\Exceptions\Missing404Exception;
use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Services\Api\InternalFormat;
use EWW\Dpf\Services\Sitemap\IdentifierScroller;
use Throwable;

class PublicElasticSearch extends ElasticSearch
{
    public function __construct()
    {
        parent::__construct();
        $this->indexName = $this->indexName . '_public';
        try {
            $this->initializePublicIndex($this->indexName);
        } catch (Throwable $e) {
            // Index creation failure is non-fatal if it already exists
        }
    }

    protected function initializePublicIndex(string $indexName): void
    {
        if ($this->client->indices()->exists(['index' => $indexName])) {
            return;
        }

        $this->client->indices()->create([
            'index' => $indexName,
            'body' => [
                'settings' => [
                    // 0 replicas on a single node, else the cluster stays yellow
                    'auto_expand_replicas' => '0-1',
                    'analysis' => [
                        'char_filter' => [
                            'strip_leading_punctuation' => [
                                'type' => 'pattern_replace',
                                'pattern' => '^[^\\p{L}\\p{N}]+',
                                'replacement' => '',
                            ],
                        ],
                        'normalizer' => [
                            'lowercase_normalizer' => [
                                'type' => 'custom',
                                'char_filter' => ['strip_leading_punctuation'],
                                'filter' => ['lowercase', 'asciifolding'],
                            ],
                        ],
                    ],
                ],
                'mappings' => [
                    '_source' => ['enabled' => true],
                    'properties' => [
                        'title' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer',
                                ],
                            ],
                        ],
                        'titleSort' => [
                            'type' => 'keyword',
                            'normalizer' => 'lowercase_normalizer',
                        ],
                        'state' => ['type' => 'keyword'],
                        'doctype' => ['type' => 'keyword'],
                        'year' => ['type' => 'integer'],
                        'persons' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer',
                                ],
                            ],
                        ],
                        'personsSort' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer',
                                ],
                            ],
                        ],
                        'collections' => ['type' => 'keyword'],
                        'hasFiles' => ['type' => 'keyword'],
                        'openAccess' => ['type' => 'keyword'],
                        'identifier' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer',
                                ],
                            ],
                        ],
                        'process_number' => ['type' => 'keyword'],
                        'objectIdentifier' => ['type' => 'keyword'],
                        'dateIssued' => ['type' => 'date', 'format' => 'yyyy-MM-dd'],
                        'embargoDate' => ['type' => 'date', 'format' => 'yyyy-MM-dd'],
                        'language' => ['type' => 'keyword'],
                        'volume' => ['type' => 'keyword'],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Returns the object identifiers of all documents in the public index.
     *
     * @return string[]
     */
    public function getAllObjectIdentifiers(): array
    {
        return (new IdentifierScroller($this->client, $this->indexName))->all();
    }

    /**
     * @return bool true when the entry was added or removed, false when it only changed or stayed absent
     */
    public function index(Document $document, $refresh = 'wait_for'): bool
    {
        $internalFormat = new InternalFormat($document->getXmlData());
        $mapper = new PublicDocumentMapper();
        $data = $mapper->map($document, $internalFormat);
        if ($data === null) {
            // The document is not public (any more), so drop an entry from an earlier release.
            return $this->deleteIfPresent(strtolower($document->getDocumentIdentifier()), $refresh);
        }
        $result = $this->client->index([
            'refresh' => $refresh,
            'index' => $this->getIndexName(),
            'id' => strtolower($document->getDocumentIdentifier()),
            'body' => $data,
        ]);
        return is_array($result) && ($result['result'] ?? '') === 'created';
    }

    /**
     * Indexes a batch into the public index.
     * Documents rejected by the mapper gate (non-active, suggestions, outside the
     * fulltext collection) are deleted from the index, so a stale entry cannot stay.
     *
     * @param Document[] $documents
     * @param string $refresh
     */
    public function indexBulk(array $documents, string $refresh = 'false'): void
    {
        $mapper = new PublicDocumentMapper();
        $body = [];
        foreach ($documents as $document) {
            $internalFormat = new InternalFormat($document->getXmlData());
            $data = $mapper->map($document, $internalFormat);
            foreach ($this->bulkLines(strtolower($document->getDocumentIdentifier()), $data) as $line) {
                $body[] = $line;
            }
        }
        if (!empty($body)) {
            $this->client->bulk(['refresh' => $refresh, 'body' => $body]);
        }
    }

    /**
     * Bulk lines for one document: index it when mapped, delete it when not.
     *
     * @param string $id
     * @param array|null $data Mapper result
     * @return array[]
     */
    protected function bulkLines(string $id, ?array $data): array
    {
        $target = ['_index' => $this->getIndexName(), '_id' => $id];
        if ($data === null) {
            return [['delete' => $target]];
        }
        return [['index' => $target], $data];
    }

    protected function deleteIfPresent(string $id, string $refresh): bool
    {
        try {
            $result = $this->client->delete([
                'refresh' => $refresh,
                'index' => $this->getIndexName(),
                'id' => $id,
            ]);
            return is_array($result) && ($result['result'] ?? '') === 'deleted';
        } catch (Missing404Exception $e) {
            // Not in the index, nothing to remove.
            return false;
        }
    }
}
