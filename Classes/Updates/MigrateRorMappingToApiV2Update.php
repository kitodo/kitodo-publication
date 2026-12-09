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
 * Moves the ROR import mappings of tx_dpf_domain_model_metadataobject from the
 * fields of ROR API v1 to the fields of v2:
 *
 *   name            -> names[types=ror_display]->value
 *   names->value    -> names[types=ror_display]->value
 *   addresses->city -> locations[0]->geonames_details->name
 *
 * names->value filled one field with every name of the organisation, the first
 * of them being often an acronym. The selector picks the display name instead.
 */
class MigrateRorMappingToApiV2Update implements UpgradeWizardInterface
{
    private const MAPPINGS = [
        'name' => 'names[types=ror_display]->value',
        'names->value' => 'names[types=ror_display]->value',
        'addresses->city' => 'locations[0]->geonames_details->name',
    ];

    public function getIdentifier(): string
    {
        return 'dpfMigrateRorMappingToApiV2';
    }

    public function getTitle(): string
    {
        return 'Migrate ROR import mappings to ROR API v2';
    }

    public function getDescription(): string
    {
        return 'Replaces the ROR API v1 mapping paths name, names->value and addresses->city of the '
            . 'metadata objects with the v2 paths for the display name and the city.';
    }

    public function getPrerequisites(): array
    {
        return [
            DatabaseUpdatedPrerequisite::class,
        ];
    }

    public static function newMapping(string $mapping): ?string
    {
        return self::MAPPINGS[$mapping] ?? null;
    }

    protected function findRows(): array
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_dpf_domain_model_metadataobject');

        if (!$connection->getSchemaManager()->tablesExist(['tx_dpf_domain_model_metadataobject'])) {
            return [];
        }

        $keys = array_keys(self::MAPPINGS);
        $placeholders = implode(',', array_fill(0, count($keys), '?'));

        return $connection->executeQuery(
            'SELECT uid, ror_mapping FROM tx_dpf_domain_model_metadataobject'
            . ' WHERE deleted = 0 AND ror_mapping IN (' . $placeholders . ')',
            $keys
        )->fetchAll();
    }

    public function updateNecessary(): bool
    {
        return !empty($this->findRows());
    }

    public function executeUpdate(): bool
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_dpf_domain_model_metadataobject');

        foreach ($this->findRows() as $row) {
            $connection->update(
                'tx_dpf_domain_model_metadataobject',
                ['ror_mapping' => self::newMapping($row['ror_mapping'])],
                ['uid' => $row['uid']]
            );
        }

        return true;
    }
}
