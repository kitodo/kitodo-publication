<?php
namespace EWW\Dpf\Tests\Unit\Helper;

use EWW\Dpf\Helper\PdfTextSearch;
use PHPUnit\Framework\TestCase;

class PdfTextSearchTest extends TestCase
{
    private $query = ['body' => ['query' => ['bool' => [
        'must' => [['term' => ['STATE' => 'A']]],
        'should' => [['query_string' => ['query' => 'karl may']]],
        'minimum_should_match' => '1',
    ]]]];

    public function testSwitchShowsBothCounts()
    {
        $this->assertSame(['active' => false, 'metadata' => 13, 'all' => 60], PdfTextSearch::choice(false, 13, 60));
        $this->assertSame(['active' => true, 'metadata' => 13, 'all' => 60], PdfTextSearch::choice(true, 13, 60));
        $this->assertSame(['active' => false, 'metadata' => 0, 'all' => 84], PdfTextSearch::choice(false, 0, 84));
    }

    public function testNoSwitchIfPdfTextAddsNothing()
    {
        $this->assertNull(PdfTextSearch::choice(false, 13, 13));
        $this->assertNull(PdfTextSearch::choice(false, 0, 0));
        // the way back stays
        $this->assertNotNull(PdfTextSearch::choice(true, 13, 13));
    }

    public function testKeepsFilterAndMetadataSearch()
    {
        $bool = PdfTextSearch::extend($this->query, 'karl may')['body']['query']['bool'];

        $this->assertSame([['term' => ['STATE' => 'A']]], $bool['must']);
        $this->assertSame('1', $bool['minimum_should_match']);
        $this->assertSame(
            ['bool' => ['_name' => 'metadata', 'should' => $this->query['body']['query']['bool']['should']]],
            $bool['should'][0]
        );
    }

    public function testPdfTextNeedsAllWordsAndRanksBelowMetadata()
    {
        $child = PdfTextSearch::extend($this->query, 'karl may')['body']['query']['bool']['should'][1]['has_child'];

        $this->assertSame(['query' => 'karl may', 'operator' => 'and'], $child['query']['bool']['must'][0]['match']['fulltext']);
        $this->assertLessThanOrEqual(0.01, $child['boost']);
        $this->assertSame(['DSID', 'LABEL'], $child['inner_hits']['_source']);
        // words are marked one by one, the phrase would be marked as one word
        $this->assertSame($child['query']['bool']['must'][0], $child['inner_hits']['highlight']['highlight_query']);
        // longer texts are an error without this limit
        $this->assertLessThan(1000000, $child['inner_hits']['highlight']['max_analyzed_offset']);
    }

    public function testOperatorsAndPhrases()
    {
        $child = PdfTextSearch::extend($this->query, '"karl may" OR winnetou')['body']['query']['bool']['should'][1]['has_child'];

        $query = $child['query']['bool']['must'][0]['simple_query_string'];
        $this->assertSame('"karl may" | winnetou', $query['query']);
        $this->assertSame(['fulltext'], $query['fields']);
        $this->assertSame('and', $query['default_operator']);
        // the words next to each other would include the operators
        $this->assertArrayNotHasKey('should', $child['query']['bool']);
        $this->assertSame($child['query']['bool']['must'][0], $child['inner_hits']['highlight']['highlight_query']);
    }

    public function testOneWordIsEnoughForAPageWithOr()
    {
        $hit = $this->hit(['pdf_text'], ['[elbe] und [mulde]', 'die [elbe]', 'die [mulde]']);
        $passages = function ($search) use ($hit) {
            return PdfTextSearch::pageQuery([$hit], $search)['body']['script_fields']['pages']['script']['params']['passages'];
        };

        $this->assertCount(3, $passages('elbe OR mulde')['qucosa:1/ATT-0']);
        $this->assertCount(1, $passages('elbe AND mulde')['qucosa:1/ATT-0']);
    }

    public function testVeryLongInputIsNotSearchedInPdfText()
    {
        $this->assertSame($this->query, PdfTextSearch::extend($this->query, str_repeat('elbe ', 101) . 'x'));
    }

    public function testNumberIsAnIdentifierAndNotSearchedInPdfText()
    {
        $this->assertSame($this->query, PdfTextSearch::extend($this->query, ' 12345 '));
    }

    /** Marks the words in [brackets] as found. */
    private function hit(array $names, array $passages, $files = 1)
    {
        $marks = ['[' => PdfTextSearch::MARK_START, ']' => PdfTextSearch::MARK_END];
        $highlight = [];
        foreach ($passages as $passage) {
            $highlight['highlight']['fulltext'][] = strtr($passage, $marks);
        }
        $file = ['_id' => 'qucosa:1/ATT-0', '_source' => ['DSID' => 'ATT-0', 'LABEL' => 'Anhang <1>']] + $highlight;

        return [
            '_id' => 'qucosa:1',
            'matched_queries' => $names,
            'inner_hits' => ['datastream' => ['hits' => ['total' => ['value' => $files], 'hits' => [$file]]]],
        ];
    }

    private function describe(array $hit, array $pages = [], $search = 'karl may')
    {
        return PdfTextSearch::describe([$hit], $search, ['qucosa:1/ATT-0' => $pages])[0];
    }

    public function testSnippetIsEscapedAndMarked()
    {
        $result = $this->describe($this->hit(['pdf_text'], ["<script>x</script> \n über [Karl] [May]"]));

        $this->assertSame(
            '… &lt;script&gt;x&lt;/script&gt; über <mark>Karl</mark> <mark>May</mark> …',
            $result['snippet']
        );
        $this->assertTrue($result['only']);
    }

    public function testWholeSentenceHasNoEllipsis()
    {
        $result = $this->describe($this->hit(['pdf_text'], ['[Übung] macht den Meister.']), [], 'übung');

        $this->assertSame('<mark>Übung</mark> macht den Meister.', $result['snippet']);
    }

    public function testMatchInMetadataAndPdfText()
    {
        $this->assertFalse($this->describe($this->hit(['metadata', 'pdf_text'], ['x']))['only']);
    }

    public function testMatchOnlyInMetadataHasNoNote()
    {
        $this->assertNull($this->describe($this->hit(['metadata'], [])));
        $this->assertNull($this->describe(['_id' => 'qucosa:1']));
    }

    public function testMatchWithoutSnippetIsStillReported()
    {
        $this->assertSame(
            ['only' => true, 'snippet' => '', 'page' => null, 'more' => 0, 'file' => ''],
            $this->describe($this->hit(['pdf_text'], []))
        );
    }

    public function testCountsOnlyPagesWithAllWords()
    {
        $passages = ['[Karl] der Große', 'Der Autor [Karl] [May]', '[May] und Juni', '[Karl]-[May]-Museum', '[Karl] [Mays] Werke'];
        $hit = $this->hit(['pdf_text'], $passages);
        $sent = PdfTextSearch::pageQuery([$hit], 'karl may')['body']['script_fields']['pages']['script']['params'];
        $result = $this->describe($hit, [7, 9, 9]);

        $this->assertCount(3, $sent['passages']['qucosa:1/ATT-0']);
        $this->assertStringContainsString('Der Autor', $result['snippet']);
        $this->assertSame(7, $result['page']);
        $this->assertSame(1, $result['more']);
    }

    public function testStopWordsAreNotExpected()
    {
        $passages = ['[Nachhaltigkeit] im [Tourismus]', '[Tourismus] und [Nachhaltigkeit]'];
        $result = $this->describe($this->hit(['pdf_text'], $passages), [2, 5], 'nachhaltigkeit im tourismus');

        $this->assertSame([2, 1], [$result['page'], $result['more']]);
    }

    public function testSpellingVariantsAreTheSameWord()
    {
        $passages = ['Die [Brücke] steht.', 'Alte [Brücken] und eine [Bruecke]'];
        $result = $this->describe($this->hit(['pdf_text'], $passages), [2, 5], 'bruecke');

        $this->assertSame([2, 1], [$result['page'], $result['more']]);
    }

    public function testWordsFarApartShowPageWithoutCount()
    {
        $result = $this->describe($this->hit(['pdf_text'], ['[Karl] der Große', '[May] und Juni']), [3]);

        $this->assertSame([3, 0], [$result['page'], $result['more']]);
    }

    public function testUnknownPageIsLeftOut()
    {
        $hit = $this->hit(['pdf_text'], ['[Karl] [May]', '[Karl] [Mays]']);

        $this->assertNull($this->describe($hit)['page']);
        $this->assertSame([null, 0], array_values(array_slice($this->describe($hit, [-1, 4]), 2, 2)));
    }

    public function testFileIsNamedOnlyIfSeveralFilesMatch()
    {
        $this->assertSame('', $this->describe($this->hit(['pdf_text'], ['x']))['file']);
        $this->assertSame('Anhang <1>', $this->describe($this->hit(['pdf_text'], ['x'], 2))['file']);
    }

    public function testPageQuerySendsPassagesWithPositionOfTheWord()
    {
        $body = PdfTextSearch::pageQuery([$this->hit(['pdf_text'], ["\u{1D11E} über [Karl]"])], 'karl')['body'];

        $this->assertSame(['qucosa:1/ATT-0'], $body['query']['ids']['values']);
        // Elasticsearch counts the first character twice
        $this->assertSame(
            ['qucosa:1/ATT-0' => [["\u{1D11E} über Karl", 8]]],
            $body['script_fields']['pages']['script']['params']['passages']
        );
        $this->assertFalse($body['_source']);
    }

    public function testNoPageQueryWithoutPassages()
    {
        $this->assertNull(PdfTextSearch::pageQuery([$this->hit(['metadata'], [])], 'karl'));
    }

    public function testReadsPagesFromResult()
    {
        $result = ['hits' => [['_id' => 'qucosa:1/ATT-0', 'fields' => ['pages' => [7, 8]]], ['_id' => 'qucosa:2/ATT-0']]];

        $this->assertSame(['qucosa:1/ATT-0' => [7, 8]], PdfTextSearch::pages($result));
        $this->assertSame([], PdfTextSearch::pages(['hits' => null]));
    }
}
