<?php
namespace EWW\Dpf\Services\Sitemap;

class SitemapFileWriter
{
    /**
     * Writes a file atomically: temp file in the same directory, then rename.
     * A crawler never reads a partial file. On any failure the old file stays.
     *
     * @throws \RuntimeException
     */
    public function write(string $path, string $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException('Directory is not writable: ' . $dir);
        }

        $tmp = tempnam($dir, 'sitemap');
        if ($tmp === false) {
            throw new \RuntimeException('Could not create a temp file in ' . $dir);
        }

        try {
            // file_put_contents returns the byte count on a partial write (disk full), not false.
            if (file_put_contents($tmp, $data) !== strlen($data)) {
                throw new \RuntimeException('Short write to ' . $tmp);
            }
            // tempnam creates the file with mode 0600.
            chmod($tmp, 0644);
            if (!rename($tmp, $path)) {
                throw new \RuntimeException('Could not rename ' . $tmp . ' to ' . $path);
            }
        } catch (\Throwable $e) {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Deletes part files (<stem>-<number>.xml) of an earlier run that the current run did not write.
     * Other files, such as sitemap-extra.xml, stay.
     *
     * @param string[] $keep file names to keep
     */
    public function removeStaleParts(string $dir, string $fileName, array $keep): void
    {
        $stem = preg_replace('/\.xml$/', '', $fileName);
        $pattern = '/^' . preg_quote($stem, '/') . '-[0-9]+\.xml$/';
        foreach ((array)glob($dir . '/' . $stem . '-*.xml') as $file) {
            if (preg_match($pattern, basename($file)) && !in_array(basename($file), $keep, true)) {
                unlink($file);
            }
        }
    }
}
