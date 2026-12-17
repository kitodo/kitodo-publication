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
 * The "Lizenz / Rechtehinweis" row renders the Creative Commons licences as
 * image plus text ("CC BY 4.0"), but the "In Copyright" rule only outputs the
 * rightsstatements.org button, so the landing page shows no text for it
 * (#2051). This wizard appends the text to that one replacement rule.
 *
 * tx_dpf_metadata.wrap stores CRLF line endings. The rule line is matched
 * without its line ending, so the ending stays as it is.
 *
 * Idempotent: only a rule that still ends right after the image is changed.
 */
class AddInCopyrightLabelToLicenceUpdate implements UpgradeWizardInterface
{
    private const RULE = 'value.replacement.7.replace = '
        . '<img height="20" src="https://rightsstatements.org/files/buttons/InC.dark-white-interior.svg" />';

    private const LABEL = 'In Copyright ';

    public function getIdentifier(): string
    {
        return 'dpfAddInCopyrightLabelToLicence';
    }

    public function getTitle(): string
    {
        return 'Add the "In Copyright" text to the licence row';
    }

    public function getDescription(): string
    {
        return 'The licence row (index_name licence) shows the In Copyright button without text. '
            . 'Appends the text "In Copyright" like the Creative Commons rules have it (#2051).';
    }

    public function getPrerequisites(): array
    {
        return [
            DatabaseUpdatedPrerequisite::class,
        ];
    }

    /**
     * @return string|null the new wrap, or null when nothing has to change
     */
    public function computeFix(string $wrap): ?string
    {
        $pattern = '/^' . preg_quote(self::RULE, '/') . '(?=\r?\n|$)/m';
        if (preg_match($pattern, $wrap) !== 1) {
            return null;
        }

        return preg_replace($pattern, self::RULE . self::LABEL, $wrap, 1);
    }

    private function loadRow(): ?array
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_dpf_metadata');
        if (!$connection->getSchemaManager()->tablesExist(['tx_dpf_metadata'])) {
            return null;
        }
        $row = $connection->executeQuery(
            "SELECT uid, wrap FROM tx_dpf_metadata WHERE deleted = 0 AND l18n_parent = 0 AND index_name = 'licence'"
        )->fetch();

        return $row ?: null;
    }

    public function updateNecessary(): bool
    {
        $row = $this->loadRow();
        if ($row === null) {
            return false;
        }

        return $this->computeFix((string) $row['wrap']) !== null;
    }

    public function executeUpdate(): bool
    {
        $row = $this->loadRow();
        if ($row === null) {
            return true;
        }
        $fixed = $this->computeFix((string) $row['wrap']);
        if ($fixed !== null) {
            GeneralUtility::makeInstance(ConnectionPool::class)
                ->getConnectionForTable('tx_dpf_metadata')
                ->update('tx_dpf_metadata', ['wrap' => $fixed], ['uid' => (int) $row['uid']]);
        }

        return true;
    }
}
