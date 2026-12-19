<?php
namespace EWW\Dpf\Command;

use EWW\Dpf\Configuration\ClientConfigurationManager;
use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use EWW\Dpf\Services\Sitemap\SitemapBuilder;
use EWW\Dpf\Services\Sitemap\SitemapFileWriter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Object\ObjectManager;

/**
 * Writes sitemap.xml with all documents of the public search index.
 * More than 50,000 documents give numbered part files and a sitemap index.
 */
class SitemapCommand extends Command
{
    protected function configure()
    {
        $this->setDescription('Write sitemap.xml with all documents of the public search index.');
        $this->addArgument('client', InputArgument::REQUIRED, 'The UID of the client.');
        $this->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Public site URL, e.g. https://leupub.qucosa.de');
        $this->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Target file. Default: sitemap.xml in the TYPO3 public directory.');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $baseUrl = (string)$input->getOption('base-url');
        $scheme = (string)parse_url($baseUrl, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true) || (string)parse_url($baseUrl, PHP_URL_HOST) === '') {
            $output->writeln('<error>' . 'Option --base-url must be an absolute http(s) URL, e.g. https://leupub.qucosa.de' . '</error>');
            return 1;
        }

        $target = (string)$input->getOption('output');
        if ($target === '') {
            $target = Environment::getPublicPath() . '/sitemap.xml';
        }

        try {
            // The search index name comes from the client record.
            GeneralUtility::makeInstance(ObjectManager::class)
                ->get(ClientConfigurationManager::class)
                ->switchToClient((int)$input->getArgument('client'));
            $identifiers = GeneralUtility::makeInstance(PublicElasticSearch::class)->getAllObjectIdentifiers();
            if (empty($identifiers)) {
                // An empty index is more likely a wrong index than an empty repository.
                $output->writeln('<error>' . 'The public index has no documents. The existing sitemap stays unchanged.' . '</error>');
                return 1;
            }

            $files = (new SitemapBuilder())->buildFiles($identifiers, $baseUrl, basename($target));
            $writer = new SitemapFileWriter();
            $dir = dirname($target);
            // The array order puts the sitemap index last, after all part files.
            foreach ($files as $name => $xml) {
                $writer->write($dir . '/' . $name, $xml);
            }
            $writer->removeStaleParts($dir, basename($target), array_keys($files));
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }

        $output->writeln('<info>' . count($identifiers) . ' URLs in ' . count($files) . ' file(s) at ' . $dir . '</info>');
        return 0;
    }
}
