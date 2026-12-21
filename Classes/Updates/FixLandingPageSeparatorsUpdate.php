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
use TYPO3\CMS\Install\Updates\DatabaseUpdatedPrerequisite;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * Landing page separators (#2051).
 *
 * 1. "Förder- / Projektangaben" (uid 496) ended in a stray "/". The English
 *    title slot read `value = {field:project_N_en}` with `value.required = 1`.
 *    stdWrap applies `required` before `insertData`, so `required` tested the
 *    literal placeholder, which is never empty, and the "/" always printed.
 *    `wrap` also trims the space around the "/". The slot now reads the field
 *    directly, so `required` sees the real value, and `noTrimWrap` keeps the
 *    spaces ("Titel / Titel (Englisch)").
 *
 * 2. The first AutorIn and HerausgeberIn slot had a space before the hidden
 *    affiliation span. The inline element then ended in a space, and the
 *    comma of the next name rendered as "Meyer , Thieme". Slots 2 and 3 never
 *    had the space.
 *
 * Idempotent: each fix only matches the old text.
 */
class FixLandingPageSeparatorsUpdate implements UpgradeWizardInterface
{
    private const FUNDING_UID = 496;
    private const SLOT_COUNT = 10;

    /** index_name => [old, new] pairs for the first slot. */
    private const SPACING = [
        'authors' => [
            ['{field:author1} <span class="affiliation"', '{field:author1}<span class="affiliation"'],
        ],
        'publisher' => [
            ['{field:publisher1} <span class="affiliation"', '{field:publisher1}<span class="affiliation"'],
        ],
    ];

    public function getIdentifier(): string
    {
        return 'dpfFixLandingPageSeparators';
    }

    public function getTitle(): string
    {
        return 'Fix landing page separators (funding slash, author and editor spacing)';
    }

    public function getDescription(): string
    {
        return 'Removes the stray "/" after Förder- / Projektangaben and the extra space after the first '
            . 'AutorIn and HerausgeberIn name (#2051).';
    }

    public function getPrerequisites(): array
    {
        return [
            DatabaseUpdatedPrerequisite::class,
        ];
    }

    private function getConnection(): \TYPO3\CMS\Core\Database\Connection
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_dpf_metadata');
    }

    /**
     * Turns each `value = {field:project_N_en}` block (insertData, wrap = / |,
     * required) into a direct `field` read with `noTrimWrap = | / ||`. A slot
     * whose structure differs from the one confirmed live is skipped.
     */
    public function fixFundingWrap(string $wrap): string
    {
        for ($slot = 1; $slot <= self::SLOT_COUNT; $slot++) {
            $pattern = '/value = \{field:project_' . $slot . '_en\}\r\n'
                . '[ \t]*value\.insertData = 1\r\n'
                . '[ \t]*value\.wrap = \/ \|\r\n'
                . '[ \t]*value\.required = 1\r\n/';
            $replacement = "field = project_{$slot}_en\r\n"
                . "\t\trequired = 1\r\n"
                . "\t\tnoTrimWrap = | / ||\r\n";
            $wrap = (string) preg_replace($pattern, $replacement, $wrap, 1);
        }

        return $wrap;
    }

    public function fixNameSpacing(string $indexName, string $wrap): string
    {
        foreach (self::SPACING[$indexName] ?? [] as [$old, $new]) {
            $wrap = str_replace($old, $new, $wrap);
        }

        return $wrap;
    }

    /**
     * @return array<int, string> new wrap per uid, for rows whose wrap changes
     */
    private function findChanges(): array
    {
        $connection = $this->getConnection();
        $changes = [];

        $wrap = (string) $connection->executeQuery(
            'SELECT wrap FROM tx_dpf_metadata WHERE uid = ?',
            [self::FUNDING_UID]
        )->fetchColumn(0);
        $fixed = $this->fixFundingWrap($wrap);
        if ($wrap !== '' && $fixed !== $wrap) {
            $changes[self::FUNDING_UID] = $fixed;
        }

        $rows = $connection->executeQuery(
            "SELECT uid, index_name, wrap FROM tx_dpf_metadata WHERE deleted = 0 AND index_name IN ('authors', 'publisher')"
        )->fetchAll();
        foreach ($rows as $row) {
            $fixed = $this->fixNameSpacing((string) $row['index_name'], (string) $row['wrap']);
            if ($fixed !== (string) $row['wrap']) {
                $changes[(int) $row['uid']] = $fixed;
            }
        }

        return $changes;
    }

    public function updateNecessary(): bool
    {
        if (!$this->getConnection()->getSchemaManager()->tablesExist(['tx_dpf_metadata'])) {
            return false;
        }

        return $this->findChanges() !== [];
    }

    public function executeUpdate(): bool
    {
        $connection = $this->getConnection();
        foreach ($this->findChanges() as $uid => $wrap) {
            $connection->update('tx_dpf_metadata', ['wrap' => $wrap], ['uid' => $uid]);
        }

        return true;
    }
}
