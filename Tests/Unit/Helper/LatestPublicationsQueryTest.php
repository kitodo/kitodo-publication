<?php
namespace EWW\Dpf\Tests\Unit\Helper;

use EWW\Dpf\Helper\LatestPublicationsQuery;
use PHPUnit\Framework\TestCase;

class LatestPublicationsQueryTest extends TestCase
{
    private $filter = ['body' => ['query' => ['bool' => ['must' => [['term' => ['OWNER_ID' => 'example-client']]]]]]];

    public function testReturnsFirstDocumentsSortedByPublicationDate()
    {
        $query = LatestPublicationsQuery::build($this->filter, '5');

        $this->assertSame(0, $query['body']['from']);
        $this->assertSame(5, $query['body']['size']);
        $this->assertSame(
            [['distribution_date' => ['order' => 'desc']], ['CREATED_DATE' => ['order' => 'desc']]],
            $query['body']['sort']
        );
        $this->assertSame($this->filter['body']['query'], $query['body']['query']);
    }

    /**
     * @dataProvider disabledSettings
     */
    public function testIsOffWithoutPositiveNumber($setting)
    {
        $this->assertNull(LatestPublicationsQuery::build($this->filter, $setting));
    }

    public function disabledSettings()
    {
        return [[null], [''], ['0'], ['-1'], ['abc']];
    }
}
