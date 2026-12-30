<?php
namespace EWW\Dpf\Tests\Unit\Helper;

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

use EWW\Dpf\Helper\AccelRedirect;
use PHPUnit\Framework\TestCase;

class AccelRedirectTest extends TestCase
{
    const URI = 'http://fedora.example:8080/fcrepo/rest/qucosa/qucosa-123/ATT-0';

    public function testBuildsInternalPathForFedoraUri(): void
    {
        $this->assertSame(
            '/_fedora/fcrepo/rest/qucosa/qucosa-123/ATT-0',
            AccelRedirect::path(self::URI, '/_fedora', 'fedora.example:8080')
        );
    }

    public function testIgnoresTrailingSlashes(): void
    {
        $this->assertSame(
            '/_fedora/fcrepo/rest/qucosa/qucosa-123/ATT-0',
            AccelRedirect::path(self::URI, '/_fedora/', 'fedora.example:8080/')
        );
    }

    /**
     * @dataProvider noHandoverProvider
     */
    public function testReturnsEmptyStringWithoutHandover(string $uri, string $prefix, string $host): void
    {
        $this->assertSame('', AccelRedirect::path($uri, $prefix, $host));
    }

    public function noHandoverProvider(): array
    {
        return [
            'server offers no handover'      => [self::URI, '', 'fedora.example:8080'],
            'no Fedora host configured'      => [self::URI, '/_fedora', ''],
            'file on another host'           => ['http://other.example/file.pdf', '/_fedora', 'fedora.example:8080'],
            'host name is only a prefix'     => ['http://fedora.example:8080.evil.example/x', '/_fedora', 'fedora.example:8080'],
            'local file'                     => ['/var/www/uploads/file.pdf', '/_fedora', 'fedora.example:8080'],
            'path traversal'                 => ['http://fedora.example:8080/fcrepo/../secret', '/_fedora', 'fedora.example:8080'],
            'encoded path traversal'         => ['http://fedora.example:8080/fcrepo/%2E%2e/secret', '/_fedora', 'fedora.example:8080'],
            'line break in URI'              => ["http://fedora.example:8080/x\r\nSet-Cookie: a=b", '/_fedora', 'fedora.example:8080'],
        ];
    }
}
