<?php

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace EWW\Dpf\Helper;

/**
 * Search in the text of the PDF files, if the visitor asks for it.
 *
 * The text is in the field "fulltext" of the datastream records. The normal
 * search does not cover this field.
 */
class PdfTextSearch
{
    // Private use characters: they mark the found words until the text is escaped.
    const MARK_START = "\u{E000}";
    const MARK_END = "\u{E001}";

    // Passages per document. They give the number of pages, the list shows up to 10 and "more than 10".
    const PASSAGES = 50;

    // Finds the pages of the passages. The text has a form feed after each page.
    // One page plus "more than 10" is all the list shows, so it stops after 12 pages.
    // Painless does not know \f, so PHP must replace it (no quotes around PAINLESS).
    const PAGE_SCRIPT = <<<PAINLESS
String text = params['_source']['fulltext'];
List passages = params.passages[params['_source']['PID'] + '/' + params['_source']['DSID']];
List pages = new ArrayList();
Set found = new HashSet();
if (text == null || passages == null) { return pages; }
List ends = new ArrayList();
int end = text.indexOf('\f');
while (end >= 0) { ends.add(end); end = text.indexOf('\f', end + 1); }
for (def passage : passages) {
  int position = text.indexOf(passage[0]);
  if (position < 0) { pages.add(-1); continue; }
  int before = Collections.binarySearch(ends, position + (int) passage[1]);
  if (before < 0) { before = -before - 1; }
  pages.add(before + 1);
  found.add(before + 1);
  if (found.size() > 11) { break; }
}
return pages;
PAINLESS;

    /**
     * The switch above the result list. Null if the PDF text adds nothing.
     *
     * @param bool $active   the list includes the PDF text
     * @param int  $metadata number of documents without the PDF text
     * @param int  $all      number of documents with the PDF text
     * @return array|null
     */
    public static function choice($active, $metadata, $all)
    {
        if (!$active && $all <= $metadata) {
            return null;
        }

        return ['active' => $active, 'metadata' => $metadata, 'all' => $all];
    }

    /**
     * Adds the PDF text to a query of AbstractSearchController::searchFulltext().
     *
     * @param array  $query
     * @param string $searchString unescaped search input
     * @return array
     */
    public static function extend(array $query, $searchString)
    {
        $searchString = trim($searchString);
        // searchFulltext() takes a number for a document identifier
        if (ctype_digit($searchString)) {
            return $query;
        }
        // Very long input would keep Elasticsearch busy with every PDF text.
        if (mb_strlen($searchString, 'UTF-8') > SearchOperators::MAX_LENGTH) {
            return $query;
        }

        $metadata = $query['body']['query']['bool']['should'];
        $allWords = SearchOperators::query($searchString, ['fields' => ['fulltext']]);
        $textQuery = ['must' => [$allWords]];
        if ($allWords === null) {
            $allWords = ['match' => ['fulltext' => ['query' => $searchString, 'operator' => 'and']]];
            $textQuery = [
                'must' => [$allWords],
                // Texts with the words next to each other come first.
                'should' => [
                    ['match_phrase' => ['fulltext' => ['query' => $searchString, 'slop' => 2, 'boost' => 3]]],
                ],
            ];
        }
        $query['body']['query']['bool']['should'] = [
            ['bool' => ['_name' => 'metadata', 'should' => $metadata]],
            ['has_child' => [
                '_name' => 'pdf_text',
                'type' => 'datastream',
                // The best file counts. The small boost keeps these hits below all metadata hits.
                'score_mode' => 'max',
                'boost' => 0.01,
                'query' => ['bool' => $textQuery],
                'inner_hits' => [
                    'size' => 1,
                    '_source' => ['DSID', 'LABEL'],
                    'highlight' => [
                        // Elasticsearch rejects longer texts without this limit.
                        'max_analyzed_offset' => 999999,
                        // Without this, words next to each other are marked as one word.
                        'highlight_query' => $allWords,
                        'pre_tags' => [self::MARK_START],
                        'post_tags' => [self::MARK_END],
                        'order' => 'score',
                        'fields' => ['fulltext' => ['number_of_fragments' => self::PASSAGES, 'fragment_size' => 200]],
                    ],
                ],
            ]],
        ];

        return $query;
    }

    /**
     * Query for the pages of the passages in the hits.
     *
     * @param array  $hits
     * @param string $searchString
     * @return array|null null without passages
     */
    public static function pageQuery(array $hits, $searchString)
    {
        $passages = [];
        foreach (self::passages($hits, $searchString) as $key => $list) {
            foreach ($list as $passage) {
                $before = explode(self::MARK_START, $passage)[0];
                $passages[self::bestFile($hits[$key])['_id']][] = [
                    str_replace([self::MARK_START, self::MARK_END], '', $passage),
                    // position of the found word, counted like Elasticsearch does
                    intdiv(strlen(mb_convert_encoding($before, 'UTF-16LE', 'UTF-8')), 2),
                ];
            }
        }
        if (!$passages) {
            return null;
        }

        return ['body' => [
            'size' => count($passages),
            '_source' => false,
            'query' => ['ids' => ['values' => array_keys($passages)]],
            'script_fields' => ['pages' => ['script' => [
                'source' => self::PAGE_SCRIPT,
                'params' => ['passages' => $passages],
            ]]],
        ]];
    }

    /**
     * @param array $result result of the page query
     * @return array page numbers per file, in the order of the passages
     */
    public static function pages(array $result)
    {
        $pages = [];
        foreach ($result['hits'] ?? [] as $hit) {
            if (isset($hit['fields']['pages'])) {
                $pages[$hit['_id']] = $hit['fields']['pages'];
            }
        }

        return $pages;
    }

    /**
     * Tells how the hits match the PDF text. Null for a hit without a match.
     *
     * only:    no match in the metadata
     * snippet: safe HTML
     * page:    page of the snippet in the PDF file, null if unknown
     * more:    number of other pages with all words, 11 means more than 10
     * file:    name of the file, if more than one file matches (not escaped)
     *
     * @param array  $hits
     * @param string $searchString
     * @param array  $pages result of pages()
     * @return array
     */
    public static function describe(array $hits, $searchString, array $pages)
    {
        $passages = self::passages($hits, $searchString);
        $notes = [];
        foreach ($hits as $key => $hit) {
            $notes[$key] = null;
            $names = $hit['matched_queries'] ?? [];
            if (!in_array('pdf_text', $names, true)) {
                continue;
            }

            $file = self::bestFile($hit);
            $filePages = $pages[$file['_id'] ?? ''] ?? [];
            $page = $filePages[0] ?? 0;
            $more = [];
            foreach ($filePages as $number) {
                if ($page > 0 && $number > 0 && $number !== $page) {
                    $more[$number] = true;
                }
            }

            $notes[$key] = [
                'only' => !in_array('metadata', $names, true),
                'snippet' => self::snippet($passages[$key][0] ?? ''),
                'page' => null,
                'more' => count($more),
                'file' => '',
            ];
            if ($page > 0) {
                $notes[$key]['page'] = $page;
            }
            if (($hit['inner_hits']['datastream']['hits']['total']['value'] ?? 1) > 1) {
                $notes[$key]['file'] = $file['_source']['LABEL'] ?? '';
            }
        }

        return $notes;
    }

    /**
     * The passages with all words, best first. Only the best one if no passage has them all.
     *
     * @param array  $hits
     * @param string $searchString
     * @return array lists of passages, with the keys of the hits
     */
    private static function passages(array $hits, $searchString)
    {
        // Stop words are never marked, so only words that are marked somewhere are expected.
        $marked = [];
        foreach ($hits as $hit) {
            foreach (self::bestFile($hit)['highlight']['fulltext'] ?? [] as $passage) {
                $marked += self::markedWords($passage);
            }
        }
        $expected = min(count($marked), count(self::words(preg_split('/[^\p{L}\p{N}]+/u', $searchString))));
        if (SearchOperators::hasOr($searchString)) {
            $expected = min($expected, 1);
        }

        $result = [];
        foreach ($hits as $key => $hit) {
            $passages = self::bestFile($hit)['highlight']['fulltext'] ?? [];
            $complete = array_filter($passages, function ($passage) use ($expected) {
                return count(self::markedWords($passage)) >= $expected;
            });
            $result[$key] = array_values($complete) ?: array_slice($passages, 0, 1);
        }

        return $result;
    }

    /**
     * @param array $hit
     * @return array
     */
    private static function bestFile(array $hit)
    {
        return $hit['inner_hits']['datastream']['hits']['hits'][0] ?? [];
    }

    /**
     * @param string $passage
     * @return array different words that are marked
     */
    private static function markedWords($passage)
    {
        preg_match_all('/' . self::MARK_START . '(.*?)' . self::MARK_END . '/su', $passage, $matches);

        return self::words($matches[1]);
    }

    /**
     * Different words as keys. The start of a word is enough to treat its forms as the same word.
     *
     * @param array $words
     * @return array
     */
    private static function words(array $words)
    {
        $keys = [];
        foreach ($words as $word) {
            $word = strtr(mb_strtolower($word, 'UTF-8'), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'ae' => 'a', 'oe' => 'o', 'ue' => 'u']);
            if ($word !== '') {
                $keys['w' . mb_substr($word, 0, 4, 'UTF-8')] = true;
            }
        }

        return $keys;
    }

    /**
     * @param string $passage
     * @return string safe HTML
     */
    private static function snippet($passage)
    {
        $snippet = trim(preg_replace('/\s+/u', ' ', $passage));
        // An ellipsis shows that the text starts or ends within a sentence.
        if ($snippet !== '') {
            $marks = '[' . self::MARK_START . self::MARK_END . ']*';
            if (!preg_match('/^' . $marks . '[\p{Lu}\p{N}]/u', $snippet)) {
                $snippet = '… ' . $snippet;
            }
            if (!preg_match('/[.!?]' . $marks . '$/u', $snippet)) {
                $snippet .= ' …';
            }
        }
        $snippet = htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return str_replace([self::MARK_START, self::MARK_END], ['<mark>', '</mark>'], $snippet);
    }
}
