<?php
namespace EWW\Dpf\Services\Sitemap;

/**
 * Writes the sitemap files for a list of landing page identifiers.
 * An empty list gives an empty urlset, so a removed document leaves the sitemap.
 */
class SitemapRefresher
{
    /**
     * @param string[] $identifiers
     * @param string $baseUrl e.g. https://leupub.qucosa.de
     * @param string $target path of the sitemap file, e.g. /var/www/public/sitemap.xml
     * @return array<string,string> written file name => XML
     * @throws \RuntimeException
     */
    public function write(array $identifiers, string $baseUrl, string $target): array
    {
        $builder = new SitemapBuilder();
        $fileName = basename($target);
        $files = $builder->buildFiles($identifiers, $baseUrl, $fileName);
        if (empty($files)) {
            $files = [$fileName => $builder->build([], $baseUrl)];
        }

        $writer = new SitemapFileWriter();
        $dir = dirname($target);
        // The array order puts the sitemap index last, after all part files.
        foreach ($files as $name => $xml) {
            $writer->write($dir . '/' . $name, $xml);
        }
        $writer->removeStaleParts($dir, $fileName, array_keys($files));

        return $files;
    }
}
