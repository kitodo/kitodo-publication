<?php

namespace EWW\Dpf\Tests\Unit\Security;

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

use EWW\Dpf\Security\CollectionAccess;
use Nimut\TestingFramework\TestCase\UnitTestCase;

class CollectionAccessTest extends UnitTestCase
{
    private const ALLOWED = '127.0.0.1,194.95.144.0/24,2001:db8::/32';

    private function modsExtensionXml(string $collections): string
    {
        return <<<XML
<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3" xmlns:slub="http://slub-dresden.de/">
  <mets:dmdSec ID="DMD_1"><mets:mdWrap MDTYPE="MODS"><mets:xmlData>
    <mods:mods><mods:extension><slub:info><slub:collections>$collections</slub:collections></slub:info></mods:extension></mods:mods>
  </mets:xmlData></mets:mdWrap></mets:dmdSec>
</mets:mets>
XML;
    }

    private function techMdXml(string $collections): string
    {
        return <<<XML
<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3" xmlns:slub="http://slub-dresden.de/">
  <mets:amdSec><mets:techMD ID="TECH_1"><mets:mdWrap MDTYPE="OTHER"><mets:xmlData>
    <slub:info><slub:collections>$collections</slub:collections></slub:info>
  </mets:xmlData></mets:mdWrap></mets:techMD></mets:amdSec>
</mets:mets>
XML;
    }

    private function hostOnlyXml(): string
    {
        return <<<XML
<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3" xmlns:slub="http://slub-dresden.de/">
  <mets:dmdSec ID="DMD_1"><mets:mdWrap MDTYPE="MODS"><mets:xmlData>
    <mods:mods>
      <mods:extension><slub:info><slub:collections><slub:collection>fis_extern</slub:collection></slub:collections></slub:info></mods:extension>
      <mods:relatedItem type="host"><mods:extension><slub:info><slub:collections><slub:collection>fulltext</slub:collection></slub:collections></slub:info></mods:extension></mods:relatedItem>
    </mods:mods>
  </mets:xmlData></mets:mdWrap></mets:dmdSec>
</mets:mets>
XML;
    }

    public function testFulltextInModsExtensionIsFulltext()
    {
        $xml = $this->modsExtensionXml(
            '<slub:collection>fis_extern</slub:collection><slub:collection>fulltext</slub:collection>'
        );
        $this->assertTrue(CollectionAccess::isFulltextXml($xml));
    }

    public function testFulltextInTechMdIsFulltext()
    {
        $this->assertTrue(CollectionAccess::isFulltextXml(
            $this->techMdXml('<slub:collection> fulltext </slub:collection>')
        ));
    }

    public function testOtherCollectionsAreNotFulltext()
    {
        $this->assertFalse(CollectionAccess::isFulltextXml(
            $this->modsExtensionXml('<slub:collection>fis_ULaffiliated</slub:collection>')
        ));
    }

    public function testNoCollectionsIsNotFulltext()
    {
        $this->assertFalse(CollectionAccess::isFulltextXml($this->modsExtensionXml('')));
    }

    public function testFulltextOfHostRelatedItemDoesNotCount()
    {
        $this->assertFalse(CollectionAccess::isFulltextXml($this->hostOnlyXml()));
    }

    public function testUnparsableXmlIsNotFulltext()
    {
        $this->assertFalse(CollectionAccess::isFulltextXml('<not-xml'));
        $this->assertFalse(CollectionAccess::isFulltextXml(''));
    }

    public function testClientIpInAllowedListIsInternal()
    {
        $this->assertTrue(CollectionAccess::isInternalClient('127.0.0.1', self::ALLOWED));
        $this->assertTrue(CollectionAccess::isInternalClient('194.95.144.77', self::ALLOWED));
        $this->assertTrue(CollectionAccess::isInternalClient('2001:db8::1', self::ALLOWED));
    }

    public function testClientIpOutsideAllowedListIsExternal()
    {
        $this->assertFalse(CollectionAccess::isInternalClient('194.95.145.1', self::ALLOWED));
        $this->assertFalse(CollectionAccess::isInternalClient('203.0.113.9', self::ALLOWED));
        $this->assertFalse(CollectionAccess::isInternalClient('2001:db9::1', self::ALLOWED));
    }

    public function testEmptyListOrEmptyIpIsNeverInternal()
    {
        $this->assertFalse(CollectionAccess::isInternalClient('127.0.0.1', ''));
        $this->assertFalse(CollectionAccess::isInternalClient('', self::ALLOWED));
    }

    public function testWildcardListEntryDoesNotOpenEverything()
    {
        $this->assertFalse(CollectionAccess::isInternalClient('203.0.113.9', '*'));
        $this->assertFalse(CollectionAccess::isInternalClient('203.0.113.9', '0.0.0.0/0'));
    }

    public function testFulltextIsViewableByEveryone()
    {
        $this->assertTrue(CollectionAccess::mayView(true, false, false));
    }

    public function testNonFulltextIsHiddenFromExternalClientWithoutToken()
    {
        $this->assertFalse(CollectionAccess::mayView(false, false, false));
    }

    public function testNonFulltextIsViewableByInternalClient()
    {
        $this->assertTrue(CollectionAccess::mayView(false, true, false));
    }

    public function testNonFulltextIsViewableWithValidToken()
    {
        $this->assertTrue(CollectionAccess::mayView(false, false, true));
    }

    public function testPublicFulltextHasNoNotice()
    {
        $this->assertSame('', CollectionAccess::internalNotice(true, false));
    }

    public function testNonFulltextWithoutTokenIsSeenByIpOnly()
    {
        $this->assertSame('ipOnly', CollectionAccess::internalNotice(false, false));
    }

    public function testNonFulltextPreviewNamesBothReasons()
    {
        $this->assertSame('previewNotFulltext', CollectionAccess::internalNotice(false, true));
    }

    public function testPreviewOfFulltextGetsPreviewNotice()
    {
        $this->assertSame('preview', CollectionAccess::internalNotice(true, true));
    }

    public function testClientIpIgnoresForwardedForHeader()
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '194.95.144.77';

        $this->assertSame('203.0.113.9', CollectionAccess::clientIp());

        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    }
}
