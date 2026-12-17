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

use EWW\Dpf\Updates\AddInCopyrightLabelToLicenceUpdate;
use Nimut\TestingFramework\TestCase\UnitTestCase;

class AddInCopyrightLabelToLicenceUpdateTest extends UnitTestCase
{
    private const IMG = '<img height="20" src="https://rightsstatements.org/files/buttons/InC.dark-white-interior.svg" />';

    private function wrap(string $inCReplace): string
    {
        return "key.wrap = <dt>|</dt>\r\n"
            . "value.replacement.1.search = https://creativecommons.org/licenses/by/4.0/\r\n"
            . "value.replacement.1.replace = <img style=\"border-width:0\" src=\"x.png\" />CC BY 4.0 \r\n"
            . "value.replacement.7.search = https://rightsstatements.org/page/InC/1.0/\r\n"
            . "value.replacement.7.replace = " . $inCReplace . "\r\n"
            . "value.replacement.8.search = https://creativecommons.org/publicdomain/zero/1.0/\r\n"
            . "value.wrap = <dd class=\"licence\">|</dd>";
    }

    public function testAppendsTextAfterImageLikeTheCcLicences()
    {
        $fixed = (new AddInCopyrightLabelToLicenceUpdate())->computeFix($this->wrap(self::IMG));

        $this->assertSame($this->wrap(self::IMG . 'In Copyright '), $fixed);
    }

    public function testKeepsCrLfLineEndings()
    {
        $fixed = (new AddInCopyrightLabelToLicenceUpdate())->computeFix($this->wrap(self::IMG));

        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $fixed));
    }

    public function testIsIdempotent()
    {
        $update = new AddInCopyrightLabelToLicenceUpdate();
        $once = $update->computeFix($this->wrap(self::IMG));

        $this->assertNull($update->computeFix($once));
    }

    public function testLeavesWrapWithoutTheInCopyrightRuleAlone()
    {
        $wrap = "key.wrap = <dt>|</dt>\r\nvalue.wrap = <dd>|</dd>";

        $this->assertNull((new AddInCopyrightLabelToLicenceUpdate())->computeFix($wrap));
    }

    public function testLeavesAnEditedReplacementAlone()
    {
        $edited = self::IMG . 'Urheberrechtsschutz ';

        $this->assertNull((new AddInCopyrightLabelToLicenceUpdate())->computeFix($this->wrap($edited)));
    }
}
