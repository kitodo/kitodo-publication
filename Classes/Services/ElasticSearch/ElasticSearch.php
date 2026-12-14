<?php

namespace EWW\Dpf\Services\ElasticSearch;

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

use DateTime;
use Elasticsearch\Client;
use Elasticsearch\ClientBuilder;
use Elasticsearch\Common\Exceptions\Curl\CouldNotConnectToHost;
use Elasticsearch\Common\Exceptions\Curl\CouldNotResolveHostException;
use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Domain\Model\FrontendUser;
use EWW\Dpf\Domain\Repository\FrontendUserRepository;
use EWW\Dpf\Domain\Workflow\DocumentWorkflow;
use EWW\Dpf\Exceptions\ElasticSearchConnectionErrorException;
use EWW\Dpf\Exceptions\ElasticSearchMissingConfigurationException;
use EWW\Dpf\Services\Api\InternalFormat;
use Exception;
use Throwable;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Object\ObjectManager;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

class ElasticSearch
{
    /**
     * @var ClientConfigurationManager
     */
    protected $clientConfigurationManager;

    /**
     * @var Client
     */
    protected $client;

    protected $server;

    protected $port;

    protected $indexName;

    protected $results;


    /**
     * elasticsearch client constructor
     * @throws ElasticSearchMissingConfigurationException
     * @throws ElasticSearchConnectionErrorException
     */
    public function __construct()
    {
        $objectManager = GeneralUtility::makeInstance(ObjectManager::class);
        $this->clientConfigurationManager = $objectManager->get(ClientConfigurationManager::class);

        $this->server = $this->clientConfigurationManager->getElasticSearchHost();
        if (empty($this->server)) {
            throw new ElasticSearchMissingConfigurationException('Missing search server host.');
        }

        $this->port = $this->clientConfigurationManager->getElasticSearchPort();
        if (empty($this->port)) {
            throw new ElasticSearchMissingConfigurationException('Missing search server port.');
        }

        $this->indexName = $this->clientConfigurationManager->getElasticSearchIndexName();
        if (empty($this->indexName)) {
            throw new ElasticSearchMissingConfigurationException('Missing search index name.');
        }

        $clientBuilder = ClientBuilder::create();
        $clientBuilder->setHosts([$this->server . ':' . $this->port]);
        $this->client = $clientBuilder->build();

        try {
            $this->initializeIndex($this->indexName);
        } catch (Throwable $e) {
            $message = LocalizationUtility::translate('elasticsearch.notRunning','dpf');
            throw new ElasticSearchConnectionErrorException($message);
        }
    }

    /**
     * @return string|null
     */
    protected function getIndexName()
    {
        return $this->indexName;
    }

    /**
     * Creates an index named by $indexName if it doesn't exist.
     *
     * @param $indexName
     */
    protected function initializeIndex($indexName)
    {
        $paramsIndex = [
            'index' => $indexName,
            'body' => [
                'settings' => [
                    // 0 replicas on a single node, else the cluster stays yellow
                    'auto_expand_replicas' => '0-1',
                    //'index.requests.cache.enable' => false,
                    'analysis' => [
                        'filter' => [
                            'ngram' => [
                                'type' => 'ngram',
                                'min_gram' => 3,
                                'max_gram' => 3,
                                'token_chars' => [
                                    'letter',
                                    'digit'
                                ],
                            ]
                        ],
                        'analyzer' => [
                            'keyword_lowercase' => [
                                'tokenizer' => 'keyword',
                                'filter' => ['lowercase']
                            ]
                        ],
                        'normalizer' => [
                            'lowercase_normalizer' => [
                                'type' => 'custom',
                                'char_filter' => [],
                                'filter' => [
                                    'lowercase',
                                    'asciifolding'
                                ]
                            ]
                        ]
                    ]
                ],
                'mappings' => [
                    '_source' => [
                        'enabled' => true
                    ],
                    //'dynamic' => 'strict',
                    'properties' => [
                        'title' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer'
                                ]
                            ]
                        ],
                        'state' => [
                            'type' => 'keyword'
                        ],
                        'aliasState' => [
                            'type' => 'keyword'
                        ],
                        'year' => [
                            'type' => 'integer'
                        ],
                        'persons' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer'
                                ]
                            ]
                        ],
                        'personsSort' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer'
                                ]
                            ]
                        ],
                        'doctype' => [
                            'type' => 'keyword'
                        ],
                        'collections' => [
                            'type' => 'keyword'
                        ],
                        'hasFiles' => [
                            'type' => 'keyword'
                        ],
                        'creator' => [
                            'type' => 'keyword'
                        ],
                        'creatorRole' => [
                            'type' => 'keyword'
                        ],
                        'source' => [
                            'type' => 'text'
                        ],
                        'fobIdentifiers' => [
                            'type' => 'keyword'
                        ],
                        'personData' => [
                            //'enabled' => false,
                            'properties' => [
                                'name' => [
                                    'type' => 'keyword'
                                ],
                                'fobId' => [
                                    //'type' => 'keyword'
                                    'enabled' => false
                                ],
                                'index' => [
                                    //'type' => 'integer'
                                    'enabled' => false
                                ]
                            ]
                        ],
                        'affiliation' => [
                            'type' => 'text'
                        ],
                        'process_number' => [
                            'type' => 'keyword'
                        ],
                        'identifier' => [
                            'type' => 'text',
                            'fields' => [
                                'keyword' => [
                                    'type' => 'keyword',
                                    'normalizer' => 'lowercase_normalizer'
                                ]
                            ]
                        ],
                        'creationDate' => [
                            'type' =>  'date',
                            'format' =>  "yyyy-MM-dd"
                        ],
                        'dateIssued' => [
                            'type' =>  'date',
                            'format' =>  "yyyy-MM-dd"
                        ],
                        'embargoDate' => [
                            'type' =>  'date',
                            'format' =>  "yyyy-MM-dd"
                        ],
                        'project' => [
                            'type' => 'text'
                        ]
                    ]
                ]
            ]
        ];

        if (!$this->client->indices()->exists(['index' => $indexName])) {
            $this->client->indices()->create($paramsIndex);
        }
    }

    /**
     * Adds a document to the index.
     *
     * @param Document $document
     * @param string $refresh Setting to control when changes are made visible to search
     * @throws Exception
     */
    public function index(Document $document, $refresh = 'wait_for')
    {
        $this->client->index([
            'refresh' => $refresh,
            'index' => $this->getIndexName(),
            'id' => strtolower($document->getDocumentIdentifier()),
            'body' => $this->buildDocumentData($document),
        ]);
    }

    /**
     * Indexes a batch of documents using the ES bulk API.
     *
     * @param Document[] $documents
     * @param string $refresh
     */
    public function indexBulk(array $documents, string $refresh = 'false'): void
    {
        $body = [];
        foreach ($documents as $document) {
            $body[] = ['index' => [
                '_index' => $this->getIndexName(),
                '_id' => strtolower($document->getDocumentIdentifier()),
            ]];
            $body[] = $this->buildDocumentData($document);
        }
        if (!empty($body)) {
            $this->client->bulk(['refresh' => $refresh, 'body' => $body]);
        }
    }

    protected function buildDocumentData(Document $document): \stdClass
    {
        $internalFormat = new InternalFormat($document->getXmlData());

        $data = new \stdClass();
        $data->title[] = $document->getTitle();
        foreach ($internalFormat->getSearchTitles() as $searchTitle) {
            $data->title[] = $searchTitle;
        }

        $data->doctype          = $document->getDocumentType()->getName();
        $data->state            = $document->getState();
        $data->aliasState       = DocumentWorkflow::STATE_TO_ALIASSTATE_MAPPING[$document->getState()];
        $data->process_number   = $document->getProcessNumber();
        $data->objectIdentifier = $document->getObjectIdentifier();

        $data->identifier = [$document->getObjectIdentifier(), $document->getProcessNumber()];
        foreach ($internalFormat->getSearchIdentifiers() as $searchIdentifier) {
            $data->identifier[] = $searchIdentifier;
        }

        $this->buildCreatorSection($document, $data);

        $creationDate       = new DateTime($document->getCreationDate());
        $data->creationDate = $creationDate->format('Y-m-d');

        $notes        = $document->getNotes();
        $data->notes  = is_array($notes) ? $notes : [];
        $data->hasFiles = $document->hasFiles() ? true : false;

        $this->buildPersonSection($internalFormat->getPersons(), $data);

        $data->source      = $document->getSourceDetails();
        $data->collections = $internalFormat->getCollections();
        $data->universityCollection = $this->resolveUniversityCollection($data->collections ?: []);

        $embargoDate       = $document->getEmbargoDate();
        $data->embargoDate = ($embargoDate instanceof DateTime) ? $embargoDate->format('Y-m-d') : null;

        $data->originalSourceTitle = $internalFormat->getOriginalSourceTitle();
        $data->fobIdentifiers      = $internalFormat->getPersonFisIdentifiers();

        $dateIssued       = $internalFormat->getDateIssued();
        $data->dateIssued = $dateIssued ? date('Y-m-d', strtotime($dateIssued)) : null;

        $data->textType   = $internalFormat->getTextType();
        $data->openAccess = $internalFormat->getOpenAccessForSearch();
        $data->peerReview = $internalFormat->getPeerReviewForSearch();
        $data->license    = $internalFormat->getLicense();
        $data->publisher[] = $internalFormat->getPublishers();

        $data->searchYear  = $internalFormat->getSearchYear();
        $data->year        = $this->findFirstDocumentYear($internalFormat->getSearchYear());

        $data->project     = $internalFormat->getProjects();
        $data->language    = $internalFormat->getSearchLanguage();
        $data->corporation = $internalFormat->getSearchCorporation();

        return $data;
    }

    private function buildCreatorSection(Document $document, \stdClass $data): void
    {
        if ($document->getCreator()) {
            $data->creator = $document->getCreator();
            $objectManager = GeneralUtility::makeInstance(ObjectManager::class);
            $frontendUserRepository = $objectManager->get(FrontendUserRepository::class);
            /** @var FrontendUser $creatorFeUser */
            $creatorFeUser = $frontendUserRepository->findByUid($document->getCreator());
            if ($creatorFeUser) {
                $data->creatorRole = $creatorFeUser->getUserRole();
            } else {
                $data->creatorRole = '';
            }
        } else {
            $data->creator     = null;
            $data->creatorRole = '';
        }
    }

    private function buildPersonSection(array $persons, \stdClass $data): void
    {
        $fobIdentifiers = [];
        $personData     = [];
        foreach ($persons as $person) {
            $fobIdentifiers[]    = $person['fobId'];
            $personData[]        = $person;
            $data->persons[]     = $person['name'];
            $data->persons[]     = $person['fobId'];
            foreach ($person['affiliations'] as $affiliation) {
                $data->affiliation[] = $affiliation;
            }
        }
        $data->fobIdentifiers = $fobIdentifiers;
        $data->personData     = $personData;

        if (sizeof($persons) > 0 && array_key_exists('family', $persons[0])) {
            $data->personsSort = $persons[0]['family'];
        } else {
            $data->personsSort = '';
        }
    }

    private function resolveUniversityCollection(array $collections): bool
    {
        foreach ($collections as $collection) {
            if ($collection == $this->clientConfigurationManager->getUniversityCollection()) {
                return true;
            }
        }
        return false;
    }

    private function findFirstDocumentYear(array $years): string
    {
        foreach ($years as $year) {
            if (!empty($year)) {
                return (string) $year;
            }
        }
        return '';
    }


    /**
     * Deletes a document from the index
     *
     * @param string $identifier
     */
    public function delete($identifier)
    {
        try {

            $params = [
                'refresh' => 'wait_for',
                'index' => $this->getIndexName(),
                'id' => $identifier
            ];

            $this->client->delete($params);
        } catch (Exception $e) {
            $logger = GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__);
            $logger->warning(
                'Document could not be deleted from the index.',
                [
                    'Document identifier' => $identifier
                ]
            );
        }
    }


    /**
     * @param $identifier
     */
    public function getDocument($identifier)
    {
        $params = [
            'index' => $this->getIndexName(),
            'id'    => $identifier
        ];

        return $this->client->get($params);
    }


    /**
     * performs the
     * @param  array $query search query
     * @return array        result list
     */
    public function search($query, $type = null)
    {
        try {
            // define type and index
            if (empty($query['index'])) {
                $query['index'] = $this->getIndexName();
            }
            if (!empty($type)) {
                //$query['type'] = $type;
                // $query['type'] = $this->type;
            }

            // Search request
            $results = $this->client->search($query);

            //$this->hits = $results['hits']['total'];

            //$this->resultList = $results['hits'];

            $this->results = $results;

            return $this->results;
        } catch (CouldNotConnectToHost $exception) {
            throw new ElasticSearchConnectionErrorException("Could not connect to repository server.");
        } catch (CouldNotResolveHostException $exception) {
            throw new ElasticSearchConnectionErrorException("Could not connect to repository server.");
        }
    }

    /**
     * Get the results
     * @return mixed
     */
    public function getResults()
    {
        // return results from the last search request
        return $this->results;
    }
}
