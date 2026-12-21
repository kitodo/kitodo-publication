<?php
namespace EWW\Dpf\Security;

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

use SimpleXMLElement;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Decides who may see a document outside the "fulltext" collection.
 *
 * Documents in the "fulltext" collection are public. Every other document is
 * served only to internal clients (IP list from the extension setting
 * "internalIps") or to a caller with a valid preview token.
 */
class CollectionAccess
{
    const PUBLIC_COLLECTION = 'fulltext';

    /**
     * True when the METS lists the "fulltext" collection for the document itself.
     * New documents keep their collections in the MODS extension, migrated ones
     * in the techMD section. A host relatedItem has its own extension and is
     * not matched by either path.
     */
    public static function isFulltext(SimpleXMLElement $mets): bool
    {
        $mets->registerXPathNamespace('mods', 'http://www.loc.gov/mods/v3');
        $mets->registerXPathNamespace('slub', 'http://slub-dresden.de/');
        $mets->registerXPathNamespace('mets', 'http://www.loc.gov/METS/');
        $collections = $mets->xpath(
            '//mods:mods/mods:extension/slub:info/slub:collections/slub:collection'
            . ' | //mets:techMD//slub:info/slub:collections/slub:collection'
        );
        if (!is_array($collections)) {
            return false;
        }
        foreach ($collections as $collection) {
            if (trim((string)$collection) === self::PUBLIC_COLLECTION) {
                return true;
            }
        }
        return false;
    }

    public static function isFulltextXml(string $metsXml): bool
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $mets = simplexml_load_string($metsXml);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($mets === false) {
            return false;
        }
        return self::isFulltext($mets);
    }

    /**
     * @param string $clientIp Address of the caller
     * @param string $allowedIps Comma separated addresses and CIDR ranges
     */
    public static function isInternalClient(string $clientIp, string $allowedIps): bool
    {
        $allowedIps = trim($allowedIps);
        if ($clientIp === '' || $allowedIps === '') {
            return false;
        }
        // A wildcard or an all-addresses range would open the gate for everyone.
        foreach (GeneralUtility::trimExplode(',', $allowedIps, true) as $entry) {
            if ($entry === '*' || $entry === '0.0.0.0/0' || $entry === '::/0') {
                return false;
            }
        }
        return GeneralUtility::cmpIP($clientIp, $allowedIps);
    }

    public static function mayView(bool $fulltext, bool $internalClient, bool $validToken): bool
    {
        return $fulltext || $internalClient || $validToken;
    }

    /**
     * Which notice an internal viewer needs: the page is not what the public gets.
     *
     * @return string '' (public page), 'preview', 'ipOnly' or 'previewNotFulltext'
     */
    public static function internalNotice(bool $fulltext, bool $validToken): string
    {
        if ($fulltext && $validToken) {
            return 'preview';
        }
        if ($fulltext) {
            return '';
        }
        if ($validToken) {
            return 'previewNotFulltext';
        }
        return 'ipOnly';
    }

    /**
     * Address of the TCP peer. Forwarded-for headers are ignored on purpose,
     * unless TYPO3 itself is configured with trusted proxies.
     */
    public static function clientIp(): string
    {
        return (string)GeneralUtility::getIndpEnv('REMOTE_ADDR');
    }

    public static function currentClientIsInternal(): bool
    {
        try {
            $allowedIps = (string)GeneralUtility::makeInstance(ExtensionConfiguration::class)
                ->get('dpf', 'internalIps');
        } catch (Throwable $e) {
            return false;
        }
        return self::isInternalClient(self::clientIp(), $allowedIps);
    }
}
