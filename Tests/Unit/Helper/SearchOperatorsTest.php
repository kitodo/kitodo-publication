<?php
namespace EWW\Dpf\Tests\Unit\Helper;

use EWW\Dpf\Helper\SearchOperators;
use PHPUnit\Framework\TestCase;

class SearchOperatorsTest extends TestCase
{
    /** @dataProvider plainInput */
    public function testPlainInputHasNoOperators($input)
    {
        $this->assertNull(SearchOperators::translate($input));
    }

    public function plainInput()
    {
        return [
            ['karl may'],
            ['Kunst und Kultur (1945-1990)'],
            // only capital letters make an operator
            ['war and peace or not'],
            ['ANDERSEN ORTE NOTEN'],
            // one quotation mark does not enclose anything
            ['Monitor 24" Test'],
            ['""'],
            ['C++ | e-learning'],
        ];
    }

    /** @dataProvider operatorInput */
    public function testTranslatesOperators($input, $expected)
    {
        $this->assertSame($expected, SearchOperators::translate($input));
    }

    public function operatorInput()
    {
        return [
            ['"karl may"', '"karl may"'],
            ['„karl may“ winnetou', '"karl may" winnetou'],
            ['“karl may”', '"karl may"'],
            ['elbe AND mulde', 'elbe + mulde'],
            ['elbe OR mulde', 'elbe | mulde'],
            ['elbe NOT mulde', 'elbe -mulde'],
            ['elbe AND NOT "karl may"', 'elbe + -"karl may"'],
            ['(elbe OR mulde) AND hochwasser', '(elbe | mulde) + hochwasser'],
            ['elbe NOT (mulde OR saale)', 'elbe -(mulde | saale)'],
            // unfinished input
            ['elbe AND', 'elbe +'],
            ['elbe NOT', 'elbe -'],
            // words in quotes are never operators
            ['"war AND peace"', '"war AND peace"'],
            // all other special characters are ordinary characters
            ['C++ OR a|b OR e-learn* OR ~x\\', 'C\\+\\+ | a\\|b | e\\-learn\\* | \\~x\\\\'],
            ['"karl may" 24"', '"karl may" 24\\"'],
            ['"a \\ b"', '"a \\\\ b"'],
        ];
    }

    /** @dataProvider hostileInput */
    public function testHostileInputIsNotTranslated($input)
    {
        $this->assertNull(SearchOperators::query($input));
        $this->assertFalse(SearchOperators::hasOr($input));
    }

    public function hostileInput()
    {
        return [
            'list instead of text' => [['a OR b']],
            'invalid UTF-8' => ["elbe OR \xC3\x28"],
            'too long' => ['a OR ' . str_repeat('b', 500)],
        ];
    }

    public function testTooManyOperatorsAreOrdinaryWords()
    {
        $this->assertNull(SearchOperators::query('a' . str_repeat(' OR a', 21)));
        $this->assertNull(SearchOperators::query(str_repeat('(', 20) . 'a OR b'));
        $this->assertNotNull(SearchOperators::query('a' . str_repeat(' OR a', 20)));
    }

    public function testInputStaysInTheQueryText()
    {
        $query = SearchOperators::query('STATE:I OR _exists_:fulltext OR /.*/ OR a*', ['fields' => ['fulltext']]);

        $this->assertSame(['simple_query_string'], array_keys($query));
        $this->assertSame('STATE:I | _exists_:fulltext | /.\\*/ | a\\*', $query['simple_query_string']['query']);
        foreach (['PREFIX', 'FUZZY', 'SLOP', 'NEAR', 'ALL'] as $flag) {
            $this->assertStringNotContainsString($flag, $query['simple_query_string']['flags']);
        }
    }

    public function testKnowsIfOneWordIsEnough()
    {
        $this->assertTrue(SearchOperators::hasOr('elbe OR mulde'));
        $this->assertFalse(SearchOperators::hasOr('elbe AND mulde'));
        $this->assertFalse(SearchOperators::hasOr('"elbe OR mulde"'));
    }
}
