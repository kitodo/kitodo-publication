<?php
namespace EWW\Dpf\Tests\Unit\Controller;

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

use EWW\Dpf\Helper\SlubInfoHelper;
use PHPUnit\Framework\TestCase;

class GetFileControllerTest extends TestCase
{
    // --- fixtures -----------------------------------------------------------

    /**
     * Minimal SLUB-INFO with one downloadable and one non-downloadable attachment.
     * Uses synthetic IDs — no real document data.
     */
    private function slubInfoTwoAttachments(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<info xmlns:slub="http://slub-dresden.de/">
  <slub:attachments>
    <slub:attachment ref="DS-ALPHA" isDownloadable="yes"/>
    <slub:attachment ref="DS-BETA"  isDownloadable="no"/>
  </slub:attachments>
</info>
XML;
    }

    /** SLUB-INFO with no attachments at all. */
    private function slubInfoNoAttachments(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<info xmlns:slub="http://slub-dresden.de/">
  <slub:attachments/>
</info>
XML;
    }

    /** SLUB-INFO with several attachments, all marked downloadable. */
    private function slubInfoAllDownloadable(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<info xmlns:slub="http://slub-dresden.de/">
  <slub:attachments>
    <slub:attachment ref="DS-001" isDownloadable="yes"/>
    <slub:attachment ref="DS-002" isDownloadable="yes"/>
    <slub:attachment ref="DS-003" isDownloadable="yes"/>
  </slub:attachments>
</info>
XML;
    }

    /** SLUB-INFO where the isDownloadable attribute is missing entirely. */
    private function slubInfoMissingAttribute(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<info xmlns:slub="http://slub-dresden.de/">
  <slub:attachments>
    <slub:attachment ref="DS-GAMMA"/>
  </slub:attachments>
</info>
XML;
    }

    // --- tests --------------------------------------------------------------

    public function testDownloadableAttachmentReturnsTrue(): void
    {
        $this->assertTrue(SlubInfoHelper::isDownloadable($this->slubInfoTwoAttachments(), 'DS-ALPHA'));
    }

    public function testNonDownloadableAttachmentReturnsFalse(): void
    {
        $this->assertFalse(SlubInfoHelper::isDownloadable($this->slubInfoTwoAttachments(), 'DS-BETA'));
    }

    public function testUnknownDsidReturnsFalse(): void
    {
        $this->assertFalse(SlubInfoHelper::isDownloadable($this->slubInfoTwoAttachments(), 'DS-UNKNOWN'));
    }

    public function testNoAttachmentsReturnsFalse(): void
    {
        $this->assertFalse(SlubInfoHelper::isDownloadable($this->slubInfoNoAttachments(), 'DS-ALPHA'));
    }

    public function testAllDownloadableReturnsTrue(): void
    {
        $this->assertTrue(SlubInfoHelper::isDownloadable($this->slubInfoAllDownloadable(), 'DS-002'));
    }

    public function testMissingIsDownloadableAttributeReturnsFalse(): void
    {
        $this->assertFalse(SlubInfoHelper::isDownloadable($this->slubInfoMissingAttribute(), 'DS-GAMMA'));
    }

    public function testInvalidXmlThrowsException(): void
    {
        $this->expectException(\Exception::class);
        SlubInfoHelper::isDownloadable('not valid xml <<<', 'DS-ALPHA');
    }

    public function testDsidIsCaseSensitive(): void
    {
        // XPath @ref match is exact — "ds-alpha" must not match "DS-ALPHA"
        $this->assertFalse(SlubInfoHelper::isDownloadable($this->slubInfoTwoAttachments(), 'ds-alpha'));
    }

    public function testXPathInjectionPayloadReturnsFalse(): void
    {
        // Injection attempt: ' or "1"="1 would match all downloadable attachments
        // if $dsid were interpolated into the XPath query. Must return false.
        $this->assertFalse(SlubInfoHelper::isDownloadable($this->slubInfoTwoAttachments(), '" or "1"="1'));
    }

    // --- sanitizeFilenameLabel tests ----------------------------------------

    public function testSanitizeFilenameLabelStripsUnsafeChars(): void
    {
        $result = SlubInfoHelper::sanitizeFilenameLabel('File/Name:With*Bad?Chars', 'pdf');
        $this->assertStringNotContainsString('/', $result);
        $this->assertStringNotContainsString(':', $result);
        $this->assertStringNotContainsString('*', $result);
        $this->assertStringNotContainsString('?', $result);
        $this->assertStringEndsWith('.pdf', $result);
    }

    public function testSanitizeFilenameLabelEmptyInputReturnsEmpty(): void
    {
        $this->assertSame('', SlubInfoHelper::sanitizeFilenameLabel('', 'pdf'));
        $this->assertSame('', SlubInfoHelper::sanitizeFilenameLabel('___', 'pdf'));
        $this->assertSame('', SlubInfoHelper::sanitizeFilenameLabel('   ', 'pdf'));
    }

    public function testSanitizeFilenameLabelAppendsExtension(): void
    {
        $this->assertSame('Digitale_Signatur.txt', SlubInfoHelper::sanitizeFilenameLabel('Digitale Signatur', 'txt'));
        $this->assertSame('Kapitel_1.pdf', SlubInfoHelper::sanitizeFilenameLabel('Kapitel 1', 'pdf'));
    }

    public function testSanitizeFilenameLabelReplacesSpacesWithUnderscores(): void
    {
        $this->assertSame('Volltext_(pdf).pdf', SlubInfoHelper::sanitizeFilenameLabel('Volltext (pdf)', 'pdf'));
        $this->assertSame('multiple_spaces.txt', SlubInfoHelper::sanitizeFilenameLabel('multiple   spaces', 'txt'));
    }

    public function testSanitizeFilenameLabelStripsExistingExtension(): void
    {
        // Label already has extension — strip it, use MIME-derived one
        $this->assertSame('dissertation.pdf', SlubInfoHelper::sanitizeFilenameLabel('dissertation.pdf', 'pdf'));
        $this->assertSame('my.file.v2.pdf', SlubInfoHelper::sanitizeFilenameLabel('my.file.v2.pdf', 'pdf'));
    }

    public function testSanitizeFilenameLabelWithNoExtension(): void
    {
        $this->assertSame('Volltext_(pdf)', SlubInfoHelper::sanitizeFilenameLabel('Volltext (pdf)', ''));
    }

    public function testSanitizeFilenameLabelTrimsEdgeUnderscores(): void
    {
        $result = SlubInfoHelper::sanitizeFilenameLabel('/leading-slash', 'pdf');
        $this->assertStringStartsNotWith('_', $result);
        $this->assertStringEndsWith('.pdf', $result);
    }

    public function testSanitizeFilenameLabelStripsControlChars(): void
    {
        $result = SlubInfoHelper::sanitizeFilenameLabel("File\x00Name\x1f", 'pdf');
        $this->assertStringNotContainsString("\x00", $result);
        $this->assertStringNotContainsString("\x1f", $result);
        $this->assertStringEndsWith('.pdf', $result);
    }

    // --- isValidPid tests ---------------------------------------------------

    /** @dataProvider validPidProvider */
    public function testIsValidPidAcceptsValidFormats(string $pid): void
    {
        $this->assertTrue(SlubInfoHelper::isValidPid($pid));
    }

    public function validPidProvider(): array
    {
        return [
            'numeric localId'         => ['repo-x:99999'],
            'alpha localId'           => ['repo-x:abcdef'],
            'mixed localId'           => ['repo-x:abc123'],
            'hyphen in namespace'     => ['repo-ns:123'],
            'hyphen in localId'       => ['repo-x:abc-123'],
            'underscore in localId'   => ['repo-x:abc_123'],
            'dot in localId'          => ['repo-x:abc.123'],
            'long namespace'          => ['longnamespace:1'],
        ];
    }

    /** @dataProvider invalidPidProvider */
    public function testIsValidPidRejectsInvalidFormats(string $pid): void
    {
        $this->assertFalse(SlubInfoHelper::isValidPid($pid));
    }

    public function invalidPidProvider(): array
    {
        return [
            'no colon'                => ['repoonly'],
            'empty string'            => [''],
            'starts with digit'       => ['1repo:123'],
            'path traversal'          => ['repo:123/../../etc'],
            'encoded slash'           => ['repo:123%2F..%2F..'],
            'space in localId'        => ['repo:123 456'],
            'double colon'            => ['repo::123'],
            'trailing colon'          => ['repo:'],
            'leading colon'           => [':123'],
            'injection chars'         => ['repo:123" or "1"="1'],
            'newline'                 => ["repo:123\n456"],
            'null byte'               => ["repo:123\x00456"],
        ];
    }

    // --- isValidDsid tests --------------------------------------------------

    /** @dataProvider validDsidProvider */
    public function testIsValidDsidAcceptsValidFormats(string $dsid): void
    {
        $this->assertTrue(SlubInfoHelper::isValidDsid($dsid));
    }

    public function validDsidProvider(): array
    {
        return [
            'uppercase with hyphen'   => ['ATT-0'],
            'all caps'                => ['SLUB-INFO'],
            'all caps no hyphen'      => ['MODS'],
            'mixed case'              => ['MyDatastream'],
            'with digits'             => ['ATT-12'],
            'with dot'                => ['DS.1'],
            'with underscore'         => ['DS_MAIN'],
            'single char'             => ['X'],
        ];
    }

    /** @dataProvider invalidDsidProvider */
    public function testIsValidDsidRejectsInvalidFormats(string $dsid): void
    {
        $this->assertFalse(SlubInfoHelper::isValidDsid($dsid));
    }

    public function invalidDsidProvider(): array
    {
        return [
            'empty string'            => [''],
            'path traversal'          => ['../etc/passwd'],
            'encoded slash'           => ['ATT%2F0'],
            'space'                   => ['ATT 0'],
            'injection chars'         => ['" or "1"="1'],
            'slash'                   => ['ATT/0'],
            'null byte'               => ["ATT\x00"],
            'colon'                   => ['ATT:0'],
        ];
    }

    /**
     * @dataProvider inactiveKeyProvider
     */
    public function testInactiveKeyOnlyMatchesConfiguredKey(bool $expected, $configured, $given): void
    {
        $this->assertSame($expected, SlubInfoHelper::isInactiveKeyValid($configured, $given));
    }

    public function inactiveKeyProvider(): array
    {
        return [
            'right key' => [true, 'own-secret', 'own-secret'],
            'wrong key' => [false, 'own-secret', 'other'],
            'no key in the request' => [false, 'own-secret', null],
            'nothing configured, no key in the request' => [false, null, null],
            'empty configuration, empty key' => [false, '', ''],
            'nothing configured, empty key' => [false, null, ''],
            'only spaces configured' => [false, ' ', ' '],
            'array in the request' => [false, 'Array', ['x']],
            'zero is no wildcard' => [false, '0', '00'],
        ];
    }

    /**
     * @dataProvider notFoundHeaderProvider
     */
    public function testOnlyMissingDocumentsCountAsNotFound(bool $expected, array $headers): void
    {
        $this->assertSame($expected, SlubInfoHelper::isNotFound($headers));
    }

    public function notFoundHeaderProvider(): array
    {
        return [
            'missing' => [true, ['HTTP/1.1 404 ', 'Content-Type: text/plain']],
            'missing with reason' => [true, ['HTTP/1.1 404 Not Found']],
            'purged' => [true, ['HTTP/1.1 410 Gone']],
            'missing after a redirect' => [true, ['HTTP/1.1 302 Found', 'Location: /x', 'HTTP/1.1 404 Not Found']],
            'found' => [false, ['HTTP/1.1 200 OK']],
            'no login' => [false, ['HTTP/1.1 401 Unauthorized']],
            'server error' => [false, ['HTTP/1.1 500 Internal Server Error', 'X-Info: 404']],
            'not available' => [false, ['HTTP/1.1 503 Service Unavailable']],
            'no answer' => [false, []],
        ];
    }
}
