<?php
namespace EWW\Dpf\Services\ElasticSearch;

use EWW\Dpf\Domain\Workflow\DocumentWorkflow;

/**
 * Decides what a workflow transition does to the public search index.
 *
 * SYNC lets the mapper decide: it writes the entry when the document is public
 * and deletes it when not (for example after the "fulltext" collection was removed).
 */
class PublicIndexPolicy
{
    const SYNC = 'sync';
    const REMOVE = 'remove';
    const NONE = 'none';

    /**
     * @param string|null $workflowTransition
     * @return string
     */
    public static function actionFor($workflowTransition): string
    {
        switch ($workflowTransition) {
            case DocumentWorkflow::TRANSITION_RELEASE_PUBLISH:
            case DocumentWorkflow::TRANSITION_RELEASE_ACTIVATE:
            case DocumentWorkflow::TRANSITION_REMOTE_UPDATE:
                return self::SYNC;
            case DocumentWorkflow::TRANSITION_POSTPONE:
            case DocumentWorkflow::TRANSITION_DISCARD:
                return self::REMOVE;
        }
        return self::NONE;
    }
}
