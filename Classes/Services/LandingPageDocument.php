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
use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Domain\Repository\DocumentRepository;
use EWW\Dpf\Helper\XPath;
use Kitodo\Dlf\Common\Document;
use Kitodo\Dlf\Common\MetsDocument;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Object\ObjectManager;

/**
 * The document of a landing page, without a request to our own server.
 */
class LandingPageDocument
{
    /** @var array One result for all plugins of the page, also if there is no document */
    private static $documents = [];

    /**
     * @param mixed $address Unchecked value of tx_dlf[id]
     * @param array $settings plugin.tx_dpf.settings
     * @return MetsDocument|null
     */
    public static function get($address, array $settings)
    {
        $key = serialize($address);
        if (!array_key_exists($key, self::$documents)) {
            self::$documents[$key] = self::load($address, $settings);
        }
        return self::$documents[$key];
    }

    private static function load($address, array $settings)
    {
        $source = new MetsSource(
            (string)GeneralUtility::makeInstance(ClientConfigurationManager::class)->getFedoraHost(),
            $settings,
            GeneralUtility::makeInstance(ObjectManager::class)->get(DocumentRepository::class)
        );

        try {
            $metsXml = $source->forAddress($address);
        } catch (\Exception $e) {
            if ($e->getCode() >= 500) {
                // The parameters can contain a preview token
                GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)
                    ->error($e->getMessage(), ['address' => preg_replace('~[?#].*~s', '', $address)]);
            }
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = XPath::loadSimpleXml($metsXml);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            return null;
        }

        // The viewer can only create a document from an address that it fetches itself.
        // Its constructor takes the finished XML, but it is protected.
        $create = \Closure::bind(static function () use ($address, $xml) {
            return new MetsDocument($address, 0, $xml);
        }, null, Document::class);
        $document = $create();

        if (!$document->ready) {
            return null;
        }
        return $document;
    }
}
