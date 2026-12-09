<?php
namespace EWW\Dpf\Updates;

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

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Brings the landing page rows in tx_dpf_metadata of a system that never
 * ran the landing page configuration work (e.g. production) to the state of
 * the reference system, so the later wizards of this batch find the rows they
 * expect instead of silently doing nothing.
 *
 * Adds the rows that only exist on the reference system and sets the
 * hidden flag, xpath and wrap of rows that were adjusted there by hand. Rows
 * are matched by index_name, language and overlay flag, never by uid. A row
 * that is missing or matches more than once is left alone. Only columns that
 * differ are written, so a second run changes nothing.
 *
 * Register this wizard before the other wizards of the batch.
 */
class AlignLandingPageMetadataBaselineUpdate extends AbstractMetadataRowUpdate
{
    private const COLUMNS = [
        'label', 'wrap', 'is_listed', 'is_sortable', 'format', 'format_type',
        'xpath', 'xpath_sorting', 'default_value', 'hidden',
    ];

    /** Rows that exist on the reference system only. */
    private const INSERTS = [
        [
            'index_name' => "genre",
            'sys_language_uid' => 0,
            'sorting' => 117510,
            'label' => "Publikationstyp",
            'wrap' => "",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "0",
            'format_type' => "",
            'xpath' => "./mods:genre",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "0",
        ],
        [
            'index_name' => "openaccess_type",
            'sys_language_uid' => 0,
            'sorting' => 117520,
            'label' => "Open-Access-Variante",
            'wrap' => "",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "0",
            'format_type' => "",
            'xpath' => "./mods:relatedItem[@type=\"otherversion\"]/mods:extension/slub:info/slub:openaccesstype",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "0",
        ],
        [
            'index_name' => "access_status_version",
            'sys_language_uid' => 0,
            'sorting' => 117530,
            'label' => "Zugangsstatus (Version)",
            'wrap' => "",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "0",
            'format_type' => "",
            'xpath' => "./mods:relatedItem[@type=\"otherversion\"]/mods:accessCondition[@type=\"use and reproduction\"]/@xlink:href",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "0",
        ],
        [
            'index_name' => "place_of_publication",
            'sys_language_uid' => 0,
            'sorting' => 104193,
            'label' => "Erscheinungsort",
            'wrap' => "key.wrap = <dt>|</dt>\r\nvalue.required = 1\r\nvalue.wrap = <dd>|</dd>",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "1",
            'format_type' => "MODS",
            'xpath' => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"publication\"]/mods:place/mods:placeTerm",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "0",
        ],
        [
            'index_name' => "place_of_publication_host",
            'sys_language_uid' => 0,
            'sorting' => 117550,
            'label' => "Erscheinungsort (Quelle)",
            'wrap' => "key.wrap = <dt>|</dt>\r\nvalue.required = 1\r\nvalue.wrap = <dd>|</dd>",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "1",
            'format_type' => "MODS",
            'xpath' => "./mods:relatedItem[@type=\"host\"]/mods:originInfo[@eventType=\"publication\"]/mods:place/mods:placeTerm",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "1",
        ],
        [
            'index_name' => "peer_review",
            'sys_language_uid' => 0,
            'sorting' => 117560,
            'label' => "Peer Review",
            'wrap' => "key.wrap = <dt>|</dt>\nvalue.required = 1\nvalue.wrap = <dd>|</dd>",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "1",
            'format_type' => "MODS",
            'xpath' => "./mods:relatedItem[@type=\"otherversion\"]/mods:extension/slub:info/slub:peerReview",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "0",
        ],
        [
            'index_name' => "version_bibliographic",
            'sys_language_uid' => 0,
            'sorting' => 117570,
            'label' => "Version (bibliografisch)",
            'wrap' => "",
            'is_listed' => "0",
            'is_sortable' => "0",
            'format' => "0",
            'format_type' => "",
            'xpath' => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"production\"]/mods:edition",
            'xpath_sorting' => "",
            'default_value' => "",
            'hidden' => "0",
        ],
    ];

    /** Columns that differ between the reference system and a system without the batch. */
    private const UPDATES = [
        [
            'index_name' => "type",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "wrap" => "key.wrap = <dt class=\"doctype\">|</dt>\r\nvalue.required = 1\r\nvalue.append = TEXT\r\nvalue.append.value = {field:document_type}\r\nvalue.append.insertData = 1\r\nvalue.append.if.isTrue.field = document_type\r\nvalue.append.noTrimWrap = |: ||\r\nvalue.wrap3 = <dd class=\"doctype\">|</dd>",
            ],
        ],
        [
            'index_name' => "corporation_grantor",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:name[@type=\"corporate\"][mods:role/mods:roleTerm=\"dgg\"]/mods:namePart",
            ],
        ],
        [
            'index_name' => "university_publisher",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"publication\"]/mods:publisher",
            ],
        ],
        [
            'index_name' => "corporation_publisher",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"publication\"]/mods:publisher",
            ],
        ],
        [
            'index_name' => "corporation_grantor",
            'sys_language_uid' => 1,
            'overlay' => true,
            'set' => [
                "xpath" => "./mods:name[@type=\"corporate\"][@displayLabel=\"mapping-hack-university\"]/mods:namePart",
            ],
        ],
        [
            'index_name' => "corporation_publisher",
            'sys_language_uid' => 1,
            'overlay' => true,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"publication\"]/mods:publisher",
            ],
        ],
        [
            'index_name' => "classification_swd",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "hidden" => "1",
            ],
        ],
        [
            'index_name' => "classification_swd",
            'sys_language_uid' => 1,
            'overlay' => true,
            'set' => [
                "hidden" => "1",
            ],
        ],
        [
            'index_name' => "researchData_url4",
            'sys_language_uid' => 1,
            'overlay' => true,
            'set' => [
                "wrap" => "key.wrap = <dt>|</dt>\nvalue.required = 1\nvalue.wrap = <dd>|</dd>",
            ],
        ],
        [
            'index_name' => "researchData_url4",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "wrap" => "key.wrap = <dt>|</dt>\nvalue.required = 1\nvalue.wrap = <dd>|</dd>",
            ],
        ],
        [
            'index_name' => "researchData_url3",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "wrap" => "key.wrap = <dt>|</dt>\nvalue.required = 1\nvalue.wrap = <dd>|</dd>",
            ],
        ],
        [
            'index_name' => "researchData_url2",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "wrap" => "key.wrap = <dt>|</dt>\nvalue.required = 1\nvalue.wrap = <dd>|</dd>",
            ],
        ],
        [
            'index_name' => "researchData_url1",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "wrap" => "key.wrap = <dt>|</dt>\nvalue.required = 1\nvalue.wrap = <dd>|</dd>",
            ],
        ],
        [
            'index_name' => "publication_date",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"publication\"]/mods:dateIssued",
            ],
        ],
        [
            'index_name' => "edition",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"otherversion\"]/mods:originInfo[@eventType=\"publication\"]/mods:edition",
            ],
        ],
        [
            'index_name' => "publisher0",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"host\"]/mods:originInfo[@eventType=\"publication\"]/mods:publisher",
            ],
        ],
        [
            'index_name' => "original_date",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"host\"]/mods:originInfo[@eventType=\"publication\"]/mods:dateIssued",
            ],
        ],
        [
            'index_name' => "original_place",
            'sys_language_uid' => 0,
            'overlay' => false,
            'set' => [
                "xpath" => "./mods:relatedItem[@type=\"host\"]/mods:originInfo[@eventType=\"publication\"]/mods:place/mods:placeTerm",
            ],
        ],
    ];

    public function getIdentifier(): string
    {
        return 'dpfAlignLandingPageMetadataBaseline';
    }

    public function getTitle(): string
    {
        return 'Align landing page metadata rows with the reference system';
    }

    public function getDescription(): string
    {
        return 'Adds the landing page rows that are missing and sets hidden, xpath and wrap of rows that '
            . 'were adjusted by hand, so the later wizards of this batch find the rows they expect.';
    }

    public function computeChanges(array $rows): array
    {
        $updates = [];
        $inserts = [];

        foreach (self::UPDATES as $target) {
            $matches = self::rowsByKey($rows, $target['index_name'], $target['sys_language_uid'], $target['overlay']);
            if (count($matches) !== 1) {
                continue;
            }
            $row = reset($matches);
            $set = [];
            foreach ($target['set'] as $column => $value) {
                if ((string)$row[$column] !== (string)$value) {
                    $set[$column] = $value;
                }
            }
            if ($set !== []) {
                $updates[(int)$row['uid']] = $set;
            }
        }

        $pid = $rows === [] ? 0 : (int)$rows[0]['pid'];
        foreach (self::INSERTS as $new) {
            if (self::hasAnyRow($rows, $new['index_name'])) {
                continue;
            }
            $inserts[] = $new + [
                'pid' => $pid,
                'tstamp' => time(),
                'crdate' => time(),
                'deleted' => 0,
                'l18n_parent' => 0,
            ];
        }

        return ['updates' => $updates, 'inserts' => $inserts];
    }

    protected function findRows(): array
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_dpf_metadata')
            ->executeQuery(
                'SELECT uid, pid, index_name, sys_language_uid, l18n_parent, ' . implode(', ', self::COLUMNS)
                . ' FROM tx_dpf_metadata WHERE deleted = 0 ORDER BY uid'
            )
            ->fetchAll();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function rowsByKey(array $rows, string $indexName, int $language, bool $overlay): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (
                $row['index_name'] === $indexName
                && (int)$row['sys_language_uid'] === $language
                && ((int)$row['l18n_parent'] > 0) === $overlay
            ) {
                $found[(int)$row['uid']] = $row;
            }
        }

        return $found;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private static function hasAnyRow(array $rows, string $indexName): bool
    {
        foreach ($rows as $row) {
            if ($row['index_name'] === $indexName) {
                return true;
            }
        }

        return false;
    }
}
