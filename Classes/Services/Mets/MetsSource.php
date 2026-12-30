<?php
declare(strict_types=1);

namespace EWW\Dpf\Services\Mets;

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

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Domain\Workflow\DocumentWorkflow;
use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use EWW\Dpf\Services\Identifier\Identifier;
use EWW\Dpf\Services\Storage\Fedora\ResourceTuple;
use EWW\Dpf\Services\Transformer\XSLTransformator;
use Exception;
use GuzzleHttp\Client;
use Throwable;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Provides the METS of a document to the API and to the landing page.
 *
 * The exceptions have an HTTP status as code if the reason is known.
 */
class MetsSource
{
    /** Seconds until a request to Fedora or to the METS service fails */
    const TIMEOUT = 90;

    /** @var DocumentRepository */
    private $documentRepository;

    /** @var ClientConfigurationManager */
    private $clientConfigurationManager;

    /** @var MetsCache */
    private $metsCache;

    public function __construct(
        DocumentRepository $documentRepository,
        ClientConfigurationManager $clientConfigurationManager,
        MetsCache $metsCache
    ) {
        $this->documentRepository = $documentRepository;
        $this->clientConfigurationManager = $clientConfigurationManager;
        $this->metsCache = $metsCache;
    }

    /**
     * METS of a remote or local document. The caller must check the collection
     * (CollectionAccess) before it shows the content to a visitor.
     *
     * @param string $qid Object identifier, process number or uid from the request
     * @param string $uriTemplate Address of the METS service with `$pid`
     * @param bool $validToken Whether the request has a valid preview token for this document
     * @throws Exception 404 if there is no such document, 403 if it is not active and has no token
     */
    public function forDocument(string $qid, string $uriTemplate, bool $validToken): string
    {
        $objectIdentifier = $this->resolveObjectIdentifier($qid);
        if ($objectIdentifier !== null) {
            $this->assertActive($this->state($objectIdentifier), $qid, $validToken);
            if ($uriTemplate === '') {
                throw new Exception('The setting api.metsDisseminationUri is empty', 500);
            }
            $uri = str_replace('$pid', rawurlencode($objectIdentifier), $uriTemplate);
            return $this->load($uri, $objectIdentifier);
        }

        $document = $this->documentRepository->findByIdentifier($qid);
        if ($document === null) {
            throw new Exception('Document not found', 404);
        }
        $this->assertActive((string)$document->getRemoteState(), $qid, $validToken);
        return (new XSLTransformator)->getTransformedOutputXML($document);
    }

    private function assertActive(string $state, string $qid, bool $validToken): void
    {
        if (!$validToken && $state !== DocumentWorkflow::REMOTE_STATE_ACTIVE) {
            throw new Exception(sprintf('Access to requested document %s is not permitted', $qid), 403);
        }
    }

    /**
     * @param string $uri Address of the METS
     * @param string $objectIdentifier Fedora object identifier
     * @return string METS XML, from the cache if possible
     * @throws Exception If the service does not answer with status 200
     */
    public function load(string $uri, string $objectIdentifier): string
    {
        return $this->metsCache->fetch($uri, $objectIdentifier, function () use ($uri): string {
            try {
                $response = (new Client())->get($uri, ['timeout' => self::TIMEOUT]);
            } catch (Throwable $exception) {
                throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
            }
            if ($response->getStatusCode() !== 200) {
                throw new Exception(
                    sprintf('Failed to load METS from %s: %s', $uri, $response->getReasonPhrase()),
                    $response->getStatusCode()
                );
            }
            return $response->getBody()->getContents();
        });
    }

    /**
     * Workflow state of a document in Fedora. Never cached, so that a withdrawn document is
     * refused at once.
     *
     * @return string One of DocumentWorkflow::REMOTE_STATE_*
     * @throws Exception If the state cannot be read
     */
    public function state(string $objectIdentifier): string
    {
        $uri = $this->resourcePath($objectIdentifier);
        $response = $this->fedoraClient()->get($uri, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Accept' => 'application/ld+json'
            ]
        ]);

        $remoteState = ResourceTuple::create($response->getBody()->getContents())->getValue('kp:state');
        if ($remoteState == NULL) {
            throw new Exception("Failed to read state property from remote resource `$uri`");
        }
        return $remoteState;
    }

    /**
     * Resolves a request qid to the Fedora objectIdentifier a remote action
     * must actually use to build request paths against Fedora/the METS
     * dissemination service. Returns null when the document is local (i.e.
     * not remote), so a single DB/ES lookup serves both the isRemote check
     * and the objectIdentifier resolution previously done separately.
     *
     * findByIdentifier() already accepts either a process number (e.g.
     * `UBL-25-667`) or an objectIdentifier (e.g. `qucosa-99227`), but Fedora
     * containers are only ever keyed by objectIdentifier. For freshly
     * created UBL documents these two happen to be the same string
     * (DocumentStorage::ingest() sets objectIdentifier = strtolower(process
     * number)), which is why passing a process number appeared to work -
     * but for any migrated document, where the two differ, using the raw
     * qid as a Fedora path 404s even though the state/embargo checks above
     * resolve it correctly via the DB.
     *
     * @param string $qid Request identifier (process number or objectIdentifier)
     * @return string|null The Fedora objectIdentifier to use for path building, or null if local
     */
    public function resolveObjectIdentifier(string $qid): ?string
    {
        $document = $this->documentRepository->findByIdentifier($qid);
        if ($document !== null) {
            return $document->getObjectIdentifier() ?: null;
        }
        // Not in DB — migrated documents have no DB row at all, so check the
        // public ES index before falling back.
        $resolved = $this->resolveViaPublicIndex($qid);
        if ($resolved !== null) {
            return $resolved;
        }
        // Not in DB or public index — fall back: numeric = local UID, anything else = remote Fedora PID
        return Identifier::isUid($qid) ? null : $qid;
    }

    /**
     * Resolves a process-number qid to its Fedora objectIdentifier via the
     * public ES index, for documents that have no local DB row at all
     * (migrated documents — see resolveObjectIdentifier()'s docblock).
     * DB-only lookups miss these entirely, which is what let a colliding
     * local test document win by default (see #processNumber collision
     * fix, 2026-08-24).
     *
     * @return string|null The objectIdentifier, or null if qid isn't a
     *   process number, nothing matched, or the index is unreachable.
     */
    private function resolveViaPublicIndex(string $qid): ?string
    {
        if (!Identifier::isProcessNumber($qid)) {
            return null;
        }
        try {
            $es = GeneralUtility::makeInstance(PublicElasticSearch::class);
            $result = $es->search([
                'body' => [
                    'query' => ['term' => ['process_number' => $qid]],
                    'size'  => 1,
                ],
            ]);
        } catch (Throwable $e) {
            return null;
        }
        return $result['hits']['hits'][0]['_source']['objectIdentifier'] ?? null;
    }

    /**
     * Return Fedora path to access a resource and it's attachment.
     *
     * @param string $qid Kitodo.Publication resource ID
     * @param string|null $attachment (Optional) Attachment ID
     * @return string Relative path to access the Fedora resource
     */
    public function resourcePath(string $qid, string $attachment = null): string
    {
        $root = $this->clientConfigurationManager->getFedoraRootContainer();
        // FIXME Make URI scheme configurable
        // Encode, because an identifier with a colon is read as host and port
        $resourceUri = "$root/" . rawurlencode($qid);
        if ($attachment !== null && $attachment !== '') {
            $resourceUri .= '/' . rawurlencode($attachment);
        }
        return $resourceUri;
    }

    /**
     * Returns a ready-to-use authenticated Fedora HTTP client
     * configured with host and REST endpoint base URI.
     *
     * @return Client Configured HTTP client.
     */
    public function fedoraClient(): Client
    {
        $cfgm = $this->clientConfigurationManager;
        $host = $cfgm->getFedoraHost();
        $endpoint = $cfgm->getFedoraEndpoint();
        // FIXME Make URI scheme configurable
        return new Client([
            'base_uri' => "http://$host/$endpoint/",
            'auth' => [$cfgm->getFedoraUser(), $cfgm->getFedoraPassword()]
        ]);
    }
}
