<?php
namespace EWW\Dpf\Services\ElasticSearch;

use EWW\Dpf\Domain\Model\Document;
use EWW\Dpf\Services\Sitemap\SitemapRefresher;
use Throwable;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class PublicIndexer
{
    public function indexPublicDocument(Document $document): void
    {
        $es = GeneralUtility::makeInstance(PublicElasticSearch::class);
        if ($es->index($document)) {
            $this->refreshSitemap($es);
        }
    }

    public function deletePublicDocument(string $identifier): void
    {
        $es = GeneralUtility::makeInstance(PublicElasticSearch::class);
        $es->delete(strtolower($identifier));
        $this->refreshSitemap($es);
    }

    /**
     * Rebuilds sitemap.xml after a document entered or left the public index.
     * A failure is logged and never stops the save.
     */
    protected function refreshSitemap(PublicElasticSearch $es): void
    {
        $baseUrl = rtrim((string)GeneralUtility::getIndpEnv('TYPO3_SITE_URL'), '/');
        if ($baseUrl === '') {
            return;
        }
        try {
            (new SitemapRefresher())->write(
                $es->getAllObjectIdentifiers(),
                $baseUrl,
                Environment::getPublicPath() . '/sitemap.xml'
            );
        } catch (Throwable $e) {
            GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)
                ->warning('The sitemap could not be rebuilt.', ['error' => $e->getMessage()]);
        }
    }
}
