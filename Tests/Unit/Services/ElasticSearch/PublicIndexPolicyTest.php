<?php
namespace EWW\Dpf\Tests\Unit\Services\ElasticSearch;

use EWW\Dpf\Domain\Workflow\DocumentWorkflow;
use EWW\Dpf\Services\ElasticSearch\PublicIndexPolicy;
use PHPUnit\Framework\TestCase;

class PublicIndexPolicyTest extends TestCase
{
    /**
     * @test
     * @dataProvider transitions
     */
    public function transitionDecidesPublicIndexAction($transition, $expected)
    {
        $this->assertSame($expected, PublicIndexPolicy::actionFor($transition));
    }

    public function transitions()
    {
        return [
            'first publish'            => [DocumentWorkflow::TRANSITION_RELEASE_PUBLISH, PublicIndexPolicy::SYNC],
            'activate'                 => [DocumentWorkflow::TRANSITION_RELEASE_ACTIVATE, PublicIndexPolicy::SYNC],
            'edit of an active doc'    => [DocumentWorkflow::TRANSITION_REMOTE_UPDATE, PublicIndexPolicy::SYNC],
            'postpone'                 => [DocumentWorkflow::TRANSITION_POSTPONE, PublicIndexPolicy::REMOVE],
            'discard'                  => [DocumentWorkflow::TRANSITION_DISCARD, PublicIndexPolicy::REMOVE],
            'local working copy save'  => [DocumentWorkflow::TRANSITION_IN_PROGRESS, PublicIndexPolicy::NONE],
            'no transition'            => [null, PublicIndexPolicy::NONE],
        ];
    }
}
