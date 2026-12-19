<?php
namespace EWW\Dpf\Command;

use EWW\Dpf\Services\ElasticSearch\PublicElasticSearch;
use EWW\Dpf\Services\Sitemap\SitemapBuilder;
use EWW\Dpf\Services\Sitemap\SitemapFileWriter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Writes sitemap.xml with all documents of the public search index.
 * More than 50,000 documents give numbered part files and a sitemap index.
 */
class SitemapCommand extends Command
{
    protected function configure()
    {
        $this->setDescription('Write sitemap.xml with all documents of the public search index.');
        $this->addOption('base-url', null, InputOption::VALUE_REQUIRED, 'Public site URL, e.g. https://leupub.qucosa.de');
        $this->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Target file. Default: sitemap.xml in the TYPO3 public directory.');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $io = new SymfonyStyle($input, $output);

        $baseUrl = (string)$input->getOption('base-url');
        $scheme = (string)parse_url($baseUrl, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true) || (string)parse_url($baseUrl, PHP_URL_HOST) === '') {
            $io->error('Option --base-url must be an absolute http(s) URL, e.g. https://leupub.qucosa.de');
            return 1;
        }

        $target = (string)$input->getOption('output');
        if ($target === '') {
            $target = Environment::getPublicPath() . '/sitemap.xml';
        }

        try {
            $identifiers = GeneralUtility::makeInstance(PublicElasticSearch::class)->getAllObjectIdentifiers();
            if (empty($identifiers)) {
                // An empty index is more likely a wrong index than an empty repository.
                $io->error('The public index has no documents. The existing sitemap stays unchanged.');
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
            $io->error($e->getMessage());
            return 1;
        }

        $io->success(count($identifiers) . ' URLs in ' . count($files) . ' file(s) at ' . $dir);
        return 0;
    }
}
