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

use EWW\Dpf\Updates\FixLandingPageSeparatorsUpdate;
use Nimut\TestingFramework\TestCase\UnitTestCase;

class FixLandingPageSeparatorsUpdateTest extends UnitTestCase
{
    public function testGetIdentifier()
    {
        $this->assertSame('dpfFixLandingPageSeparators', (new FixLandingPageSeparatorsUpdate())->getIdentifier());
    }

    /** Slot 1 with tabs, slot 2 with spaces, as in the live row (CRLF throughout). */
    private function fundingFixture(): string
    {
        return "value.cObject = COA\r\nvalue.cObject {\r\n"
            . "\t10 = TEXT\r\n\t10.value = {field:project_1}\r\n\t10.insertData = 1\r\n"
            . "\t20 = TEXT\r\n\t20 {\r\n"
            . "\t\tvalue = {field:project_1_en}\r\n\t\tvalue.insertData = 1\r\n"
            . "\t\tvalue.wrap = / |\r\n\t\tvalue.required = 1\r\n\t}\r\n}\r\n"
            . "value.cObject = COA\r\nvalue.cObject {\r\n"
            . "\t10 = TEXT\r\n\t10.value = {field:project_2}\r\n\t10.insertData = 1\r\n"
            . "\t20 = TEXT\r\n\t20 {\r\n"
            . "    value = {field:project_2_en}\r\n    value.insertData = 1\r\n"
            . "    value.wrap = / |\r\n    value.required = 1\r\n\t}\r\n}\r\n";
    }

    /** The old block tested `required` on the literal placeholder, so the "/" always printed. */
    public function testFundingReadsTheFieldDirectlyAndKeepsTheSpaces()
    {
        $result = (new FixLandingPageSeparatorsUpdate())->fixFundingWrap($this->fundingFixture());

        foreach ([1, 2] as $slot) {
            $this->assertStringContainsString("field = project_{$slot}_en\r\n", $result);
            $this->assertStringNotContainsString("value = {field:project_{$slot}_en}", $result);
        }
        $this->assertSame(2, substr_count($result, 'noTrimWrap = | / ||'));
        $this->assertSame(2, substr_count($result, "required = 1\r\n"));
        $this->assertStringNotContainsString('value.wrap = / |', $result);
    }

    public function testFundingFixIsIdempotent()
    {
        $update = new FixLandingPageSeparatorsUpdate();
        $once = $update->fixFundingWrap($this->fundingFixture());

        $this->assertSame($once, $update->fixFundingWrap($once));
    }

    public function testFundingFixSkipsSlotsWithUnexpectedStructure()
    {
        $unexpected = "value = {field:project_1_en}\r\nsomething.else = 1\r\n";

        $this->assertSame($unexpected, (new FixLandingPageSeparatorsUpdate())->fixFundingWrap($unexpected));
    }

    /** A space before the hidden affiliation span made the inline dd end in a space ("Meyer , Thieme"). */
    public function testAuthorFirstSlotLosesTheSpaceBeforeTheAffiliationSpan()
    {
        $wrap = 'value.override = <dd class="author">{field:author1} <span class="affiliation" style="display:none;">{field:authorIds1}</span></dd>';

        $result = (new FixLandingPageSeparatorsUpdate())->fixNameSpacing('authors', $wrap);

        $this->assertSame(
            'value.override = <dd class="author">{field:author1}<span class="affiliation" style="display:none;">{field:authorIds1}</span></dd>',
            $result
        );
    }

    public function testAuthorFirstSlotWithTooltipIsFixedToo()
    {
        $wrap = '<dd class="author" title="{field:authorIds1}">{field:author1} <span class="affiliation"';

        $this->assertSame(
            '<dd class="author" title="{field:authorIds1}">{field:author1}<span class="affiliation"',
            (new FixLandingPageSeparatorsUpdate())->fixNameSpacing('authors', $wrap)
        );
    }

    public function testEditorFirstSlotLosesTheSpaceBeforeTheAffiliationSpan()
    {
        $wrap = 'value.dataWrap = <li>{field:publisher1} <span class="affiliation" style="display:none;">{field:publisherIds1}</span></li>';

        $result = (new FixLandingPageSeparatorsUpdate())->fixNameSpacing('publisher', $wrap);

        $this->assertStringContainsString('{field:publisher1}<span class="affiliation"', $result);
    }

    public function testNameSpacingFixIgnoresOtherRowsAndIsIdempotent()
    {
        $update = new FixLandingPageSeparatorsUpdate();
        $wrap = '<dd>{field:author1} <span class="affiliation"';

        $this->assertSame($wrap, $update->fixNameSpacing('title', $wrap));

        $once = $update->fixNameSpacing('authors', $wrap);
        $this->assertSame($once, $update->fixNameSpacing('authors', $once));
    }
}
