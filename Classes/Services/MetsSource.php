<?php
namespace EWW\Dpf\Services;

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
use EWW\Dpf\Helper\SlubInfoHelper;
use EWW\Dpf\Helper\XPath;
use EWW\Dpf\Security\PreviewToken;
use Exception;

/**
 * Reads the METS of a document from Redis, Fedora or, for a preview, from this extension.
 *
 * The exceptions have an HTTP status as code.
 */
class MetsSource
{
    private $fedoraBase;
    private $settings;
    private $documentRepository;

    /**
     * @param array $settings plugin.tx_dpf.settings
     * @param \EWW\Dpf\Domain\Repository\DocumentRepository $documentRepository
     */
    public function __construct(string $fedoraHost, array $settings, $documentRepository)
    {
        $this->fedoraBase = rtrim('http://' . $fedoraHost, '/');
        $this->settings = $settings;
        $this->documentRepository = $documentRepository;
    }

    /**
     * Read the document that an address of our API means. The address itself is never requested.
     * The server name in it does not matter, because all sites use the same repository.
     *
     * @param mixed $address Unchecked value from the request
     * @throws Exception
     */
    public function forAddress($address): string
    {
        list($qid, $action) = self::parse($address);
        $hasToken = PreviewToken::validate(PreviewToken::fromUrl($address), $qid);

        if ($action === 'preview' && ctype_digit($qid)) {
            if (!$hasToken) {
                throw new Exception('Forbidden', 403);
            }
            $metsXml = $this->preview($qid);
            if (!$metsXml) {
                throw new Exception('No such document', 404);
            }
            return $metsXml;
        }

        if ($action !== 'mets' || !SlubInfoHelper::isValidPid($qid)) {
            throw new Exception('Not an address of a document', 400);
        }
        if (!$hasToken) {
            $this->assertActive($qid);
        }
        return $this->mets($qid)[0];
    }

    /** @return string[] Document identifier and action, empty if the address has none */
    private static function parse($address): array
    {
        if (!is_string($address)) {
            return ['', ''];
        }
        // "https:/" with one slash: some clients shorten the address
        if (preg_match('~^https?:/{1,2}[^/?#]+(?:/[^?#]*)?/api/([^/?#]+)/(mets|preview)(?:[/?#&]|$)~D', $address, $parts)) {
            return [rawurldecode($parts[1]), $parts[2]];
        }
        parse_str((string)parse_url($address, PHP_URL_QUERY), $query);
        $qid = $query['tx_dpf']['qid'] ?? '';
        $action = $query['tx_dpf']['action'] ?? '';
        if (!is_string($qid) || !is_string($action)) {
            return ['', ''];
        }
        return [$qid, $action];
    }

    /**
     * @return string[] METS and "HIT" or "MISS" for the cache
     * @throws Exception
     */
    public function mets(string $pid): array
    {
        $cacheKey = 'mets:' . $pid;
        $redis = $this->redis();

        if ($redis !== null) {
            try {
                $cached = $redis->get($cacheKey);
                if ($cached !== false) {
                    return [$cached, 'HIT'];
                }
            } catch (\Throwable $e) {
                // Redis error, continue with Fedora
            }
        }

        $metsXml = $this->read(
            $this->fedoraBase . '/fedora/objects/' . $pid . '/methods/qucosa:SDef/getMETSDissemination?supplement=yes'
        );
        if ($metsXml === false) {
            throw new Exception('Error while fetching METS content', 500);
        }

        if ($redis !== null) {
            try {
                $redis->set($cacheKey, $metsXml, (int)($this->settings['metsCacheTtl'] ?? 86400));
            } catch (\Throwable $e) {
                // Redis error, the answer is only not cached
            }
        }

        return [$metsXml, 'MISS'];
    }

    /** @throws Exception if the document is inactive, deleted or missing */
    public function assertActive(string $pid)
    {
        $state = $this->objectState($pid);

        if ($state === null) {
            throw new Exception('Cannot obtain object state', 500);
        }
        if ($state === 'I') {
            throw new Exception('Forbidden', 403);
        }
        if ($state === 'D') {
            throw new Exception('Not Found', 404);
        }
    }

    /** @return string|null METS of a document in this extension */
    public function preview(string $uid)
    {
        $document = $this->documentRepository->findByUid((int)$uid);
        if (!$document) {
            return null;
        }

        $exporter = new MetsExporter();
        $exporter->setFileData($document->getCurrentFileData());
        $exporter->setMods($document->getXmlData());
        $exporter->setSlubInfo($document->getSlubInfoData());

        if (empty($document->getObjectIdentifier())) {
            $exporter->setObjId($document->getUid());
        } else {
            $exporter->setObjId($document->getObjectIdentifier());
        }

        $exporter->buildMets();
        return $exporter->getMetsData();
    }

    /** @return \Redis|null Connection to the document cache, null if there is none */
    public function redis()
    {
        $timeout = 1.0;
        if (isset($this->settings['redisConnectTimeout']) && $this->settings['redisConnectTimeout'] !== '') {
            $timeout = (float)$this->settings['redisConnectTimeout'];
        }

        try {
            $redis = new \Redis();
            $connected = $redis->connect(
                ($this->settings['redisHost'] ?? '') ?: '127.0.0.1',
                (int)($this->settings['redisPort'] ?? 0) ?: 6379,
                $timeout
            );
            if ($connected) {
                $redis->select((int)($this->settings['redisDatabase'] ?? 4));
                return $redis;
            }
        } catch (\Throwable $e) {
            // Redis extension missing, server not available or error
        }

        return null;
    }

    /** @return string|null */
    private function objectState(string $pid)
    {
        $profile = $this->read($this->fedoraBase . '/fedora/objects/' . $pid . '?format=XML');
        if ($profile === false) {
            return null;
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        if (!XPath::loadXml($dom, $profile)) {
            return null;
        }
        $state = $dom->getElementsByTagName('objState')->item(0);
        if ($state === null) {
            return null;
        }
        return $state->nodeValue;
    }

    /**
     * @return string|false
     * @throws Exception if Fedora says that there is no such document
     */
    protected function read(string $url)
    {
        $context = stream_context_create(['http' => ['timeout' => 90]]);
        $http_response_header = []; // PHP does not set it if there is no answer
        // @ because PHP warns for every 404
        $content = @file_get_contents($url, false, $context);
        if ($content === false && SlubInfoHelper::isNotFound($http_response_header)) {
            throw new Exception('No such document', 404);
        }
        return $content;
    }
}
