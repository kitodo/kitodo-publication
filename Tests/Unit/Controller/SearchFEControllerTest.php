<?php

namespace TYPO3\CMS\Extbase\Mvc\Controller {
    if (!class_exists(ActionController::class)) {
        class ActionController
        {
        }
    }
}

namespace TYPO3\CMS\Core\Utility {
    if (!class_exists(MathUtility::class)) {
        class MathUtility
        {
            public static function forceIntegerInRange($value, $min)
            {
                return max((int) $value, $min);
            }
        }
    }
}

namespace EWW\Dpf\Tests\Unit\Controller {

    // contains the replacement for GeneralUtility
    require_once __DIR__ . '/../Helper/FormDataReaderTest.php';

    use EWW\Dpf\Controller\SearchFEController;
    use PHPUnit\Framework\TestCase;

    class SearchFEControllerTest extends TestCase
    {
        private $get;
        private $post;

        protected function setUp(): void
        {
            $this->get = $_GET;
            $this->post = $_POST;
        }

        protected function tearDown(): void
        {
            $_GET = $this->get;
            $_POST = $this->post;
            TestSearchFEController::$session = [];
        }

        /** Runs a search request and returns the controller. */
        private function search(array $get, array $post, array $session, $pdfTextSearch = '1', $failingCount = false)
        {
            $_GET = ['tx_dpf_frontendsearch' => $get + ['action' => 'search']];
            $_POST = [];
            if ($post) {
                $_POST = ['tx_dpf_frontendsearch' => ['query' => $post]];
            }
            TestSearchFEController::$session = [];
            if ($session) {
                TestSearchFEController::$session = ['search' => $session];
            }

            $controller = new TestSearchFEController();
            $controller->prepare($pdfTextSearch, $failingCount);
            $controller->searchAction();

            return $controller;
        }

        public function testNewSearchShowsNormalResultsAndOffersPdfText()
        {
            $session = ['query' => ['fulltext' => 'old', 'pdfText' => true], 'currentPage' => 3];
            $controller = $this->search([], ['fulltext' => 'karl may'], $session);

            $this->assertSame(13, $controller->assigned()['resultList']['total']);
            $this->assertSame(['active' => false, 'metadata' => 13, 'all' => 60], $controller->assigned()['pdfTextChoice']);
            $this->assertSame(1, $controller->assigned()['currentPage']);
        }

        public function testSwitchShowsPdfTextFromFirstPage()
        {
            $session = ['query' => ['fulltext' => 'karl may'], 'currentPage' => 3];
            $controller = $this->search(['pdfText' => '1'], [], $session);

            $this->assertSame(60, $controller->assigned()['resultList']['total']);
            $this->assertTrue($controller->assigned()['pdfTextChoice']['active']);
            $this->assertSame(1, $controller->assigned()['currentPage']);
            $this->assertArrayHasKey('pdfText', $controller->assigned()['resultList']['hits'][0]);
        }

        public function testShowsPageInPdfTextOnly()
        {
            $session = ['query' => ['fulltext' => 'karl may'], 'currentPage' => 1];

            $controller = $this->search(['pdfText' => '1'], [], $session);
            $this->assertSame(47, $controller->assigned()['resultList']['hits'][0]['pdfText']['page']);

            $controller = $this->search(['pdfText' => '0'], [], $session);
            $this->assertCount(2, $controller->queries);
        }

        public function testFailedPageLookupKeepsResults()
        {
            $session = ['query' => ['fulltext' => 'karl may'], 'currentPage' => 1];
            $controller = $this->search(['pdfText' => '1'], [], $session, '1', true);

            $hit = $controller->assigned()['resultList']['hits'][0];
            $this->assertSame('Karl May …', $hit['pdfText']['snippet']);
            $this->assertNull($hit['pdfText']['page']);
        }

        public function testPagingKeepsPdfText()
        {
            $session = ['query' => ['fulltext' => 'karl may', 'pdfText' => true], 'currentPage' => 1];
            $controller = $this->search(['@widget_0' => ['currentPage' => '2']], [], $session);

            $this->assertSame(60, $controller->assigned()['resultList']['total']);
            $this->assertSame(2, $controller->assigned()['currentPage']);
            $this->assertSame(20, $controller->queries[0]['body']['from']);
        }

        public function testPagingWithSwitchInUrlKeepsPage()
        {
            $session = ['query' => ['fulltext' => 'karl may'], 'currentPage' => 1];
            $controller = $this->search(['pdfText' => '1', '@widget_0' => ['currentPage' => '2']], [], $session);

            $this->assertSame(2, $controller->assigned()['currentPage']);
        }

        public function testSwitchBackShowsNormalResults()
        {
            $session = ['query' => ['fulltext' => 'karl may', 'pdfText' => true], 'currentPage' => 2];
            $controller = $this->search(['pdfText' => '0'], [], $session);

            $this->assertSame(13, $controller->assigned()['resultList']['total']);
            $this->assertFalse($controller->assigned()['pdfTextChoice']['active']);
            $this->assertSame(1, $controller->assigned()['currentPage']);
        }

        public function testNothingChangesIfSwitchedOff()
        {
            $session = ['query' => ['fulltext' => 'karl may'], 'currentPage' => 1];
            $controller = $this->search(['pdfText' => '1'], [], $session, '0');

            $this->assertCount(1, $controller->queries);
            $this->assertSame(13, $controller->assigned()['resultList']['total']);
            $this->assertArrayNotHasKey('pdfTextChoice', $controller->assigned());
        }

        public function testFailedCountKeepsResults()
        {
            $controller = $this->search([], ['fulltext' => 'karl may'], [], '1', true);

            $this->assertSame(13, $controller->assigned()['resultList']['total']);
            $this->assertNull($controller->assigned()['pdfTextChoice']);
        }

        public function testNormalSearchKnowsOperators()
        {
            $controller = $this->search([], ['fulltext' => 'elbe OR STATE:I'], [], '0');
            $bool = $controller->queries[0]['body']['query']['bool'];

            $this->assertSame('elbe | STATE:I', $bool['should'][0]['simple_query_string']['query']);
            $this->assertSame($bool['should'][0], $bool['should'][1]['has_child']['query']);
            $this->assertSame('1', $bool['minimum_should_match']);
        }

        public function testNormalSearchWithoutOperatorsIsUnchanged()
        {
            $controller = $this->search([], ['fulltext' => 'elbe: "mulde'], [], '0');

            $this->assertSame(
                ['query_string' => ['query' => 'elbe\\: \\"mulde', 'default_operator' => 'AND']],
                $controller->queries[0]['body']['query']['bool']['should'][0]
            );
        }

        public function testPageBehindTheSearchLimitShowsTheLastPossiblePage()
        {
            $session = ['query' => ['fulltext' => 'dresden'], 'currentPage' => 1];
            $controller = $this->search(['@widget_0' => ['currentPage' => '1222']], [], $session, '0');

            $this->assertSame(9980, $controller->queries[0]['body']['from']);
            $this->assertSame(500, $controller->assigned()['currentPage']);
        }

        public function testNumberOfPagesStopsAtTheSearchLimit()
        {
            $this->assertSame(0, SearchFEController::numberOfPages(0, 20));
            $this->assertSame(2, SearchFEController::numberOfPages(21, 20));
            $this->assertSame(500, SearchFEController::numberOfPages(24422, 20));
            // 334 pages would need 10,020 hits
            $this->assertSame(333, SearchFEController::numberOfPages(24422, 30));
            $this->assertSame(0, SearchFEController::numberOfPages(24422, 0));
        }

        public function testPlainLinkToTheSearchPageStartsEmpty()
        {
            $session = ['search' => ['query' => ['fulltext' => 'karl may'], 'currentPage' => 3]];
            TestSearchFEController::$session = $session;
            $_GET = [];
            $_POST = [];

            $controller = new TestSearchFEController();
            $controller->prepare('1', false);
            $controller->searchAction();

            $this->assertSame([], $controller->queries);
            $this->assertSame($session, TestSearchFEController::$session);
        }

        public function testLinkOfTheSearchKeepsTheLastSearch()
        {
            $controller = $this->search([], [], ['query' => ['fulltext' => 'karl may'], 'currentPage' => 3]);

            $this->assertSame(3, $controller->assigned()['currentPage']);
            $this->assertSame(['fulltext' => 'karl may'], $controller->assigned()['query']);
        }

        /** @dataProvider sentForms */
        public function testSentFormRedirectsToTheResults($action, $query, $redirects)
        {
            $old = ['search' => ['query' => ['fulltext' => 'old'], 'currentPage' => 3]];
            TestSearchFEController::$session = $old;
            $_GET = ['tx_dpf_frontendsearch' => ['action' => $action]];
            $_POST = ['tx_dpf_frontendsearch' => ['query' => $query]];

            $controller = new TestSearchFEController();
            $controller->prepare('1', false);
            $controller->{'initialize' . ucfirst($action) . 'Action'}();

            $this->assertSame($redirects, $controller->redirects);
            if ($redirects) {
                $old = [$action => ['query' => $query, 'currentPage' => 1]];
            }
            $this->assertSame($old, TestSearchFEController::$session);
        }

        public function sentForms()
        {
            return [
                'simple search' => ['search', ['fulltext' => 'karl may'], ['search']],
                'extended search' => ['extendedSearch', ['title' => 'karl may', 'doctype' => '0'], ['extendedSearch']],
                'empty simple search' => ['search', ['fulltext' => ''], []],
                'text instead of a list' => ['search', 'karl may', []],
                'empty extended search' => ['extendedSearch', ['title' => '', 'doctype' => '0'], []],
            ];
        }

        public function testResultAddressDoesNotRedirectAgain()
        {
            $controller = $this->search([], [], ['query' => ['fulltext' => 'karl may'], 'currentPage' => 1]);
            $controller->initializeSearchAction();

            $this->assertSame([], $controller->redirects);
            $this->assertSame(13, $controller->assigned()['resultList']['total']);
        }

        /** @dataProvider authorLists */
        public function testShowsAtMostThreeAuthors($authors, $expected)
        {
            $this->assertSame($expected, SearchFEController::shortAuthors($authors));
        }

        public function authorLists()
        {
            return [
                'none' => [[], ''],
                'field is missing' => [null, ''],
                'one' => [['Ada One'], 'Ada One'],
                'three' => [['A', 'B', 'C'], 'A, B, C'],
                'four' => [['A', 'B', 'C', 'D'], 'A, B, C et al.'],
                'blank names' => [['', 'A', ' '], 'A'],
            ];
        }

        public function testHitsHaveShortAuthorsAndTypeNameWithoutDate()
        {
            $hit = $this->search([], ['fulltext' => 'karl may'], [])->assigned()['resultList']['hits'][0];

            $this->assertSame('A, B, C et al.', $hit['authors']);
            $this->assertSame('Artikel', $hit['type']);
        }

        public function testNumberHasNoPdfTextSearch()
        {
            $controller = $this->search([], ['fulltext' => '12345'], []);

            $this->assertCount(1, $controller->queries);
            $this->assertNull($controller->assigned()['pdfTextChoice']);
        }
    }

    /** Search controller without session, repositories and Elasticsearch. */
    class TestSearchFEController extends SearchFEController
    {
        public static $session = [];
        public $queries = [];
        public $redirects = [];
        public $settings;
        public $view;
        private $failingCount;

        public function prepare($pdfTextSearch, $failingCount)
        {
            $this->failingCount = $failingCount;
            $this->settings = ['pdfTextSearch' => $pdfTextSearch, 'list' => ['paginate' => ['itemsPerPage' => 20]]];
            $this->view = new class {
                public $values = [];

                public function assign($name, $value)
                {
                    $this->values[$name] = $value;
                }
            };
        }

        public function assigned()
        {
            return $this->view->values;
        }

        public function getSessionData($key)
        {
            return self::$session;
        }

        public function setSessionData($key, $data)
        {
            self::$session = $data;
        }

        protected function redirect($actionName, $controllerName = null, $extensionName = null, array $arguments = null, $pageUid = null, $delay = 0, $statusCode = 303)
        {
            $this->redirects[] = $actionName;
        }

        protected function documentTypeNames()
        {
            return ['article' => 'Artikel'];
        }

        public function resultsFilter($query, $showDeleted = false)
        {
            return $query;
        }

        public function getResultList($query, $type)
        {
            $this->queries[] = $query;
            if ($this->failingCount && count($this->queries) > 1) {
                throw new \Exception('Elasticsearch is down');
            }
            if (isset($query['body']['script_fields'])) {
                return ['total' => 1, 'hits' => [['_id' => 'qucosa:1/ATT-0', 'fields' => ['pages' => [47]]]]];
            }
            $total = 13;
            if (strpos(json_encode($query), 'pdf_text') !== false) {
                $total = 60;
            }

            $file = ['_id' => 'qucosa:1/ATT-0', 'highlight' => ['fulltext' => ['Karl May']]];

            return ['total' => $total, 'hits' => [[
                '_id' => 'qucosa:1',
                '_source' => ['_dissemination' => ['_content' => ['author' => ['A', 'B', 'C', 'D'], 'doctype' => 'article']]],
                'matched_queries' => ['pdf_text'],
                'inner_hits' => ['datastream' => ['hits' => ['hits' => [$file]]]],
            ]]];
        }
    }
}
