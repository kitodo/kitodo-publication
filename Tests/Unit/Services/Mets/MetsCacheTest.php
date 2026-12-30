<?php

namespace EWW\Dpf\Tests\Unit\Services\Mets;

use EWW\Dpf\Services\Mets\MetsCache;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;

class MetsCacheTest extends TestCase
{
    /** @var VariableFrontend */
    private $frontend;

    /** @var MetsCache */
    private $cache;

    /** @var int[] Number of loads per document */
    private $loads = [];

    /** @var array|null */
    private $confVars;

    protected function setUp(): void
    {
        $this->confVars = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['LOG'] = []; // the cache backend creates a logger
        $this->frontend = new VariableFrontend('dpf_mets', new TransientMemoryBackend('Testing'));
        $this->cache = new MetsCache($this->frontend);
    }

    protected function tearDown(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = $this->confVars;
    }

    public function testLoadsOnlyOnce(): void
    {
        $xml = self::mets('qucosa-1', 'urn:1');

        $this->assertSame($xml, $this->fetch('qucosa-1', $xml));
        $this->assertSame($xml, $this->fetch('qucosa-1', 'not used'));
        $this->assertSame(1, $this->loads['qucosa-1']);
    }

    public function testKeepsAddressesApart(): void
    {
        $one = self::mets('qucosa-1', 'urn:1');
        $two = self::mets('qucosa-1', 'urn:1', ['urn:2']);
        $load = function ($xml) {
            return function () use ($xml) {
                return $xml;
            };
        };

        $this->assertSame($one, $this->cache->fetch('http://mets/?pid=qucosa-1', 'qucosa-1', $load($one)));
        $this->assertSame(
            $two,
            $this->cache->fetch('http://mets/?pid=qucosa-1&supplement=yes', 'qucosa-1', $load($two))
        );
    }

    public function testDoesNotStoreAnErrorOrBrokenXml(): void
    {
        $this->fetch('qucosa-1', 'Bad gateway');
        $this->fetch('qucosa-1', 'Bad gateway');
        $this->assertSame(2, $this->loads['qucosa-1']);

        $this->expectExceptionMessage('Fedora error');
        $this->cache->fetch('http://mets/2', 'qucosa-2', function () {
            throw new \RuntimeException('Fedora error');
        });
    }

    /**
     * @dataProvider changeProvider
     */
    public function testChangeClears(string $cached, string $cachedXml, string $changedXml, bool $cleared): void
    {
        $this->fetch($cached, $cachedXml);

        $this->cache->clearFor(['qucosa-9', 'UBL-26-9'], $changedXml);

        $this->fetch($cached, $cachedXml);
        $this->assertSame(1 + (int)$cleared, $this->loads[$cached]);
    }

    public function changeProvider(): array
    {
        $changed = self::mets('qucosa-9', 'urn:9');
        $child = self::mets('qucosa-9', 'urn:9', ['urn:parent']);
        return [
            'the document itself' => ['qucosa-9', $changed, $changed, true],
            'the document itself, broken new METS' => ['qucosa-9', $changed, '<broken', true],
            'entry lists the document by URN' => ['qucosa-1', self::mets('qucosa-1', 'urn:1', ['urn:9']), $changed, true],
            'entry lists the document by name' =>
                ['qucosa-1', self::mets('qucosa-1', 'urn:1', [], ['qucosa-9']), $changed, true],
            'entry lists the document by Fedora address' =>
                ['qucosa-1', self::mets('qucosa-1', 'urn:1', [], ['http://f:8080/rest/qucosa/qucosa-9']), $changed, true],
            'parent does not list the new child yet' =>
                ['qucosa-1', self::mets('qucosa-1', 'urn:parent'), $child, true],
            'sibling with the same parent' =>
                ['qucosa-8', self::mets('qucosa-8', 'urn:8', ['urn:parent']), $child, false],
            'unrelated document' => ['qucosa-7', self::mets('qucosa-7', 'urn:7'), $child, false],
        ];
    }

    /**
     * The relations reach the triple store later than the METS reaches Fedora. An answer
     * from this gap must not stay in the cache.
     */
    public function testDoesNotStoreAffectedDocumentsRightAfterAChange(): void
    {
        $parent = self::mets('qucosa-1', 'urn:parent');
        $this->cache->clearFor(['qucosa-9'], self::mets('qucosa-9', 'urn:9', ['urn:parent']));

        $this->fetch('qucosa-1', $parent);
        $this->fetch('qucosa-1', $parent);
        $this->assertSame(2, $this->loads['qucosa-1'], 'parent');

        $sibling = self::mets('qucosa-8', 'urn:8', ['urn:parent']);
        $this->fetch('qucosa-8', $sibling);
        $this->fetch('qucosa-8', $sibling);
        $this->assertSame(1, $this->loads['qucosa-8'], 'sibling');
    }

    public function testWorksWithoutCacheServer(): void
    {
        $broken = $this->createMock(FrontendInterface::class);
        foreach (['get', 'has', 'set', 'flushByTag', 'flushByTags'] as $method) {
            $broken->method($method)->willThrowException(new \RuntimeException('Connection lost'));
        }
        $this->cache = new MetsCache($broken);
        $xml = self::mets('qucosa-1', 'urn:1');

        $this->assertSame($xml, $this->fetch('qucosa-1', $xml));
        $this->cache->clearFor(['qucosa-1'], $xml);
        $this->assertSame($xml, $this->fetch('qucosa-1', $xml));
    }

    private function fetch(string $identifier, string $xml): string
    {
        return $this->cache->fetch("http://mets/?pid=$identifier", $identifier, function () use ($identifier, $xml) {
            $this->loads[$identifier] = ($this->loads[$identifier] ?? 0) + 1;
            return $xml;
        });
    }

    private static function mets(string $name, string $urn, array $relatedUrns = [], array $relatedNames = []): string
    {
        $related = '';
        foreach ($relatedUrns as $value) {
            $related .= '<mods:relatedItem type="host"><mods:identifier type="urn">' . $value
                . '</mods:identifier></mods:relatedItem>';
        }
        foreach ($relatedNames as $value) {
            $related .= '<mods:relatedItem type="constituent"><mods:identifier type="local">' . $value
                . '</mods:identifier></mods:relatedItem>';
        }
        return '<mets:mets xmlns:mets="http://www.loc.gov/METS/" xmlns:mods="http://www.loc.gov/mods/v3" OBJID="'
            . $name . '"><mets:dmdSec><mets:mdWrap><mets:xmlData><mods:mods><mods:identifier type="qucosa:urn">'
            . $urn . '</mods:identifier>' . $related
            . '</mods:mods></mets:xmlData></mets:mdWrap></mets:dmdSec></mets:mets>';
    }
}
