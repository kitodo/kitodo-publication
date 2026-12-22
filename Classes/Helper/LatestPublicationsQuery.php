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
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace EWW\Dpf\Helper;

/**
 * Elasticsearch query for the most recently published documents.
 *
 * Shown by the frontend search when there is no search input.
 */
class LatestPublicationsQuery
{
    /**
     * @param array $filterQuery query with the client and state filter
     * @param mixed $count       plugin setting latestDocuments
     * @return array|null null if the list is switched off
     */
    public static function build(array $filterQuery, $count)
    {
        if ((int) $count < 1) {
            return null;
        }

        $filterQuery['body']['from'] = 0;
        $filterQuery['body']['size'] = (int) $count;
        // CREATED_DATE orders documents that only have a day as publication date
        $filterQuery['body']['sort'] = [
            ['distribution_date' => ['order' => 'desc']],
            ['CREATED_DATE' => ['order' => 'desc']],
        ];

        return $filterQuery;
    }
}
