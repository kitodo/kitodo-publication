<?php
namespace EWW\Dpf\Tests\Unit\Security;

use EWW\Dpf\Security\RemoteUrl;
use PHPUnit\Framework\TestCase;

/**
 * Editors enter the address of a file and the server fetches it. That must not
 * reach internal services or local files.
 */
class RemoteUrlTest extends TestCase
{
    /** @dataProvider urls */
    public function testOnlyPublicWebAddressesAreAllowed(string $url, bool $expected): void
    {
        $this->assertSame($expected, RemoteUrl::isAllowed($url));
    }

    public function urls(): array
    {
        // Numeric addresses only, so that the test needs no DNS
        return [
            'https' => ['https://8.8.8.8/file.pdf', true],
            'http with the default port' => ['http://8.8.8.8:80/file.pdf', true],
            'upper case scheme' => ['HTTPS://8.8.8.8/file.pdf', true],
            'port of an internal service' => ['http://8.8.8.8:8080/fcrepo/rest', false],
            'loopback' => ['http://127.0.0.1/', false],
            'loopback as a number' => ['http://2130706433/', false],
            'loopback by name' => ['http://localhost/', false],
            'private network' => ['http://10.0.0.5/', false],
            'cloud metadata' => ['http://169.254.169.254/latest', false],
            'IPv6 loopback' => ['http://[::1]/', false],
            'IPv4 in IPv6' => ['http://[::ffff:127.0.0.1]/', false],
            'file' => ['file:///etc/passwd', false],
            'stream wrapper' => ['php://filter/resource=http://8.8.8.8/', false],
            'relative path' => ['../../typo3conf/LocalConfiguration.php', false],
            'no host' => ['http:///etc/passwd', false],
            'empty' => ['', false],
        ];
    }

    public function testRefusedAddressIsNotRequested(): void
    {
        $this->assertNull(RemoteUrl::probe('http://127.0.0.1/'));
    }

    /** @dataProvider contentTypes */
    public function testOnlyAPlainMediaTypeIsTakenFromTheRemoteServer(string $header, string $expected): void
    {
        $this->assertSame($expected, RemoteUrl::mediaType($header));
    }

    public function contentTypes(): array
    {
        return [
            'plain' => ['application/pdf', 'application/pdf'],
            'with charset' => ['text/html; charset=utf-8', 'text/html'],
            'long type' => ['application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.text'],
            'second link in the Fedora header' => ['a/b", <file:///etc/passwd>; rel="x', 'application/octet-stream'],
            'missing' => ['', 'application/octet-stream'],
        ];
    }
}
