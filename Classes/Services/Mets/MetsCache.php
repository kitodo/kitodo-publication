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

use DOMDocument;
use DOMXPath;
use Throwable;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Keeps the METS of remote documents, so that many visitors do not all reach Fedora.
 *
 * The METS of a document also describes related documents. Each entry therefore has tags
 * for its own identifiers and for the identifiers it lists, and a change of one document
 * also clears the entries that depend on it.
 *
 * Every cache error only means that the METS is loaded from the service.
 */
class MetsCache implements SingletonInterface
{
    const NAME = 'dpf_mets';

    /**
     * Seconds after a change in which affected entries are not stored. The relations reach
     * the triple store later than the METS reaches Fedora.
     */
    const PAUSE = 600;

    /** @var FrontendInterface|null */
    private $cache;

    public function __construct(FrontendInterface $cache = null)
    {
        $this->cache = $cache;
    }

    /**
     * @param string $uri Address of the METS
     * @param string $objectIdentifier Fedora object identifier of the document
     * @param callable $load Loads the METS from the address, throws an exception on failure
     * @return string METS XML
     */
    public function fetch(string $uri, string $objectIdentifier, callable $load): string
    {
        $key = sha1($uri);
        try {
            $cached = $this->cache()->get($key);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        } catch (Throwable $exception) {
            $this->log('METS cache cannot be read', $exception);
        }

        $metsXml = $load();

        try {
            $this->store($key, $objectIdentifier, $metsXml);
        } catch (Throwable $exception) {
            $this->log('METS cannot be cached', $exception);
        }
        return $metsXml;
    }

    /**
     * Clear everything that depends on a changed document: its own entries, the entries that
     * list it, and the entries of the documents it refers to.
     *
     * @param string[] $identifiers Object identifier and process number of the document
     * @param string $metsXml New METS of the document
     */
    public function clearFor(array $identifiers, string $metsXml): void
    {
        try {
            $found = self::identifiersIn($metsXml);
            $own = self::hashes(array_merge($identifiers, $found['own']));
            $linked = self::hashes($found['linked']);

            // First the marks: an answer that is on its way right now must not be stored afterwards
            foreach ($own as $hash) {
                $this->cache()->set("changed_$hash", '1', [], self::PAUSE);
            }
            foreach ($linked as $hash) {
                $this->cache()->set("referred_$hash", '1', [], self::PAUSE);
            }

            foreach ($own as $hash) {
                $this->cache()->flushByTag("own_$hash");
                $this->cache()->flushByTag("lists_$hash");
            }
            foreach ($linked as $hash) {
                $this->cache()->flushByTag("own_$hash");
            }
        } catch (Throwable $exception) {
            $this->log('METS cache cannot be cleared for ' . implode(', ', $identifiers), $exception);
        }
    }

    private function store(string $key, string $objectIdentifier, string $metsXml): void
    {
        $found = self::identifiersIn($metsXml);
        if ($found['own'] === []) {
            return;
        }
        $own = self::hashes(array_merge([$objectIdentifier], $found['own']));
        $listed = self::hashes($found['linked']);

        $tags = [];
        foreach ($own as $hash) {
            if ($this->cache()->has("changed_$hash") || $this->cache()->has("referred_$hash")) {
                return;
            }
            $tags[] = "own_$hash";
        }
        foreach ($listed as $hash) {
            if ($this->cache()->has("changed_$hash")) {
                return;
            }
            $tags[] = "lists_$hash";
        }
        $this->cache()->set($key, $metsXml, $tags);
    }

    /**
     * @return array{own: string[], linked: string[]} Both empty if the text is not a METS document
     */
    private static function identifiersIn(string $metsXml): array
    {
        $found = ['own' => [], 'linked' => []];
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $metsXml !== '' && $dom->loadXML($metsXml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $found;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('mets', 'http://www.loc.gov/METS/');
        $xpath->registerNamespace('mods', 'http://www.loc.gov/mods/v3');
        $queries = [
            'own' => '/mets:mets/@OBJID | //mods:mods/mods:identifier',
            'linked' => '//mods:relatedItem/mods:identifier',
        ];
        foreach ($queries as $group => $query) {
            foreach ($xpath->query($query) as $node) {
                $found[$group][] = $node->nodeValue;
            }
        }
        return $found;
    }

    /**
     * @param string[] $identifiers
     * @return string[] Unique hashes, because a tag must not contain a colon
     */
    private static function hashes(array $identifiers): array
    {
        $hashes = [];
        foreach ($identifiers as $identifier) {
            $identifier = strtolower(trim((string)$identifier));
            // Related documents can be listed with their Fedora address
            if (preg_match('~^https?://.+/rest/.*?([^/]+)/?$~', $identifier, $match)) {
                $identifier = $match[1];
            }
            if ($identifier !== '') {
                $hashes[] = sha1($identifier);
            }
        }
        return array_values(array_unique($hashes));
    }

    private function cache(): FrontendInterface
    {
        if ($this->cache === null) {
            $this->cache = GeneralUtility::makeInstance(CacheManager::class)->getCache(self::NAME);
        }
        return $this->cache;
    }

    private function log(string $message, Throwable $exception): void
    {
        GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)
            ->warning($message . ': ' . $exception->getMessage());
    }
}
