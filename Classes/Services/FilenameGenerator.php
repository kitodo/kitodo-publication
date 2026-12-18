<?php

namespace EWW\Dpf\Services;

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

/**
 * Generates structured download filenames per issue #57:
 * YYYY_Nachname_Titel_Mandant[_N].ext
 */
class FilenameGenerator
{
    public const MAX_NAME_LENGTH  = 15;
    public const MAX_TITLE_LENGTH = 30;

    public const MUSICONN_COLLECTION = 'fidmusik';

    public const NAMESPACE_TO_LABEL = [
        'qucosa:slub'         => 'Qucosa-SLUB',
        'qucosa:ubl'          => 'Qucosa-UBL',
        'qucosa:fid-move'     => 'FIDmove',
        'qucosa:tubaf'        => 'Qucosa-TUBAF',
        'qucosa:hzdr'         => 'Qucosa-HZDR',
        'qucosa:ubc'          => 'Monarch',
        'qucosa:htw'          => 'Qucosa-HTWDD',
        'qucosa:diu'          => 'Qucosa-DIU',
        'qucosa:tud'          => 'Qucosa-TUD',
        'qucosa:htwk-leipzig' => 'Qucosa-HTWKL',
        'qucosa:si'           => 'Qucosa-SI',
    ];

    public const MIME_TO_EXT = [
        'application/pdf'      => '.pdf',
        'application/epub+zip' => '.epub',
        'application/zip'      => '.zip',
        'text/plain'           => '.txt',
        'text/xml'             => '.xml',
        'application/xml'      => '.xml',
        'image/jpeg'           => '.jpg',
        'image/png'            => '.png',
        // Office formats
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => '.xlsx',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => '.docx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => '.pptx',
        'application/vnd.ms-excel'       => '.xls',
        'application/msword'             => '.doc',
        'application/vnd.ms-powerpoint'  => '.ppt',
        'application/vnd.oasis.opendocument.text'         => '.odt',
        'application/vnd.oasis.opendocument.spreadsheet'  => '.ods',
        'application/vnd.oasis.opendocument.presentation' => '.odp',
        // fid-move and common attachments
        'video/mp4'              => '.mp4',
        'video/mpeg'             => '.mpeg',
        'video/quicktime'        => '.mov',
        'video/webm'             => '.webm',
        'video/x-msvideo'        => '.avi',
        'video/x-matroska'       => '.mkv',
        'audio/mpeg'             => '.mp3',
        'audio/mp4'              => '.m4a',
        'audio/ogg'              => '.ogg',
        'audio/wav'              => '.wav',
        'application/x-rar'     => '.rar',
        'application/x-rar-compressed' => '.rar',
        'application/x-gzip'    => '.gz',
        'application/gzip'      => '.gz',
        'text/csv'               => '.csv',
    ];

    /**
     * @param string $modsXml         XML containing a mods:mods element (Document::getXmlData() or METS)
     * @param string $slubInfoXml     XML containing a slub:info element
     * @param string $collectionNamespace Client collection namespace (mandant fallback)
     * @param string $mimeType        MIME type of the file
     * @param int    $fileIndex       0-based position among downloadable files
     * @param int    $totalFiles      Total number of downloadable files
     */
    public function generate(
        string $modsXml,
        string $slubInfoXml,
        string $collectionNamespace,
        string $mimeType,
        int $fileIndex,
        int $totalFiles
    ): string {
        try {
            return $this->doGenerate($modsXml, $slubInfoXml, $collectionNamespace, $mimeType, $fileIndex, $totalFiles);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function doGenerate(
        string $modsXml,
        string $slubInfoXml,
        string $collectionNamespace,
        string $mimeType,
        int $fileIndex,
        int $totalFiles
    ): string {
        $modsXpath = $this->xpathFor($modsXml);
        $slubXpath = $this->xpathFor($slubInfoXml);

        $collections = [];
        foreach ($slubXpath->query('//slub:info/slub:collections/slub:collection') as $node) {
            $collections[] = trim($node->nodeValue);
        }
        $isMusiconn = in_array(self::MUSICONN_COLLECTION, $collections, true);

        $year  = $this->extractYear($this->dateIssued($modsXpath));
        $name  = $this->extractName($modsXpath);
        $title = $this->extractTitle($this->title($modsXpath));
        $suffix = $this->resolveSuffix($isMusiconn, $collectionNamespace);

        $parts = array_filter([$year, $name, $title, $suffix], function ($p) {
            return $p !== '';
        });

        // Header-safe characters only.
        $base = preg_replace('/[^A-Za-z0-9_.-]/', '', implode('_', $parts));

        if (empty($base)) {
            return '';
        }

        if ($totalFiles > 1 && $fileIndex > 0) {
            $base .= '_' . ($fileIndex + 1);
        }

        if ($isMusiconn) {
            $base = strtolower($base);
        }

        $ext = self::mimeToExtension($mimeType);

        return $base . $ext;
    }

    private function extractYear(?string $dateIssued): string
    {
        if (empty($dateIssued)) {
            return '';
        }
        $year = substr($dateIssued, 0, 4);
        return preg_match('/^\d{4}$/', $year) === 1 ? $year : '';
    }

    private function extractName(\DOMXPath $xpath): string
    {
        foreach (['aut', 'edt'] as $role) {
            $names = $this->personNames($xpath, $role);
            if (!empty($names)) {
                return $this->cleanWord($this->firstFamilyName($names[0]), self::MAX_NAME_LENGTH);
            }
        }
        return '';
    }

    /**
     * Parse XML for querying. mods:mods and slub:info are looked up with "//", because
     * Document::getXmlData() wraps them in a <data> element and METS nests them deeper.
     */
    private function xpathFor(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        if (!$dom->loadXML($xml, LIBXML_NONET)) {
            throw new \RuntimeException('Invalid XML');
        }
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('mods', 'http://www.loc.gov/mods/v3');
        $xpath->registerNamespace('slub', 'http://slub-dresden.de/');
        return $xpath;
    }

    /** First mods:mods only, so nested relatedItem data is never read. */
    private function firstValue(\DOMXPath $xpath, string $relativePath): string
    {
        $nodes = $xpath->query('(//mods:mods)[1]/' . $relativePath);
        return $nodes->length > 0 ? trim($nodes->item(0)->nodeValue) : '';
    }

    private function title(\DOMXPath $xpath): string
    {
        $title = $this->firstValue($xpath, 'mods:titleInfo[@usage="primary"]/mods:title');
        if ($title !== '') {
            return $title;
        }
        return $this->firstValue($xpath, 'mods:titleInfo/mods:title');
    }

    private function dateIssued(\DOMXPath $xpath): string
    {
        // Release date first.
        foreach ([
            'mods:originInfo[@eventType="distribution"]/mods:dateIssued',
            'mods:originInfo/mods:dateIssued[@keyDate="yes"]',
            'mods:originInfo/mods:dateIssued',
        ] as $path) {
            $date = $this->firstValue($xpath, $path);
            if ($date !== '') {
                return $date;
            }
        }
        return '';
    }

    /** @return string[] "Given Family" per person with the given MARC role code */
    private function personNames(\DOMXPath $xpath, string $role): array
    {
        $result = [];
        $persons = $xpath->query(
            '(//mods:mods)[1]/mods:name[mods:role/mods:roleTerm[@type="code"]="' . $role . '"]'
        );
        foreach ($persons as $person) {
            $parts = [];
            foreach (['given', 'family'] as $type) {
                $node = $xpath->query('mods:namePart[@type="' . $type . '"]', $person);
                if ($node->length > 0) {
                    $parts[] = trim($node->item(0)->nodeValue);
                }
            }
            $name = trim(implode(' ', $parts));
            if ($name !== '') {
                $result[] = $name;
            }
        }
        return $result;
    }

    private function firstFamilyName(string $fullName): string
    {
        // getAuthors/getEditors returns "Given Family" — take last word as family name
        $parts = explode(' ', trim($fullName));
        return end($parts);
    }

    private function extractTitle(?string $title): string
    {
        if (empty($title)) {
            return '';
        }
        // Split into words, PascalCase each word, concatenate (no separator within title)
        $words = preg_split('/\s+/', trim($title));
        $pascal = '';
        foreach ($words as $word) {
            $word = $this->transliterateGerman($word);
            $word = preg_replace('/[^A-Za-z0-9]/', '', $word);
            if ($word !== '') {
                $pascal .= ucfirst($word);
            }
        }
        return substr($pascal, 0, self::MAX_TITLE_LENGTH);
    }

    private function resolveSuffix(bool $isMusiconn, string $collectionNamespace): string
    {
        if ($isMusiconn) {
            return 'musiconn';
        }

        $ns = strtolower(trim($collectionNamespace));

        if (isset(self::NAMESPACE_TO_LABEL[$ns])) {
            return self::NAMESPACE_TO_LABEL[$ns];
        }

        // Fallback: strip qucosa: prefix and uppercase
        if (strpos($ns, 'qucosa:') === 0) {
            return strtoupper(substr($ns, 7));
        }

        return strtoupper($ns);
    }

    private function cleanWord(string $value, int $maxLength): string
    {
        $value = $this->transliterateGerman($value);
        $value = preg_replace('/[^A-Za-z0-9]/', '', $value);
        return substr($value, 0, $maxLength);
    }

    private function transliterateGerman(string $value): string
    {
        $map = [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
            'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue',
            'ß' => 'ss',
        ];
        $value = str_replace(array_keys($map), array_values($map), $value);
        $transliterated = iconv('utf-8', 'us-ascii//TRANSLIT', $value);
        return $transliterated !== false ? $transliterated : $value;
    }

    public static function mimeToExtension(string $mimeType): string
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0]));
        return self::MIME_TO_EXT[$mime] ?? '';
    }
}
