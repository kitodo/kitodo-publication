<?php
namespace EWW\Dpf\Services\Sitemap;

/**
 * Builds sitemaps.org files for the public landing pages.
 */
class SitemapBuilder
{
    // Limit per file from the sitemaps.org protocol.
    const MAX_URLS = 50000;

    /**
     * Builds one urlset.
     *
     * @param string[] $objectIdentifiers
     * @param string $baseUrl e.g. https://leupub.qucosa.de
     * @return string
     * @throws \LengthException when the list exceeds the protocol limit
     */
    public function build(array $objectIdentifiers, string $baseUrl): string
    {
        if (count($objectIdentifiers) > self::MAX_URLS) {
            throw new \LengthException(
                'A sitemap holds at most ' . self::MAX_URLS . ' URLs, got ' . count($objectIdentifiers) . '.'
            );
        }

        $base = rtrim($baseUrl, '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($objectIdentifiers as $identifier) {
            $segment = rawurlencode($identifier);
            $loc = htmlspecialchars($base . '/landing-page/' . $segment, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml .= '  <url><loc>' . $loc . '</loc></url>' . "\n";
        }
        return $xml . '</urlset>' . "\n";
    }

    /**
     * Builds all files for the identifiers, in the order they must be written.
     * Up to MAX_URLS: one urlset named $fileName.
     * More: numbered part files, then a sitemap index named $fileName last.
     *
     * @param string[] $objectIdentifiers
     * @param string $baseUrl
     * @param string $fileName e.g. sitemap.xml
     * @return array<string,string> file name => XML
     */
    public function buildFiles(array $objectIdentifiers, string $baseUrl, string $fileName): array
    {
        if (empty($objectIdentifiers)) {
            return [];
        }

        $chunks = array_chunk($objectIdentifiers, self::MAX_URLS);
        if (count($chunks) === 1) {
            return [$fileName => $this->build($chunks[0], $baseUrl)];
        }

        $stem = preg_replace('/\.xml$/', '', $fileName);
        $files = [];
        $partNames = [];
        foreach ($chunks as $i => $chunk) {
            $partName = $stem . '-' . ($i + 1) . '.xml';
            $files[$partName] = $this->build($chunk, $baseUrl);
            $partNames[] = $partName;
        }
        $files[$fileName] = $this->buildIndex($partNames, $baseUrl);
        return $files;
    }

    /**
     * @param string[] $partNames
     */
    private function buildIndex(array $partNames, string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($partNames as $partName) {
            $loc = htmlspecialchars($base . '/' . $partName, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml .= '  <sitemap><loc>' . $loc . '</loc></sitemap>' . "\n";
        }
        return $xml . '</sitemapindex>' . "\n";
    }
}
