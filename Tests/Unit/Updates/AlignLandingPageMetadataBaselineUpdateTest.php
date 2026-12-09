<?php

namespace EWW\Dpf\Tests\Unit\Updates;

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

use EWW\Dpf\Updates\AlignLandingPageMetadataBaselineUpdate;
use Nimut\TestingFramework\TestCase\UnitTestCase;

class AlignLandingPageMetadataBaselineUpdateTest extends UnitTestCase
{
    private function row(int $uid, string $indexName, array $override = []): array
    {
        return array_merge([
            'uid' => $uid,
            'pid' => 5,
            'index_name' => $indexName,
            'label' => 'x',
            'wrap' => '',
            'sorting' => 100,
            'hidden' => 0,
            'sys_language_uid' => 0,
            'l18n_parent' => 0,
            'xpath' => '',
            'is_listed' => 0,
            'is_sortable' => 0,
            'format' => 0,
            'format_type' => '',
            'xpath_sorting' => '',
            'default_value' => '',
        ], $override);
    }

    public function testInsertsRowsThatExistOnlyInTheReferenceSystem()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([$this->row(1, 'edition')]);

        $inserted = array_column($changes['inserts'], null, 'index_name');
        $this->assertArrayHasKey('genre', $inserted);
        $this->assertSame('./mods:genre', $inserted['genre']['xpath']);
        $this->assertSame(5, $inserted['genre']['pid']);
        $this->assertSame(0, $inserted['genre']['deleted']);
    }

    public function testDoesNotInsertARowThatAlreadyExists()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([
            $this->row(1, 'genre', ['hidden' => 1]),
        ]);

        $this->assertNotContains('genre', array_column($changes['inserts'], 'index_name'));
    }

    public function testUpdatesOnlyTheDifferingColumns()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([
            $this->row(7, 'classification_swd', ['hidden' => 0, 'label' => 'untouched']),
        ]);

        $this->assertSame(['hidden' => '1'], $changes['updates'][7]);
    }

    public function testOverlayRowIsMatchedByLanguageNotByIndexNameAlone()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([
            $this->row(7, 'classification_swd', ['hidden' => 0]),
            $this->row(8, 'classification_swd', ['hidden' => 0, 'sys_language_uid' => 1, 'l18n_parent' => 7]),
        ]);

        $this->assertSame(['hidden' => '1'], $changes['updates'][7]);
        $this->assertSame(['hidden' => '1'], $changes['updates'][8]);
    }

    public function testNoChangeOnceTheRowMatches()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([
            $this->row(7, 'classification_swd', ['hidden' => '1']),
        ]);

        $this->assertArrayNotHasKey(7, $changes['updates']);
    }

    public function testNullAndEmptyStringCountAsEqual()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([
            $this->row(7, 'edition', ['default_value' => null, 'xpath_sorting' => null]),
        ]);

        $this->assertArrayNotHasKey('default_value', $changes['updates'][7] ?? []);
        $this->assertArrayNotHasKey('xpath_sorting', $changes['updates'][7] ?? []);
    }

    public function testSkipsAnAmbiguousMatch()
    {
        $changes = (new AlignLandingPageMetadataBaselineUpdate())->computeChanges([
            $this->row(7, 'classification_swd', ['hidden' => 0]),
            $this->row(8, 'classification_swd', ['hidden' => 0]),
        ]);

        $this->assertSame([], $changes['updates']);
    }

    public function testSecondRunChangesNothing()
    {
        $wizard = new AlignLandingPageMetadataBaselineUpdate();
        $rows = [$this->row(7, 'classification_swd', ['hidden' => 0])];

        $first = $wizard->computeChanges($rows);
        foreach ($first['updates'] as $uid => $fields) {
            $rows[0] = array_merge($rows[0], $fields);
        }
        $nextUid = 100;
        foreach ($first['inserts'] as $insert) {
            $rows[] = array_merge($this->row($nextUid++, $insert['index_name']), $insert);
        }

        $second = $wizard->computeChanges($rows);

        $this->assertSame([], $second['inserts']);
        $this->assertSame([], $second['updates']);
    }
}
