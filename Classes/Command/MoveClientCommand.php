<?php
namespace EWW\Dpf\Command;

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
use EWW\Dpf\Helper\SlubInfoHelper;
use EWW\Dpf\Services\ClientMove;
use EWW\Dpf\Services\MetsSource;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Object\ObjectManager;

class MoveClientCommand extends Command
{
    protected function configure()
    {
        $this->setDescription('Move a published document to another client')
             ->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Fedora PID of the document')
             ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Owner ID of the new client')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show the changes');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $pid = (string)$input->getOption('pid');
        $dryRun = (bool)$input->getOption('dry-run');

        try {
            if (!SlubInfoHelper::isValidPid($pid)) {
                throw new \RuntimeException('Not a valid PID: ' . $pid);
            }
            $configuration = GeneralUtility::makeInstance(ClientConfigurationManager::class);
            $fedoraHost = (string)$configuration->getFedoraHost();
            $move = new ClientMove(
                $fedoraHost,
                (string)$configuration->getFedoraUser(),
                (string)$configuration->getFedoraPassword()
            );

            $to = $this->client((string)$input->getOption('to'));
            $owner = $move->owner($pid);
            if ($owner === $to['owner']) {
                $output->writeln($pid . ' already belongs to ' . $owner);
                return 0;
            }
            // Saving a local copy later would bring the old client back
            if ($this->select('tx_dpf_domain_model_document', ['object_identifier' => $pid], ['uid'])) {
                throw new \RuntimeException('There is a local copy of ' . $pid . '. Publish or discard it first');
            }

            $changes = $move->move($pid, $this->client($owner), $to, $this->providerFields($to['pid']), $dryRun);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }

        foreach ($changes as list($field, $old, $new)) {
            $output->writeln($field . ': "' . $old . '" => "' . $new . '"');
        }
        if ($dryRun) {
            $output->writeln('<comment>Dry run, nothing changed</comment>');
            return 0;
        }

        $output->writeln('<info>' . $pid . ' now belongs to ' . $to['owner'] . '</info>');
        $documentRepository = GeneralUtility::makeInstance(ObjectManager::class)->get(DocumentRepository::class);
        // ponytail: default Redis address, the console has no TypoScript settings
        $redis = (new MetsSource($fedoraHost, [], $documentRepository))->redis();
        if ($redis === null) {
            $output->writeln('<error>Redis is not available, the site shows old data until the cache expires</error>');
            return 1;
        }
        $redis->del(['mets:' . $pid, 'slub-info:' . $pid, 'mods:' . $pid, 'dslist:' . $pid]);
        return 0;
    }

    private function client(string $owner): array
    {
        $rows = $this->select(
            'tx_dpf_domain_model_client',
            ['owner_id' => $owner],
            ['pid', 'owner_id', 'sword_collection_namespace']
        );
        if (count($rows) !== 1 || $owner === '' || $rows[0]['sword_collection_namespace'] === '') {
            throw new \RuntimeException('Expected one client with a collection for the owner ID "' . $owner . '"');
        }
        return [
            'pid' => (int)$rows[0]['pid'],
            'owner' => $rows[0]['owner_id'],
            'collection' => $rows[0]['sword_collection_namespace'],
        ];
    }

    /** The provider group in the form of a client has the institution as default values */
    private function providerFields(int $storagePid): array
    {
        $groups = [];
        foreach ($this->select(
            'tx_dpf_domain_model_metadataobject',
            ['pid' => $storagePid, 'default_value' => 'prv'],
            ['metadatagroup', 'mapping']
        ) as $row) {
            if (strpos($row['mapping'], 'mods:roleTerm') !== false) {
                $groups[(int)$row['metadatagroup']] = true;
            }
        }
        if (count($groups) !== 1) {
            throw new \RuntimeException('Expected one provider group in the form of the new client, found ' . count($groups));
        }
        return $this->select(
            'tx_dpf_domain_model_metadataobject',
            ['metadatagroup' => key($groups)],
            ['mapping', 'mods_extension', 'default_value']
        );
    }

    private function select(string $table, array $where, array $columns): array
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable($table)
            ->select($columns, $table, $where)
            ->fetchAll();
    }
}
